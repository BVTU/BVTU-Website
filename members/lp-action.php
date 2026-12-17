<?php
/**
 * lp-action.php — POST-only LP voucher workflow handler
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/prod-db.php';
require_once __DIR__ . '/lp-db.php';

requireLogin();
$member = getMember();
lpEnsureTables();
lpEnsureApprovalColumns();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: lp-dashboard.php');
    exit;
}

// Approve, reject and mark-paid move union money and had no token check at all,
// so any page the signer visited could have driven them. Every form that posts
// here now carries csrfField().
csrfCheck();

$action    = $_POST['action']     ?? '';
$voucherId   = (int)($_POST['voucher_id'] ?? 0);
$note        = trim($_POST['note']         ?? '');
$paymentRef  = trim($_POST['payment_ref']  ?? '');
$paymentDate = trim($_POST['payment_date'] ?? '');
$redirect    = $_POST['redirect'] ?? 'approvals.php';

// Whitelist redirect
if (!preg_match('#^(lp-[a-z\-]+|approvals)\.php(\?.*)?$#', $redirect)) {
    $redirect = 'approvals.php';
}

try {
    if (!$voucherId) throw new RuntimeException('Invalid voucher.');
    $v = lpGetVoucher($voucherId);
    if (!$v) throw new RuntimeException('Voucher not found.');

    // Calculate total for email notifications
    $expenses = lpGetExpenses($voucherId);
    $total = array_sum(array_map('lpRowTotal', $expenses));

    switch ($action) {

        case 'submit':
            if (!lpCanCreate($member['email'])) {
                throw new RuntimeException('Only the Local President can submit vouchers.');
            }
            if (count($expenses) === 0) {
                throw new RuntimeException('Add at least one expense before submitting.');
            }
            lpSubmitVoucher($voucherId);
            lpEmailSubmitted($v, $total);
            $msg = 'Voucher submitted for Treasurer approval. They have been notified.';
            break;

        case 'treasurer_approve':
            // Asked of this voucher, not of the role alone: a vendor payment
            // has its own pair, and a page-level check here would reject the
            // signer before lpApproveAsSigner1() ever ran.
            if (!lpCanSign1For($v, $member['email'])) {
                throw new RuntimeException(lpIsVendorPayment($v)
                    ? 'The first signature on a vendor payment has to be the Treasurer.'
                    : 'Only the BVTU Treasurer can give first approval.');
            }
            $wasVendor = lpIsVendorPayment($v);
            lpApproveAsSigner1($voucherId, $member['email'], $member['name'], $note);
            $v = lpGetVoucher($voucherId); // reload
            /* A vendor payment is finished by this signature — the submission
             * was the other one — so it gets the ready-to-pay notice, not the
             * one asking a second signer to come and look. */
            if ($wasVendor) {
                lpEmailVPApproved($v, $total);
                $msg = 'Voucher approved and ready to pay.';
            } else {
                lpEmailTreasurerApproved($v, $total);
                $msg = 'Voucher approved. VP has been notified for second signature.';
            }
            break;

        case 'vp_approve':
            if (!lpCanSign2For($v, $member['email'])) {
                throw new RuntimeException(lpIsVendorPayment($v)
                    ? 'A vendor payment needs the submitter and the Treasurer, and has both.'
                    : 'Only the Vice-President can give second approval.');
            }
            lpApproveAsSigner2($voucherId, $member['email'], $member['name'], $note);
            $v = lpGetVoucher($voucherId); // reload
            lpEmailVPApproved($v, $total);
            $msg = 'Voucher approved. Treasurer notified to issue e-transfer.';
            break;

        case 'reject':
            if (!lpCanSign1For($v, $member['email']) && !lpCanSign2For($v, $member['email'])) {
                throw new RuntimeException('You do not have permission to reject this voucher.');
            }
            if (!$note) throw new RuntimeException('Please provide a reason for rejection.');
            lpRejectVoucher($voucherId, $member['email'], $member['name'], $note);
            $v = lpGetVoucher($voucherId);
            lpEmailRejected($v);
            $msg = 'Voucher rejected. The Local President has been notified.';
            break;

        case 'mark_paid':
            // Recording a payment, not signing — and this is where the form in
            // the approvals queue actually posts, so leaving it on the signing
            // rule made the newly-offered button refuse the very person it was
            // offered to.
            if (!lpCanRecordPayment($v, $member['email']) && !lpIsRecipientConfirming($v, $member['email'])) {
                throw new RuntimeException('Only the Treasurer or the President can record a payment.');
            }
            lpEnsureApprovalColumns();
            lpMarkPaid($voucherId, $member['email'], $member['name'], $note, $paymentRef, $paymentDate);
            $v = lpGetVoucher($voucherId);
            lpEmailPaid($v, $total);
            $msg = 'Voucher marked as paid. The Local President has been notified.';
            break;

        default:
            throw new RuntimeException('Unknown action.');
    }

    header('Location: ' . $redirect . '?notice=' . urlencode($msg));
    exit;

} catch (RuntimeException $e) {
    header('Location: ' . $redirect . '?error=' . urlencode($e->getMessage()));
    exit;
}
