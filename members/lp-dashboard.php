<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/prod-db.php';
require_once __DIR__ . '/lp-db.php';
require_once __DIR__ . '/lp-recurring-db.php';
requireLogin();

$member = getMember();
lpEnsureTables();
// The voucher list marks vendor payments, so payee_name has to exist before it
// is read. It lives in lpEnsureApprovalColumns(), not lpEnsureTables().
lpEnsureApprovalColumns();

if (!lpCanView($member['email'])) {
    header('Location: dashboard.php'); exit;
}

$canCreate  = lpCanCreate($member['email']);

// Which school year is on screen. Everything below is scoped to it, so a past
// year can be read back exactly as it stood — the rows were always there, there
// was simply no way to ask for them.
$years     = lpYearsWithData();
// Member claims share the voucher table, so a year with only claims is a year too.
$canSeeClaims = expCanReview($member['email']) || expIsAdmin($member['email']);
if ($canSeeClaims) {
    expBatchEnsureTables();
    $years = array_values(array_unique(array_merge($years, expYearsWithClaims())));
    rsort($years);
}
$wanted    = isset($_GET['year']) && is_scalar($_GET['year']) ? (int)$_GET['year'] : 0;
$year      = in_array($wanted, $years, true) ? $wanted : lpCurrentYear();
$isCurrent = ($year === lpCurrentYear());
$yearLabel = lpYearLabel($year);

$vouchers   = lpGetVouchers('', '', $year);
// Always measured against the year we are actually IN, and only shown there:
// while reading a past year, this year's live vouchers are not strays.
$strays     = $isCurrent ? lpUnfinishedOtherYears(lpCurrentYear()) : [];
// The President's subscriptions not yet on a voucher. The current month joins
// the list late in the month, when its charge should be in hand.
$canRec     = lpRecCanManage($member['email']);
$recMissing = [];
if ($canRec && $isCurrent) {
    try {
        lpRecEnsureTables();
        $recMissing = lpRecMissing(lpRecThrough(LPREC_BANNER_FROM_DAY));
        lpRecScheduleCheck();
    } catch (Throwable $e) {
        error_log('lp-dashboard recurring: ' . $e->getMessage());
    }
}
$grantSum   = lpGrantSummary($year);
$directExp  = lpGetDirectExpenses($year);
$budgetSum  = lpBudgetSummary($year);

$totalSpent  = array_sum(array_column($grantSum, 'spent'));
$totalBudget = array_sum(array_column($grantSum, 'budget'));

// Filter budget lines to only those with activity or budget > 0
$activeBl = array_filter($budgetSum, fn($b) => $b['budget'] > 0 || $b['spent'] > 0);

// Pre-load transactions for each grant that has spending (for the drill-down modal),
// and work out whether anything has changed since the grant was last sent to BCTF.
$grantExpenses = [];
foreach ($grantSum as &$g) {
    $g['submission']         = lpGetGrantSubmission($g['id']);
    $g['outstanding_count']  = 0;
    $g['outstanding_total']  = 0;

    // Listed whenever anything is tagged to the grant, counted or not — a
    // grant with every item unticked reads $0 spent and still has to open,
    // or nothing could be ticked back.
    $expenses = lpGetExpensesByGrant($g['id']);
    {
        // Direct payments shaped like voucher rows, so the modal shows the same
        // money the card totals; otherwise the two disagree and the card looks wrong.
        foreach (lpGetDirectExpenses($year, (int)$g['id']) as $d) {
            $expenses[] = [
                'id'             => 'd' . $d['id'],
                'expense_date'   => $d['spent_on'],
                'description'    => trim($d['payee'] . ($d['description'] ? ' — ' . $d['description'] : '')),
                'travel_km'      => 0, 'travel_amt' => 0, 'meals' => 0, 'gifts' => 0,
                'misc'           => $d['amount'], 'office' => 0, 'phone' => 0,
                'receipt_path'   => $d['receipt_path'],
                'receipt_filename' => $d['receipt_filename'],
                'created_at'     => $d['created_at'],
                'voucher_name'   => 'Paid directly' . ($d['cheque_ref'] ? ' · ' . $d['cheque_ref'] : ''),
                'voucher_number' => null, 'voucher_id' => null, 'voucher_status' => 'paid',
                'grant_excluded' => (int)($d['grant_excluded'] ?? 0),
                'grant_counted_at' => $d['grant_counted_at'] ?? null,
            ];
        }
        usort($expenses, fn($a, $b) => strcmp((string)$a['expense_date'], (string)$b['expense_date']));
        $grantExpenses[$g['id']] = $expenses;

        $cutoff = $g['submission'] ? strtotime($g['submission']['submitted_at']) : null;
        foreach ($expenses as $e) {
            if (!empty($e['grant_excluded'])) continue;   // not part of the claim
            // Ticked back in after a claim went: new to the claim, whatever its age.
            $arrived = max(strtotime((string)$e['created_at']) ?: 0,
                           strtotime((string)($e['grant_counted_at'] ?? '')) ?: 0);
            if ($cutoff === null || $arrived > $cutoff) {
                $g['outstanding_count']++;
                $g['outstanding_total'] += lpRowTotal($e);
            }
        }
    }
}
unset($g);


// One table for all three kinds of payment. LP vouchers are the President's
// expenses unless they name a payee, which makes them vendor payments; member
// reimbursements are claims from members, shown to whoever may open them.
// Drafts of member claims are the member's own and stay off this list.

function _vtStatus(string $status, string $label = ''): array {
    $map = [
        'draft'              => ['#f1f5f9', '#64748b', 'Draft',              0],
        'pending'            => ['#fffbeb', '#d97706', 'Awaiting President', 1],
        'submitted'          => ['#fffbeb', '#d97706', 'Awaiting Treasurer', 1],
        'signer1_approved'   => ['#eff6ff', '#1e40af', 'Awaiting Treasurer', 2],
        'treasurer_approved' => ['#eff6ff', '#1e40af', 'Awaiting VP',        2],
        'signer2_approved'   => ['#ecfdf5', '#047857', 'Ready to pay',       3],
        'vp_approved'        => ['#ecfdf5', '#047857', 'Ready to pay',       3],
        'paid'               => ['#f0fdf4', '#166534', 'Paid',               4],
        'rejected'           => ['#fef2f2', '#991b1b', 'Rejected',           5],
    ];
    $c = $map[$status] ?? ['#f8f9fa', '#555', ucfirst($status), 9];
    if ($label !== '') $c[2] = $label;
    return ['bg' => $c[0], 'fg' => $c[1], 'label' => $c[2], 'order' => $c[3]];
}

$vtRows = [];
foreach ($vouchers as $v) {
    $vendor = lpIsVendorPayment($v);
    $st     = (string)$v['status'];
    $label  = $st === 'submitted' ? 'Awaiting ' . lpFirstSignerRole($v)
            : ($st === 'treasurer_approved' ? 'Awaiting ' . lpSecondSignerRole($v) : '');
    $vtRows[] = [
        'kind'   => $vendor ? 'vendor' : 'president',
        'date'   => (string)($v['submitted_at'] ?: $v['created_at']),
        'ref'    => $v['voucher_number'] ? '#' . $v['voucher_number'] : '',
        'title'  => (string)$v['name'],
        'who'    => $vendor ? lpPayTo($v)['name'] : (string)$v['submitted_by'],
        'amount' => (float)$v['total_amount'],
        'status' => _vtStatus($st, $label),
        'href'   => 'lp-voucher-view.php?id=' . (int)$v['id'],
        'delete' => $st === 'draft' && $v['submitted_by_email'] === $member['email'] ? (int)$v['id'] : 0,
    ];
}
if ($canSeeClaims) {
    foreach (expBatchGetAll('', $year) as $b) {
        if ($b['status'] === 'draft') continue;
        $when = (string)($b['submitted_at'] ?: $b['created_at']);
        // Without a year column expBatchGetAll() returns every year.
        $by = isset($b['year']) && $b['year'] !== null ? (int)$b['year'] : expSchoolYear($when);
        if ($by !== $year) continue;
        $vtRows[] = [
            'kind'   => 'member',
            'date'   => $when,
            'ref'    => (string)($b['ref_code'] ?? ''),
            'title'  => (string)($b['title'] ?: 'Expense claim'),
            'who'    => (string)$b['user_name'],
            'amount' => expBatchTotal((int)$b['id']),
            'status' => _vtStatus((string)$b['status'], $b['status'] === 'signer1_approved'
                            ? 'Awaiting ' . expBatchSecondSignerRole($b) : ''),
            'href'   => 'exp-claim-view.php?id=' . (int)$b['id'],
            'delete' => 0,
        ];
    }
}
usort($vtRows, fn($a, $b) => strcmp($b['date'], $a['date']));
$vtKinds = ['president' => "President's expenses", 'member' => 'Member reimbursements',
            'vendor' => 'Vendor payments'];
if (!$canSeeClaims) unset($vtKinds['member']);
$vtCount = array_fill_keys(array_keys($vtKinds), 0);
foreach ($vtRows as $r) if (isset($vtCount[$r['kind']])) $vtCount[$r['kind']]++;
$vtShort = ['president' => 'President', 'member' => 'Member', 'vendor' => 'Vendor'];

$grantExpensesJson = json_encode($grantExpenses);
$grantSumJson      = json_encode(array_values($grantSum));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Expenses &amp; Grants — BVTU</title>
  <link rel="stylesheet" href="../css/style.css?v=<?= @filemtime(__DIR__ . '/../css/style.css') ?>">
  <link rel="icon" href="../favicon.ico">
  <style>
    body { background: #f4f6f8; }
    .wrap { max-width: 1100px; margin: 0 auto; padding: 2rem 1.5rem 4rem; }
    .portal-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 1.75rem; flex-wrap: wrap; gap: 1rem; }
    .portal-header h1 { font-size: 1.35rem; font-weight: 800; color: var(--gray-800); margin: 0; }
    .back-link { font-size: .85rem; color: var(--primary); text-decoration: none; }
    .back-link:hover { text-decoration: underline; }
    .direct-box { background:#fff; border:1px solid var(--gray-200); border-radius:10px;
      padding:.5rem .9rem; margin-bottom:1.5rem; }
    .direct-box > summary { cursor:pointer; font-size:.82rem; font-weight:800;
      text-transform:uppercase; letter-spacing:.05em; color:var(--gray-500); padding:.4rem 0; }
    .direct-box > summary:hover { color:var(--primary); }
    .direct-retired { font-size:.84rem; color:var(--gray-500); line-height:1.6;
      margin:.2rem 0 1rem; }
    .direct-count { font-weight:700; text-transform:none; letter-spacing:0; color:var(--primary); }
    .direct-table { width:100%; border-collapse:collapse; font-size:.82rem; margin-bottom:.6rem; }
    .direct-table th { text-align:left; font-size:.68rem; text-transform:uppercase;
      letter-spacing:.05em; color:var(--gray-400); padding:.3rem .4rem; }
    .direct-table td { padding:.4rem .4rem; border-top:1px solid var(--gray-100); vertical-align:top; }
    .direct-table .r { text-align:right; }
    .direct-table .muted { color:var(--gray-500); font-weight:400; }
    .direct-del { background:none; border:none; color:#b91c1c; font:inherit; font-size:.78rem;
      cursor:pointer; text-decoration:underline; padding:0; }
    .section-title { font-size: .82rem; font-weight: 800; text-transform: uppercase; letter-spacing: .06em; color: var(--gray-500); margin: 0 0 .85rem; }

    /* Hero */
    .hero { background: linear-gradient(135deg, var(--primary-dk) 0%, var(--primary) 100%); border-radius: 14px; padding: 1.75rem 2rem; color: #fff; margin-bottom: 1.5rem; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1.5rem; }
    .hero-label { font-size: .78rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; opacity: .7; margin-bottom: .2rem; }
    .hero-amount { font-size: 2.5rem; font-weight: 900; line-height: 1; }
    .hero-sub { font-size: .8rem; opacity: .65; margin-top: .25rem; }
    .hero-stats { display: flex; gap: 2rem; flex-wrap: wrap; }
    .yearbar { display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;margin-bottom:1rem;
               background:#fff;border:1px solid var(--gray-200);border-radius:10px;padding:.55rem .9rem; }
    .yearbar label { font-size:.72rem;font-weight:800;text-transform:uppercase;
                     letter-spacing:.05em;color:var(--gray-500); }
    .yearbar select { border:1px solid var(--gray-300);border-radius:7px;padding:.35rem .6rem;
                      font-size:.88rem;font-family:inherit; }
    .yearbar .past { font-size:.8rem;color:#b45309;font-weight:600; }
    .hero-stat .lbl { font-size: .73rem; opacity: .7; margin-bottom: .1rem; }
    .hero-stat .val { font-size: 1.2rem; font-weight: 800; }

    /* BCTF submission banner */
    .bctf-banner { background: #fffbeb; border: 1px solid #fde68a; border-radius: 10px; padding: 1rem 1.25rem; margin-bottom: 1.5rem; font-size: .88rem; color: #92400e; }
    .bctf-banner ul { margin: .5rem 0 0; padding-left: 1.25rem; }
    .bctf-banner li { margin-bottom: .15rem; }
    .bctf-banner a { color: #92400e; font-weight: 700; text-decoration: underline; }

    /* Grant cards */
    .grant-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px,1fr)); gap: .85rem; margin-bottom: 2rem; }
    .bctf-status { font-size: .7rem; font-weight: 700; border-radius: 6px; padding: .2rem .5rem; margin-bottom: .6rem; display: inline-block; }
    .bctf-status-ok  { background: #f0fdf4; color: #166534; }
    .bctf-status-due { background: #fef2f2; color: #991b1b; }
    .grant-card { background: #fff; border: 1px solid var(--gray-200); border-radius: 10px; padding: 1rem 1.15rem; transition: border-color .15s, box-shadow .15s; }
    .grant-card.has-spend { cursor: pointer; }
    .grant-card.has-spend:hover,
    .grant-card.is-link:hover { border-color: var(--primary); box-shadow: 0 2px 12px rgba(26,107,53,.1); }
    /* An anchor, so it needs telling not to look like body copy. */
    .grant-card.is-link { display: block; text-decoration: none; color: inherit; }
    .grant-card.is-link .view-link { opacity: 1; }
    .grant-card .name { font-size: .82rem; font-weight: 700; color: var(--gray-800); margin-bottom: .6rem; line-height: 1.3; }
    .grant-card .bar-wrap { height: 6px; background: var(--gray-100); border-radius: 3px; overflow: hidden; margin-bottom: .5rem; }
    .grant-card .bar { height: 100%; border-radius: 3px; background: var(--primary); }
    .grant-card .bar.warn { background: #f59e0b; }
    .grant-card .bar.over { background: #dc2626; }
    .grant-card .nums { display: flex; justify-content: space-between; font-size: .75rem; }
    .grant-card .spent-lbl { color: var(--gray-500); }
    .grant-card .rem-lbl { font-weight: 700; color: var(--primary); }
    .grant-card .rem-lbl.warn { color: #d97706; }
    .grant-card .rem-lbl.over  { color: #dc2626; }
    .grant-card .view-link { display: block; margin-top: .6rem; font-size: .72rem; font-weight: 700; color: var(--primary); text-align: right; opacity: .7; }
    .grant-card.has-spend:hover .view-link { opacity: 1; }

    /* Grant drill-down modal */
    .gmodal-backdrop { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.45); z-index: 8000; align-items: flex-end; justify-content: center; }
    .gmodal-backdrop.open { display: flex; }
    @media (min-width: 640px) { .gmodal-backdrop { align-items: center; } }
    .gmodal { background: #fff; border-radius: 16px 16px 0 0; width: 100%; max-width: 820px; max-height: 88vh; display: flex; flex-direction: column; box-shadow: 0 -4px 40px rgba(0,0,0,.18); }
    @media (min-width: 640px) { .gmodal { border-radius: 16px; max-height: 80vh; } }
    .gmodal-head { padding: 1.1rem 1.4rem .9rem; border-bottom: 1px solid var(--gray-100); display: flex; align-items: flex-start; justify-content: space-between; gap: 1rem; flex-shrink: 0; }
    .gmodal-head h2 { font-size: 1.05rem; font-weight: 800; color: var(--gray-800); margin: 0 0 .15rem; }
    .gmodal-head .sub { font-size: .78rem; color: var(--gray-500); }
    .gmodal-close { background: none; border: none; font-size: 1.5rem; line-height: 1; cursor: pointer; color: var(--gray-400); padding: .1rem .3rem; flex-shrink: 0; }
    .gmodal-close:hover { color: var(--gray-700); }
    .gmodal-body { overflow-y: auto; flex: 1; padding: 0; }
    .gmodal-submission { padding: .85rem 1.4rem; border-top: 1px solid var(--gray-100); display: flex; align-items: center; justify-content: space-between; gap: 1rem; flex-wrap: wrap; flex-shrink: 0; }
    .gsub-status { font-size: .82rem; font-weight: 700; }
    .gsub-status.ok  { color: #166534; }
    .gsub-status.due { color: #991b1b; }
    .gsub-note { border: 1px solid var(--gray-300); border-radius: 7px; padding: .4rem .6rem; font-size: .82rem; font-family: inherit; min-width: 180px; }
    .gsub-note:focus { outline: none; border-color: var(--primary); }
    .gsub-undo { font-size: .78rem; color: var(--gray-500); text-decoration: underline; background: none; border: none; cursor: pointer; padding: 0; }
    .gmodal-foot { padding: .85rem 1.4rem; border-top: 1px solid var(--gray-100); display: flex; justify-content: space-between; align-items: center; flex-shrink: 0; background: #f8fafc; border-radius: 0 0 16px 16px; }
    .gmodal-foot .total-line { font-size: .85rem; color: var(--gray-500); }
    .gmodal-foot .total-amt  { font-size: 1.2rem; font-weight: 900; color: var(--primary); }
    .gtable { width: 100%; border-collapse: collapse; font-size: .82rem; min-width: 500px; }
    .gtable thead th { background: #f1f5f9; color: var(--gray-600); padding: .5rem .9rem; text-align: left; font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; position: sticky; top: 0; }
    .gtable thead th.r { text-align: right; }
    .gtable tbody tr { border-bottom: 1px solid var(--gray-100); }
    .gtable tbody tr:last-child { border-bottom: none; }
    .gtable tbody tr.g-out td { color: var(--gray-400); }
    .gtable tbody tr.g-out td.gamt { text-decoration: line-through; }
    .gtable tbody tr:hover { background: #f8fafc; }
    .gtable td { padding: .55rem .9rem; vertical-align: middle; }
    .gtable td.r { text-align: right; color: var(--gray-700); }
    .gtable td.bold { font-weight: 700; color: var(--primary); }
    .gtable .voucher-link { color: var(--primary); font-weight: 600; font-size: .78rem; text-decoration: none; white-space: nowrap; }
    .gtable .voucher-link:hover { text-decoration: underline; }
    .gmodal-empty { padding: 2.5rem; text-align: center; color: var(--gray-400); font-size: .88rem; }

    /* Voucher table */
    .vt-filters { display:flex; gap:.4rem; flex-wrap:wrap; }
    .vt-chip { background:#fff; border:1.5px solid var(--gray-200); border-radius:100px; padding:.3rem .8rem;
      font:inherit; font-size:.8rem; font-weight:700; color:var(--gray-600); cursor:pointer; }
    .vt-chip:hover { border-color:var(--primary); color:var(--primary); }
    .vt-chip[aria-pressed="true"] { background:var(--primary); border-color:var(--primary); color:#fff; }
    .vt-chip .n { font-weight:600; opacity:.7; margin-left:.2rem; }
    .vt-wrap { overflow-x:auto; margin-bottom:2rem; background:#fff; border:1px solid var(--gray-200); border-radius:10px; }
    .vtable { width:100%; border-collapse:collapse; font-size:.84rem; }
    .vtable thead th { background:#1a2e1a; color:#fff; padding:0; text-align:left; font-size:.7rem; font-weight:700;
      text-transform:uppercase; letter-spacing:.05em; white-space:nowrap; }
    .vtable thead th.r { text-align:right; }
    .vtable thead th button { all:unset; display:block; box-sizing:border-box; width:100%; padding:.55rem .85rem; cursor:pointer; }
    .vtable thead th button:focus-visible { outline:2px solid #fff; outline-offset:-3px; }
    .vtable thead th button::after { content:''; display:inline-block; width:1em; opacity:.45; }
    .vtable thead th[aria-sort="ascending"] button::after  { content:' \25B2'; opacity:1; }
    .vtable thead th[aria-sort="descending"] button::after { content:' \25BC'; opacity:1; }
    .vtable tbody tr { border-bottom:1px solid var(--gray-100); cursor:pointer; }
    .vtable tbody tr:last-child { border-bottom:none; }
    .vtable tbody tr:hover { background:#f8fafc; }
    .vtable td { padding:.55rem .85rem; vertical-align:middle; }
    .vtable td.r { text-align:right; }
    .vtable td.nowrap { white-space:nowrap; }
    .vtable .vt-title { font-weight:700; color:var(--gray-800); text-decoration:none; }
    .vtable .vt-title:hover { color:var(--primary); text-decoration:underline; }
    .vtable .vt-ref { color:var(--gray-500); font-weight:600; margin-right:.3rem; }
    .vtable .vt-amt { font-weight:800; color:var(--primary); }
    .vt-kind { font-size:.72rem; font-weight:700; color:var(--gray-600); white-space:nowrap; }
    .vt-badge { font-size:.68rem; font-weight:700; text-transform:uppercase; letter-spacing:.05em; padding:.2rem .55rem;
      border-radius:100px; white-space:nowrap; }
    .vt-del { background:none; border:none; color:#dc2626; font:inherit; font-size:.78rem; cursor:pointer; padding:0; }
    .vt-del:hover { text-decoration:underline; }
    .vt-none td { text-align:center; color:var(--gray-400); padding:1.5rem; cursor:default; }

    /* Budget table */
    .budget-table { width: 100%; border-collapse: collapse; font-size: .82rem; background: #fff; border-radius: 10px; overflow: hidden; border: 1px solid var(--gray-200); }
    .budget-table thead th { background: #1a2e1a; color: #fff; padding: .55rem .85rem; text-align: left; font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; }
    .budget-table thead th.r { text-align: right; }
    .budget-table tbody tr { border-bottom: 1px solid var(--gray-100); }
    .budget-table tbody tr:last-child { border-bottom: none; }
    .budget-table tbody tr:hover { background: #fafafa; }
    .budget-table td { padding: .5rem .85rem; }
    .budget-table td.r { text-align: right; }
    .budget-table td.spent { font-weight: 700; color: var(--gray-700); }
    .budget-table td.rem.pos { color: #166534; font-weight: 600; }
    .budget-table td.rem.neg { color: #dc2626; font-weight: 700; }

    .new-voucher-btn { display: inline-flex; align-items: center; gap: .4rem; background: var(--primary); color: #fff; border-radius: 9px; padding: .6rem 1.15rem; font-size: .9rem; font-weight: 700; text-decoration: none; }
    .new-voucher-btn:hover { background: var(--primary-dk); color: #fff; }
    .odr-sync-btn { display: inline-flex; align-items: center; background: #fff; color: var(--primary); border: 1.5px solid var(--primary); border-radius: 9px; padding: .55rem 1.05rem; font-size: .9rem; font-weight: 700; text-decoration: none; }
    .odr-sync-btn:hover { background: #f0f7ff; color: var(--primary); }

    .rec-banner .rec-line { display:flex; align-items:center; flex-wrap:wrap; gap:.35rem; margin-top:.35rem; }
    .rec-banner .rec-line > a { font-weight:700; margin-right:.25rem; }
    .rec-month { display:inline-flex; align-items:center; gap:.3rem; background:#fff; border-radius:100px;
      padding:.05rem .2rem .05rem .55rem; font-size:.76rem; font-weight:700; }
    .rec-skip { display:inline; margin:0; }
    .rec-skip button { background:none; border:1px solid currentColor; border-radius:100px; font:inherit;
      font-size:.68rem; font-weight:700; padding:0 .45rem; cursor:pointer; color:inherit; line-height:1.5; }
    .empty-state { text-align: center; padding: 2.5rem; color: var(--gray-400); background: #fff; border: 1px solid var(--gray-200); border-radius: 10px; }
  </style>
</head>
<body>
<div class="wrap">

  <?php if (($_GET['deleted'] ?? '') === '1'): ?>
  <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:.75rem 1rem;margin-bottom:1rem;font-size:.88rem;color:#dc2626;font-weight:600;">
    Draft voucher deleted.
  </div>
  <?php endif; ?>

  <?php if ($notice = $_GET['notice'] ?? ''): ?>
  <div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:.75rem 1rem;margin-bottom:1rem;font-size:.88rem;color:#166534;font-weight:600;">
    ✓ <?= htmlspecialchars($notice) ?>
  </div>
  <?php endif; ?>
  <?php if ($error = $_GET['error'] ?? ''): ?>
  <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:.75rem 1rem;margin-bottom:1rem;font-size:.88rem;color:#991b1b;font-weight:600;">
    ⚠ <?= htmlspecialchars($error) ?>
  </div>
  <?php endif; ?>

  <div class="portal-header">
    <div>
      <h1>Expenses &amp; Grants</h1>
      <div style="font-size:.82rem;color:var(--gray-500);">
        <?= date('Y') ?>–<?= date('y', strtotime('+1 year')) ?> school year
      </div>
    </div>
    <div style="display:flex;gap:.75rem;align-items:center;flex-wrap:wrap;">
      <?php if ($canCreate): ?>
      <a href="lp-voucher-new.php" class="new-voucher-btn">+ New Voucher</a>
      <?php endif; ?>
      <?php if ($canRec): ?>
      <a href="lp-recurring.php" class="odr-sync-btn">Recurring expenses</a>
      <?php endif; ?>
      <a href="onedrive-receipts.php" class="odr-sync-btn">Sync receipts to OneDrive</a>
      <a class="back-link" href="dashboard.php">← Dashboard</a>
    </div>
  </div>

  <?php if (count($years) > 1): ?>
  <form method="GET" class="yearbar">
    <label for="yearPick">School year</label>
    <select name="year" id="yearPick" onchange="this.form.submit()">
      <?php foreach ($years as $y): ?>
      <option value="<?= (int)$y ?>" <?= $y === $year ? 'selected' : '' ?>>
        <?= htmlspecialchars(lpYearLabel($y)) ?><?= $y === lpCurrentYear() ? ' (current)' : '' ?>
      </option>
      <?php endforeach; ?>
    </select>
    <noscript><button type="submit">Show</button></noscript>
    <?php if (!$isCurrent): ?>
      <span class="past">Viewing a past year &mdash; figures are as they stand now, not a snapshot.</span>
    <?php endif; ?>
    <?php if (lpYearIsClosed($year)): ?>
      <span style="font-size:.78rem;font-weight:700;color:#475569;background:#f1f5f9;
                   border-radius:100px;padding:.15rem .6rem;">Closed</span>
    <?php endif; ?>
  </form>
  <?php endif; ?>

  <!-- Hero -->
  <div class="hero">
    <div>
      <div class="hero-label">BCTF Grant Spending &middot; <?= htmlspecialchars($yearLabel) ?></div>
      <div class="hero-amount">$<?= number_format($totalSpent, 2) ?></div>
      <div class="hero-sub">of $<?= number_format($totalBudget, 2) ?> total grant budget</div>
    </div>
    <div class="hero-stats">
      <div class="hero-stat">
        <div class="lbl">Vouchers</div>
        <div class="val"><?= count($vouchers) ?></div>
      </div>
      <div class="hero-stat">
        <div class="lbl">Remaining</div>
        <div class="val">$<?= number_format($totalBudget - $totalSpent, 2) ?></div>
      </div>
    </div>
  </div>

  <?php if ($strays): ?>
  <div class="bctf-banner">
    <strong>Still in progress from another school year</strong> —
    <?php foreach ($strays as $st): ?>
      <a href="?year=<?= (int)$st['year'] ?>"><?= htmlspecialchars(lpYearLabel((int)$st['year'])) ?></a>
      has <?= (int)$st['n'] ?> voucher<?= (int)$st['n'] === 1 ? '' : 's' ?> not yet paid or rejected.
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if ($recMissing): ?>
  <div class="bctf-banner rec-banner">
    <strong>Not on a voucher yet</strong>
    <?php foreach ($recMissing as $m): $r = $m['rec']; ?>
    <div class="rec-line">
      <a href="lp-recurring.php"><?= htmlspecialchars($r['name']) ?></a>
      <?php foreach ($m['months'] as $ym): ?>
      <span class="rec-month"><?= htmlspecialchars(lpRecMonthLabel($ym, true)) ?>
        <form method="POST" action="lp-recurring.php" class="rec-skip">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="skip">
          <input type="hidden" name="back" value="dash">
          <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <input type="hidden" name="period" value="<?= htmlspecialchars($ym) ?>">
          <button type="submit" title="No charge this month">Skip</button>
        </form>
      </span>
      <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php /* No banner listing the grants with receipts still to send: every
           one of those cards already says "Not yet sent to BCTF" on itself,
           a few lines below, and saying it twice says it no better. */ ?>

  <!-- Grant summary -->
  <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:.85rem;flex-wrap:wrap;gap:.5rem;">
    <p class="section-title" style="margin:0;">BCTF Grants</p>
    <?php // The editor always edits the CURRENT year. Offering it while a past
          // year is on screen would read as "edit what I am looking at". ?>
    <a href="lp-archive.php?year=<?= (int)$year ?>" style="font-size:.78rem;font-weight:700;color:var(--gray-600);text-decoration:none;border:1px solid var(--gray-200);border-radius:6px;padding:.3rem .75rem;">Archive &amp; export</a>
    <?php if ($isCurrent): ?>
    <?php if (execIsAdmin($member['email'])): // these three are President-only ?>
    <a href="lp-releasetime.php" style="font-size:.78rem;font-weight:700;color:var(--gray-600);text-decoration:none;border:1px solid var(--gray-200);border-radius:6px;padding:.3rem .75rem;">Release time</a>
    <a href="lp-year-end.php" style="font-size:.78rem;font-weight:700;color:var(--gray-600);text-decoration:none;border:1px solid var(--gray-200);border-radius:6px;padding:.3rem .75rem;">Year end</a>
    <a href="lp-grants-manage.php" style="font-size:.78rem;font-weight:700;color:var(--primary);text-decoration:none;background:var(--accent);border:1px solid #b8ddc5;border-radius:6px;padding:.3rem .75rem;">✏ Edit budgets</a>
    <?php endif; ?>
    <?php else: ?>
    <span style="font-size:.78rem;color:var(--gray-500);">Past year &mdash; read only</span>
    <?php endif; ?>
  </div>
  <div class="grant-grid">
    <?php foreach ($grantSum as $g):
      $pct      = $g['pct'];
      $class    = $pct >= 100 ? 'over' : ($pct >= 80 ? 'warn' : '');
      $hasSpend = $g['spent'] > 0;
      $sentOk   = $hasSpend && $g['outstanding_count'] === 0 && $g['submission'];
      $needsSub = $hasSpend && $g['outstanding_count'] > 0;
    ?>
    <?php
      /* The release-time grant keeps its real detail on its own page — the
       * days, who was released, the district invoices and the scanned bill —
       * and that page had no way in except a small button further down, so
       * the obvious thing to click did nothing. An anchor rather than an
       * onclick: it is navigation, so it should be keyboard-reachable and
       * open in a new tab if somebody wants that.
       */
      /* Only for somebody who can open the page. lp-dashboard is President
       * or Treasurer; lp-releasetime.php is President only, so a Treasurer
       * clicking this would have been bounced to the member dashboard. The
       * sibling button above is gated the same way. */
      /* The flag, not the money: before the first invoice is entered the
       * figure is 0.00, and that is exactly when somebody needs the link in
       * order to enter one. */
      $isRt   = !empty($g['is_rt']);
      $rtCard = $isRt && execIsAdmin($member['email']);
    ?>
    <?php if ($rtCard): ?>
    <?php // Carrying the year, or the card's figures and the page's days
          // would be from different school years. ?>
    <a class="grant-card is-link" href="lp-releasetime.php?year=<?= (int)$year ?>">
    <?php else: ?>
    <?php /* No modal for the release time grant even when it is not a link.
             Its money is district invoices, and the modal lists vouchers and
             direct payments — a Treasurer clicking "$4,086.75 spent" would
             get an empty box and no way to the real detail. */
          $modal = !empty($grantExpenses[$g['id']]) && !$isRt; ?>
    <div class="grant-card <?= $modal ? 'has-spend' : '' ?>"
         <?= $modal ? 'onclick="openGrantModal('.$g['id'].')" title="Click to view transactions"' : '' ?>>
    <?php endif; ?>
      <div class="name"><?= htmlspecialchars($g['name']) ?></div>
      <?php if ($sentOk): ?>
      <div class="bctf-status bctf-status-ok">✓ Sent to BCTF — <?= date('M j, Y', strtotime($g['submission']['submitted_at'])) ?></div>
      <?php elseif ($needsSub): ?>
      <div class="bctf-status bctf-status-due">⚠ Not yet sent to BCTF</div>
      <?php endif; ?>
      <div class="bar-wrap">
        <div class="bar <?= $class ?>" style="width:<?= min(100, $pct) ?>%;"></div>
      </div>
      <div class="nums">
        <span class="spent-lbl">$<?= number_format($g['spent'],2) ?> spent</span>
        <?php if ($g['remaining'] < 0): ?>
        <span class="rem-lbl over">&minus;$<?= number_format(-$g['remaining'],2) ?> left</span>
        <?php else: ?>
        <span class="rem-lbl <?= $class ?>">$<?= number_format($g['remaining'],2) ?> left</span>
        <?php endif; ?>
      </div>
      <?php /* Those invoices are entered in one place, so money reaching this
               grant from both sides means the same bill has been recorded
               twice and the figure above is too high. Shown only then. */ ?>
      <?php if (!empty($g['spent_rt']) && ($g['spent_vouchers'] + $g['spent_direct']) > 0): ?>
      <div class="bctf-status bctf-status-due">&#9888; $<?= number_format($g['spent_rt'], 2) ?>
        of this is release time invoices, and $<?= number_format($g['spent_vouchers'] + $g['spent_direct'], 2) ?>
        came from Expenses &mdash; check it is not the same bill twice.</div>
      <?php endif; ?>
      <?php if ($rtCard): ?>
      <span class="view-link">Days, invoices and the bill →</span>
      <?php elseif ($modal): ?>
      <span class="view-link">View transactions →</span>
      <?php endif; ?>
    <?= $rtCard ? '</a>' : '</div>' ?>
    <?php endforeach; ?>
  </div>

  <!-- ── Direct expenses ──────────────────────────────────────────────────
       Money the union paid straight out — a cheque to a speaker, a venue
       deposit — that never reaches a President's voucher but still spends the
       grant. Recorded here so the grant total is the real one. -->
  <?php // Adding is retired: everything goes through the expense portal, so a
        // payment to somebody outside the union is a voucher with two signatures
        // rather than a line typed in afterwards.
        //
        // What was already logged stays, here and in the year's figures — real
        // money really went, and dropping it would make the grant totals and the
        // BCTF claim read low. History, not an entry point.
        //
        // $canUnlog carries the one thing still possible: clearing a mistaken
        // row, and only on the open year, because a closed year may already be
        // archived. Shown for a past year too, just read-only. ?>
  <?php if ($directExp): ?>
  <?php $canUnlog = $isCurrent && !lpYearIsClosed($year) && lpCanRecordDirect($member['email']); ?>
  <details class="direct-box">
    <summary>Payments logged before the portal<?php
      ?> <span class="direct-count"><?= count($directExp) ?> recorded</span></summary>
    <p class="direct-retired">
      These were entered by hand before everything went through the expense portal.
      They still count against their grant or budget line, so the year's figures and the
      BCTF claim are unchanged. Nothing new can be added here &mdash; to pay somebody
      else, start a voucher and tick &ldquo;Pay member or vendor&rdquo;,
      and it gets two signatures before the money moves.
    </p>


    <table class="direct-table">
      <thead><tr><th>Date</th><th>Paid to</th><th>Counts against</th><th class="r">Amount</th><th></th><th></th></tr></thead>
      <tbody>
        <?php foreach ($directExp as $d): ?>
        <tr>
          <td><?= $d['spent_on'] ? date('M j, Y', strtotime($d['spent_on'])) : '—' ?></td>
          <td>
            <strong><?= htmlspecialchars($d['payee']) ?></strong>
            <?php if ($d['description']): ?><span class="muted"> · <?= htmlspecialchars($d['description']) ?></span><?php endif; ?>
            <?php if ($d['cheque_ref']): ?><span class="muted"> · <?= htmlspecialchars($d['cheque_ref']) ?></span><?php endif; ?>
          </td>
          <td class="muted"><?= htmlspecialchars($d['grant_name'] ?: ($d['budget_line_name'] ?: '—')) ?></td>
          <td class="r">$<?= number_format((float)$d['amount'], 2) ?></td>
          <td>
            <?php if ($d['receipt_path']): ?>
              <a href="lp-receipt.php?f=<?= urlencode($d['receipt_path']) ?>" target="_blank" rel="noopener">Receipt</a>
            <?php else: ?><span class="muted">no receipt</span><?php endif; ?>
          </td>
          <td class="r">
            <?php if ($canUnlog): ?>
            <form method="POST" action="lp-direct-action.php" style="display:inline;"
                  onsubmit="return confirm('Remove this payment from the total? The receipt file is kept.');">
              <?= csrfField() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="year" value="<?= (int)$year ?>">
              <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
              <button type="submit" class="direct-del">Remove</button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </details>
  <?php endif; ?>

  <!-- Vouchers -->
  <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:.85rem;flex-wrap:wrap;gap:.5rem;">
    <p class="section-title" style="margin:0;">Expense Vouchers</p>
    <?php if ($vtRows): ?>
    <div class="vt-filters" id="vtFilters" role="group" aria-label="Show">
      <button type="button" class="vt-chip" data-kind="" aria-pressed="true">All<span class="n"><?= count($vtRows) ?></span></button>
      <?php foreach ($vtKinds as $k => $lbl): ?>
      <button type="button" class="vt-chip" data-kind="<?= $k ?>" aria-pressed="false"><?= htmlspecialchars($lbl) ?><span class="n"><?= $vtCount[$k] ?></span></button>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>

  <?php if (!$vtRows): ?>
  <div class="empty-state">
    No vouchers yet.
    <?php if ($canCreate): ?>
    <br><a href="lp-voucher-new.php" style="color:var(--primary);font-weight:700;">Create your first voucher →</a>
    <?php endif; ?>
  </div>
  <?php else: ?>
  <div class="vt-wrap">
  <table class="vtable" id="vtable">
    <thead>
      <tr>
        <th data-key="date" aria-sort="descending"><button type="button">Date</button></th>
        <th data-key="kind"><button type="button">Type</button></th>
        <th data-key="title"><button type="button">Voucher</button></th>
        <th data-key="who"><button type="button">Payee / claimant</button></th>
        <th data-key="amount" class="r"><button type="button">Amount</button></th>
        <th data-key="status"><button type="button">Status</button></th>
        <th aria-label="Actions"></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($vtRows as $r): $ts = strtotime($r['date']) ?: 0; ?>
      <tr data-kind="<?= $r['kind'] ?>" data-href="<?= htmlspecialchars($r['href']) ?>"
          data-date="<?= $ts ?>" data-title="<?= htmlspecialchars(mb_strtolower($r['title'])) ?>"
          data-who="<?= htmlspecialchars(mb_strtolower($r['who'])) ?>" data-amount="<?= $r['amount'] ?>"
          data-status="<?= $r['status']['order'] ?>">
        <td class="nowrap"><?= $ts ? date('M j, Y', $ts) : '' ?></td>
        <td><span class="vt-kind"><?= $vtShort[$r['kind']] ?></span></td>
        <td>
          <?php if ($r['ref'] !== ''): ?><span class="vt-ref"><?= htmlspecialchars($r['ref']) ?></span><?php endif; ?>
          <a class="vt-title" href="<?= htmlspecialchars($r['href']) ?>"><?= htmlspecialchars($r['title']) ?></a>
        </td>
        <td><?= htmlspecialchars($r['who']) ?></td>
        <td class="r"><span class="vt-amt">$<?= number_format($r['amount'], 2) ?></span></td>
        <td><span class="vt-badge" style="background:<?= $r['status']['bg'] ?>;color:<?= $r['status']['fg'] ?>;"><?= htmlspecialchars($r['status']['label']) ?></span></td>
        <td class="r">
          <?php if ($r['delete']): ?>
          <form method="POST" action="lp-voucher-view.php?id=<?= $r['delete'] ?>" style="display:inline;" onsubmit="return confirm('Permanently delete this draft voucher and all its expenses? This cannot be undone.')">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="delete">
            <button type="submit" class="vt-del">Delete</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      <tr class="vt-none" hidden><td colspan="7">None of this type.</td></tr>
    </tbody>
  </table>
  </div>
  <?php endif; ?>

  <!-- Budget line summary -->
  <?php if ($activeBl): ?>
  <p class="section-title" style="margin-top:.5rem;">BVTU Budget Lines — Spending to Date</p>
  <table class="budget-table">
    <thead>
      <tr>
        <th>Budget Line</th>
        <th class="r">Budget</th>
        <th class="r">Spent</th>
        <th class="r">Remaining</th>
        <th class="r">% Used</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($activeBl as $b):
        $rem   = $b['budget'] - $b['spent'];
        $remCls = $rem < 0 ? 'neg' : 'pos';
      ?>
      <tr>
        <td><?= htmlspecialchars($b['name']) ?></td>
        <td class="r"><?= $b['budget'] > 0 ? '$'.number_format($b['budget'],2) : '—' ?></td>
        <td class="r spent"><?= $b['spent'] > 0 ? '$'.number_format($b['spent'],2) : '—' ?></td>
        <td class="r rem <?= $remCls ?>"><?= $b['budget'] > 0 ? '$'.number_format($rem,2) : '—' ?></td>
        <td class="r"><?= $b['pct'] > 0 ? $b['pct'].'%' : '—' ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

</div>

<!-- Grant drill-down modal -->
<div class="gmodal-backdrop" id="gmodal-backdrop" onclick="closeGrantModal(event)">
  <div class="gmodal" onclick="event.stopPropagation()">
    <div class="gmodal-head">
      <div>
        <h2 id="gmodal-title">Grant</h2>
        <div class="sub" id="gmodal-sub"></div>
      </div>
      <button class="gmodal-close" onclick="closeGrantModal()">&times;</button>
    </div>
    <div class="gmodal-body">
      <div style="overflow-x:auto;">
        <table class="gtable">
          <thead>
            <tr>
              <th title="Counts toward the grant">Counts</th>
              <th>Date</th>
              <th>Voucher</th>
              <th>Description</th>
              <th class="r">km</th>
              <th class="r">Travel $</th>
              <th class="r">Meals $</th>
              <th class="r">Gifts $</th>
              <th class="r">Misc $</th>
              <th class="r">Office $</th>
              <th class="r">Phone $</th>
              <th class="r">Total</th>
            </tr>
          </thead>
          <tbody id="gmodal-rows"></tbody>
        </table>
        <div id="gmodal-empty" class="gmodal-empty" style="display:none;">No expenses for this grant yet.</div>
      </div>
    </div>
    <div class="gmodal-submission" id="gmodal-submission">
      <div class="gsub-status" id="gsub-status"></div>
      <form method="POST" action="lp-grant-action.php" id="gsub-form" style="display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;">
        <?= csrfField() ?>
        <input type="hidden" name="grant_id" id="gsub-grant-id" value="">
        <input type="hidden" name="action" id="gsub-action" value="mark_submitted">
        <input type="hidden" name="redirect" value="lp-dashboard.php">
        <input type="text" name="note" id="gsub-note" class="gsub-note" placeholder="Optional note (e.g. confirmation #)">
        <button type="submit" class="btn btn-primary" id="gsub-btn" style="padding:.4rem .9rem;font-size:.82rem;">Mark as Submitted to BCTF</button>
      </form>
    </div>
    <div class="gmodal-foot">
      <span class="total-line" id="gmodal-count"></span>
      <div style="display:flex;align-items:center;gap:1rem;">
        <a id="gmodal-export" class="btn btn-outline" style="padding:.4rem .9rem;font-size:.82rem;" href="#" target="_blank">⬇ Export Receipts (ZIP)</a>
        <span class="total-amt" id="gmodal-total"></span>
      </div>
    </div>
  </div>
</div>

<script>
const GRANT_EXPENSES = <?= $grantExpensesJson ?>;
const GRANT_META     = <?= $grantSumJson ?>;
// The open year only, and only for the grant tools' own gate.
const GRANT_CAN_TICK = <?= ($isCurrent && !lpYearIsClosed($year) && execIsAdmin($member['email'])) ? 'true' : 'false' ?>;

/* Saved at once, then the page reloads onto the same list, so the card, the
 * totals and the BCTF status all come from the server rather than being
 * patched up here and drifting from it. */
function setGrantCounted(grantId, ref, box) {
    box.disabled = true;
    const fd = new FormData();
    fd.append('action', 'set_counted');
    fd.append('grant_id', grantId);
    fd.append('expense', ref);
    fd.append('counted', box.checked ? '1' : '0');
    fd.append('csrf_token', document.querySelector('#gsub-form [name="csrf_token"]').value);
    fetch('lp-grant-action.php', { method: 'POST', body: fd, credentials: 'same-origin',
                                   headers: { 'Accept': 'application/json' } })
        .then(r => r.json())
        .then(d => {
            if (!d || !d.ok) throw new Error((d && d.error) || 'Not saved.');
            const u = new URL(location.href);
            u.searchParams.set('grant', grantId);
            location.replace(u.toString());
        })
        .catch(err => {
            box.checked = !box.checked;
            box.disabled = false;
            alert(err.message || 'Not saved.');
        });
}

function fmt2(n) { return '$' + parseFloat(n||0).toFixed(2); }
function fmtDate(d) {
    if (!d) return '—';
    const p = d.split('-');
    const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    return months[parseInt(p[1])-1] + ' ' + parseInt(p[2]) + ', ' + p[0];
}

function openGrantModal(grantId) {
    const meta = GRANT_META.find(g => g.id == grantId);
    const rows = GRANT_EXPENSES[grantId] || [];

    document.getElementById('gmodal-title').textContent = meta ? meta.name : 'Grant';
    document.getElementById('gmodal-sub').textContent   = meta
        ? '$' + parseFloat(meta.spent).toFixed(2) + ' spent of $' + parseFloat(meta.budget).toFixed(2) + ' budget'
        : '';

    const hasReceipts = rows.some(e => e.receipt_path);
    const exportLink  = document.getElementById('gmodal-export');
    exportLink.href = 'lp-export-receipts.php?grant_id=' + grantId;
    exportLink.style.display = hasReceipts ? 'inline-flex' : 'none';

    // BCTF submission status
    const statusEl = document.getElementById('gsub-status');
    const noteEl   = document.getElementById('gsub-note');
    const actionEl = document.getElementById('gsub-action');
    const btnEl    = document.getElementById('gsub-btn');
    document.getElementById('gsub-grant-id').value = grantId;
    noteEl.value = '';

    if (!meta || meta.spent <= 0) {
        statusEl.className = 'gsub-status';
        statusEl.textContent = '';
        noteEl.style.display = 'none';
        btnEl.style.display = 'none';
    } else {
        actionEl.value = 'mark_submitted';
        noteEl.style.display = '';
        btnEl.style.display = '';

        if (meta.outstanding_count === 0 && meta.submission) {
            const d = new Date(meta.submission.submitted_at.replace(' ', 'T'));
            statusEl.className = 'gsub-status ok';
            statusEl.innerHTML = '✓ Sent to BCTF on ' + d.toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric'})
                + ' by ' + escH(meta.submission.submitted_by_name)
                + (meta.submission.note ? ' — "' + escH(meta.submission.note) + '"' : '')
                + ' &nbsp;<button type="button" class="gsub-undo" onclick="undoGrantSubmission()">Undo</button>';
            btnEl.textContent = 'Re-mark as Submitted';
        } else if (meta.submission) {
            statusEl.className = 'gsub-status due';
            statusEl.textContent = '⚠ ' + meta.outstanding_count + ' new receipt' + (meta.outstanding_count != 1 ? 's' : '')
                + ' ($' + parseFloat(meta.outstanding_total).toFixed(2) + ') since last submission';
            btnEl.textContent = 'Mark as Submitted to BCTF';
        } else {
            statusEl.className = 'gsub-status due';
            statusEl.textContent = '⚠ Not yet sent to BCTF';
            btnEl.textContent = 'Mark as Submitted to BCTF';
        }
    }

    const tbody  = document.getElementById('gmodal-rows');
    const empty  = document.getElementById('gmodal-empty');
    tbody.innerHTML = '';

    if (!rows.length) {
        empty.style.display = 'block';
        document.getElementById('gmodal-count').textContent = '';
        document.getElementById('gmodal-total').textContent = '';
    } else {
        empty.style.display = 'none';
        let grandTotal = 0, outCount = 0, outTotal = 0;
        rows.forEach(e => {
            const rowTotal = (parseFloat(e.travel_amt)||0) + (parseFloat(e.meals)||0)
                           + (parseFloat(e.gifts)||0)     + (parseFloat(e.misc)||0)
                           + (parseFloat(e.office)||0)    + (parseFloat(e.phone)||0);
            const counted = !parseInt(e.grant_excluded || 0, 10);
            if (counted) grandTotal += rowTotal; else { outCount++; outTotal += rowTotal; }

            const vNum = e.voucher_number ? '#' + e.voucher_number + ' — ' : '';
            const vLabel = vNum + e.voucher_name;

            const statusBadge = e.voucher_status === 'draft'
                ? '<span style="font-size:.65rem;font-weight:700;background:#f1f5f9;color:#64748b;border-radius:4px;padding:.1rem .35rem;margin-left:.4rem;">draft</span>'
                : '';

            const tr = document.createElement('tr');
            if (!counted) tr.className = 'g-out';
            tr.innerHTML =
                '<td style="text-align:center;"><input type="checkbox"' + (counted ? ' checked' : '') +
                    (GRANT_CAN_TICK ? '' : ' disabled') +
                    ' title="Counts toward the grant" onchange="setGrantCounted(' + grantId + ', \'' +
                    escH(String(e.id)) + '\', this)"></td>' +
                '<td style="white-space:nowrap;">' + fmtDate(e.expense_date) + '</td>' +
                // A direct payment has no voucher to open, so it is named, not linked.
                '<td>' + (e.voucher_id
                    ? '<a class="voucher-link" href="lp-voucher-view.php?id=' + e.voucher_id +
                      '" target="_blank">' + escH(vLabel) + ' ↗</a>'
                    : '<span class="voucher-link" style="text-decoration:none;cursor:default;">' +
                      escH(vLabel) + '</span>') + statusBadge + '</td>' +
                '<td>' + escH(e.description || '—') + '</td>' +
                '<td class="r">' + (parseFloat(e.travel_km) > 0 ? parseFloat(e.travel_km).toFixed(1) : '') + '</td>' +
                '<td class="r">' + (parseFloat(e.travel_amt) > 0 ? fmt2(e.travel_amt) : '') + '</td>' +
                '<td class="r">' + (parseFloat(e.meals)      > 0 ? fmt2(e.meals)      : '') + '</td>' +
                '<td class="r">' + (parseFloat(e.gifts)      > 0 ? fmt2(e.gifts)      : '') + '</td>' +
                '<td class="r">' + (parseFloat(e.misc)       > 0 ? fmt2(e.misc)       : '') + '</td>' +
                '<td class="r">' + (parseFloat(e.office)     > 0 ? fmt2(e.office)     : '') + '</td>' +
                '<td class="r">' + (parseFloat(e.phone)      > 0 ? fmt2(e.phone)      : '') + '</td>' +
                '<td class="r bold gamt">' + fmt2(rowTotal) + '</td>';
            tbody.appendChild(tr);
        });

        document.getElementById('gmodal-count').textContent = rows.length + ' transaction' + (rows.length !== 1 ? 's' : '')
            + (outCount ? ' \u00b7 ' + outCount + ' not counted (' + fmt2(outTotal) + ')' : '');
        document.getElementById('gmodal-total').textContent = fmt2(grandTotal);
    }

    document.getElementById('gmodal-backdrop').classList.add('open');
    document.body.style.overflow = 'hidden';
}

function closeGrantModal(e) {
    if (e && e.target !== document.getElementById('gmodal-backdrop')) return;
    document.getElementById('gmodal-backdrop').classList.remove('open');
    document.body.style.overflow = '';
}

function escH(s) {
    return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function undoGrantSubmission() {
    if (!confirm('Undo the most recent "Submitted to BCTF" record for this grant?')) return;
    document.getElementById('gsub-action').value = 'unmark_submitted';
    document.getElementById('gsub-form').submit();
}

(function () {
    const g = new URLSearchParams(location.search).get('grant');
    if (g && GRANT_EXPENSES[g]) openGrantModal(parseInt(g, 10));
})();

// Voucher table: sort by any column, show one type at a time; both kept per browser.
(function () {
    const table = document.getElementById('vtable');
    if (!table) return;
    const body  = table.tBodies[0];
    const none  = body.querySelector('.vt-none');
    const rows  = Array.from(body.querySelectorAll('tr[data-href]'));
    const chips = Array.from(document.querySelectorAll('#vtFilters .vt-chip'));
    const KEY   = 'bvtu.voucherTable';
    const kindOrder = { president: 0, member: 1, vendor: 2 };
    const numeric = { date: 1, amount: 1, status: 1 };
    let state = { key: 'date', dir: 'desc', kind: '' };
    try { Object.assign(state, JSON.parse(localStorage.getItem(KEY) || '{}')); } catch (e) {}
    if (!table.querySelector('th[data-key="' + state.key + '"]')) state.key = 'date';
    if (state.dir !== 'asc') state.dir = 'desc';
    if (!chips.some(c => c.dataset.kind === state.kind)) state.kind = '';

    function val(tr, key) {
        if (key === 'kind') return kindOrder[tr.dataset.kind];
        return numeric[key] ? parseFloat(tr.dataset[key]) || 0 : tr.dataset[key];
    }
    function render() {
        const sign = state.dir === 'asc' ? 1 : -1;
        rows.sort((a, b) => {
            const x = val(a, state.key), y = val(b, state.key);
            const c = typeof x === 'string' ? x.localeCompare(y) : x - y;
            // Ties fall back to newest first, so a sorted group still reads in date order.
            return c ? c * sign : parseFloat(b.dataset.date) - parseFloat(a.dataset.date);
        });
        let shown = 0;
        rows.forEach(tr => {
            tr.hidden = state.kind !== '' && tr.dataset.kind !== state.kind;
            if (!tr.hidden) shown++;
            body.insertBefore(tr, none);
        });
        none.hidden = shown > 0;
        table.querySelectorAll('th[data-key]').forEach(th => {
            if (th.dataset.key === state.key) th.setAttribute('aria-sort', state.dir === 'asc' ? 'ascending' : 'descending');
            else th.removeAttribute('aria-sort');
        });
        chips.forEach(c => c.setAttribute('aria-pressed', c.dataset.kind === state.kind ? 'true' : 'false'));
        try { localStorage.setItem(KEY, JSON.stringify(state)); } catch (e) {}
    }
    table.querySelectorAll('th[data-key] button').forEach(btn => btn.addEventListener('click', () => {
        const key = btn.parentElement.dataset.key;
        if (state.key === key) state.dir = state.dir === 'asc' ? 'desc' : 'asc';
        else { state.key = key; state.dir = numeric[key] && key !== 'status' ? 'desc' : 'asc'; }
        render();
    }));
    chips.forEach(c => c.addEventListener('click', () => { state.kind = c.dataset.kind; render(); }));
    body.addEventListener('click', e => {
        if (e.target.closest('a, button, form, input')) return;
        const tr = e.target.closest('tr[data-href]');
        if (tr && !(window.getSelection && String(window.getSelection()))) location.href = tr.dataset.href;
    });
    render();
})();

document.addEventListener('keydown', e => { if (e.key === 'Escape') { document.getElementById('gmodal-backdrop').classList.remove('open'); document.body.style.overflow = ''; } });
</script>
</body>
</html>
