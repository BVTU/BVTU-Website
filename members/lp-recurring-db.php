<?php
/**
 * lp-recurring-db.php — the President's recurring charges (Mailchimp, Rogers,
 * ChatGPT…) and the months in which one has not come through on a voucher.
 *
 * A charge is seen in a month when an expense line dated that month, on any
 * LP voucher that was not rejected, mentions one of its words — in the line's
 * description or the voucher's name. Drafts count: the charge is in hand.
 * Nothing links a line to a subscription; the words are the whole match, and
 * Skip settles the months they cannot.
 *
 * Months are 'YYYY-MM' strings throughout, so they compare as strings.
 *
 * Only the President is alerted: on the dashboard, and by one email at the
 * end of the month (lpRecScheduleCheck).
 */
require_once __DIR__ . '/lp-db.php';

/** How far back a missed month is still raised. */
const LPREC_LOOKBACK_MONTHS = 12;
/** The banner starts showing the current month from this day on. */
const LPREC_BANNER_FROM_DAY = 25;
/** The email goes in the last this-many days of the month. */
const LPREC_EMAIL_LAST_DAYS = 3;

function lpRecEnsureTables(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = getDB();
    $db->exec("CREATE TABLE IF NOT EXISTS lp_recurring (
        id              INT AUTO_INCREMENT PRIMARY KEY,
        name            VARCHAR(120)  NOT NULL,
        match_terms     VARCHAR(255)  NOT NULL DEFAULT '',
        cadence         VARCHAR(10)   NOT NULL DEFAULT 'monthly',
        bill_month      TINYINT       NULL,
        typical_amount  DECIMAL(10,2) NULL,
        start_month     CHAR(7)       NOT NULL,
        end_month       CHAR(7)       NULL,
        created_at      DATETIME      DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS lp_recurring_skips (
        recurring_id  INT          NOT NULL,
        period        CHAR(7)      NOT NULL,
        skipped_by    VARCHAR(255),
        skipped_at    DATETIME     DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (recurring_id, period)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS lp_recurring_dismissed (
        term          VARCHAR(80)  NOT NULL PRIMARY KEY,
        dismissed_by  VARCHAR(255),
        dismissed_at  DATETIME     DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS lp_recurring_state (
        k           VARCHAR(40)  NOT NULL PRIMARY KEY,
        v           VARCHAR(40)  NOT NULL DEFAULT '',
        updated_at  DATETIME     NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Who may see and change the list, and who is alerted. */
function lpRecCanManage(string $email): bool {
    return expIsPresident($email);
}

// ── Months ──────────────────────────────────────────────────────────────────

function lpRecMonth(?int $ts = null): string {
    return date('Y-m', $ts ?? time());
}

function lpRecIsMonth(string $ym): bool {
    return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym);
}

function lpRecAddMonths(string $ym, int $n): string {
    [$y, $m] = array_map('intval', explode('-', $ym));
    $i = $y * 12 + ($m - 1) + $n;
    return sprintf('%04d-%02d', intdiv($i, 12), $i % 12 + 1);
}

function lpRecMonthLabel(string $ym, bool $short = false): string {
    $ts = strtotime($ym . '-01');
    return $ts ? date($short ? 'M Y' : 'F Y', $ts) : $ym;
}

/**
 * The last month that counts as due on this date: the current month from the
 * given day of the month on, the month before until then.
 */
function lpRecThrough(int $fromDay, ?int $now = null): string {
    $now = $now ?? time();
    return (int)date('j', $now) >= $fromDay ? lpRecMonth($now) : lpRecAddMonths(lpRecMonth($now), -1);
}

/** The months a recurring expense is expected to bill in, from $from to $through. */
function lpRecMonthsDue(array $r, string $from, string $through): array {
    $start = max($from, (string)$r['start_month']);
    $end   = $r['end_month'] ? min($through, (string)$r['end_month']) : $through;
    $out   = [];
    for ($ym = $start; $ym <= $end; $ym = lpRecAddMonths($ym, 1)) {
        if (($r['cadence'] ?? 'monthly') === 'yearly'
            && (int)substr($ym, 5, 2) !== (int)($r['bill_month'] ?? 0)) continue;
        $out[] = $ym;
    }
    return $out;
}

// ── Matching ────────────────────────────────────────────────────────────────

/** The words a recurring expense is matched on, lowercased; its name when none. */
function lpRecTerms(array $r): array {
    $terms = [];
    foreach (explode(',', (string)($r['match_terms'] ?? '')) as $t) {
        $t = mb_strtolower(trim($t));
        if ($t !== '') $terms[] = $t;
    }
    if (!$terms) {
        $n = mb_strtolower(trim((string)($r['name'] ?? '')));
        if ($n !== '') $terms[] = $n;
    }
    return $terms;
}

/**
 * Text folded for matching the way scan_vendor is stored (lpDupeNormVendor):
 * lowercase, anything but a-z and 0-9 a single space. Both sides are folded,
 * so "AppleCare+" finds "applecare" and "Otter.ai" finds "otter ai".
 */
function lpRecFold(string $text): string {
    return trim((string)preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($text)));
}

function lpRecTextMatches(string $text, array $terms): bool {
    $plain  = mb_strtolower($text);
    $folded = lpRecFold($text);
    foreach ($terms as $t) {
        // As typed first, so a word the fold would empty (東京通信) still matches.
        $t = mb_strtolower(trim((string)$t));
        if ($t !== '' && mb_strpos($plain, $t) !== false) return true;
        $f = lpRecFold($t);
        if ($f !== '' && strpos($folded, $f) !== false) return true;
    }
    return false;
}

/**
 * For each subscription, the months in [$from, $through] it was seen in:
 * [recurring_id => ['YYYY-MM' => true]].
 *
 * The lines are read once and matched here rather than in SQL: a year of the
 * President's expense lines is small, and LIKE would need every term escaped.
 */
function lpRecSeen(array $recs, string $from, string $through): array {
    $seen = [];
    foreach ($recs as $r) $seen[(int)$r['id']] = [];
    if (!$recs) return $seen;
    $terms = [];
    foreach ($recs as $r) $terms[(int)$r['id']] = lpRecTerms($r);
    foreach (_lpRecLines($from, $through) as $row) {
        $ym   = substr((string)$row['d'], 0, 7);
        $text = (string)$row['description'] . ' ' . (string)$row['vname'] . ' ' . (string)$row['vendor'];
        foreach ($terms as $id => $t) {
            if (lpRecTextMatches($text, $t)) $seen[$id][$ym] = true;
        }
    }
    return $seen;
}

/**
 * Expense lines dated $from to $through on vouchers not rejected: d (the
 * expense date, else the day the voucher was made), description, vname (the
 * voucher's name), vendor (who the receipt reader saw on the receipt, '' when
 * it read none) and amount.
 */
function _lpRecLines(string $from, string $through): array {
    $sql = "SELECT COALESCE(e.expense_date, DATE(v.created_at)) AS d, e.description, v.name AS vname,
                   %s AS vendor,
                   COALESCE(e.travel_amt,0) + COALESCE(e.meals,0) + COALESCE(e.gifts,0)
                 + COALESCE(e.misc,0) + COALESCE(e.office,0) + COALESCE(e.phone,0) AS amount
            FROM lp_expenses e
            JOIN lp_vouchers v ON v.id = e.voucher_id
            WHERE v.status <> 'rejected'
              AND COALESCE(e.expense_date, DATE(v.created_at)) >= ?
              AND COALESCE(e.expense_date, DATE(v.created_at)) <  ?";
    $args = [$from . '-01', lpRecAddMonths($through, 1) . '-01'];
    try {
        $s = getDB()->prepare(sprintf($sql, "COALESCE(e.scan_vendor, '')"));
        $s->execute($args);
    } catch (PDOException $e) {
        // scan_vendor arrives with the duplicate-receipt check; without it,
        // match on the words alone rather than not at all.
        $s = getDB()->prepare(sprintf($sql, "''"));
        $s->execute($args);
    }
    return $s->fetchAll();
}

// ── Suggestions ─────────────────────────────────────────────────────────────

/** A suggestion needs a word seen in at least this many different months. */
const LPREC_SUGGEST_MIN_MONTHS = 3;

/**
 * Words that start a description without naming who was paid: months,
 * filler, and the expenses that recur without being a subscription.
 */
const LPREC_SUGGEST_IGNORE = [
    'the', 'and', 'for', 'from', 'with', 'monthly', 'month', 'annual', 'yearly', 'bill', 'invoice',
    'payment', 'subscription', 'bvtu', 'union', 'local', 'reimbursement', 'expense', 'expenses',
    'january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september',
    'october', 'november', 'december', 'jan', 'feb', 'mar', 'apr', 'jun', 'jul', 'aug', 'sep',
    'sept', 'oct', 'nov', 'dec',
    'mileage', 'travel', 'parking', 'gas', 'fuel', 'meal', 'meals', 'lunch', 'dinner',
    'breakfast', 'coffee', 'snacks', 'food', 'catering', 'hotel', 'taxi', 'ferry', 'flight',
];

/**
 * The word a description is grouped under: its first word that could name
 * who was paid. Original casing kept for showing; compared lowercased.
 * Returns ['key' => lowercase, 'shown' => as typed] or null.
 */
function lpRecSuggestKey(string $description): ?array {
    if (!preg_match_all('/[\p{L}][\p{L}\p{N}+.&\']*/u', $description, $m)) return null;
    foreach ($m[0] as $w) {
        $w = rtrim($w, ".'");
        $k = mb_strtolower($w);
        if (mb_strlen($k) < 3 || in_array($k, LPREC_SUGGEST_IGNORE, true)) continue;
        return ['key' => $k, 'shown' => $w];
    }
    return null;
}

/**
 * Charges that look recurring and are not on the list yet: a word that starts
 * expense lines in LPREC_SUGGEST_MIN_MONTHS or more different months of the
 * past year, none of whose lines an existing recurring expense already
 * matches, and not dismissed. Most months first.
 *
 * Each: key, name, example (the commonest description), months (sorted
 * 'YYYY-MM' list), amount (the median line).
 */
function lpRecSuggestions(?array $recs = null): array {
    $through = lpRecMonth();
    $from    = lpRecAddMonths($through, -(LPREC_LOOKBACK_MONTHS - 1));
    $recs    = $recs ?? lpRecAll();
    $terms   = array_map('lpRecTerms', $recs);
    $gone    = lpRecDismissed();

    $groups = [];
    foreach (_lpRecLines($from, $through) as $row) {
        $desc = trim((string)$row['description']);
        $k = lpRecSuggestKey($desc);
        if (!$k || isset($gone[$k['key']])) continue;
        $g = &$groups[$k['key']];
        $g['months'][substr((string)$row['d'], 0, 7)] = true;
        $g['amounts'][] = (float)$row['amount'];
        $g['shown'][$k['shown']] = ($g['shown'][$k['shown']] ?? 0) + 1;
        $g['descs'][$desc] = ($g['descs'][$desc] ?? 0) + 1;
        // Already on the list: any one line matching is enough to say so.
        if (empty($g['listed'])) {
            foreach ($terms as $t) {
                if (lpRecTextMatches($desc . ' ' . (string)$row['vname'] . ' ' . (string)$row['vendor'], $t)) { $g['listed'] = true; break; }
            }
        }
        unset($g);
    }

    $out = [];
    foreach ($groups as $key => $g) {
        if (!empty($g['listed']) || count($g['months']) < LPREC_SUGGEST_MIN_MONTHS) continue;
        arsort($g['shown']);
        arsort($g['descs']);
        $amounts = $g['amounts'];
        sort($amounts);
        $n   = count($amounts);
        $mid = intdiv($n, 2);
        $median = $n % 2 ? $amounts[$mid] : ($amounts[$mid - 1] + $amounts[$mid]) / 2;
        $months = array_keys($g['months']);
        sort($months);
        $out[] = [
            'key'     => (string)$key,
            'name'    => (string)array_key_first($g['shown']),
            'example' => (string)array_key_first($g['descs']),
            'months'  => $months,
            'amount'  => round($median, 2),
        ];
    }
    usort($out, fn($a, $b) => count($b['months']) <=> count($a['months']) ?: strcmp($a['key'], $b['key']));
    return $out;
}

/**
 * Add a suggestion as it stands: its name, its word, its median amount, and
 * checked from the first month it was seen. Returns the new id.
 */
function lpRecAddSuggestion(string $key): int {
    foreach (lpRecSuggestions() as $sg) {
        if ($sg['key'] !== $key) continue;
        return lpRecSave(null, [
            'name'           => $sg['name'],
            'match_terms'    => $sg['key'],
            'cadence'        => 'monthly',
            'typical_amount' => $sg['amount'] > 0 ? (string)$sg['amount'] : '',
            'start_month'    => $sg['months'][0],
        ]);
    }
    throw new RuntimeException('That suggestion is no longer there.');
}

/** Dismissed suggestion words: [key => true]. */
function lpRecDismissed(): array {
    $out = [];
    foreach (getDB()->query("SELECT term FROM lp_recurring_dismissed")->fetchAll() as $r) {
        $out[(string)$r['term']] = true;
    }
    return $out;
}

function lpRecDismiss(string $key, string $by): void {
    $key = mb_strtolower(trim($key));
    if ($key === '' || mb_strlen($key) > 80) throw new RuntimeException('That suggestion could not be read.');
    $db = getDB();
    $s  = $db->prepare("SELECT COUNT(*) FROM lp_recurring_dismissed WHERE term=?");
    $s->execute([$key]);
    if ((int)$s->fetchColumn() > 0) return;
    try {
        $db->prepare("INSERT INTO lp_recurring_dismissed (term, dismissed_by) VALUES (?,?)")->execute([$key, $by]);
    } catch (PDOException $e) {
        // Dismissed by a second click meanwhile.
    }
}

// ── The list ────────────────────────────────────────────────────────────────

function lpRecAll(): array {
    return getDB()->query(
        "SELECT * FROM lp_recurring ORDER BY (end_month IS NOT NULL), name"
    )->fetchAll();
}

function lpRecGet(int $id): ?array {
    $s = getDB()->prepare("SELECT * FROM lp_recurring WHERE id=?");
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

/** Cancelled ones included; whether a month is due is lpRecMonthsDue's call. */
function lpRecSkips(): array {
    $out = [];
    foreach (getDB()->query("SELECT recurring_id, period FROM lp_recurring_skips")->fetchAll() as $s) {
        $out[(int)$s['recurring_id']][(string)$s['period']] = true;
    }
    return $out;
}

/**
 * Add ($id null) or change a subscription. Returns its id.
 * Throws RuntimeException with a message fit to show.
 */
function lpRecSave(?int $id, array $in): int {
    $name    = trim((string)($in['name'] ?? ''));
    $terms   = trim((string)($in['match_terms'] ?? ''));
    $cadence = ($in['cadence'] ?? '') === 'yearly' ? 'yearly' : 'monthly';
    $billMon = (int)($in['bill_month'] ?? 0);
    $amtRaw  = trim(str_replace(['$', ','], '', (string)($in['typical_amount'] ?? '')));
    $start   = trim((string)($in['start_month'] ?? ''));

    if ($name === '')                 throw new RuntimeException('Give it a name.');
    if (mb_strlen($name) > 120)       throw new RuntimeException('That name is too long.');
    if (mb_strlen($terms) > 255)      throw new RuntimeException('Too many words to look for.');
    if (!lpRecIsMonth($start))        throw new RuntimeException('Pick the first month to check.');
    if ($cadence === 'yearly' && ($billMon < 1 || $billMon > 12)) {
        throw new RuntimeException('Pick the month it bills in.');
    }
    if ($amtRaw !== '' && (!is_numeric($amtRaw) || (float)$amtRaw < 0)) {
        throw new RuntimeException('The amount should be a number.');
    }
    $amount  = $amtRaw === '' ? null : round((float)$amtRaw, 2);
    $billMon = $cadence === 'yearly' ? $billMon : null;
    // Tidy the words: one comma between, no blanks.
    $terms = implode(', ', array_filter(array_map('trim', explode(',', $terms)), 'strlen'));

    $db = getDB();
    if ($id === null) {
        $db->prepare(
            "INSERT INTO lp_recurring (name, match_terms, cadence, bill_month, typical_amount, start_month)
             VALUES (?,?,?,?,?,?)"
        )->execute([$name, $terms, $cadence, $billMon, $amount, $start]);
        return (int)$db->lastInsertId();
    }
    $cur = lpRecGet($id);
    if (!$cur) throw new RuntimeException('That recurring expense no longer exists.');
    if ($cur['end_month'] && $start > $cur['end_month']) {
        throw new RuntimeException('The first month is after it was cancelled.');
    }
    $db->prepare(
        "UPDATE lp_recurring SET name=?, match_terms=?, cadence=?, bill_month=?, typical_amount=?, start_month=?
         WHERE id=?"
    )->execute([$name, $terms, $cadence, $billMon, $amount, $start, $id]);
    return $id;
}

/**
 * Cancel from this month on: this month is still checked, the next is not.
 * The row and its skips stay, so past months read as they did.
 */
function lpRecCancel(int $id): void {
    $r = lpRecGet($id);
    if (!$r) throw new RuntimeException('That recurring expense no longer exists.');
    if ($r['end_month']) return;
    // A subscription added for a later month and cancelled before it began ends
    // where it starts, never before: end before start would read as a gap.
    $end = max(lpRecMonth(), (string)$r['start_month']);
    getDB()->prepare("UPDATE lp_recurring SET end_month=? WHERE id=?")->execute([$end, $id]);
}

/**
 * Start checking again, from this month. The months it was cancelled for
 * were not missed, so they are skipped; months before the cancellation keep
 * whatever they had, an unsubmitted charge included.
 */
function lpRecRestart(int $id, string $by = ''): void {
    $r = lpRecGet($id);
    if (!$r) throw new RuntimeException('That recurring expense no longer exists.');
    if (!$r['end_month']) return;
    $now = lpRecMonth();
    // Only the gap months still inside the window can ever be raised.
    $gapFrom = max(lpRecAddMonths((string)$r['end_month'], 1),
                   lpRecAddMonths($now, -LPREC_LOOKBACK_MONTHS));
    $gap = array_merge($r, ['start_month' => $gapFrom, 'end_month' => null]);
    foreach (lpRecMonthsDue($gap, $gapFrom, lpRecAddMonths($now, -1)) as $ym) {
        lpRecSkip($id, $ym, $by);
    }
    getDB()->prepare("UPDATE lp_recurring SET end_month=NULL WHERE id=?")->execute([$id]);
}

function lpRecSkip(int $id, string $period, string $by): void {
    if (!lpRecIsMonth($period)) throw new RuntimeException('That month could not be read.');
    if (!lpRecGet($id))         throw new RuntimeException('That recurring expense no longer exists.');
    $db = getDB();
    $s  = $db->prepare("SELECT COUNT(*) FROM lp_recurring_skips WHERE recurring_id=? AND period=?");
    $s->execute([$id, $period]);
    if ((int)$s->fetchColumn() > 0) return;
    try {
        $db->prepare("INSERT INTO lp_recurring_skips (recurring_id, period, skipped_by) VALUES (?,?,?)")
           ->execute([$id, $period, $by]);
    } catch (PDOException $e) {
        // A second click got there first: the month is skipped either way.
    }
}

function lpRecUnskip(int $id, string $period): void {
    getDB()->prepare("DELETE FROM lp_recurring_skips WHERE recurring_id=? AND period=?")
           ->execute([$id, $period]);
}

// ── What is missing ─────────────────────────────────────────────────────────

/**
 * Subscriptions with months not yet seen or skipped, up to $through:
 * [['rec' => row, 'months' => ['YYYY-MM', …]], …], oldest month first.
 *
 * $recs/$seen/$skips may be passed when the caller already has them.
 */
function lpRecMissing(string $through, ?array $recs = null, ?array $seen = null, ?array $skips = null): array {
    $from  = lpRecAddMonths($through, -(LPREC_LOOKBACK_MONTHS - 1));
    $recs  = $recs  ?? lpRecAll();
    $seen  = $seen  ?? lpRecSeen($recs, $from, $through);
    $skips = $skips ?? lpRecSkips();
    $out   = [];
    foreach ($recs as $r) {
        $id = (int)$r['id'];
        $months = [];
        foreach (lpRecMonthsDue($r, $from, $through) as $ym) {
            if (empty($seen[$id][$ym]) && empty($skips[$id][$ym])) $months[] = $ym;
        }
        if ($months) $out[] = ['rec' => $r, 'months' => $months];
    }
    return $out;
}

// ── The end-of-month email ──────────────────────────────────────────────────

/** Which environment's email this is: the test site may share the live database. */
function _lpRecStateKey(string $what): string {
    $test = function_exists('siteIsTest') && siteIsTest();
    return $what . '_' . ($test ? 'test' : 'live');
}

function _lpRecStateGet(string $k): string {
    $s = getDB()->prepare("SELECT v FROM lp_recurring_state WHERE k=?");
    $s->execute([$k]);
    $v = $s->fetchColumn();
    return $v === false ? '' : (string)$v;
}

/**
 * Move a state value from $old to $new, only if nobody else has. Two page
 * loads at once both find the email due; only the one whose update lands
 * sends it.
 */
function _lpRecStateSwap(string $k, string $old, string $new): bool {
    $db = getDB();
    $s  = $db->prepare("UPDATE lp_recurring_state SET v=?, updated_at=NOW() WHERE k=? AND v=?");
    $s->execute([$new, $k, $old]);
    if ($s->rowCount() > 0) return true;
    if ($old !== '') return false;
    try {
        $db->prepare("INSERT INTO lp_recurring_state (k, v, updated_at) VALUES (?,?,NOW())")
           ->execute([$k, $new]);
        return true;
    } catch (PDOException $e) {
        return false;   // the row appeared meanwhile: somebody else has it
    }
}

/**
 * The month whose end-of-month email is due now: this month in its last few
 * days, otherwise last month (caught up on the first visit after it ended).
 */
function lpRecEmailMonth(?int $now = null): string {
    $now  = $now ?? time();
    $left = (int)date('t', $now) - (int)date('j', $now);
    return $left < LPREC_EMAIL_LAST_DAYS ? lpRecMonth($now) : lpRecAddMonths(lpRecMonth($now), -1);
}

/**
 * Send the end-of-month email if it is due and has not gone. At most one
 * attempt an hour, so a mail server that is down is not hit on every page.
 */
function lpRecMonthlyCheck(): void {
    lpRecEnsureTables();
    $month = lpRecEmailMonth();
    $kSent = _lpRecStateKey('emailed');
    $sent  = _lpRecStateGet($kSent);
    if ($sent !== '' && $sent >= $month) return;

    $kTry  = _lpRecStateKey('attempt');
    $tried = _lpRecStateGet($kTry);
    if ($tried !== '' && (int)$tried > time() - 3600) return;
    if (!_lpRecStateSwap($kTry, $tried, (string)time())) return;
    if (!_lpRecStateSwap($kSent, $sent, $month)) return;

    $ok = false;
    try {
        $missing = lpRecMissing($month);
        if (!$missing) return;   // nothing to say, and the month is done
        $ok = lpRecSendEmail($missing, $month);
    } catch (Throwable $e) {
        error_log('lpRecMonthlyCheck: ' . $e->getMessage());
    }
    if (!$ok) {
        // Not delivered: give the month back, to try again in an hour.
        _lpRecStateSwap($kSent, $month, $sent);
        error_log('lpRecMonthlyCheck: email for ' . $month . ' not sent; will retry');
    }
}

function lpRecSendEmail(array $missing, string $month): bool {
    // Both role tables; the configured admin address only when neither names anyone.
    $to = lpGetPresidentEmails();
    if (!$to && function_exists('expGetSigner1Emails')) $to = expGetSigner1Emails();
    if (!$to) return false;
    $siteUrl = defined('SITE_URL') ? SITE_URL : 'https://bvtu.ca';
    $rows = '';
    foreach ($missing as $m) {
        $r = $m['rec'];
        $months = implode(', ', array_map(fn($ym) => lpRecMonthLabel($ym, true), $m['months']));
        $amt = $r['typical_amount'] !== null ? ' &middot; about $' . number_format((float)$r['typical_amount'], 2) : '';
        $rows .= '<div class="row"><span class="lbl">' . htmlspecialchars($r['name']) . '</span>'
               . '<span class="val">' . htmlspecialchars($months) . $amt . '</span></div>';
    }
    $body = '<p>These have not come through on a voucher yet:</p>'
          . '<div class="detail-box">' . $rows . '</div>'
          . '<p><a class="btn" href="' . $siteUrl . '/members/lp-dashboard.php">Open Expenses &amp; Grants</a></p>';
    $subject = 'Not on a voucher yet: '
             . implode(', ', array_map(fn($m) => $m['rec']['name'], $missing));
    if (mb_strlen($subject) > 120) $subject = mb_substr($subject, 0, 117) . '…';
    $html = _lpWrap('Recurring expenses — ' . lpRecMonthLabel($month), $body);

    require_once __DIR__ . '/smtp.php';
    $ok = true;
    foreach ($to as $addr) {
        if (!siteMail($addr, $subject, $html, true)) $ok = false;
    }
    return $ok;
}

/** Run the monthly check after the page has gone to the browser. */
function lpRecScheduleCheck(): void {
    static $scheduled = false;
    if ($scheduled) return;
    $scheduled = true;
    register_shutdown_function(function () {
        try {
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            ignore_user_abort(true);
            if (function_exists('litespeed_finish_request'))   litespeed_finish_request();
            elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            @set_time_limit(60);
            lpRecMonthlyCheck();
        } catch (\Throwable $e) {
            error_log('lpRecScheduleCheck: ' . $e->getMessage());
        }
    });
}
