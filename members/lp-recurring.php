<?php
/**
 * lp-recurring.php — the President's recurring charges: add, change, cancel,
 * and skip a month that had no charge. The matching and the end-of-month
 * email live in lp-recurring-db.php.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/lp-recurring-db.php';

requireLogin();
$member = getMember();
if (!lpRecCanManage($member['email'])) { header('Location: dashboard.php'); exit; }

lpEnsureTables();
lpRecEnsureTables();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfCheck();
    $act  = (string)($_POST['action'] ?? '');
    $id   = (int)($_POST['id'] ?? 0);
    $back = ($_POST['back'] ?? '') === 'dash' ? 'lp-dashboard.php' : 'lp-recurring.php';
    $notice = '';
    try {
        switch ($act) {
            case 'save':
                $saved  = lpRecSave($id > 0 ? $id : null, $_POST);
                $notice = $id > 0 ? 'Saved.' : 'Added.';
                break;
            case 'cancel':
                lpRecCancel($id);
                $notice = 'Cancelled. This month is the last one checked.';
                break;
            case 'restart':
                lpRecRestart($id, $member['email']);
                $notice = 'Checking again.';
                break;
            case 'skip':
                lpRecSkip($id, (string)($_POST['period'] ?? ''), $member['email']);
                $notice = 'Skipped ' . lpRecMonthLabel((string)($_POST['period'] ?? '')) . '.';
                break;
            case 'unskip':
                lpRecUnskip($id, (string)($_POST['period'] ?? ''));
                $notice = 'Checking ' . lpRecMonthLabel((string)($_POST['period'] ?? '')) . ' again.';
                break;
            case 'dismiss':
                lpRecDismiss((string)($_POST['key'] ?? ''), $member['email']);
                $notice = 'Dismissed.';
                break;
            default:
                throw new RuntimeException('Nothing was changed.');
        }
        header('Location: ' . $back . '?notice=' . urlencode($notice));
    } catch (RuntimeException $e) {
        // A failed save goes back to the form it came from, still filled in.
        if ($act === 'save' && $back === 'lp-recurring.php') {
            $formError = $e->getMessage();
            $formIn    = $_POST;
        } else {
            header('Location: ' . $back . '?error=' . urlencode($e->getMessage()));
        }
    }
    if (!isset($formError)) exit;
}

$recs    = lpRecAll();
$through = lpRecThrough(LPREC_BANNER_FROM_DAY);
$from    = lpRecAddMonths($through, -(LPREC_LOOKBACK_MONTHS - 1));
$seen    = lpRecSeen($recs, $from, $through);
$skips   = lpRecSkips();
$missing = [];
foreach (lpRecMissing($through, $recs, $seen, $skips) as $m) $missing[(int)$m['rec']['id']] = $m['months'];

// The form: editing one, or adding.
$editId = isset($formIn) ? (int)($formIn['id'] ?? 0) : (int)($_GET['edit'] ?? 0);
$edit   = $editId > 0 ? lpRecGet($editId) : null;
if ($editId > 0 && !$edit) $editId = 0;
$f = isset($formIn) ? $formIn : ($edit ?: []);

// Charges that look recurring and are not on the list. Add fills the form in.
$suggestions = [];
try {
    $suggestions = lpRecSuggestions($recs);
} catch (Throwable $e) {
    error_log('lp-recurring suggestions: ' . $e->getMessage());
}
$suggestKey = (!$edit && !isset($formIn)) ? (string)($_GET['suggest'] ?? '') : '';
foreach ($suggestions as $sg) {
    if ($suggestKey !== '' && $sg['key'] === $suggestKey) {
        $f = ['name' => $sg['name'], 'match_terms' => $sg['key'], 'cadence' => 'monthly',
              'typical_amount' => $sg['amount'] > 0 ? $sg['amount'] : '',
              // From the first month it was seen, so the past year is checked too.
              'start_month' => $sg['months'][0]];
    }
}
$fv = fn(string $k, $d = '') => htmlspecialchars((string)($f[$k] ?? $d));
$fCadence = ($f['cadence'] ?? 'monthly') === 'yearly' ? 'yearly' : 'monthly';
$fStart   = (string)($f['start_month'] ?? lpRecMonth());
$fBill    = (int)($f['bill_month'] ?? 0);
$fAmount  = $f['typical_amount'] ?? '';
if ($fAmount !== '' && $fAmount !== null && is_numeric($fAmount) && !isset($formIn)) $fAmount = number_format((float)$fAmount, 2, '.', '');

// First-month choices: a year back to a few months ahead, plus whatever is saved.
$startChoices = [];
for ($i = -LPREC_LOOKBACK_MONTHS; $i <= 3; $i++) $startChoices[] = lpRecAddMonths(lpRecMonth(), $i);
if (lpRecIsMonth($fStart) && !in_array($fStart, $startChoices, true)) { $startChoices[] = $fStart; sort($startChoices); }

$notice = $_GET['notice'] ?? '';
$error  = $_GET['error']  ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Recurring Expenses — BVTU</title>
  <link rel="stylesheet" href="../css/style.css?v=<?= @filemtime(__DIR__ . '/../css/style.css') ?>">
  <link rel="icon" href="../favicon.ico">
  <style>
    body { background: #f4f6f8; }
    .wrap { max-width: 1100px; margin: 0 auto; padding: 2rem 1.5rem 4rem; }
    .portal-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 1.5rem; flex-wrap: wrap; gap: 1rem; }
    .portal-header h1 { font-size: 1.35rem; font-weight: 800; color: var(--gray-800); margin: 0; }
    .back-link { font-size: .85rem; color: var(--primary); text-decoration: none; }
    .back-link:hover { text-decoration: underline; }
    .msg { border-radius: 8px; padding: .75rem 1rem; margin-bottom: 1rem; font-size: .88rem; font-weight: 600; }
    .msg.ok  { background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; }
    .msg.err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
    .pcard { background: #fff; border: 1px solid var(--gray-200); border-radius: 10px; margin-bottom: 1.5rem; }
    .pcard h2 { font-size: .82rem; font-weight: 800; text-transform: uppercase; letter-spacing: .06em; color: var(--gray-500); margin: 0; padding: .9rem 1.1rem .2rem; }
    .rtable-wrap { overflow-x: auto; }
    .rtable { width: 100%; border-collapse: collapse; font-size: .84rem; }
    .rtable th { text-align: left; font-size: .68rem; text-transform: uppercase; letter-spacing: .05em; color: var(--gray-400); padding: .6rem 1.1rem .4rem; white-space: nowrap; }
    .rtable td { padding: .6rem 1.1rem; border-top: 1px solid var(--gray-100); vertical-align: top; }
    .rtable td.r, .rtable th.r { text-align: right; }
    .rtable tr.ended td { color: var(--gray-400); }
    .rtable .name { font-weight: 700; color: var(--gray-800); }
    .rtable tr.ended .name { color: var(--gray-400); }
    .rtable .terms { color: var(--gray-500); }
    .miss { display: inline-flex; align-items: center; gap: .3rem; background: #fffbeb; color: #92400e; border-radius: 100px; padding: .1rem .2rem .1rem .55rem; font-size: .74rem; font-weight: 700; margin: 0 .25rem .25rem 0; white-space: nowrap; }
    .skipped { display: inline-flex; align-items: center; gap: .3rem; background: #f1f5f9; color: #64748b; border-radius: 100px; padding: .1rem .2rem .1rem .55rem; font-size: .74rem; font-weight: 600; margin: 0 .25rem .25rem 0; white-space: nowrap; }
    .chip-btn { background: #fff; border: 1px solid currentColor; color: inherit; border-radius: 100px; font: inherit; font-size: .68rem; font-weight: 700; padding: 0 .45rem; cursor: pointer; line-height: 1.5; }
    .ok-mark { color: #166534; font-weight: 700; }
    .row-actions { display: flex; gap: .6rem; justify-content: flex-end; white-space: nowrap; }
    .link-btn { background: none; border: none; padding: 0; font: inherit; font-size: .8rem; font-weight: 700; color: var(--primary); cursor: pointer; text-decoration: none; }
    .link-btn:hover { text-decoration: underline; }
    .link-btn.danger { color: #b91c1c; }
    .inline { display: inline; margin: 0; }
    .empty { padding: 1.5rem 1.1rem; color: var(--gray-400); font-size: .88rem; }
    .rform { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: .9rem 1rem; padding: .6rem 1.1rem 1.1rem; }
    .rform label { display: block; font-size: .74rem; font-weight: 700; color: var(--gray-600); margin-bottom: .25rem; }
    .rform input, .rform select { width: 100%; box-sizing: border-box; padding: .5rem .6rem; border: 1px solid var(--gray-300, #d1d5db); border-radius: 7px; font: inherit; font-size: .88rem; background: #fff; }
    .rform .wide { grid-column: span 2; }
    .rform .actions { grid-column: 1 / -1; display: flex; gap: .75rem; align-items: center; }
    .rform button[type=submit] { background: var(--primary); color: #fff; border: none; border-radius: 8px; padding: .55rem 1.2rem; font: inherit; font-weight: 700; cursor: pointer; }
    .rform button[type=submit]:hover { background: var(--primary-dk); }
    @media (max-width: 520px) { .rform .wide { grid-column: auto; } }
  </style>
</head>
<body>
<div class="wrap">

  <div class="portal-header">
    <h1>Recurring Expenses</h1>
    <a class="back-link" href="lp-dashboard.php">← Expenses &amp; Grants</a>
  </div>

  <?php if ($notice): ?><div class="msg ok">✓ <?= htmlspecialchars($notice) ?></div><?php endif; ?>
  <?php if ($error):  ?><div class="msg err">⚠ <?= htmlspecialchars($error) ?></div><?php endif; ?>

  <?php if ($suggestions): ?>
  <div class="pcard">
    <h2>Suggested</h2>
    <div class="rtable-wrap">
    <table class="rtable">
      <tbody>
        <?php foreach ($suggestions as $sg): ?>
        <tr>
          <td>
            <div class="name"><?= htmlspecialchars($sg['name']) ?></div>
            <div class="terms" style="font-size:.76rem;"><?= htmlspecialchars(mb_strimwidth($sg['example'], 0, 70, '…')) ?></div>
          </td>
          <td><?= count($sg['months']) ?> months, since <?= htmlspecialchars(lpRecMonthLabel($sg['months'][0], true)) ?></td>
          <td class="r"><?= $sg['amount'] > 0 ? '$' . number_format($sg['amount'], 2) : '' ?></td>
          <td>
            <div class="row-actions">
              <a class="link-btn" href="?suggest=<?= urlencode($sg['key']) ?>#form">Add</a>
              <form method="POST" class="inline">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="dismiss">
                <input type="hidden" name="key" value="<?= htmlspecialchars($sg['key']) ?>">
                <button type="submit" class="link-btn danger">Dismiss</button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
  <?php endif; ?>

  <div class="pcard">
    <?php if (!$recs): ?>
    <div class="empty">None yet.</div>
    <?php else: ?>
    <div class="rtable-wrap">
    <table class="rtable">
      <thead>
        <tr>
          <th>Name</th>
          <th>Looks for</th>
          <th>How often</th>
          <th class="r">Typical</th>
          <th>Last seen</th>
          <th>Not on a voucher</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($recs as $r):
            $id      = (int)$r['id'];
            $ended   = $r['end_month'] !== null && $r['end_month'] !== '';
            $last    = $seen[$id] ? max(array_keys($seen[$id])) : null;
            $mine    = $missing[$id] ?? [];
            $skipped = array_keys(array_filter($skips[$id] ?? [], fn($v, $ym) => $ym >= $from, ARRAY_FILTER_USE_BOTH));
            sort($skipped);
        ?>
        <tr class="<?= $ended ? 'ended' : '' ?>">
          <td>
            <div class="name"><?= htmlspecialchars($r['name']) ?></div>
            <?php if ($ended): ?><div style="font-size:.74rem;">Cancelled after <?= htmlspecialchars(lpRecMonthLabel($r['end_month'], true)) ?></div><?php endif; ?>
          </td>
          <td class="terms"><?= htmlspecialchars(implode(', ', lpRecTerms($r))) ?></td>
          <td><?= $r['cadence'] === 'yearly'
                    ? 'Yearly, ' . htmlspecialchars(date('M', mktime(0, 0, 0, (int)$r['bill_month'], 1)))
                    : 'Monthly' ?></td>
          <td class="r"><?= $r['typical_amount'] !== null ? '$' . number_format((float)$r['typical_amount'], 2) : '' ?></td>
          <td><?= $last ? htmlspecialchars(lpRecMonthLabel($last, true)) : '' ?></td>
          <td>
            <?php foreach ($mine as $ym): ?>
            <span class="miss"><?= htmlspecialchars(lpRecMonthLabel($ym, true)) ?>
              <form method="POST" class="inline">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="skip">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="period" value="<?= htmlspecialchars($ym) ?>">
                <button type="submit" class="chip-btn" title="No charge this month">Skip</button>
              </form>
            </span>
            <?php endforeach; ?>
            <?php foreach ($skipped as $ym): ?>
            <span class="skipped">Skipped <?= htmlspecialchars(lpRecMonthLabel($ym, true)) ?>
              <form method="POST" class="inline">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="unskip">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="period" value="<?= htmlspecialchars($ym) ?>">
                <button type="submit" class="chip-btn">Undo</button>
              </form>
            </span>
            <?php endforeach; ?>
            <?php if (!$mine && !$skipped && !$ended): ?><span class="ok-mark">✓</span><?php endif; ?>
          </td>
          <td>
            <div class="row-actions">
              <a class="link-btn" href="?edit=<?= $id ?>#form">Edit</a>
              <form method="POST" class="inline"<?= $ended ? '' : ' onsubmit="return confirm(' . htmlspecialchars(json_encode('Stop checking ' . $r['name'] . ' after this month?'), ENT_QUOTES) . ')"' ?>>
                <?= csrfField() ?>
                <input type="hidden" name="action" value="<?= $ended ? 'restart' : 'cancel' ?>">
                <input type="hidden" name="id" value="<?= $id ?>">
                <button type="submit" class="link-btn<?= $ended ? '' : ' danger' ?>"><?= $ended ? 'Restart' : 'Cancel' ?></button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>
  </div>

  <div class="pcard" id="form">
    <h2><?= $edit ? 'Edit ' . htmlspecialchars($edit['name']) : 'Add a recurring expense' ?></h2>
    <?php if (isset($formError)): ?><div class="msg err" style="margin:.6rem 1.1rem 0;">⚠ <?= htmlspecialchars($formError) ?></div><?php endif; ?>
    <form method="POST" class="rform">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= $edit ? (int)$edit['id'] : 0 ?>">
      <div>
        <label for="r-name">Name</label>
        <input id="r-name" name="name" maxlength="120" required value="<?= $fv('name') ?>" placeholder="Rogers">
      </div>
      <div class="wide">
        <label for="r-terms">Looks for</label>
        <input id="r-terms" name="match_terms" maxlength="255" value="<?= $fv('match_terms') ?>" placeholder="rogers, wireless">
      </div>
      <div>
        <label for="r-cad">How often</label>
        <select id="r-cad" name="cadence">
          <option value="monthly" <?= $fCadence === 'monthly' ? 'selected' : '' ?>>Monthly</option>
          <option value="yearly" <?= $fCadence === 'yearly' ? 'selected' : '' ?>>Yearly</option>
        </select>
      </div>
      <div id="r-bill-wrap">
        <label for="r-bill">Bills in</label>
        <select id="r-bill" name="bill_month">
          <option value="0"></option>
          <?php for ($mo = 1; $mo <= 12; $mo++): ?>
          <option value="<?= $mo ?>" <?= $fBill === $mo ? 'selected' : '' ?>><?= date('F', mktime(0, 0, 0, $mo, 1)) ?></option>
          <?php endfor; ?>
        </select>
      </div>
      <div>
        <label for="r-amt">Typical amount</label>
        <input id="r-amt" name="typical_amount" inputmode="decimal" value="<?= htmlspecialchars((string)$fAmount) ?>" placeholder="$">
      </div>
      <div>
        <label for="r-start">First month</label>
        <select id="r-start" name="start_month">
          <?php foreach ($startChoices as $ym): ?>
          <option value="<?= $ym ?>" <?= $ym === $fStart ? 'selected' : '' ?>><?= htmlspecialchars(lpRecMonthLabel($ym)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="actions">
        <button type="submit"><?= $edit ? 'Save' : 'Add' ?></button>
        <?php if ($edit): ?><a class="back-link" href="lp-recurring.php">Cancel edit</a><?php endif; ?>
      </div>
    </form>
  </div>

</div>
<script>
(function () {
    const cad = document.getElementById('r-cad'), wrap = document.getElementById('r-bill-wrap');
    const sync = () => { wrap.hidden = cad.value !== 'yearly'; };
    cad.addEventListener('change', sync);
    sync();
})();
</script>
</body>
</html>
