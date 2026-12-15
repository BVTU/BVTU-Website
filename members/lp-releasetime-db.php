<?php
/**
 * lp-releasetime-db.php — BCTF Local Support Grant: Release Time.
 *
 * Replaces the "RELEASE TIME GRANT Who When" Word doc.
 *
 * The shape of this comes straight from the two BCTF forms. You log release a
 * day at a time — date, who, how many days, why — but the BCTF reimbursement
 * table wants one row per INVOICE, and a district invoice rarely lines up with
 * one entry: invoice 556 in 2025-26 covered three people across two dates,
 * invoice 604 covered one person across three dates in two months. Hand-rolling
 * the log into that table is where the totals go wrong.
 *
 * So entries stay a day-at-a-time log, invoices are their own record, and the
 * link between them generates the BCTF table. Nothing is retyped.
 *
 * Cost sits on the invoice, not the entry, because that is how the district
 * bills: 556 was 3 days for $1,362.25, which is no per-day rate at all. A
 * per-day figure is derived for display and never entered.
 *
 * President only, via lpCanView().
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lp-db.php';

/** Where invoice PDFs live. Shares the LP receipts directory and its .htaccess. */
if (!defined('LP_RT_DIR')) define('LP_RT_DIR', LP_RECEIPTS_DIR);

/**
 * Members' Guide 10.J.18-3.a: the annual day cap by local FTE.
 * Ordered low to high; the first tier the FTE fits is the one that applies.
 *
 * Checked against the form at every boundary: 175→40, 176→60, 510→60, 511→80,
 * 999→80, 1000→100, 1499→100, 1500→120, 2999→120, 3001→140. BVTU is 103 FTE,
 * so 40.
 *
 * The form leaves two things undefined and this makes a choice about both:
 * a fraction between two bands (175.5) takes the higher band, and exactly
 * 3000 — which falls between "1,500–2,999" and "over 3,000" — takes 140. The
 * cap is editable on the page precisely so a BCTF ruling wins over this guess.
 */
const LP_RT_TIERS = [
    [175,  40], [510,  60], [999,  80], [1499, 100], [2999, 120], [PHP_INT_MAX, 140],
];

function lpRtCapForFte(float $fte): int {
    foreach (LP_RT_TIERS as $t) { if ($fte <= $t[0]) return $t[1]; }
    return 140;
}

/**
 * The school year a date falls in — September starts a new one, matching
 * lpCurrentYear(). Used to stop a mistyped year being filed under, and
 * counted against, the wrong year's cap.
 */
function lpRtYearOfDate(string $date): ?int {
    $t = strtotime($date);
    if ($t === false) return null;
    $m = (int)date('n', $t);
    return $m >= 9 ? (int)date('Y', $t) : (int)date('Y', $t) - 1;
}

function lpRtEnsureTables(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = getDB();

    // FTE decides the cap, so it is recorded per year rather than assumed.
    // day_cap is stored rather than always derived: if the BCTF ever rules a
    // different number for us, it is an edit here, not a code change.
    $db->exec("CREATE TABLE IF NOT EXISTS lp_rt_years (
        year        INT PRIMARY KEY,
        fte         DECIMAL(7,2) DEFAULT NULL,
        day_cap     INT NOT NULL DEFAULT 40,
        report      TEXT,
        updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // total_cost is NULLABLE on purpose: an invoice logged before its dollar
    // figure is known must read as "not recorded yet", not as $0.00.
    $db->exec("CREATE TABLE IF NOT EXISTS lp_rt_invoices (
        id             INT AUTO_INCREMENT PRIMARY KEY,
        year           INT NOT NULL,
        invoice_number VARCHAR(100) NOT NULL DEFAULT '',
        invoice_date   DATE DEFAULT NULL,
        total_cost     DECIMAL(10,2) DEFAULT NULL,
        file_path      VARCHAR(255) NOT NULL DEFAULT '',
        original_name  VARCHAR(255) NOT NULL DEFAULT '',
        notes          TEXT,
        created_at     DATETIME DEFAULT CURRENT_TIMESTAMP,
        created_by     VARCHAR(255) NOT NULL DEFAULT '',
        INDEX idx_year (year)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // days is DECIMAL(3,1): half days are real — 2025-26 invoice 590 was 0.5.
    // excluded/excluded_reason are no longer written or read: a day in this
    // log is a day being claimed. Kept so the decisions taken while the
    // button existed can still be read out of the table.
    $db->exec("CREATE TABLE IF NOT EXISTS lp_rt_entries (
        id              INT AUTO_INCREMENT PRIMARY KEY,
        year            INT NOT NULL,
        release_date    DATE NOT NULL,
        member_name     VARCHAR(255) NOT NULL,
        days            DECIMAL(3,1) NOT NULL DEFAULT 1.0,
        reason          VARCHAR(500) NOT NULL DEFAULT '',
        excluded        TINYINT(1) NOT NULL DEFAULT 0,
        excluded_reason VARCHAR(255) NOT NULL DEFAULT '',
        invoice_id      INT DEFAULT NULL,
        created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
        created_by      VARCHAR(255) NOT NULL DEFAULT '',
        INDEX idx_year (year),
        INDEX idx_invoice (invoice_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    /* What this day cost, when the district breaks it out.
     *
     * NULL rather than 0: a day logged before the invoice arrives has no cost
     * known, and 0.00 would read as free. Typed rather than split from the
     * invoice total, because an even split across a lump invoice is a number
     * nobody charged — TTOC rates differ between teachers.
     *
     * It is the breakdown, not the figure of record. What BVTU paid is the
     * invoice total, and that is what the grant budget, the page's own
     * totals and the BCTF export all count. These add up underneath the log
     * so a bill can be checked against it line by line; if the two disagree,
     * the invoice is right and one of these rows is wrong.
     */
    try {
        $has = $db->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_rt_entries'
             AND COLUMN_NAME = 'cost'"
        )->fetchColumn();
        if (!$has) $db->exec("ALTER TABLE lp_rt_entries ADD COLUMN cost DECIMAL(10,2) DEFAULT NULL");
    } catch (Exception $e) {
        error_log('lp_rt_entries.cost: ' . $e->getMessage());
    }

    /* Days set aside while the "don't claim" button existed.
     *
     * Nothing reads the flag any more, so a row still carrying it would be
     * claimed by every total while reading as not-claimed in the table — and
     * with the button gone there would be no way to resolve the two. Cleared
     * once, here, rather than left to be discovered. excluded_reason is left
     * alone, so why the day was set aside is still on the row for anyone who
     * goes looking.
     */
    try {
        $n = $db->exec("UPDATE lp_rt_entries SET excluded=0 WHERE excluded<>0");
        if ($n) error_log("lp_rt_entries: {$n} day(s) marked not-claimed are now claimed; "
                        . 'the "do not claim" button has been removed.');
    } catch (Exception $e) {
        error_log('lp_rt_entries.excluded: ' . $e->getMessage());
    }
}

/**
 * Did the cost column make it onto the table?
 *
 * The ALTER above is best-effort and logs rather than throws, so naming the
 * column unconditionally in the INSERT and UPDATE would turn one failed
 * migration into every add and every edit fatalling. Same shape as
 * lpHasPayeeColumns() in lp-db.php.
 */
function lpRtHasCost(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $ok = (int)getDB()->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='lp_rt_entries'
               AND COLUMN_NAME='cost'"
        )->fetchColumn() > 0;
    } catch (\Throwable $e) {
        error_log('lpRtHasCost: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/**
 * A typed dollar figure, null when the box was left empty, or false when what
 * was typed is not a figure at all.
 *
 * Three answers, not two. Folding "450.oo" into null would wipe a cost that
 * had been recorded and report "Entry updated" — the invoice form has always
 * refused that input, and this one should too.
 */
function lpRtCost($raw) {
    $v = trim((string)$raw);
    if ($v === '') return null;
    $v = str_replace([',', '$', ' '], '', $v);
    // Digits and at most one point. is_numeric() also accepts "1e5", which
    // is a typo that stores a hundred-thousand-dollar release day.
    if (!preg_match('/^\d+(\.\d{1,2})?$/', $v)) return false;
    $n = round((float)$v, 2);
    // Negative would subtract from the claimed total; too large overflows
    // DECIMAL(10,2) and throws where a message was wanted.
    if ($n < 0 || $n > 99999999.99) return false;
    return $n;
}

/** Days without trailing zeros: 1, 0.5, 2.5 — never "1.0". */
function lpRtDays(float $d): string { return rtrim(rtrim(number_format($d, 1), '0'), '.'); }

/** The year row, created on first use so the page never has a missing record. */
function lpRtYear(int $year): array {
    lpRtEnsureTables();
    $db = getDB();
    $s  = $db->prepare("SELECT * FROM lp_rt_years WHERE year=?");
    $s->execute([$year]);
    $row = $s->fetch();
    if (!$row) {
        $db->prepare("INSERT INTO lp_rt_years (year, day_cap) VALUES (?,40)")->execute([$year]);
        $s->execute([$year]);
        $row = $s->fetch();
    }
    return $row ?: ['year' => $year, 'fte' => null, 'day_cap' => 40, 'report' => ''];
}

/**
 * A cap of 0 is never what anyone meant — an emptied box would otherwise save
 * as zero and the page would read "of 0 allowed". Out-of-range keeps whatever
 * is already stored.
 */
function lpRtSaveYear(int $year, $fte, int $cap, string $report): void {
    lpRtEnsureTables();
    $cur = lpRtYear($year);
    if ($cap < 1 || $cap > 200) $cap = (int)$cur['day_cap'];
    getDB()->prepare("UPDATE lp_rt_years SET fte=?, day_cap=?, report=? WHERE year=?")
           ->execute([($fte === '' || $fte === null) ? null : (float)$fte,
                      $cap, $report, $year]);
}

/** Every year this tool knows about — entries or settings alone is enough. */
function lpRtYears(): array {
    lpRtEnsureTables();
    $rows = getDB()->query(
        "SELECT year FROM lp_rt_entries UNION SELECT year FROM lp_rt_years ORDER BY year DESC"
    )->fetchAll();
    return array_map(function ($r) { return (int)$r['year']; }, $rows);
}

// ── Entries ──────────────────────────────────────────────────────────────────

function lpRtEntries(int $year): array {
    lpRtEnsureTables();
    $s = getDB()->prepare(
        "SELECT e.*, i.invoice_number, i.invoice_date, i.total_cost
           FROM lp_rt_entries e
           LEFT JOIN lp_rt_invoices i ON i.id = e.invoice_id
          WHERE e.year = ?
          ORDER BY e.release_date, e.member_name, e.id"
    );
    $s->execute([$year]);
    $rows = $s->fetchAll();
    /* Filled in after the fetch rather than aliased into the SELECT. Aliased,
     * a server that has the column while the information_schema probe fails
     * would name it twice — and the NULL alias wins under FETCH_ASSOC, so
     * every recorded cost would read as blank. */
    foreach ($rows as &$r) { if (!array_key_exists('cost', $r)) $r['cost'] = null; }
    unset($r);
    return $rows;
}

function lpRtEntry(int $id): ?array {
    lpRtEnsureTables();
    $s = getDB()->prepare("SELECT * FROM lp_rt_entries WHERE id=?");
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

function lpRtAddEntry(int $year, string $date, string $name, float $days,
                      string $reason, string $by, ?float $cost = null): int {
    lpRtEnsureTables();
    if (lpRtHasCost()) {
        getDB()->prepare(
            "INSERT INTO lp_rt_entries (year, release_date, member_name, days, reason, cost, created_by)
             VALUES (?,?,?,?,?,?,?)"
        )->execute([$year, $date, mb_substr(trim($name), 0, 255), $days,
                    mb_substr(trim($reason), 0, 500), $cost, $by]);
    } else {
        getDB()->prepare(
            "INSERT INTO lp_rt_entries (year, release_date, member_name, days, reason, created_by)
             VALUES (?,?,?,?,?,?)"
        )->execute([$year, $date, mb_substr(trim($name), 0, 255), $days,
                    mb_substr(trim($reason), 0, 500), $by]);
    }
    return (int)getDB()->lastInsertId();
}

function lpRtUpdateEntry(int $id, string $date, string $name, float $days,
                         string $reason, ?float $cost = null): void {
    lpRtEnsureTables();
    if (lpRtHasCost()) {
        getDB()->prepare(
            "UPDATE lp_rt_entries SET release_date=?, member_name=?, days=?, reason=?, cost=? WHERE id=?"
        )->execute([$date, mb_substr(trim($name), 0, 255), $days,
                    mb_substr(trim($reason), 0, 500), $cost, $id]);
    } else {
        getDB()->prepare(
            "UPDATE lp_rt_entries SET release_date=?, member_name=?, days=?, reason=? WHERE id=?"
        )->execute([$date, mb_substr(trim($name), 0, 255), $days,
                    mb_substr(trim($reason), 0, 500), $id]);
    }
}

/**
 * The year's invoice with this number, or a new one carrying only the number.
 *
 * So an invoice number can be typed where the day is logged: the district
 * often sends the number before the bill, and the date, cost and file are
 * added on the invoice later. Matched without case or surrounding space, so
 * "INV-556" typed twice lands on one invoice, not two.
 */
function lpRtInvoiceForNumber(int $year, string $number, string $by): int {
    return lpRtFindInvoice($year, $number)
        ?: lpRtAddInvoice($year, mb_substr(trim($number), 0, 100), '', null, '', $by);
}

/** "INV-0647", "#647" and "647" are the same invoice number; "647A" and
 *  "647B" are not. A leading prefix, spacing, dashes and leading zeros go. */
function lpRtInvNumKey(string $n): string {
    $n = strtolower(trim($n));
    $k = preg_replace('/^[a-z#.:\s-]*(?=\d)/', '', $n);
    $k = ltrim(preg_replace('/[\s-]+/', '', $k), '0');
    return $k !== '' ? $k : $n;
}

/** The year's first invoice with this number, or 0 — "INV-0647" and "647"
 *  being one number, wherever it was typed or read. */
function lpRtFindInvoice(int $year, string $number): int {
    lpRtEnsureTables();
    $number = lpRtInvNumKey(mb_substr($number, 0, 100));
    // Compared in PHP: LOWER() on a column against a bound parameter can fail
    // on a collation mismatch, after the day itself has already been saved.
    $s = getDB()->prepare("SELECT id, invoice_number FROM lp_rt_invoices WHERE year=? ORDER BY id");
    $s->execute([$year]);
    foreach ($s->fetchAll() as $r) {
        if (lpRtInvNumKey((string)$r['invoice_number']) === $number) return (int)$r['id'];
    }
    return 0;
}

/** Put one day on an invoice, or take it off one (null). */
function lpRtSetEntryInvoice(int $entryId, ?int $invoiceId): void {
    lpRtEnsureTables();
    getDB()->prepare("UPDATE lp_rt_entries SET invoice_id=? WHERE id=?")
           ->execute([$invoiceId, $entryId]);
}

function lpRtDeleteEntry(int $id): void {
    lpRtEnsureTables();
    getDB()->prepare("DELETE FROM lp_rt_entries WHERE id=?")->execute([$id]);
}

// ── Totals ───────────────────────────────────────────────────────────────────

/**
 * The numbers the page and the BCTF form both need.
 *
 * 'claimable' and 'logged' are the same figure now. A day in this log is a
 * day being claimed — deciding that twice was work with nothing resting on
 * it — so the key is kept for the callers and the two no longer differ.
 * Days marked not-claimed before the button went count like any other; the
 * columns are still on the table, so the old decisions are not lost.
 */
function lpRtTotals(int $year): array {
    $entries = lpRtEntries($year);
    $out = ['logged' => 0.0, 'claimable' => 0.0, 'invoiced' => 0.0,
            'unbilled' => 0.0, 'cost' => 0.0, 'cost_missing' => 0,
            'entries' => count($entries)];

    foreach ($entries as $e) {
        $d = (float)$e['days'];
        $out['logged'] += $d;
        $out['claimable'] += $d;
        if ($e['invoice_id']) $out['invoiced'] += $d;
        else                  $out['unbilled'] += $d;
    }

    // Money is counted from the invoices themselves, not from the days hanging
    // off them. An invoice entered before its days are ticked — the normal
    // order, since the bill arrives first — has no entries at all, and walking
    // the entries would report $0.00 and "all invoices costed" while a real
    // invoice sat there uncounted.
    $rows = getDB()->prepare("SELECT total_cost FROM lp_rt_invoices WHERE year=?");
    $rows->execute([$year]);
    foreach ($rows->fetchAll() as $r) {
        if ($r['total_cost'] === null) $out['cost_missing']++;
        else                           $out['cost'] += (float)$r['total_cost'];
    }
    return $out;
}

// ── Invoices ─────────────────────────────────────────────────────────────────

/**
 * Invoices with the figures the BCTF table needs, worked out from the entries
 * attached to each one: the dates released, the members, and the day total.
 *
 * This is the whole point of the tool. The reimbursement form wants one row
 * per invoice — "Jan 14, Jan 19 | Tanya Davidson, Amanda FB, Kyle Tennant | 3 |
 * $1,362.25" — and that row is built here rather than counted by hand.
 *
 * Every day attached to an invoice counts towards it. Days used to be
 * markable not-claimed and were left out here; that button is gone, and a
 * day in the log is a day being claimed.
 */
function lpRtInvoices(int $year): array {
    lpRtEnsureTables();
    $s = getDB()->prepare("SELECT * FROM lp_rt_invoices WHERE year=? ORDER BY invoice_date, id");
    $s->execute([$year]);
    $invoices = $s->fetchAll();
    if (!$invoices) return [];

    $byInvoice = [];
    foreach (lpRtEntries($year) as $e) {
        if ($e['invoice_id']) $byInvoice[(int)$e['invoice_id']][] = $e;
    }

    foreach ($invoices as &$inv) {
        $rows  = $byInvoice[(int)$inv['id']] ?? [];
        $days  = 0.0;
        $dates = [];
        $names = [];
        $dCost = 0.0; $allCosted = (bool)$rows;
        foreach ($rows as $r) {
            $days += (float)$r['days'];
            if (($r['cost'] ?? null) === null) $allCosted = false; else $dCost += (float)$r['cost'];
            $d = date('M j', strtotime($r['release_date']));
            if (!in_array($d, $dates, true))                 $dates[] = $d;
            if (!in_array($r['member_name'], $names, true))  $names[] = $r['member_name'];
        }
        $inv['entries']     = $rows;
        $inv['days']        = $days;
        $inv['dates_text']  = implode(', ', $dates);
        $inv['names_text']  = implode(', ', $names);
        /* What its days add up to, when every one has a cost, and whether
         * that disagrees with the invoice's own cost. Shown, never fixed:
         * the gap is a typing slip or an adjustment, and only the invoice
         * itself says which. */
        $inv['days_cost']     = $allCosted ? round($dCost, 2) : null;
        $inv['cost_mismatch'] = $allCosted && $inv['total_cost'] !== null
                                && (int)round((float)$inv['total_cost'] * 100) !== (int)round($dCost * 100);
    }
    unset($inv);
    return $invoices;
}

function lpRtInvoice(int $id): ?array {
    lpRtEnsureTables();
    $s = getDB()->prepare("SELECT * FROM lp_rt_invoices WHERE id=?");
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

function lpRtAddInvoice(int $year, string $number, string $date, $cost,
                        string $notes, string $by): int {
    lpRtEnsureTables();
    getDB()->prepare(
        "INSERT INTO lp_rt_invoices (year, invoice_number, invoice_date, total_cost, notes, created_by)
         VALUES (?,?,?,?,?,?)"
    )->execute([$year, mb_substr(trim($number), 0, 100),
                $date !== '' ? $date : null,
                ($cost === '' || $cost === null) ? null : (float)$cost,
                $notes, $by]);
    return (int)getDB()->lastInsertId();
}

function lpRtUpdateInvoice(int $id, string $number, string $date, $cost, string $notes): void {
    lpRtEnsureTables();
    getDB()->prepare(
        "UPDATE lp_rt_invoices SET invoice_number=?, invoice_date=?, total_cost=?, notes=? WHERE id=?"
    )->execute([mb_substr(trim($number), 0, 100),
                $date !== '' ? $date : null,
                ($cost === '' || $cost === null) ? null : (float)$cost,
                $notes, $id]);
}

function lpRtSetInvoiceFile(int $id, string $path, string $origName): void {
    lpRtEnsureTables();
    getDB()->prepare("UPDATE lp_rt_invoices SET file_path=?, original_name=? WHERE id=?")
           ->execute([$path, mb_substr($origName, 0, 255), $id]);
}

/** Whether any invoice still points at this stored file. */
function lpRtFileInUse(string $path): bool {
    $s = getDB()->prepare("SELECT COUNT(*) FROM lp_rt_invoices WHERE file_path=?");
    $s->execute([$path]);
    return (int)$s->fetchColumn() > 0;
}

/**
 * Deleting an invoice releases its days rather than deleting them: the release
 * happened whether or not the paperwork was right, and losing the log because
 * an invoice was entered twice would be the worse failure.
 */
function lpRtDeleteInvoice(int $id): void {
    lpRtEnsureTables();
    $inv = lpRtInvoice($id);
    getDB()->prepare("UPDATE lp_rt_entries SET invoice_id=NULL WHERE invoice_id=?")->execute([$id]);
    getDB()->prepare("DELETE FROM lp_rt_invoices WHERE id=?")->execute([$id]);
    // One district file can carry several invoices: kept while any uses it.
    if ($inv && $inv['file_path'] !== '' && !lpRtFileInUse((string)$inv['file_path'])) {
        $f = LP_RT_DIR . basename($inv['file_path']);
        if (is_file($f)) @unlink($f);
    }
}

/**
 * Set exactly which of the year's entries this invoice covers.
 *
 * Scoped to the year and driven by a full list rather than one id at a time,
 * so unticking is as real as ticking — otherwise a day moved off an invoice
 * would stay attached and be claimed twice.
 */
function lpRtAttachEntries(int $invoiceId, int $year, array $entryIds): int {
    lpRtEnsureTables();
    $db = getDB();
    $db->prepare("UPDATE lp_rt_entries SET invoice_id=NULL WHERE invoice_id=? AND year=?")
       ->execute([$invoiceId, $year]);
    $ids = array_values(array_unique(array_filter(array_map('intval', $entryIds))));
    if (!$ids) return 0;
    $in = implode(',', array_fill(0, count($ids), '?'));
    // Two guards in the WHERE. The year stops an id from another year being
    // attached here. The invoice_id test stops a form left open on an old page
    // from quietly moving a day off whichever invoice now holds it — that would
    // shrink another invoice's BCTF row with nothing said.
    $q = $db->prepare(
        "UPDATE lp_rt_entries SET invoice_id=?
          WHERE year=? AND id IN ($in) AND (invoice_id IS NULL OR invoice_id=?)"
    );
    $q->execute(array_merge([$invoiceId, $year], $ids, [$invoiceId]));
    return $q->rowCount();
}
