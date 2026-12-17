<?php
/**
 * lp-db.php — Expenses & Grants (Local President) database helpers
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/exec-db.php';
// Signer role checks and expAssertNotOwnClaim() live here. Required at the top
// rather than inside lpCanSign1()/lpCanSign2(), because the self-approval guard
// runs before those are called.
require_once __DIR__ . '/exp-db.php';
date_default_timezone_set('America/Vancouver');

define('LP_RECEIPTS_DIR', __DIR__ . '/lp-receipts/');
define('LP_MILEAGE_RATE', BVTU_MILEAGE_RATE); // shared with member claims — see exp-db.php

// School year helper: Sep 1 = new year
function lpCurrentYear(): int {
    $m = (int)date('n');
    return $m >= 9 ? (int)date('Y') : (int)date('Y') - 1;
}

const LP_GRANTS_SEED = [
    ['name' => 'Local Support Grant',              'budget' => 6500.00],
    ['name' => 'Member Outreach Grant',            'budget' => 1500.00],
    ['name' => 'Social Justice Grant',             'budget' => 2000.00],
    ['name' => 'TTOC Appreciation Grant',          'budget' => 1500.00],
    ['name' => 'Political Action Grant',           'budget' => 5700.00],
    ['name' => 'Aboriginal Initiative Grant',      'budget' => 2000.00],
    ['name' => 'Technology Grant',                 'budget' => 5000.00],
    ['name' => 'Climate Action Grant',             'budget' => 3000.00],
    ['name' => 'Local Release Time Grant',         'budget' => 16000.00],
    ['name' => 'SURT Grant',                       'budget' => 13000.00],
];

const LP_BUDGET_LINES_SEED = [
    ['name' => 'Aboriginal Initiative',         'budget' => 2500.00],
    ['name' => 'Advertising',                   'budget' => 0.00],
    ['name' => 'Bank Charges',                  'budget' => 105.00],
    ['name' => 'Bargaining',                    'budget' => 0.00],
    ['name' => 'Bursaries',                     'budget' => 2100.00],
    ['name' => 'Childcare',                     'budget' => 200.00],
    ['name' => 'Donations',                     'budget' => 3000.00],
    ['name' => 'General & Executive Meetings',  'budget' => 225.00],
    ['name' => 'Gifts',                         'budget' => 4000.00],
    ['name' => 'Grievance',                     'budget' => 1000.00],
    ['name' => 'Honorariums',                   'budget' => 500.00],
    ['name' => 'Digital Licences',              'budget' => 1000.00],
    ['name' => 'Meals / Food for Meetings',     'budget' => 3500.00],
    ['name' => 'Member Outreach',               'budget' => 4000.00],
    ['name' => 'Member Strike Support',         'budget' => 6000.00],
    ['name' => 'Miscellaneous',                 'budget' => 1000.00],
    ['name' => 'Office Insurance',              'budget' => 900.00],
    ['name' => 'Office',                        'budget' => 7030.00],
    ['name' => 'Political Action',              'budget' => 6000.00],
    ['name' => 'Professional Development',      'budget' => 9000.00],
    ['name' => 'Professional Services',         'budget' => 1000.00],
    ['name' => 'Rent',                          'budget' => 7000.00],
    ['name' => 'Social Justice',                'budget' => 2500.00],
    ['name' => 'Telephone',                     'budget' => 840.00],
    ['name' => 'Training Workshops (SURT)',     'budget' => 20000.00],
    ['name' => 'Travel - Executive & Member',   'budget' => 3800.00],
    ['name' => 'Travel - Local, President',     'budget' => 1500.00],
    ['name' => 'Travel - Other',                'budget' => 200.00],
    ['name' => 'TTOC Appreciation',             'budget' => 1500.00],
    ['name' => 'TTOC Release Costs',            'budget' => 13000.00],
    ['name' => 'Wages - President',             'budget' => 104230.00],
    ['name' => 'Worksafe Expenses',             'budget' => 270.00],
    ['name' => 'Environmental / Ebike',         'budget' => 3000.00],
];

// ── Table creation ────────────────────────────────────────────────────────────
function lpEnsureTables(): void {
    $db = getDB();

    $db->exec("CREATE TABLE IF NOT EXISTS lp_grants (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        name       VARCHAR(255) NOT NULL,
        budget     DECIMAL(10,2) DEFAULT 0,
        year       INT NOT NULL,
        active     TINYINT(1) DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_year (year)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS lp_budget_lines (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        name       VARCHAR(255) NOT NULL,
        budget     DECIMAL(10,2) DEFAULT 0,
        year       INT NOT NULL,
        active     TINYINT(1) DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_year (year)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS lp_vouchers (
        id                  INT AUTO_INCREMENT PRIMARY KEY,
        voucher_number      VARCHAR(50),
        name                VARCHAR(255) NOT NULL,
        submitted_by        VARCHAR(255) NOT NULL,
        submitted_by_email  VARCHAR(255) NOT NULL,
        notes               TEXT,
        status              VARCHAR(20) DEFAULT 'draft',
        mileage_rate        DECIMAL(6,4) DEFAULT 0.6100,
        year                INT NOT NULL,
        created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
        submitted_at        DATETIME,
        INDEX idx_email  (submitted_by_email),
        INDEX idx_status (status),
        INDEX idx_year   (year)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS lp_expenses (
        id               INT AUTO_INCREMENT PRIMARY KEY,
        voucher_id       INT NOT NULL,
        expense_date     DATE,
        description      TEXT,
        travel_km        DECIMAL(8,2) DEFAULT 0,
        travel_amt       DECIMAL(10,2) DEFAULT 0,
        meals            DECIMAL(10,2) DEFAULT 0,
        gifts            DECIMAL(10,2) DEFAULT 0,
        misc             DECIMAL(10,2) DEFAULT 0,
        office           DECIMAL(10,2) DEFAULT 0,
        phone            DECIMAL(10,2) DEFAULT 0,
        receipt_path     VARCHAR(500),
        receipt_filename VARCHAR(255),
        grant_id         INT DEFAULT NULL,
        budget_line_id   INT DEFAULT NULL,
        notes            TEXT,
        sort_order       INT DEFAULT 0,
        created_at       DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_voucher (voucher_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Seed grants if none exist for current year
    $yr = lpCurrentYear();
    $cnt = (int)$db->prepare("SELECT COUNT(*) FROM lp_grants WHERE year=?")->execute([$yr]) ? 0 : 0;
    $s = $db->prepare("SELECT COUNT(*) FROM lp_grants WHERE year=?");
    $s->execute([$yr]);
    if ((int)$s->fetchColumn() === 0) {
        $ins = $db->prepare("INSERT INTO lp_grants (name, budget, year) VALUES (?,?,?)");
        foreach (LP_GRANTS_SEED as $g) $ins->execute([$g['name'], $g['budget'], $yr]);
    }

    // Seed budget lines if none exist for current year
    $s = $db->prepare("SELECT COUNT(*) FROM lp_budget_lines WHERE year=?");
    $s->execute([$yr]);
    if ((int)$s->fetchColumn() === 0) {
        $ins = $db->prepare("INSERT INTO lp_budget_lines (name, budget, year) VALUES (?,?,?)");
        foreach (LP_BUDGET_LINES_SEED as $b) $ins->execute([$b['name'], $b['budget'], $yr]);
    }

    $db->exec("CREATE TABLE IF NOT EXISTS lp_grant_submissions (
        id                 INT AUTO_INCREMENT PRIMARY KEY,
        grant_id           INT NOT NULL,
        submitted_at       DATETIME NOT NULL,
        submitted_by_email VARCHAR(255) NOT NULL,
        submitted_by_name  VARCHAR(255) NOT NULL,
        note               VARCHAR(500),
        created_at         DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_grant (grant_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Mobile upload tokens (no time-based expiry — token is valid until voucher is finalized)
    $db->exec("CREATE TABLE IF NOT EXISTS lp_upload_tokens (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        token       VARCHAR(64) NOT NULL UNIQUE,
        voucher_id  INT NOT NULL,
        created_by  VARCHAR(255) NOT NULL,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_token   (token),
        INDEX idx_voucher (voucher_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Pending receipts uploaded from phone (not yet assigned to an expense row)
    $db->exec("CREATE TABLE IF NOT EXISTS lp_pending_receipts (
        id            INT AUTO_INCREMENT PRIMARY KEY,
        voucher_id    INT NOT NULL,
        saved_path    VARCHAR(500) NOT NULL,
        original_name VARCHAR(255),
        scan_json     TEXT,
        claimed       TINYINT(1) DEFAULT 0,
        created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_voucher (voucher_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    lpEnsureReceiptsDir();
}

/**
 * The receipts directory and its deny rule.
 *
 * Its own function because it has two callers now — lpEnsureTables() and the
 * release time invoice upload, which writes to the same directory. Two copies
 * of the rule on one path would drift.
 */
function lpEnsureReceiptsDir(): void {
    if (!is_dir(LP_RECEIPTS_DIR)) mkdir(LP_RECEIPTS_DIR, 0750, true);
    $htaccess = LP_RECEIPTS_DIR . '.htaccess';
    if (!file_exists($htaccess)) file_put_contents($htaccess, "Require all denied\n");
}

// ── Mobile upload token helpers ───────────────────────────────────────────────
function lpCreateUploadToken(int $voucherId, string $email): string {
    $token = bin2hex(random_bytes(16));
    $db    = getDB();
    // Delete any existing tokens for this voucher so we don't accumulate stale rows
    $db->prepare("DELETE FROM lp_upload_tokens WHERE voucher_id=?")->execute([$voucherId]);
    $db->prepare("INSERT INTO lp_upload_tokens (token, voucher_id, created_by) VALUES (?,?,?)")
       ->execute([$token, $voucherId, $email]);
    return $token;
}

function lpValidateUploadToken(string $token): ?array {
    $s = getDB()->prepare("SELECT * FROM lp_upload_tokens WHERE token=? LIMIT 1");
    $s->execute([$token]);
    return $s->fetch() ?: null;
}

// ── Pending receipts helpers ──────────────────────────────────────────────────
function lpAddPendingReceipt(int $voucherId, string $savedPath, string $origName, array $scanData): int {
    $db = getDB();
    $st = $db->prepare("INSERT INTO lp_pending_receipts (voucher_id, saved_path, original_name, scan_json) VALUES (?,?,?,?)");
    $st->execute([$voucherId, $savedPath, $origName, json_encode($scanData)]);
    return (int)$db->lastInsertId();
}

function lpGetPendingReceipts(int $voucherId): array {
    $s = getDB()->prepare(
        "SELECT * FROM lp_pending_receipts WHERE voucher_id=? AND claimed=0 ORDER BY created_at ASC"
    );
    $s->execute([$voucherId]);
    $rows = $s->fetchAll();
    foreach ($rows as &$r) {
        $r['scan_data'] = $r['scan_json'] ? json_decode($r['scan_json'], true) : [];
    }
    return $rows;
}

/** One pending receipt by its own id — not to be confused with
 *  lpGetPendingReceipts($voucherId) directly below. */
function lpGetPendingReceiptById(int $id): ?array {
    $s = getDB()->prepare("SELECT * FROM lp_pending_receipts WHERE id=?");
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

function lpClaimPendingReceipt(int $id): void {
    getDB()->prepare("UPDATE lp_pending_receipts SET claimed=1 WHERE id=?")->execute([$id]);
}

// ── Access helpers ────────────────────────────────────────────────────────────
// LP = Local President expenses — president only.
function lpCanCreate(string $email): bool {
    return execIsAdmin($email);
}

/**
 * Who may read Expenses & Grants.
 *
 * The Treasurer signs the vouchers and writes the cheques, so being unable to
 * open the page that totals them was a gap rather than a policy. Creating a
 * voucher stays with the President (lpCanCreate), and the grant and year-end
 * tools stay on execIsAdmin() — this is read access plus the BCTF-submitted tick.
 */
function lpCanView(string $email): bool {
    require_once __DIR__ . '/exp-db.php';
    return execIsAdmin($email) || expIsTreasurerRole($email);
}

/**
 * Who may record a payment made outside a voucher.
 *
 * Both officers handle that money — the Treasurer writes the cheque, the
 * President reconciles the grant — so both may record one. Deliberately its own
 * predicate: lpCanView() is read access and must not quietly become write
 * access the next time it widens.
 */
function lpCanRecordDirect(string $email): bool {
    require_once __DIR__ . '/exp-db.php';
    return execIsAdmin($email) || expIsTreasurerRole($email);
}

/** BVTU Treasurer — signer 1 for LP vouchers */
function lpCanSign1(string $email): bool {
    require_once __DIR__ . '/exp-db.php';
    return expIsTreasurer($email);
}

/** VP — signer 2 for LP vouchers (president submits, so VP must be signer 2) */
function lpCanSign2(string $email): bool {
    require_once __DIR__ . '/exp-db.php';
    return expIsVP($email);
}

/**
 * Who may give the FIRST signature on this particular voucher.
 *
 * An ordinary LP voucher reimburses the President, so it is Treasurer then VP
 * and the President is kept out of both slots.
 *
 * A vendor payment pays neither of them, so the President may be one of the
 * two signatures — Cody's rule: "it just needs to be me and the Treasurer."
 * That makes the first slot stricter rather than looser: it must be the
 * Treasurer in their own right, not the President arriving through
 * expIsAdmin(). Otherwise the President could take the Treasurer's slot, the
 * second slot would still want a VP, and the Treasurer could not sign at all.
 */
function lpCanSign1For(array $v, string $email): bool {
    require_once __DIR__ . '/exp-db.php';
    if (!lpIsVendorPayment($v)) return lpCanSign1($email);
    if (expIsTreasurerRole($email)) return true;
    // If nobody holds the Treasurer role at all, fall back to the old test,
    // which admits the President through expIsAdmin(). Reserving the slot to a
    // role no one holds would leave every vendor payment permanently unsigned.
    if (!lpHasRealTreasurer()) return lpCanSign1($email);
    // Unless the Treasurer is the one being paid. They are barred from signing
    // their own payment, and with the first slot reserved to them the voucher
    // could never be signed by anybody at all — it would sit approved-by-nobody
    // for ever. The President or the VP opens it instead, and the second slot
    // still needs a different one of them, so it is still two people and still
    // never the payee.
    if (lpTreasurerIsPayee($v)) return expIsPresident($email) || expIsVP($email);
    return false;
}

/**
 * Who may give the FIRST signature on this particular voucher.
 *
 * The Treasurer, almost always. On a vendor payment there are two documented
 * ways it is somebody else: the Treasurer is the one being paid, so cannot
 * sign it, or nobody holds the Treasurer role at all. Both leave the slot to
 * the President or the VP.
 *
 * It exists because every status badge in the portal read the label off the
 * status alone — "Awaiting Treasurer" on a voucher the Treasurer is barred
 * from signing, with an Approve button beside it for the President. The
 * button was right and the badge was wrong, which is the worst way round:
 * it reads as the page letting somebody approve their own claim.
 */
function lpFirstSignerRole(array $v): string {
    require_once __DIR__ . '/exp-db.php';
    $who = trim((string)($v['signer1_email'] ?? ''));
    if ($who !== '') {
        if (expIsTreasurerRole($who)) return 'Treasurer';
        if (expIsPresident($who))     return 'President';
        if (expIsVP($who))            return 'Vice-President';
        return 'first signer';
    }
    if (lpIsVendorPayment($v) && (!lpHasRealTreasurer() || lpTreasurerIsPayee($v))) {
        return 'President or Vice-President';
    }
    return 'Treasurer';
}

/**
 * What to call the second signature on this voucher.
 *
 * Once it has been given, the role of whoever gave it. Before that, who it is
 * waiting on — either officer on a vendor payment, the VP otherwise.
 */
function lpSecondSignerRole(array $v): string {
    require_once __DIR__ . '/exp-db.php';
    $who = trim((string)($v['signer2_email'] ?? ''));
    if ($who !== '') {
        if (expIsVP($who)) return 'Vice-President';
        if (expIsPresident($who)) return 'President';
        return 'second signer';
    }
    // A vendor payment never waits here: the submission is its second
    // signature and the Treasurer's approval takes it to ready-to-pay.
    return 'Vice-President';
}

/**
 * Vendor payments left waiting on a second signature nobody can now give.
 *
 * Until 2026-11-06 a vendor payment went submitted -> Treasurer -> VP or
 * President. The submission is the first signature now, so the Treasurer's
 * approval finishes it — and any voucher already sitting at
 * 'treasurer_approved' has both signatures by the new rule while waiting for
 * a third that lpCanSign2For() no longer offers to anybody. Moved on once,
 * rather than stranded.
 */
function lpReleaseStrandedVendorVouchers(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        /* Two signatures, two people. A row whose Treasurer-approval was given
         * by the submitter themselves — possible while the old rule let them
         * sign their own vendor payment — has one human in both slots, and
         * promoting it would launder a self-approval into "ready to pay". Sent
         * back to awaiting-Treasurer instead, where it needs the one real
         * second person the new rule asks for. */
        $back = getDB()->exec(
            "UPDATE lp_vouchers
                SET status='submitted', signer1_email=NULL, signer1_name=NULL,
                    signer1_at=NULL, signer1_note=NULL
              WHERE status='treasurer_approved' AND COALESCE(payee_name,'') <> ''
                AND LOWER(TRIM(COALESCE(signer1_email,''))) = LOWER(TRIM(COALESCE(submitted_by_email,'')))");
        if ($back) error_log("lp_vouchers: {$back} vendor payment(s) had been approved by their "
                           . 'own submitter and are back awaiting the Treasurer.');

        $n = getDB()->exec(
            "UPDATE lp_vouchers SET status='vp_approved',
                    signer2_email = CASE WHEN COALESCE(signer2_email,'')='' THEN submitted_by_email ELSE signer2_email END,
                    signer2_name  = CASE WHEN COALESCE(signer2_name,'')=''  THEN submitted_by      ELSE signer2_name  END,
                    signer2_at    = COALESCE(signer2_at, NOW())
              WHERE status='treasurer_approved' AND COALESCE(payee_name,'') <> ''
                AND LOWER(TRIM(COALESCE(signer1_email,''))) <> LOWER(TRIM(COALESCE(submitted_by_email,'')))");
        if ($n) error_log("lp_vouchers: {$n} vendor payment(s) moved to ready-to-pay; "
                        . 'the submission is now the first signature.');
    } catch (Exception $e) {
        /* Logged, and it will be tried again on the next request because the
         * once-per-request guard above is not a once-ever one. A row left
         * behind reads "Awaiting Vice-President" with no button for anybody,
         * so it must not be allowed to fail quietly for good. */
        error_log('lpReleaseStrandedVendorVouchers: ' . $e->getMessage());
        $done = false;
    }
}

/**
 * Does anybody actually hold the Treasurer role?
 *
 * Its own query rather than lpGetTreasurerEmails(), which swallows both of its
 * lookups: a missing exec_roles table would come back as an empty roster, read
 * as "no Treasurer", and relax the first signature to the any-admin test —
 * letting the submitting President sign their own vendor payment. So a lookup
 * that throws answers TRUE, keeping the strict rule. The cost of being wrong
 * that way is a voucher that needs the VP; the other way it is money out with
 * one real signature.
 */
function lpHasRealTreasurer(): bool {
    static $has = null;
    if ($has !== null) return $has;
    foreach (['exec_roles', 'exp_roles'] as $tbl) {
        try {
            if ((int)getDB()->query(
                    "SELECT COUNT(*) FROM {$tbl} WHERE role='treasurer'"
                )->fetchColumn() > 0) {
                return $has = true;
            }
        } catch (\Throwable $e) {
            error_log('lpHasRealTreasurer ' . $tbl . ': ' . $e->getMessage());
            return $has = true;   // cannot tell — keep the strict rule
        }
    }
    return $has = false;
}

/**
 * Who may record that the money has gone.
 *
 * Its own rule, not the one for signing. Both signatures are already in by
 * this point, so writing down that the e-transfer went is bookkeeping rather
 * than a third authorisation — the Treasurer or the President, because either
 * may be the one who sent it. Cody's decision, 2026-11-02.
 *
 * What does not move: whoever is being paid may not record their own payment.
 * lpMarkPaid() still puts the payee and the claimant through
 * expAssertNotOwnClaim() before this is consulted.
 */
function lpCanRecordPayment(array $v, string $email): bool {
    require_once __DIR__ . '/exp-db.php';
    /* expIsTreasurer() admits anyone with an admin constant as well, which
     * would have let an admin record a payment while standing in for the
     * Treasurer — the role the strict test exists to keep honest. The
     * Treasurer in their own right, or the President, who already admits the
     * admin constants deliberately. */
    return expIsTreasurerRole($email) || expIsPresident($email);
}

/**
 * Is this the person being reimbursed, confirming the e-transfer arrived?
 *
 * Cody's decision, 2026-12-17: once both signatures are in, the LP may mark
 * their own voucher paid. That records receipt; it authorises nothing, because
 * the two signatures did that and the Treasurer sends the money. Marking it
 * early only hides it from the Treasurer, and that costs the LP, nobody else.
 *
 * Reimbursements only. On a vendor payment the submitter is not the one paid,
 * so they cannot say whether it arrived; they keep the ordinary rule.
 */
function lpIsRecipientConfirming(array $v, string $email): bool {
    if (($v['status'] ?? '') !== 'vp_approved' || lpIsVendorPayment($v)) return false;
    $sub = strtolower(trim((string)($v['submitted_by_email'] ?? '')));
    return $sub !== '' && $sub === strtolower(trim($email));
}

/**
 * The people who may record this voucher's payment, by address.
 *
 * Asked in one place so the email telling somebody it is ready to pay and the
 * page naming who can do it cannot disagree. It used to go to the Treasurer
 * roster whatever the voucher said: on a vendor payment to the Treasurer they
 * are barred, so the only person who could act — the President — was never
 * told, and with no Treasurer assigned the mail went nowhere at all.
 */
function lpPaymentRecorderEmails(array $v): array {
    require_once __DIR__ . '/exp-db.php';
    $admins = [];
    foreach (['EXPENSE_ADMIN_EMAIL', 'PROD_ADMIN_EMAIL'] as $c) {
        if (defined($c)) $admins[] = (string)constant($c);
    }
    $pay     = lpPayTo($v);
    // Paying, not signing — see lpPayBlockedClaimant().
    $blocked = lpPayBlockedClaimant($v);
    $out     = [];
    foreach (array_merge(lpGetTreasurerEmails(), lpGetPresidentEmails(), $admins,
                         [(string)($v['submitted_by_email'] ?? '')]) as $cand) {
        $cand = trim((string)$cand);
        if ($cand === '' || isset($out[strtolower($cand)])) continue;
        if (!lpCanRecordPayment($v, $cand)) continue;
        if (expWouldSelfSign($cand, $pay['email'] ?: null, $blocked)) continue;
        $out[strtolower($cand)] = $cand;
    }
    return array_values($out);
}

/** Is the vendor on this voucher actually our own Treasurer? */
function lpTreasurerIsPayee(array $v): bool {
    require_once __DIR__ . '/exp-db.php';
    $to = trim((string)(lpPayTo($v)['email'] ?? ''));
    return $to !== '' && expIsTreasurerRole($to);
}

/**
 * Who may give the SECOND signature on this particular voucher.
 *
 * The VP, on the President's own expenses. A vendor payment never reaches
 * this slot: its second signature is the submission, and the Treasurer's
 * approval takes it straight to ready-to-pay.
 */
function lpCanSign2For(array $v, string $email): bool {
    require_once __DIR__ . '/exp-db.php';
    if (lpIsVendorPayment($v)) return false;
    return lpCanSign2($email);
}

/**
 * The claimant to keep out of the signatures, for this voucher.
 *
 * On an ordinary voucher that is the submitter: they are being reimbursed, so
 * signing would be self-authorisation. On a vendor payment the money goes to
 * somebody outside the union entirely, so submitting it is authorising a spend
 * rather than claiming one, and the submitter may sign.
 *
 * The payee is barred either way, which is the part that must never move: if
 * the President names their own address as the vendor, they cannot sign it.
 */
function lpSignBlockedClaimant(array $v): ?string {
    /* Always the submitter, vendor payment or not.
     *
     * It used to be lifted on vendor payments, so the President could submit
     * one and then also approve it. Cody settled what that rule meant
     * (2026-11-06): submitting a vendor payment IS his signature on it — he
     * brought it forward, that is the authorisation — and the Treasurer's
     * approval is the second. Two people, one button each, and the person who
     * raised it is never asked to approve what they raised.
     */
    return ($v['submitted_by_email'] ?? null) ?: null;
}

/**
 * Who is barred from RECORDING THE PAYMENT, as opposed to signing.
 *
 * Sending the money is not a third signature. The person who must never do it
 * is the one receiving it, and on a vendor payment that is the payee, not the
 * submitter — who has already put their name to it by raising it.
 *
 * On an ordinary voucher the submitter is the payee in all but name, so they
 * stay barred there.
 */
function lpPayBlockedClaimant(array $v): ?string {
    if (lpIsVendorPayment($v) && trim((string)(lpPayTo($v)['email'] ?? '')) !== '') {
        return null;
    }
    return ($v['submitted_by_email'] ?? null) ?: null;
}

/** Can review LP vouchers (treasurer or VP) */
function lpCanReview(string $email): bool {
    require_once __DIR__ . '/exp-db.php';
    // The President too: they may be the second signature on a vendor payment,
    // and without this a President who is not also an admin is redirected off
    // approvals.php and never sees the voucher waiting on them. What they may
    // actually press is still decided per voucher.
    return lpCanSign1($email) || lpCanSign2($email) || expIsPresident($email);
}

/** Ensure approval columns exist on lp_vouchers */
function lpEnsureApprovalColumns(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $cols = [
        'signer1_email'      => "VARCHAR(255)",
        'signer1_name'       => "VARCHAR(255)",
        'signer1_at'         => "DATETIME",
        'signer1_note'       => "TEXT",
        'signer2_email'      => "VARCHAR(255)",
        'signer2_name'       => "VARCHAR(255)",
        'signer2_at'         => "DATETIME",
        'signer2_note'       => "TEXT",
        'rejected_by_email'  => "VARCHAR(255)",
        'rejected_by_name'   => "VARCHAR(255)",
        'rejected_at'        => "DATETIME",
        'rejection_note'     => "TEXT",
        'paid_at'            => "DATETIME",
        'paid_by_email'      => "VARCHAR(255)",
        'paid_by_name'       => "VARCHAR(255)",
        'payment_note'       => "TEXT",
        'payment_ref'        => "VARCHAR(255)",
        'payment_date'       => "DATE",
        // A voucher that pays somebody other than the person who submitted it.
        // Empty payee_name means the ordinary case — the submitter is
        // reimbursed. Non-empty means the money goes to a vendor instead, and
        // the submitter is authorising the spend rather than claiming it back.
        'payee_name'         => "VARCHAR(200) NOT NULL DEFAULT ''",
        'payee_email'        => "VARCHAR(255) NOT NULL DEFAULT ''",
    ];
    foreach ($cols as $col => $type) {
        try {
            $exists = getDB()->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='lp_vouchers' AND COLUMN_NAME='{$col}'"
            )->fetchColumn();
            if (!$exists) {
                getDB()->exec("ALTER TABLE lp_vouchers ADD COLUMN {$col} {$type}");
            }
        } catch (Exception $e) { /* already exists */ }
    }
    // After the columns, because it writes to signer2_*.
    lpReleaseStrandedVendorVouchers();
}

// ── Data helpers ──────────────────────────────────────────────────────────────
function lpGetGrants(int $year = 0): array {
    if (!$year) $year = lpCurrentYear();
    $s = getDB()->prepare("SELECT * FROM lp_grants WHERE year=? AND active=1 ORDER BY name");
    $s->execute([$year]);
    return $s->fetchAll();
}

function lpGetBudgetLines(int $year = 0): array {
    if (!$year) $year = lpCurrentYear();
    $s = getDB()->prepare("SELECT * FROM lp_budget_lines WHERE year=? AND active=1 ORDER BY name");
    $s->execute([$year]);
    return $s->fetchAll();
}

/**
 * Vouchers in any of the given statuses, newest activity first.
 * Used by the review page's history section, which spans several statuses.
 */
/**
 * Coloured status pill for a whole voucher, naming who it waits on.
 *
 * lpStatusBadge() can only read the status, and on a vendor payment that is
 * not enough: who the signatures are waiting on depends on the voucher. Pass
 * the row wherever you have it.
 */
function lpVoucherBadge(array $v): string {
    $status = (string)($v['status'] ?? '');
    if ($status === 'submitted')          return lpStatusBadge($status, 'Awaiting ' . lpFirstSignerRole($v));
    if ($status === 'treasurer_approved') return lpStatusBadge($status, 'Awaiting ' . lpSecondSignerRole($v));
    return lpStatusBadge($status);
}

/** Coloured status pill. Shared so every page labels a status identically. */
function lpStatusBadge(string $status, string $label = ''): string {
    $map = [
        'draft'              => ['#f1f5f9', '#64748b', 'Draft'],
        'submitted'          => ['#fffbeb', '#d97706', 'Awaiting Treasurer'],
        'treasurer_approved' => ['#eff6ff', '#1e40af', 'Awaiting VP'],
        'vp_approved'        => ['#f0fdf4', '#166534', 'Ready to Pay'],
        'paid'               => ['#f0fdf4', '#166534', 'Paid'],
        'rejected'           => ['#fef2f2', '#991b1b', 'Rejected'],
    ];
    $c = $map[$status] ?? ['#f8f9fa', '#555', ucfirst($status)];
    if ($label !== '') $c[2] = $label;
    return '<span style="display:inline-block;font-size:.72rem;font-weight:700;'
         . 'text-transform:uppercase;letter-spacing:.04em;padding:.2rem .6rem;'
         . 'border-radius:100px;background:' . $c[0] . ';color:' . $c[1] . ';">'
         . $c[2] . '</span>';
}

/**
 * Who has signed a voucher and when, as a step list.
 *
 * The voucher pages previously showed a flat "Submitted" for every non-draft
 * status, so an approval was invisible to the submitter. Self-contained inline
 * styles so any page can drop it in.
 */
function lpApprovalTrail(array $v): string {
    $status   = $v['status'] ?? 'draft';
    $rejected = $status === 'rejected';

    $row = function (string $state, string $label, string $detail): string {
        $icon = ['done' => '&#x2713;', 'current' => '&#x23F3;', 'todo' => '&#x25CB;',
                 'stopped' => '&#x2715;'][$state];
        $col  = ['done' => '#166534', 'current' => '#d97706', 'todo' => '#cbd5e1',
                 'stopped' => '#991b1b'][$state];
        $weight = $state === 'todo' ? '500' : '700';
        return '<li style="display:flex;gap:.55rem;align-items:flex-start;padding:.3rem 0;">'
             . '<span style="color:' . $col . ';font-weight:700;line-height:1.35;">' . $icon . '</span>'
             . '<span style="line-height:1.35;">'
             . '<span style="font-weight:' . $weight . ';color:' . ($state === 'todo' ? '#94a3b8' : '#1f2937') . ';">'
             . htmlspecialchars($label) . '</span>'
             . ($detail !== '' ? '<br><span style="font-size:.78rem;color:#64748b;">' . $detail . '</span>' : '')
             . '</span></li>';
    };

    $when = function (?string $ts, string $fmt = 'M j, Y'): string {
        return $ts ? date($fmt, strtotime($ts)) : '';
    };
    $note = function (?string $n): string {
        return !empty($n) ? '<br><em>&ldquo;' . htmlspecialchars($n) . '&rdquo;</em>' : '';
    };

    $out = '<ul style="list-style:none;margin:0;padding:0;">';

    // 1. Submitted
    $out .= $status === 'draft'
        ? $row('todo', 'Not yet submitted', '')
        : $row('done', 'Submitted', htmlspecialchars($v['submitted_by'] ?? '')
               . ($v['submitted_at'] ? ' &middot; ' . $when($v['submitted_at']) : ''));

    if ($rejected) {
        $out .= $row('stopped', 'Rejected',
            htmlspecialchars($v['rejected_by_name'] ?: ($v['rejected_by_email'] ?? ''))
            . ($v['rejected_at'] ? ' &middot; ' . $when($v['rejected_at']) : '')
            . $note($v['rejection_note'] ?? ''));
        return $out . '</ul>';
    }

    // 2. Treasurer (signer 1)
    if (!empty($v['signer1_at'])) {
        $out .= $row('done', 'Approved by Treasurer',
            htmlspecialchars($v['signer1_name'] ?: $v['signer1_email'])
            . ' &middot; ' . $when($v['signer1_at']) . $note($v['signer1_note'] ?? ''));
    } else {
        $out .= $row($status === 'submitted' ? 'current' : 'todo', 'Treasurer approval', '');
    }

    // 3. Second signature. Named by who gave it, not by the slot: on a vendor
    // payment the President may be signer 2, and logging their name under
    // "Vice-President" records a role they do not hold.
    $sig2Role = lpSecondSignerRole($v);
    if (!empty($v['signer2_at'])) {
        $out .= $row('done', 'Approved by ' . $sig2Role,
            htmlspecialchars($v['signer2_name'] ?: $v['signer2_email'])
            . ' &middot; ' . $when($v['signer2_at']) . $note($v['signer2_note'] ?? ''));
    } else {
        $out .= $row($status === 'treasurer_approved' ? 'current' : 'todo',
                     $sig2Role . ' signature', '');
    }

    // 4. Payment
    if (!empty($v['paid_at'])) {
        $ref = !empty($v['payment_ref']) ? ' &middot; ref ' . htmlspecialchars($v['payment_ref']) : '';
        $out .= $row('done', 'Paid',
            $when($v['payment_date'] ?: $v['paid_at']) . $ref . $note($v['payment_note'] ?? ''));
    } else {
        $out .= $row($status === 'vp_approved' ? 'current' : 'todo', 'E-transfer sent', '');
    }

    return $out . '</ul>';
}

/** Vouchers in a given status. Cheap count for dashboards and the hub. */
function lpCountByStatus(string $status): int {
    $s = getDB()->prepare("SELECT COUNT(*) FROM lp_vouchers WHERE status=?");
    $s->execute([$status]);
    return (int)$s->fetchColumn();
}

function lpGetVouchersByStatuses(array $statuses): array {
    if (!$statuses) return [];
    $in = implode(',', array_fill(0, count($statuses), '?'));
    $s = getDB()->prepare(
        "SELECT v.*,
                COALESCE(SUM(e.travel_amt + e.meals + e.gifts + e.misc + e.office + e.phone), 0) AS total_amount,
                COUNT(e.id) AS expense_count
         FROM lp_vouchers v
         LEFT JOIN lp_expenses e ON e.voucher_id = v.id
         WHERE v.status IN ($in)
         GROUP BY v.id
         ORDER BY COALESCE(v.paid_at, v.rejected_at, v.signer2_at, v.signer1_at, v.submitted_at) DESC"
    );
    $s->execute(array_values($statuses));
    return $s->fetchAll();
}

/**
 * $year: -1, the default, is every year — the behaviour before this parameter
 * existed, so no caller changes meaning by not passing it. A real year scopes
 * the list; the dashboard passes one because it showed every voucher ever
 * submitted and kept growing, last year's mixed in with this year's.
 */
function lpGetVouchers(string $email = '', string $status = '', int $year = -1): array {
    $db = getDB();
    $sql = "SELECT v.*,
                COALESCE(SUM(e.travel_amt + e.meals + e.gifts + e.misc + e.office + e.phone), 0) AS total_amount,
                COUNT(e.id) AS expense_count
            FROM lp_vouchers v
            LEFT JOIN lp_expenses e ON e.voucher_id = v.id";
    $params = [];
    $where  = [];
    if ($year > 0) { $where[] = "v.year=?"; $params[] = $year; }
    if ($email) { $where[] = "v.submitted_by_email=?"; $params[] = $email; }
    if ($status) { $where[] = "v.status=?"; $params[] = $status; }
    if ($where) $sql .= " WHERE " . implode(" AND ", $where);
    $sql .= " GROUP BY v.id ORDER BY v.created_at DESC";
    $s = $db->prepare($sql);
    $s->execute($params);
    return $s->fetchAll();
}

function lpGetVoucher(int $id): ?array {
    $s = getDB()->prepare("SELECT * FROM lp_vouchers WHERE id=?");
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

function lpGetExpenses(int $voucherId): array {
    $s = getDB()->prepare(
        "SELECT e.*, g.name AS grant_name, b.name AS budget_line_name
         FROM lp_expenses e
         LEFT JOIN lp_grants g ON g.id = e.grant_id
         LEFT JOIN lp_budget_lines b ON b.id = e.budget_line_id
         WHERE e.voucher_id=?
         ORDER BY e.sort_order, e.expense_date, e.id"
    );
    $s->execute([$voucherId]);
    return $s->fetchAll();
}

/**
 * Every receipt on one expense line, the first one first.
 *
 * A line can need more than one: the itemised bill and the card slip, a
 * registration form and its payment confirmation. receipt_path holds the
 * first — so every page that reads that column keeps working untouched —
 * and receipt_extra holds any others as JSON.
 *
 * Asked in one place so that adding a second receipt does not mean finding
 * every surface that shows one. Returns a list of ['path' => , 'name' => ].
 */
function lpRowReceipts(array $row): array {
    $out = [];
    $first = trim((string)($row['receipt_path'] ?? ''));
    if ($first !== '') {
        $out[] = ['path' => $first,
                  'name' => trim((string)($row['receipt_filename'] ?? '')) ?: $first];
    }
    $extra = trim((string)($row['receipt_extra'] ?? ''));
    if ($extra !== '') {
        $list = json_decode($extra, true);
        if (is_array($list)) {
            foreach ($list as $r) {
                if (!is_array($r)) continue;
                $path = trim((string)($r['path'] ?? ''));
                if ($path === '') continue;
                $out[] = ['path' => $path,
                          'name' => trim((string)($r['name'] ?? '')) ?: $path];
            }
        }
    }
    return $out;
}

/** How many receipts a line carries. */
function lpRowReceiptCount(array $row): int { return count(lpRowReceipts($row)); }

/**
 * Pack the receipts after the first for storage.
 *
 * Takes the whole list, keeps the first in receipt_path and returns the rest
 * encoded, so a caller never has to split them by hand. Null when there is
 * nothing after the first, which keeps the column empty on the ordinary line.
 */
function lpRowExtraEncode(array $receipts): ?string {
    $rest = [];
    foreach (array_slice(array_values($receipts), 1) as $r) {
        $path = trim((string)($r['path'] ?? ''));
        if ($path === '') continue;
        $rest[] = ['path' => $path, 'name' => trim((string)($r['name'] ?? ''))];
    }
    if (!$rest) return null;
    $json = json_encode($rest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $json === false ? null : $json;
}

function lpRowTotal(array $expense): float {
    return (float)$expense['travel_amt'] + (float)$expense['meals']
         + (float)$expense['gifts']      + (float)$expense['misc']
         + (float)$expense['office']     + (float)$expense['phone'];
}

/**
 * What the district has invoiced for release time this year.
 *
 * Read straight from the release-time table rather than through
 * lp-releasetime-db.php, which the dashboard does not load. An invoice with
 * no figure yet is skipped, not read as zero.
 *
 * Invoices covering days marked "not claimed" are counted. That mark means
 * BVTU is not claiming the day back from the BCTF; the district still billed
 * for it and BVTU still paid, so it is still money out of this grant. The
 * release time page's own totals leave those days out because they answer
 * the other question — what goes on the BCTF form.
 */
function lpRtInvoicedCost(int $year): float {
    try {
        $s = getDB()->prepare(
            "SELECT COALESCE(SUM(total_cost),0) FROM lp_rt_invoices
             WHERE year=? AND total_cost IS NOT NULL");
        $s->execute([$year]);
        return (float)$s->fetchColumn();
    } catch (\Throwable $e) {
        /* Almost always the table not existing yet: it is created by the
         * release time page, and on a fresh install nobody has opened it.
         * Logged rather than swallowed, because every other reason this can
         * fail ends with a card confidently reporting a full budget. */
        error_log('lpRtInvoicedCost: ' . $e->getMessage());
        return 0.0;
    }
}

/**
 * Is this the grant the district's release-time invoices belong to?
 *
 * Matched on the name, which is the only handle there is — grant ids are per
 * year and the name is what the seed list in this file calls it. The lowest
 * id among the matches wins, so two grants that both mention release time
 * cannot each be charged the whole invoice total; the second reads $0 and the
 * figures stay addable.
 *
 * An admin who renames it past matching gets $0 here and loses the dashboard
 * link with it. A column on the grant saying what kind it is would settle
 * that properly, and is worth doing the next time this table is touched.
 */
function lpIsReleaseTimeGrant(array $grant, array $all): bool {
    if (stripos((string)$grant['name'], 'release time') === false) return false;
    $best = null;
    foreach ($all as $g) {
        if (stripos((string)$g['name'], 'release time') === false) continue;
        if ($best === null || (int)$g['id'] < $best) $best = (int)$g['id'];
    }
    return $best !== null && (int)$grant['id'] === $best;
}

/**
 * grant_excluded: an expense that stays tagged to its grant but is not counted
 * against it. For an overspent grant, where the overflow is paid from the
 * local's own money — unticked in the grant's transaction list rather than
 * hunted down on its voucher. Kept tagged so it is still listed there and can
 * be ticked back. Applies to the grant only; a budget line still counts it.
 */
function lpEnsureGrantExclusion(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    lpDirectEnsure();
    foreach (['lp_expenses', 'lp_direct_expenses'] as $t) {
        try {
            $has = getDB()->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$t}' AND COLUMN_NAME='grant_excluded'"
            )->fetchColumn();
            if (!$has) getDB()->exec("ALTER TABLE {$t} ADD COLUMN grant_excluded TINYINT(1) NOT NULL DEFAULT 0");
            /* When it was last ticked back in. The BCTF "new since the last
             * submission" test goes by date, and an item left out of a sent
             * claim then ticked back keeps its old created_at — it would read
             * as already sent. This date counts as its arrival instead. */
            $has2 = getDB()->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$t}' AND COLUMN_NAME='grant_counted_at'"
            )->fetchColumn();
            if (!$has2) getDB()->exec("ALTER TABLE {$t} ADD COLUMN grant_counted_at DATETIME DEFAULT NULL");
        } catch (Exception $e) {
            error_log('lpEnsureGrantExclusion ' . $t . ': ' . $e->getMessage());
        }
    }
}

/**
 * Count, or stop counting, one expense against its grant. $ref is an
 * lp_expenses id, or 'd' + an lp_direct_expenses id, as the grant list names
 * them. Only on the open year: a closed year may already be archived and
 * claimed, and its figures should not move under it.
 */
function lpSetGrantCounted(string $ref, int $grantId, bool $counted): void {
    lpEnsureGrantExclusion();
    $db = getDB();
    $g  = $db->prepare("SELECT year FROM lp_grants WHERE id=?");
    $g->execute([$grantId]);
    $year = $g->fetchColumn();
    if ($year === false) throw new RuntimeException('Grant not found.');
    if ((int)$year !== lpCurrentYear() || lpYearIsClosed((int)$year)) {
        throw new RuntimeException('That grant is from a closed year.');
    }

    if (preg_match('/^d(\d+)$/', $ref, $m)) {
        // grant_counted_at first: MySQL applies SET left to right, so it must
        // read grant_excluded before that is changed.
        $s = $db->prepare("UPDATE lp_direct_expenses
                              SET grant_counted_at = IF(? = 0 AND grant_excluded = 1, NOW(), grant_counted_at),
                                  grant_excluded = ?
                            WHERE id=? AND grant_id=?");
        $s->execute([$counted ? 0 : 1, $counted ? 0 : 1, (int)$m[1], $grantId]);
        $found = $db->prepare("SELECT COUNT(*) FROM lp_direct_expenses WHERE id=? AND grant_id=?");
        $found->execute([(int)$m[1], $grantId]);
    } elseif (ctype_digit($ref)) {
        $s = $db->prepare("UPDATE lp_expenses
                              SET grant_counted_at = IF(? = 0 AND grant_excluded = 1, NOW(), grant_counted_at),
                                  grant_excluded = ?
                            WHERE id=? AND grant_id=?");
        $s->execute([$counted ? 0 : 1, $counted ? 0 : 1, (int)$ref, $grantId]);
        $found = $db->prepare("SELECT COUNT(*) FROM lp_expenses WHERE id=? AND grant_id=?");
        $found->execute([(int)$ref, $grantId]);
    } else {
        throw new RuntimeException('Invalid expense.');
    }
    // rowCount() is 0 when the value was already set, so existence is asked.
    if (!(int)$found->fetchColumn()) throw new RuntimeException('That expense is not on this grant.');
}

function lpGrantSummary(int $year = 0): array {
    if (!$year) $year = lpCurrentYear();
    lpEnsureGrantExclusion();
    $grants = lpGetGrants($year);
    $direct = lpDirectTotals('grant_id', $year);
    $db = getDB();
    foreach ($grants as &$g) {
        $s = $db->prepare(
            "SELECT COALESCE(SUM(e.travel_amt+e.meals+e.gifts+e.misc+e.office+e.phone),0)
             FROM lp_expenses e
             JOIN lp_vouchers v ON v.id = e.voucher_id
             WHERE e.grant_id=? AND e.grant_excluded=0"
        );
        $s->execute([$g['id']]);
        $g['spent_vouchers'] = (float)$s->fetchColumn();
        $g['spent_direct']   = $direct[(int)$g['id']] ?? 0.0;
        /* District release-time invoices are money out of this grant, and they
         * are entered on the release time page rather than as vouchers or
         * direct payments — so without this the card read $0 spent against
         * $16,000 while the release time page listed real invoices.
         *
         * Only for that grant, matched on its name, which is the same handle
         * the dashboard card uses to link there. Cody confirmed (2026-11-06)
         * the invoices are entered in one place only, so nothing is counted
         * twice; the card says so if anything ever is. */
        $g['is_rt']    = lpIsReleaseTimeGrant($g, $grants);
        $g['spent_rt'] = $g['is_rt'] ? lpRtInvoicedCost($year) : 0.0;
        $g['spent']          = $g['spent_vouchers'] + $g['spent_direct'] + $g['spent_rt'];
        $g['remaining']      = $g['budget'] - $g['spent'];
        $g['pct']            = $g['budget'] > 0 ? round($g['spent'] / $g['budget'] * 100) : 0;
    }
    return $grants;
}

/** BVTU Treasurer emails — EC directory first, legacy exp_roles second */
function lpGetTreasurerEmails(): array {
    $emails = [];
    $db     = getDB();

    // Primary: EC directory (exec_roles) — source of truth
    try {
        $s = $db->query("SELECT DISTINCT user_email FROM exec_roles WHERE role='treasurer'");
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $e) {
            $e = strtolower(trim($e));
            if ($e && !in_array($e, $emails)) $emails[] = $e;
        }
    } catch (Exception $ex) {}

    // Legacy: exp_roles (manual assignments, kept for backward compat)
    try {
        $s = $db->query("SELECT DISTINCT user_email FROM exp_roles WHERE role='treasurer'");
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $e) {
            $e = strtolower(trim($e));
            if ($e && !in_array($e, $emails)) $emails[] = $e;
        }
    } catch (Exception $ex) {}

    // No Pro-D admin fallback — LP vouchers go to the BVTU Treasurer only.
    // Callers must handle an empty result and warn the submitter.
    return $emails;
}

/** VP emails (signer 2) — exec_roles uses 'vice_president', exp_roles uses 'vp' */
/**
 * The President, from the EC directory.
 *
 * Needed to say who may record a payment when the Treasurer is the one being
 * paid and the job falls to somebody else. Mirrors lpGetVPEmails(); the
 * constant-defined admin is added by the caller, since it is a configuration
 * fact rather than a directory one.
 */
function lpGetPresidentEmails(): array {
    $emails = [];
    foreach (['exec_roles' => 'president', 'exp_roles' => 'president'] as $tbl => $role) {
        try {
            $s = getDB()->query("SELECT DISTINCT user_email FROM {$tbl} WHERE role='{$role}'");
            foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $e) {
                $e = strtolower(trim((string)$e));
                if ($e !== '' && !in_array($e, $emails, true)) $emails[] = $e;
            }
        } catch (\Throwable $ex) { /* a missing table simply names nobody */ }
    }
    return $emails;
}

function lpGetVPEmails(): array {
    $emails = [];
    $db     = getDB();

    try {
        $s = $db->query("SELECT DISTINCT user_email FROM exec_roles WHERE role='vice_president'");
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $e) {
            $e = strtolower(trim($e));
            if ($e && !in_array($e, $emails)) $emails[] = $e;
        }
    } catch (Exception $ex) {}

    try {
        $s = $db->query("SELECT DISTINCT user_email FROM exp_roles WHERE role='vp'");
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $e) {
            $e = strtolower(trim($e));
            if ($e && !in_array($e, $emails)) $emails[] = $e;
        }
    } catch (Exception $ex) {}

    return $emails;
}

// ── Workflow transitions ───────────────────────────────────────────────────────

function lpSubmitVoucher(int $id): void {
    $v = lpGetVoucher($id);
    if (!$v) throw new RuntimeException("Voucher #{$id} not found.");
    if ($v['status'] !== 'draft') throw new RuntimeException("Only draft vouchers can be submitted.");
    getDB()->prepare(
        "UPDATE lp_vouchers SET status='submitted', submitted_at=NOW() WHERE id=?"
    )->execute([$id]);
    expCopyReceiptsToOneDrive('lp', $id);
}

function lpApproveAsSigner1(int $id, string $email, string $name, string $note = ''): void {
    $v = lpGetVoucher($id);
    if (!$v) throw new RuntimeException("Voucher not found.");
    if ($v['status'] !== 'submitted') throw new RuntimeException("Voucher must be in 'submitted' state.");
    // The President submits LP vouchers and passes lpCanSign1() through
    // expIsAdmin(), so without this they could sign their own.
    // Both the payee and the submitter. Passing only the submitter meant a
    // vendor payment could name a signer's own address as the "vendor", and
    // that signer could then approve and pay themselves — two signatures on
    // paper, self-authorisation in fact.
    expAssertNotOwnClaim($email, lpPayTo($v)['email'] ?: null, lpSignBlockedClaimant($v));
    if (!lpCanSign1For($v, $email)) {
        throw new RuntimeException(lpIsVendorPayment($v)
            ? "The first signature on a vendor payment has to be the Treasurer."
            : "Only the BVTU Treasurer can give first approval.");
    }
    /* A vendor payment is finished here. The submission was the first
     * signature, so the Treasurer's is the second and there is nothing left
     * to wait for — going to 'treasurer_approved' would park it waiting on a
     * VP who has no part in this. The submitter goes into the second slot so
     * the record names both people who stand behind the payment, which is
     * what the ledger and the payment email read.
     */
    if (lpIsVendorPayment($v)) {
        getDB()->prepare(
            "UPDATE lp_vouchers SET status='vp_approved',
             signer1_email=?, signer1_name=?, signer1_at=NOW(), signer1_note=?,
             signer2_email=?, signer2_name=?, signer2_at=NOW()
             WHERE id=?"
        )->execute([$email, $name, $note ?: null,
                    (string)($v['submitted_by_email'] ?? ''),
                    (string)($v['submitted_by'] ?? ''), $id]);
        return;
    }
    getDB()->prepare(
        "UPDATE lp_vouchers SET status='treasurer_approved',
         signer1_email=?, signer1_name=?, signer1_at=NOW(), signer1_note=? WHERE id=?"
    )->execute([$email, $name, $note ?: null, $id]);
}

function lpApproveAsSigner2(int $id, string $email, string $name, string $note = ''): void {
    $v = lpGetVoucher($id);
    if (!$v) throw new RuntimeException("Voucher not found.");
    if ($v['status'] !== 'treasurer_approved') throw new RuntimeException("Voucher must have Treasurer approval first.");
    // Unreachable through the page, which never offers it: a vendor payment
    // is finished by the Treasurer. Named anyway, because a stale tab or a
    // hand-made post should be refused rather than adding a third signature.
    if (lpIsVendorPayment($v)) {
        throw new RuntimeException(
            'A vendor payment needs the submitter and the Treasurer, and has both.');
    }
    // Both the payee and the submitter. Passing only the submitter meant a
    // vendor payment could name a signer's own address as the "vendor", and
    // that signer could then approve and pay themselves — two signatures on
    // paper, self-authorisation in fact.
    expAssertNotOwnClaim($email, lpPayTo($v)['email'] ?: null, lpSignBlockedClaimant($v));
    if (!lpCanSign2For($v, $email)) {
        throw new RuntimeException(lpIsVendorPayment($v)
            ? "The second signature on a vendor payment has to be the President or the Vice-President."
            : "Only the Vice-President can give second approval.");
    }
    if (!empty($v['signer1_email']) && strtolower(trim($email)) === strtolower(trim($v['signer1_email']))) {
        throw new RuntimeException("Signer 2 cannot be the same person as Signer 1.");
    }
    getDB()->prepare(
        "UPDATE lp_vouchers SET status='vp_approved',
         signer2_email=?, signer2_name=?, signer2_at=NOW(), signer2_note=? WHERE id=?"
    )->execute([$email, $name, $note ?: null, $id]);
}

function lpRejectVoucher(int $id, string $email, string $name, string $note): void {
    $v = lpGetVoucher($id);
    if (!$v) throw new RuntimeException("Voucher not found.");
    if (!in_array($v['status'], ['submitted', 'treasurer_approved'])) {
        throw new RuntimeException("Cannot reject a voucher in its current state.");
    }
    if (!$note) throw new RuntimeException("A rejection reason is required.");
    getDB()->prepare(
        "UPDATE lp_vouchers SET status='rejected',
         rejected_by_email=?, rejected_by_name=?, rejected_at=NOW(), rejection_note=? WHERE id=?"
    )->execute([$email, $name, $note, $id]);
}

function lpMarkPaid(int $id, string $email, string $name, string $note, string $paymentRef = '', string $paymentDate = ''): void {
    $v = lpGetVoucher($id);
    if (!$v) throw new RuntimeException("Voucher not found.");
    if ($v['status'] !== 'vp_approved') throw new RuntimeException("Voucher must have both signatures before marking paid.");
    /* lpPayBlockedClaimant(), not the signing one. Paying is not signing:
     * the bar that matters here is paying yourself, and the submitter of a
     * vendor payment is not the one receiving it. Barred from both, a
     * voucher whose Treasurer is the payee — or whose local has no Treasurer
     * — reached ready-to-pay with nobody able to pay it and no way back. */
    if (!lpIsRecipientConfirming($v, $email)) {
        expAssertNotOwnClaim($email, lpPayTo($v)['email'] ?: null, lpPayBlockedClaimant($v));
        if (!lpCanRecordPayment($v, $email)) {
            throw new RuntimeException('Only the Treasurer or the President can record a payment.');
        }
    }
    $pd = ($paymentDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate)) ? $paymentDate : date('Y-m-d');
    /*
     * The status is part of the WHERE, not just the check above.
     *
     * Two people pressing Mark paid at once — or one person double-clicking —
     * both passed the read and both wrote, so the second overwrote the first's
     * reference and date and sent a second "your voucher has been paid" email
     * about one payment. Now the second UPDATE matches nothing and the caller
     * is told it was already recorded.
     */
    $st = getDB()->prepare(
        "UPDATE lp_vouchers SET status='paid',
         paid_at=NOW(), paid_by_email=?, paid_by_name=?, payment_note=?, payment_ref=?, payment_date=?
         WHERE id=? AND status='vp_approved'"
    );
    $st->execute([$email, $name, $note ?: null, $paymentRef ?: null, $pd, $id]);
    if ($st->rowCount() === 0) {
        // Nothing matched. Usually that means somebody got there first, but it
        // also covers a voucher deleted or reset between the read and the
        // write, and saying "already paid" about one of those would be a lie.
        $now = lpGetVoucher($id);
        throw new RuntimeException(
            $now === null
                ? 'That voucher no longer exists, so nothing was recorded.'
                : (($now['status'] ?? '') === 'paid'
                    ? 'That voucher has already been recorded as paid.'
                    : 'That voucher is no longer ready to pay, so nothing was recorded.')
        );
    }
}

// ── Email notifications ───────────────────────────────────────────────────────

function lpNotify(string $to, string $subject, string $body): void {
    require_once __DIR__ . '/smtp.php';
    siteMail($to, $subject, $body, true);
}

function _lpWrap(string $title, string $body): string {
    return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>
        body{font-family:Arial,sans-serif;background:#f4f6f8;margin:0;padding:0;}
        .wrap{max-width:560px;margin:30px auto;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,.08);}
        .hdr{background:#1a6b35;padding:20px 28px;color:#fff;}
        .hdr h1{margin:0;font-size:18px;font-weight:700;}
        .hdr p{margin:4px 0 0;font-size:13px;opacity:.8;}
        .body{padding:24px 28px;}
        .body p{color:#374151;font-size:14px;line-height:1.6;margin:0 0 12px;}
        .detail-box{background:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;padding:16px 20px;margin:16px 0;}
        .row{display:flex;padding:5px 0;border-bottom:1px solid #f3f4f6;}
        .row:last-child{border-bottom:none;}
        .lbl{color:#6b7280;font-size:13px;width:140px;flex-shrink:0;}
        .val{color:#111827;font-size:13px;font-weight:600;}
        .row.pay .lbl{color:#1a6b35;font-weight:700;}
        .row.pay .val{font-size:14px;}
        .btn{display:inline-block;background:#1a6b35;color:#fff;padding:10px 22px;border-radius:7px;text-decoration:none;font-size:14px;font-weight:700;margin-top:8px;}
        .ftr{background:#f9fafb;padding:16px 28px;font-size:12px;color:#9ca3af;border-top:1px solid #e5e7eb;}
    </style></head><body><div class="wrap">
    <div class="hdr"><h1>BVTU LP Expense Voucher</h1><p>' . htmlspecialchars($title) . '</p></div>
    <div class="body">' . $body . '</div>
    <div class="ftr">Bulkley Valley Teachers\' Union &mdash; Automated notification. Please do not reply to this email &mdash; this mailbox is not monitored. Contact <a href="mailto:lp54@bctf.ca" style="color:#9ca3af;">lp54@bctf.ca</a> if you have questions.</div>
    </div></body></html>';
}

/**
 * Is this voucher paying somebody other than the person who submitted it?
 *
 * Keyed on a payee name being present, not on a separate flag: the two move
 * together, and a flag that could disagree with the name is a way for money to
 * go to the wrong place.
 */
function lpIsVendorPayment(array $v): bool {
    return trim((string)($v['payee_name'] ?? '')) !== '';
}

/**
 * Are the vendor-payee columns on this server yet?
 *
 * For SQL that has to name them. A failed ALTER must cost the payee column in
 * a report, never the report itself.
 */
function lpHasPayeeColumns(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $ok = (int)getDB()->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='lp_vouchers'
               AND COLUMN_NAME='payee_name'"
        )->fetchColumn() > 0;
    } catch (\Throwable $e) {
        error_log('lpHasPayeeColumns: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/**
 * May the payee still be changed?
 *
 * Only before anybody has signed. A signature is a signature on a particular
 * payee: letting the destination be edited afterwards would mean the Treasurer
 * and VP had authorised a payment to one party and the money left for another,
 * which is the whole thing two signatures exist to stop.
 */
function lpPayeeEditable(array $v): bool {
    // Not once it has been submitted: the Treasurer has already been emailed
    // the voucher by then, and editing the destination afterwards means a
    // signature given against a payee nobody reviewed. Decline it and submit
    // again to change who gets paid.
    return in_array((string)($v['status'] ?? ''), ['draft', 'rejected'], true);
}

/**
 * Who the e-transfer actually goes to, asked in one place.
 *
 * Every surface that tells somebody where to send money must come through
 * here. The payment instruction used to read submitted_by_email directly, so
 * a vendor payment would have quietly e-transferred the President instead of
 * the vendor.
 *
 * Returns ['name', 'email', 'vendor' => bool].
 */
function lpPayTo(array $v): array {
    if (lpIsVendorPayment($v)) {
        return [
            'name'   => trim((string)$v['payee_name']),
            // Falls back to nothing rather than to the submitter: an empty
            // e-transfer address must read as "ask who to pay", never as
            // "pay the person who filled this in".
            'email'  => trim((string)($v['payee_email'] ?? '')),
            'vendor' => true,
        ];
    }
    return [
        'name'   => (string)($v['submitted_by'] ?? ''),
        'email'  => (string)($v['submitted_by_email'] ?? ''),
        'vendor' => false,
    ];
}

/** The rows every voucher email opens with. Number only when there is one. */
function _lpVoucherRows(array $v): string {
    $num = trim((string)($v['voucher_number'] ?? ''));
    return '<div class="row"><span class="lbl">Voucher</span><span class="val">' . htmlspecialchars($v['name']) . '</span></div>'
         . ($num !== ''
            ? '<div class="row"><span class="lbl">Number</span><span class="val">' . htmlspecialchars($num) . '</span></div>'
            : '')
         . '<div class="row"><span class="lbl">Submitted by</span><span class="val">' . htmlspecialchars($v['submitted_by']) . '</span></div>';
}

function _lpVoucherBox(array $v, float $total): string {
    $siteUrl = defined('SITE_URL') ? SITE_URL : 'https://bvtu.ca';
    return '<div class="detail-box">'
         . _lpVoucherRows($v)
         // The payee goes in front of both signers, not just in the payment
         // instruction at the end: the signature is the moment to know who
         // the money is going to.
         . (lpIsVendorPayment($v)
            ? '<div class="row"><span class="lbl">Pay to</span><span class="val">'
              . htmlspecialchars(lpPayTo($v)['name']) . '</span></div>'
              // The address too, not just the name: it is the address the money
              // follows, so it is the thing being signed for.
              . '<div class="row"><span class="lbl">E-transfer to</span><span class="val">'
              . htmlspecialchars(lpPayTo($v)['email'] ?: 'not given') . '</span></div>'
            : '')
         . '<div class="row"><span class="lbl">Total</span><span class="val">$' . number_format($total, 2) . '</span></div>'
         . '</div>'
         . '<p><a class="btn" href="' . $siteUrl . '/members/approvals.php">Review in Approvals &amp; Payments</a></p>';
}

function lpEmailSubmitted(array $v, float $total): void {
    $body = '<p><strong>' . htmlspecialchars($v['submitted_by']) . '</strong> has submitted an LP expense voucher for Treasurer approval.</p>'
          . _lpVoucherBox($v, $total);
    foreach (lpGetTreasurerEmails() as $email) {
        lpNotify($email, 'LP Voucher for Review — ' . $v['name'], _lpWrap('New LP Voucher Submitted', $body));
    }
}

function lpEmailTreasurerApproved(array $v, float $total): void {
    $vendor = lpIsVendorPayment($v);
    $body = '<p>The LP expense voucher has been approved by the BVTU Treasurer and now requires '
          . ($vendor
             ? 'a second signature from the President or the Vice-President.'
             : 'the Vice-President\'s signature.')
          . '</p>'
          . _lpVoucherBox($v, $total);
    // On a vendor payment the submitter may be the second signature, so they
    // have to be told it is waiting on them. Addressed once even if they are
    // also on the VP list.
    $to = lpGetVPEmails();
    if ($vendor && !empty($v['submitted_by_email'])) $to[] = $v['submitted_by_email'];
    $seen = [];
    foreach ($to as $email) {
        $k = strtolower(trim((string)$email));
        if ($k === '' || isset($seen[$k])) continue;
        $seen[$k] = true;
        lpNotify($email, 'LP Voucher — Second Signature Required — ' . $v['name'], _lpWrap('Second Signature Required', $body));
    }
}

function lpEmailVPApproved(array $v, float $total): void {
    $siteUrl = defined('SITE_URL') ? SITE_URL : 'https://bvtu.ca';
    $pay = lpPayTo($v);
    // Asked of lpPayTo(), never of submitted_by_email. A vendor payment that
    // printed the submitter's address here would have the Treasurer e-transfer
    // the President for an invoice the union owes somebody else.
    $where = $pay['email'] !== ''
        ? htmlspecialchars($pay['email'])
        : '<strong style="color:#991b1b;">no e-transfer address on the voucher &mdash; '
          . 'ask before paying</strong>';
    // One box, one button. The payee always gets a Pay row — on a
    // reimbursement that is the submitter — so the email has the same shape
    // whoever is being paid.
    $body = '<p>The LP expense voucher has both signatures and is <strong>ready for e-transfer</strong>.</p>'
          . '<div class="detail-box">'
          . _lpVoucherRows($v)
          . '<div class="row pay"><span class="lbl">Pay</span><span class="val">' . htmlspecialchars($pay['name']) . '</span></div>'
          . '<div class="row pay"><span class="lbl">E-transfer to</span><span class="val">' . $where . '</span></div>'
          . '<div class="row pay"><span class="lbl">Amount</span><span class="val">$' . number_format($total, 2) . '</span></div>'
          . '</div>'
          . '<p><a class="btn" href="' . $siteUrl . '/members/approvals.php">Open Approvals &amp; Payments</a></p>';
    /* Whoever may actually record it, not the Treasurer roster by assumption.
     * On a vendor payment to the Treasurer they are barred and the President
     * is the one who can act; mailing the Treasurer told the wrong person and
     * left the right one waiting for a message that never came. Falls back to
     * the Treasurer roster only if nobody qualifies, so a misconfigured site
     * still sends something rather than nothing. */
    $to = lpPaymentRecorderEmails($v) ?: lpGetTreasurerEmails();
    foreach ($to as $email) {
        lpNotify($email, 'LP Voucher Ready for Payment — ' . $v['name'], _lpWrap('Ready for E-Transfer', $body));
    }
}

function lpEmailRejected(array $v): void {
    $body = '<p>Your LP expense voucher has been rejected.</p>'
          . '<div class="detail-box"><div class="row"><span class="lbl">Voucher</span><span class="val">' . htmlspecialchars($v['name']) . '</span></div>'
          . '<div class="row"><span class="lbl">Rejected by</span><span class="val">' . htmlspecialchars($v['rejected_by_name'] ?? '—') . '</span></div>'
          . '<div class="row"><span class="lbl">Reason</span><span class="val">' . htmlspecialchars($v['rejection_note'] ?? '—') . '</span></div>'
          . '</div>';
    if ($v['submitted_by_email']) {
        lpNotify($v['submitted_by_email'], 'LP Voucher Rejected — ' . $v['name'], _lpWrap('Voucher Rejected', $body));
    }
}

function lpEmailPaid(array $v, float $total): void {
    // Recorded by the person paid (lpIsRecipientConfirming): they need no
    // email telling them what they just did.
    if (strcasecmp(trim((string)($v['paid_by_email'] ?? '')), trim((string)($v['submitted_by_email'] ?? ''))) === 0) return;
    $pay = lpPayTo($v);
    $body = '<p>' . ($pay['vendor']
            ? 'The payment you submitted has been sent by e-transfer.'
            : 'Your LP expense voucher has been paid via e-transfer.') . '</p>'
          . '<div class="detail-box">'
          . '<div class="row"><span class="lbl">Voucher</span><span class="val">' . htmlspecialchars($v['name']) . '</span></div>'
          . ($pay['vendor']
             ? '<div class="row"><span class="lbl">Paid to</span><span class="val">'
               . htmlspecialchars($pay['name']) . '</span></div>'
             : '')
          . '<div class="row"><span class="lbl">Amount</span><span class="val">$' . number_format($total, 2) . '</span></div>'
          . '<div class="row"><span class="lbl">Paid by</span><span class="val">' . htmlspecialchars($v['paid_by_name'] ?? '—') . '</span></div>'
          . '</div>';
    if ($v['submitted_by_email']) {
        lpNotify($v['submitted_by_email'],
                 ($pay['vendor'] ? 'Payment Sent — ' : 'LP Voucher Paid — ') . $v['name'],
                 _lpWrap('Payment Sent', $body));
    }
}

function lpGetExpensesByGrant(int $grantId): array {
    lpEnsureGrantExclusion();
    $s = getDB()->prepare(
        "SELECT e.id, e.expense_date, e.description, e.travel_km, e.travel_amt,
                e.meals, e.gifts, e.misc, e.office, e.phone,
                e.receipt_path, e.receipt_filename, e.receipt_extra, e.created_at,
                e.grant_excluded, e.grant_counted_at,
                v.name AS voucher_name, v.voucher_number, v.id AS voucher_id, v.status AS voucher_status
         FROM lp_expenses e
         JOIN lp_vouchers v ON v.id = e.voucher_id
         WHERE e.grant_id=?
         ORDER BY e.expense_date, e.id"
    );
    $s->execute([$grantId]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

/** Most recent "submitted to BCTF" record for a grant, or null if never submitted */
function lpGetGrantSubmission(int $grantId): ?array {
    $s = getDB()->prepare(
        "SELECT * FROM lp_grant_submissions WHERE grant_id=? ORDER BY submitted_at DESC LIMIT 1"
    );
    $s->execute([$grantId]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Record that a grant's receipts have been submitted to BCTF */
function lpMarkGrantSubmitted(int $grantId, string $email, string $name, string $note = ''): void {
    getDB()->prepare(
        "INSERT INTO lp_grant_submissions (grant_id, submitted_at, submitted_by_email, submitted_by_name, note)
         VALUES (?, NOW(), ?, ?, ?)"
    )->execute([$grantId, $email, $name, $note]);
}

/** Remove the most recent "submitted" record for a grant (undo) */
function lpUnmarkGrantSubmitted(int $grantId): void {
    $s = getDB()->prepare(
        "SELECT id FROM lp_grant_submissions WHERE grant_id=? ORDER BY submitted_at DESC LIMIT 1"
    );
    $s->execute([$grantId]);
    $id = $s->fetchColumn();
    if ($id) {
        getDB()->prepare("DELETE FROM lp_grant_submissions WHERE id=?")->execute([(int)$id]);
    }
}

function lpDeleteVoucher(int $id): void {
    $db = getDB();
    // Delete receipt files from disk first — every receipt on each line, not
    // just the first, or the extras are left on the server for ever with
    // nothing in the database pointing at them.
    try {
        $s = $db->prepare("SELECT receipt_path, receipt_extra FROM lp_expenses WHERE voucher_id=?");
        $s->execute([$id]);
        $rows = $s->fetchAll();
    } catch (\Throwable $e) {
        // A server without the column still deletes what it can name.
        $s = $db->prepare("SELECT receipt_path FROM lp_expenses WHERE voucher_id=?");
        $s->execute([$id]);
        $rows = $s->fetchAll();
    }
    foreach ($rows as $row) {
        foreach (lpRowReceipts($row) as $rc) {
            $disk = LP_RECEIPTS_DIR . basename($rc['path']);
            if (file_exists($disk)) @unlink($disk);
        }
    }
    $db->prepare("DELETE FROM lp_expenses WHERE voucher_id=?")->execute([$id]);
    $db->prepare("DELETE FROM lp_vouchers WHERE id=?")->execute([$id]);
}

function lpBudgetSummary(int $year = 0): array {
    if (!$year) $year = lpCurrentYear();
    $lines = lpGetBudgetLines($year);
    $direct = lpDirectTotals('budget_line_id', $year);
    $db = getDB();
    foreach ($lines as &$l) {
        $s = $db->prepare(
            "SELECT COALESCE(SUM(e.travel_amt+e.meals+e.gifts+e.misc+e.office+e.phone),0)
             FROM lp_expenses e
             JOIN lp_vouchers v ON v.id = e.voucher_id
             WHERE e.budget_line_id=?"
        );
        $s->execute([$l['id']]);
        $l['spent_vouchers'] = (float)$s->fetchColumn();
        $l['spent_direct']   = $direct[(int)$l['id']] ?? 0.0;
        $l['spent']          = $l['spent_vouchers'] + $l['spent_direct'];
        $l['remaining']      = $l['budget'] - $l['spent'];
        $l['pct']            = $l['budget'] > 0 ? round($l['spent'] / $l['budget'] * 100) : 0;
    }
    return $lines;
}

/**
 * Every school year that has anything recorded against it, newest first.
 * Drawn from vouchers, grants and budget lines together, so a year that was
 * set up but never spent against still appears.
 */
function lpYearsWithData(): array {
    $years = [];
    foreach (['SELECT DISTINCT year FROM lp_vouchers',
              'SELECT DISTINCT year FROM lp_grants',
              'SELECT DISTINCT year FROM lp_budget_lines'] as $sql) {
        try {
            foreach (getDB()->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $y) {
                $y = (int)$y;
                if ($y > 0) $years[$y] = true;
            }
        } catch (Exception $e) {}
    }
    $years[lpCurrentYear()] = true;   // always offer the year we are in
    $years = array_keys($years);
    rsort($years);
    return $years;
}

/** "2025–2026", matching how lp-grants-manage.php already writes it. */
function lpYearLabel(int $year): string {
    return $year . '–' . ($year + 1);
}

/**
 * Vouchers from other school years that are still in flight.
 *
 * Scoping the dashboard to one year is right for reporting and wrong for
 * unfinished business: a voucher submitted in August and still unapproved in
 * October belongs to last school year and would otherwise disappear from the
 * President's view entirely.
 */
function lpUnfinishedOtherYears(int $currentYear): array {
    try {
        $s = getDB()->prepare(
            "SELECT year, COUNT(*) AS n FROM lp_vouchers
             WHERE year <> ? AND status NOT IN ('paid','rejected','draft')
             GROUP BY year ORDER BY year DESC"
        );
        $s->execute([$currentYear]);
        return $s->fetchAll();
    } catch (Exception $e) {
        return [];
    }
}

/* ---------------------------------------------------------------------------
 * Year end
 *
 * Closing a year is a flag and a set of copies. Nothing is moved and nothing is
 * deleted: a rollover that relocates rows is a rollover that can lose them, and
 * you would only find out twelve months later.
 * ------------------------------------------------------------------------ */

function lpYearStatusEnsure(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        getDB()->exec("CREATE TABLE IF NOT EXISTS lp_year_status (
            year       INT PRIMARY KEY,
            closed_at  DATETIME DEFAULT NULL,
            closed_by  VARCHAR(255) NOT NULL DEFAULT ''
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) {}
}

function lpYearIsClosed(int $year): bool {
    lpYearStatusEnsure();
    try {
        $s = getDB()->prepare("SELECT closed_at FROM lp_year_status WHERE year=?");
        $s->execute([$year]);
        return (bool)$s->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

/** Returns false if the close did not stick — the caller must not claim it did. */
function lpCloseYear(int $year, string $by): bool {
    lpYearStatusEnsure();
    try {
        getDB()->prepare(
            "INSERT INTO lp_year_status (year, closed_at, closed_by) VALUES (?, NOW(), ?)
             ON DUPLICATE KEY UPDATE closed_at=NOW(), closed_by=VALUES(closed_by)"
        )->execute([$year, $by]);
        return true;
    } catch (Exception $e) {
        error_log('lpCloseYear: ' . $e->getMessage());
        return false;
    }
}

/** Closing is reversible on purpose: it is a marker, not a destructive step. */
function lpReopenYear(int $year): bool {
    lpYearStatusEnsure();
    try {
        getDB()->prepare("UPDATE lp_year_status SET closed_at=NULL WHERE year=?")->execute([$year]);
        return true;
    } catch (Exception $e) {
        error_log('lpReopenYear: ' . $e->getMessage());
        return false;
    }
}

/**
 * Carry grants and budget lines from one year into another.
 *
 * Matches on name and updates the amount, rather than refusing when the target
 * year already has rows. It always does: lpEnsureTables() seeds a new year from
 * LP_GRANTS_SEED on the first page load after September, so by the time anyone
 * opens a year-end page the rows exist and a plain "copy if empty" can never
 * run. Existing spending is untouched — only names and budgets are involved.
 *
 * Returns ['grants' => [added, updated], 'lines' => [added, updated], 'error' => string].
 * A swallowed failure here would report "nothing to carry forward" — which reads
 * as success — when in fact nothing could be written at all.
 */
function lpCarryForward(int $from, int $to): array {
    $db  = getDB();
    $out = ['grants' => [0, 0], 'lines' => [0, 0], 'error' => ''];

    foreach ([['lp_grants', 'grants'], ['lp_budget_lines', 'lines']] as $pair) {
        list($table, $key) = $pair;
        try {
            $src = $db->prepare("SELECT name, budget FROM {$table} WHERE year=? AND active=1 ORDER BY name");
            $src->execute([$from]);
            $rows = $src->fetchAll();

            // active is deliberately left alone on update. A line the admin
            // removed from the new year was removed on purpose; carrying
            // budgets forward should not quietly bring it back. New rows take
            // the column default, which is 1.
            $find = $db->prepare("SELECT id FROM {$table} WHERE year=? AND name=? LIMIT 1");
            $upd  = $db->prepare("UPDATE {$table} SET budget=? WHERE id=?");
            $ins  = $db->prepare("INSERT INTO {$table} (name, budget, year) VALUES (?,?,?)");

            foreach ($rows as $r) {
                $find->execute([$to, $r['name']]);
                $id = (int)$find->fetchColumn();
                if ($id) { $upd->execute([$r['budget'], $id]); $out[$key][1]++; }
                else     { $ins->execute([$r['name'], $r['budget'], $to]); $out[$key][0]++; }
            }
        } catch (Exception $e) {
            error_log('lpCarryForward: ' . $e->getMessage());
            $out['error'] = 'Some budgets could not be copied. The problem has been logged.';
        }
    }
    return $out;
}

/** What is still open in a year — the things to settle before closing it. */
function lpYearOutstanding(int $year): array {
    $out = ['vouchers' => [], 'claims' => [], 'collab' => 0];
    try {
        $s = getDB()->prepare(
            "SELECT id, voucher_number, name, status FROM lp_vouchers
             WHERE year=? AND status NOT IN ('paid','rejected','draft')
             ORDER BY created_at"
        );
        $s->execute([$year]);
        $out['vouchers'] = $s->fetchAll();
    } catch (Exception $e) {}

    try {
        require_once __DIR__ . '/exp-db.php';
        foreach (expBatchGetAll('', $year) as $b) {
            if (!in_array($b['status'], ['paid', 'rejected', 'draft'], true)) $out['claims'][] = $b;
        }
    } catch (Exception $e) {}

    try {
        require_once __DIR__ . '/collab-grant-db.php';
        cgEnsureTable();
        $s = getDB()->prepare(
            "SELECT COUNT(*) FROM collab_grant_applications WHERE school_year=? AND status='pending'"
        );
        $s->execute([$year]);
        $out['collab'] = (int)$s->fetchColumn();
    } catch (Exception $e) {}

    return $out;
}

/**
 * Section key => file name stem. Shared by the archive page's per-section
 * downloads and the year-end bundle: with a map in each, a section added later
 * would appear in one and be silently absent from the other.
 */
const LP_ARCHIVE_SECTIONS = [
    'grants'   => 'grants',
    'lines'    => 'budget-lines',
    'vouchers' => 'vouchers',
    'claims'   => 'member-claims',
    'collab'   => 'collaboration-grants',
];

/**
 * One school year's records, section by section, as [headers, rows].
 *
 * Shared by the archive page, its per-section exports and the year-end
 * bundle, so all three describe a year identically. A column cannot appear
 * on screen and go missing from the file someone keeps for seven years.
 */
function archiveSection(string $key, array $grants, array $lines, array $vouchers,
                        array $claims, array $collab): array {
    switch ($key) {
        case 'grants':
            $rows = [];
            foreach ($grants as $g) {
                $rows[] = [$g['name'], number_format((float)$g['budget'], 2, '.', ''),
                           number_format((float)$g['spent'], 2, '.', ''),
                           number_format((float)$g['remaining'], 2, '.', '')];
            }
            return [['Grant', 'Budget', 'Spent', 'Remaining'], $rows];

        case 'lines':
            $rows = [];
            foreach ($lines as $l) {
                $rows[] = [$l['name'], number_format((float)$l['budget'], 2, '.', ''),
                           number_format((float)$l['spent'], 2, '.', ''),
                           number_format((float)$l['remaining'], 2, '.', '')];
            }
            return [['Budget line', 'Budget', 'Spent', 'Remaining'], $rows];

        case 'vouchers':
            $rows = [];
            foreach ($vouchers as $v) {
                $rows[] = [$v['voucher_number'] ?: ('#' . $v['id']), $v['name'],
                           $v['submitted_by'], str_replace('_', ' ', $v['status']),
                           number_format((float)$v['total_amount'], 2, '.', ''),
                           $v['created_at'] ? date('Y-m-d', strtotime($v['created_at'])) : ''];
            }
            return [['Voucher', 'Name', 'Submitted by', 'Status', 'Total', 'Created'], $rows];

        case 'claims':
            $rows = [];
            foreach ($claims as $b) {
                $rows[] = [$b['ref_code'], $b['title'] ?: '', $b['user_name'],
                           str_replace('_', ' ', $b['status']),
                           number_format(expBatchTotal((int)$b['id']), 2, '.', ''),
                           $b['created_at'] ? date('Y-m-d', strtotime($b['created_at'])) : ''];
            }
            return [['Ref', 'Claim', 'Member', 'Status', 'Total', 'Created'], $rows];

        case 'collab':
            $rows = [];
            foreach ($collab as $a) {
                $rows[] = [$a['applicant_name'], $a['applicant_email'], $a['school'],
                           // Granted where decided, asked otherwise; 0.75, not 0.75000.
                           rtrim(rtrim(number_format((float)($a['days_approved'] ?? $a['days_requested']),
                                                     2, '.', ''), '0'), '.'), $a['status'],
                           $a['submitted_at'] ? date('Y-m-d', strtotime($a['submitted_at'])) : '',
                           // The follow-through, so a year's record can be
                           // reconciled against the district without going back
                           // into the admin screen one application at a time.
                           !empty($a['atrieve_confirmed']) ? 'Yes' : 'No',
                           $a['invoice_number'] ?? '',
                           // NULL means nobody has costed it; 0.00 is a real
                           // figure and must export as 0.00, not as blank.
                           ($a['release_cost'] ?? null) !== null
                               ? number_format((float)$a['release_cost'], 2, '.', '') : '',
                           // One collaboration entered twice is costed once, so
                           // the year total skips the folded copy. The copy is
                           // still exported — a permanent archive that quietly
                           // dropped an approved application would be worse —
                           // and this names the row carrying the invoice, so
                           // the archive and the year's cost agree.
                           !empty($a['duplicate_of']) ? '#' . (int)$a['duplicate_of'] : ''];
            }
            return [['Applicant', 'Email', 'School', 'Days', 'Status', 'Submitted',
                     'Atrieve logged', 'Invoice number', 'Release cost',
                     'Same collaboration as'], $rows];
    }
    return [[], []];
}

// ── Direct expenses ─────────────────────────────────────────────────────────
//
// Money the union paid straight out — a cheque for a speaker, a deposit for a
// venue — that never passes through a President's voucher. It still spends a
// grant, so without somewhere to record it the Political Action total read low
// and the BCTF claim went in short.
//
// Kept in their own table rather than as vouchers-less rows in lp_expenses:
// lp_expenses.voucher_id is NOT NULL, every voucher query assumes it, and these
// carry things a reimbursement line has no use for — a payee and a cheque number.

function lpDirectEnsure(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        getDB()->exec("CREATE TABLE IF NOT EXISTS lp_direct_expenses (
            id               INT AUTO_INCREMENT PRIMARY KEY,
            year             INT NOT NULL,
            grant_id         INT DEFAULT NULL,
            budget_line_id   INT DEFAULT NULL,
            spent_on         DATE,
            payee            VARCHAR(200) NOT NULL DEFAULT '',
            description      TEXT,
            amount           DECIMAL(10,2) NOT NULL DEFAULT 0,
            cheque_ref       VARCHAR(60) NOT NULL DEFAULT '',
            receipt_path     VARCHAR(500),
            receipt_filename VARCHAR(255),
            created_by       VARCHAR(255) NOT NULL DEFAULT '',
            created_at       DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_year  (year),
            INDEX idx_grant (grant_id),
            INDEX idx_line  (budget_line_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) {
        error_log('lpDirectEnsure: ' . $e->getMessage());
    }
}

/** Returns the new row's id, or 0 when the figures do not make an expense. */
/**
 * RETIRED — no callers. Logging a payment after the fact was removed when
 * everything moved to the expense portal: money paid to somebody outside the
 * union is now a voucher with two signatures, not a row typed in afterwards.
 *
 * Kept, not deleted, because the rows it wrote are still read everywhere
 * (totals, archive bundle, receipts export) and a backfill may yet be needed.
 * Nothing should call it without a deliberate decision: it writes a payment
 * nobody signed for.
 */
function lpAddDirectExpense(array $d, string $by): int {
    lpDirectEnsure();
    $amount = round((float)($d['amount'] ?? 0), 2);
    $payee  = trim((string)($d['payee'] ?? ''));
    if ($amount <= 0 || $payee === '') return 0;
    // One or the other must be chosen, or the money is recorded against nothing
    // and the totals it exists to correct stay wrong.
    $grantId = (int)($d['grant_id'] ?? 0) ?: null;
    $lineId  = (int)($d['budget_line_id'] ?? 0) ?: null;
    if (!$grantId && !$lineId) return 0;

    $date = trim((string)($d['spent_on'] ?? ''));
    if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = '';

    try {
        getDB()->prepare(
            "INSERT INTO lp_direct_expenses
             (year, grant_id, budget_line_id, spent_on, payee, description, amount,
              cheque_ref, receipt_path, receipt_filename, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)"
        )->execute([
            (int)($d['year'] ?? lpCurrentYear()), $grantId, $lineId,
            $date !== '' ? $date : null,
            $payee, trim((string)($d['description'] ?? '')), $amount,
            trim((string)($d['cheque_ref'] ?? '')),
            ($d['receipt_path'] ?? '') ?: null,
            ($d['receipt_filename'] ?? '') ?: null,
            $by,
        ]);
        return (int)getDB()->lastInsertId();
    } catch (Exception $e) {
        error_log('lpAddDirectExpense: ' . $e->getMessage());
        return 0;
    }
}

function lpGetDirectExpenses(int $year, ?int $grantId = null, ?int $lineId = null): array {
    lpDirectEnsure();
    lpEnsureGrantExclusion();
    $sql = "SELECT d.*, g.name AS grant_name, b.name AS budget_line_name
            FROM lp_direct_expenses d
            LEFT JOIN lp_grants g       ON g.id = d.grant_id
            LEFT JOIN lp_budget_lines b ON b.id = d.budget_line_id
            WHERE d.year=?";
    $args = [$year];
    if ($grantId !== null) { $sql .= " AND d.grant_id=?";       $args[] = $grantId; }
    if ($lineId  !== null) { $sql .= " AND d.budget_line_id=?"; $args[] = $lineId;  }
    $sql .= " ORDER BY d.spent_on, d.id";
    try {
        $s = getDB()->prepare($sql);
        $s->execute($args);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

function lpGetDirectExpense(int $id): ?array {
    lpDirectEnsure();
    $s = getDB()->prepare("SELECT * FROM lp_direct_expenses WHERE id=?");
    $s->execute([$id]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}

function lpDeleteDirectExpense(int $id): bool {
    lpDirectEnsure();
    try {
        $st = getDB()->prepare("DELETE FROM lp_direct_expenses WHERE id=?");
        $st->execute([$id]);
        return $st->rowCount() > 0;
    } catch (Exception $e) {
        return false;
    }
}

/** What direct spending adds to a grant or budget line, keyed by its id. */
function lpDirectTotals(string $column, int $year): array {
    lpDirectEnsure();
    $col = $column === 'grant_id' ? 'grant_id' : 'budget_line_id';
    // An unticked item is out of the grant's total only, never the line's.
    $skip = '';
    if ($col === 'grant_id') { lpEnsureGrantExclusion(); $skip = ' AND grant_excluded=0'; }
    try {
        $s = getDB()->prepare(
            "SELECT $col AS k, COALESCE(SUM(amount),0) AS t
             FROM lp_direct_expenses WHERE year=? AND $col IS NOT NULL{$skip} GROUP BY $col");
        $s->execute([$year]);
        $out = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['k']] = (float)$r['t'];
        return $out;
    } catch (Exception $e) {
        return [];
    }
}
