<?php
/**
 * collab-invoice-read.php — reading a district release invoice against the
 * collaboration grants.
 *
 * The district bills release time in one invoice that mixes grant teachers
 * with everyone else released that month (Pro-D, the President, committee
 * work). Each absence on the attached sheet names the teacher released
 * ("Absent Employee"), the date, and a subtotal of the TTOC's pay and
 * benefits. This reads those, then matches each against the people and dates
 * on this year's approved grants.
 *
 * Two halves, deliberately apart:
 *   cgReadInvoiceFile()  — Claude reads the scan. It extracts; it decides nothing.
 *   cgMatchInvoice()     — plain PHP decides what matches and says why, so a
 *                          match can always be explained and checked.
 *
 * Nothing is kept: the file is deleted by the caller as soon as it has been
 * read (Cody keeps the original), and only the lines someone confirms are
 * written, as invoice lines on the grant. Lines that match no grant are shown
 * once and forgotten.
 */
require_once __DIR__ . '/collab-grant-db.php';
require_once __DIR__ . '/claude.php';

/** What the reader is asked to return. Every field required, so a missing one
 *  is a schema failure rather than a silent gap. */
function cgInvoiceSchema(): array {
    return [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['invoices'],
        'properties' => [
            'invoices' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['invoice_number', 'invoice_date', 'description', 'total', 'absences', 'adjustments'],
                    'properties' => [
                        'invoice_number' => ['type' => 'string'],
                        'invoice_date'   => ['type' => 'string'],
                        'description'    => ['type' => 'string'],
                        'total'          => ['type' => 'number'],
                        'absences' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => ['date', 'dates', 'absent_employee', 'employee', 'hours', 'pay_units', 'cost'],
                                'properties' => [
                                    'date'            => ['type' => 'string'],
                                    'dates'           => ['type' => 'array', 'items' => ['type' => 'string']],
                                    'pay_units'       => ['type' => 'array', 'items' => ['type' => 'number']],
                                    'absent_employee' => ['type' => 'string'],
                                    'employee'        => ['type' => 'string'],
                                    'hours'           => ['type' => 'number'],
                                    'cost'            => ['type' => 'number'],
                                ],
                            ],
                        ],
                        'adjustments' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => ['label', 'amount'],
                                'properties' => [
                                    'label'  => ['type' => 'string'],
                                    'amount' => ['type' => 'number'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];
}

/**
 * Read an invoice file (PDF or image). Returns ['invoices' => [...]] or
 * ['error' => string]. The caller owns the file and deletes it.
 */
function cgReadInvoiceFile(string $path, string $mime): array {
    if (!defined('CLAUDE_API_KEY')) return ['error' => 'The Claude API key is not set up on this server.'];
    $data = @file_get_contents($path);
    if ($data === false || $data === '') return ['error' => 'The file could not be read.'];

    $source = ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($data)];
    $block  = $mime === 'application/pdf' ? ['type' => 'document', 'source' => $source]
                                          : ['type' => 'image', 'source' => $source];

    $prompt = <<<PROMPT
This is a School District #54 invoice (or several) to the Bulkley Valley Teachers' Union for release time. A file can hold more than one invoice: each has a cover page with an invoice number, date, description and total, usually followed by an attached sheet.

For each invoice, return its number, its date as YYYY-MM-DD, its description and its total.

Then list every absence on its attached sheet. An absence starts with a Date and an "Absent Employee" — the teacher who was released — followed by several pay and benefit lines for the substitute (the "Employee Name" column), and ends with a subtotal for that absence. For each absence give:
- date: the absence date, as YYYY-MM-DD
- absent_employee: the Absent Employee's name exactly as printed, first name then last (not the substitute's name). If it is printed as N/A or left blank, give "N/A".
- employee: the substitute's name from the Employee Name column, first name then last
- hours: the Hours on its PAY 01 line, or 0 if there is none
- cost: the absence's subtotal (pay plus benefits), as a number
- dates: every date in the absence's Date column, in order, as YYYY-MM-DD. Usually just one. Sometimes several dates are stacked at the top of one absence (the Absent Employee printed beside only the first) and share its one subtotal: list them all, and give the first as date.
- pay_units: the quantity printed on each PAY 01 line of the absence, in order — normally one PAY 01 line per date

An invoice whose sheet has no Absent Employee column (for example a single person's own salary) has no absences: return an empty list for it.

List any invoice-level adjustments below the subtotal (for example "Less 50% for Pro-D Chair") with the amount as a positive number. Do not apply them to any absence.

The scan may have small OCR-style flaws (a missing space, O for 0). Read through them, but never guess a name or amount you cannot see.
PROMPT;

    @set_time_limit(240);
    // Model, effort and refusal fallbacks are set for 'invoices' in claude.php.
    $res = claudeCall('invoices', [
        'max_tokens'    => 16000,
        'output_config' => [
            'effort' => 'low',   // transcription, not reasoning
            'format' => ['type' => 'json_schema', 'schema' => cgInvoiceSchema()],
        ],
        'messages' => [[
            'role'    => 'user',
            'content' => [$block, ['type' => 'text', 'text' => $prompt]],
        ]],
    ], ['timeout' => 200, 'version' => '2026-10-21']);

    if ($res['stop'] === 'refusal') {
        return ['error' => 'The reader declined this file. Enter the costs by hand.'];
    }
    if ($res['stop'] === 'max_tokens') {
        return ['error' => 'The invoice was too long to read in one go. Try uploading fewer pages.'];
    }
    if (!$res['ok']) {
        return ['error' => 'The invoice could not be read just now (' . ($res['http'] ?: 'no connection') . '). Try again, or enter the costs by hand.'];
    }
    $text = $res['text'];
    $out = json_decode($text, true);
    if (!is_array($out) || !isset($out['invoices']) || !is_array($out['invoices'])) {
        error_log('cgReadInvoiceFile: unreadable reply ' . substr($text, 0, 500));
        return ['error' => 'The reader\'s answer could not be understood. Enter the costs by hand.'];
    }
    return $out;
}

/**
 * An absence's cost by date. Usually one date and its subtotal. One absence
 * can list several dates over one subtotal — Andria Stafford on invoice 652,
 * Nov 19 and Nov 26 under $1,261.23, one PAY 01 day each — and is split by
 * those days: same TTOC, same rate, so that is what each date cost. Cents
 * left over go to the earliest, so the parts add up to the subtotal.
 *
 * Returns ['parts' => [Y-m-d => cost], 'dates' => [...], 'split' => bool,
 * 'unsplit' => bool], and on a split 'units' => [Y-m-d => PAY 01 days]. 'unsplit' means several dates whose days do not line
 * up with them: nothing is divided, and parts is empty.
 */
function cgAbsenceParts(array $ab): array {
    $iso = function ($d) { $t = strtotime((string)$d); return $t ? date('Y-m-d', $t) : ''; };
    $first = $iso($ab['date'] ?? '');
    $dates = array_values(array_unique(array_filter(array_map($iso, (array)($ab['dates'] ?? [])))));
    if ($first !== '' && !in_array($first, $dates, true)) array_unshift($dates, $first);
    $total = round((float)($ab['cost'] ?? 0), 2);
    if (count($dates) <= 1) {
        return ['parts' => $dates ? [$dates[0] => $total] : [], 'dates' => $dates, 'split' => false, 'unsplit' => false];
    }
    $units = array_map('floatval', (array)($ab['pay_units'] ?? []));
    if (count($units) !== count($dates) || min($units) <= 0) {
        return ['parts' => [], 'dates' => $dates, 'split' => false, 'unsplit' => true];
    }
    $sum = array_sum($units); $cents = (int)round($total * 100); $left = $cents; $parts = [];
    foreach ($dates as $i => $x) { $c = (int)floor($cents * $units[$i] / $sum); $parts[$x] = $c; $left -= $c; }
    foreach ($dates as $x) { if ($left <= 0) break; $parts[$x]++; $left--; }
    return ['parts' => array_map(fn($c) => $c / 100, $parts), 'dates' => $dates, 'split' => true, 'unsplit' => false,
            'units' => array_combine($dates, $units)];
}

/** "Nov 19 and Nov 26" */
function cgDatesPhrase(array $dates): string {
    return implode(' and ', array_map(fn($x) => date('M j', strtotime($x)), $dates));
}

/** Two spellings of one person: the same name, or at most two letters apart
 *  ("Megan"/"Meaghan"). Not a shared surname and initial — Jane and John
 *  Smith are two people. */
function cgSamePersonName(string $a, string $b): bool {
    $a = cgInvNameKey($a); $b = cgInvNameKey($b);
    if ($a === '' || $b === '') return false;
    return $a === $b || (min(strlen($a), strlen($b)) > 5 && levenshtein($a, $b) <= 2);
}

/** "Gail Tendall" and "GailTendall" are the same name; so are case and accents. */
function cgInvNameKey(string $n): string {
    return str_replace(' ', '', cgNameKey($n));
}

/**
 * How well a name on the invoice fits a name on a grant: 3 exact, 2 close
 * (same surname and first initial, or a typo or two apart), 1 surname only,
 * 0 not them. With a word saying which, for the screen.
 */
function cgInvNameScore(string $invoice, string $grant): array {
    $a = cgInvNameKey($invoice);
    $b = cgInvNameKey($grant);
    if ($a === '' || $b === '') return [0, ''];
    if ($a === $b) return [3, ''];
    $pa = preg_split('/\s+/', cgNameKey($invoice)) ?: [];
    $pb = preg_split('/\s+/', cgNameKey($grant)) ?: [];
    $lastA = end($pa) ?: ''; $lastB = end($pb) ?: '';
    $firstA = $pa[0] ?? ''; $firstB = $pb[0] ?? '';
    if ($lastA !== '' && $lastA === $lastB && $firstA !== '' && $firstB !== '' && $firstA[0] === $firstB[0]) {
        return [2, 'name spelled differently'];
    }
    if (strlen($a) > 5 && levenshtein($a, $b) <= 2) return [2, 'name spelled differently'];
    if ($lastA !== '' && $lastA === $lastB) return [1, 'same surname only'];
    return [0, ''];
}

// cgEnsureInvoiceImports() lives in collab-grant-db.php, so every page that
// edits a grant can keep these records in step, not only this one.

/** Saved absences of one grant: "personkey|invoice|Y-m-d" => true.
 *  $failed is set when they could not be read, which an empty list cannot say. */
function cgInvoiceImportsFor(int $appId, &$failed = null): array {
    $out = [];
    $failed = false;
    if (!cgEnsureInvoiceImports()) { $failed = true; return $out; }
    try {
        $st = getDB()->prepare("SELECT person_key, invoice_number, absence_date FROM collab_grant_invoice_imports WHERE app_id=?");
        $st->execute([$appId]);
        foreach ($st->fetchAll() as $r) {
            $out[$r['person_key'] . '|' . $r['invoice_number'] . '|' . $r['absence_date']] = true;
        }
    } catch (\Exception $e) { $failed = true; error_log('cgInvoiceImportsFor: ' . $e->getMessage()); }
    return $out;
}

/** The invoice numbers a line lists. */
function cgLineInvoices(array $l): array {
    return array_values(array_filter(array_map('trim', explode(',', (string)$l['invoice_number'])), 'strlen'));
}

/**
 * Is this absence already on the grant? 'saved' when the reader saved it;
 * 'by hand' when the invoice is on the person's row (or a whole-grant row)
 * but was typed in, so which absences it covers is unknown and none is added;
 * '' when it is not there. An import whose invoice has since been taken off
 * the row no longer counts — the row is what the totals read.
 */
function cgAbsenceStatus(array $lines, array $imports, string $person, string $inv, string $date): string {
    if ($inv === '') return '';
    $pk = cgNameKey($person);
    $onRow = false;
    foreach ($lines as $l) {
        $lp = trim((string)$l['person']);
        // A row whose cost was cleared holds nothing for this absence, even
        // if its invoice number was kept.
        if ($l['amount'] === null) continue;
        if (($lp === '' || cgNameKey($lp) === $pk) && in_array($inv, cgLineInvoices($l), true)) {
            if ($lp === '') return 'by hand';   // carried-over whole-grant figure
            $onRow = true;
        }
    }
    if (!$onRow) return '';
    if (isset($imports[$pk . '|' . $inv . '|' . $date])) return 'saved';
    foreach (array_keys($imports) as $k) {
        if (strpos($k, $pk . '|' . $inv . '|') === 0) return '';   // reader saved others on it, not this one
    }
    return 'by hand';
}

/**
 * Match what was read against the approved grants of the school years its
 * absence dates fall in. Returns:
 *   'rows'      — one per absence: the line as read, and its best match or none
 *   'invoices'  — number, date, description, total and adjustments of each
 * A row's 'match' is null, or ['app_id', 'person', 'applicant', 'label'
 * ('match' | 'likely'), 'why' (list of reasons), 'already' (cgAbsenceStatus():
 * '', 'saved' or 'by hand'), and 'choices' when several grants fit equally].
 */
function cgMatchInvoice(array $read): array {
    $rows = [];
    $invs = [];
    $years = [];
    foreach ($read['invoices'] as $inv) {
        foreach ((array)($inv['absences'] ?? []) as $ab) {
            // Every date of the absence: a shared subtotal can cross June.
            foreach (cgAbsenceParts($ab)['dates'] as $x) $years[cgYearOfDate($x)] = true;
        }
    }

    // Every approved grant in those years, with its people and release dates.
    $cands = [];
    foreach (array_keys($years) as $y) {
        $all = cgGetApplications((int)$y);
        $folded = [];
        foreach ($all as $a) {
            if (!empty($a['duplicate_of'])) $folded[(int)$a['duplicate_of']][] = $a;
        }
        $grants = array_values(array_filter($all, fn($a) => $a['status'] === 'approved' && empty($a['duplicate_of'])));
        $lines  = cgInvoiceLinesFor($grants);
        foreach ($grants as $g) {
            $w = cgAppDateWeights($g);
            $dates = $w ? $w : array_fill_keys(cgAppDatesLoose($g), 1.0);
            $imports = cgInvoiceImportsFor((int)$g['id']);
            foreach (cgGrantPeople($g, $folded[(int)$g['id']] ?? []) as $p) {
                $cands[] = ['app' => $g, 'person' => $p, 'dates' => $dates, 'settled' => (bool)$w,
                            'lines' => $lines[(int)$g['id']] ?? [], 'imports' => $imports];
            }
        }
    }

    foreach ($read['invoices'] as $inv) {
        $num = trim((string)($inv['invoice_number'] ?? ''));
        $invs[] = [
            'invoice_number' => $num,
            'invoice_date'   => (string)($inv['invoice_date'] ?? ''),
            'description'    => (string)($inv['description'] ?? ''),
            'total'          => (float)($inv['total'] ?? 0),
            'adjustments'    => array_values(array_filter((array)($inv['adjustments'] ?? []),
                                    fn($x) => trim((string)($x['label'] ?? '')) !== '')),
            'absences'       => count((array)($inv['absences'] ?? [])),
            'unsplit'        => [],
        ];
        // An absence over several dates becomes one row per date, its
        // subtotal split by days; one that can't be split is offered to no
        // grant and named under its invoice instead.
        $absRows = []; $unres = [];
        foreach ((array)($inv['absences'] ?? []) as $ab) {
            $pp = cgAbsenceParts($ab);
            if ($pp['unsplit']) {
                foreach ($pp['dates'] as $x) $unres[] = ['date' => $x, 'name' => (string)($ab['absent_employee'] ?? '')];
                $invs[count($invs) - 1]['unsplit'][] = trim((string)($ab['absent_employee'] ?? '')) . ': '
                    . cgDatesPhrase($pp['dates']) . ' share $' . number_format((float)($ab['cost'] ?? 0), 2)
                    . ' that could not be split by date';
                foreach ($pp['dates'] as $x) {
                    $rows[] = ['invoice_number' => $num, 'date' => $x, 'name' => trim((string)($ab['absent_employee'] ?? '')),
                               'hours' => 0.0, 'cost' => 0.0, 'match' => null];
                }
                continue;
            }
            if (!$pp['parts']) { $absRows[] = $ab; continue; }   // no readable date: as before
            foreach ($pp['parts'] as $x => $c) {
                $absRows[] = array_merge($ab, ['date' => $x, 'cost' => $c,
                    // A split date's own PAY 01 quantity, so a half day still reads as one.
                    'hours' => $pp['split'] ? (float)$pp['units'][$x] : (float)($ab['hours'] ?? 0)]);
            }
        }
        /* One row per teacher per date. A grant keeps one cost per person
         * per date, so two lines for the same day (two TTOCs, or a split
         * share beside another line) are added together first; and a date
         * with part of its cost in an unsplit subtotal is offered to no
         * grant, since the rest alone would be saved as the whole day. */
        $byKey = [];
        foreach ($absRows as $ab) {
            $t = strtotime((string)($ab['date'] ?? ''));
            $k = ($t ? date('Y-m-d', $t) : '?' . count($byKey)) . '|' . cgInvNameKey((string)($ab['absent_employee'] ?? ''));
            $held = false;
            foreach ($unres as $u) {
                if ($t && $u['date'] === date('Y-m-d', $t)
                    && cgSamePersonName((string)($ab['absent_employee'] ?? ''), $u['name'])) { $held = true; break; }
            }
            if ($held) {
                $rows[] = ['invoice_number' => $num, 'date' => $t ? date('Y-m-d', $t) : '', 'name' => trim((string)($ab['absent_employee'] ?? '')),
                           'hours' => 0.0, 'cost' => 0.0, 'match' => null];
                continue;
            }
            if (!isset($byKey[$k])) { $byKey[$k] = $ab; continue; }
            $byKey[$k]['cost']  = round((float)$byKey[$k]['cost'] + (float)($ab['cost'] ?? 0), 2);
            $byKey[$k]['hours'] = (float)($byKey[$k]['hours'] ?? 0) + (float)($ab['hours'] ?? 0);
        }
        foreach ($byKey as $ab) {
            $name = trim((string)($ab['absent_employee'] ?? ''));
            $t    = strtotime((string)($ab['date'] ?? ''));
            $iso  = $t ? date('Y-m-d', $t) : '';
            $row  = ['invoice_number' => $num, 'date' => $iso, 'name' => $name,
                     'hours' => (float)($ab['hours'] ?? 0), 'cost' => round((float)($ab['cost'] ?? 0), 2),
                     'match' => null];

            // Every candidate at the best score, so a tie is seen, not settled
            // by whichever grant happened to come first.
            $top = []; $bestScore = -1;
            foreach ($cands as $c) {
                [$ns, $nWhy] = cgInvNameScore($name, $c['person']);
                if ($ns === 0) continue;
                // Days from the absence to the nearest date on the grant.
                $gap = null; $part = 1.0;
                if ($iso !== '') {
                    foreach ($c['dates'] as $gd => $gw) {
                        $d = (int)round(abs(strtotime($gd) - strtotime($iso)) / 86400);
                        if ($gap === null || $d < $gap) { $gap = $d; $part = (float)$gw; }
                    }
                }
                $ds = $gap === null ? 0 : ($gap === 0 ? 3 : ($gap <= 3 ? 2 : ($gap <= 10 ? 1 : 0)));
                // A name that is only a surname needs the exact date to count.
                if ($ns === 1 && $ds < 3) continue;
                if ($ns >= 2 && $ds === 0) continue;
                $score = $ns * 10 + $ds;
                if ($score < $bestScore) continue;
                if ($score > $bestScore) { $top = []; $bestScore = $score; }
                $why = [];
                if ($nWhy !== '') $why[] = $nWhy . ' (' . $c['person'] . ')';
                if ($gap === null) $why[] = 'the grant has no dates';
                elseif (!$c['settled']) $why[] = 'the granted dates aren\'t settled';
                elseif ($gap > 0) $why[] = 'date ' . $gap . ' day' . ($gap === 1 ? '' : 's') . ' from the grant\'s';
                // Part days are not settled yet: say so rather than guess.
                if ($row['hours'] > 0 && $row['hours'] < 1) $why[] = 'invoice shows part of a day';
                elseif ($part < 1) $why[] = 'grant has this as ' . cgPartLabel($part);
                $status = cgAbsenceStatus($c['lines'], $c['imports'], $c['person'], $num, $iso);
                $top[] = ['app_id' => (int)$c['app']['id'], 'person' => $c['person'],
                          'applicant' => (string)$c['app']['applicant_name'],
                          // Only dates known to be the granted ones can match outright.
                          'label' => ($ns === 3 && $ds === 3 && $c['settled']) ? 'match' : 'likely',
                          'why' => $why, 'already' => $status];
            }
            if ($top) {
                $m = $top[0];
                if (count($top) > 1) {
                    // Same evidence for two grants: someone has to say which.
                    $m['label'] = 'likely';
                    $m['why'][] = 'on more than one grant — choose which';
                    $m['choices'] = array_map(fn($x) => ['app_id' => $x['app_id'], 'person' => $x['person'],
                                                         'applicant' => $x['applicant'], 'already' => $x['already']], $top);
                }
                $row['match'] = $m;
            }
            $rows[] = $row;
        }
    }
    return ['rows' => $rows, 'invoices' => $invs];
}

/**
 * Write confirmed absences onto their grants. $picks: [['app_id', 'person',
 * 'invoice_number', 'date', 'cost'], …]. Each absence is added once: one
 * already saved by the reader, or on an invoice typed onto the row by hand,
 * is skipped and said so. A person's absences add to their one row on the
 * grant, and a new invoice's number joins the ones listed there.
 * Returns ['saved' => n, 'skipped' => n, 'errors' => [...]].
 */
function cgApplyInvoiceMatches(array $picks, string $actor): array {
    $byApp = [];
    foreach ($picks as $p) {
        $id = (int)($p['app_id'] ?? 0);
        $person = trim((string)($p['person'] ?? ''));
        $cost = round((float)($p['cost'] ?? 0), 2);
        $t = strtotime((string)($p['date'] ?? ''));
        $inv = trim((string)($p['invoice_number'] ?? ''));
        // Without an invoice number an absence could not be told apart from
        // itself next time, and would be added again.
        if (!$id || $person === '' || $cost < 0 || !$t || $inv === '') continue;
        $byApp[$id][] = ['person' => $person, 'inv' => $inv,
                         'date' => date('Y-m-d', $t), 'cost' => $cost];
    }

    $saved = 0; $skipped = 0; $errors = [];
    if ($byApp && !cgEnsureInvoiceImports()) {
        return ['saved' => 0, 'skipped' => 0, 'errors' => ['The invoice record could not be set up, so nothing was saved.']];
    }
    foreach ($byApp as $id => $absences) {
        $app = cgGetApplication((int)$id);
        if (!$app) { $errors[] = 'Grant #' . $id . ' could not be found.'; continue; }
        $toRecord = []; $skip = 0; $blind = false; $stale = false;
        /* Worked out inside cgSetFulfilment()'s lock, from the lines and
         * records as they are now — not as they were when the page was drawn
         * — so two people saving onto one grant cannot overwrite each other. */
        $build = function (array $cur) use ($absences, &$toRecord, &$skip, &$blind, &$stale) {
            $toRecord = []; $skip = 0;
            // Checked again under the lock: folded away or no longer approved
            // since the invoice was read, and the costs would land where the
            // year's figures never look.
            if (($cur['status'] ?? '') !== 'approved' || !empty($cur['duplicate_of'])) { $stale = true; return null; }
            $lines = cgInvoiceLinesFor([$cur])[(int)$cur['id']] ?? [];
            if (cgInvoiceReadFailed()) { $blind = true; return null; }
            $imports = cgInvoiceImportsFor((int)$cur['id']);
            foreach ($absences as $a) {
                $key = cgNameKey($a['person']) . '|' . $a['inv'] . '|' . $a['date'];
                if (isset($toRecord[$key]) || cgAbsenceStatus($lines, $imports, $a['person'], $a['inv'], $a['date']) !== '') {
                    $skip++; continue;
                }
                $found = false;
                foreach ($lines as &$l) {
                    if (trim((string)$l['person']) === '' || cgNameKey((string)$l['person']) !== cgNameKey($a['person'])) continue;
                    $nums = cgLineInvoices($l);
                    $has  = in_array($a['inv'], $nums, true);
                    /* Joined only onto a row that is costed and has room. A row
                     * with an invoice and no cost yet is still owed one —
                     * folding this cost into it would make it look finished —
                     * and the list of numbers must never be cut short, or a
                     * dropped number would be read in again later. */
                    if ($l['amount'] === null && !$has) continue;
                    if (!$has && mb_strlen(implode(', ', array_merge($nums, [$a['inv']]))) > 100) continue;
                    $found = true;
                    if (!$has) $nums[] = $a['inv'];
                    $l['invoice_number'] = implode(', ', $nums);
                    $l['amount'] = round((float)($l['amount'] ?? 0) + $a['cost'], 2);
                    break;
                }
                unset($l);
                if (!$found) {
                    $lines[] = ['person' => $a['person'], 'invoice_number' => $a['inv'], 'amount' => $a['cost']];
                }
                // Counted as saved for the rest of this batch, so a second
                // date on the same new invoice is not mistaken for one typed
                // in by hand.
                $imports[$key] = true;
                $toRecord[$key] = $a;
            }
            if (!$toRecord) return null;
            return array_map(fn($l) => [
                'person' => (string)$l['person'], 'invoice_number' => (string)$l['invoice_number'],
                'amount' => $l['amount'] === null ? '' : (string)$l['amount']], $lines);
        };
        $record = function (\PDO $db) use ($id, &$toRecord, $actor) {
            // A record left behind after its cost was cleared by hand is
            // stale — the status check under the lock already said this
            // absence is not on the grant — so it is replaced, not tripped over.
            $ins = $db->prepare("INSERT INTO collab_grant_invoice_imports
                                 (app_id, person_key, invoice_number, absence_date, cost, created_by) VALUES (?,?,?,?,?,?)
                                 ON DUPLICATE KEY UPDATE cost=VALUES(cost), created_by=VALUES(created_by), created_at=CURRENT_TIMESTAMP");
            foreach ($toRecord as $a) $ins->execute([(int)$id, cgNameKey($a['person']), $a['inv'], $a['date'], $a['cost'], $actor]);
        };
        $err = cgSetFulfilment((int)$id, $build, $actor, false, $record);
        if ($blind) { $errors[] = $app['applicant_name'] . ': its invoices could not be read, so it was left alone.'; continue; }
        if ($stale) { $errors[] = $app['applicant_name'] . ': that grant changed since the invoice was read (folded or no longer approved), so nothing was saved to it. Read the invoice again.'; continue; }
        // Failed before the lines were worked out (no table, no lock): say why.
        if (!$toRecord && $err !== '' && $err !== 'Nothing was saved.') { $errors[] = $app['applicant_name'] . ': ' . $err; continue; }
        if (!$toRecord) { $skipped += $skip; continue; }
        if ($err !== '') { $errors[] = $app['applicant_name'] . ': ' . $err; continue; }
        $saved += count($toRecord);
        $skipped += $skip;
    }
    return ['saved' => $saved, 'skipped' => $skipped, 'errors' => $errors];
}
