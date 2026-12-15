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

/** "INV-0647" and "647" are the same invoice number. */
function lpRtInvNumKey(string $n): string {
    $n = strtolower(trim($n));
    $digits = preg_replace('/\D+/', '', $n);
    return $digits !== '' ? ltrim($digits, '0') : $n;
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
    $db = getDB();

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

    $notes = [];

    // One cost per person per date: a day split between two TTOCs is two
    // absences on the sheet and one day in the log.
    $lines = [];
    foreach ((array)$found['absences'] as $a) {
        $d = (string)($a['date'] ?? '');
        $n = trim((string)($a['absent_employee'] ?? ''));
        if (!rtIsoDate($d) || $n === '') continue;
        $k = $d . '|' . cgInvNameKey($n);
        if (!isset($lines[$k])) $lines[$k] = ['date' => $d, 'name' => $n, 'cost' => 0.0];
        $lines[$k]['cost'] += (float)($a['cost'] ?? 0);
    }
    if (!$lines) {
        $out['error'] = 'No absence lines could be read on invoice ' . $inv['invoice_number'] . '. Enter the costs by hand.';
        return $out;
    }

    $entries = lpRtEntries($year);
    $taken = [];
    $costed = 0; $attached = 0; $differ = []; $unmatched = []; $onOther = []; $near = [];
    $matchedSum = 0.0; $matchedAny = false;
    foreach ($lines as $l) {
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
        $label = $l['name'] . ' (' . date('M j', strtotime($l['date'])) . ')';
        if (!$best || $bestScore < 2 || $tie || isset($taken[(int)$best['id']])) { $unmatched[] = $label; continue; }
        // Only the same name is applied. One invoice carries people outside
        // this log, so "John Smith" against a logged "Jane Smith" is a guess:
        // named back, and correcting the spelling then reading again applies it.
        if ($bestScore < 3) {
            $near[] = $label . ' — logged as ' . $best['member_name'];
            continue;
        }
        if ($best['invoice_id'] && (int)$best['invoice_id'] !== $id) { $onOther[] = $label; continue; }
        $eid = (int)$best['id'];
        $taken[$eid] = true;

        if (!$best['invoice_id']) {
            $q = $db->prepare("UPDATE lp_rt_entries SET invoice_id=? WHERE id=? AND invoice_id IS NULL");
            $q->execute([$id, $eid]);
            // Taken by another invoice since the log was read: not this one's.
            if (!$q->rowCount()) { $onOther[] = $label; continue; }
            $attached++;
        }
        $cost = round($l['cost'], 2);
        $matchedSum += $cost; $matchedAny = true;
        if ($best['cost'] === null && lpRtHasCost()) {
            $q = $db->prepare("UPDATE lp_rt_entries SET cost=? WHERE id=? AND invoice_id=? AND cost IS NULL");
            $q->execute([$cost, $eid, $id]);
            if ($q->rowCount()) $costed++;
        } elseif (abs((float)$best['cost'] - $cost) >= 0.01) {
            $differ[] = $label . ' reads ' . rtMoney($cost) . ', ' . rtMoney($best['cost']) . ' is recorded';
        }
    }

    // Adjustments ("Less 50% for Pro-D Chair") are not applied to any line,
    // so with any present the matched sum is not what was paid: named back,
    // and the invoice cost is left for a person to enter.
    $adj = [];
    foreach ((array)($found['adjustments'] ?? []) as $a) {
        $adj[] = trim((string)($a['label'] ?? '')) . ' ' . rtMoney((float)($a['amount'] ?? 0));
    }

    // The invoice's date, and its cost to this log, where still blank.
    $date    = (string)($found['invoice_date'] ?? '');
    $newDate = ($inv['invoice_date'] ?? '') === '' || $inv['invoice_date'] === null;
    // And only when every day on this invoice was found on it: a partial sum
    // saved as the invoice's cost would understate the claim.
    $missing = 0;
    foreach ($entries as $e) {
        if ((int)$e['invoice_id'] === $id && !isset($taken[(int)$e['id']])) $missing++;
    }
    // Nor while a name differs: that day is probably on this invoice too.
    $newCost = $inv['total_cost'] === null && $matchedAny && !$adj && !$missing && !$near;
    if ($newDate && rtIsoDate($date)) {
        $db->prepare("UPDATE lp_rt_invoices SET invoice_date=? WHERE id=? AND invoice_date IS NULL")
           ->execute([$date, $id]);
    }
    if ($newCost) {
        $db->prepare("UPDATE lp_rt_invoices SET total_cost=? WHERE id=? AND total_cost IS NULL")
           ->execute([round($matchedSum, 2), $id]);
    }
    if ($missing && $inv['total_cost'] === null && $matchedAny) {
        $notes[] = $missing . ' ' . ($missing === 1 ? 'day' : 'days') . ' on this invoice '
                 . ($missing === 1 ? 'was' : 'were') . ' not found on it, so its cost was not filled in.';
    }
    if ($near && !$missing && !$adj && $inv['total_cost'] === null && $matchedAny) {
        $notes[] = 'Its cost was not filled in until the names below are checked.';
    }
    if ($adj) {
        $notes[] = 'The invoice has adjustments (' . implode('; ', $adj) . '), so its cost was not filled in'
                 . ($matchedAny ? ' — the days matched here come to ' . rtMoney($matchedSum) . ' before them' : '') . '.';
    } elseif ($inv['total_cost'] !== null && $matchedAny && abs((float)$inv['total_cost'] - $matchedSum) >= 0.01) {
        $notes[] = 'The days matched here come to ' . rtMoney($matchedSum) . '; '
                 . rtMoney($inv['total_cost']) . ' is recorded as this invoice\'s cost.';
    }

    $msg = 'Invoice ' . $inv['invoice_number'] . ' read: ' . $costed . ' ' . ($costed === 1 ? 'day' : 'days') . ' costed';
    if ($attached) $msg .= ', ' . $attached . ' added to the invoice';
    $msg .= '.';
    if ($differ)    $notes[] = 'Left as typed: ' . implode('; ', $differ) . '.';
    if ($near)      $notes[] = 'Names that differ, not applied: ' . implode('; ', $near) . '.';
    if ($onOther)   $notes[] = 'On another invoice already: ' . implode(', ', $onOther) . '.';
    if ($unmatched) $notes[] = 'Not in this log: ' . implode(', ', $unmatched) . '.';
    $out['notice'] = trim($msg . ' ' . implode(' ', $notes));
    return $out;
}
