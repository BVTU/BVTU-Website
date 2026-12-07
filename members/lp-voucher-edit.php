<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/prod-db.php';
require_once __DIR__ . '/lp-db.php';
require_once __DIR__ . '/lp-dupes.php';
require_once __DIR__ . '/exec-db.php';
// The pre-submit checks. This page has a Submit for Approval button, so it
// needs to be able to say what the checks found.
require_once __DIR__ . '/lp-checks.php';
requireLogin();

$member = getMember();
// Named outright: the page calls expIsVP()/expIsPresident() directly, and
// relying on lp-db.php's function-level require to have fired first makes that
// work only as long as nobody reorders the calls above.
require_once __DIR__ . '/exp-db.php';
lpEnsureTables();
/* The duplicate-reminder columns, before anything writes to them. The save
 * below deletes this voucher's rows and re-inserts them, so a missing column
 * would throw between the two and take the voucher's expenses with it. */
lpDupeEnsureColumns();
lpEnsureApprovalColumns();

$id = (int)($_GET['id'] ?? 0);
if (!$id) { header('Location: lp-dashboard.php'); exit; }

$voucher = lpGetVoucher($id);
if (!$voucher) { header('Location: lp-dashboard.php'); exit; }

$isOwner    = $voucher['submitted_by_email'] === $member['email'];
$isAdmin    = execIsAdmin($member['email']);
$isReviewer = lpCanReview($member['email']);
$isTreasurer = lpCanSign1($member['email']);   // signer 1; labels the read-only banner
if (!$isOwner && !prodIsExec($member['email']) && !$isReviewer) {
    header('Location: lp-dashboard.php');
    exit;
}

$grants      = lpGetGrants();
$budgetLines = lpGetBudgetLines();
$mileageRate = (float)($voucher['mileage_rate'] ?: LP_MILEAGE_RATE);
$errors      = [];
$saved       = false;

// Reviewers (treasurer/VP) see the voucher read-only — they approve via approvals.php
$readOnly = $isReviewer && !$isOwner;

// The voucher form saves expenses and can submit for approval, which
// emails the Treasurer. Same transition the view page protects.
if ($_SERVER['REQUEST_METHOD'] === 'POST') csrfCheck();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $readOnly) {
    header('Location: approvals.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $voucherName = trim($_POST['voucher_name'] ?? '');
    $voucherNum  = trim($_POST['voucher_number'] ?? '');
    $notes       = trim($_POST['notes'] ?? '');

    $expIds      = $_POST['exp_id']        ?? [];
    $dates       = $_POST['expense_date']  ?? [];
    $descs       = $_POST['description']   ?? [];
    $travelKms   = $_POST['travel_km']     ?? [];
    $travelAmts  = $_POST['travel_amt']    ?? [];
    $meals       = $_POST['meals']         ?? [];
    $gifts       = $_POST['gifts']         ?? [];
    $misc        = $_POST['misc']          ?? [];
    $office      = $_POST['office']        ?? [];
    $phone       = $_POST['phone']         ?? [];
    $receiptPath = $_POST['receipt_path']  ?? [];
    $receiptXtra = $_POST['receipt_extra'] ?? [];
    $receiptOrig = $_POST['receipt_orig']  ?? [];
    $grantIds    = $_POST['grant_id']      ?? [];
    $blIds       = $_POST['budget_line_id']?? [];
    $expNotes    = $_POST['exp_notes']     ?? [];
    // The fingerprint behind the duplicate reminder. The scanner read these off
    // the receipt and the editor has been holding them in the browser only.
    $scanVendors = $_POST['scan_vendor'] ?? [];
    $scanDates   = $_POST['scan_date']   ?? [];
    $scanTotals  = $_POST['scan_total']  ?? [];
    $scanAlts    = $_POST['scan_alt']    ?? [];

    if (!$voucherName) $errors[] = 'Please enter a voucher name.';

    $hasRow = false;
    foreach ($descs as $d) { if (trim($d)) { $hasRow = true; break; } }
    if (!$hasRow) $errors[] = 'Please add at least one expense.';

    // The payee, validated up here with the other checks. Sitting below the
    // `if (!$errors)` gate it could add an error that nothing read: the
    // expenses still saved and the voucher still went off for approval, as a
    // self-reimbursement, with the message never shown.
    // Gated on the voucher's real status, not on what the form chose to render,
    // so a stale page or a hand-made POST cannot redirect a payment that has
    // already gone for signature.
    $payeeWritable = lpPayeeEditable($voucher);
    $payeeName = $payeeEmail = '';
    if ($payeeWritable && !empty($_POST['pay_vendor'])) {
        $payeeName  = trim($_POST['payee_name']  ?? '');
        $payeeEmail = trim($_POST['payee_email'] ?? '');
        if ($payeeName === '') $errors[] = 'Please say who to pay.';
        if ($payeeEmail === '') {
            $errors[] = 'Please give their e-transfer address.';
        } elseif (!filter_var($payeeEmail, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'That e-transfer address does not look right.';
        } elseif (strcasecmp($payeeEmail, (string)$voucher['submitted_by_email']) === 0) {
            $errors[] = 'That is the submitter\'s own address — untick "Pay member or vendor" '
                      . 'to claim this back instead.';
        } elseif (strcasecmp($payeeEmail, (string)($member['email'] ?? '')) === 0) {
            // An exec editing somebody else's draft could otherwise name their
            // own address as the vendor. The signing guard would stop them
            // signing it, but the other two officers would be approving a
            // payment to the person who typed it in.
            $errors[] = 'That is your own address — you cannot make yourself the payee '
                      . 'on someone else\'s voucher.';
        }
    }

    if (!$errors) {
        $db = getDB();

        // Update voucher header
        $db->prepare("UPDATE lp_vouchers SET voucher_number=?, name=?, notes=? WHERE id=?")
           ->execute([$voucherNum ?: null, $voucherName, $notes ?: null, $id]);

        if ($payeeWritable) {
            $db->prepare("UPDATE lp_vouchers SET payee_name=?, payee_email=? WHERE id=?")
               ->execute([$payeeName, $payeeEmail, $id]);
        }

        // Collect IDs being kept
        $keptIds = array_filter(array_map('intval', $expIds));

        // Delete rows that were removed
        if ($keptIds) {
            $placeholders = implode(',', array_fill(0, count($keptIds), '?'));
            $db->prepare("DELETE FROM lp_expenses WHERE voucher_id=? AND id NOT IN ($placeholders)")
               ->execute(array_merge([$id], $keptIds));
        } else {
            $db->prepare("DELETE FROM lp_expenses WHERE voucher_id=?")->execute([$id]);
        }

        $upd = $db->prepare(
            "UPDATE lp_expenses SET expense_date=?, description=?, travel_km=?, travel_amt=?,
             meals=?, gifts=?, misc=?, office=?, phone=?,
             receipt_path=?, receipt_filename=?, receipt_extra=?,
             grant_id=?, budget_line_id=?, notes=?, sort_order=?,
             receipt_sha256=?, scan_vendor=?, scan_date=?, scan_total=?,
             scan_alt_totals=?
             WHERE id=? AND voucher_id=?"
        );
        $ins = $db->prepare(
            "INSERT INTO lp_expenses
             (voucher_id, expense_date, description, travel_km, travel_amt,
              meals, gifts, misc, office, phone,
              receipt_path, receipt_filename, receipt_extra,
              grant_id, budget_line_id, notes, sort_order,
              receipt_sha256, scan_vendor, scan_date, scan_total, scan_alt_totals)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
        );

        foreach ($descs as $i => $desc) {
            $isEmpty = !trim($desc) && !((float)($travelAmts[$i]??0)+(float)($meals[$i]??0)+
                (float)($gifts[$i]??0)+(float)($misc[$i]??0)+
                (float)($office[$i]??0)+(float)($phone[$i]??0));
            if ($isEmpty) continue;

            $km   = (float)($travelKms[$i]  ?? 0);
            $tAmt = (float)($travelAmts[$i] ?? 0);
            if ($km > 0 && $tAmt == 0) $tAmt = round($km * $mileageRate, 2);

            $params = [
                $dates[$i]   ?: null,
                trim($desc),
                $km,
                $tAmt,
                round((float)($meals[$i]  ?? 0), 2),
                round((float)($gifts[$i]  ?? 0), 2),
                round((float)($misc[$i]   ?? 0), 2),
                round((float)($office[$i] ?? 0), 2),
                round((float)($phone[$i]  ?? 0), 2),
                ($receiptPath[$i] ?? '') ?: null,
                ($receiptOrig[$i] ?? '') ?: null,
                /* Receipts after the first, as the browser posted them. Read
                 * back through json_decode and re-encoded so a hand-made POST
                 * cannot put arbitrary text in the column, and so a row that
                 * posts nothing stores NULL rather than an empty string. */
                lpRowExtraEncode(array_merge(
                    [['path' => (string)($receiptPath[$i] ?? ''), 'name' => '']],
                    (function ($raw) {
                        $list = json_decode((string)$raw, true);
                        if (!is_array($list)) return [];
                        $out = [];
                        foreach ($list as $r) {
                            if (!is_array($r)) continue;
                            $path = trim((string)($r['path'] ?? ''));
                            if ($path === '') continue;
                            $out[] = ['path' => basename($path),
                                      'name' => mb_substr(trim((string)($r['name'] ?? '')), 0, 255)];
                        }
                        return $out;
                    })($receiptXtra[$i] ?? '')
                )),
                ($grantIds[$i] ?? '') ?: null,
                ($blIds[$i]    ?? '') ?: null,
                ($expNotes[$i] ?? '') ?: null,
                $i,
            ];

            /* The hash is read off the file on disk, never taken from the
             * browser: a client-supplied hash proves nothing about the bytes
             * that were actually stored. */
            list($sv, $sdt, $stot) = lpDupeScanFields(
                $scanVendors[$i] ?? null, $scanDates[$i] ?? null, $scanTotals[$i] ?? 0
            );
            $params[] = lpDupeHashForSave($receiptPath[$i] ?? null);
            $params[] = $sv;
            $params[] = $sdt;
            $params[] = $stot;
            $params[] = lpDupeAltTotals($scanAlts[$i] ?? '');

            $existingId = (int)($expIds[$i] ?? 0);
            if ($existingId && in_array($existingId, $keptIds)) {
                /* Unticked from one grant is not unticked from the next: a
                 * line moved to another grant counts there in full. Cleared
                 * before the update, which is what changes grant_id. */
                lpEnsureGrantExclusion();
                $db->prepare("UPDATE lp_expenses SET grant_excluded=0, grant_counted_at=NULL
                               WHERE id=? AND voucher_id=? AND NOT (grant_id <=> ?)")
                   ->execute([$existingId, $id, ($grantIds[$i] ?? '') ?: null]);
                $upd->execute(array_merge($params, [$existingId, $id]));
            } else {
                $ins->execute(array_merge([$id], $params));
            }
        }
        $saved = true;

        // Submit for approval (saves first, then submits)
        if (!empty($_POST['_submit_for_approval'])) {
            lpEnsureApprovalColumns();
            $freshExpenses = lpGetExpenses($id);
            if (count($freshExpenses) > 0) {
                $freshVoucher = lpGetVoucher($id);

                /* Checked here, against the rows that were just written. The
                 * card at the top of the page and the dialog on the button
                 * were both built when the page loaded, so adding a line with
                 * no receipt and pressing Submit sent the voucher with no
                 * warning at all — this button saves and submits in one go,
                 * and what it saved is not what either of them had seen. On
                 * the way back the page re-reads the rows, so the card then
                 * lists what is actually there.
                 *
                 * It stops at the first attempt only. Plenty of findings turn
                 * out to be fine, so a second press goes through; refusing
                 * outright would leave a voucher that could never be filed. */
                $fresh = lpReviewVoucher($freshVoucher, $freshExpenses);
                $stamp = lpReviewStamp($freshVoucher, $freshExpenses);
                /* The acknowledgement has to name the rows it acknowledges. A
                 * bare flag in the URL was carried in the form from page load,
                 * so editing a line on the needs_check page and pressing
                 * Submit anyway sent rows the check had never seen — and any
                 * bookmarked or back-buttoned ?needs_check=1 skipped the first
                 * check outright. */
                /* Bounded. A mismatch means the rows moved since the check,
                 * which is exactly when to check again — but if the stamp
                 * will not settle, because some future save churns row ids,
                 * the alternative to a bound is a voucher that can never be
                 * submitted at all. Two rounds, then it goes. */
                $tries = (int)($_POST['_tries'] ?? 0);
                if ($fresh['findings']
                    && (string)($_POST['_checked'] ?? '') !== $stamp
                    && $tries < 2) {
                    header('Location: lp-voucher-edit.php?id=' . $id
                         . '&needs_check=' . $stamp . '&t=' . ($tries + 1));
                    exit;
                }

                $total = array_sum(array_map('lpRowTotal', $freshExpenses));
                lpSubmitVoucher($id);
                lpEmailSubmitted($freshVoucher, $total);
                header('Location: lp-voucher-edit.php?id=' . $id . '&submitted=1');
                exit;
            }
        }
    }
}

// Reload expenses (fresh after save or on GET)
$expenses = lpGetExpenses($id);
$receiptCount = count(array_filter($expenses, function ($e) {
    return !empty($e['receipt_path']);
}));
// Reload voucher header in case it was updated
$voucher = lpGetVoucher($id);

/* After the reload, so fixing something and saving makes the finding go away
 * rather than sitting there contradicting the rows on screen. */
$review = lpReviewVoucher($voucher, $expenses);
$revFix = false;   // this IS the fixing page
/* Worked out once, up here, because the banner near the top of the page and
 * the button at the bottom have to agree about it. */
$revAckBanner = ($_GET['needs_check'] ?? '') === lpReviewStamp($voucher, $expenses);

$grantsJson      = json_encode(array_values($grants));
$budgetLinesJson = json_encode(array_values($budgetLines));

// Pass existing expenses to JS
$expensesJson = json_encode(array_values($expenses));

// Generate a mobile upload token for QR code
$uploadToken   = lpCreateUploadToken($id, $member['email']);
$protocol      = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host          = $_SERVER['HTTP_HOST'] ?? 'bvtu.ca';
$mobileUrl     = "{$protocol}://{$host}/members/lp-mobile-receipt.php?token={$uploadToken}";
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Edit Voucher — BVTU</title>
  <link rel="stylesheet" href="../css/style.css?v=<?= @filemtime(__DIR__ . '/../css/style.css') ?>">
  <link rel="icon" href="../favicon.ico">
  <style>
    body { background: #f4f6f8; }
    .approval-card { background:#fff; border:1px solid var(--gray-200); border-radius:12px;
                     padding:1rem 1.25rem; margin-bottom:1.25rem; max-width:520px; }
    .approval-head { font-size:.72rem; font-weight:800; text-transform:uppercase;
                     letter-spacing:.06em; color:var(--gray-400); margin-bottom:.5rem; }
    .wrap { max-width: 1500px; margin: 0 auto; padding: 2rem 1.5rem 4rem; }
    .portal-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 1.5rem; flex-wrap: wrap; gap: 1rem; }
    .portal-header h1 { font-size: 1.35rem; font-weight: 800; color: var(--gray-800); margin: 0; }
    .back-link { font-size: .85rem; color: var(--primary); text-decoration: none; }
    .back-link:hover { text-decoration: underline; }
    .voucher-header { background: #fff; border: 1px solid var(--gray-200); border-radius: 12px; padding: 1.25rem 1.5rem; margin-bottom: 1.25rem; display: flex; gap: 1rem; flex-wrap: wrap; align-items: flex-end; }
    .hfield { flex: 1; min-width: 180px; }
    .hfield label { display: block; font-size: .72rem; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; color: var(--gray-500); margin-bottom: .3rem; }
    .hfield input { width: 100%; border: 1px solid var(--gray-300); border-radius: 7px; padding: .5rem .75rem; font-size: .9rem; font-family: inherit; box-sizing: border-box; }
    .hfield input:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px rgba(26,107,53,.1); }
    .toolbar { display: flex; gap: .6rem; margin-bottom: 1rem; flex-wrap: wrap; align-items: center; }
    .btn-add { background: #fff; color: var(--primary); border: 1.5px solid var(--primary); border-radius: 8px; padding: .55rem 1rem; font-size: .88rem; font-weight: 700; cursor: pointer; }
    .btn-add:hover { background: var(--accent); }
    .mileage-note { font-size: .78rem; color: var(--gray-400); margin-left: auto; }
    /* No overflow here on wide screens: any scroll container would become the
       scrollport and break the sticky header below. Table fits under 1500px
       wrap, so horizontal scroll is only needed on narrower viewports. */
    /*
     * Scrolls at every width, not only below 1200px. The table needs 1571px and
     * .wrap is capped at 1500, so it never fitted on any screen: above 1200 the
     * Budget Line column and the row-delete button simply hung outside the card
     * with no scrollbar to reach them, dragging the whole page sideways instead.
     */
    .expense-table-wrap { background: #fff; border: 1px solid var(--gray-200); border-radius: 12px; margin-bottom: 1.25rem; overflow-x: auto; }
    /*
     * A horizontal scrollport is also a vertical one, which stops the sticky
     * header sticking to the page. Above 1440px the trimmed table fits with room
     * to spare and needs no scrolling, so the header is given back there.
     */
    @media (min-width: 1441px) { .expense-table-wrap { overflow-x: visible; } }
    /* Sortable Date heading */
    th.sortable { cursor: pointer; user-select: none; }
    th.sortable:hover { text-decoration: underline; }
    th.sortable:focus-visible { outline: 2px solid #fff; outline-offset: -2px; }
    .sort-caret { display: inline-block; width: 0; height: 0; margin-left: .35rem;
      vertical-align: middle; border-left: 4px solid transparent;
      border-right: 4px solid transparent; border-top: 5px solid currentColor; opacity: .35; }
    th.sort-asc  .sort-caret { border-top: none; border-bottom: 5px solid currentColor; opacity: 1; }
    th.sort-desc .sort-caret { opacity: 1; }
    table.expense-table { width: 100%; border-collapse: collapse; min-width: 1100px; font-size: .83rem; }
    .expense-table thead th { position: sticky; top: 0; z-index: 3; background: #1a2e1a; color: #fff; padding: .6rem .75rem; text-align: left; font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; white-space: nowrap; box-shadow: 0 2px 6px rgba(0,0,0,.18); }
    .expense-table thead th:first-child { border-top-left-radius: 12px; }
    .expense-table thead th:last-child  { border-top-right-radius: 12px; }
    .expense-table thead th.num { text-align: right; }
    .expense-table tbody tr { border-bottom: 1px solid var(--gray-100); }
    .expense-table tbody tr:last-child { border-bottom: none; }
    .expense-table tbody tr:hover { background: #fafafa; }
    .expense-table td { padding: .5rem .5rem; vertical-align: middle; }
    .expense-table tfoot td { padding: .65rem .75rem; background: #f0fdf4; font-weight: 700; font-size: .82rem; }
    .expense-table tfoot td.num { text-align: right; color: var(--primary); }
    .cell-input { border: 1px solid transparent; border-radius: 5px; padding: .3rem .5rem; font-size: .83rem; font-family: inherit; width: 100%; box-sizing: border-box; background: transparent; transition: border-color .12s, background .12s; }
    .cell-input:hover { border-color: var(--gray-200); background: #fff; }
    .cell-input:focus { outline: none; border-color: var(--primary); background: #fff; box-shadow: 0 0 0 2px rgba(26,107,53,.1); }
    .cell-input.num { text-align: right; }
    .cell-desc { min-width: 200px; }
    .cell-km { width: 65px; }
    .cell-dollar { width: 82px; }
    .cell-select { width: 100%; border: 1px solid transparent; border-radius: 5px; padding: .3rem .4rem; font-size: .78rem; font-family: inherit; background: transparent; cursor: pointer; }
    .cell-select:hover, .cell-select:focus { border-color: var(--primary); background: #fff; outline: none; }
    /* ── The receipt cell has exactly two states ─────────────────────────
     *
     * Empty: attach a file, or send one from your phone.
     * Holding one: look at it, replace it, or take it off.
     *
     * They used to run together — the phone button stayed beside an attached
     * file, so the cell offered "add one" and "here is one" at the same time,
     * in four different shapes stacked four deep down a 68px column. Each
     * state is now one row of equal buttons, which is a third of the height
     * and reads at a glance in a table of twenty rows. */
    .receipt-cell { width: 86px; text-align: center; }
    .receipt-btn-group { display: flex; gap: .2rem; justify-content: center; }
    /* One button whatever the line carries, so every row is the same height
       whether it holds one receipt or five. The count rides on the icon. */
    .receipt-file-group { display: flex; justify-content: center; margin-bottom: .2rem; }
    .rcpt-chip { display: flex; gap: .15rem; align-items: center; }
    .receipt-has-file { position: relative; }
    .rcpt-count { position: absolute; top: -5px; right: -5px; min-width: 13px; height: 13px;
        border-radius: 7px; background: var(--primary); color: #fff; font-size: .55rem;
        font-weight: 800; line-height: 13px; text-align: center; padding: 0 2px; }
    /* The chooser: a short list, so it is read rather than navigated. */
    .rcpt-chooser { position: absolute; z-index: 400; background: #fff; border: 1px solid var(--gray-200);
        border-radius: 9px; box-shadow: 0 8px 24px rgba(0,0,0,.14); padding: .35rem; min-width: 190px;
        max-width: 280px; }
    .rcpt-chooser-head { font-size: .66rem; font-weight: 800; text-transform: uppercase;
        letter-spacing: .05em; color: var(--gray-500); padding: .2rem .4rem .3rem; }
    .rcpt-chooser-row { display: flex; align-items: center; gap: .3rem; }
    .rcpt-chooser-open { flex: 1 1 auto; min-width: 0; display: block; padding: .3rem .4rem;
        border-radius: 6px; font-size: .78rem; color: var(--gray-700); text-decoration: none;
        white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .rcpt-chooser-open:hover { background: var(--accent); color: var(--primary-dk); }
    .rcpt-chooser-off { flex: 0 0 auto; background: none; border: none; cursor: pointer;
        font: inherit; font-size: .7rem; font-weight: 700; color: var(--gray-400);
        padding: .2rem .35rem; border-radius: 5px; }
    .rcpt-chooser-off:hover { background: #fef2f2; color: #b91c1c; }
    .rcpt-btn { width: 24px; height: 24px; border-radius: 5px; display: flex; align-items: center;
        justify-content: center; font-size: .78rem; font-family: inherit; cursor: pointer;
        padding: 0; text-decoration: none; transition: background .12s, border-color .12s, color .12s; }
    /* Empty: dashed, muted — an invitation, not a thing demanding attention. */
    .receipt-attach-btn, .receipt-phone-btn { background: none; border: 1px dashed var(--gray-300);
        color: var(--gray-400); }
    .receipt-attach-btn:hover, .receipt-phone-btn:hover { border-color: var(--primary);
        color: var(--primary); background: var(--accent); }
    .receipt-phone-btn { border-color: #86efac; color: var(--primary); }
    .receipt-phone-btn.targeting { background: #dcfce7; border-style: solid; border-color: var(--primary); }
    /* Holding one: solid green, so a row with a receipt is obvious down the column. */
    .receipt-has-file, .receipt-open-btn { background: #dcfce7; border: 1px solid #86efac;
        color: var(--primary-dk); }
    .receipt-has-file:hover, .receipt-open-btn:hover { background: #bbf7d0; }
    /* Taking one off is a correction, not something to invite: it sits with the
       others so it is findable, and stays grey until you mean it. */
    .receipt-remove-btn { background: none; border: 1px solid transparent; color: var(--gray-400);
        font-weight: 700; }
    .receipt-remove-btn:hover { background: #fef2f2; border-color: #fecaca; color: #b91c1c; }
    .receipt-btn-group { display: flex; gap: 3px; align-items: center; justify-content: center; }
    .qr-target { display:none; background:#f0fdf4; border:1.5px solid #86efac; border-radius:8px; padding:.5rem .75rem; margin-top:.6rem; font-size:.82rem; color:#166534; align-items:center; gap:.5rem; flex-wrap:wrap; }
    .qr-target strong { font-weight:800; }
    .qr-target-clear { background:none; border:none; cursor:pointer; color:#9ca3af; font-size:.9rem; margin-left:auto; padding:.1rem .3rem; border-radius:4px; }
    .qr-target-clear:hover { color:#dc2626; background:#fef2f2; }
    .scan-spinner { display: none; width: 18px; height: 18px; border: 2px solid var(--gray-200); border-top-color: var(--primary); border-radius: 50%; animation: spin .7s linear infinite; margin: auto; }
    @keyframes spin { to { transform: rotate(360deg); } }
    #receiptPreview { position: fixed; z-index: 9998; display: none; background: #fff; border: 1px solid var(--gray-200); border-radius: 10px; box-shadow: 0 8px 32px rgba(0,0,0,.2); padding: 6px; pointer-events: none; }
    #receiptPreview img { max-width: 260px; max-height: 340px; display: block; border-radius: 6px; object-fit: contain; }
    .btn-row-remove { background: none; border: none; cursor: pointer; color: var(--gray-300); font-size: 1rem; padding: .2rem .4rem; border-radius: 4px; transition: color .12s; }
    .btn-row-remove:hover { color: #dc2626; background: #fef2f2; }
    /* Drag-and-drop */
    .drop-zone { border: 2px dashed var(--gray-300); border-radius: 10px; padding: .75rem 1rem; text-align: center; color: var(--gray-400); font-size: .84rem; font-weight: 600; margin-bottom: .75rem; transition: border-color .15s, background .15s, color .15s; user-select: none; }
    .drop-zone.drag-active { border-color: #86efac; background: #f0fdf4; color: var(--primary); }
    .drop-zone.drag-over   { border-color: var(--primary); background: #dcfce7; color: var(--primary); }
    .receipt-wrap.drag-over { outline: 2px solid var(--primary); outline-offset: 2px; border-radius: 6px; background: #dcfce7; }

    .total-label { font-size: .72rem; font-weight: 800; text-transform: uppercase; color: var(--gray-500); letter-spacing: .05em; }
    .save-bar { position: sticky; bottom: 1rem; display: flex; gap: .75rem; align-items: center; background: #fff; border: 1px solid var(--gray-200); border-radius: 12px; padding: 1rem 1.5rem; box-shadow: 0 4px 24px rgba(0,0,0,.1); flex-wrap: wrap; }
    .save-bar .total-display { font-size: 1.2rem; font-weight: 900; color: var(--primary); margin-right: auto; }
    .save-bar .total-display span { font-size: .75rem; font-weight: 600; color: var(--gray-400); }
    .error-list { background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: .75rem 1rem; margin-bottom: 1rem; font-size: .85rem; color: #dc2626; }
    .saved-notice { background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: .75rem 1rem; margin-bottom: 1rem; font-size: .88rem; color: #166534; }
    /* ── Receipt toast notification ── */
    #receiptToast { position:fixed; bottom:5rem; left:50%; transform:translateX(-50%) translateY(20px); background:#1a6b35; color:#fff; font-size:.9rem; font-weight:700; padding:.75rem 1.25rem; border-radius:10px; box-shadow:0 4px 20px rgba(0,0,0,.2); opacity:0; transition:opacity .3s, transform .3s; pointer-events:none; z-index:9999; white-space:nowrap; }
    #receiptToast.show { opacity:1; transform:translateX(-50%) translateY(0); }
    @keyframes rowFlash { 0%,100%{background:transparent} 30%{background:#dcfce7} }
    .row-flash { animation: rowFlash 1.6s ease; }

    /* ── Category, amount and the split breakdown ───────────────── */
    .cell-cat { min-width: 128px; }
    .cell-cat.needs-category { border-color: #dc2626; background: #fef2f2; }
    .cell-amount.is-split { background: var(--gray-100); cursor: not-allowed; }

    .split-row > td { background: #f8fafc; padding: .6rem .75rem; }
    .split-wrap { display: flex; align-items: center; gap: .75rem; flex-wrap: wrap; }
    .split-lead { font-size: .78rem; font-weight: 700; color: var(--gray-600); }
    .split-field { display: flex; flex-direction: column; font-size: .7rem; font-weight: 700;
                   text-transform: uppercase; letter-spacing: .04em; color: var(--gray-500); gap: .15rem; }
    .split-input { width: 92px; border: 1px solid var(--gray-300); border-radius: 5px;
                   padding: .25rem .4rem; font-size: .82rem; font-family: inherit; }
    .split-close { margin-left: auto; background: none; border: none; font: inherit; font-size: .78rem;
                   color: var(--primary); font-weight: 600; cursor: pointer; text-decoration: underline; }

    /* ── Per-category totals, once six table columns ────────────── */
    .cat-totals { display: flex; flex-wrap: wrap; gap: .5rem; margin: -.75rem 0 1.25rem; }
    .cat-total { background: #fff; border: 1px solid var(--gray-200); border-radius: 8px;
                 padding: .35rem .7rem; font-size: .84rem; font-weight: 700; color: var(--gray-800); }
    .cat-total-label { font-size: .68rem; font-weight: 800; text-transform: uppercase;
                       letter-spacing: .05em; color: var(--gray-500); margin-right: .35rem; }
    .cat-total-grand { background: var(--primary); color: #fff; border-color: var(--primary); }
    .cat-total-grand .cat-total-label { color: rgba(255,255,255,.75); }
    .cat-total-empty { font-size: .83rem; color: var(--gray-400); }

    /*
     * ── One card per row on a narrow screen ─────────────────────
     * Below 900px even the trimmed table scrolls, and scrolling a form
     * sideways to reach the field you are filling in is the worst of both.
     */
    @media (max-width: 900px) {
      .expense-table-wrap { border: none; background: none; overflow-x: visible; }
      table.expense-table, table.expense-table tbody, table.expense-table tfoot,
      table.expense-table tr, table.expense-table td { display: block; width: 100%; min-width: 0; }
      table.expense-table thead { display: none; }
      table.expense-table tbody tr { background: #fff; border: 1px solid var(--gray-200);
        border-radius: 10px; padding: .85rem; margin-bottom: .85rem; }
      table.expense-table td { padding: .3rem 0; text-align: left !important; }
      table.expense-table td[data-label]::before {
        content: attr(data-label);
        display: block; font-size: .68rem; font-weight: 800; text-transform: uppercase;
        letter-spacing: .05em; color: var(--gray-500); margin-bottom: .15rem;
      }
      .cell-input, .cell-select, .cell-cat { width: 100% !important; }
      input[type=date].cell-input { width: 100% !important; }
      .cell-km, .cell-dollar { width: 100% !important; }
      /* Right-aligned figures make sense in a column; in a card they drift away
         from the label they belong to. */
      .cell-input.num, table.expense-table td.num { text-align: left !important; }
      .btn-row-remove { width: auto; padding: .3rem .7rem; font-size: .95rem; }
      table.expense-table tfoot tr { background: #fff; border: 1px solid var(--gray-200);
        border-radius: 10px; padding: .85rem; }
      /* A sibling row becomes its own card, which would float free of the row
         it belongs to; the accent edge and the pulled-up margin keep them read
         as one thing. */
      table.expense-table tbody tr.split-row { margin-top: -.6rem; border-top: none;
        border-left: 3px solid var(--primary); border-radius: 0 0 10px 10px; }
      .split-row > td { background: none; padding: .3rem 0; }
      .split-wrap { gap: .5rem; }
      .split-field { flex: 1 1 28%; }
      .split-input { width: 100%; }
      .split-close { margin-left: 0; flex-basis: 100%; text-align: left; }
    }

    /* ── Phone upload QR panel ── */
    .qr-panel { display:none; background:#fff; border:1px solid var(--gray-200); border-radius:12px; padding:1.25rem 1.5rem; margin-bottom:1.25rem; }
    .qr-panel.open { display:flex; gap:1.5rem; align-items:flex-start; flex-wrap:wrap; }
    .qr-box { flex-shrink:0; }
    #qrCanvas { border-radius:8px; }
    .qr-instructions { flex:1; min-width:200px; }
    .qr-instructions h3 { font-size:.95rem; font-weight:800; color:var(--primary); margin:0 0 .5rem; }
    .qr-instructions p  { font-size:.83rem; color:var(--gray-500); line-height:1.5; margin-bottom:.6rem; }
    .qr-url { font-size:.72rem; color:var(--gray-400); word-break:break-all; background:var(--off-white); padding:.4rem .6rem; border-radius:5px; }
    .qr-expiry { font-size:.73rem; color:#92400e; margin-top:.5rem; }
    .btn-phone { background:#f0fdf4; color:var(--primary); border:1.5px solid #86efac; border-radius:8px; padding:.5rem .9rem; font-size:.85rem; font-weight:700; cursor:pointer; display:flex; align-items:center; gap:.4rem; }
    .btn-phone:hover { background:#dcfce7; }
    .btn-wide { background:#fff; color:var(--gray-500); border:1.5px solid var(--gray-300); border-radius:8px; padding:.5rem .9rem; font-size:.85rem; font-weight:700; cursor:pointer; display:flex; align-items:center; gap:.4rem; margin-left:auto; }
    .btn-wide:hover { background:#f9fafb; }

  </style>
</head>
<body>
<div class="wrap">

  <div class="portal-header">
    <h1>Edit Voucher</h1>
    <div style="display:flex;gap:.75rem;align-items:center;">
      <?php if ($receiptCount): ?>
      <a href="lp-export-receipts.php?voucher_id=<?= $id ?>" class="btn btn-outline"
         style="padding:.45rem .9rem;font-size:.85rem;"
         title="Download every receipt on this voucher as a ZIP, with a summary.csv">
        &#x2B07; All Receipts (<?= $receiptCount ?>)
      </a>
      <?php endif; ?>
      <?php if (!$readOnly): ?>
      <!-- lp-voucher-view.php is President-only, so this would just bounce a reviewer -->
      <a href="lp-voucher-view.php?id=<?= $id ?>" class="btn btn-outline" style="padding:.45rem .9rem;font-size:.85rem;">View &amp; Export</a>
      <?php endif; ?>
      <!-- Reviewers can't open lp-dashboard.php either — send them to their queue -->
      <a class="back-link" href="<?= $readOnly ? 'approvals.php' : 'lp-dashboard.php' ?>">
        ← <?= $readOnly ? 'Review queue' : 'Expenses &amp; Grants' ?>
      </a>
    </div>
  </div>

  <?php if ($readOnly): ?>
  <div class="saved-notice" style="background:#eff6ff;border-color:#bfdbfe;color:#1e40af;">
    <?php // Three roles can reach this page now, so the label is taken from the
          // reader rather than assumed to be whichever of two it is not. ?>
    &#x1F441; Reviewing as <?php
      if ($isTreasurer)                        echo 'Treasurer';
      elseif (expIsVP($member['email']))       echo 'Vice-President';
      elseif (expIsPresident($member['email'])) echo 'President';
      else                                     echo 'reviewer';
    ?> &mdash; read only.
    <a href="approvals.php" style="color:#1e40af;font-weight:700;margin-left:.5rem;">&#x2190; Back to review queue</a>
  </div>
  <?php endif; ?>
  <?php if ($voucher['status'] !== 'draft'): ?>
  <div class="approval-card">
    <div class="approval-head">Approval Progress</div>
    <?= lpApprovalTrail($voucher) ?>
  </div>
  <?php endif; ?>

  <?php if ($saved): ?>
  <div class="saved-notice">&#x2713; Voucher updated successfully.</div>
  <?php endif; ?>
  <?php /* Gated on the same stamp as the button, not on the query string:
           after a save in between, the button has gone back to checking, and
           a banner still saying "press it again to send it anyway" would be
           telling you to do something that bounces straight back here. The
           stamp is also why this cannot claim "Saved" on a render where
           validation errors meant nothing was written. */ ?>
  <?php if ($revAckBanner): ?>
  <div class="saved-notice" style="background:#fffbeb;border-color:#fde68a;color:#92400e;">
    &#x2713; Saved, but not submitted yet &mdash; have a look at what is flagged below first.
    Press Submit anyway to send it as it is.
  </div>
  <?php endif; ?>
  <?php if (isset($_GET['submitted'])): ?>
  <div class="saved-notice" style="background:#fffbeb;border-color:#fde68a;color:#92400e;">
    &#x2713; Voucher submitted for approval. The Treasurer has been notified.
  </div>
  <?php endif; ?>

  <?php if ($errors): ?>
  <div class="error-list"><?= implode('<br>', array_map('htmlspecialchars', $errors)) ?></div>
  <?php endif; ?>

  <?php // The same card the view page shows. Submitting from here used to skip
        // it entirely, so the quicker route to filing a voucher was the one
        // that never mentioned a missing receipt.
        require __DIR__ . '/lp-review-card.php'; ?>

  <form method="POST" id="voucherForm">
    <?= csrfField() ?>

  <div class="voucher-header">
    <div class="hfield" style="flex:2;">
      <label>Voucher Name *</label>
      <input type="text" name="voucher_name" value="<?= htmlspecialchars($voucher['name']) ?>">
    </div>
    <div class="hfield" style="flex:0.7;">
      <label>Voucher #</label>
      <input type="text" name="voucher_number" value="<?= htmlspecialchars($voucher['voucher_number'] ?? '') ?>">
    </div>
    <div class="hfield" style="flex:2;">
      <label>Notes</label>
      <input type="text" name="notes" value="<?= htmlspecialchars($voucher['notes'] ?? '') ?>">
    </div>
  </div>

  <?php
    $vIsVendor = lpIsVendorPayment($voucher); $vPt = lpPayTo($voucher);
    // After a refusal the form must show what they typed, not what is still in
    // the database — re-rendering from the row emptied the vendor fields and
    // unticked the box, so the next Save stored it as a self-reimbursement.
    $vBack   = $errors && $_SERVER['REQUEST_METHOD'] === 'POST';
    $vTicked = $vBack ? !empty($_POST['pay_vendor']) : $vIsVendor;
    $vName   = $vBack ? (string)($_POST['payee_name']  ?? '') : (string)($voucher['payee_name']  ?? '');
    $vEmail  = $vBack ? (string)($_POST['payee_email'] ?? '') : (string)($voucher['payee_email'] ?? '');
  ?>
  <style>
    /* Outside both branches: the locked notice is rendered in the other one,
       and a style defined only alongside the editable box left it unstyled. */
    .vendor-box { border:1px solid var(--border); border-radius:10px; padding:.85rem 1rem;
                  margin:0 0 1rem; background:#fafafa; }
    .vendor-box.on { background:#f0f7ff; border-color:#b9d6f2; }
    .vendor-tick { display:flex; align-items:center; gap:.5rem; font-weight:600; font-size:.92rem;
                   cursor:pointer; }
    .vendor-tick input { width:1rem; height:1rem; }
    .vendor-why { font-size:.8rem; color:var(--gray-500); margin:.4rem 0 0; line-height:1.5; }
    .vendor-fields { display:none; gap:.75rem; margin-top:.8rem; }
    .vendor-box.on .vendor-fields { display:flex; flex-wrap:wrap; }
    .vendor-locked { border:1px solid #b9d6f2; background:#f0f7ff; border-radius:10px;
                     padding:.7rem 1rem; margin:0 0 1rem; font-size:.88rem; }
    .vendor-locked .lk { font-size:.76rem; color:var(--gray-500); display:block; margin-top:.2rem; }
  </style>
  <?php // Reviewers get the read-only notice below, never the tick box: a
        // control that cannot save is worse than no control. ?>
  <?php if (lpPayeeEditable($voucher) && !$readOnly): ?>
  <div class="vendor-box<?= $vTicked ? ' on' : '' ?>">
    <label class="vendor-tick">
      <input type="checkbox" name="pay_vendor" value="1" id="payVendor"
             onchange="vendorToggle()"<?= $vTicked ? ' checked' : '' ?>>
      <span>Pay member or vendor</span>
    </label>
    <p class="vendor-why">
      The Treasurer e&#8209;transfers them, not the submitter. Fixed once it goes for signature.
    </p>
    <div class="vendor-fields" id="vendorFields">
      <div class="hfield" style="flex:2;">
        <label>Pay to *</label>
        <input type="text" name="payee_name" maxlength="200" placeholder="Member or business name"
          value="<?= htmlspecialchars($vName) ?>">
      </div>
      <div class="hfield" style="flex:2;">
        <label>Their e&#8209;transfer address *</label>
        <input type="email" name="payee_email" maxlength="255" placeholder="name@example.com"
          value="<?= htmlspecialchars($vEmail) ?>">
      </div>
    </div>
  </div>
  <script>
    function vendorToggle() {
      var on = document.getElementById('payVendor').checked;
      document.getElementById('payVendor').closest('.vendor-box').classList.toggle('on', on);
      ['payee_name', 'payee_email'].forEach(function (n) {
        var el = document.querySelector('[name="' + n + '"]');
        if (el) el.required = on;
      });
    }
    vendorToggle();
  </script>
  <?php elseif ($vIsVendor): ?>
  <?php // Signed already, so shown and not offered. Hiding it would leave the
        // page silent about where the money is going. ?>
  <div class="vendor-locked">
    <strong>Pays <?= htmlspecialchars($vPt['name']) ?></strong>
    <?php if ($vPt['email'] !== ''): ?>&middot; <?= htmlspecialchars($vPt['email']) ?><?php endif; ?>
    <span class="lk">Fixed once the voucher went for signature, so nobody signs for
      one payee and the money leaves for another. To change it, withdraw the voucher
      (or have it declined) and submit it again.</span>
  </div>
  <?php endif; ?>

  <div class="toolbar">
    <button type="button" class="btn-add" onclick="addRow()">+ Add Row</button>
    <button type="button" class="btn-phone" onclick="document.getElementById('batchFiles').click()">🧾 Add receipts</button>
    <input type="file" id="batchFiles" accept="image/*,.pdf,.heic,.heif" multiple style="display:none"
      onchange="bvtuReceiptBatch(this.files); this.value='';">
    <button type="button" class="btn-phone" onclick="toggleQR()">📱 Phone Upload</button>
    <span class="mileage-note">Mileage: $<?= number_format($mileageRate, 2) ?>/km · attach receipts with 📎</span>
  </div>

  <!-- Global drop zone -->
  <div id="globalDropZone" class="drop-zone">
    ⬇ Drop receipts here — one line each
  </div>

  <!-- QR code panel -->
  <div class="qr-panel" id="qrPanel">
    <div class="qr-box">
      <img id="qrImg" src="" width="180" height="180" style="border-radius:8px;display:block;" alt="QR code">
    </div>
    <div class="qr-instructions">
      <h3>📱 Upload receipts from your phone</h3>
      <p>Scan this code with your phone's camera. Take a photo of any receipt and it will appear here automatically — no AirDrop needed.</p>
      <p>Or copy the link and text it to yourself:</p>
      <div class="qr-url" id="qrUrlText"><?= htmlspecialchars($mobileUrl) ?></div>
      <div class="qr-target" id="qrTarget">
        📌 Next receipt → <strong id="qrTargetLabel"></strong>
        <button class="qr-target-clear" onclick="clearPhoneTarget()" title="Clear target">✕</button>
      </div>
    </div>
  </div>

  <!-- Pending receipts tray (shown when phone receipts arrive) -->

  <div class="expense-table-wrap">
    <table class="expense-table" id="expenseTable">
      <thead>
        <tr>
          <th style="width:52px;">Receipt</th>
          <th id="thDate" title="Sort the rows by date">Date</th>
          <th>Description</th>
          <th class="num">km</th>
          <th>Category</th>
          <th class="num">Amount</th>
          <th>BCTF Grant</th>
          <th>Budget Line</th>
          <th style="width:32px;"></th>
        </tr>
      </thead>
      <tbody id="expenseRows"></tbody>
      <tfoot>
        <tr>
          <td colspan="3" class="total-label">Totals</td>
          <td class="num" id="tot_km">—</td>
          <td></td>
          <td class="num" id="tot_total" style="font-size:.92rem;">—</td>
          <td colspan="3"></td>
        </tr>
      </tfoot>
    </table>
  </div>

  <!-- Per-category totals, which used to be six columns in the table footer. -->
  <div class="cat-totals" id="catTotals"><span class="cat-total-empty">No amounts entered yet.</span></div>

  <div class="save-bar">
    <div class="total-display"><span>Voucher Total</span><br><span id="grandTotal">$0.00</span></div>
    <?php if ($readOnly): ?>
    <a href="approvals.php" class="btn btn-primary" style="padding:.65rem 1.5rem;font-size:.95rem;">&#x2190; Back to Approvals</a>
    <?php elseif ($voucher['status'] === 'draft' || (($isOwner || $isAdmin) && !in_array($voucher['status'], ['paid']))): ?>
    <button type="submit" class="btn btn-primary" style="padding:.65rem 1.5rem;font-size:.95rem;">💾 Save Changes</button>
    <?php if ($voucher['status'] === 'draft' && count($expenses) > 0): ?>
    <?php /* The warning here used to say "you will not be able to edit it
             after submission", while the view page's button said "you can
             still edit it after". The second one is true while the Treasurer
             still has it, so the false one is gone.

             No count of findings in the dialog. It would be read off the page
             as it loaded, and this button saves before it submits — so the
             number could be describing rows that no longer exist. The save
             re-runs the check against what it actually wrote and brings you
             back to the card if anything is flagged, which is a promise that
             holds whatever you typed. */
          /* Only the rows that were actually checked. Anything else — a
             save in between, a line edited, a bookmarked URL — and the stamp
             does not match, so the next press checks again. */
          $revAck = $revAckBanner; ?>
    <?php if ($revAck): ?>
    <input type="hidden" name="_checked" value="<?= htmlspecialchars((string)$_GET['needs_check']) ?>">
    <?php endif; ?>
    <?php if ((int)($_GET['t'] ?? 0) > 0): ?>
    <input type="hidden" name="_tries" value="<?= (int)$_GET['t'] ?>">
    <?php endif; ?>
    <button type="submit" name="_submit_for_approval" value="1"
            class="btn btn-primary" style="padding:.65rem 1.5rem;font-size:.95rem;background:#166534;"
            onclick="return confirm('<?= $revAck
                ? 'Submit it anyway, with the flagged lines as they are?'
                : 'Save and submit this voucher to the Treasurer for approval? You can still correct it while they have it.' ?>')">
      <?= $revAck ? '✅ Submit anyway' : '✅ Submit for Approval' ?>
    </button>
    <?php endif; ?>
    <?php if ($voucher['status'] !== 'draft'): ?>
    <span style="font-size:.88rem;color:var(--gray-500);font-style:italic;">
      <?php
        /* Asked of the voucher, like the approvals page. Read off the status
         * alone this said "Awaiting Treasurer approval" on a voucher the
         * Treasurer is barred from signing, and the two pages disagreed. */
        $statusLabels = [
          'submitted'          => '⏳ Awaiting ' . lpFirstSignerRole($voucher),
          'treasurer_approved' => '⏳ Awaiting ' . lpSecondSignerRole($voucher),
          'vp_approved'        => '✅ Approved — awaiting payment',
          'rejected'           => '❌ Rejected',
        ];
        echo htmlspecialchars($statusLabels[$voucher['status']] ?? ucfirst($voucher['status']));
      ?>
    </span>
    <?php endif; ?>
    <?php endif; ?>
  </div>

  </form>
</div>

<div id="receiptPreview">
  <img src="" alt="Receipt preview">
  <div id="hoverPdfMsg" style="display:none;width:200px;padding:1rem 1.25rem;text-align:center;">
    <div style="font-size:2.5rem;line-height:1;">📄</div>
    <div style="font-size:.82rem;font-weight:700;color:#374151;margin-top:.5rem;">PDF Receipt</div>
    <div style="font-size:.74rem;color:#9ca3af;margin-top:.25rem;">Click to change file</div>
  </div>
</div>

<script src="../js/sort-by-date.js?v=<?= @filemtime(__DIR__ . '/../js/sort-by-date.js') ?>"></script>
<script src="../js/receipt-dupes.js?v=<?= @filemtime(__DIR__ . '/../js/receipt-dupes.js') ?>"></script>
<script src="../js/receipt-batch.js?v=<?= @filemtime(__DIR__ . '/../js/receipt-batch.js') ?>"></script>
<script src="../js/payee-suggest.js?v=<?= @filemtime(__DIR__ . '/../js/payee-suggest.js') ?>"></script>
<script src="../js/qrcode.js?v=<?= @filemtime(__DIR__ . '/../js/qrcode.js') ?>"></script>
<script src="../js/qr-img.js?v=<?= @filemtime(__DIR__ . '/../js/qr-img.js') ?>"></script>
<script>
  const LP_CSRF = <?= json_encode(csrfToken()) ?>;

const GRANTS       = <?= $grantsJson ?>;
const BUDGET_LINES = <?= $budgetLinesJson ?>;
const MILEAGE_RATE = <?= $mileageRate ?>;
const EXISTING     = <?= $expensesJson ?>;
let rowCount = 0;

function buildGrantOptions(selectedId) {
    let html = '<option value="">— No grant —</option>';
    GRANTS.forEach(g => { html += `<option value="${g.id}" ${g.id == selectedId ? 'selected' : ''}>${g.name}</option>`; });
    return html;
}
function buildBLOptions(selectedId) {
    let html = '<option value="">— Select budget line —</option>';
    BUDGET_LINES.forEach(b => { html += `<option value="${b.id}" ${b.id == selectedId ? 'selected' : ''}>${b.name}</option>`; });
    return html;
}

function addRow(data = {}) {
    rowCount++;
    const id = rowCount;
    const tr = document.createElement('tr');
    tr.id = 'row-' + id;
    tr.innerHTML = `
      <td class="receipt-cell" data-label="Receipt">
        <div id="receipt-wrap-${id}">
          <div class="receipt-btn-group" id="attach-group-${id}">
            <button type="button" class="rcpt-btn receipt-attach-btn" id="attach-btn-${id}"
              title="Attach a file" onclick="triggerRowScan(${id})">📎</button>
            <button type="button" class="rcpt-btn receipt-phone-btn" id="phone-btn-${id}"
              title="Send one from your phone" onclick="phoneForRow(${id})">📱</button>
          </div>
          <div class="scan-spinner" id="spinner-${id}"></div>
          <input type="file" id="file-${id}" accept="image/*,.pdf" style="display:none"
            onchange="handleRowScan(this, ${id})">
        </div>
        <input type="hidden" name="exp_id[]"       value="${data.db_id || ''}">
        <input type="hidden" name="receipt_path[]" id="rpath-${id}" value="${escHtml(data.receipt_path || '')}">
        <input type="hidden" name="receipt_orig[]" id="rorig-${id}" value="${escHtml(data.receipt_filename || '')}">
        <input type="hidden" name="receipt_extra[]" id="rextra-${id}" value="${escHtml(data.receipt_extra || '')}">
        <input type="hidden" name="exp_notes[]" value="${escHtml(data.notes || '')}">
        <input type="hidden" name="scan_vendor[]" id="svend-${id}" value="${escHtml(data.scan_vendor || '')}">
        <input type="hidden" name="scan_date[]"   id="sdate-${id}" value="${data.scan_date || ''}">
        <input type="hidden" name="scan_total[]"  id="stot-${id}"  value="${data.scan_total || ''}">
        <input type="hidden" name="scan_alt[]"    id="salt-${id}"  value="${escHtml(data.scan_alt_totals || '')}">
      </td>
      <td data-label="Date"><input type="date" name="expense_date[]" class="cell-input" value="${data.expense_date || ''}" style="width:130px;"></td>
      <td data-label="Description"><input type="text" name="description[]" class="cell-input cell-desc" placeholder="Description" value="${escHtml(data.description || '')}"></td>
      <td data-label="Travel km"><input type="number" name="travel_km[]" id="km-${id}" class="cell-input num cell-km" placeholder="0" step="0.1" min="0" value="${data.travel_km > 0 ? data.travel_km : ''}" oninput="calcMileage(${id})"></td>
      <td data-label="Category">
        <select name="cat_sel[]" class="cell-select cell-cat" id="cat-${id}" onchange="catChanged(${id})">
          ${buildCatOptions(data)}
        </select>
        ${hiddenAmounts(id, data)}
      </td>
      <td data-label="Amount"><input type="number" class="cell-input num cell-dollar cell-amount"
           id="amt-${id}" placeholder="0.00" step="0.01" min="0" value="${rowAmount(data)}"
           oninput="amountChanged(${id})"></td>
      <td data-label="BCTF Grant"><select name="grant_id[]" class="cell-select" style="min-width:160px;">${buildGrantOptions(data.grant_id || '')}</select></td>
      <td data-label="Budget Line"><select name="budget_line_id[]" class="cell-select" style="min-width:180px;">${buildBLOptions(data.budget_line_id || '')}</select></td>
      <td><button type="button" class="btn-row-remove" onclick="removeRow(${id})">×</button></td>
    `;
    document.getElementById('expenseRows').appendChild(tr);
    /* Only the hash is carried over from the database, and only the duplicate
     * reminder reads it — nothing it touches changes a row.
     *
     * The same-bill fingerprint (billVendor/billDate/billAmount) is left unset
     * on purpose. Seeding it would let the merge match a row that was saved
     * weeks ago, and a merge replaces the row's receipt when the new figure is
     * higher — detaching a receipt that is already part of the record and
     * already counted in the year-end bundle. The merge stays what it was:
     * about receipts arriving together. */
    tr.dataset.billHash = data.receipt_sha256 || '';
    // Rows that arrive split across categories open their breakdown, or the
    // figures would be real, posted and invisible.
    if (document.getElementById('cat-' + id) &&
        document.getElementById('cat-' + id).value === '__split') openSplit(id);

    // Unconditional: a row may carry extras with no first receipt if one was
    // taken off, and renderReceipts() draws the empty state perfectly well.
    renderReceipts(id);
    enableRowDrop(id);
    updateRow(id);
    updateTotals();
    return id;
}

function removeRow(id) {
    const row = document.getElementById('row-' + id);
    if (row) row.remove();
    closeSplit(id);        // its breakdown is a sibling row, not a child
    updateTotals();
}

function calcMileage(id) {
    const km = parseFloat(document.getElementById('km-' + id)?.value) || 0;
    const tamtEl = document.getElementById('tamt-' + id);
    if (tamtEl && km > 0) {
        tamtEl.value = (km * MILEAGE_RATE).toFixed(2);
        // Kilometres can only be travel, so the row says so rather than leaving
        // the category unset and the amount looking like it came from nowhere.
        const cat = document.getElementById('cat-' + id);
        const amt = document.getElementById('amt-' + id);
        if (cat && cat.value !== '__split') {
            const other = cat.value && cat.value !== 'travel_amt' &&
                          (parseFloat(amt && amt.value) || 0) > 0;
            if (other) {
                // Mileage plus something else is exactly what a split is for;
                // overwriting the category here would lose the other amount.
                cat.value = '__split';
                openSplit(id);
            } else {
                cat.value = 'travel_amt';
                if (amt) amt.value = tamtEl.value;
                cat.classList.remove('needs-category');
            }
        } else if (cat && cat.value === '__split') {
            const box = splitRowEl(id) &&
                        splitRowEl(id).querySelector('[data-cat="travel_amt"]');
            if (box) { box.value = tamtEl.value; splitChanged(id); }
        }
    }
    updateRow(id);
}
function getVal(el) { return parseFloat(el?.value) || 0; }
/* ── Category + amount ───────────────────────────────────────────────────────
 *
 * The voucher used to carry a column per category — Travel, Meals, Gifts, Misc,
 * Office, Phone — six boxes a row, five of them empty. They took 588px of a
 * table that only had about 1450px to live in, which is why Budget Line hung off
 * the right-hand edge at every screen size.
 *
 * One select and one amount box now stand in front of those six fields, which
 * are still posted under exactly the same names, so the database, the printed
 * voucher and the year-end reports are untouched. A row that genuinely splits
 * across categories — a trip with mileage and a meal — keeps all six, shown in a
 * breakdown under the row.
 */
const LP_CATS = [
    ['travel_amt', 'Travel'],
    ['meals',      'Meals'],
    ['gifts',      'Gifts'],
    ['misc',       'Misc'],
    ['office',     'Office'],
    ['phone',      'Phone']
];

/* The two pages name their row data differently — travel_amount here, travel_amt
 * there — so read whichever is present rather than keeping two copies of this. */
function catValue(data, key) {
    const alt = { travel_amt: 'travel_amount', meals: 'meals_amount', gifts: 'gifts_amount',
                  misc: 'misc_amount', office: 'office_amount', phone: 'phone_amount' }[key];
    const v = (data && data[key] !== undefined && data[key] !== '') ? data[key]
            : (data && alt && data[alt] !== undefined ? data[alt] : 0);
    return parseFloat(v) || 0;
}

function catsUsed(data) {
    return LP_CATS.map(c => c[0]).filter(k => catValue(data, k) > 0);
}

function rowAmount(data) {
    const used = catsUsed(data);
    if (used.length !== 1) return '';            // nothing yet, or a split row
    return catValue(data, used[0]).toFixed(2);
}

function buildCatOptions(data) {
    const used = catsUsed(data);
    const sel  = used.length === 1 ? used[0] : (used.length > 1 ? '__split' : '');
    let html = '<option value=""' + (sel === '' ? ' selected' : '') + '>Choose…</option>';
    LP_CATS.forEach(([k, label]) => {
        html += '<option value="' + k + '"' + (sel === k ? ' selected' : '') + '>' + label + '</option>';
    });
    html += '<option value="__split"' + (sel === '__split' ? ' selected' : '') + '>Split across categories…</option>';
    return html;
}

function hiddenAmounts(id, data) {
    return LP_CATS.map(([k]) => {
        const extra = k === 'travel_amt' ? ' id="tamt-' + id + '"' : '';
        const v = catValue(data, k);
        return '<input type="hidden" name="' + k + '[]"' + extra +
               ' class="hid-' + k + '" value="' + (v > 0 ? v.toFixed(2) : '') + '">';
    }).join('');
}

/*
 * Bring the Category select and Amount box back in line with the six hidden
 * fields.
 *
 * Needed because receipt scanning writes straight into those fields. Once they
 * stopped being visible columns, a scanned amount became money nobody could see:
 * it was in the form, it would have saved, and the first touch of the Category
 * select would have wiped it. Anything that writes a hidden amount calls this.
 */
function syncRowFromHidden(id) {
    const row = document.getElementById('row-' + id);
    const cat = document.getElementById('cat-' + id);
    const amt = document.getElementById('amt-' + id);
    if (!row || !cat || !amt) return;
    const filled = LP_CATS.map(([k]) => k).filter(k => {
        const h = hiddenFor(id, k);
        return h && (parseFloat(h.value) || 0) > 0;
    });
    if (filled.length > 1) {
        cat.value = '__split';
        openSplit(id);
    } else if (filled.length === 1) {
        closeSplit(id);
        cat.value = filled[0];
        amt.value = parseFloat(hiddenFor(id, filled[0]).value).toFixed(2);
        cat.classList.remove('needs-category');
    }
    updateRow(id);
}

function hiddenFor(id, key) {
    const row = document.getElementById('row-' + id);
    return row ? row.querySelector('.hid-' + key) : null;
}

/* The visible amount goes to the chosen category and nowhere else, so switching
 * category moves the money rather than leaving a copy behind. */
function amountChanged(id) {
    const cat = document.getElementById('cat-' + id);
    const amt = document.getElementById('amt-' + id);
    if (!cat || !amt) return;
    if (cat.value === '__split') return;         // the breakdown owns the figures
    LP_CATS.forEach(([k]) => { const h = hiddenFor(id, k); if (h) h.value = ''; });
    if (cat.value) {
        const h = hiddenFor(id, cat.value);
        if (h) h.value = amt.value;
    }
    cat.classList.toggle('needs-category', !cat.value && (parseFloat(amt.value) || 0) > 0);
    updateRow(id);
}

function catChanged(id) {
    const cat = document.getElementById('cat-' + id);
    if (!cat) return;
    if (cat.value === '__split') { openSplit(id); return; }

    // Leaving a split would drop every category but one, so it asks first and
    // puts the select back if the answer is no.
    if (splitRowEl(id)) {
        const filled = LP_CATS.map(([k]) => k).filter(k => {
            const h = hiddenFor(id, k);
            return h && (parseFloat(h.value) || 0) > 0;
        });
        if (filled.length > 1 &&
            !confirm('This row is split across ' + filled.length + ' categories. ' +
                     'Moving it to one category clears the others. Continue?')) {
            cat.value = '__split';
            return;
        }
        LP_CATS.forEach(([k]) => { const h = hiddenFor(id, k); if (h) h.value = ''; });
        const amt0 = document.getElementById('amt-' + id);
        if (amt0) amt0.value = '';
    }
    closeSplit(id);

    // Kilometres mean travel. The server fills travel_amt from travel_km
    // whenever the posted travel amount is zero, so a row left carrying km
    // under another category would save the mileage *as well* — the voucher
    // would total more than the screen ever showed.
    if (cat.value && cat.value !== 'travel_amt') {
        const kmEl = document.getElementById('km-' + id);
        if (kmEl && (parseFloat(kmEl.value) || 0) > 0) {
            kmEl.value = '';
            const h = hiddenFor(id, 'travel_amt');
            if (h) h.value = '';
        }
    }
    amountChanged(id);
}

/* ── Split rows ──────────────────────────────────────────────────────────── */

function splitRowEl(id) { return document.getElementById('split-' + id); }

function openSplit(id) {
    const row = document.getElementById('row-' + id);
    if (!row || splitRowEl(id)) return;
    const amtEl = document.getElementById('amt-' + id);
    if (amtEl) { amtEl.readOnly = true; amtEl.classList.add('is-split'); }

    const tr = document.createElement('tr');
    tr.id = 'split-' + id;
    tr.className = 'split-row';
    const td = document.createElement('td');
    td.colSpan = row.children.length;
    td.innerHTML = '<div class="split-wrap"><span class="split-lead">Split this row:</span>' +
        LP_CATS.map(([k, label]) =>
            '<label class="split-field">' + label +
            '<input type="number" step="0.01" min="0" class="split-input" data-cat="' + k + '"' +
            ' oninput="splitChanged(' + id + ')"></label>').join('') +
        '<button type="button" class="split-close" onclick="cancelSplit(' + id + ')">Use one category instead</button>' +
        '</div>';
    tr.appendChild(td);
    row.after(tr);

    // Seed the boxes from what the row already holds.
    tr.querySelectorAll('.split-input').forEach(inp => {
        const h = hiddenFor(id, inp.dataset.cat);
        if (h) inp.value = h.value;
    });
    splitChanged(id);
}

function splitChanged(id) {
    const tr = splitRowEl(id);
    if (!tr) return;
    let total = 0;
    tr.querySelectorAll('.split-input').forEach(inp => {
        const h = hiddenFor(id, inp.dataset.cat);
        if (h) h.value = inp.value;
        total += parseFloat(inp.value) || 0;
    });
    // Left alone when the breakdown is still empty, so an amount typed before a
    // category was chosen stays on screen instead of vanishing. A row in that
    // state is caught by rowsMissingCategory() rather than saved as nothing.
    const amtEl = document.getElementById('amt-' + id);
    if (amtEl && total) amtEl.value = total.toFixed(2);
    updateRow(id);
}

function closeSplit(id) {
    const tr = splitRowEl(id);
    if (tr) tr.remove();
    const amtEl = document.getElementById('amt-' + id);
    if (amtEl) { amtEl.readOnly = false; amtEl.classList.remove('is-split'); }
}

/* Collapsing a split back to one category would silently drop the other figures,
 * so it says what it is about to do first. */
function cancelSplit(id) {
    const filled = LP_CATS.map(([k]) => k).filter(k => {
        const h = hiddenFor(id, k);
        return h && (parseFloat(h.value) || 0) > 0;
    });
    if (filled.length > 1 &&
        !confirm('This row is split across ' + filled.length + ' categories. ' +
                 'Going back to one category clears the others. Continue?')) return;
    LP_CATS.forEach(([k]) => { const h = hiddenFor(id, k); if (h && k !== filled[0]) h.value = ''; });
    const cat = document.getElementById('cat-' + id);
    if (cat) cat.value = filled[0] || '';
    closeSplit(id);
    const amtEl = document.getElementById('amt-' + id);
    const keep  = filled[0] ? hiddenFor(id, filled[0]) : null;
    if (amtEl) amtEl.value = keep ? keep.value : '';
    amountChanged(id);
}

/* A row with money but no category would post six zeroes and be dropped on the
 * floor by the server loop, so it is caught here instead. */
function rowsMissingCategory() {
    return Array.from(document.querySelectorAll('#expenseRows tr[id^="row-"]')).filter(row => {
        const id  = row.id.replace('row-', '');
        const cat = document.getElementById('cat-' + id);
        const amt = document.getElementById('amt-' + id);
        if (!cat || !amt) return false;
        const shown = parseFloat(amt.value) || 0;
        if (shown <= 0) return false;
        if (!cat.value) return true;
        if (cat.value !== '__split') return false;
        // A split whose boxes add to nothing is an amount with nowhere to go.
        const allocated = LP_CATS.reduce((sum, [k]) => {
            const h = hiddenFor(id, k);
            return sum + (h ? (parseFloat(h.value) || 0) : 0);
        }, 0);
        return allocated <= 0;
    });
}

function updateRow(id) {
    const row = document.getElementById('row-' + id);
    if (!row) return;
    let total = 0;
    row.querySelectorAll('[name="travel_amt[]"],[name="meals[]"],[name="gifts[]"],[name="misc[]"],[name="office[]"],[name="phone[]"]')
       .forEach(inp => total += getVal(inp));
    const el = document.getElementById('rowtotal-' + id);
    if (el) el.textContent = '$' + total.toFixed(2);
    updateTotals();
}
function updateTotals() {
    const rows = document.querySelectorAll('#expenseRows tr');
    let km=0, travel=0, meals=0, gifts=0, misc=0, office=0, phone=0;
    rows.forEach(row => {
        km     += getVal(row.querySelector('[name="travel_km[]"]'));
        travel += getVal(row.querySelector('[name="travel_amt[]"]'));
        meals  += getVal(row.querySelector('[name="meals[]"]'));
        gifts  += getVal(row.querySelector('[name="gifts[]"]'));
        misc   += getVal(row.querySelector('[name="misc[]"]'));
        office += getVal(row.querySelector('[name="office[]"]'));
        phone  += getVal(row.querySelector('[name="phone[]"]'));
    });
    const grand = travel+meals+gifts+misc+office+phone;
    document.getElementById('tot_km').textContent    = km    ? km.toFixed(1) + ' km' : '—';
    document.getElementById('tot_total').textContent = grand ? '$' + grand.toFixed(2) : '—';
    document.getElementById('grandTotal').textContent = '$' + grand.toFixed(2);

    // The per-category totals left the table with their columns, but they are
    // what the Treasurer reads off, so they appear under it — and only the
    // categories this voucher actually used, rather than six dashes.
    const strip = document.getElementById('catTotals');
    if (strip) {
        const parts = [['Travel', travel], ['Meals', meals], ['Gifts', gifts],
                       ['Misc', misc], ['Office', office], ['Phone', phone]]
            .filter(([, v]) => v > 0)
            .map(([label, v]) => '<span class="cat-total"><span class="cat-total-label">' +
                 label + '</span> $' + v.toFixed(2) + '</span>');
        strip.innerHTML = parts.length
            ? parts.join('') + '<span class="cat-total cat-total-grand">' +
              '<span class="cat-total-label">Total</span> $' + grand.toFixed(2) + '</span>'
            : '<span class="cat-total-empty">No amounts entered yet.</span>';
    }
}

function isPdfSrc(src) {
    return src === '__pdf__' || /\.pdf/i.test(src || '') || (src && src.startsWith('data:application/pdf'));
}

// ── Drag-and-drop ─────────────────────────────────────────────────────────────
function enableRowDrop(rowId) {
    const wrap = document.getElementById('receipt-wrap-' + rowId);
    if (!wrap) return;
    wrap.addEventListener('dragover', e => {
        e.preventDefault(); e.stopPropagation();
        wrap.classList.add('drag-over');
    });
    wrap.addEventListener('dragleave', e => {
        if (!wrap.contains(e.relatedTarget)) wrap.classList.remove('drag-over');
    });
    wrap.addEventListener('drop', e => {
        e.preventDefault(); e.stopPropagation();
        wrap.classList.remove('drag-over');
        const file = e.dataTransfer.files[0];
        if (!file) return;
        showLocalPreview(rowId, file);
        uploadAndScan(file, rowId);
    });
}

(function initGlobalDrop() {
    const dz = document.getElementById('globalDropZone');
    let counter = 0;

    document.addEventListener('dragenter', e => {
        if (![...e.dataTransfer.types].includes('Files')) return;
        counter++;
        dz.classList.add('drag-active');
    });
    document.addEventListener('dragleave', () => {
        if (--counter <= 0) { counter = 0; dz.classList.remove('drag-active'); }
    });
    document.addEventListener('dragover', e => e.preventDefault());

    dz.addEventListener('dragover', e => {
        e.preventDefault(); e.stopPropagation();
        dz.classList.add('drag-over');
    });
    dz.addEventListener('dragleave', e => {
        if (!dz.contains(e.relatedTarget)) dz.classList.remove('drag-over');
    });
    dz.addEventListener('drop', e => {
        e.preventDefault(); e.stopPropagation();
        counter = 0;
        dz.classList.remove('drag-active', 'drag-over');

        bvtuReceiptBatch(e.dataTransfer.files);
    });
})();

function triggerRowScan(rowId) { document.getElementById('file-' + rowId).click(); }
/*
 * The drop zone calls these two, and on this page they did not exist — dropping
 * a file threw "uploadAndScan is not defined" and nothing happened at all. The
 * scan logic was written inline inside handleRowScan, reachable only by clicking
 * the paperclip. It is shared now, so both ways in do the same thing.
 */
function showLocalPreview(rowId, file) {
    if (file.type === 'application/pdf') {
        showThumb(rowId, null, '__pdf__');
        return;
    }
    const reader = new FileReader();
    reader.onload = e => {
        /* Reading the file is asynchronous, and the server's "you already have
         * this one" answer is the fast path — no Vision call — so it can arrive
         * first. Without this check a declined receipt reappears on the row as
         * a thumbnail for a file the server never kept. */
        const tr = document.getElementById('row-' + rowId);
        if (tr && tr.dataset.receiptDeclined) return;
        showThumb(rowId, null, e.target.result);
    };
    reader.readAsDataURL(file);
}

function handleRowScan(input, rowId) {
    if (!input.files[0]) return;
    showLocalPreview(rowId, input.files[0]);
    uploadAndScan(input.files[0], rowId);
}

/** Put a failed upload where the person who dropped the file is looking.
 *  kept: the file was saved and only the reading failed, which is not the
 *  same as "Upload failed" — saying so sent people looking for a broken
 *  upload when the receipt was on the line all along. */
function showRowScanError(rowId, message, kept) {
    var tr = document.getElementById('row-' + rowId);
    if (tr) {
        tr.classList.add('row-flag');
        var wrap = document.getElementById('receipt-wrap-' + rowId);
        if (wrap) {
            // Its own class: .flag-label belongs to the scan's concerns marker,
            // and removing that would throw away a real flag on this row.
            var old = wrap.querySelector('.scan-error-label');
            if (old) old.remove();
            var el = document.createElement('div');
            el.className = 'scan-error-label';
            el.style.cssText = 'margin-top:.15rem;font-size:.68rem;color:#92400e;';
            el.title = message;
            el.textContent = '\u26A0 ' + (message.length > 28 ? (kept ? 'Not read \u2014 fill in' : 'Not uploaded') : message);
            wrap.appendChild(el);
        }
    }
    if (typeof showToast === 'function') showToast('\u26A0 ' + message);
    else alert(message);
}

function voucherIdForScan() { return VOUCHER_ID || 0; }

function uploadAndScan(file, rowId, allowDup) {
    const spinner = document.getElementById('spinner-' + rowId);
    if (spinner) spinner.style.display = 'block';
    const fd = new FormData();
    fd.append('receipt', file);
    /* What the row held before this upload, so "skip it" can put it back
     * rather than leaving the row stripped of a receipt it already had. */
    var prevReceipt = bvtuSnapshotRowReceipt(rowId);
    var scanTr = document.getElementById('row-' + rowId);
    if (scanTr) delete scanTr.dataset.receiptDeclined;
    /* A new try on an empty row: the last try left nothing attached, so its
     * mark no longer describes the row, and the batch total counts marks.
     * A row that already holds a receipt keeps its mark — that receipt may
     * be the unread one, and this upload is added beside it. */
    var oldErr = scanTr && rowReceipts(rowId).length === 0 && scanTr.querySelector('.scan-error-label');
    if (oldErr) oldErr.remove();

    /* The fingerprint the server compares against, and the row this upload
     * belongs to so a row cannot be flagged as a duplicate of itself. */
    if (voucherIdForScan()) fd.append('voucher_id', voucherIdForScan());
    var scanRow = document.getElementById('row-' + rowId);
    var ownId   = scanRow && scanRow.querySelector('[name="exp_id[]"]');
    if (ownId && ownId.value) fd.append('exclude_expense_id', ownId.value);
    if (allowDup) fd.append('allow_duplicate', '1');

    return fetch('lp-scan.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            if (spinner) spinner.style.display = 'none';
            /* The same file, already on a voucher. The server kept nothing and
             * scanned nothing, so there is nothing to attach until the answer
             * comes back. */
            if (data && data.duplicate && data.duplicate.certain) {
                bvtuRevertRowReceipt(rowId, prevReceipt);
                bvtuDupeAsk(data.duplicate, {
                    onProceed: function () { uploadAndScan(file, rowId, true); }
                });
                return;
            }
            if (data && data.error) {
                showRowScanError(rowId, data.error, !!data.saved_path);
                // "Scan failed, fill it in by hand" still returns a saved file;
                // a rejected upload does not, and there is nothing to fill in.
                if (!data.saved_path) return;
                bvtuMarkUnread(rowId, data.saved_path, data.sha256);
            }
            /* Read this time, after an earlier try on the row was not: the
             * warning goes, and this reading fills the line. */
            const readReplaces = (data && data.error) ? null : bvtuRowReadOk(rowId, data.sha256);
            const row = document.getElementById('row-' + rowId);
            if (!row) return;
            /*
             * Only the first receipt on a line writes the line.
             *
             * A card slip added to a filled line used to overwrite the date,
             * the description and the amounts with its own — dropping a $48
             * claim to the $12 on the slip — and then overwrite what the scan
             * had read, so the line flagged itself against a figure it had
             * just been given. The phone path has always added without
             * rewriting; this is the same rule for the paperclip.
             */
            const firstOnLine = readReplaces === null ? rowReceipts(rowId).length === 0 : readReplaces;
            if (firstOnLine) {
                if (data.date)        row.querySelector('[name="expense_date[]"]').value = data.date;
                if (data.description) row.querySelector('[name="description[]"]').value  = data.description;
                const amts = {travel_amt: data.travel_amount, meals: data.meals_amount, gifts: data.gifts_amount, misc: data.misc_amount, office: data.office_amount, phone: data.phone_amount};
                for (const [k,v] of Object.entries(amts)) {
                    if (v > 0) { const el = row.querySelector(`[name="${k}[]"]`); if(el) el.value = v.toFixed(2); }
                }
                if (data.suggested_grant_id) row.querySelector('[name="grant_id[]"]').value = data.suggested_grant_id;
                if (data.suggested_bl_id)    row.querySelector('[name="budget_line_id[]"]').value = data.suggested_bl_id;
            }
            if (data.saved_path) {
                // Added, not written over. Attaching a second file from the
                // desktop replaced the first here while the phone path added
                // it — the same action with two different outcomes depending
                // on which button you reached for.
                addRowReceipt(rowId, data.saved_path, data.original_name || data.saved_path);
                renderReceipts(rowId);
                if (readReplaces === true) bvtuMakePrimary(rowId, data.saved_path);
            }
            syncRowFromHidden(rowId);
            /* Kept with the row so the comparison still works next week, when
             * this page has been closed and reopened twice — and only for the
             * receipt those figures actually came off. */
            if (firstOnLine) {
                bvtuSetRowScanFields(rowId, data);
            } else {
            /* A second receipt on the line is another reading of it: the
             * card slip beside the itemised bill, photographed one at a time
             * rather than together. Its totals join the alternates so the
             * claim may match either — without this the desktop paperclip,
             * which has no same-bill merge, still flags the pair. */
                addRowAltTotals(rowId, [scanTotal(data)].concat(altTotals(data)));
            }

            if (data && data.duplicate) {
                bvtuDupeTell(data.duplicate, document.getElementById('row-' + rowId));
            } else {
                /* Two copies of one file in a single sitting: neither row has
                 * been saved, so the server has no record of either. Told
                 * rather than asked — it is already attached, and the row it
                 * matches is on screen. */
                var near = bvtuDupeLocal(data && data.sha256, rowId);
                if (near) bvtuDupeTell(near, document.getElementById('row-' + rowId));
            }
        })
        .catch(() => {
            if (spinner) spinner.style.display = 'none';
            showRowScanError(rowId, 'The server did not answer — the receipt was not uploaded.');
        });
}

/* ── A line's receipts ────────────────────────────────────────────────────────
 *
 * A line can need more than one: the itemised bill and the card slip. The
 * first lives in receipt_path so every page that reads that column goes on
 * working; the rest live in receipt_extra as JSON. These four functions are
 * the only things that touch those fields, so the cell can be drawn from the
 * row's own state rather than patched as files arrive.
 */
function rowReceipts(rowId) {
    var out = [];
    var p = document.getElementById('rpath-' + rowId);
    var n = document.getElementById('rorig-' + rowId);
    if (p && String(p.value).trim()) {
        out.push({ path: p.value.trim(), name: (n && n.value.trim()) || p.value.trim() });
    }
    var x = document.getElementById('rextra-' + rowId);
    if (x && String(x.value).trim()) {
        try {
            var list = JSON.parse(x.value);
            if (Object.prototype.toString.call(list) === '[object Array]') {
                list.forEach(function (r) {
                    if (r && r.path) out.push({ path: String(r.path), name: String(r.name || r.path) });
                });
            }
        } catch (e) { /* unreadable extras lose the extras, never the first */ }
    }
    return out;
}

function setRowReceipts(rowId, list) {
    var p = document.getElementById('rpath-' + rowId);
    var n = document.getElementById('rorig-' + rowId);
    var x = document.getElementById('rextra-' + rowId);
    var first = list[0] || null;
    if (p) p.value = first ? first.path : '';
    if (n) n.value = first ? first.name : '';
    if (x) x.value = list.length > 1 ? JSON.stringify(list.slice(1)) : '';
}

/** Add one, unless this exact file is already on the line. */
function addRowReceipt(rowId, path, name) {
    path = String(path || '').trim();
    if (!path) return;
    var list = rowReceipts(rowId);
    for (var i = 0; i < list.length; i++) if (list[i].path === path) return;
    list.push({ path: path, name: String(name || path) });
    setRowReceipts(rowId, list);
}

function removeRowReceiptAt(rowId, index) {
    var list = rowReceipts(rowId);
    if (index < 0 || index >= list.length) return;
    list.splice(index, 1);
    setRowReceipts(rowId, list);
}

function showThumb(rowId, savedPath, dataUrl) {
    const wrap = document.getElementById('receipt-wrap-' + rowId);
    if (!wrap) return;
    if (savedPath) addRowReceipt(rowId, savedPath, savedPath);
    renderReceipts(rowId, savedPath ? null : dataUrl);
}

/**
 * Draw the cell from the row's receipts.
 *
 * One chip per receipt — look at it, or take it off — and the add pair stays
 * put underneath, because a line wanting a second receipt is the ordinary
 * case this exists for, not an exception.
 */
function renderReceipts(rowId, pendingDataUrl) {
    const wrap = document.getElementById('receipt-wrap-' + rowId);
    if (!wrap) return;
    wrap.querySelector('.receipt-file-group')?.remove();

    const list = rowReceipts(rowId);
    const group = document.getElementById('attach-group-' + rowId);
    if (group) {
        group.style.display = '';
        const a = document.getElementById('attach-btn-' + rowId);
        if (a) a.title = list.length ? 'Add another receipt' : 'Attach a file';
        const ph = document.getElementById('phone-btn-' + rowId);
        if (ph) ph.title = list.length ? 'Add another from your phone' : 'Send one from your phone';
    }
    if (!list.length && !pendingDataUrl) return;

    const fileGroup = document.createElement('div');
    fileGroup.className = 'receipt-file-group';

    if (pendingDataUrl && !list.length) {
        const busy = document.createElement('div');
        busy.className = 'rcpt-btn receipt-has-file';
        busy.innerHTML = isPdfSrc(pendingDataUrl) ? '📕' : '📄';
        busy.title = 'Reading this one…';
        busy.addEventListener('mouseenter', e => showHoverPreview(e, pendingDataUrl));
        busy.addEventListener('mouseleave', hideHoverPreview);
        busy.addEventListener('mousemove',  moveHoverPreview);
        fileGroup.appendChild(busy);
        wrap.insertBefore(fileGroup, group || wrap.querySelector('.scan-spinner'));
        return;
    }

    /*
     * One button, whatever the line carries.
     *
     * A chip per receipt grew the row every time one was added — three
     * receipts made a row three times the height of its neighbours, in a table
     * read by scanning down it. The count rides on the icon instead, so every
     * row is the same height whether it holds one receipt or five, and the
     * list opens on demand.
     */
    const chip = document.createElement('div');
    chip.className = 'rcpt-chip';

    const many = list.length > 1;
    const first = list[0];
    const pdf = isPdfSrc(first.path);

    const look = document.createElement(many ? 'button' : 'a');
    look.className = 'rcpt-btn receipt-has-file';
    look.innerHTML = (pdf ? '📕' : '📄')
                   + (many ? '<sup class="rcpt-count">' + list.length + '</sup>' : '');
    if (many) {
        look.type = 'button';
        look.title = list.length + ' receipts on this line — click to choose one';
        look.onclick = e => { e.stopPropagation(); openReceiptChooser(rowId, look); };
    } else {
        look.title = 'Open ' + first.name;
        look.href = 'lp-receipt.php?f=' + encodeURIComponent(first.path);
        look.target = '_blank';
    }
    // The first one previews on hover either way; it is the one whose figure
    // the line was built from.
    const hoverSrc = pdf ? '__pdf__' : ('lp-receipt.php?f=' + encodeURIComponent(first.path));
    look.addEventListener('mouseenter', e => showHoverPreview(e, hoverSrc));
    look.addEventListener('mouseleave', hideHoverPreview);
    look.addEventListener('mousemove',  moveHoverPreview);
    chip.appendChild(look);

    // With one receipt the ✕ stays in the cell: taking it off should not cost
    // a trip through a list of one. With several it lives in the chooser,
    // beside the name of the thing it removes.
    if (!many) {
        const off = document.createElement('button');
        off.type = 'button';
        off.className = 'rcpt-btn receipt-remove-btn';
        off.title = 'Take this receipt off the line (the line is kept)';
        off.textContent = '✕';
        off.onclick = e => { e.stopPropagation(); removeReceiptFromRow(rowId, 0); };
        chip.appendChild(off);
    }

    fileGroup.appendChild(chip);
    wrap.insertBefore(fileGroup, group || wrap.querySelector('.scan-spinner'));
}

/** The open chooser, so a second click or an Escape closes it. */
let receiptChooserEl = null;
function closeReceiptChooser() {
    if (receiptChooserEl) { receiptChooserEl.remove(); receiptChooserEl = null; }
}
document.addEventListener('click', closeReceiptChooser);
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeReceiptChooser(); });

/** Pick one of the receipts on a line, to look at or take off. */
function openReceiptChooser(rowId, anchor) {
    const wasOpen = receiptChooserEl && receiptChooserEl.dataset.row === String(rowId);
    closeReceiptChooser();
    if (wasOpen) return;

    const list = rowReceipts(rowId);
    if (!list.length) return;

    const box = document.createElement('div');
    box.className = 'rcpt-chooser';
    box.dataset.row = String(rowId);
    box.onclick = e => e.stopPropagation();

    const head = document.createElement('div');
    head.className = 'rcpt-chooser-head';
    head.textContent = list.length + ' receipts on this line';
    box.appendChild(head);

    list.forEach(function (rec, i) {
        const line = document.createElement('div');
        line.className = 'rcpt-chooser-row';

        const open = document.createElement('a');
        open.className = 'rcpt-chooser-open';
        open.href = 'lp-receipt.php?f=' + encodeURIComponent(rec.path);
        open.target = '_blank';
        open.textContent = (isPdfSrc(rec.path) ? '📕 ' : '📄 ') + rec.name;
        open.title = 'Open ' + rec.name;
        const src = isPdfSrc(rec.path) ? '__pdf__' : ('lp-receipt.php?f=' + encodeURIComponent(rec.path));
        open.addEventListener('mouseenter', e => showHoverPreview(e, src));
        open.addEventListener('mouseleave', hideHoverPreview);
        open.addEventListener('mousemove',  moveHoverPreview);
        line.appendChild(open);

        const off = document.createElement('button');
        off.type = 'button';
        off.className = 'rcpt-chooser-off';
        off.textContent = '✕';
        off.title = 'Take this one off the line';
        off.onclick = e => {
            e.stopPropagation();
            closeReceiptChooser();
            removeReceiptFromRow(rowId, i);
        };
        line.appendChild(off);
        box.appendChild(line);
    });

    document.body.appendChild(box);
    receiptChooserEl = box;

    // Below the icon, nudged back on screen if the row sits near an edge.
    const r = anchor.getBoundingClientRect();
    const w = box.offsetWidth;
    let left = r.left + window.scrollX;
    if (left + w > window.scrollX + document.documentElement.clientWidth - 8) {
        left = window.scrollX + document.documentElement.clientWidth - w - 8;
    }
    box.style.left = Math.max(window.scrollX + 8, left) + 'px';
    box.style.top  = (r.bottom + window.scrollY + 4) + 'px';
}

/**
 * Take the receipt off a row and leave the row alone.
 *
 * Attaching to the wrong row used to mean deleting the whole line and typing
 * the date, description, amount, category and grant again — and then, because
 * the file was still recorded against the voucher, being told the photo was a
 * duplicate when it went onto the right row. It was, of itself.
 *
 * So the row's own figures are not touched. What goes is the file, what the
 * scan read off it, and the fingerprint the duplicate check matches on, which
 * is what stops the warning following the receipt to its proper home.
 *
 * The file itself stays on the server. It may be the only copy of that
 * receipt, and a mis-click should not destroy it; a row saved without a path
 * simply no longer refers to it.
 */
function removeReceiptFromRow(rowId, index) {
    const tr = document.getElementById('row-' + rowId);
    if (!tr) return;
    const list = rowReceipts(rowId);
    index = (typeof index === 'number' && index >= 0) ? index : 0;
    const going = list[index];
    if (!going) return;

    if (!confirm('Take "' + going.name + '" off this line?\n\n'
               + 'Nothing else on the line changes, and the file is kept — '
               + 'you can put it on another line.')) return;

    removeRowReceiptAt(rowId, index);
    const left = rowReceipts(rowId);

    // What the scan read, and the fingerprint the duplicate check matches on,
    // belong to the first receipt. They go only when it does — otherwise
    // removing the card slip would wipe what the itemised bill told us.
    /* The other readings describe whatever receipts were on the row, and
     * nothing records which one each figure came from. So removing any receipt
     * drops all of them: comparing strictly again can re-raise a prompt that
     * was already answered, which is harmless. Keeping a stale figure would
     * excuse a claim against a receipt no longer attached, which is not. */
    const salt = document.getElementById('salt-' + rowId);
    if (salt) salt.value = '';

    if (index === 0) {
        ['svend-', 'sdate-', 'stot-'].forEach(function (pfx) {
            const el = document.getElementById(pfx + rowId);
            if (el) el.value = '';
        });
        delete tr.dataset.billHash;
        delete tr.dataset.billVendor;
        delete tr.dataset.billDate;
        delete tr.dataset.billAmount;
    }

    renderReceipts(rowId);
    hideHoverPreview();
    showToast(left.length
        ? '\u2705 "' + going.name + '" taken off — ' + left.length + ' receipt' + (left.length === 1 ? '' : 's') + ' left on the line'
        : '\u2705 Receipt taken off the line — the line is untouched');
}

const hoverPreview = document.getElementById('receiptPreview');
function showHoverPreview(e, src) {
    const pdf = isPdfSrc(src);
    const img    = hoverPreview.querySelector('img');
    const pdfMsg = document.getElementById('hoverPdfMsg');
    if (pdf) {
        img.style.display = 'none'; img.src = '';
        if (pdfMsg) pdfMsg.style.display = 'block';
    } else {
        if (pdfMsg) pdfMsg.style.display = 'none';
        img.style.display = 'block'; img.src = src;
    }
    hoverPreview.style.display = 'block';
    positionPreview(e);
}
function hideHoverPreview() { hoverPreview.style.display = 'none'; hoverPreview.querySelector('img').src = ''; }
function moveHoverPreview(e) { positionPreview(e); }
function positionPreview(e) {
    const pad=16, w=272, h=352, vw=window.innerWidth, vh=window.innerHeight;
    let x=e.clientX+pad, y=e.clientY+pad;
    if (x+w>vw) x=e.clientX-w-pad;
    if (y+h>vh) y=e.clientY-h-pad;
    hoverPreview.style.left=x+'px'; hoverPreview.style.top=y+'px';
}
function escHtml(s) { return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

// Fill row fields from scan data — only overwrites empty fields
function fillRowFromScan(rowId, sd) {
    if (!sd) return;
    var tr = document.getElementById('row-' + rowId);
    if (!tr) return;
    var dateEl = tr.querySelector('[name="expense_date[]"]');
    if (dateEl && !dateEl.value && sd.date) dateEl.value = sd.date;
    var descEl = tr.querySelector('[name="description[]"]');
    if (descEl && !descEl.value && sd.description) descEl.value = sd.description;
    var amts = {'travel_amt[]': sd.travel_amount, 'meals[]': sd.meals_amount,
                'gifts[]': sd.gifts_amount, 'misc[]': sd.misc_amount,
                'office[]': sd.office_amount, 'phone[]': sd.phone_amount};
    Object.keys(amts).forEach(function(name) {
        var v = parseFloat(amts[name]);
        if (v > 0) {
            var el = tr.querySelector('[name="' + name + '"]');
            if (el && !parseFloat(el.value)) el.value = v.toFixed(2);
        }
    });
    if (sd.suggested_grant_id) {
        var gEl = tr.querySelector('[name="grant_id[]"]');
        if (gEl && !gEl.value) gEl.value = sd.suggested_grant_id;
    }
    if (sd.suggested_bl_id) {
        var bEl = tr.querySelector('[name="budget_line_id[]"]');
        if (bEl && !bEl.value) bEl.value = sd.suggested_bl_id;
    }
    syncRowFromHidden(rowId);
}

// Load existing expenses, then add blank rows up to 10 minimum
EXISTING.forEach(e => addRow(e));
const minRows = Math.max(0, 10 - EXISTING.length);
for (let i = 0; i < minRows; i++) addRow();

// ── QR code panel ─────────────────────────────────────────────────────────────
const VOUCHER_ID  = <?= $id ?>;
const MOBILE_URL  = <?= json_encode($mobileUrl) ?>;
let qrGenerated   = false;
let qrPanelOpen   = false;
let targetRowId   = null;

function toggleQR() {
    const panel = document.getElementById('qrPanel');
    qrPanelOpen = !qrPanelOpen;
    panel.classList.toggle('open', qrPanelOpen);
    if (qrPanelOpen && !qrGenerated) {
        generateQR();
    }
}

function phoneForRow(rowId) {
    // Open QR panel if not already open
    if (!qrPanelOpen) {
        qrPanelOpen = true;
        const panel = document.getElementById('qrPanel');
        panel.classList.add('open');
        if (!qrGenerated) generateQR();
    }
    // Set target row
    targetRowId = rowId;
    const tr      = document.getElementById('row-' + rowId);
    const descEl  = tr ? tr.querySelector('[name="description[]"]') : null;
    const label   = (descEl && descEl.value.trim()) ? descEl.value.trim() : 'Row ' + rowId;
    document.getElementById('qrTargetLabel').textContent = label;
    document.getElementById('qrTarget').style.display   = 'flex';
    // Highlight active button, clear others
    document.querySelectorAll('.receipt-phone-btn').forEach(function(b) { b.classList.remove('targeting'); });
    const btn = document.getElementById('phone-btn-' + rowId);
    if (btn) btn.classList.add('targeting');
    // Scroll QR panel into view
    document.getElementById('qrPanel').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

function clearPhoneTarget() {
    targetRowId = null;
    document.getElementById('qrTarget').style.display = 'none';
    document.querySelectorAll('.receipt-phone-btn').forEach(function(b) { b.classList.remove('targeting'); });
}

function generateQR() {
    var img = document.getElementById('qrImg');
    if (bvtuQrInto(img, MOBILE_URL, 180)) {
        qrGenerated = true;
    } else {
        img.style.display = 'none';   // the link is printed below regardless
    }
}


// ── Pending receipts polling ──────────────────────────────────────────────────
const seenReceiptIds = {};
const receiptStore   = {}; // keyed by pending receipt id

function pollPending() {
    fetch('lp-poll-receipts.php?voucher_id=' + VOUCHER_ID)
        .then(function(r) { return r.json(); })
        .then(function(d) {
            if (!d.receipts || d.receipts.length === 0) return;
            var newOnes = d.receipts.filter(function(r) { return !seenReceiptIds[r.id]; });
            if (newOnes.length === 0) return;
            newOnes.forEach(function(receipt) {
                seenReceiptIds[receipt.id] = true;
                receiptStore[receipt.id]   = receipt;
                addPendingCard(receipt);
            });
        })
        .catch(function() {});
}

/* ── Where a phone receipt goes ───────────────────────────────────────────────
 *
 * It used to land in a tray and wait to be filed by hand, so taking three photos
 * meant three trips back to the screen to say where each one went. A receipt now
 * goes to the row you pinned, or the first row without one, or a new row.
 *
 * Which makes the itemized-plus-card-slip case matter: photograph a restaurant
 * bill and then the Visa slip and you would get two rows for one meal, double
 * counting it. A second receipt from the same vendor on the same day, for an
 * amount within a tip of the first, is treated as the same bill — one row, the
 * higher of the two figures, because the difference is the tip.
 */

/** Everything the scan put in a category, or its stated total. */
function scanTotal(sd) {
    if (!sd) return 0;
    var keys = ['travel_amount','meals_amount','gifts_amount','misc_amount','office_amount','phone_amount'];
    var sum = 0;
    keys.forEach(function (k) { sum += parseFloat(sd[k]) || 0; });
    return sum > 0 ? sum : (parseFloat(sd.total_amount) || 0);
}

/**
 * The figures on the receipt that are not the one it was read as totalling.
 *
 * One photograph routinely holds the itemised bill and the card slip for the
 * same meal, and the claim matches whichever of the two the scanner did not
 * pick about half the time. Kept with the row so the reviewer can agree with
 * either rather than flagging the commonest receipt there is.
 */
function altTotals(sd) {
    var list = (sd && Array.isArray(sd.other_amounts)) ? sd.other_amounts : [];
    return list.map(function (v) { return parseFloat(v) || 0; })
               .filter(function (v) { return v > 0; });
}

/** Merge amounts into the row's list of other readings, keeping it unique. */
function addRowAltTotals(id, values) {
    var el = document.getElementById('salt-' + id);
    if (!el) return;
    var have = String(el.value || '').split(',')
                 .map(function (v) { return parseFloat(v) || 0; })
                 .filter(function (v) { return v > 0; });
    (values || []).forEach(function (v) {
        v = parseFloat(v) || 0;
        if (v > 0 && have.indexOf(v) === -1) have.push(v);
    });
    // Newest wins. Appending and then taking the first six dropped the figure
    // just added — including the one mergeIntoRow() adds for the half of the
    // bill that lost, which is the only reason that call exists.
    el.value = have.slice(-6).map(function (v) { return v.toFixed(2); }).join(',');
}

function normVendor(v) {
    return String(v || '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();
}

/** The row a receipt should join, if this is the second half of one bill. */
function findSameBillRow(sd) {
    var vendor = normVendor(sd.vendor);
    var date   = sd.date || '';
    var amount = scanTotal(sd);
    if (!vendor || !date || amount <= 0) return null;

    var match = null;
    document.querySelectorAll('#expenseRows tr').forEach(function (tr) {
        if (match || !tr.id) return;
        if (tr.dataset.billVendor !== vendor || tr.dataset.billDate !== date) return;
        var had = parseFloat(tr.dataset.billAmount) || 0;
        if (had <= 0) return;
        // Same bill, allowing for a tip either way round. Beyond about a third
        // it is more likely two genuinely separate purchases.
        var hi = Math.max(had, amount), lo = Math.min(had, amount);
        if (lo > 0 && hi / lo <= 1.35 && singleFilledCategory(tr)) match = tr;
    });
    return match;
}

/** The one category this row keeps money in, or null when it is split or empty.
 *  A split row is left alone: which part of it the tip belongs to is a guess. */
function singleFilledCategory(tr) {
    var found = null, count = 0;
    ['travel_amt','meals','gifts','misc','office','phone'].forEach(function (k) {
        var el = tr.querySelector('.hid-' + k);
        if (el && (parseFloat(el.value) || 0) > 0) { count++; found = k; }
    });
    return count === 1 ? found : null;
}

/** A row nobody has started filling in — not merely one without a receipt.
 *
 *  Every field a person can put something in counts, which it did not used to.
 *  This checked the receipt, the description, the kilometres and the hidden
 *  category amounts, and nothing else — so a row where you had typed a date and
 *  picked a category read as empty, and the next photo off your phone landed on
 *  top of it. Arriving with its own category it then met the one already there,
 *  the row turned into a split, and you were asked to sort out a mess that
 *  should never have been made.
 *
 *  A new row is created completely blank, so nothing here can mistake a freshly
 *  added row for an occupied one. When in doubt the answer is "occupied": the
 *  cost of being wrong that way is one extra empty row, and the other way is
 *  landing on somebody's work. */
function rowIsUntouched(tr) {
    // Taken by a receipt batch whose scan has not come back yet.
    if (tr.dataset.batchReserved) return false;
    var path = tr.querySelector('[name="receipt_path[]"]');
    if (!path || String(path.value).trim()) return false;

    // Anything typed.
    var typed = ['description[]', 'expense_date[]', 'exp_notes[]'];
    for (var i = 0; i < typed.length; i++) {
        var el = tr.querySelector('[name="' + typed[i] + '"]');
        if (el && String(el.value).trim()) return false;
    }

    // Anything chosen: the category, and the grant or budget line it is against.
    var picked = ['cat_sel[]', 'grant_id[]', 'budget_line_id[]'];
    for (var j = 0; j < picked.length; j++) {
        var sel = tr.querySelector('[name="' + picked[j] + '"]');
        if (sel && String(sel.value).trim()) return false;
    }

    var km = tr.querySelector('[name="travel_km[]"]');
    if (km && (parseFloat(km.value) || 0) > 0) return false;

    // The amount box as well as the hidden mirrors it writes to, so a figure
    // typed but not yet committed still counts as somebody's work.
    var amt = tr.querySelector('.cell-amount');
    if (amt && (parseFloat(amt.value) || 0) > 0) return false;

    var any = false;
    ['travel_amt','meals','gifts','misc','office','phone'].forEach(function (k) {
        var el = tr.querySelector('.hid-' + k);
        if (el && (parseFloat(el.value) || 0) > 0) any = true;
    });
    return !any;
}

function rowIdOf(tr) { return tr && tr.id ? tr.id.replace('row-', '') : null; }

/** The first row with no receipt on it yet. */
function firstFreeRowId() {
    var found = null;
    document.querySelectorAll('#expenseRows tr').forEach(function (tr) {
        if (found || !tr.id) return;
        if (rowIsUntouched(tr)) found = rowIdOf(tr);
    });
    return found;
}

/** Mark the receipt filed, so the next poll does not offer it again. */
function claimPending(id) {
    var fd = new FormData();
    fd.append('pending_id', id);
    fd.append('csrf_token', LP_CSRF);
    return fetch('lp-claim-receipt.php', { method: 'POST', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            if (!d || !d.ok) {
                // Not re-offered: it is already on a row, and putting it back
                // invites a second row against the same photo.
                alert((d && d.error) ? d.error
                    : 'That receipt is attached, but could not be marked as filed. '
                      + 'Reload before adding more so it is not attached twice.');
            }
        })
        .catch(function () {
            alert('That receipt is attached, but the server did not confirm it. '
                  + 'Reload before adding more.');
        });
}

function flashRow(tr) {
    if (!tr) return;
    tr.scrollIntoView({ behavior: 'smooth', block: 'center' });
    tr.classList.add('row-flash');
    setTimeout(function () { tr.classList.remove('row-flash'); }, 1600);
}

function putReceiptOnRow(id, receipt, sd) {
    // Added to the line, not written over what is already on it.
    var wasEmpty = rowReceipts(id).length === 0;
    addRowReceipt(id, receipt.saved_path, receipt.original_name || receipt.saved_path);
    renderReceipts(id);
    // The figures come off the first receipt. A second one joins the line
    // without re-reading the amounts off it, or the card slip would overwrite
    // the itemised breakdown it is evidence for.
    if (wasEmpty) fillRowFromScan(id, sd);
    /*
     * What the scan read describes the FIRST receipt, so only the first
     * writes it. These were being overwritten by every later receipt while
     * the comment above said the opposite: a $12 card slip joining a $48
     * itemised line left "receipt reads $12" against a $48 claim, and the
     * voucher flagged itself with "Worth a look" for a line that was right.
     */
    if (!wasEmpty) return;
    var tr = document.getElementById('row-' + id);
    if (tr) {
        tr.dataset.billVendor = normVendor(sd.vendor);
        tr.dataset.billDate   = sd.date || '';
        tr.dataset.billAmount = String(scanTotal(sd));
        tr.dataset.billHash   = receipt.sha256 || '';
    }
    var sv = document.getElementById('svend-' + id);
    var sdd = document.getElementById('sdate-' + id);
    var st = document.getElementById('stot-' + id);
    if (sv)  sv.value  = sd.vendor || '';
    if (sdd) sdd.value = sd.date || '';
    if (st)  st.value  = scanTotal(sd) > 0 ? scanTotal(sd).toFixed(2) : '';
    var sa = document.getElementById('salt-' + id);
    if (sa) sa.value = '';
    addRowAltTotals(id, altTotals(sd));
}

/** Note on the row, kept with it into the database. */
function appendRowNote(tr, text) {
    if (!tr) return;
    var el = tr.querySelector('[name="exp_notes[]"]');
    if (!el) return;
    el.value = el.value ? (el.value + ' ' + text) : text;
}

/*
 * The second half of a bill. The row keeps one receipt, so it keeps the one
 * that matches the figure being claimed — a $38 itemized receipt beside a $45
 * row is the kind of thing a Treasurer has to stop and ask about — and the
 * other file is named in the row's notes so it is not simply lost.
 */
function mergeIntoRow(tr, receipt, sd) {
    var id      = rowIdOf(tr);
    var had     = parseFloat(tr.dataset.billAmount) || 0;
    var coming  = scanTotal(sd);
    var keepNew = coming > had;
    var higher  = Math.max(had, coming);

    /*
     * Both are kept. This used to call putReceiptOnRow(), which replaced the
     * path — so the itemised bill and the card slip became one file and a note
     * reading "Also provided: …" about something nothing linked to any more.
     * The line holds them both now, and the note is no longer a substitute for
     * the file.
     *
     * The first receipt stays the one whose figure matches the claim, because
     * that is the one every page showing a single receipt will reach for: a $38
     * itemised receipt beside a $45 row is exactly what makes a Treasurer stop.
     */
    addRowReceipt(id, receipt.saved_path, receipt.original_name || receipt.saved_path);
    /* Both halves of the bill are now on the row, so both totals are readings
     * of it. The lower one is the itemised subtotal as often as not, and a
     * claim written against it is right — the row keeps the higher figure, but
     * the reviewer should not flag the other. */
    addRowAltTotals(id, altTotals(sd).concat([Math.min(had, coming)]));
    if (keepNew) {
        /* Promoted to first, so what the scan read has to describe it too —
         * otherwise the line carries the demoted receipt's figure against the
         * new one's claim and flags itself for a mismatch it just resolved. */
        var sv0 = document.getElementById('svend-' + id);
        var sd0 = document.getElementById('sdate-' + id);
        var st0 = document.getElementById('stot-' + id);
        if (sv0) sv0.value = sd.vendor || '';
        if (sd0) sd0.value = sd.date || '';
        if (st0) st0.value = coming > 0 ? coming.toFixed(2) : '';
        tr.dataset.billVendor = normVendor(sd.vendor);
        tr.dataset.billDate   = sd.date || '';
        tr.dataset.billHash   = receipt.sha256 || '';
        var list = rowReceipts(id);
        if (list.length > 1) {
            var moved = list.pop();          // the one just added
            list.unshift(moved);             // ahead of the smaller figure
            setRowReceipts(id, list);
        }
    }
    renderReceipts(id);

    // Through the hidden field the row actually posts, then resync, or the
    // screen would show the old figure while the form carried the new one.
    var cat = singleFilledCategory(tr);
    var hid = cat ? tr.querySelector('.hid-' + cat) : null;
    if (hid) hid.value = higher.toFixed(2);
    tr.dataset.billAmount = String(higher);

    if (typeof syncRowFromHidden === 'function') syncRowFromHidden(id);
    else if (typeof updateRow === 'function') updateRow(id);
    claimPending(receipt.id);
    flashRow(tr);
    showToast('🧾 Same bill as "' + ((sd.vendor || 'that receipt')) + '" — kept $'
              + higher.toFixed(2) + ', the higher of the two');
}

function addPendingCard(receipt) {
    receiptStore[receipt.id] = receipt;
    var sd = receipt.scan_data || {};

    /* ── Seen this one before? ────────────────────────────────────────────────
     *
     * Asked before the receipt is filed, and asked here rather than on the
     * phone: the phone is where the photograph is taken, the desktop is where
     * the voucher is being built and where the answer is of any use.
     *
     * Checked ahead of the same-bill merge on purpose. Two halves of one bill
     * differ by the tip; a receipt that matches to the cent is far more likely
     * the same slip photographed twice. Only the certain signal interrupts —
     * and 'skip it' still marks the receipt as filed, or the next poll would
     * offer it again five seconds later, and keep offering it.
     */
    var dupe   = receipt.duplicate || bvtuDupeLocal(receipt.sha256, null);
    var likely = (dupe && !dupe.certain) ? dupe : null;
    if (dupe && dupe.certain && !receipt.dupeAllowed) {
        bvtuDupeAsk(dupe, {
            onSkip:    function () { claimPending(receipt.id); },
            onProceed: function () { receipt.dupeAllowed = true; addPendingCard(receipt); }
        });
        return;
    }

    // The second half of a bill already on the voucher.
    var same = findSameBillRow(sd);
    if (same) {
        mergeIntoRow(same, receipt, sd);
        if (likely) bvtuDupeTell(likely, same);
        return;
    }

    // A pinned row, else the first row without a receipt, else a new one — so a
    // photo never waits to be filed by hand.
    var id = targetRowId;
    if (id) clearPhoneTarget();
    if (id) {
        var pinned = document.getElementById('row-' + id);
        var held   = pinned && pinned.querySelector('[name="receipt_path[]"]');
        // It adds now rather than replacing, so the question is whether this
        // photo belongs on that line at all — not whether to overwrite. Saying
        // "replace" sent the second half of a bill to a different row.
        if (held && String(held.value).trim() &&
            !confirm('That row already has a receipt. Add this photo to the same line?\n\n'
                   + 'Cancel to put it on a line of its own.')) {
            id = null;
        }
    }
    if (!id || !document.getElementById('row-' + id)) id = firstFreeRowId();
    if (!id) id = addRow();

    putReceiptOnRow(id, receipt, sd);
    claimPending(receipt.id);
    flashRow(document.getElementById('row-' + id));
    showToast('\u2705 ' + (sd.description || sd.vendor || 'Receipt') + ' added');
    if (likely) bvtuDupeTell(likely, document.getElementById('row-' + id));
}

// Populate the "Attach to row" dropdown with rows that have no receipt yet
// Snap a pending receipt onto an existing row (persisted when form is saved)
// Add a brand-new row pre-filled with scan data
// Poll every 5 seconds
pollPending();
setInterval(pollPending, 5000);

// ── Toast notification ────────────────────────────────────────────────────────
var toastTimer = null;
function showToast(msg) {
    var t = document.getElementById('receiptToast');
    t.textContent = msg;
    t.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function() { t.classList.remove('show'); }, 4000);
}

    /* A row with an amount and no category would post six zeroes, and the server
     * loop skips rows that total nothing — the money would vanish on save. */
    document.getElementById('voucherForm').addEventListener('submit', function (ev) {
      const bad = rowsMissingCategory();
      if (!bad.length) return;
      ev.preventDefault();
      bad.forEach(row => {
        const cat = document.getElementById('cat-' + row.id.replace('row-', ''));
        if (cat) cat.classList.add('needs-category');
      });
      bad[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
      alert(bad.length === 1
        ? 'One row has an amount but no category. Pick a category so the money lands somewhere.'
        : bad.length + ' rows have an amount but no category. Pick a category for each so the money lands somewhere.');
    });

/* Clicking Date reorders the rows themselves, so the order survives the save. */
bvtuSortByDate({
    body: '#expenseRows',
    header: '#thDate',
    after: function () { if (typeof updateTotals === 'function') updateTotals(); }
});
</script>
<div id="receiptToast"></div>
<script src="../js/pending.js?v=<?= @filemtime(__DIR__ . '/../js/pending.js') ?>"></script>
</body>
</html>
