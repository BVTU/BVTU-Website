<?php
/**
 * exp-db.php — Expense Reimbursement Portal database helpers
 * Include this in every Expense portal page.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/email-templates-db.php';

// The single mileage rate for the whole site — member claims and LP vouchers
// both read this, so it changes in one place each year.
define('BVTU_MILEAGE_RATE', 0.70);
date_default_timezone_set('America/Vancouver');

define('EXP_RECEIPTS_DIR', __DIR__ . '/exp-receipts/');
define('EXP_CATEGORIES', ['meals', 'travel', 'supplies', 'conference', 'accommodation', 'other']);

// ── Table creation ─────────────────────────────────────────────────────────────
function expEnsureTables(): void {
    $db = getDB();

    $db->exec("CREATE TABLE IF NOT EXISTS exp_roles (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        user_email  VARCHAR(255) NOT NULL,
        user_name   VARCHAR(255),
        role        VARCHAR(20)  NOT NULL,
        assigned_by VARCHAR(255),
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY unique_email_role (user_email, role),
        INDEX idx_email (user_email),
        INDEX idx_role  (role)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS exp_expenses (
        id                  INT AUTO_INCREMENT PRIMARY KEY,
        ref_code            VARCHAR(20)   NOT NULL UNIQUE,
        user_email          VARCHAR(255)  NOT NULL,
        user_name           VARCHAR(255)  NOT NULL,
        expense_date        DATE          NOT NULL,
        category            VARCHAR(50)   NOT NULL,
        amount              DECIMAL(10,2) NOT NULL,
        description         TEXT          NOT NULL,
        receipt_path        VARCHAR(500),
        receipt_filename    VARCHAR(255),
        extracted_vendor    VARCHAR(255),
        extracted_date      DATE,
        extracted_amount    DECIMAL(10,2),
        extraction_flag     VARCHAR(50),
        extraction_concerns TEXT,
        status              VARCHAR(30)   DEFAULT 'pending',
        signer1_email       VARCHAR(255),
        signer1_name        VARCHAR(255),
        signer1_at          DATETIME,
        signer1_note        TEXT,
        signer2_email       VARCHAR(255),
        signer2_name        VARCHAR(255),
        signer2_at          DATETIME,
        signer2_note        TEXT,
        rejected_by_email   VARCHAR(255),
        rejected_by_name    VARCHAR(255),
        rejected_at         DATETIME,
        rejection_note      TEXT,
        paid_at             DATETIME,
        paid_by_email       VARCHAR(255),
        paid_by_name        VARCHAR(255),
        payment_note        TEXT,
        created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user   (user_email),
        INDEX idx_status (status),
        INDEX idx_date   (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS exp_upload_tokens (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        token      VARCHAR(64)  NOT NULL UNIQUE,
        expense_id INT          NOT NULL,
        created_by VARCHAR(255) NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_token   (token),
        INDEX idx_expense (expense_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS exp_pending_receipts (
        id            INT AUTO_INCREMENT PRIMARY KEY,
        expense_id    INT          NOT NULL,
        saved_path    VARCHAR(500) NOT NULL,
        original_name VARCHAR(255),
        scan_json     TEXT,
        claimed       TINYINT(1)   DEFAULT 0,
        created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_expense (expense_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Receipts directory + .htaccess block
    if (!is_dir(EXP_RECEIPTS_DIR)) {
        mkdir(EXP_RECEIPTS_DIR, 0750, true);
    }
    $htaccess = EXP_RECEIPTS_DIR . '.htaccess';
    if (!file_exists($htaccess)) {
        file_put_contents($htaccess, "Require all denied\n");
    }

    expEnsureOnBehalfColumns();
}

// ── Payment tracking columns (payment_ref, payment_date) ───────────────────────
/**
 * The school year a date belongs to. September starts a new one, matching
 * lpCurrentYear() — the union's year, not the calendar's.
 */
function expSchoolYear(?string $when = null): int {
    $ts = $when ? strtotime($when) : time();
    if (!$ts) $ts = time();
    $m = (int)date('n', $ts);
    return $m >= 9 ? (int)date('Y', $ts) : (int)date('Y', $ts) - 1;
}

/**
 * Member claims had no year at all, so they could not be reported or archived
 * by school year the way vouchers, grants and budget lines already are.
 *
 * Backfilled from created_at rather than left null: a claim's year is knowable
 * from the day it was raised, and a null would quietly drop every historic
 * claim out of any year-scoped view.
 */
/** Sep–Dec belong to that calendar year; Jan–Aug to the year before. */
function expBackfillYears(): void {
    try {
        getDB()->exec(
            "UPDATE exp_batches
             SET year = CASE WHEN MONTH(created_at) >= 9
                             THEN YEAR(created_at) ELSE YEAR(created_at) - 1 END
             WHERE year IS NULL AND created_at IS NOT NULL"
        );
    } catch (Exception $e) {}
}

function expEnsureYearColumn(): bool {
    static $have = null;
    if ($have !== null) return $have;
    $have = false;
    try {
        $exists = getDB()->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='exp_batches' AND COLUMN_NAME='year'"
        )->fetchColumn();
        if ($exists) {
            $have = true;
            // The backfill used to run only in the branch that creates the
            // column. Any row inserted while the ALTER was failing — or by an
            // older deploy — kept a NULL year and was invisible in every
            // year-filtered view, silently and for ever. Catch those too.
            $gap = getDB()->query("SELECT 1 FROM exp_batches WHERE year IS NULL LIMIT 1")->fetchColumn();
            if ($gap) expBackfillYears();
            return $have;
        }

        getDB()->exec("ALTER TABLE exp_batches ADD COLUMN year INT DEFAULT NULL");
        getDB()->exec("ALTER TABLE exp_batches ADD INDEX idx_year (year)");
        expBackfillYears();
        $have = true;
    } catch (Exception $e) {
        // Non-fatal, and the callers check the return value: without the column
        // a claim is still raised (just untagged) and the year filters offer
        // nothing, rather than every member being unable to claim at all.
        $have = false;
    }
    return $have;
}

function expEnsurePaymentColumns(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $tables = ['exp_expenses', 'exp_batches'];
    $cols   = [
        'payment_ref'  => "VARCHAR(255)",
        'payment_date' => "DATE",
    ];
    foreach ($tables as $table) {
        foreach ($cols as $col => $type) {
            try {
                $exists = getDB()->query(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$table}' AND COLUMN_NAME='{$col}'"
                )->fetchColumn();
                if (!$exists) {
                    getDB()->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$type}");
                }
            } catch (Exception $e) { /* already exists */ }
        }
    }
}

// ── "Submitted on behalf of" columns ───────────────────────────────────────────
function expEnsureOnBehalfColumns(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $cols = [
        'submitted_by_email' => "VARCHAR(255)",
        'submitted_by_name'  => "VARCHAR(255)",
    ];
    foreach ($cols as $col => $type) {
        try {
            $exists = getDB()->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='exp_expenses' AND COLUMN_NAME='{$col}'"
            )->fetchColumn();
            if (!$exists) {
                getDB()->exec("ALTER TABLE exp_expenses ADD COLUMN {$col} {$type}");
            }
        } catch (Exception $e) { /* already exists */ }
    }
}

// Can this person submit an expense on behalf of another member?
// Limited to those with signing authority: President, VP, Treasurer.
function expCanSubmitOnBehalf(string $email): bool {
    return expIsPresident($email) || expIsVP($email) || expIsTreasurer($email);
}

// ── Multi-item Expense Claims ("batches") ──────────────────────────────────────
// A batch groups several individual expense items (each with its own date,
// category, amount and receipt) into ONE submission. The whole batch goes
// through a single Treasurer + second-signer approval and a single e-transfer,
// rather than signing and paying out each receipt separately. This is the
// preferred way for members to submit several receipts from the same trip
// or activity (mirrors the LP voucher workflow).

function expBatchEnsureTables(): void {
    $db = getDB();

    $db->exec("CREATE TABLE IF NOT EXISTS exp_batches (
        id                  INT AUTO_INCREMENT PRIMARY KEY,
        ref_code            VARCHAR(20)   NOT NULL UNIQUE,
        title               VARCHAR(255),
        user_email          VARCHAR(255)  NOT NULL,
        user_name           VARCHAR(255)  NOT NULL,
        submitted_by_email  VARCHAR(255),
        submitted_by_name   VARCHAR(255),
        status              VARCHAR(30)   DEFAULT 'draft',
        signer1_email       VARCHAR(255),
        signer1_name        VARCHAR(255),
        signer1_at          DATETIME,
        signer1_note        TEXT,
        signer2_email       VARCHAR(255),
        signer2_name        VARCHAR(255),
        signer2_at          DATETIME,
        signer2_note        TEXT,
        rejected_by_email   VARCHAR(255),
        rejected_by_name    VARCHAR(255),
        rejected_at         DATETIME,
        rejection_note      TEXT,
        paid_at             DATETIME,
        paid_by_email       VARCHAR(255),
        paid_by_name        VARCHAR(255),
        payment_note        TEXT,
        submitted_at        DATETIME,
        created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user   (user_email),
        INDEX idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    expEnsureYearColumn();

    $db->exec("CREATE TABLE IF NOT EXISTS exp_batch_items (
        id                  INT AUTO_INCREMENT PRIMARY KEY,
        batch_id            INT           NOT NULL,
        expense_date        DATE,
        category            VARCHAR(50)   DEFAULT 'other',
        amount              DECIMAL(10,2) NOT NULL DEFAULT 0,
        description         TEXT,
        receipt_path        VARCHAR(500),
        receipt_filename    VARCHAR(255),
        extracted_vendor    VARCHAR(255),
        extracted_date      DATE,
        extracted_amount    DECIMAL(10,2),
        extraction_flag     VARCHAR(50),
        extraction_concerns TEXT,
        sort_order          INT DEFAULT 0,
        created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_batch (batch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Mileage folded in from the old standalone tool: kilometres are stored so
    // they can be totalled later, not just described in prose.
    try {
        $hasKm = $db->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME = 'exp_batch_items' AND COLUMN_NAME = 'travel_km'"
        )->fetchColumn();
        if (!$hasKm) {
            $db->exec("ALTER TABLE exp_batch_items ADD COLUMN travel_km DECIMAL(8,1) DEFAULT NULL");
        }
    } catch (Exception $ex) {}

    expEnsureTables(); // shares EXP_RECEIPTS_DIR with single-item expenses
}

function expBatchGenerateRefCode(): string {
    $year = date('Y');
    $s = getDB()->prepare("SELECT COUNT(*) FROM exp_batches WHERE ref_code LIKE ?");
    $s->execute(["BAT-{$year}-%"]);
    $n = (int)$s->fetchColumn() + 1;
    return 'BAT-' . $year . '-' . str_pad($n, 4, '0', STR_PAD_LEFT);
}

function expBatchGet(int $id): ?array {
    $s = getDB()->prepare("SELECT * FROM exp_batches WHERE id=? LIMIT 1");
    $s->execute([$id]);
    $r = $s->fetch();
    return $r ?: null;
}

function expBatchGetItems(int $batchId): array {
    $s = getDB()->prepare("SELECT * FROM exp_batch_items WHERE batch_id=? ORDER BY sort_order, id");
    $s->execute([$batchId]);
    return $s->fetchAll();
}

function expBatchTotal(int $batchId): float {
    $s = getDB()->prepare("SELECT COALESCE(SUM(amount),0) FROM exp_batch_items WHERE batch_id=?");
    $s->execute([$batchId]);
    return (float)$s->fetchColumn();
}

/**
 * Get the member's existing draft batch, or create a new one.
 * $targetEmail/$targetName: who the batch is FOR (may differ from the
 * logged-in member when an exec submits on someone else's behalf).
 */
function expBatchGetOrCreateDraft(string $targetEmail, string $targetName, string $submittedByEmail = '', string $submittedByName = ''): array {
    $targetEmail = strtolower(trim($targetEmail));
    $db = getDB();

    $where  = "user_email = ? AND status = 'draft'";
    $params = [$targetEmail];
    if ($submittedByEmail) {
        $where   .= " AND submitted_by_email = ?";
        $params[] = strtolower(trim($submittedByEmail));
    } else {
        $where .= " AND (submitted_by_email IS NULL OR submitted_by_email = '')";
    }

    $s = $db->prepare("SELECT * FROM exp_batches WHERE {$where} ORDER BY id DESC LIMIT 1");
    $s->execute($params);
    $batch = $s->fetch();
    if ($batch) return $batch;

    $refCode = expBatchGenerateRefCode();
    $hasYear = expEnsureYearColumn();

    $cols = 'ref_code, user_email, user_name, submitted_by_email, submitted_by_name, status';
    $vals = "?,?,?,?,?,'draft'";
    $args = [
        $refCode,
        $targetEmail,
        $targetName,
        $submittedByEmail ? strtolower(trim($submittedByEmail)) : null,
        $submittedByName  ?: null,
    ];
    if ($hasYear) { $cols .= ', year'; $vals .= ',?'; $args[] = expSchoolYear(); }

    $db->prepare("INSERT INTO exp_batches ({$cols}) VALUES ({$vals})")->execute($args);

    return expBatchGet((int)$db->lastInsertId());
}

/**
 * $year: 0, the default, is every year — the behaviour before the column
 * existed, so no caller changes meaning by not passing one. Approvals in
 * particular must keep showing unfinished work whatever year it was raised in.
 */
function expBatchGetByMember(string $email, int $year = 0): array {
    $sql    = "SELECT * FROM exp_batches WHERE user_email=?";
    $params = [strtolower(trim($email))];
    if ($year > 0 && expEnsureYearColumn()) { $sql .= " AND year=?"; $params[] = $year; }
    $s = getDB()->prepare($sql . " ORDER BY created_at DESC");
    $s->execute($params);
    return $s->fetchAll();
}

function expBatchGetAll(string $status = '', int $year = 0): array {
    $sql    = "SELECT * FROM exp_batches";
    $where  = [];
    $params = [];
    if ($status) { $where[] = "status=?"; $params[] = $status; }
    if ($year > 0 && expEnsureYearColumn()) { $where[] = "year=?"; $params[] = $year; }
    if ($where) $sql .= " WHERE " . implode(' AND ', $where);
    // Ordering follows $status exactly as it did before the year parameter
    // existed: a queue reads oldest-first, a history reads newest-first.
    $sql .= $status
        ? " ORDER BY submitted_at ASC, created_at ASC"
        : " ORDER BY created_at DESC";
    $s = getDB()->prepare($sql);
    $s->execute($params);
    return $s->fetchAll();
}

/** School years that have claims, newest first, always including this one. */
function expYearsWithClaims(): array {
    if (!expEnsureYearColumn()) return [expSchoolYear()];
    $years = [];
    try {
        foreach (getDB()->query("SELECT DISTINCT year FROM exp_batches WHERE year IS NOT NULL")
                        ->fetchAll(PDO::FETCH_COLUMN) as $y) {
            if ((int)$y > 0) $years[(int)$y] = true;
        }
    } catch (Exception $e) {}
    $years[expSchoolYear()] = true;
    $years = array_keys($years);
    rsort($years);
    return $years;
}

// ── Batch workflow transitions (mirrors single-item exp workflow) ─────────────

function expBatchSubmit(int $id): void {
    $b = expBatchGet($id);
    if (!$b) throw new RuntimeException("Claim #{$id} not found.");
    if ($b['status'] !== 'draft') throw new RuntimeException("Only draft claims can be submitted.");
    if (!expBatchGetItems($id)) throw new RuntimeException("Add at least one expense item before submitting.");

    getDB()->prepare(
        "UPDATE exp_batches SET status='pending', submitted_at=NOW() WHERE id=?"
    )->execute([$id]);
    expCopyReceiptsToOneDrive('exp', $id);
}

/**
 * Copy a claim's or voucher's receipts to the Treasurer's OneDrive once the
 * page has been sent — see od-receipts.php. Loaded only here, so pages that
 * never submit anything do not load the OneDrive code, and nothing it does
 * can stop a submission going through.
 */
function expCopyReceiptsToOneDrive(string $source, int $id): void {
    try {
        require_once __DIR__ . '/od-receipts.php';
        odrAfterResponse($source, $id);
    } catch (\Throwable $e) {
        error_log('expCopyReceiptsToOneDrive ' . $source . ' #' . $id . ': ' . $e->getMessage());
    }
}

/**
 * Would this person be signing their own claim?
 *
 * The same test the guard below throws on, exposed so a page can decline to
 * offer the button in the first place. The approvals queue was showing "Approve"
 * on the President's own voucher purely because they hold the role — the server
 * refused it, but only after it had been clicked, and the queue counted it as
 * waiting on them.
 */
function expWouldSelfSign(string $signerEmail, ?string $beneficiaryEmail, ?string $submitterEmail = null): bool {
    $signer = strtolower(trim($signerEmail));
    foreach ([$beneficiaryEmail, $submitterEmail] as $conflict) {
        if ($conflict && strtolower(trim($conflict)) === $signer) return true;
    }
    return false;
}

/**
 * Two signatures only count if neither is the claimant. Blocks both the person
 * being reimbursed and whoever filed on their behalf, since either signing is
 * self-authorisation. Role checks alone don't cover this: expIsTreasurer()
 * returns true for the President via expIsAdmin(), so without this the
 * President could sign their own LP voucher as first signer — the exact thing
 * the VP substitution exists to prevent.
 */
function expAssertNotOwnClaim(string $signerEmail, ?string $beneficiaryEmail, ?string $submitterEmail = null): void {
    if (expWouldSelfSign($signerEmail, $beneficiaryEmail, $submitterEmail)) {
        throw new RuntimeException(
            'You cannot sign a claim you submitted or are being reimbursed for. '
          . 'It needs two signatures from other officers.'
        );
    }
}

function expBatchApproveAsSigner1(int $id, string $email, string $name, string $note = ''): void {
    $b = expBatchGet($id);
    if (!$b) throw new RuntimeException("Claim #{$id} not found.");
    if ($b['status'] !== 'pending') {
        throw new RuntimeException("Cannot approve as Signer 1: claim is not awaiting the President's approval (current: {$b['status']}).");
    }
    expAssertNotOwnClaim($email, $b['user_email'] ?? null, $b['submitted_by_email'] ?? null);
    if (!expIsEligibleSigner1($email)) {
        throw new RuntimeException("Only the President can give first approval on a member claim.");
    }
    getDB()->prepare(
        "UPDATE exp_batches SET status='signer1_approved',
            signer1_email=?, signer1_name=?, signer1_at=NOW(), signer1_note=?
         WHERE id=?"
    )->execute([$email, $name, $note ?: null, $id]);
}

function expBatchReject(int $id, string $email, string $name, string $note): void {
    $b = expBatchGet($id);
    if (!$b) throw new RuntimeException("Claim #{$id} not found.");
    if (!in_array($b['status'], ['pending', 'signer1_approved'])) {
        throw new RuntimeException("Cannot reject: claim is not in a rejectable state (current: {$b['status']}).");
    }
    if (!expIsTreasurer($email) && !expIsEligibleSigner2($email)
        && !($b['status'] === 'signer1_approved' && expCanSign2For($b, $email))) {
        throw new RuntimeException("You do not have permission to reject this claim.");
    }
    if (!$note) throw new RuntimeException("A rejection note is required.");

    getDB()->prepare(
        "UPDATE exp_batches SET status='rejected',
            rejected_by_email=?, rejected_by_name=?, rejected_at=NOW(), rejection_note=?
         WHERE id=?"
    )->execute([$email, $name, $note, $id]);
}

function expBatchApproveAsSigner2(int $id, string $email, string $name, string $note = ''): void {
    $b = expBatchGet($id);
    if (!$b) throw new RuntimeException("Claim #{$id} not found.");
    if ($b['status'] !== 'signer1_approved') {
        throw new RuntimeException("Cannot approve as Signer 2: claim must have the President's approval first (current: {$b['status']}).");
    }
    expAssertNotOwnClaim($email, $b['user_email'] ?? null, $b['submitted_by_email'] ?? null);
    if (!expCanSign2For($b, $email)) {
        throw new RuntimeException(expBatchTreasurerIsClaimant($b)
            ? "This is the Treasurer's own claim, so the Vice-President gives the second approval."
            : "Only the Treasurer can give second approval on a member claim.");
    }
    if ($email === $b['signer1_email']) {
        throw new RuntimeException("Signer 2 cannot be the same person as Signer 1.");
    }
    getDB()->prepare(
        "UPDATE exp_batches SET status='signer2_approved',
            signer2_email=?, signer2_name=?, signer2_at=NOW(), signer2_note=?
         WHERE id=?"
    )->execute([$email, $name, $note ?: null, $id]);
}

function expBatchMarkPaid(int $id, string $email, string $name, string $paymentNote, string $paymentRef = '', string $paymentDate = ''): void {
    $b = expBatchGet($id);
    if (!$b) throw new RuntimeException("Claim #{$id} not found.");
    if ($b['status'] !== 'signer2_approved') {
        throw new RuntimeException("Cannot mark as paid: claim must have both signatures first (current: {$b['status']}).");
    }
    if (!expCanMarkPaid($email)) {
        throw new RuntimeException("Only the President or Treasurer can mark a claim as paid.");
    }
    if (expWouldSelfSign($email, $b['user_email'] ?? null)) {
        throw new RuntimeException("You cannot record the payment of your own claim.");
    }
    $pd = ($paymentDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate)) ? $paymentDate : date('Y-m-d');
    getDB()->prepare(
        "UPDATE exp_batches SET status='paid',
            paid_at=NOW(), paid_by_email=?, paid_by_name=?, payment_note=?, payment_ref=?, payment_date=?
         WHERE id=?"
    )->execute([$email, $name, $paymentNote ?: null, $paymentRef ?: null, $pd, $id]);
}

// ── Batch email notifications ──────────────────────────────────────────────────

function _expBatchDetailBox(array $b, float $total, int $itemCount): string {
    $html  = '<div class="detail-box">';
    $html .= '<div class="row"><span class="lbl">Reference</span><span class="val">' . htmlspecialchars($b['ref_code']) . '</span></div>';
    $html .= '<div class="row"><span class="lbl">Member</span><span class="val">' . htmlspecialchars($b['user_name']) . '</span></div>';
    $html .= '<div class="row"><span class="lbl">Email</span><span class="val">' . htmlspecialchars($b['user_email']) . '</span></div>';
    if (!empty($b['submitted_by_email']) && strtolower($b['submitted_by_email']) !== strtolower($b['user_email'])) {
        $html .= '<div class="row"><span class="lbl">Submitted by</span><span class="val">' . htmlspecialchars($b['submitted_by_name'] ?: $b['submitted_by_email']) . ' (on behalf of member)</span></div>';
    }
    if (!empty($b['title'])) {
        $html .= '<div class="row"><span class="lbl">Description</span><span class="val">' . htmlspecialchars($b['title']) . '</span></div>';
    }
    $html .= '<div class="row"><span class="lbl">Items</span><span class="val">' . $itemCount . ' receipt' . ($itemCount === 1 ? '' : 's') . '</span></div>';
    $html .= '<div class="row"><span class="lbl">Total</span><span class="val">$' . number_format($total, 2) . '</span></div>';
    $html .= '</div>';
    return $html;
}

function expBatchEmailSubmitted(array $b, float $total, int $itemCount): void {
    $onBehalf = !empty($b['submitted_by_email'])
             && strtolower($b['submitted_by_email']) !== strtolower($b['user_email']);

    $tv    = ['{{ref}}' => $b['ref_code'],
              '{{submitter}}' => ($b['submitted_by_name'] ?? '') ?: ($b['submitted_by_email'] ?? '')];
    $intro = emailTplBlock('claim_submitted', $onBehalf ? 'on_behalf' : 'intro', $tv);
    $body = $intro
          . _expBatchDetailBox($b, $total, $itemCount)
          . emailTplBlock('claim_submitted', 'outro', $tv)
          . '<p><a class="btn" href="' . (defined('SITE_URL') ? SITE_URL : 'https://bvtu.ca') . '/members/exp-claim-view.php?id=' . (int)$b['id'] . '">View Your Claim</a></p>';
    expNotify(
        $b['user_email'],
        emailTplSubject('claim_submitted', $tv),
        _expHtmlWrap('Expense Claim Submitted', $body)
    );

    $submitterLine = $onBehalf
        ? '<p><strong>' . htmlspecialchars($b['submitted_by_name'] ?: $b['submitted_by_email']) . '</strong> has submitted a new expense claim on behalf of <strong>' . htmlspecialchars($b['user_name']) . '</strong> (' . $itemCount . ' item' . ($itemCount === 1 ? '' : 's') . ', $' . number_format($total, 2) . ') for your review.</p>'
        : '<p><strong>' . htmlspecialchars($b['user_name']) . '</strong> has submitted a new expense claim (' . $itemCount . ' item' . ($itemCount === 1 ? '' : 's') . ', $' . number_format($total, 2) . ') for your review.</p>';
    $treasurerBody = $submitterLine
                   . _expBatchDetailBox($b, $total, $itemCount)
                   . '<p><a class="btn" href="' . (defined('SITE_URL') ? SITE_URL : 'https://bvtu.ca') . '/members/approvals.php">Review in Expense Portal</a></p>';
    foreach (expGetSigner1Emails() as $email) {
        expNotify(
            $email,
            'New Expense Claim for Review — ' . $b['ref_code'],
            _expHtmlWrap('New Expense Claim Submitted', $treasurerBody)
        );
    }

}

function expBatchEmailSigner1Approved(array $b, float $total, int $itemCount): void {
    $body = '<p>The following expense claim has been approved by the BVTU President (<strong>' . htmlspecialchars($b['signer1_name']) . '</strong>) and now requires a second signature.</p>'
          . _expBatchDetailBox($b, $total, $itemCount)
          . '<p><a class="btn" href="' . (defined('SITE_URL') ? SITE_URL : 'https://bvtu.ca') . '/members/approvals.php">Review &amp; Sign in Expense Portal</a></p>';
    foreach (expGetSigner2EmailsFor($b) as $email) {
        expNotify(
            $email,
            'Second Signature Required — ' . $b['ref_code'],
            _expHtmlWrap('Second Signature Required', $body)
        );
    }
}

function expBatchEmailSigner2Approved(array $b, float $total, int $itemCount): void {
    $tv = ['{{ref}}' => $b['ref_code'], '{{email}}' => $b['user_email']];
    $memberBody = emailTplBlock('claim_authorized', 'intro', $tv)
                . _expBatchDetailBox($b, $total, $itemCount)
                . emailTplBlock('claim_authorized', 'payment', $tv)
                . '<p><a class="btn" href="' . (defined('SITE_URL') ? SITE_URL : 'https://bvtu.ca') . '/members/exp-claim-view.php?id=' . (int)$b['id'] . '">View Your Claim</a></p>';
    expNotify(
        $b['user_email'],
        emailTplSubject('claim_authorized', $tv),
        _expHtmlWrap('Expense Claim Authorized — Payment Coming', $memberBody)
    );

    $treasurerBody = '<p>This expense claim has received both required signatures and is <strong>ready for payment</strong>.</p>'
                   . _expBatchDetailBox($b, $total, $itemCount)
                   . '<div class="detail-box" style="background:#f0fdf4;border-color:#bbf7d0;">'
                   . '<div class="row"><span class="lbl">Send e-transfer to</span><span class="val">' . htmlspecialchars($b['user_email']) . '</span></div>'
                   . '<div class="row"><span class="lbl">Amount</span><span class="val">$' . number_format($total, 2) . '</span></div>'
                   . '<div class="row"><span class="lbl">Message / Ref</span><span class="val">' . htmlspecialchars($b['ref_code']) . '</span></div>'
                   . '</div>'
                   . '<p><a class="btn" href="' . (defined('SITE_URL') ? SITE_URL : 'https://bvtu.ca') . '/members/approvals.php">Open Approvals &amp; Payments</a></p>';
    // Not the person being paid: the Treasurer's own claim is paid by the President.
    $payee = strtolower(trim((string)$b['user_email']));
    foreach (array_diff(expGetPayerEmails(), [$payee]) as $email) {
        expNotify(
            $email,
            'Ready to Pay — ' . $b['ref_code'],
            _expHtmlWrap('Expense Claim Ready for Payment', $treasurerBody)
        );
    }
}

function expBatchEmailRejected(array $b): void {
    $tv   = ['{{ref}}' => $b['ref_code']];
    $body = emailTplBlock('claim_rejected', 'intro', $tv)
          . '<div class="detail-box">'
          . '<div class="row"><span class="lbl">Reference</span><span class="val">' . htmlspecialchars($b['ref_code']) . '</span></div>'
          . '<div class="row"><span class="lbl">Rejected by</span><span class="val">' . htmlspecialchars($b['rejected_by_name'] ?? '—') . '</span></div>'
          . '<div class="row"><span class="lbl">Reason</span><span class="val">' . htmlspecialchars($b['rejection_note'] ?? '—') . '</span></div>'
          . '</div>'
          . emailTplBlock('claim_rejected', 'outro', $tv)
          . '<p><a class="btn" href="' . (defined('SITE_URL') ? SITE_URL : 'https://bvtu.ca') . '/members/exp-claim-view.php?id=' . (int)$b['id'] . '">View Your Claim</a></p>';
    expNotify(
        $b['user_email'],
        emailTplSubject('claim_rejected', $tv),
        _expHtmlWrap('Expense Claim Rejected', $body)
    );
}

function expBatchEmailPaid(array $b, float $total): void {
    $tv   = ['{{ref}}' => $b['ref_code']];
    $body = emailTplBlock('claim_paid', 'intro', $tv)
          . '<div class="detail-box">'
          . '<div class="row"><span class="lbl">Reference</span><span class="val">' . htmlspecialchars($b['ref_code']) . '</span></div>'
          . '<div class="row"><span class="lbl">Amount</span><span class="val">$' . number_format($total, 2) . '</span></div>'
          . '<div class="row"><span class="lbl">Paid by</span><span class="val">' . htmlspecialchars($b['paid_by_name'] ?? '—') . '</span></div>'
          . '<div class="row"><span class="lbl">Date</span><span class="val">' . ($b['paid_at'] ? date('F j, Y', strtotime($b['paid_at'])) : '—') . '</span></div>'
          . '</div>'
          . emailTplBlock('claim_paid', 'outro', $tv)
          . '<p><a class="btn" href="' . (defined('SITE_URL') ? SITE_URL : 'https://bvtu.ca') . '/members/exp-claim-view.php?id=' . (int)$b['id'] . '">View Your Claim</a></p>';
    expNotify(
        $b['user_email'],
        emailTplSubject('claim_paid', $tv),
        _expHtmlWrap('Payment Sent', $body)
    );
}

// ── Ref code generation ────────────────────────────────────────────────────────
function expGenerateRefCode(): string {
    $year = date('Y');
    $s = getDB()->prepare("SELECT COUNT(*) FROM exp_expenses WHERE ref_code LIKE ?");
    $s->execute(["EXP-{$year}-%"]);
    $n = (int)$s->fetchColumn() + 1;
    return 'EXP-' . $year . '-' . str_pad($n, 4, '0', STR_PAD_LEFT);
}

// ── Role helpers ───────────────────────────────────────────────────────────────

function expGetRoles(string $email): array {
    $roles = [];
    if (expIsAdmin($email)) {
        $roles[] = 'admin';
    }
    $s = getDB()->prepare("SELECT role FROM exp_roles WHERE user_email=?");
    $s->execute([strtolower(trim($email))]);
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $r) {
        if (!in_array($r, $roles)) {
            $roles[] = $r;
        }
    }
    return $roles;
}

function expHasRole(string $email, string $role): bool {
    $s = getDB()->prepare("SELECT COUNT(*) FROM exp_roles WHERE user_email=? AND role=?");
    $s->execute([strtolower(trim($email)), $role]);
    return (int)$s->fetchColumn() > 0;
}

function expHasExecRole(string $email, string $role): bool {
    $s = getDB()->prepare("SELECT COUNT(*) FROM exec_roles WHERE user_email=? AND role=?");
    $s->execute([strtolower(trim($email)), $role]);
    return (int)$s->fetchColumn() > 0;
}

function expIsAdmin(string $email): bool {
    if (defined('EXPENSE_ADMIN_EMAIL') && strtolower(trim($email)) === strtolower(trim(EXPENSE_ADMIN_EMAIL))) {
        return true;
    }
    if (defined('PROD_ADMIN_EMAIL') && strtolower(trim($email)) === strtolower(trim(PROD_ADMIN_EMAIL))) {
        return true;
    }
    return expHasRole($email, 'admin');
}

function expIsTreasurer(string $email): bool {
    // Checks exp_roles OR exec_roles (treasurer slug matches in both)
    return expHasRole($email, 'treasurer') || expHasExecRole($email, 'treasurer') || expIsAdmin($email);
}

function expIsVP(string $email): bool {
    // exp_roles uses 'vp'; exec_roles uses 'vice_president'
    return expHasRole($email, 'vp') || expHasExecRole($email, 'vice_president');
}

function expIsPresident(string $email): bool {
    // exp_roles uses 'president'; exec_roles uses 'president'
    return expHasRole($email, 'president') || expHasExecRole($email, 'president') || expIsAdmin($email);
}

/**
 * Strictly the assigned Treasurer. Unlike expIsTreasurer(), which also returns
 * true for the President via expIsAdmin() — convenient for read access, wrong
 * for deciding who may give a particular signature.
 */
function expIsTreasurerRole(string $email): bool {
    return expHasRole($email, 'treasurer') || expHasExecRole($email, 'treasurer');
}

/**
 * Member claims are signed President first, then Treasurer: the President
 * authorises the spend, the Treasurer verifies and pays. (LP vouchers run
 * Treasurer then VP, because the President is the claimant there — see
 * lpCanSign1()/lpCanSign2().)
 */
function expIsEligibleSigner1(string $email): bool {
    return expIsPresident($email);
}

function expIsEligibleSigner2(string $email): bool {
    return expIsTreasurerRole($email);
}

/**
 * Is the Treasurer on the claimant side of this member claim — the member
 * being reimbursed, or whoever filed it? Then they cannot give the second
 * signature, and the VP gives it instead (Cody, 2026-12-04). Same substitution
 * the LP vouchers make for the President.
 */
function expBatchTreasurerIsClaimant(array $b): bool {
    foreach ([$b['user_email'] ?? '', $b['submitted_by_email'] ?? ''] as $e) {
        if (trim((string)$e) !== '' && expIsTreasurerRole((string)$e)) return true;
    }
    return false;
}

/**
 * Who may give the SECOND signature on this particular claim: the Treasurer,
 * or the VP when the claim is the Treasurer's own. Per claim, never per
 * person — a page-level flag cannot know whose claim it is.
 */
function expCanSign2For(array $b, string $email): bool {
    if (expWouldSelfSign($email, $b['user_email'] ?? null, $b['submitted_by_email'] ?? null)) return false;
    return expBatchTreasurerIsClaimant($b) ? expIsVP($email) : expIsTreasurerRole($email);
}

/** What to call the second signature on this claim. */
function expBatchSecondSignerRole(array $b): string {
    $who = trim((string)($b['signer2_email'] ?? ''));
    if ($who !== '') return expIsTreasurerRole($who) ? 'Treasurer' : (expIsVP($who) ? 'Vice-President' : 'second signer');
    return expBatchTreasurerIsClaimant($b) ? 'Vice-President' : 'Treasurer';
}

/** Either officer may record the e-transfer on a member claim. */
function expCanMarkPaid(string $email): bool {
    return expIsPresident($email) || expIsTreasurerRole($email);
}

function expCanReview(string $email): bool {
    return expIsTreasurer($email) || expIsEligibleSigner2($email) || expIsVP($email) || expIsAdmin($email);
}

/**
 * Does any record reference the receipt saved under this filename, and does one
 * of them belong to this viewer?
 *
 * Receipts are identified only by their filename, so every table that stores
 * one has to be listed here. Two separate answers come back because they mean
 * different things: "no record references this file" is not the same as "this
 * file is not yours", and neither is the same as the file being absent.
 *
 * The ownership test asks whether ANY matching row belongs to the viewer, not
 * who the first matching row belongs to. A filename arrives from a form field
 * (exp-submit.php) and is not proof of who uploaded it, so two rows can name
 * the same file; picking one of them would hand access to whoever happened to
 * be listed first.
 *
 * Returns ['row' => bool, 'owned' => bool].
 */
function expReceiptAccess(string $file, string $viewerEmail): array {
    $db     = getDB();
    $viewer = strtolower(trim($viewerEmail));

    $lookups = [
        ['SELECT LOWER(TRIM(user_email)) FROM exp_expenses
          WHERE receipt_path = ?', 'exp_expenses'],

        // Phone-uploaded receipts live here until the browser claims them. The
        // placeholder expense they hang off is swept after 24 hours, so this
        // stops matching the day after an upload.
        ['SELECT LOWER(TRIM(e.user_email)) FROM exp_pending_receipts pr
          JOIN exp_expenses e ON e.id = pr.expense_id
          WHERE pr.saved_path = ?', 'exp_pending_receipts'],

        // Multi-item claims. Their receipts are written straight to disk by
        // exp-scan.php and recorded only here — they never touch exp_expenses,
        // so leaving this out made every receipt on a claim unviewable.
        // submitted_by_email counts as well: someone filing on another
        // member's behalf uploaded the photo and is not a reviewer.
        ['SELECT LOWER(TRIM(b.user_email)) FROM exp_batch_items i
          JOIN exp_batches b ON b.id = i.batch_id
          WHERE i.receipt_path = ?
          UNION
          SELECT LOWER(TRIM(b.submitted_by_email)) FROM exp_batch_items i
          JOIN exp_batches b ON b.id = i.batch_id
          WHERE i.receipt_path = ?', 'exp_batch_items'],
    ];

    $row   = false;
    $owned = false;

    foreach ($lookups as [$sql, $label]) {
        try {
            $s = $db->prepare($sql);
            $s->execute(array_fill(0, substr_count($sql, '?'), $file));
            foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $email) {
                if ($email === null || $email === '') continue;
                $row = true;
                if ($email === $viewer) $owned = true;
            }
        } catch (\Throwable $e) {
            // A table that does not exist yet must not stop us asking the
            // others — but a real failure here silently makes a receipt
            // ownerless, so it does not get to pass unnoticed.
            error_log('expReceiptAccess: ' . $label . ' lookup failed: ' . $e->getMessage());
        }
    }

    return ['row' => $row, 'owned' => $owned];
}

// ── Expense CRUD ───────────────────────────────────────────────────────────────

function expCreate(
    string $userEmail,
    string $userName,
    string $expenseDate,
    string $category,
    float $amount,
    string $description,
    string $receiptPath = '',
    string $receiptFilename = '',
    array $scanData = [],
    string $submittedByEmail = '',
    string $submittedByName = ''
): int {
    $db      = getDB();
    $refCode = expGenerateRefCode();
    expEnsureOnBehalfColumns();

    $db->prepare(
        "INSERT INTO exp_expenses
         (ref_code, user_email, user_name, expense_date, category, amount, description,
          receipt_path, receipt_filename, extracted_vendor, extracted_date, extracted_amount,
          extraction_flag, extraction_concerns, submitted_by_email, submitted_by_name, status)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'pending')"
    )->execute([
        $refCode,
        strtolower(trim($userEmail)),
        $userName,
        $expenseDate,
        $category,
        round($amount, 2),
        $description,
        $receiptPath    ?: null,
        $receiptFilename ?: null,
        $scanData['vendor']   ?? null,
        $scanData['date']     ?? null,
        isset($scanData['amount']) && is_numeric($scanData['amount'])
            ? round((float)$scanData['amount'], 2)
            : null,
        $scanData['flag']     ?? null,
        $scanData['concerns'] ?? null,
        $submittedByEmail ? strtolower(trim($submittedByEmail)) : null,
        $submittedByName  ?: null,
    ]);

    return (int)$db->lastInsertId();
}

function expGet(int $id): ?array {
    $s = getDB()->prepare("SELECT * FROM exp_expenses WHERE id=? LIMIT 1");
    $s->execute([$id]);
    $r = $s->fetch();
    return $r ?: null;
}

function expGetByMember(string $email): array {
    $s = getDB()->prepare(
        "SELECT * FROM exp_expenses WHERE user_email=? ORDER BY created_at DESC"
    );
    $s->execute([strtolower(trim($email))]);
    return $s->fetchAll();
}

function expGetAll(array $filters = [], int $limit = 200, int $offset = 0): array {
    $where  = ['1=1'];
    $params = [];

    if (!empty($filters['status'])) {
        $where[]  = 'status = ?';
        $params[] = $filters['status'];
    }
    if (!empty($filters['email'])) {
        $where[]  = 'user_email = ?';
        $params[] = strtolower(trim($filters['email']));
    }
    if (!empty($filters['date_from'])) {
        $where[]  = 'expense_date >= ?';
        $params[] = $filters['date_from'];
    }
    if (!empty($filters['date_to'])) {
        $where[]  = 'expense_date <= ?';
        $params[] = $filters['date_to'];
    }
    if (!empty($filters['category'])) {
        $where[]  = 'category = ?';
        $params[] = $filters['category'];
    }
    if (!empty($filters['email_search'])) {
        $where[]  = 'user_email LIKE ?';
        $params[] = '%' . $filters['email_search'] . '%';
    }

    $sql = "SELECT * FROM exp_expenses WHERE " . implode(' AND ', $where)
         . " ORDER BY created_at DESC LIMIT " . (int)$limit . " OFFSET " . (int)$offset;

    $s = getDB()->prepare($sql);
    $s->execute($params);
    return $s->fetchAll();
}

function expCountAll(array $filters = []): int {
    $where  = ['1=1'];
    $params = [];

    if (!empty($filters['status'])) {
        $where[]  = 'status = ?';
        $params[] = $filters['status'];
    }
    if (!empty($filters['email'])) {
        $where[]  = 'user_email = ?';
        $params[] = strtolower(trim($filters['email']));
    }
    if (!empty($filters['date_from'])) {
        $where[]  = 'expense_date >= ?';
        $params[] = $filters['date_from'];
    }
    if (!empty($filters['date_to'])) {
        $where[]  = 'expense_date <= ?';
        $params[] = $filters['date_to'];
    }
    if (!empty($filters['category'])) {
        $where[]  = 'category = ?';
        $params[] = $filters['category'];
    }

    $sql = "SELECT COUNT(*) FROM exp_expenses WHERE " . implode(' AND ', $where);
    $s   = getDB()->prepare($sql);
    $s->execute($params);
    return (int)$s->fetchColumn();
}

function expGetPaid(array $filters = []): array {
    $filters['status'] = 'paid';
    return expGetAll($filters);
}

// ── Workflow transitions ───────────────────────────────────────────────────────

function expApproveAsSigner1(int $id, string $email, string $name, string $note = ''): void {
    $exp = expGet($id);
    if (!$exp) {
        throw new RuntimeException("Expense #{$id} not found.");
    }
    expAssertNotOwnClaim($email, $exp['user_email'] ?? null);
    if ($exp['status'] !== 'pending') {
        throw new RuntimeException("Cannot approve as Signer 1: expense is not in 'pending' state (current: {$exp['status']}).");
    }
    if (!expIsTreasurer($email)) {
        throw new RuntimeException("Only a Treasurer can approve as Signer 1.");
    }

    getDB()->prepare(
        "UPDATE exp_expenses SET
            status       = 'signer1_approved',
            signer1_email = ?,
            signer1_name  = ?,
            signer1_at    = NOW(),
            signer1_note  = ?
         WHERE id = ?"
    )->execute([$email, $name, $note ?: null, $id]);
}

function expReject(int $id, string $email, string $name, string $note): void {
    $exp = expGet($id);
    if (!$exp) {
        throw new RuntimeException("Expense #{$id} not found.");
    }
    if (!in_array($exp['status'], ['pending', 'signer1_approved'])) {
        throw new RuntimeException("Cannot reject: expense is not in a rejectable state (current: {$exp['status']}).");
    }
    if (!expIsTreasurer($email) && !expIsEligibleSigner2($email)) {
        throw new RuntimeException("You do not have permission to reject this expense.");
    }
    if (!$note) {
        throw new RuntimeException("A rejection note is required.");
    }

    getDB()->prepare(
        "UPDATE exp_expenses SET
            status             = 'rejected',
            rejected_by_email  = ?,
            rejected_by_name   = ?,
            rejected_at        = NOW(),
            rejection_note     = ?
         WHERE id = ?"
    )->execute([$email, $name, $note, $id]);
}

function expApproveAsSigner2(int $id, string $email, string $name, string $note = ''): void {
    $exp = expGet($id);
    if (!$exp) {
        throw new RuntimeException("Expense #{$id} not found.");
    }
    expAssertNotOwnClaim($email, $exp['user_email'] ?? null);
    if ($exp['status'] !== 'signer1_approved') {
        throw new RuntimeException("Cannot approve as Signer 2: expense must be in 'signer1_approved' state (current: {$exp['status']}).");
    }
    if (!expIsEligibleSigner2($email)) {
        throw new RuntimeException("Only a VP, President, or Admin can approve as Signer 2.");
    }
    if ($email === $exp['signer1_email']) {
        throw new RuntimeException("Signer 2 cannot be the same person as Signer 1.");
    }

    getDB()->prepare(
        "UPDATE exp_expenses SET
            status       = 'signer2_approved',
            signer2_email = ?,
            signer2_name  = ?,
            signer2_at    = NOW(),
            signer2_note  = ?
         WHERE id = ?"
    )->execute([$email, $name, $note ?: null, $id]);
}

function expMarkPaid(int $id, string $email, string $name, string $paymentNote, string $paymentRef = '', string $paymentDate = ''): void {
    $exp = expGet($id);
    if (!$exp) {
        throw new RuntimeException("Expense #{$id} not found.");
    }
    if ($exp['status'] !== 'signer2_approved') {
        throw new RuntimeException("Cannot mark as paid: expense must be in 'signer2_approved' state (current: {$exp['status']}).");
    }
    if (!expIsTreasurer($email)) {
        throw new RuntimeException("Only a Treasurer can mark an expense as paid.");
    }
    $pd = ($paymentDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate)) ? $paymentDate : date('Y-m-d');
    getDB()->prepare(
        "UPDATE exp_expenses SET
            status        = 'paid',
            paid_at       = NOW(),
            paid_by_email = ?,
            paid_by_name  = ?,
            payment_note  = ?,
            payment_ref   = ?,
            payment_date  = ?
         WHERE id = ?"
    )->execute([$email, $name, $paymentNote ?: null, $paymentRef ?: null, $pd, $id]);
}

// ── Upload token helpers ───────────────────────────────────────────────────────

function expCreateUploadToken(int $expenseId, string $email): string {
    $token = bin2hex(random_bytes(16));
    $db    = getDB();
    // One token per expense — delete old ones
    $db->prepare("DELETE FROM exp_upload_tokens WHERE expense_id=?")->execute([$expenseId]);
    $db->prepare("INSERT INTO exp_upload_tokens (token, expense_id, created_by) VALUES (?,?,?)")
       ->execute([$token, $expenseId, $email]);
    return $token;
}

function expValidateUploadToken(string $token): ?array {
    $s = getDB()->prepare("SELECT * FROM exp_upload_tokens WHERE token=? LIMIT 1");
    $s->execute([$token]);
    return $s->fetch() ?: null;
}

function expAddPendingReceipt(int $expenseId, string $savedPath, string $origName, array $scanData): int {
    $db = getDB();
    $db->prepare(
        "INSERT INTO exp_pending_receipts (expense_id, saved_path, original_name, scan_json)
         VALUES (?,?,?,?)"
    )->execute([$expenseId, $savedPath, $origName, json_encode($scanData)]);
    return (int)$db->lastInsertId();
}

function expGetPendingReceipt(int $expenseId): ?array {
    $s = getDB()->prepare(
        // Oldest first: receipts are handed over one per poll, and taking the
        // newest would apply a burst of photos in reverse and give the pinned
        // row the wrong one.
        "SELECT * FROM exp_pending_receipts WHERE expense_id=? AND claimed=0
         ORDER BY created_at ASC, id ASC LIMIT 1"
    );
    $s->execute([$expenseId]);
    $r = $s->fetch();
    if (!$r) {
        return null;
    }
    $r['scan_data'] = $r['scan_json'] ? json_decode($r['scan_json'], true) : [];
    return $r;
}

/** One pending receipt by its own id, so a caller can check whose it is. */
function expGetPendingReceiptById(int $id): ?array {
    $s = getDB()->prepare("SELECT * FROM exp_pending_receipts WHERE id=?");
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

function expClaimPendingReceipt(int $id): void {
    getDB()->prepare("UPDATE exp_pending_receipts SET claimed=1 WHERE id=?")->execute([$id]);
}

// ── Badge counts ───────────────────────────────────────────────────────────────

/**
 * Claims awaiting a given signature. Counts exp_batches, the live system —
 * expPendingForTreasurer()/expPendingForSigner2() below count exp_expenses,
 * which nothing writes to any more.
 */
function expBatchPendingCount(string $status): int {
    $s = getDB()->prepare("SELECT COUNT(*) FROM exp_batches WHERE status=?");
    $s->execute([$status]);
    return (int)$s->fetchColumn();
}

function expPendingForTreasurer(): int {
    return (int)getDB()->query(
        "SELECT COUNT(*) FROM exp_expenses WHERE status='pending'"
    )->fetchColumn();
}

function expPendingForSigner2(): int {
    return (int)getDB()->query(
        "SELECT COUNT(*) FROM exp_expenses WHERE status='signer1_approved'"
    )->fetchColumn();
}

// ── Email notifications ────────────────────────────────────────────────────────

function expNotify(string $to, string $subject, string $body): void {
    require_once __DIR__ . '/smtp.php';
    siteMail($to, $subject, $body, true);
}

function expGetTreasurerEmails(): array {
    $emails = [];
    $db     = getDB();

    // Primary: EC directory (exec_roles)
    $s = $db->query("SELECT DISTINCT user_email FROM exec_roles WHERE role='treasurer'");
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $email) {
        $email = strtolower(trim($email));
        if ($email && !in_array($email, $emails)) $emails[] = $email;
    }

    // Legacy: exp_roles (manual assignments, kept for backward compat)
    $s = $db->query("SELECT DISTINCT user_email FROM exp_roles WHERE role='treasurer'");
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $email) {
        $email = strtolower(trim($email));
        if ($email && !in_array($email, $emails)) $emails[] = $email;
    }

    // Always include the Local President so they stay in the loop
    $lpEmail = defined('EXPENSE_ADMIN_EMAIL') && EXPENSE_ADMIN_EMAIL
        ? strtolower(trim(EXPENSE_ADMIN_EMAIL))
        : (defined('PROD_ADMIN_EMAIL') && PROD_ADMIN_EMAIL ? strtolower(trim(PROD_ADMIN_EMAIL)) : null);
    if ($lpEmail && !in_array($lpEmail, $emails)) $emails[] = $lpEmail;

    return $emails;
}

/** The President — first signer on a member claim. */
function expGetSigner1Emails(): array {
    $emails = [];
    $s = getDB()->query("SELECT DISTINCT user_email FROM exec_roles WHERE role='president'");
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $e) {
        $e = strtolower(trim($e));
        if ($e && !in_array($e, $emails)) $emails[] = $e;
    }
    // Configured admin address, in case the EC directory has no president row
    $cfg = defined('EXPENSE_ADMIN_EMAIL') && EXPENSE_ADMIN_EMAIL
        ? strtolower(trim(EXPENSE_ADMIN_EMAIL))
        : (defined('PROD_ADMIN_EMAIL') && PROD_ADMIN_EMAIL ? strtolower(trim(PROD_ADMIN_EMAIL)) : null);
    if ($cfg && !in_array($cfg, $emails)) $emails[] = $cfg;
    return $emails;
}

/**
 * The Treasurer — second signer. Deliberately excludes the President, unlike
 * expGetTreasurerEmails(), which appends them so they stay in the loop; here
 * that would notify the person who already signed.
 */
function expGetSigner2Emails(): array {
    $emails = [];
    $db = getDB();
    foreach (["SELECT DISTINCT user_email FROM exec_roles WHERE role='treasurer'",
              "SELECT DISTINCT user_email FROM exp_roles  WHERE role='treasurer'"] as $sql) {
        foreach ($db->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $e) {
            $e = strtolower(trim($e));
            if ($e && !in_array($e, $emails)) $emails[] = $e;
        }
    }
    return $emails;
}

/** The second signer for this claim: the VP when it is the Treasurer's own. */
function expGetSigner2EmailsFor(array $b): array {
    if (!expBatchTreasurerIsClaimant($b)) return expGetSigner2Emails();
    $emails = [];
    $db = getDB();
    foreach (["SELECT DISTINCT user_email FROM exec_roles WHERE role='vice_president'",
              "SELECT DISTINCT user_email FROM exp_roles  WHERE role='vp'"] as $sql) {
        foreach ($db->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $e) {
            $e = strtolower(trim($e));
            if ($e && !in_array($e, $emails)) $emails[] = $e;
        }
    }
    return $emails;
}

/** Whoever can send the e-transfer once both signatures are in. */
function expGetPayerEmails(): array {
    return array_values(array_unique(array_merge(expGetSigner1Emails(), expGetSigner2Emails())));
}

function _expHtmlWrap(string $title, string $body): string {
    return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>
        body{font-family:Arial,sans-serif;background:#f4f6f8;margin:0;padding:0;}
        .wrap{max-width:560px;margin:30px auto;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,.08);}
        .hdr{background:#1a6b35;padding:20px 28px;color:#fff;}
        .hdr h1{margin:0;font-size:18px;font-weight:700;}
        .hdr p{margin:4px 0 0;font-size:13px;opacity:.8;}
        .body{padding:24px 28px;}
        .body p{color:#374151;font-size:14px;line-height:1.6;margin:0 0 12px;}
        .detail-box{background:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;padding:16px 20px;margin:16px 0;}
        .detail-box .row{display:flex;padding:5px 0;border-bottom:1px solid #f3f4f6;}
        .detail-box .row:last-child{border-bottom:none;}
        .detail-box .lbl{color:#6b7280;font-size:13px;width:130px;flex-shrink:0;}
        .detail-box .val{color:#111827;font-size:13px;font-weight:600;}
        .btn{display:inline-block;background:#1a6b35;color:#fff;padding:10px 22px;border-radius:7px;text-decoration:none;font-size:14px;font-weight:700;margin-top:8px;}
        .ftr{background:#f9fafb;padding:16px 28px;font-size:12px;color:#9ca3af;border-top:1px solid #e5e7eb;}
    </style></head><body>
    <div class="wrap">
        <div class="hdr"><h1>BVTU Expense Portal</h1><p>' . htmlspecialchars($title) . '</p></div>
        <div class="body">' . $body . '</div>
        <div class="ftr">Bulkley Valley Teachers\' Union &mdash; This is an automated notification. Please do not reply to this email &mdash; this mailbox is not monitored. Contact <a href="mailto:lp54@bctf.ca" style="color:#9ca3af;">lp54@bctf.ca</a> if you have questions.</div>
    </div></body></html>';
}

function _expDetailBox(array $exp): string {
    $catLabel = ucfirst($exp['category']);
    $html  = '<div class="detail-box">';
    $html .= '<div class="row"><span class="lbl">Reference</span><span class="val">' . htmlspecialchars($exp['ref_code']) . '</span></div>';
    $html .= '<div class="row"><span class="lbl">Member</span><span class="val">' . htmlspecialchars($exp['user_name']) . '</span></div>';
    $html .= '<div class="row"><span class="lbl">Email</span><span class="val">' . htmlspecialchars($exp['user_email']) . '</span></div>';
    if (!empty($exp['submitted_by_email']) && strtolower(trim($exp['submitted_by_email'])) !== strtolower(trim($exp['user_email']))) {
        $html .= '<div class="row"><span class="lbl">Submitted by</span><span class="val">' . htmlspecialchars($exp['submitted_by_name'] ?: $exp['submitted_by_email']) . ' (on behalf of member)</span></div>';
    }
    $html .= '<div class="row"><span class="lbl">Date</span><span class="val">' . htmlspecialchars($exp['expense_date']) . '</span></div>';
    $html .= '<div class="row"><span class="lbl">Category</span><span class="val">' . htmlspecialchars($catLabel) . '</span></div>';
    $html .= '<div class="row"><span class="lbl">Amount</span><span class="val">$' . number_format((float)$exp['amount'], 2) . '</span></div>';
    $html .= '<div class="row"><span class="lbl">Description</span><span class="val">' . htmlspecialchars($exp['description']) . '</span></div>';
    $html .= '</div>';
    return $html;
}

function expEmailSubmitted(array $exp): void {
    $onBehalf = !empty($exp['submitted_by_email'])
             && strtolower(trim($exp['submitted_by_email'])) !== strtolower(trim($exp['user_email']));

    // To member
    $intro = $onBehalf
        ? '<p>An expense reimbursement was submitted on your behalf by <strong>' . htmlspecialchars($exp['submitted_by_name'] ?: $exp['submitted_by_email']) . '</strong> and is awaiting review by the BVTU Treasurer.</p>'
        : '<p>Your expense reimbursement has been submitted and is awaiting review by the BVTU Treasurer.</p>';
    $body = $intro
          . _expDetailBox($exp)
          . '<p>You will receive an email when it has been reviewed.</p>';
    expNotify(
        $exp['user_email'],
        'Expense Submitted — ' . $exp['ref_code'],
        _expHtmlWrap('Expense Submitted', $body)
    );

    // To treasurers
    $submitterLine = $onBehalf
        ? '<p><strong>' . htmlspecialchars($exp['submitted_by_name'] ?: $exp['submitted_by_email']) . '</strong> has submitted a new expense reimbursement on behalf of <strong>' . htmlspecialchars($exp['user_name']) . '</strong> for your review.</p>'
        : '<p><strong>' . htmlspecialchars($exp['user_name']) . '</strong> has submitted a new expense reimbursement for your review.</p>';
    $treasurerBody = $submitterLine
                   . _expDetailBox($exp)
                   . '<p><a class="btn" href="' . (defined('SITE_URL') ? SITE_URL : 'https://bvtu.ca') . '/members/exp-treasurer.php">Review in Expense Portal</a></p>';
    foreach (expGetTreasurerEmails() as $email) {
        expNotify(
            $email,
            'New Expense for Review — ' . $exp['ref_code'],
            _expHtmlWrap('New Expense Submitted', $treasurerBody)
        );
    }

}

function expEmailSigner1Approved(array $exp): void {
    $body = '<p>The following expense has been approved by the BVTU Treasurer (<strong>' . htmlspecialchars($exp['signer1_name']) . '</strong>) and now requires a second signature.</p>'
          . _expDetailBox($exp)
          . '<p><a class="btn" href="' . (defined('SITE_URL') ? SITE_URL : 'https://bvtu.ca') . '/members/exp-signer2.php">Review &amp; Sign in Expense Portal</a></p>';
    foreach (expGetSigner2Emails() as $email) {
        expNotify(
            $email,
            'Second Signature Required — ' . $exp['ref_code'],
            _expHtmlWrap('Second Signature Required', $body)
        );
    }
}

function expEmailSigner2Approved(array $exp): void {
    // To member — payment coming
    $memberBody = '<p>Your expense reimbursement has been approved by both the Treasurer and Local President.</p>'
                . _expDetailBox($exp)
                . '<p>An <strong>e-transfer</strong> will be sent to <strong>' . htmlspecialchars($exp['user_email']) . '</strong> within <strong>3 business days</strong>. Use <code>' . htmlspecialchars($exp['ref_code']) . '</code> as the security question answer if prompted.</p>';
    expNotify(
        $exp['user_email'],
        'Expense Approved — ' . $exp['ref_code'] . ' — E-transfer within 3 business days',
        _expHtmlWrap('Expense Approved — E-transfer within 3 Business Days', $memberBody)
    );

    // To treasurers — ready to send
    $treasurerBody = '<p>This expense has received both required signatures and is <strong>ready for payment</strong>.</p>'
                   . _expDetailBox($exp)
                   . '<div class="detail-box" style="background:#f0fdf4;border-color:#bbf7d0;">'
                   . '<div class="row"><span class="lbl">Send e-transfer to</span><span class="val">' . htmlspecialchars($exp['user_email']) . '</span></div>'
                   . '<div class="row"><span class="lbl">Amount</span><span class="val">$' . number_format((float)$exp['amount'], 2) . '</span></div>'
                   . '<div class="row"><span class="lbl">Message / Ref</span><span class="val">' . htmlspecialchars($exp['ref_code']) . '</span></div>'
                   . '</div>'
                   . '<p><a class="btn" href="' . (defined('SITE_URL') ? SITE_URL : 'https://bvtu.ca') . '/members/exp-treasurer.php">Open Approvals &amp; Payments</a></p>';
    foreach (expGetTreasurerEmails() as $email) {
        expNotify(
            $email,
            'Ready to Pay — ' . $exp['ref_code'],
            _expHtmlWrap('Expense Ready for Payment', $treasurerBody)
        );
    }
}

function expEmailPaid(array $exp): void {
    $body = '<p>Your expense reimbursement payment has been sent!</p>'
          . _expDetailBox($exp)
          . '<div class="detail-box" style="background:#f0fdf4;border-color:#bbf7d0;">'
          . '<div class="row"><span class="lbl">Paid by</span><span class="val">' . htmlspecialchars($exp['paid_by_name']) . '</span></div>'
          . '<div class="row"><span class="lbl">Date</span><span class="val">' . date('F j, Y', strtotime($exp['paid_at'])) . '</span></div>'
          . '<div class="row"><span class="lbl">Note</span><span class="val">' . htmlspecialchars($exp['payment_note'] ?: '—') . '</span></div>'
          . '</div>'
          . '<p><a class="btn" href="' . (defined('SITE_URL') ? SITE_URL : 'https://bvtu.ca') . '/members/exp-receipt-print.php?id=' . (int)$exp['id'] . '">View &amp; Print Receipt</a></p>';
    expNotify(
        $exp['user_email'],
        'Expense Paid — ' . $exp['ref_code'],
        _expHtmlWrap('Expense Payment Sent', $body)
    );
}

function expEmailRejected(array $exp): void {
    $body = '<p>Unfortunately, the following expense reimbursement has been rejected.</p>'
          . _expDetailBox($exp)
          . '<div class="detail-box" style="background:#fef2f2;border-color:#fecaca;">'
          . '<div class="row"><span class="lbl">Rejected by</span><span class="val">' . htmlspecialchars($exp['rejected_by_name']) . '</span></div>'
          . '<div class="row"><span class="lbl">Reason</span><span class="val">' . htmlspecialchars($exp['rejection_note']) . '</span></div>'
          . '</div>'
          . '<p>If you have questions about this decision, please contact the Treasurer or BVTU Executive.</p>';
    expNotify(
        $exp['user_email'],
        'Expense Rejected — ' . $exp['ref_code'],
        _expHtmlWrap('Expense Rejected', $body)
    );
}
