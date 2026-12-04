<?php
/**
 * exp-claim-action.php — POST-only workflow handler for multi-item expense claims
 *
 * Mirrors lp-action.php: one form action per workflow step, whitelisted
 * redirect back to either the review queue or the claim detail page.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/exp-db.php';

requireLogin();
$member = getMember();
expEnsureTables();
expBatchEnsureTables();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: exp-dashboard.php');
    exit;
}

// Same exposure as lp-action.php: these transitions authorise payments.
csrfCheck();

$action      = $_POST['action']        ?? '';
$batchId     = (int)($_POST['batch_id'] ?? 0);
$note        = trim($_POST['note']         ?? '');
$paymentRef  = trim($_POST['payment_ref']  ?? '');
$paymentDate = trim($_POST['payment_date'] ?? '');
$redirect    = $_POST['redirect'] ?? 'approvals.php';

// Whitelist redirect targets
if (!preg_match('#^(exp-claim-(review|view)|approvals)\.php(\?.*)?$#', $redirect)) {
    $redirect = 'approvals.php';
}

try {
    if (!$batchId) throw new RuntimeException('Invalid claim.');
    $b = expBatchGet($batchId);
    if (!$b) throw new RuntimeException('Claim not found.');

    $items = expBatchGetItems($batchId);
    $total = expBatchTotal($batchId);

    switch ($action) {

        case 'submit':
            if (strtolower($b['user_email']) !== strtolower($member['email'])
                && strtolower(trim($b['submitted_by_email'] ?? '')) !== strtolower($member['email'])
                && !expCanSubmitOnBehalf($member['email'])) {
                throw new RuntimeException('You do not have permission to submit this claim.');
            }
            if (count($items) === 0) {
                throw new RuntimeException('Add at least one expense item before submitting.');
            }
            expBatchSubmit($batchId);
            $b = expBatchGet($batchId);
            expBatchEmailSubmitted($b, $total, count($items));
            $msg = 'Claim submitted for the President\'s approval. They have been notified.';
            break;

        case 'signer1_approve':
            if (!expIsEligibleSigner1($member['email'])) {
                throw new RuntimeException('Only the President can give first approval.');
            }
            expBatchApproveAsSigner1($batchId, $member['email'], $member['name'], $note);
            $b = expBatchGet($batchId);
            expBatchEmailSigner1Approved($b, $total, count($items));
            $msg = 'Claim approved. The second signer has been notified.';
            break;

        case 'signer2_approve':
            if (!expCanSign2For($b, $member['email'])) {
                throw new RuntimeException('You are not an eligible second signer for this claim.');
            }
            expBatchApproveAsSigner2($batchId, $member['email'], $member['name'], $note);
            $b = expBatchGet($batchId);
            expBatchEmailSigner2Approved($b, $total, count($items));
            $msg = 'Claim approved. It is now ready for the e-transfer.';
            break;

        case 'reject':
            if (!expIsEligibleSigner1($member['email']) && !expIsEligibleSigner2($member['email'])
                && !($b['status'] === 'signer1_approved' && expCanSign2For($b, $member['email']))) {
                throw new RuntimeException('You do not have permission to reject this claim.');
            }
            if (!$note) throw new RuntimeException('Please provide a reason for rejection.');
            expBatchReject($batchId, $member['email'], $member['name'], $note);
            $b = expBatchGet($batchId);
            expBatchEmailRejected($b);
            $msg = 'Claim rejected. The member has been notified.';
            break;

        // Re-sends the first-signature notification, which now goes to the
        // President. Action name kept so existing forms keep working.
        case 'resend_to_treasurer':
            if (!expIsAdmin($member['email'])) {
                throw new RuntimeException('Only an admin can resend notifications.');
            }
            if ($b['status'] !== 'pending') {
                throw new RuntimeException('Can only resend while the claim is still awaiting first approval.');
            }
            $total = expBatchTotal($batchId);
            $items = expBatchGetItems($batchId);
            expBatchEmailSubmitted($b, $total, count($items));
            $msg = 'First-approval notification re-sent.';
            break;

        case 'mark_paid':
            if (!expCanMarkPaid($member['email'])) {
                throw new RuntimeException('Only the President or Treasurer can mark a claim as paid.');
            }
            expEnsurePaymentColumns();
            expBatchMarkPaid($batchId, $member['email'], $member['name'], $note, $paymentRef, $paymentDate);
            $b = expBatchGet($batchId);
            expBatchEmailPaid($b, $total);
            $msg = 'Claim marked as paid. The member has been notified.';
            break;

        default:
            throw new RuntimeException('Unknown action.');
    }

    header('Location: ' . $redirect . (strpos($redirect, '?') === false ? '?' : '&') . 'notice=' . urlencode($msg));
    exit;

} catch (RuntimeException $e) {
    header('Location: ' . $redirect . (strpos($redirect, '?') === false ? '?' : '&') . 'error=' . urlencode($e->getMessage()));
    exit;
}
