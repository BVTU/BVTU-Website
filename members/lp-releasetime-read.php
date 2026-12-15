<?php
/**
 * lp-releasetime-read.php — reading a stored release time invoice into the log.
 *
 * The district's attached sheet lists every absence: the date, the teacher
 * released ("Absent Employee") and what that day cost in TTOC pay and
 * benefits. Each one is matched to a day in this year's log by date and name,
 * and the matched day takes that cost and is put on the invoice.
 *
 * The reading is the collaboration grant's (cgReadInvoiceFile): one reader,
 * one prompt, one place to fix it. Matching is plain PHP, so every match can
 * be explained.
 *
 * One district invoice mixes everyone released that month — grant teachers,
 * Pro-D, the President — so lines that match no day here are expected. They
 * are named back, not written anywhere.
 *
 * A cost already typed on a day is never overwritten. If the invoice says
 * otherwise, that is reported and the person decides.
 *
 * The invoice's printed total is never copied: it covers everyone released
 * that month, and claiming it would claim other people's days. A blank cost
 * on the invoice is filled with what the lines matched here add up to.
 */
require_once __DIR__ . '/lp-releasetime-db.php';
require_once __DIR__ . '/collab-invoice-read.php';

/** The same name spelled a little differently: at most two letters apart. */
function lpRtSpellingVariant(string $a, string $b): bool {
    $a = cgInvNameKey($a); $b = cgInvNameKey($b);
    return $a !== '' && $b !== '' && min(strlen($a), strlen($b)) > 5 && levenshtein($a, $b) <= 2;
}

/** An Absent Employee the district left empty: "N/A", "none", blank. */
function lpRtNoName(string $n): bool {
    return in_array(preg_replace('/[^a-z]/', '', strtolower($n)), ['na', 'none', ''], true);
}

/**
 * Read invoice $id's file and apply it. Returns ['notice' => string,
 * 'error' => string], both plain text.
 */
function lpRtReadInvoice(int $id, int $year): array {
    $out = ['notice' => '', 'error' => ''];
    $inv = lpRtInvoice($id);
    if (!$inv || (int)$inv['year'] !== $year) { $out['error'] = 'That invoice could not be found.'; return $out; }
    if ((string)$inv['file_path'] === '') { $out['error'] = 'Attach the invoice file first.'; return $out; }

    $path = LP_RT_DIR . basename((string)$inv['file_path']);
    $mime = is_file($path) ? (string)@mime_content_type($path) : '';
    if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
        $out['error'] = 'This file can\'t be read automatically — only PDFs and JPEG or PNG photos. Enter the costs by hand.';
        return $out;
    }

    // Up to minutes on the API; nothing after this writes to the session
    // (results go back in the redirect URL), so other pages need not wait.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $read = cgReadInvoiceFile($path, $mime);
    if (isset($read['error'])) { $out['error'] = $read['error']; return $out; }

    // Reading takes a while and the session lock is released for it, so the
    // invoice is read again, and every write below fills only what is still
    // blank — an edit made meanwhile stands.
    $inv = lpRtInvoice($id);
    if (!$inv || (int)$inv['year'] !== $year) { $out['error'] = 'That invoice was removed while it was being read.'; return $out; }
    if (LP_RT_DIR . basename((string)$inv['file_path']) !== $path) {
        $out['error'] = 'The invoice file was replaced while it was being read. Use Read invoice again.';
        return $out;
    }

    // The invoice in the file with this number; or, the file holding only
    // one, that one.
    $want  = lpRtInvNumKey((string)$inv['invoice_number']);
    $found = null;
    foreach ($read['invoices'] as $r) {
        if (lpRtInvNumKey((string)($r['invoice_number'] ?? '')) === $want) { $found = $r; break; }
    }
    if (!$found && count($read['invoices']) === 1) $found = $read['invoices'][0];
    if (!$found) {
        $nums = array_map(fn($r) => (string)$r['invoice_number'], $read['invoices']);
        $out['error'] = 'This file has invoice ' . ($nums ? implode(', ', $nums) : 'numbers that could not be read')
                      . ', not ' . $inv['invoice_number'] . '.';
        return $out;
    }

    return lpRtApplyReading($id, $year, $inv, $found);
}

/**
 * Match one invoice from a reading ($found) against the year's log and write
 * what fits. $inv is the invoice as it stands now. Returns ['notice',
 * 'error', 'days' => how many days in the log are on it afterwards].
 */
function lpRtApplyReading(int $id, int $year, array $inv, array $found): array {
    $out = ['notice' => '', 'error' => '', 'days' => 0, 'held' => false, 'on_other' => []];
    $db  = getDB();
    $notes = [];

    // One cost per person per date: a day split between two TTOCs is two
    // absences on the sheet and one day in the log.
    $lines = []; $shared = []; $unresolved = [];
    foreach ((array)$found['absences'] as $a) {
        $d = (string)($a['date'] ?? '');
        $n = trim((string)($a['absent_employee'] ?? ''));
        /* "N/A" means nobody's class was covered: the TTOC is the person
         * released (a TTOC doing union work), so theirs is the name to match.
         * Never for the collaboration grant, which matches the absent teacher. */
        if (lpRtNoName($n)) $n = trim((string)($a['employee'] ?? '')) ?: 'N/A';
        if (!rtIsoDate($d) || $n === '') continue;

        /* One absence can cover several dates with one subtotal: Andria
         * Stafford on 652, Nov 19 and Nov 26 under $1,261.23, one PAY 01
         * day for each. Split by those days — same TTOC, same rate, so that
         * is what each date cost. If the days don't line up with the dates,
         * nothing is split and the dates are named instead. */
        $dates = array_values(array_unique(array_filter(array_map('strval', (array)($a['dates'] ?? [])), 'rtIsoDate')));
        if (!in_array($d, $dates, true)) array_unshift($dates, $d);
        $total = round((float)($a['cost'] ?? 0), 2);
        $parts = [$d => $total];
        if (count($dates) > 1) {
            $units = array_map('floatval', (array)($a['pay_units'] ?? []));
            $label = $n . ': ' . implode(' and ', array_map(fn($x) => date('M j', strtotime($x)), $dates));
            if (count($units) !== count($dates) || min($units) <= 0) {
                $shared[] = $label . ' share ' . rtMoney($total) . ' that could not be split by date';
                foreach ($dates as $x) $unresolved[$x . '|' . cgInvNameKey($n)] = ['date' => $x, 'name' => $n];
                continue;
            }
            // Cents: each date's share rounded down, the leftover cents
            // going to the earliest, so the parts add up to the subtotal.
            $sum = array_sum($units); $parts = []; $cents = (int)round($total * 100); $left = $cents;
            foreach ($dates as $i => $x) { $c = (int)floor($cents * $units[$i] / $sum); $parts[$x] = $c; $left -= $c; }
            foreach ($dates as $x) { if ($left <= 0) break; $parts[$x]++; $left--; }
            $parts = array_map(fn($c) => $c / 100, $parts);
            $notes[] = $label . ' share ' . rtMoney($total) . ', split by days.';
        }
        foreach ($parts as $x => $c) {
            $k = $x . '|' . cgInvNameKey($n);
            if (!isset($lines[$k])) $lines[$k] = ['date' => $x, 'name' => $n, 'cost' => 0.0, 'split' => false];
            $lines[$k]['cost'] += $c;
            if (count($parts) > 1) $lines[$k]['split'] = true;
        }
    }
    if ($shared) $notes[] = ucfirst(implode('; ', $shared)) . '.';
    // A person-date with part of its cost unsplit is not costed from the
    // rest: that would save a partial figure as the whole day.
    foreach (array_keys($unresolved) as $k) unset($lines[$k]);
    if (!$lines) {
        $out['error'] = $shared
            ? ucfirst(implode('; ', $shared)) . '. Enter the costs by hand.'
            : 'No absence lines could be read on invoice ' . $inv['invoice_number'] . '. Enter the costs by hand.';
        return $out;
    }

    $entries = lpRtEntries($year);
    $taken = []; $used = []; $notFound = []; $twice = [];
    $costed = 0; $attached = 0; $differ = []; $unmatched = []; $onOther = []; $near = [];
    $matchedAny = false;

    /* Put line $l's cost on day $e (attaching it to this invoice if it is on
     * none). False when another invoice took the day meanwhile. */
    $apply = function (array $e, array $l, string $label) use ($db, $id, &$taken, &$attached, &$costed, &$differ, &$matchedAny, &$onOther): bool {
        $eid = (int)$e['id'];
        if (!$e['invoice_id']) {
            $q = $db->prepare("UPDATE lp_rt_entries SET invoice_id=? WHERE id=? AND invoice_id IS NULL");
            $q->execute([$id, $eid]);
            if (!$q->rowCount()) { $onOther[] = $label; return false; }
            $attached++;
        }
        $taken[$eid] = true;
        $matchedAny = true;
        $cost = round($l['cost'], 2);
        if (($e['cost'] ?? null) === null && lpRtHasCost()) {
            $q = $db->prepare("UPDATE lp_rt_entries SET cost=? WHERE id=? AND invoice_id=? AND cost IS NULL");
            $q->execute([$cost, $eid, $id]);
            if ($q->rowCount()) $costed++;
        } elseif (abs((float)$e['cost'] - $cost) >= 0.01
                  // A split's cent of rounding is not a disagreement.
                  && !(!empty($l['split']) && abs((float)$e['cost'] - $cost) < 0.015)) {
            $differ[] = $label . ' reads ' . rtMoney($cost) . ', ' . rtMoney($e['cost']) . ' is recorded';
        }
        return true;
    };
    $labelOf = fn(array $l) => $l['name'] . ' (' . date('M j', strtotime($l['date'])) . ')';

    /* First, the days already on this invoice. Putting a day on it says it
     * is on this bill, so the date leads and the name only has to choose
     * between lines: "Megan" for a logged "Meaghan" is accepted here. A
     * date with one line whose Absent Employee is blank ("N/A" — the
     * district prints that when the release covers no one's class) is that
     * day's line. A different person's name is never taken. */
    $mine  = array_values(array_filter($entries, fn($e) => (int)$e['invoice_id'] === $id));
    $score = [];   // [entry index][line key] => name score, same date only
    foreach ($mine as $i => $e) {
        foreach ($lines as $k => $l) {
            if ($l['date'] === (string)$e['release_date']) {
                [$score[$i][$k]] = cgInvNameScore($l['name'], (string)$e['member_name']);
            }
        }
    }
    // Best score line $k gets from any day in the log other than $skipId.
    $elsewhere = function (string $k, int $skipId) use ($entries, $lines): int {
        $top = 0;
        foreach ($entries as $o) {
            if ((int)$o['id'] === $skipId || (string)$o['release_date'] !== $lines[$k]['date']) continue;
            [$v] = cgInvNameScore($lines[$k]['name'], (string)$o['member_name']);
            $top = max($top, $v);
        }
        return $top;
    };
    /* Every round needs one day and one line that fit only each other.
     * Where two days could take a line, or a day two lines, neither is
     * taken: order on the page never decides whose cost it is. */
    $pickOf = [];
    $round = function (callable $fits) use (&$mine, &$pickOf, &$used, $lines) {
        $want = [];
        foreach ($mine as $i => $e) {
            if (isset($pickOf[$i])) continue;
            $c = array_values(array_filter(array_keys($lines), fn($k) => !isset($used[$k]) && $fits($i, $k)));
            if (count($c) === 1) $want[$i] = $c[0];
            elseif (count($c) > 1) $want[$i] = null;
        }
        $claims = array_count_values(array_map('strval', array_filter($want, fn($k) => $k !== null)));
        foreach ($want as $i => $k) {
            if ($k !== null && $claims[(string)$k] === 1) { $pickOf[$i] = $k; $used[$k] = true; }
        }
    };
    // Identical names first, so a near one can never take another's line.
    $round(fn($i, $k) => ($score[$i][$k] ?? 0) === 3);
    // Then a near spelling, unless any other day in the log fits that line
    // as well or better.
    // A spelling variant only — the whole name a letter or two apart
    // ("Megan"/"Meaghan") — not just a shared surname and initial, which
    // Jane and John Smith also have.
    $round(fn($i, $k) => ($score[$i][$k] ?? 0) === 2
        && lpRtSpellingVariant($lines[$k]['name'], (string)$mine[$i]['member_name'])
        && $elsewhere($k, (int)$mine[$i]['id']) < 2);
    // Last, a date whose only line names nobody, and only one day on it here.
    $round(function ($i, $k) use ($score, $lines, $mine, $pickOf) {
        if (!array_key_exists($k, $score[$i] ?? []) || count($score[$i]) !== 1 || !lpRtNoName($lines[$k]['name'])) return false;
        foreach ($mine as $j => $o) {
            if ($j !== $i && !isset($pickOf[$j]) && (string)$o['release_date'] === $lines[$k]['date']) return false;
        }
        return true;
    });
    foreach ($mine as $i => $e) {
        if (!isset($pickOf[$i])) {
            $notFound[] = $e['member_name'] . ' (' . date('M j', strtotime((string)$e['release_date'])) . ')';
            continue;
        }
        $apply($e, $lines[$pickOf[$i]], $labelOf($lines[$pickOf[$i]]));
    }

    // Then every other line, against days on no invoice: the same name only.
    foreach ($lines as $k => $l) {
        if (isset($used[$k])) continue;
        // The best name on that date. A surname alone (score 1) is not enough,
        // and two equally good candidates is not a match. Days already
        // matched still compete: "Jon Smith" after "John Smith" must not fall
        // through to Jane Smith because John was taken.
        $best = null; $bestScore = 0; $tie = false;
        foreach ($entries as $e) {
            if ((string)$e['release_date'] !== $l['date']) continue;
            [$score] = cgInvNameScore($l['name'], (string)$e['member_name']);
            if ($score > $bestScore) { $best = $e; $bestScore = $score; $tie = false; }
            elseif ($score === $bestScore && $score > 0) { $tie = true; }
        }
        $label = $labelOf($l);
        if ($best && $bestScore >= 2 && $tie) { $twice[] = $label; continue; }
        if (!$best || $bestScore < 2 || isset($taken[(int)$best['id']])) { $unmatched[] = $label; continue; }
        if ($best['invoice_id'] && (int)$best['invoice_id'] !== $id) { $onOther[] = $label; continue; }
        // Only the same name is applied. One invoice carries people outside
        // this log, so "John Smith" against a logged "Jane Smith" is a guess:
        // named back, and correcting the spelling then reading again applies it.
        if ($bestScore < 3) {
            $near[] = $label . ' — logged as ' . $best['member_name'];
            continue;
        }
        $apply($best, $l, $label);
    }

    // Adjustments ("Less 50% for Pro-D Chair") are not applied to any line,
    // so with any present the matched sum is not what was paid: named back,
    // and the invoice cost is left for a person to enter.
    $adj = [];
    foreach ((array)($found['adjustments'] ?? []) as $a) {
        $adj[] = trim((string)($a['label'] ?? '')) . ' ' . rtMoney((float)($a['amount'] ?? 0));
    }

    // The invoice's date, where still blank.
    $date = (string)($found['invoice_date'] ?? '');
    if ((($inv['invoice_date'] ?? '') === '' || $inv['invoice_date'] === null) && rtIsoDate($date)) {
        $db->prepare("UPDATE lp_rt_invoices SET invoice_date=? WHERE id=? AND invoice_date IS NULL")
           ->execute([$date, $id]);
    }

    /* The invoice's cost to this log is the sum of its days' costs — never the
     * printed total, which covers everyone released that month. Set only
     * when that sum is trustworthy: every day on the invoice was found on it
     * and has a cost, no name is waiting to be checked, and no adjustment
     * changes what was paid.
     *
     * Kept in step on later reads: a cost that equalled what its days came to
     * before this read was worked out from them, so it follows them. One that
     * did not was entered by hand, and is reported rather than replaced. */
    $missing = 0; $prevN = 0; $prevSum = 0.0; $prevAll = true;
    foreach ($entries as $e) {
        if ((int)$e['invoice_id'] !== $id) continue;
        if (!isset($taken[(int)$e['id']])) $missing++;
        $prevN++;
        if (($e['cost'] ?? null) === null) $prevAll = false; else $prevSum += (float)$e['cost'];
    }
    $nowN = 0; $nowSum = 0.0; $nowAll = lpRtHasCost();
    if ($nowAll) {
        $q = $db->prepare("SELECT cost FROM lp_rt_entries WHERE invoice_id=? AND year=?");
        $q->execute([$id, $year]);
        foreach ($q->fetchAll() as $r) {
            $nowN++;
            if ($r['cost'] === null) $nowAll = false; else $nowSum += (float)$r['cost'];
        }
    }
    $nowSum = round($nowSum, 2);
    $total  = $inv['total_cost'];
    // An unsplit shared subtotal for someone in this log: part of what this
    // invoice charges them is unknown, so no cost is worked out, and the
    // invoice is theirs — kept for the cost to be entered by hand.
    $unresolvedHere = false;
    foreach ($unresolved as $u) {
        foreach ($entries as $e) {
            if ((string)$e['release_date'] !== $u['date']) continue;
            [$sc] = cgInvNameScore($u['name'], (string)$e['member_name']);
            if ($sc >= 2) { $unresolvedHere = true; break 2; }
        }
    }
    $canSet = $nowN > 0 && $nowAll && !$missing && !$near && !$adj && !$unresolvedHere;

    if ($canSet && $total === null) {
        $db->prepare("UPDATE lp_rt_invoices SET total_cost=? WHERE id=? AND total_cost IS NULL")
           ->execute([$nowSum, $id]);
    } elseif ($canSet && $prevN > 0 && $prevAll && abs((float)$total - $prevSum) < 0.01
              && abs((float)$total - $nowSum) >= 0.01) {
        $db->prepare("UPDATE lp_rt_invoices SET total_cost=? WHERE id=? AND total_cost=?")
           ->execute([$nowSum, $id, $total]);
    } elseif ($canSet && abs((float)$total - $nowSum) >= 0.01) {
        $notes[] = 'Its days come to ' . rtMoney($nowSum) . '; ' . rtMoney($total)
                 . ' is recorded as this invoice\'s cost.';
    } elseif (!$canSet && $matchedAny) {
        if ($adj) {
            $notes[] = 'The invoice has adjustments (' . implode('; ', $adj) . '), so its cost was not worked out.';
        } elseif ($missing) {
            $notes[] = 'Its cost was not worked out until every day on it is found.';
        } elseif ($near) {
            $notes[] = 'Its cost was not worked out until the names below are checked.';
        }
    }

    $found_ = count($taken);
    $msg = 'Invoice ' . ((string)$inv['invoice_number'] !== '' ? $inv['invoice_number'] : '#' . $id) . ' read: '
         . $found_ . ' ' . ($found_ === 1 ? 'day' : 'days') . ' found on it, ' . $costed . ' newly costed';
    if ($attached) $msg .= ', ' . $attached . ' added to the invoice';
    $msg .= '.';
    if ($differ)    $notes[] = 'Left as typed: ' . implode('; ', $differ) . '.';
    if ($notFound)  $notes[] = 'On this invoice but not found on it: ' . implode(', ', $notFound) . '.';
    if ($twice)     $notes[] = 'Fits more than one day, not applied: ' . implode(', ', $twice) . '.';
    if ($near)      $notes[] = 'Names that differ, not applied: ' . implode('; ', $near) . '.';
    if ($onOther)   $notes[] = 'On another invoice already: ' . implode(', ', $onOther) . '.';
    if ($unmatched) $notes[] = 'Not in this log: ' . implode(', ', $unmatched) . '.';
    $out['notice'] = trim($msg . ' ' . implode(' ', $notes));
    $q = $db->prepare("SELECT COUNT(*) FROM lp_rt_entries WHERE invoice_id=?");
    $q->execute([$id]);
    $out['days'] = (int)$q->fetchColumn();
    // Days in the log held back only for a person to check: the invoice is
    // theirs, so it is kept and can be read again once a name is fixed.
    $out['held'] = (bool)($near || $twice || $unresolvedHere);
    $out['on_other'] = $onOther;
    return $out;
}

/**
 * A district file, just uploaded and saved as $saved: read it, and for each
 * invoice in it that belongs to this log, file it and cost its days.
 *
 * An invoice belongs here when its number is already this year's (typed on
 * a day before the bill came) or a line on it matches a logged day. Others —
 * all collaboration grant teachers, say — are named and not kept. The file
 * is shared by every invoice kept from it, and deleted when none is.
 *
 * Returns ['notice', 'error'], plain text.
 */
function lpRtImportUpload(string $saved, string $origName, int $year, string $by): array {
    $out  = ['notice' => '', 'error' => ''];
    $path = LP_RT_DIR . basename($saved);
    $mime = is_file($path) ? (string)@mime_content_type($path) : '';
    $drop = function () use ($path, $saved) { if (!lpRtFileInUse($saved)) @unlink($path); };
    /* A file the reader can't take (an iPhone HEIC, the API down) is still
     * the invoice: kept unnumbered, to be filled in by hand with Edit. */
    $manual = function (string $why) use ($saved, $origName, $year, $by, &$out) {
        $id = lpRtAddInvoice($year, '', '', null, '', $by);
        lpRtSetInvoiceFile($id, $saved, $origName);
        $out['error'] = $why . ' The file is saved as invoice #' . $id
                      . ' — use Edit to add its number, date and cost.';
        return $out;
    };
    if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
        return $manual('This file can\'t be read automatically — only PDFs and JPEG or PNG photos.');
    }

    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $read = cgReadInvoiceFile($path, $mime);
    if (isset($read['error'])) return $manual($read['error']);
    if (!$read['invoices']) return $manual('No invoice could be found in that file.');

    $said = []; $notHere = [];
    foreach ($read['invoices'] as $r) {
        $num = trim((string)($r['invoice_number'] ?? ''));
        // "INV-0647" on the scan is the 647 typed on a day. No number read:
        // a new, unnumbered invoice, kept if its lines are this log's.
        $id = $num !== '' ? lpRtFindInvoice($year, $num) : 0;
        $created = !$id;
        if ($created) {
            $d  = (string)($r['invoice_date'] ?? '');
            $id = lpRtAddInvoice($year, $num, rtIsoDate($d) ? $d : '', null, '', $by);
        }
        $before = lpRtInvoice($id);
        lpRtSetInvoiceFile($id, $saved, $origName);
        $res = lpRtApplyReading($id, $year, lpRtInvoice($id), $r);

        $label = $num !== '' ? $num : '#' . $id;
        // Lines that could not be read (a salary invoice has none): kept, to
        // be filled in by hand — there is nothing to judge it "not ours" by.
        if ($created && $res['days'] === 0 && !$res['held'] && $res['error'] === '') {
            // Nothing in this log is on it: not this log's invoice.
            getDB()->prepare("DELETE FROM lp_rt_invoices WHERE id=?")->execute([$id]);
            if ($res['on_other']) {
                $said[] = 'Invoice ' . ($num !== '' ? $num : 'with no readable number') . ' was not kept: its days are on another invoice already — '
                        . implode(', ', $res['on_other']) . '. Clear the invoice number on those days if they belong to it, then upload it again.';
            } else {
                $notHere[] = $num !== '' ? $num : 'with no readable number';
            }
            continue;
        }
        // An earlier file this one replaces goes, unless another invoice uses it.
        $old = (string)($before['file_path'] ?? '');
        if ($old !== '' && $old !== $saved && !lpRtFileInUse($old)) @unlink(LP_RT_DIR . basename($old));
        $said[] = $res['error'] !== ''
            ? 'Invoice ' . $label . ': ' . $res['error'] . ' It is saved — use Edit to add what it needs.'
            : $res['notice'];
        if ($num === '') $said[] = 'Its number could not be read — add it with Edit.';
    }

    $drop();   // only if no invoice kept it
    if ($notHere) {
        $said[] = ($said ? 'Not for this log, so not kept: ' : 'Nothing in this file is in this log, so nothing was kept: ')
                . 'invoice ' . implode(', ', $notHere) . '. If its days are not logged yet, log them and upload it again.';
    }
    $out['notice'] = implode(' ', $said);
    return $out;
}
