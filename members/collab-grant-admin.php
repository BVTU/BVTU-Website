<?php
/**
 * collab-grant-admin.php — Collaboration Grant admin review panel
 * Access: executive members only
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/collab-grant-db.php';
// Named outright: this page offers to put a collaborator's address on their
// contact record, and cgEmailAliases()'s own require only fires when something
// has already asked for the alias map.
require_once __DIR__ . '/contacts-db.php';
require_once __DIR__ . '/collab-invoice-read.php';
requireLogin();

$member = getMember();

if (!cgIsAdmin($member['email'])) {
    header('Location: dashboard.php');
    exit;
}

$year = isset($_GET['year']) ? (int)$_GET['year'] : cgCurrentYear();
// A school year or nothing. "?year=abc" casts to 0, which is not a year any
// application can belong to and would put a "0–1" option in the picker.
if ($year < 2000 || $year > 2100) $year = cgCurrentYear();
$apps = cgGetApplications($year);

// ── CSV export — must happen before any HTML output ───────────────────────
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="collab-grant-' . $year . '-' . ($year+1) . '.csv"');
    require_once __DIR__ . '/xlsx-writer.php';   // csvSafeText(), shared guard
    $out = fopen('php://output', 'w');
    // The reconciling columns only. The long prose fields, the contact details
    // and the "who reviewed it" trail are all on the application itself; in a
    // spreadsheet they pushed the figures you are actually checking off the
    // right-hand edge.
    fputcsv($out, [
        'ID', 'Status', 'Submitted',
        'Applicant Name', 'School', 'Position',
        'Collaborator Name',
        'Days Requested', 'Days Granted', 'Proposed Dates', 'Reviewed At',
        'Atrieve Logged', 'Atrieve Confirmed', 'Invoice Number', 'Release Cost',
        // The sixteenth column, and the only one not on the application itself.
        // Both copies of a collaboration entered twice are exported — deleting
        // one was never the answer — so without this the sheet holds two rows
        // for one set of TTOCs and nothing to say so. Filter on it to find
        // them; the ID points at the row that carries the invoice and the cost.
        'Same Collaboration As',
    ]);
    foreach ($apps as $a) {
        $pdArr = json_decode($a['proposed_dates'] ?? '[]', true);
        $pdPart = cgPartsOf($a);
        $pdStr = is_array($pdArr)
            ? implode(', ', array_map(fn($d) => date('D M j Y', strtotime($d))
                  . (isset($pdPart[$d]) ? ' (' . cgPartLabel($pdPart[$d]) . ')' : ''), $pdArr))
            : '';
        fputcsv($out, array_map('csvSafeText', [
            $a['id'],
            ucfirst($a['status']),
            date('Y-m-d', strtotime($a['submitted_at'])),
            $a['applicant_name'],
            $a['school'],
            $a['position'],
            // Gated on has_collaborator, not just on the name being there. The
            // form hides its collaborator inputs rather than disabling them, so
            // a name typed and then "Not yet" chosen still arrives — and with
            // the Has Collaborator column gone there is nothing left in the
            // sheet to contradict it. A release day reconciled against a
            // teacher the application does not name is the worst kind of wrong.
            !empty($a['has_collaborator']) ? $a['collaborator_name'] : '',
            cgFmtDays($a['days_requested']),
            ($a['days_approved'] ?? null) !== null ? cgFmtDays($a['days_approved']) : '',
            $pdStr,
            $a['reviewed_at'] ? date('Y-m-d', strtotime($a['reviewed_at'])) : '',
            !empty($a['atrieve_confirmed']) ? 'Yes' : 'No',
            !empty($a['atrieve_confirmed_at']) ? date('Y-m-d', strtotime($a['atrieve_confirmed_at'])) : '',
            $a['invoice_number'] ?? '',
            ($a['release_cost'] ?? null) !== null
                ? number_format((float)$a['release_cost'], 2, '.', '') : '',
            !empty($a['duplicate_of']) ? '#' . (int)$a['duplicate_of'] : '',
        ]));
    }
    fclose($out);
    exit;
}

// ── Days-per-person export ────────────────────────────────────────────────
if (isset($_GET['export']) && $_GET['export'] === 'days') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="collab-days-' . $year . '-' . ($year+1) . '.csv"');
    require_once __DIR__ . '/xlsx-writer.php';   // csvSafeText(), shared guard
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Teacher', 'Email', 'Days Approved', 'Days Pending', 'Days Used',
                   'Days Left', 'Over Limit', 'Took Part As', 'Identified By',
                   'Yearly Cap']);
    foreach (cgDaysLedger($year) as $lp) {
        $roles = array_unique(array_column($lp['apps'], 'role'));
        sort($roles);
        fputcsv($out, array_map('csvSafeText', [
            $lp['name'],
            $lp['email'],
            cgFmtDays($lp['approved']),
            cgFmtDays($lp['pending']),
            cgFmtDays($lp['used']),
            empty($lp['capped']) ? 'n/a' : ($lp['over'] ? 0 : cgFmtDays($lp['left'])),
            empty($lp['capped']) ? 'n/a' : ($lp['over'] ? 'Yes, by ' . cgFmtDays($lp['used'] - CG_DAY_CAP) : 'No'),
            implode(' + ', $roles),
            // The same note the row carries. Someone adding the applications up
            // against this export needs to know why the total is lower.
            trim(($lp['exact'] ? 'Email address'
                : (strpos((string)$lp['key'], 'n:') === 0
                    ? 'No match for this name — days sit under the name as typed'
                    : 'Some days matched by name'))
              . (empty($lp['shared_days']) ? ''
                 : '; ' . count($lp['shared_days']) . ' day(s) claimed by more than one '
                   . 'application, counted once')),
            empty($lp['capped']) ? 'Not capped — ' . $lp['exempt_reason'] : 'Applies',
        ]));
    }
    fclose($out);
    exit;
}

$notice = '';

// ── Send someone the link to change their own application ─────────────────
// Separate from the status buttons because it changes nothing about the
// application — it just puts the link in the applicant's hands.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'resend_link') {
    csrfCheck();
    $target = cgGetApplication((int)($_POST['app_id'] ?? 0));
    if (!$target) {
        $notice = 'Could not find that application.';
    } elseif (cgSendEditLink($target, $member['email'])) {
        $notice = 'Edit link sent to ' . $target['applicant_email'] . '.';
    } elseif (cgEmailSuppressed($target['applicant_email'] ?? '',
                                (string)$target['applicant_name'],
                                (int)($target['school_year'] ?? 0))) {
        // Its own branch, because "check the mail settings" is advice that
        // cannot work. There is no link to send them, so the way to change
        // their application is to open it and change it.
        $notice = 'No link was sent — the cap does not apply to '
                . $target['applicant_name'] . ', so the grant does not write to them. '
                . 'Open the application and make the change yourself.';
    } else {
        $notice = 'The email would not send. Check the mail settings and try again.';
    }
    $apps = cgGetApplications($year);
}

/* ── One teacher, one record ───────────────────────────────────────────────
 * An applicant types a collaborator's address on the form. The ledger counts
 * that collaborator under it, which is right — but if the address is not on
 * anybody's contact, the same teacher named on a later application by name
 * alone lands in a different row, and neither row shows their real total. The
 * fix is to put the address on their contact, which merges them here and
 * everywhere else; this is that, as a button, at the moment you can see it
 * needs doing. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'link_collab_email') {
    csrfCheck();
    $target = cgGetApplication((int)($_POST['app_id'] ?? 0));
    /* Worked out here, not taken from the form. The posted contact id is only
     * ever checked against it: on a page left open while the name became
     * ambiguous, or on a hand-made POST, the form's id could name a contact
     * this page would no longer offer — and attaching an address to the wrong
     * record merges two teachers' totals with no un-link to undo it. */
    $link   = $target ? cgCollaboratorLinkTarget($target) : null;
    $asked  = (int)($_POST['contact_id'] ?? 0);

    if (!$target || !$link) {
        $notice = 'Nothing to link — that address is already on a contact, or the '
                . 'name no longer points at exactly one person.';
    } elseif ($asked !== $link['id']) {
        $notice = 'The contact list has changed since this page was opened. '
                . 'Reload it and have another look before linking.';
    } else {
        $contact = contactGet($link['id']);
        $err     = $contact
            ? contactEmailsCheck([$link['email']], $link['id'], (string)$contact['email'])
            : 'Could not find that contact.';
        if ($err !== '') {
            $notice = $err;
        } else {
            $r = contactEmailsSync($link['id'],
                                   array_merge(contactEmails($link['id']), [$link['email']]),
                                   $member['email']);
            /* Reported from what was written. The insert ignores an address
             * claimed in the meantime, so claiming success on having asked
             * would put a merge on screen that did not happen. */
            if ($r['added']) {
                $notice = $link['email'] . ' is now on ' . $link['name']
                        . "'s contact, so their days count together from here on.";
                // Built before the alias map changed underneath them, and the
                // page is about to redraw the figures.
                cgCachesReset();
                $apps = cgGetApplications($year);
            } else {
                $notice = 'That address was not added — somebody else claimed it just now. '
                        . 'Reload and have another look.';
            }
        }
    }
}

// ── The fund's starting balance and the TTOC day rate ─────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'fund_save') {
    csrfCheck();
    // Typed as money: "$25,582.91" is what people write, so the $ and commas go.
    $num = function ($v) {
        $v = str_replace(['$', ',', ' '], '', (string)$v);
        return is_numeric($v) ? (float)$v : -1.0;
    };
    $ok = cgFundSave((int)($_POST['from_year'] ?? 0), $num($_POST['balance'] ?? ''),
                     $num($_POST['day_rate'] ?? ''), $member['email']);
    $notice = $ok ? 'Fund settings saved.' : 'Could not save that — check the figures.';
}

// ── Pausing or reopening new applications ─────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'apps_open') {
    csrfCheck();
    $open = ($_POST['open'] ?? '') === '1';
    $notice = cgSetAppsOpen($open, $member['email'])
        ? ($open ? 'Applications are open again.' : 'Applications are paused. The form now says so, and nothing new can be sent.')
        : 'Could not change that. The problem has been logged.';
}

// ── Who the three-day cap applies to ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($_POST['action'] ?? '', ['exempt_on', 'exempt_off'], true)) {
    csrfCheck();
    $person = ['key'   => (string)($_POST['person_key'] ?? ''),
               'email' => (string)($_POST['person_email'] ?? ''),
               'name'  => (string)($_POST['person_name'] ?? '')];
    if (($_POST['action'] ?? '') === 'exempt_off') {
        $notice = cgExemptRemove($person)
            ? 'The three-day limit applies to ' . $person['name'] . ' again, from '
              . $year . '–' . (($year + 1) % 100) . ' on.'
            : 'Nothing changed — no exemption was on record for them.';
    } else {
        $reason = trim((string)($_POST['reason'] ?? ''));
        if ($reason === '') $reason = 'Release costs the local nothing';
        // Recorded against the year being viewed and carried forward, so marking
        // someone today does not rewrite a year already closed off.
        $notice = cgExemptAdd($person, $reason, $member['email'], $year)
            ? $person['name'] . ' is not capped from ' . $year . '–' . (($year + 1) % 100)
              . ' on — ' . $reason
            : 'Could not save that. The problem has been logged.';
    }
}

// ── Clearing a dispute once it has been dealt with ───────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'collab-dispute-ack') {
    csrfCheck();
    $aid = (int)($_POST['app_id'] ?? 0);
    if ($aid && cgCollabDisputeAck($aid)) {
        $notice = 'Flag cleared. What they said is still on the application.';
    } else {
        $notice = 'Could not clear that flag.';
    }
    $apps = cgGetApplications($year);
}

// ── Deciding not to write to a collaborator at all ───────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($_POST['action'] ?? '', ['collab-waive', 'collab-unwaive', 'collab-waive-untried'], true)) {
    csrfCheck();
    $act = (string)$_POST['action'];
    $by  = (string)(getMember()['email'] ?? '');

    if ($act === 'collab-waive-untried') {
        // The ids the button was offering when the page was drawn, so the press
        // clears what the user was looking at and nothing approved since.
        $offered = array_values(array_filter(array_map(
            'intval', (array)($_POST['ids'] ?? [])
        )));
        // Always a whitelist, even when empty: "?: null" turned a POST with no
        // ids into "clear the lot", which is precisely what naming them was
        // meant to stop.
        $n = cgCollabWaiveUntried($by, $offered);
        if ($n > 0) {
            $notice = $n . ' cleared. Nothing was emailed — they are still on their '
                    . 'applications, marked as not written to.';
        } elseif (!cgHasCollabColumn('collab_waived_at')) {
            // Rows are still on screen, so "nothing to clear" would read as a
            // lie. Name the actual reason.
            $notice = 'Nothing could be cleared — the collab_waived_at column is missing '
                    . 'on this server. Tell the site admin.';
        } else {
            $notice = 'Nothing to clear. Any rows left are sends that were tried and failed.';
        }
    } else {
        $aid = (int)($_POST['app_id'] ?? 0);
        $app = $aid ? cgGetApplication($aid) : null;
        if (!$app) {
            $notice = 'Could not find that application.';
        } elseif ($act === 'collab-waive') {
            $notice = cgCollabWaive($aid, $by)
                ? 'Cleared. ' . $app['collaborator_name'] . ' was not emailed, and the '
                    . 'application says so.'
                : 'Could not clear that — the collab_waived_at column is missing on this '
                    . 'server. Tell the site admin.';
        } else {
            $notice = cgCollabUnwaive($aid)
                ? $app['collaborator_name'] . ' is back on the list to be emailed.'
                : 'Could not undo that.';
        }
    }
    $apps = cgGetApplications($year);
}

// ── Reaching a collaborator we could not write to ─────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'collab-email') {
    csrfCheck();
    $cid  = (int)($_POST['app_id'] ?? 0);
    $addr = reqPostStr('collaborator_email');
    $app  = $cid ? cgGetApplication($cid) : null;

    if (!$app) {
        $notice = 'Could not find that application.';
    } elseif ($addr !== '' && !filter_var($addr, FILTER_VALIDATE_EMAIL)) {
        $notice = 'That does not look like an email address.';
    } elseif ($addr !== '' && !cgSetCollaboratorEmail($cid, $addr)) {
        // The address was fine; we simply have nowhere to keep it. Saying
        // "that is not an email" would have them retyping a good one for ever.
        $notice = 'That address could not be saved — the collaborator_email column '
                . 'is missing on this server. Tell the site admin.';
    } else {
        try {
            $res = cgSendCollaboratorEmail(cgGetApplication($cid) ?: $app, true);
            $notice = $res['sent']
                ? $app['collaborator_name'] . ' has been emailed.'
                : 'Still could not send — ' . lcfirst($res['why']);
        } catch (\Throwable $e) {
            error_log('collab resend: ' . $e->getMessage());
            $notice = 'Something went wrong sending that. It has been logged.';
        }
    }
    $apps = cgGetApplications($year);
}

// Accepting a suggested spelling records the address and stops there. The
// suggestion is a guess from a misspelling; emailing on it in the same press
// would write to that guess before anyone had read it.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'collab-suggest') {
    csrfCheck();
    $cid  = (int)($_POST['app_id'] ?? 0);
    $addr = reqPostStr('collaborator_email');
    $app  = $cid ? cgGetApplication($cid) : null;

    if (!$app) {
        $notice = 'Could not find that application.';
    } elseif ($addr === '' || !filter_var($addr, FILTER_VALIDATE_EMAIL)) {
        $notice = 'That suggestion is no longer valid — type the address instead.';
    } else {
        // Re-derived here rather than trusted from the form: the posted address
        // decides who gets written to, and a hand-made POST must not be able to
        // point it anywhere it likes.
        $again = cgNearestPerson((string)$app['collaborator_name']);
        if (!$again || strcasecmp($again['email'], $addr) !== 0) {
            $notice = 'That suggestion no longer matches — type the address instead.';
        } elseif (!cgSetCollaboratorEmail($cid, $addr)) {
            $notice = 'That address could not be saved — the collaborator_email column '
                    . 'is missing on this server. Tell the site admin.';
        } else {
            $notice = $app['collaborator_name'] . ' is recorded as ' . $again['name']
                    . ' (' . $addr . '). Nothing has been emailed yet.';
        }
    }
    $apps = cgGetApplications($year);
}

/* Correcting a collaborator's name.
 *
 * Applicants type the name from memory and get it wrong — "Mcyntire" for
 * McIntyre — and a misspelled name matches no contact, so the ledger files
 * those days under the name as typed. The whole-application edit page could
 * already fix it; nothing on the review panel could, which is where you are
 * when you notice. Routed through cgApplyEdit() so it lands in the
 * application's edit history like any other change.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'collab-rename') {
    csrfCheck();
    $cid     = (int)($_POST['app_id'] ?? 0);
    /* One box per person, joined back into the one column the application
     * has. Commas, because that is what cgSplitNames() reads first and what
     * it writes back out as two boxes next time; "and" only works until
     * somebody is called Alexander. Blanks are how a name is removed. */
    $posted  = $_POST['collaborator_name'] ?? '';
    $parts   = [];
    foreach ((array)$posted as $one) {
        $one = trim(preg_replace('/\s+/', ' ', (string)$one) ?? '');
        if ($one !== '' && !in_array($one, $parts, true)) $parts[] = $one;
    }
    $newName = implode(', ', $parts);
    $app     = $cid ? cgGetApplication($cid) : null;

    if (!$app) {
        $notice = 'Could not find that application.';
    } elseif ($newName === '') {
        $notice = 'Type the collaborator\'s name. To take the collaborator off '
                . 'altogether, open the application and untick it.';
    } elseif (mb_strlen($newName) > 255) {
        /* Refused, not trimmed. Cutting "Leone MacDonald and Ellen Faubert"
         * mid-name silently makes it a different person, which moves their
         * days to a row matching nobody. */
        $notice = 'That name is too long for the field — 255 characters at most.';
    } else {
        $was        = (string)$app['collaborator_name'];
        /* The same test cgApplyEdit() resets on: do these name a different
         * set of people? Rewriting "A and B" as "A, B" does not. Adding or
         * removing somebody does — and is a real change to an approved
         * application, so the stamp stays. */
        $changedWho = cgCollaboratorSetChanged($was, $newName);
        $wasFlagged = !empty($app['changed_after_ok']);
        try {
            $res = cgApplyEdit($cid, ['collaborator_name' => $newName], $member['email'], true);
        } catch (\Throwable $e) {
            /* The UPDATE commits before the audit row is written and before
             * the collaborator record is reset, so a throw in between can
             * leave a new person holding the old one's address and "already
             * emailed" date, and the next send would go to the previous
             * teacher. Asked of what is actually stored now, because a throw
             * from the UPDATE itself wrote nothing — and resetting on that
             * would destroy a confirmed address over a lock timeout. */
            error_log('collab rename: ' . $e->getMessage());
            try {
                $after = cgGetApplication($cid);
                if ($after && cgCollaboratorSetChanged($was, (string)$after['collaborator_name'])) {
                    cgResetCollabNotice($cid);
                }
            } catch (\Throwable $e2) { /* nothing more to be done here */ }
            $res = ['changed' => [], 'material' => false, 'failed' => true];
        }
        /* collaborator_name is a material field, so cgApplyEdit stamps the
         * application "changed after it was approved" — which the applicant
         * sees, for ever, because somebody fixed their capitalisation. Only
         * restored when it was not already set and nobody was taken off: a
         * real change of person is a real material change. */
        if (!empty($res['changed']) && !$changedWho && !$wasFlagged) {
            cgUnflagChangedAfterOk($cid);
        }
        if (!empty($res['failed'])) {
            $notice = 'Something went wrong saving that. The name may have changed anyway — '
                    . 'reload and check it, and check who is down to be emailed.';
            $apps = cgGetApplications($year);
        } elseif (!$res['changed']) {
            $notice = 'That is the name already on it.';
        } else {
            $notice = 'Collaborator is now ' . $newName . '.';
            /* Gated on the same comparison cgApplyEdit() uses to decide
             * whether this is a different person. Fixing "pat smith" to "Pat
             * Smith" resets nothing and still reaches the right teacher, so
             * raising the alarm on it is noise of the kind that teaches you
             * to ignore the alarm. */
            if ($changedWho) {
                if (!empty($app['collab_notified_at'])) {
                    $notice .= ' ' . $was . ' was emailed on '
                             . date('M j', strtotime((string)$app['collab_notified_at']))
                             . ' and that cannot be unsent.';
                }
                /* The confirmed address went with the old name — kept, it
                 * would write "a day is booked against your name" to entirely
                 * the wrong teacher. Said out loud, because the panel will now
                 * ask for it again and an admin who was not told would read
                 * that as the page losing their work. */
                $cleared = [];
                if (trim((string)($app['collaborator_email'] ?? '')) !== '') $cleared[] = 'the address';
                // The waiver and the dispute were decisions about the person
                // who was named before, and the reset takes them too. Gone
                // without a word, a recorded "we chose not to write to them"
                // looks like the page lost it.
                if (!empty($app['collab_waived_at']))   $cleared[] = 'the decision not to write';
                if (!empty($app['collab_disputed_at'])) $cleared[] = 'their objection';
                if ($cleared) {
                    $last = array_pop($cleared);
                    $notice .= ' Cleared with the old name: '
                             . ($cleared ? implode(', ', $cleared) . ' and ' . $last : $last) . '.';
                }
            }
            cgCachesReset();
            $apps = cgGetApplications($year);
        }
    }
}

// Folding one application under another, and undoing it. Never deletes: the
// second teacher applied and was approved, and that record is what says they
// have used the fund this year.
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($_POST['action'] ?? '', ['collab-fold', 'collab-unfold'], true)) {
    csrfCheck();
    $dupId  = (int)($_POST['app_id'] ?? 0);
    $intoId = (int)($_POST['into_id'] ?? 0);
    $dup    = $dupId ? cgGetApplication($dupId) : null;

    if (!$dup) {
        $notice = 'Could not find that application.';
    } elseif ($_POST['action'] === 'collab-unfold') {
        $why = cgSetDuplicateOf($dupId, null);
        $notice = $why === ''
            ? 'Application #' . $dupId . ' is its own collaboration again, and will be costed.'
            : $why;
    } else {
        // The refusal says which rule was hit. "Those cannot be folded" sent
        // someone looking for a reason the page already knew.
        $why = cgSetDuplicateOf($dupId, $intoId);
        $notice = $why === ''
            ? 'Application #' . $dupId . ' is folded under #' . $intoId
              . ' — one collaboration, costed once. The days were already counted once each.'
            : $why;
    }
    $apps = cgGetApplications($year);
}

// ── Status updates ────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['app_id'])
    && in_array($_POST['action'] ?? '', ['approved', 'declined', 'waitlisted', 'pending'], true)) {
    csrfCheck();
    $id     = (int)$_POST['app_id'];
    $action = $_POST['action'];
    $notes  = trim($_POST['admin_notes'] ?? '');
    $lockedApp = cgGetApplication($id);

    // Blank or absent falls back to what was asked for, so the button still works
    // without touching the box.
    $grantDays = null;
    $refused   = '';
    $grantMap  = null;   // date => part granted, 0 for a date not granted
    if ($action === 'approved') {
        $asked = cgGetApplication($id);
        $listed = $asked ? cgAppDayParts($asked) : [];
        if (!empty($_POST['grant_by_date']) && $listed) {
            /* One choice per date, so the part granted is tied to the day it
             * falls on. Every date's decision is kept, "not granted" included,
             * apart from what the applicant asked: reopening the application
             * has to show what was decided, and re-approving it unchanged must
             * not quietly grant the date that was turned down. */
            $grantMap = [];
            foreach ($listed as $d => $askedPart) {
                $raw = (string)($_POST['grant'][$d] ?? cgFmtDays($askedPart));
                if ($raw === '0') { $grantMap[$d] = 0.0; continue; }
                $v = cgPartValue($raw);
                if ($v === null) { $refused = 'Choose how much of ' . date('D M j', strtotime($d)) . ' to grant.'; break; }
                $grantMap[$d] = $v;
            }
            $grantDays = cgSumParts($grantMap);
            if (!$refused && $grantDays <= 0) $refused = 'No date is granted. Decline it instead, or grant at least one.';
        } else {
            // An application with no dates: a number is all there is.
            $raw       = trim((string)($_POST['days_approved'] ?? ''));
            $grantDays = $raw === '' ? (float)($asked['days_requested'] ?? 1) : cgParseDays($raw);
            if ($grantDays === null) {
                // Refused rather than rounded: quietly turning 0.666 into 0.67
                // or 1 changes what somebody is charged without telling them.
                $refused = '"' . $raw . '" is not a number of days to grant — e.g. 0.75, or 0.6 for a morning.';
            }
        }
        if (!$refused && $grantDays > CG_DAY_CAP + 0.001) {
            $refused = 'One grant carries at most ' . CG_DAY_CAP . ' days.';
        }
    }
    if ($lockedApp && cgDecisionLocked($lockedApp)) {
        $refused = 'The release days on that grant have passed, so its decision is closed.';
    }
    if ($refused !== '') {
        $notice = $refused;
    } else {
    cgUpdateStatus($id, $action, $member['email'], $notes, $grantDays, $grantMap);

    if ($action === 'approved') {
        $target = cgGetApplication($id);
        // Assembled after the sends, not before: seeding this with "email sent
        // to the applicant" stated as fact something suppression or a mail
        // failure was about to contradict two lines further down.
        $collabMsg = $applicantMsg = '';
        if ($target) {
            // The collaborator first, so the applicant's email can say truthfully
            // whether we reached them — but never at the cost of the approval
            // itself. The status is already committed; a throw here would leave
            // the grant approved, the applicant untold and a 500 on screen.
            try {
                $collab = cgSendCollaboratorEmail($target);
            } catch (\Throwable $e) {
                error_log('collab notify: ' . $e->getMessage());
                $collab = ['sent' => false, 'why' => 'Something went wrong sending it.'];
            }
            if (!empty($target['collaborator_name']) && !empty($target['has_collaborator'])) {
                if ($collab['sent']) {
                    $collabMsg = ' ' . $target['collaborator_name'] . ' has been emailed.';
                } elseif (!empty($target['collab_waived_at'])) {
                    // Deliberately not emailed. Reporting that as a failure, and
                    // pointing at a panel row that is hidden precisely because
                    // of the decision, reads as something gone wrong.
                    $collabMsg = ' ' . $target['collaborator_name'] . ' was not emailed — it was '
                             . 'decided on '
                             . date('M j', strtotime((string)$target['collab_waived_at']))
                             . ' not to write to them.';
                } elseif (!empty($target['collab_notified_at'])) {
                    // Re-approving to change the day count is a normal thing to
                    // do. Reporting it as a failure, with a pointer to a panel
                    // row that does not exist, reads as something gone wrong.
                    $collabMsg = ' ' . $target['collaborator_name'] . ' was already emailed on '
                             . date('M j', strtotime((string)$target['collab_notified_at']))
                             . ' — use "Send again" on the application if the details have changed.';
                } elseif (cgEmailSuppressed(cgCollaboratorAddress($target)['email'],
                                            (string)$target['collaborator_name'],
                                            (int)($target['school_year'] ?? 0))) {
                    // Its own branch, not the failure one below: "add an address
                    // and send it" is advice that cannot work, pointing at a
                    // panel row deliberately not there.
                    $collabMsg = ' ' . $target['collaborator_name'] . ' was not emailed — the cap '
                             . 'does not apply to them, so the grant does not write to them.';
                } else {
                    $collabMsg = ' We could not email ' . $target['collaborator_name']
                             . ' — ' . lcfirst($collab['why'])
                             . ' Add an address below and send it.';
                }
            }
            try {
                cgSendApprovalEmail(cgGetApplication($id) ?: $target);
                /* Said out loud. The grant writes nothing at all to someone the
                 * cap does not apply to, so this approval reaches them only if
                 * somebody tells them — and an admin who was not told that
                 * would reasonably assume it had been sent. */
                $applicantMsg = cgEmailSuppressed($target['applicant_email'] ?? '',
                                                  (string)$target['applicant_name'],
                                                  (int)($target['school_year'] ?? 0))
                    ? ' ' . $target['applicant_name'] . ' was not emailed — the cap does not '
                      . 'apply to them, so the grant does not write to them. Tell them yourself.'
                    : ' The applicant has been emailed.';
            } catch (\Throwable $e) {
                error_log('approval email: ' . $e->getMessage());
                $applicantMsg = ' The applicant\'s own email did not send — check the mail settings.';
            }
        }
        $notice = 'Application approved.' . $applicantMsg . $collabMsg;
    } else {
        $notice = 'Status updated to ' . ucfirst($action) . '.';
    }
    }
    // Refresh apps after update
    $apps = cgGetApplications($year);
}

// ── Internal notes on their own ───────────────────────────────────────────
// Writes the note and nothing else: approving again just to keep a note would
// email the applicant again.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_notes') {
    csrfCheck();
    $target = cgGetApplication((int)($_POST['app_id'] ?? 0));
    if (!$target) {
        $notice = 'Could not find that application.';
    } else {
        cgSaveNotes((int)$target['id'], trim((string)($_POST['admin_notes'] ?? '')));
        $notice = 'Notes saved on ' . $target['applicant_name'] . "'s application.";
        $apps = cgGetApplications($year);
    }
}

// ── Follow-through: Atrieve and the district invoice ──────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'fulfilment') {
    csrfCheck();
    $id = (int)($_POST['app_id'] ?? 0);
    // Every line is always submitted, so the set is always applied: a figure
    // records one, an emptied box clears it back to "not recorded", and a line
    // with both boxes emptied is removed.
    $nums   = array_values((array)($_POST['invoice_number'] ?? []));
    $costs  = array_values((array)($_POST['release_cost'] ?? []));
    $people = array_values((array)($_POST['inv_person'] ?? []));
    $lines  = [];
    foreach ($nums as $i => $n) {
        $lines[] = ['person' => (string)($people[$i] ?? ''), 'invoice_number' => (string)$n,
                    'amount' => (string)($costs[$i] ?? '')];
    }
    $err = cgSetFulfilment($id, $lines, $member['email'], !empty($_POST['inv_blind']));
    $notice = $err === '' ? 'Saved.' : $err;

    /* "Same person as …": a misspelled name on the grant is the teacher next
     * to it. After the figures, so a cost typed on the misspelled row in the
     * same save moves across with it. */
    $merges = array_values((array)($_POST['inv_merge'] ?? []));
    if ($err === '' && array_filter($merges, 'strlen')) {
        $mApp    = cgGetApplication($id);
        $mFolded = $mApp ? array_values(array_filter(cgGetApplications((int)$mApp['school_year']),
                       fn($x) => (int)($x['duplicate_of'] ?? 0) === $id)) : [];
        $mPeople = $mApp ? cgGrantPeopleDetail($mApp, $mFolded) : [];
        $done = [];
        foreach ($merges as $i => $to) {
            $to   = trim((string)$to);
            $from = trim((string)($people[$i] ?? ''));
            if ($to === '' || $from === '') continue;
            $src = null;
            $tgt = false;
            foreach ($mPeople as $mp) {
                if (cgNameKey($mp['name']) === cgNameKey($from)) $src = $mp;
                if (cgNameKey($mp['name']) === cgNameKey($to))   $tgt = true;
            }
            // Only a name nobody can identify, merged into someone on this grant.
            if (!$src || $src['known'] || !$src['from'] || !$tgt) continue;
            if (cgMergeGrantPerson($id, $src['from'], $from, $to, $member['email']) > 0) {
                $done[] = $from . ' is ' . $to;
            }
        }
        if ($done) $notice = 'Saved. Merged: ' . implode('; ', $done) . '.';
    }
    $apps   = cgGetApplications($year);
}

// ── Reading a district invoice ────────────────────────────────────────────
// The upload is read and deleted in the same request: Cody keeps the
// original, and the invoice names every teacher released that month, not
// only the grant ones. What is shown back is the reading and its matches;
// nothing is written until the matches are confirmed below.
$cgInvReview = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'invoice-read') {
    csrfCheck();
    $f   = $_FILES['invoice'] ?? null;
    $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
    if (!$f || $err !== UPLOAD_ERR_OK) {
        $notice = $err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE
            ? 'That file is larger than the server accepts.' : 'No invoice was received.';
    } elseif ($f['size'] > 20 * 1024 * 1024) {
        $notice = 'That file is too large — 20 MB at most.';
    } else {
        $mime = (string)@mime_content_type($f['tmp_name']);
        $ok = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        if (!in_array($mime, $ok, true)) {
            $notice = 'Upload the invoice as a PDF or a photo.';
            @unlink($f['tmp_name']);
        } else {
            try {
                $read = cgReadInvoiceFile($f['tmp_name'], $mime);
            } finally {
                @unlink($f['tmp_name']);   // read once, never kept
            }
            if (isset($read['error'])) $notice = $read['error'];
            else $cgInvReview = cgMatchInvoice($read);
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'invoice-apply') {
    csrfCheck();
    $picks = [];
    foreach ((array)($_POST['pick'] ?? []) as $i) {
        $i = (int)$i;
        $app_id = (int)($_POST['pick_app'][$i] ?? 0);
        $person = (string)($_POST['pick_person'][$i] ?? '');
        // A tie between grants is settled by the dropdown: "id|person".
        $choice = (string)($_POST['pick_target'][$i] ?? '');
        if ($choice !== '' && strpos($choice, '|') !== false) {
            [$app_id, $person] = explode('|', $choice, 2);
            $app_id = (int)$app_id;
        } elseif (isset($_POST['pick_target'][$i])) {
            continue;   // a tie left unchosen saves nothing
        }
        $picks[] = ['app_id' => $app_id, 'person' => $person,
                    'invoice_number' => (string)($_POST['pick_inv'][$i] ?? ''),
                    'date' => (string)($_POST['pick_date'][$i] ?? ''),
                    'cost' => (string)($_POST['pick_cost'][$i] ?? '')];
    }
    if (!$picks) {
        $notice = 'Nothing was ticked, so nothing was saved.';
    } else {
        $res = cgApplyInvoiceMatches($picks, $member['email']);
        $notice = $res['saved'] ? 'Saved ' . $res['saved'] . ' cost' . ($res['saved'] === 1 ? '' : 's') . ' from the invoice.' : 'Nothing was saved.';
        if ($res['skipped']) $notice .= ' ' . $res['skipped'] . ' already on the grant ' . ($res['skipped'] === 1 ? 'was' : 'were') . ' left as ' . ($res['skipped'] === 1 ? 'it was' : 'they were') . '.';
        if ($res['errors']) $notice .= ' ' . implode(' ', $res['errors']);
    }
    $apps = cgGetApplications($year);
}

// ── A grant that never came through the form ──────────────────────────────
// Filed under the year of its dates and approved as it goes in, so a past
// grant counts against that year's days. Sent to that year's list after, so
// it can be seen where it landed.
$cgAddForm = null;   // what was typed, kept when it is refused
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add-grant') {
    csrfCheck();
    $cgAddForm = [
        'applicant_name'     => (string)($_POST['applicant_name'] ?? ''),
        'applicant_email'    => (string)($_POST['applicant_email'] ?? ''),
        'collaborator_name'  => (string)($_POST['collaborator_name'] ?? ''),
        'collaborator_email' => (string)($_POST['collaborator_email'] ?? ''),
        'dates'              => array_values((array)($_POST['dates'] ?? [])),
        'parts'              => array_values((array)($_POST['parts'] ?? [])),
        'notes'              => (string)($_POST['notes'] ?? ''),
    ];
    $res = cgAddManualGrant($cgAddForm, $member['email']);
    if (isset($res['id'])) {
        header('Location: collab-grant-admin.php?view=all&year=' . (int)$res['year']
             . '&added=' . (int)$res['id'] . '#app-' . (int)$res['id']);
        exit;
    }
    $notice = $res['error'];
}
if (!$notice && isset($_GET['added'])) {
    $added = cgGetApplication((int)$_GET['added']);
    if ($added) {
        $notice = 'Added ' . $added['applicant_name'] . "'s grant to "
                . (int)$added['school_year'] . '–' . ((int)$added['school_year'] + 1) . '.';
    }
}

/*
 * Reviewing applications and chasing paperwork are different jobs on different
 * days, and they used to be stacked in one list. 'review' is pending only —
 * what you open on meeting night; 'followup' is approved grants still missing
 * an Atrieve confirmation, an invoice number or a cost; 'all' is everything.
 */
$view = $_GET['view'] ?? 'review';
if (!in_array($view, ['review', 'followup', 'all', 'print', 'read'], true)) $view = 'review';
if ($view === 'read') $view = 'print';    // the old toggle's name, still linked from bookmarks

/*
 * Applications folded under another as the same collaboration.
 *
 * Held aside rather than thrown away: the teacher did apply and the
 * Executive did approve it, so the record stays and is shown on the
 * application it duplicates. It comes out of the list, the count and the
 * follow-up queue, because there is one collaboration to invoice, one
 * Atrieve absence and one cost — chasing paperwork for the second copy is
 * chasing something that will never exist.
 *
 * The days are untouched by this: the ledger counts each teacher's dates
 * once whether or not anything is folded, and dropping a duplicate there
 * would lose a collaborator the primary does not name.
 */
$foldedUnder = [];
foreach ($apps as $a) {
    if (!empty($a['duplicate_of'])) $foldedUnder[(int)$a['duplicate_of']][] = $a;
}
$allApps = $apps;   // including the folded ones; the CSV exports from this
$apps = array_values(array_filter($apps, fn($a) => empty($a['duplicate_of'])));

// Each application's invoice lines, read once for the page.
$invLines = cgInvoiceLinesFor($allApps);
$invBlind = cgInvoiceReadFailed();

/** Approved, but the district paperwork is not finished — including a
 *  half-filled invoice line, or someone on the grant with none. */
$cgNeedsFollowUp = function (array $a) use ($invLines, $foldedUnder): bool {
    // No Atrieve tick of its own: an invoice for the release means it was
    // booked. cgSetFulfilment() stamps it from the lines.
    if ($a['status'] !== 'approved') return false;
    $billable = cgGrantPeople($a, $foldedUnder[(int)$a['id']] ?? []);
    $lines    = $invLines[(int)$a['id']] ?? [];
    // Everyone on it uncapped: there is nothing to bill.
    if (!$billable) return cgInvoicingOpen($lines, []);
    return trim((string)($a['invoice_number'] ?? '')) === ''
        || ($a['release_cost'] ?? null) === null
        || cgInvoicingOpen($lines, $billable);
};
/*
 * Built from every application, folded or not.
 *
 * Folding is a decision about the money, and the money only matters once an
 * application is approved — but a pending one still needs deciding. Taken out
 * of the review queue as well it had no card and no status buttons anywhere,
 * so it could never be approved or declined and simply sat there, invisible
 * and undecided, which is worse than being costed twice.
 */
$pendingApps  = array_values(array_filter($allApps, fn($a) => $a['status'] === 'pending'));
$followUpApps = array_values(array_filter($apps, $cgNeedsFollowUp));
$shownApps    = $view === 'review' ? $pendingApps
              : ($view === 'followup' ? $followUpApps : $apps);
/**
 * A decision that can no longer be changed: made, and every release date it
 * covers is past. Approving, declining or waitlisting then would rewrite what
 * already happened in a classroom. A pending application stays open whatever
 * its dates — deciding one late is still deciding it.
 */
function cgDecisionLocked(array $a): bool {
    if (($a['status'] ?? 'pending') === 'pending') return false;
    $d = cgReleaseDates($a);
    return $d && end($d) < date('Y-m-d');
}

/** The dates a grant releases someone: the granted ones once approved (a
 *  date turned down is not a release), otherwise the ones asked for. */
function cgReleaseDates(array $a): array {
    $d = ($a['status'] ?? '') === 'approved' ? array_keys(cgAppDateWeights($a)) : [];
    if (!$d) $d = cgAppDatesLoose($a);
    sort($d);
    return $d;
}
// 'print' is the plain read-through for a meeting; everything else is workable.
$cgReadOnly   = ($view === 'print');

$statusColour = [
    'pending'    => ['bg' => '#fffbeb', 'border' => '#fde68a', 'text' => '#92400e', 'label' => 'Pending'],
    'approved'   => ['bg' => '#f0f9f3', 'border' => '#b3d9bf', 'text' => '#1a5c2e', 'label' => 'Approved'],
    'declined'   => ['bg' => '#fef2f2', 'border' => '#fecaca', 'text' => '#991b1b', 'label' => 'Declined'],
    'waitlisted' => ['bg' => '#eff6ff', 'border' => '#bfdbfe', 'text' => '#1e40af', 'label' => 'Waitlisted'],
];

/*
 * Counted per teacher, not per application.
 *
 * Adding up the applications answered neither question anyone asks of this
 * card. It left out the collaborators, who are released on the same days and
 * whose coverage the local pays for just as much — so the figure sat under the
 * release cost beside it understating what that cost bought. And where one
 * collaboration had been entered twice, by the lead and again by a
 * collaborator, it counted the same three days a second time.
 *
 * The ledger already answers this properly: every teacher, each day once.
 */
$personDays        = cgYearPersonDays($year);
$totalDaysApproved = $personDays['approved'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="site-root" content="../">
  <title>Collaboration Grant — Admin Review</title>
  <link rel="stylesheet" href="../css/style.css?v=<?= @filemtime(__DIR__ . '/../css/style.css') ?>">
  <link rel="icon" href="../favicon.ico">
  <style>
    body { background: var(--off-white); }

    .admin-wrap {
      max-width: 1000px;
      margin: 0 auto;
      padding: calc(var(--hdr-h) + 2rem) 1.5rem 3rem;
    }
    .admin-title {
      font-size: 1.6rem;
      font-weight: 800;
      color: var(--primary);
      margin-bottom: .25rem;
    }
    .admin-sub {
      font-size: .9rem;
      color: var(--gray-500);
      margin-bottom: 1.5rem;
    }

    /* ── Top toolbar ── */
    /* Every control in the bar is the same height, border and type, so tabs,
       the year picker and the buttons read as one row. */
    .admin-toolbar {
      --tb-h: 38px;
      display: flex;
      align-items: center;
      gap: .6rem;
      flex-wrap: wrap;
      margin-bottom: 1.5rem;
    }
    .tb-actions { display: flex; gap: .6rem; flex-wrap: wrap; margin-left: auto; }
    .view-toggle {
      display: flex;
      height: var(--tb-h);
      box-sizing: border-box;
      border: 1.5px solid var(--border);
      border-radius: 8px;
      overflow: hidden;
      background: var(--white);
    }
    .view-toggle a {
      display: flex;
      white-space: nowrap;
      align-items: center;
      padding: 0 1rem;
      font-size: .83rem;
      font-weight: 600;
      color: var(--gray-500);
      text-decoration: none;
      border-right: 1px solid var(--border);
      transition: background .15s, color .15s;
    }
    .view-toggle a:last-child { border-right: none; }
    .view-toggle a.active { background: var(--primary); color: #fff; }
    .view-toggle a:not(.active):hover { background: var(--off-white); color: var(--primary); }

    .export-btn {
      display: inline-flex;
      align-items: center;
      gap: .4rem;
      height: var(--tb-h);
      box-sizing: border-box;
      padding: 0 1rem;
      font-family: inherit;
      cursor: pointer;
      white-space: nowrap;
      background: var(--white);
      border: 1.5px solid var(--border);
      border-radius: 8px;
      font-size: .83rem;
      font-weight: 600;
      color: var(--gray-600);
      text-decoration: none;
      transition: border-color .15s, color .15s;
    }
    .export-btn:hover { border-color: var(--primary); color: var(--primary); }
    .export-btn svg { width: 14px; height: 14px; }
    .export-btn.is-primary { background: var(--primary); border-color: var(--primary); color: #fff; }
    .export-btn.is-primary:hover, .export-btn.is-primary:focus { filter: brightness(1.12);
        border-color: var(--primary); color: #fff; opacity: 1; }

    /* ── Summary cards ── */
    .summary-row {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
      gap: 1rem;
      margin-bottom: 1.5rem;
    }
    .summary-card {
      background: var(--white);
      border: 1.5px solid var(--border);
      border-radius: var(--radius);
      padding: .9rem 1.4rem;
      min-width: 140px;
    }
    .summary-card .val {
      font-size: 1.7rem;
      font-weight: 800;
      color: var(--primary);
      line-height: 1.1;
    }
    .summary-card .lbl {
      font-size: .76rem;
      color: var(--gray-500);
      margin-top: .2rem;
    }

    .notice {
      background: #f0f9f3;
      border: 1.5px solid #b3d9bf;
      border-radius: 8px;
      padding: .85rem 1.1rem;
      font-size: .9rem;
      color: #1a5c2e;
      margin-bottom: 1.5rem;
    }

    /* ══ Reading a district invoice ══════════════════════════ */
    .cg-inv-upload { display:flex; flex-wrap:wrap; align-items:center; gap:.6rem; margin:0 0 1rem;
                     font-size:.86rem; color:var(--gray-600); }
    .cg-inv-upload label { display:flex; align-items:center; gap:.5rem; font-weight:600; }
    .cg-inv-review { border:1.5px solid var(--border); border-radius:var(--radius); background:var(--white);
                     padding:1rem 1.1rem; margin-bottom:1.25rem; }
    .cg-inv-head { font-size:.86rem; color:var(--gray-600); display:grid; gap:.25rem; margin-bottom:.75rem; }
    .cg-inv-adj { display:inline-block; margin-left:.4rem; color:#92400e; }
    .cg-inv-none { margin:0; font-size:.88rem; color:var(--gray-500); }
    .cg-inv-table { width:100%; border-collapse:collapse; font-size:.86rem; }
    .cg-inv-table th { text-align:left; font-size:.72rem; text-transform:uppercase; letter-spacing:.05em;
                       color:var(--gray-500); padding:.35rem .5rem; border-bottom:1px solid var(--border); }
    .cg-inv-table td { padding:.45rem .5rem; border-bottom:1px solid var(--border); vertical-align:middle; }
    .cg-inv-why { display:block; font-size:.76rem; color:#92400e; margin-top:.15rem; }
    .cg-inv-foot { display:flex; flex-wrap:wrap; align-items:center; gap:.75rem; margin-top:.8rem; font-size:.82rem; }
    @media (max-width: 640px) { .cg-inv-review { overflow-x:auto; } }

    /* ══ ALL — one line a grant ══════════════════════════════ */
    .cg-grid-wrap { overflow-x: auto; border: 1.5px solid var(--border); border-radius: var(--radius);
                    background: var(--white); }
    .cg-grid { width: 100%; border-collapse: collapse; font-size: .88rem; }
    .cg-grid th { text-align: left; padding: 0; border-bottom: 1.5px solid var(--border);
                  background: var(--off-white); white-space: nowrap; }
    .cg-grid-sort { all: unset; box-sizing: border-box; display: block; width: 100%; cursor: pointer;
                    padding: .6rem .75rem; font-size: .74rem; font-weight: 800; letter-spacing: .05em;
                    text-transform: uppercase; color: var(--gray-500); }
    .cg-grid-sort:hover, .cg-grid-sort:focus-visible { color: var(--primary); }
    .cg-grid td { padding: .55rem .75rem; border-bottom: 1px solid var(--border); vertical-align: middle; }
    .cg-grid-line { cursor: pointer; }
    .cg-grid-line:hover td, .cg-grid-item.is-open .cg-grid-line td { background: var(--off-white); }
    .cg-grid-name { all: unset; cursor: pointer; font-weight: 700; color: var(--text); }
    .cg-grid-name:focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; }
    .cg-grid-none { color: var(--gray-400); }
    .cg-grid-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .cg-grid-detail > td { padding: .75rem; background: var(--off-white); }
    /* Costs first in an opened line; the application and decision fold. */
    .cg-grid .app-card-body { display: flex; flex-direction: column; }
    .cg-grid .app-action-form.fulfil { order: -1; margin-top: 0 !important; border-top: 0; padding-top: 0; }
    .cg-fold { border-top: 1px solid var(--border); padding: .55rem 0; }
    .cg-fold > summary { cursor: pointer; font-size: .82rem; font-weight: 700; color: var(--gray-600);
                         list-style-position: inside; }
    .cg-fold > summary:hover { color: var(--primary); }
    .cg-fold-body { padding-top: .6rem; }
    .cg-closed { margin: .5rem 0; font-size: .86rem; color: var(--gray-600); }
    /* The line above already says who, the status and the costing; the card
       keeps only its school · position · days · applied line, and is opened
       from the table line rather than toggled. */
    .cg-grid .app-card-head { cursor: default; padding: .6rem 1.25rem 0; }
    .cg-grid .app-card-head:hover { background: none; }
    .cg-grid .app-card-head .app-name, .cg-grid .app-card-head .app-status-badge,
    .cg-grid .app-card-head .cg-costed, .cg-grid .app-card-chevron { display: none; }

    /* ══ REVIEW VIEW — accordion cards ══════════════════════ */
    .app-list { display: flex; flex-direction: column; gap: 1rem; }

    .app-card {
      background: var(--white);
      border: 1.5px solid var(--border);
      border-radius: var(--radius);
      overflow: hidden;
    }
    .app-card-head {
      display: flex;
      justify-content: space-between;
      align-items: center;
      padding: 1rem 1.25rem;
      cursor: pointer;
      gap: 1rem;
      flex-wrap: wrap;
    }
    .app-card-head:hover { background: var(--off-white); }
    .app-name { font-weight: 700; color: var(--text); font-size: .97rem; }
    .app-meta { font-size: .82rem; color: var(--gray-500); margin-top: .15rem; }
    .app-status-badge {
      font-size: .75rem;
      font-weight: 700;
      padding: .25rem .7rem;
      border-radius: 20px;
      border: 1px solid;
      white-space: nowrap;
    }
    .app-card-chevron {
      color: var(--gray-400);
      transition: transform .2s;
      flex-shrink: 0;
    }
    .app-card.open .app-card-chevron { transform: rotate(180deg); }

    .app-card-body {
      display: none;
      border-top: 1px solid var(--border);
      padding: 1.25rem;
    }
    .app-card.open .app-card-body { display: block; }

    .app-detail-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
      /* start, not stretch: one tall cell used to set the height of every
         short one beside it. */
      align-items: start;
      gap: .6rem 1.25rem;
      margin-bottom: .9rem;
    }
    .app-detail-item .dl { color: var(--gray-400); font-size: .74rem; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; margin-bottom: .15rem; }
    .app-detail-item .dd { color: var(--text); font-size: .88rem; font-weight: 500; }

    /* ── The decision, as one block ───────────────────────────────
       Everything needed to say yes or no, together and visibly apart
       from the reading above it. */
    .cg-decision { background: var(--off-white); border: 1px solid var(--border);
      border-radius: 10px; padding: 1rem 1.1rem; margin-top: 1.25rem; }
    .cg-decision .app-action-form { margin: 0; }
    .cg-decision .btn-approve { font-size: .92rem; padding: .55rem 1.1rem; }

    /* One line per person, scannable rather than read. */
    .cg-standing { display: flex; align-items: center; gap: .45rem; flex-wrap: wrap;
      font-size: .85rem; margin-bottom: .3rem; }
    .cg-standing-who { font-weight: 700; color: var(--gray-800); }
    .cg-standing-role { font-size: .72rem; text-transform: uppercase; letter-spacing: .04em;
      color: var(--gray-400); font-weight: 700; }
    .cg-standing-days { color: var(--gray-600); font-weight: 600; }
    .cg-standing-days.over { color: #991b1b; }
    .cg-standing-foot { font-size: .78rem; color: var(--gray-500); margin-top: .2rem; }
    .cg-tag { font-size: .7rem; font-weight: 700; padding: .1rem .45rem; border-radius: 999px;
      background: var(--gray-100); color: var(--gray-600); white-space: nowrap; }
    .cg-tag.over  { background: #fef2f2; color: #991b1b; }
    .cg-tag.good  { background: #f0fdf4; color: #166534; }
    .cg-tag.approx{ background: #fffbeb; color: #92400e; cursor: help; }
    .cg-linkbtn { background: none; border: 0; padding: 0; font: inherit; font-size: .76rem;
                  font-weight: 700; color: var(--primary); text-decoration: underline;
                  cursor: pointer; margin-left: .15rem; }

    /* ── The things you need twice a term ─────────────────────── */
    .cg-grant-dates { border: 0; padding: 0; margin: 0 0 .6rem; max-width: 320px; }
    .cg-grant-dates legend { font-size: .85rem; font-weight: 600; color: var(--gray-600); padding: 0;
                             margin-bottom: .3rem; }
    .cg-grant-dates label { display: flex; align-items: center; justify-content: space-between;
                            gap: .6rem; font-size: .86rem; margin: .25rem 0; }
    .cg-field-note { display: block; font-weight: 400; font-size: .76rem;
      color: var(--gray-500); margin-top: .25rem; }
    .cg-followup-hint { font-size: .82rem; color: var(--gray-500); margin: .9rem 0 0; }
    .app-more { margin-top: .9rem; }
    .app-more > summary { cursor: pointer; font-size: .82rem; font-weight: 600;
      color: var(--gray-500); list-style: none; padding: .3rem 0; }
    .app-more > summary::-webkit-details-marker { display: none; }
    .app-more > summary::before { content: '+ '; font-weight: 800; }
    .app-more[open] > summary::before { content: '\2212 '; }
    .app-more > summary:hover { color: var(--primary); }
    .app-more-body { font-size: .85rem; padding: .25rem 0 .25rem .9rem;
      border-left: 2px solid var(--border); }
    .app-more-body p { margin: 0 0 .5rem; }
    .app-more-note { color: var(--gray-400); }
    .app-more-btn { border: 1px solid var(--border); background: #fff; color: var(--gray-700);
      font-size: .82rem; padding: .3rem .7rem; }

    .app-text-label {
      font-size: .74rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: .04em;
      color: var(--gray-400);
      margin-bottom: .35rem;
    }
    .app-text-block {
      background: var(--off-white);
      border: 1px solid var(--border);
      border-radius: 6px;
      padding: .85rem 1rem;
      font-size: .9rem;
      color: var(--gray-700);
      line-height: 1.65;
      margin-bottom: .85rem;
      white-space: pre-wrap;
    }

    .app-action-form {
      border-top: 1px solid var(--border);
      padding-top: 1.1rem;
      margin-top: 1rem;
      display: flex;
      flex-direction: column;
      gap: .75rem;
    }
    .app-action-form textarea {
      border: 1.5px solid var(--gray-200);
      border-radius: 8px;
      padding: .65rem .9rem;
      font-size: .88rem;
      font-family: inherit;
      width: 100%;
      resize: vertical;
    }
    .app-action-form textarea:focus {
      outline: none;
      border-color: var(--primary);
      box-shadow: 0 0 0 3px rgba(26,107,53,.1);
    }
    .cg-year-pick { display: flex; align-items: center; gap: .4rem; margin: 0; }
    .cg-year-pick label { font-size: .74rem; font-weight: 700; text-transform: uppercase;
        letter-spacing: .04em; color: var(--gray-500); }
    .cg-year-pick select { font: inherit; font-size: .83rem; font-weight: 600; color: var(--gray-600);
        height: var(--tb-h); box-sizing: border-box; padding: 0 .75rem;
        border: 1.5px solid var(--border); border-radius: 8px; background: var(--white); cursor: pointer; }
    .cg-year-pick select:hover { border-color: var(--primary); }
    .cg-edit-link { font-size: .74rem; font-weight: 700; color: var(--primary);
        text-decoration: none; margin-left: .45rem; border-bottom: 1px solid transparent; }
    .cg-edit-link:hover { border-bottom-color: var(--primary); }
    .app-action-btns { display: flex; gap: .6rem; flex-wrap: wrap; }
    .app-action-btns .btn {
      padding: .5rem 1.1rem;
      border-radius: 7px;
      font-size: .85rem;
      font-weight: 600;
      cursor: pointer;
      transition: background .15s;
    }
    .btn-approve  { background: var(--primary); color: #fff; border: none; }
    .btn-approve:hover  { background: #155a2a; }
    /* A link wearing the row's button, so it lines up with the real buttons
       beside it rather than looking like text that wandered in. */
    .btn-edit { background: #fff; color: var(--primary); border: 1px solid var(--primary);
      text-decoration: none; display: inline-flex; align-items: center; }
    .btn-edit:hover { background: var(--accent); }
    .btn-decline  { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
    .btn-decline:hover  { background: #fee2e2; }

    /* ══ READ VIEW — full expanded list ═════════════════════ */
    .read-list { display: flex; flex-direction: column; gap: 2.5rem; }

    .read-card {
      background: var(--white);
      border: 1.5px solid var(--border);
      border-radius: var(--radius);
      overflow: hidden;
    }
    .read-card-head {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      padding: 1.1rem 1.4rem .9rem;
      background: var(--off-white);
      border-bottom: 1px solid var(--border);
      gap: 1rem;
      flex-wrap: wrap;
    }
    .read-card-head h3 {
      font-size: 1rem;
      font-weight: 800;
      color: var(--primary);
      margin: 0 0 .2rem;
    }
    .read-card-head .rc-meta {
      font-size: .82rem;
      color: var(--gray-500);
    }
    .read-card-body { padding: 1.25rem 1.4rem; }

    .read-facts {
      display: flex;
      flex-wrap: wrap;
      gap: .5rem 1.5rem;
      margin-bottom: 1.25rem;
      padding-bottom: 1rem;
      border-bottom: 1px solid var(--gray-100);
    }
    .read-fact { font-size: .85rem; color: var(--gray-600); }
    .read-fact strong { color: var(--text); }

    .read-section-label {
      font-size: .72rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: .05em;
      color: var(--gray-400);
      margin: 1rem 0 .35rem;
    }
    .read-text {
      font-size: .92rem;
      color: var(--gray-700);
      line-height: 1.7;
      white-space: pre-wrap;
    }

    .cg-add { background: var(--white); border: 1.5px solid var(--border); border-radius: var(--radius);
              padding: 1.1rem 1.4rem; margin-bottom: 1.5rem; }
    .cg-add[hidden] { display: none; }
    .cg-add-title { font-weight: 700; color: var(--primary); margin-bottom: .8rem; }
    .cg-section { background: var(--white); border: 1.5px solid var(--border); border-radius: var(--radius);
                  margin-bottom: 1.5rem; }
    .cg-section > summary { cursor: pointer; list-style: none; display: flex; align-items: center;
                  justify-content: space-between; padding: .9rem 1.4rem; font-weight: 700;
                  color: var(--primary); font-size: .95rem; }
    .cg-section > summary::-webkit-details-marker { display: none; }
    .cg-section > summary::after { content: ''; width: 8px; height: 8px; border-right: 2px solid currentColor;
                  border-bottom: 2px solid currentColor; transform: rotate(45deg); margin: -4px .2rem 0 1rem;
                  transition: transform .15s; }
    .cg-section[open] > summary::after { transform: rotate(-135deg); margin-top: 4px; }
    .cg-section > summary:hover { background: var(--off-white); border-radius: var(--radius); }
    .cg-section-body { padding: 0 1.4rem 1.2rem; overflow-x: auto; }
    .cg-add label { display: block; font-size: .82rem; font-weight: 600; color: var(--gray-600); }
    .cg-add input { display: block; width: 100%; box-sizing: border-box; margin-top: .25rem;
                    border: 1px solid var(--border); border-radius: 6px; padding: .4rem .5rem; font: inherit; }
    .cg-add-grid { display: grid; grid-template-columns: 1fr 1fr; gap: .75rem 1rem; }
    .cg-add-opt { font-weight: 400; color: var(--gray-400); }
    .cg-add-dates { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin: .9rem 0;
                    font-size: .82rem; font-weight: 600; color: var(--gray-600); }
    .cg-add-dates > span:first-child { flex-basis: 100%; }
    .cg-add-day { display: inline-flex; gap: .3rem; align-items: center; }
    .cg-add-day select { width: auto; margin-top: 0; }
    .cg-add-dates input { width: auto; margin-top: 0; }
    .cg-add-notes { margin-bottom: .9rem; }
    @media (max-width: 600px) {
      .cg-add-grid { grid-template-columns: 1fr; }
      .tb-actions { margin-left: 0; }
      .view-toggle { max-width: 100%; overflow-x: auto; }
    }

    .empty-state {
      text-align: center;
      padding: 3rem 1rem;
      color: var(--gray-400);
      font-size: .95rem;
    }

    @media print {
      .site-header, .admin-toolbar, .summary-row, .app-action-form,
      .cg-rename, .cg-cap, .cg-linkform, .cg-add { display: none !important; }
      .read-card { break-inside: avoid; }
    }
  </style>
</head>
<body>

  <?php require_once __DIR__ . '/../inc/nav.php'; bvtuNav(['base' => '../']); ?>

  <div class="admin-wrap">

    <div class="admin-title">Collaboration Grant</div>
    <?php // Every application received, folded copies included: the review
          // badge counts those too, and "3 applications" above "To review (4)"
          // reads as a bug in one of them. ?>
    <div class="admin-sub"><?= $year ?>–<?= $year + 1 ?> school year · <?= count($allApps) ?> application<?= count($allApps) !== 1 ? 's' : '' ?></div>

    <!-- Toolbar -->
    <div class="admin-toolbar">
      <div class="view-toggle">
        <a href="?view=review&year=<?= $year ?>" class="<?= $view === 'review' ? 'active' : '' ?>">
          To review<?= count($pendingApps) ? ' (' . count($pendingApps) . ')' : '' ?></a>
        <a href="?view=followup&year=<?= $year ?>" class="<?= $view === 'followup' ? 'active' : '' ?>">
          Follow-through<?= count($followUpApps) ? ' (' . count($followUpApps) . ')' : '' ?></a>
        <a href="?view=all&year=<?= $year ?>" class="<?= $view === 'all' ? 'active' : '' ?>">All</a>
        <a href="?view=print&year=<?= $year ?>" class="<?= $cgReadOnly ? 'active' : '' ?>"
           title="A plain read-through, for printing or reading at a meeting">Print view</a>
      </div>

      <?php
        /*
         * A school year to look at.
         *
         * The page has always defaulted to the current year and had no way to
         * reach another, so every application from a previous year was
         * unreachable except by typing ?year= into the address bar — including
         * when the current year is simply empty and the page looks broken.
         *
         * The list is the years that actually have applications, plus the
         * current one, so it never offers an empty year nobody has used.
         */
        $cgYears = [];
        foreach (cgApplicationsAllYears() as $a) {
            $y = (int)($a['school_year'] ?? 0);
            if ($y > 0) $cgYears[$y] = true;
        }
        $cgYears[cgCurrentYear()] = true;
        // And whatever year is actually being shown — a stale bookmark can
        // name a real year with nothing in it. Without this the picker said
        // 2026 while the page showed something else, and choosing 2026 fired
        // no change event, so there was no way back.
        $cgYears[$year] = true;
        $cgYears = array_keys($cgYears);
        rsort($cgYears);
      ?>
      <?php if (count($cgYears) > 1): ?>
      <form method="get" class="cg-year-pick">
        <input type="hidden" name="view" value="<?= htmlspecialchars($view) ?>">
        <label for="cg-year">Year</label>
        <select id="cg-year" name="year" onchange="this.form.submit()">
          <?php foreach ($cgYears as $y): ?>
          <option value="<?= $y ?>"<?= $y === $year ? ' selected' : '' ?>>
            <?= $y ?>&ndash;<?= ($y + 1) % 100 ?>
          </option>
          <?php endforeach; ?>
        </select>
      </form>
      <?php endif; ?>
      <?php // Both copies are in the file, with a column naming the one that
            // carries the cost — a spreadsheet that quietly dropped an approved
            // application would be worse than one that needs a filter. ?>
      <div class="tb-actions">
      <a href="?export=csv&year=<?= $year ?>" class="export-btn">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
        Export CSV
      </a>
      <a href="?export=days&year=<?= $year ?>" class="export-btn">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
        Days per person
      </a>
      <?php if ($cgReadOnly): ?>
      <button onclick="window.print()" class="export-btn" style="cursor:pointer;border:1.5px solid var(--border);">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
        Print
      </button>
      <?php endif; ?>
      <?php if (!$cgReadOnly): ?>
      <button type="button" class="export-btn is-primary" aria-controls="cg-add"
              aria-expanded="<?= $cgAddForm !== null ? 'true' : 'false' ?>"
              onclick="var p=document.getElementById('cg-add'),o=p.hidden;p.hidden=!o;this.setAttribute('aria-expanded',o);if(o)p.querySelector('input:not([type=hidden])').focus();">
        + Add a grant
      </button>
      <?php endif; ?>
      </div>
    </div>

    <?php /* One list for the page, shared by every rename box. Behind the
             login, and never on the public application form: an autocomplete
             over this list would hand the staff directory to anyone who
             opened that page. */ ?>
    <datalist id="cg-contact-names"></datalist>
    <datalist id="cg-part-days">
      <?php foreach (array_merge(CG_PART_DAYS, range(1, CG_DAY_CAP)) as $pd): ?>
        <option value="<?= cgFmtDays($pd) ?>">
      <?php endforeach; ?>
    </datalist>
    <script>
    // Filled from what has been typed, two letters on. Holding every name in
    // the list opened the whole staff on a click into an empty box.
    (function () {
      var names = <?= json_encode(array_values(cgContactNameList()), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      var list = document.getElementById('cg-contact-names');
      document.addEventListener('input', function (e) {
        var el = e.target;
        if (el.getAttribute('list') !== 'cg-contact-names') return;
        var q = el.value.trim().toLowerCase();
        list.innerHTML = '';
        if (q.length < 2) return;
        names.filter(function (n) { return n.toLowerCase().indexOf(q) !== -1; })
             .slice(0, 12)
             .forEach(function (n) { var o = document.createElement('option'); o.value = n; list.appendChild(o); });
      });
    })();
    </script>

    <?php if ($notice): ?>
      <div class="notice"><?= htmlspecialchars($notice) ?></div>
    <?php endif; ?>

    <?php if (!$cgReadOnly):
      $af = $cgAddForm ?? [];
      $afv = function (string $k) use ($af) { return htmlspecialchars((string)($af[$k] ?? '')); };
      $afDates = array_pad(array_slice((array)($af['dates'] ?? []), 0, CG_DAY_CAP), CG_DAY_CAP, ''); ?>
    <div class="cg-add" id="cg-add"<?= $cgAddForm !== null ? '' : ' hidden' ?>>
      <div class="cg-add-title">Add a grant</div>
      <form method="post" action="collab-grant-admin.php?view=all&amp;year=<?= $year ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="add-grant">
        <div class="cg-add-grid">
          <label>Teacher
            <input type="text" name="applicant_name" list="cg-contact-names" autocomplete="off"
                   maxlength="255" required value="<?= $afv('applicant_name') ?>">
          </label>
          <label>Email <span class="cg-add-opt">if not in Contacts</span>
            <input type="email" name="applicant_email" maxlength="255" value="<?= $afv('applicant_email') ?>">
          </label>
          <label>Collaborator <span class="cg-add-opt">optional</span>
            <input type="text" name="collaborator_name" list="cg-contact-names" autocomplete="off"
                   maxlength="255" value="<?= $afv('collaborator_name') ?>">
          </label>
          <label>Email <span class="cg-add-opt">if not in Contacts</span>
            <input type="email" name="collaborator_email" maxlength="255" value="<?= $afv('collaborator_email') ?>">
          </label>
        </div>
        <div class="cg-add-dates">
          <span>Days released</span>
          <?php $afParts = (array)($af['parts'] ?? []);
                foreach ($afDates as $i => $dv):
                  $apv = (string)($afParts[$i] ?? '1'); ?>
            <span class="cg-add-day">
              <input type="date" name="dates[]" aria-label="Day <?= $i + 1 ?>"
                     <?= $i === 0 ? 'required' : '' ?> value="<?= htmlspecialchars((string)$dv) ?>">
              <select name="parts[]" aria-label="How much of day <?= $i + 1 ?>">
                <?php foreach (CG_DAY_PARTS as $pk => $pl): ?>
                  <option value="<?= (string)$pk ?>"<?= (string)$pk === $apv ? ' selected' : '' ?>><?= htmlspecialchars($pl) ?></option>
                <?php endforeach; ?>
              </select>
            </span>
          <?php endforeach; ?>
        </div>
        <label class="cg-add-notes">Notes <span class="cg-add-opt">optional</span>
          <input type="text" name="notes" maxlength="1000" value="<?= $afv('notes') ?>">
        </label>
        <button type="submit" class="btn btn-approve">Add as approved</button>
      </form>
    </div>
    <?php endif; ?>

    <?php
    // Collaborators nobody could write to, and anyone who has said it is not
    // them. Both are things only a person can settle, so they sit at the top
    // rather than inside an application nobody has a reason to reopen.
    $toFix    = cgCollaboratorsToFix();
    $disputed = array_values(array_filter(cgApplicationsAllYears(), function ($a) {
        return !empty($a['collab_disputed_at']);
    }));
    ?>

    <?php if ($disputed): ?>
    <div class="cg-flag cg-flag-hot">
      <h2>&#9888; Someone says they were named by mistake</h2>
      <?php foreach ($disputed as $a): ?>
      <div class="cg-flag-row">
        <div>
          <strong><?= htmlspecialchars($a['collaborator_name']) ?></strong>
          was named by <?= htmlspecialchars($a['applicant_name']) ?>
          on application #<?= (int)$a['id'] ?>, and says it is not them.
          <?php if (trim((string)$a['collab_dispute_note']) !== ''): ?>
          <div class="cg-flag-note">&ldquo;<?= htmlspecialchars($a['collab_dispute_note']) ?>&rdquo;</div>
          <?php endif; ?>
          <div class="cg-flag-when">
            Told us <?= htmlspecialchars(date('M j', strtotime($a['collab_disputed_at']))) ?>.
            Nothing has been changed — the days still stand against that name until you decide.
          </div>
        </div>
        <form method="POST" style="flex:0 0 auto;"
              onsubmit="return confirm('Clear this flag? The note is kept on the application.');">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="collab-dispute-ack">
          <input type="hidden" name="app_id" value="<?= (int)$a['id'] ?>">
          <button type="submit" class="btn btn-outline" style="font-size:.82rem;padding:.38rem .8rem;">
            I have dealt with this
          </button>
        </form>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($toFix): ?>
    <div class="cg-flag">
      <?php $untriedRows = cgCollabUntried($toFix); $untried = count($untriedRows); ?>
      <h2>Collaborators who have not been told</h2>
      <p class="cg-flag-lead">
        These grants are approved and the applicant has been told. The person they named
        has not &mdash; so they do not know a release day is counted against their three.
        Each row says whether a send was tried and failed, or whether nothing has gone
        out yet.
        <?php if ($untried > 0): ?>
        Grants approved before collaborator emails existed, and any we have no address
        for, show as &ldquo;nothing sent yet&rdquo; &mdash; if those are water under the
        bridge, clear them all at once. A send that was tried and failed is left for you
        to retry.
        <?php endif; ?>
      </p>
      <?php if ($untried > 0): ?>
      <form method="POST" style="margin:0 0 .9rem;"
            onsubmit="return confirm(<?= htmlspecialchars(json_encode(
                'Clear ' . $untried . ' where nothing was ever sent? No email will go out. '
                . 'Rows where a send was tried and failed are left alone.'), ENT_QUOTES) ?>);">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="collab-waive-untried">
        <?php foreach ($untriedRows as $u): ?>
        <input type="hidden" name="ids[]" value="<?= (int)$u['id'] ?>">
        <?php endforeach; ?>
        <button type="submit" class="btn btn-outline" style="font-size:.82rem;padding:.38rem .8rem;">
          Clear the <?= $untried ?> where nothing was sent
        </button>
      </form>
      <?php endif; ?>
      <?php foreach ($toFix as $a): ?>
      <form method="POST" class="cg-flag-row">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="collab-email">
        <input type="hidden" name="app_id" value="<?= (int)$a['id'] ?>">
        <div style="flex:1 1 14rem;min-width:0;">
          <strong><?= htmlspecialchars($a['collaborator_name']) ?></strong>
          <?php // No school here either: one school on the application, and
                // possibly several names, so it cannot say whose it is. ?>
          <div class="cg-flag-when">
            Named by <?= htmlspecialchars($a['applicant_name']) ?> &middot; #<?= (int)$a['id'] ?>
            <?php // The year, so a 2019 leftover and a grant approved last week
                  // are not the same undifferentiated row. ?>
            <?php if (!empty($a['school_year'])): ?>
            &middot; <?= (int)$a['school_year'] ?>&ndash;<?= ((int)$a['school_year'] + 1) % 100 ?>
            <?php endif; ?>
            &middot; <?= htmlspecialchars($a['_why']) ?>
          </div>
        </div>
        <?php // The address the send would actually use, Contacts match included,
              // so the box agrees with the sentence above it. ?>
        <?php $known = trim((string)($a['_addr'] ?? ''));
              // _addr is empty when the stored address is unusable. Showing it
              // anyway gives the near miss to correct, instead of an empty box
              // demanding it be typed from nothing.
              if ($known === '') $known = trim((string)($a['collaborator_email'] ?? '')); ?>
        <input type="email" name="collaborator_email" class="cg-flag-input"
               value="<?= htmlspecialchars($known) ?>"
               placeholder="their email address"<?= $known === '' ? ' required' : '' ?>>
        <button type="submit" class="btn btn-primary" style="font-size:.84rem;padding:.42rem .9rem;">
          <?= $known === '' ? 'Save &amp; send' : 'Send' ?>
        </button>
      </form>
      <?php
        /* Nobody misspells their own name, but the lead types the
         * collaborator's. An unmatched name is not cosmetic: the days sit under
         * the name as typed instead of the person's total, and nobody is ever
         * emailed to book their absence. Offered only where nothing matched, so
         * a correct name is never second-guessed. */
        $guess = $known === '' ? cgNearestPerson((string)$a['collaborator_name']) : null;
      ?>
      <?php if ($guess): ?>
      <form method="POST" class="cg-flag-dismiss">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="collab-suggest">
        <input type="hidden" name="app_id" value="<?= (int)$a['id'] ?>">
        <input type="hidden" name="collaborator_email" value="<?= htmlspecialchars($guess['email']) ?>">
        <button type="submit" class="cg-flag-link">
          Did you mean <?= htmlspecialchars($guess['name']) ?>? &mdash; use their address
        </button>
      </form>
      <?php endif; ?>
      <?php // Its own form: a GET-less dismiss cannot share the send form above,
            // or pressing it would submit the address field as a send too. ?>
      <form method="POST" class="cg-flag-dismiss"
            onsubmit="return confirm(<?= htmlspecialchars(json_encode(
                'Clear ' . $a['collaborator_name'] . ' without emailing them?'), ENT_QUOTES) ?>);">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="collab-waive">
        <input type="hidden" name="app_id" value="<?= (int)$a['id'] ?>">
        <button type="submit" class="cg-flag-link">No email needed &mdash; clear it</button>
      </form>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <style>
      .cg-flag { background:#fffdf7; border:1px solid #ecd9a8; border-radius:10px;
                 padding:1.1rem 1.25rem; margin-bottom:1.5rem; }
      .cg-flag-hot { background:#fdecea; border-color:#f5c6c2; }
      .cg-flag h2 { font-size:1rem; margin:0 0 .35rem; color:#6b4a00; }
      .cg-flag-hot h2 { color:#9c3a1e; }
      .cg-flag-lead { font-size:.86rem; color:#7a6333; margin:0 0 .9rem; line-height:1.55; }
      .cg-flag-row { display:flex; gap:.6rem; align-items:center; flex-wrap:wrap;
                     padding:.7rem 0; border-top:1px solid #f0e3c4; font-size:.9rem; }
      .cg-flag-hot .cg-flag-row { border-top-color:#f5c6c2; }
      .cg-flag-input { flex:1 1 13rem; min-width:0; padding:.45rem .6rem; font:inherit;
                       font-size:.88rem; border:1px solid var(--border); border-radius:6px; }
      .cg-flag-when { font-size:.78rem; color:var(--gray-500); margin-top:.1rem; }
      .cg-flag-note { font-size:.86rem; color:var(--gray-700); font-style:italic; margin-top:.3rem; }
      /* Sits under its row, not beside the Send button: the quiet way out of a
         row should not compete with the thing we actually want pressed. */
      .cg-flag-dismiss { flex:1 1 100%; margin:-.35rem 0 .35rem; }
      .cg-flag-link { background:none; border:0; padding:0; font:inherit; font-size:.78rem;
                      color:var(--gray-500); text-decoration:underline; cursor:pointer; }
      .cg-flag-link:hover { color:var(--gray-700); }

      /* The per-teacher notes, as a chip or as a sentence. One or the other is
         always hidden, so nothing is rendered twice to a screen reader. */
      .cg-chip { display:inline-block; font-size:.72rem; line-height:1.5; padding:0 .4rem;
                 border-radius:999px; margin-left:.3rem; white-space:nowrap;
                 border:1px solid; cursor:help; }
      .cg-chip.warn  { background:#fffbeb; border-color:#fcd34d; color:#92400e; }
      .cg-chip.quiet { background:var(--gray-50,#f8fafc); border-color:var(--border); color:var(--gray-500); }
      /* Block, not inline-flex: beside a column of boxes the Save button was
         pushed out of this cell and landed on top of "Days requested". */
      .cg-rename { display:block; max-width:230px; }
      .cg-names { display:flex; flex-direction:column; gap:.25rem; }
      .cg-rename input { border:1px solid var(--border); border-radius:6px; padding:.15rem .4rem;
                         font-size:.86rem; font-family:inherit; width:100%;
                         box-sizing:border-box; }
      .cg-rename button { margin-top:.3rem; }
      .cg-printname { display:none; }
      @media print { .cg-printname { display:inline; } }
      .cg-rename button { border:1px solid var(--border); background:#fff; color:var(--gray-600);
                          border-radius:6px; font-size:.75rem; padding:.15rem .45rem; cursor:pointer; }
      .cg-rename button:hover { border-color:var(--primary); color:var(--primary); }
      .cg-cap { display:flex; gap:.3rem; align-items:center; margin:.35rem 0 .1rem;
                font-size:.8rem; color:var(--gray-500); }
      .cg-cap input { border:1px solid var(--border); border-radius:6px; padding:.15rem .4rem;
                      font-size:.78rem; font-family:inherit; width:190px; }
      .cg-cap button { border:1px solid var(--border); background:#fff; color:var(--gray-600);
                       border-radius:6px; font-size:.75rem; padding:.15rem .45rem;
                       cursor:pointer; white-space:nowrap; }
      .cg-cap button:hover { border-color:var(--primary); color:var(--primary); }
      /* It keeps .app-action-form's separator line, which is wanted here, but
         not that form's generous padding: this is one row, not a decision. */
      .app-action-form.fulfil { padding-top:.6rem; margin-top:.6rem; gap:.4rem; }
      .ft-row { display:flex; flex-wrap:wrap; align-items:center; gap:.5rem .85rem; }
      .ft-head { font-size:.74rem; font-weight:800; text-transform:uppercase;
                 letter-spacing:.05em; color:var(--gray-400); }
      .ft-check { display:flex; align-items:center; gap:.35rem; font-size:.86rem;
                  color:var(--gray-700); }
      .ft-f { display:flex; align-items:center; gap:.35rem; font-size:.8rem;
              color:var(--gray-500); }
      .ft-f input { border:1px solid var(--border); border-radius:6px; padding:.25rem .45rem;
                    font-size:.86rem; font-family:inherit; }
      .ft-lines { display:flex; flex-direction:column; gap:.35rem; }
      .ft-line { display:flex; flex-wrap:wrap; align-items:center; gap:.5rem .85rem; }
      .ft-who { font-size:.86rem; font-weight:600; color:var(--gray-700); min-width:9.5rem; }
      .ft-free { font-size:.8rem; color:var(--gray-400); }
      .ft-free .ft-who { color:var(--gray-400); }
      .ft-merge { border:1px solid #fde68a; background:#fffbeb; color:#92400e; border-radius:6px;
                  padding:.2rem .35rem; font-size:.8rem; font-family:inherit; }
      .cg-costed { font-size:.74rem; font-weight:700; padding:.15rem .5rem; border-radius:999px;
                   white-space:nowrap; background:#fffbeb; color:#92400e; border:1px solid #fde68a; }
      .cg-costed.done { background:#f0f9f3; color:#1a5c2e; border-color:#b3d9bf; }
      .ft-total { font-size:.8rem; font-weight:700; color:var(--gray-600); }
      .ft-save { border:1px solid var(--border); background:#fff; color:var(--gray-700);
                 font-size:.8rem; padding:.3rem .7rem; }
      .ft-when { font-size:.76rem; color:var(--gray-400); }
      .cg-days { display:flex; flex-wrap:wrap; gap:.3rem; margin:.15rem 0 .35rem; }
      .cg-day { font-size:.76rem; font-weight:600; padding:.12rem .45rem; border-radius:6px;
                background:#f0fdf4; color:#166534; border:1px solid #bbf7d0; white-space:nowrap; }
      .cg-day.pend { background:#fffbeb; color:#92400e; border-color:#fde68a; }
      .cg-day.dbl  { box-shadow:inset 0 0 0 1px #92400e; cursor:help; }
      .cg-note { font-size:.82rem; margin-top:.15rem; }
      .cg-note.warn  { color:#92400e; }
      .cg-note.quiet { color:var(--gray-500); }

      /* The whole name cell is the control, so the target is a row rather than
         a 12px chevron — and it carries aria-expanded, which a div cannot. */
      .cg-row-btn { display:flex; align-items:center; gap:.35rem; flex-wrap:wrap;
                    width:100%; background:none; border:0; padding:.1rem 0; margin:0;
                    font:inherit; text-align:left; cursor:pointer; color:inherit; }
      .cg-row-btn:hover .cg-em { color:var(--gray-700); }
      .cg-row-btn:focus-visible { outline:2px solid var(--primary); outline-offset:2px; border-radius:4px; }
      .cg-em { color:var(--gray-500); font-weight:400; }
      .cg-caret { flex:0 0 auto; color:var(--gray-500); transition:transform .12s ease; }
      .cg-row-btn[aria-expanded="true"] .cg-caret { transform:rotate(90deg); }
      .cg-rowdetail > td { border-top:0; }
      .cg-sort { background:none; border:0; padding:0; margin:0; font:inherit; color:inherit;
                 text-transform:inherit; letter-spacing:inherit; cursor:pointer; }
      .cg-sort:hover { color:var(--gray-700); }
      .cg-sort:focus-visible { outline:2px solid var(--primary); outline-offset:2px; border-radius:4px; }

      /* A qualifier on a summary card: enough to reconcile the number, with
         the sentence behind the hover rather than printed under it. */
      .cg-sub { font-weight:400; color:var(--gray-500); white-space:nowrap; cursor:help;
                border-bottom:1px dotted var(--border); }

      /* The fund: what is left of the money set aside, as dollars and days. */
      /* Set apart from the year's real figures: its own tint, a dashed edge
         and an "Estimate" tag, so nobody reads it as the books. */
      .cg-est { background:#f5f3ff; border:1.5px dashed #c4b5fd; border-radius:var(--radius);
                padding:.8rem 1rem 1rem; margin-bottom:1.5rem; }
      .cg-est-head { display:flex; align-items:center; gap:.55rem; margin-bottom:.7rem;
                     font-size:.82rem; font-weight:700; color:#5b21b6; }
      .cg-est-tag { background:#ede9fe; color:#5b21b6; border:1px solid #c4b5fd; border-radius:999px;
                    padding:.05rem .55rem; font-size:.68rem; font-weight:800; letter-spacing:.06em;
                    text-transform:uppercase; }
      .cg-apps { margin-left:auto; display:flex; align-items:center; gap:.5rem; font-weight:700; }
      .cg-apps.is-open { color:#166534; }
      .cg-apps.is-paused { color:#991b1b; }
      .cg-apps form { margin:0; }
      .cg-apps button { font:inherit; font-size:.76rem; font-weight:700; cursor:pointer; padding:.2rem .7rem;
                        border-radius:999px; border:1.5px solid currentColor; background:#fff; color:inherit; }
      .cg-apps button:hover { color:#fff; background:#5b21b6; border-color:#5b21b6; }
      .cg-fund { display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:1rem; }
      .cg-fund .summary-card { border-color:#ddd6fe; }
      .cg-fund .summary-card .val { color:#5b21b6; }
      .cg-fund .summary-card.is-out { border-color:#fca5a5; background:#fef2f2; }
      .cg-fund .summary-card.is-out .val { color:#991b1b; }
      .cg-fund .summary-card.is-low { border-color:#fcd34d; background:#fffbeb; }
      .cg-fund .summary-card.is-low .val { color:#92400e; }
      .cg-fund-set { margin:.7rem 0 0; font-size:.82rem; color:var(--gray-500); }
      .cg-fund-set > summary { cursor:pointer; color:var(--gray-600); width:fit-content; }
      .cg-fund-set form { display:flex; flex-wrap:wrap; gap:.8rem; align-items:flex-end; margin-top:.6rem; }
      .cg-fund-set label { display:flex; flex-direction:column; gap:.2rem; font-weight:600; color:var(--gray-700); }
      .cg-fund-set input, .cg-fund-set select { font:inherit; padding:.35rem .5rem; border:1.5px solid var(--border);
                 border-radius:6px; width:9rem; }

      /* The notes a successor needs, closed by default. */
      .cg-how { margin:.9rem 0 0; font-size:.82rem; color:var(--gray-500); }
      .cg-how > summary { cursor:pointer; color:var(--gray-600); width:fit-content; }
      .cg-how dl { margin:.6rem 0 0; }
      .cg-how dt { font-weight:700; color:var(--gray-700); margin-top:.55rem; }
      .cg-how dd { margin:.1rem 0 0; line-height:1.6; }
    </style>
    <script>
      /* One teacher at a time. */
      function cgRow(btn, id) {
        var row = document.getElementById(id);
        if (!row) return;
        var open = row.hasAttribute('hidden');
        if (open) row.removeAttribute('hidden'); else row.setAttribute('hidden', '');
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      }

      /* All of them, for reading the year through rather than hunting a name.
         Deliberately not remembered: everything open is a reading posture, not
         a preference, and restoring it would undo the point of the change. */
      function cgToggleNotes() {
        var box = document.getElementById('cg-days');
        var btn = document.getElementById('cg-notes-toggle');
        if (!box || !btn) return;
        var rows = box.querySelectorAll('tr.cg-rowdetail');
        var opening = btn.getAttribute('data-open') !== '1';
        for (var i = 0; i < rows.length; i++) {
            if (opening) rows[i].removeAttribute('hidden');
            else rows[i].setAttribute('hidden', '');
        }
        var btns = box.querySelectorAll('.cg-row-btn');
        for (var j = 0; j < btns.length; j++) {
            btns[j].setAttribute('aria-expanded', opening ? 'true' : 'false');
        }
        btn.setAttribute('data-open', opening ? '1' : '0');
        btn.textContent = opening ? 'collapse all' : 'expand all';
      }

      /* Teacher sorts A–Z, then Z–A on a second click. Used restores the
         server's order (most days first), which is the order data-pos holds. */
      function cgSort(by) {
        var box = document.getElementById('cg-days');
        if (!box) return;
        var table = box.querySelector('table');
        var heads = table.querySelectorAll('.cg-sort');
        var cur = table.getAttribute('data-sort') || 'used';
        var dir = (by === 'name' && cur === 'name-asc') ? 'desc' : 'asc';
        var bodies = Array.prototype.slice.call(table.querySelectorAll('tbody.cg-person'));
        bodies.sort(function (a, b) {
          if (by === 'used') return a.getAttribute('data-pos') - b.getAttribute('data-pos');
          var c = a.getAttribute('data-name').localeCompare(b.getAttribute('data-name'), undefined, { sensitivity: 'base' });
          return dir === 'desc' ? -c : c;
        });
        for (var i = 0; i < bodies.length; i++) table.appendChild(bodies[i]);
        table.setAttribute('data-sort', by === 'name' ? 'name-' + dir : 'used');
        for (var j = 0; j < heads.length; j++) {
          var h = heads[j], on = h.getAttribute('data-sort') === by;
          var arrow = !on ? '' : (by === 'used' ? ' ↓' : (dir === 'asc' ? ' ↑' : ' ↓'));
          h.querySelector('.cg-sort-ind').textContent = arrow;
          h.parentNode.setAttribute('aria-sort',
            !on ? 'none' : (by === 'used' || dir === 'desc' ? 'descending' : 'ascending'));
        }
      }

    </script>

    <?php
      /* The fund, before the year's own figures: it is the question that
       * decides whether another grant can be approved at all. Fund-wide and as
       * of today, whichever year is being viewed. */
      $fund = cgFundStatus();
    ?>
    <section class="cg-est" aria-label="Collaboration Grant fund estimate">
      <div class="cg-est-head"><span class="cg-est-tag">Estimate</span> Collaboration Grant fund
        <?php $appsOpen = cgAppsOpen(); ?>
        <span class="cg-apps <?= $appsOpen ? 'is-open' : 'is-paused' ?>">
          Applications <?= $appsOpen ? 'open' : 'paused' ?>
          <?php if (!$cgReadOnly): ?>
          <form method="post" action="?year=<?= $year ?>"
                <?php if ($appsOpen): ?>onsubmit="return confirm('Pause new applications? The form will say so, and nothing new can be sent.');"<?php endif; ?>>
            <?= csrfField() ?>
            <input type="hidden" name="action" value="apps_open">
            <input type="hidden" name="open" value="<?= $appsOpen ? '0' : '1' ?>">
            <button type="submit"><?= $appsOpen ? 'Pause' : 'Reopen' ?></button>
          </form>
          <?php endif; ?>
        </span>
      </div>
    <?php if ($fund === null): ?>
      <div class="cg-fund"><div class="summary-card">
        <div class="val" style="color:#991b1b;font-size:1rem;">unavailable</div>
        <div class="lbl">The fund balance could not be read</div>
      </div></div>
    <?php else:
      $fRate  = $fund['day_rate'];
      $fOut   = $fund['remaining'] <= 0;
      // Low: less than one more grant — two teachers for the full three days.
      $fLow   = !$fOut && $fund['days_left'] < 2 * CG_DAY_CAP;
      $fSince = 'Sep ' . $fund['from_year'];
    ?>
      <div class="cg-fund">
        <div class="summary-card<?= $fOut ? ' is-out' : ($fLow ? ' is-low' : '') ?>">
          <?php if ($fOut): ?>
            <div class="val">$0</div>
            <div class="lbl">Fund spent<?php if ($fund['remaining'] < 0): ?> ·
              <strong>over by $<?= number_format(-$fund['remaining'], 2) ?></strong><?php endif; ?></div>
          <?php else: ?>
            <div class="val">≈ $<?= number_format($fund['remaining'], 2) ?></div>
            <div class="lbl">Fund left<?php if (!empty($fund['error'])): ?><span class="cg-sub"
                style="color:#991b1b;" title="Some invoice lines could not be read, so this may be off.">
                · incomplete</span><?php endif; ?></div>
          <?php endif; ?>
        </div>
        <div class="summary-card<?= $fOut ? ' is-out' : ($fLow ? ' is-low' : '') ?>">
          <div class="val">≈ <?= (int)$fund['days_left'] ?></div>
          <div class="lbl" title="At $<?= number_format($fRate, 2) ?> a TTOC day.">Teacher days left</div>
        </div>
        <div class="summary-card">
          <div class="val">≈ $<?= number_format($fund['spent'], 2) ?></div>
          <?php // The total only: what is invoiced is on the year's Release cost card below. ?>
          <div class="lbl">Spent since <?= $fSince ?></div>
        </div>
        <?php if ($fund['pending'] > 0):
          $fAfter = $fund['remaining'] - $fund['pending']; ?>
          <div class="summary-card<?= $fAfter < 0 && !$fOut ? ' is-low' : '' ?>">
            <div class="val">≈ $<?= number_format($fund['pending'], 2) ?></div>
            <div class="lbl">Pending<span class="cg-sub"
                title="<?= cgDaysWord($fund['pending_days']) ?> awaiting a decision, at $<?= number_format($fRate, 2) ?> a day.">
                · <?= $fAfter < 0 ? 'over by $' . number_format(-$fAfter, 0) . ' if approved'
                                  : '$' . number_format($fAfter, 0) . ' left if approved' ?></span></div>
          </div>
        <?php endif; ?>
      </div>
      <?php if (!$cgReadOnly): ?>
      <details class="cg-fund-set">
        <summary>Fund: $<?= number_format($fund['balance'], 2) ?> at <?= $fSince ?> · $<?= number_format($fRate, 2) ?> a TTOC day</summary>
        <form method="post" action="?year=<?= $year ?>">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="fund_save">
          <label>Balance
            <input name="balance" inputmode="decimal" required value="<?= number_format($fund['balance'], 2, '.', '') ?>"></label>
          <label>At the start of
            <select name="from_year">
              <?php for ($y = cgCurrentYear() + 1; $y >= 2020; $y--): ?>
                <option value="<?= $y ?>"<?= $y === $fund['from_year'] ? ' selected' : '' ?>><?= $y ?>–<?= sprintf('%02d', ($y + 1) % 100) ?></option>
              <?php endfor; ?>
            </select></label>
          <label>TTOC day rate
            <input name="day_rate" inputmode="decimal" required value="<?= number_format($fRate, 2, '.', '') ?>"></label>
          <button type="submit" class="export-btn is-primary">Save</button>
        </form>
      </details>
      <?php endif; ?>
    <?php endif; ?>
    </section>

    <?php $rc = cgYearReleaseCost($year); ?>
    <?php // Three figures, not five. "Total applications" and "Approved" are both
          // in the view tabs above, and the costing caveat belongs with the cost
          // rather than in a banner of its own. ?>
    <div class="summary-row">
      <div class="summary-card">
        <div class="val"><?= count($apps) ?></div>
        <?php
          // The CSV exports the folded copies too, so the card and the sheet
          // disagree. Said in the shortest form that still reconciles them.
          $nFolded = array_sum(array_map('count', $foldedUnder));
        ?>
        <div class="lbl"><?= $year ?>–<?= ($year + 1) % 100 ?> applications<?php if ($nFolded): ?><span
            class="cg-sub" title="<?= $nFolded ?> folded in as the same collaboration and not counted here; the CSV lists every application.">
            · <?= count($allApps) ?> in the CSV</span><?php endif; ?></div>
      </div>
      <div class="summary-card">
        <div class="val"><?= cgFmtDays($totalDaysApproved) ?></div>
        <?php
          // Two qualifiers that genuinely change the number, in the fewest
          // words that still reconcile it; the rest is under "How these
          // figures are worked out" below the table.
          $capBits = [];
          if ($personDays['pending'] > 0) {
              $capBits[] = cgFmtDays($personDays['pending']) . ' pending';
          }
          if ($personDays['exempt_approved'] > 0) {
              $capBits[] = '+' . cgFmtDays($personDays['exempt_approved']) . ' uncapped';
          }
        ?>
        <div class="lbl">Release days approved<?php if ($capBits): ?><span class="cg-sub"
            title="Counts every teacher the local pays to release.<?php
              if ($personDays['pending'] > 0): ?> <?= cgFmtDays($personDays['pending']) ?> further day<?= abs($personDays['pending'] - 1) > 0.001 ? 's are' : ' is' ?> awaiting a decision.<?php endif;
              if ($personDays['exempt_approved'] > 0): ?> A further <?= cgDaysWord($personDays['exempt_approved']) ?> for <?= (int)$personDays['exempt_people'] ?> teacher<?= $personDays['exempt_people'] !== 1 ? 's' : '' ?> marked not capped, whose release costs the local nothing, are not counted here.<?php endif; ?>">
            · <?= htmlspecialchars(implode(' · ', $capBits)) ?></span><?php endif; ?></div>
      </div>
      <div class="summary-card">
        <?php if (!empty($rc['error'])): ?>
          <div class="val" style="color:#991b1b;font-size:1rem;">unavailable</div>
          <div class="lbl">Release cost could not be worked out</div>
        <?php else: ?>
          <div class="val">$<?= number_format($rc['total'], 2) ?></div>
          <div class="lbl">
            Release cost
            <?php if ($rc['approved'] > $rc['costed']): ?>
              <span style="color:#92400e;">· so far; <?= (int)($rc['approved'] - $rc['costed']) ?>
                not yet costed</span>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <?php // Who has spent what, for the three-day cap and for the FAQ's promise
          // that teachers who haven't used the fund get priority.
          // Only people who have spent a day appear, so there is no "never used"
          // count to take from here — that shows per application instead, where
          // the person being considered is known.
          $ledger = cgDaysLedger($year);
    ?>
    <?php
      /* Two rows, one name, different addresses. Never merged on this evidence:
       * two teachers really do share a name, and adding their days together
       * silently would be worse than the split rows it fixed. Recording the
       * second address on the contact is what merges them — and that fixes it
       * everywhere, not only on this page. */
      $cgDupes  = $ledger ? cgLedgerDuplicates($year) : [];
      /* Applications claiming the same days for the same teacher. The ledger
       * already counts those days once, so the figures are right either way —
       * this is about the money, which is still recorded per application. */
      /* Deliberately looser than the day count: a shared teacher and a shared
       * proposed date is enough to ask the question. The ledger will not count
       * days it cannot tie to a decision, and that strictness was hiding the
       * offer on exactly the pairs worth asking about. */
      $cgShared = !$cgReadOnly ? cgOverlappingApps($year) : [];
    ?>
    <?php if ($cgShared): ?>
    <div style="background:#fffbeb;border:1.5px solid #fcd34d;border-radius:10px;
                padding:.9rem 1rem;margin-bottom:1rem;font-size:.88rem;">
      <strong>The same days, claimed twice.</strong>
      <?= count($cgShared) === 1 ? 'One collaboration appears' : count($cgShared) . ' collaborations appear' ?>
      to have been entered twice. The days already count once; the cost does not,
      so fold them or the year pays twice for one set of TTOCs.
      <?php foreach ($cgShared as $set): ?>
        <?php $first = $set[0]; ?>
        <div style="margin-top:.7rem;padding-top:.6rem;border-top:1px solid #f3e3b4;">
          <?php foreach ($set as $i => $a): ?>
            <div>
              <strong>#<?= (int)$a['id'] ?></strong>
              <?= htmlspecialchars($a['applicant_name']) ?>
              <?php if (trim((string)$a['collaborator_name']) !== '' && !empty($a['has_collaborator'])): ?>
                <span style="color:var(--gray-500);">with <?= htmlspecialchars($a['collaborator_name']) ?></span>
              <?php endif; ?>
              <span style="color:var(--gray-500);">
                · <?= htmlspecialchars(cgDateList($a['proposed_dates'], $a['date_parts'] ?? null)) ?>
                · <?= htmlspecialchars(ucfirst((string)$a['status'])) ?>
                <?php if ($i === 0): ?>· first in<?php endif; ?>
              </span>
            </div>
          <?php endforeach; ?>
          <div style="margin-top:.45rem;display:flex;gap:.5rem;flex-wrap:wrap;">
            <?php foreach (array_slice($set, 1) as $a): ?>
              <form method="POST" style="display:inline;">
                <?= csrfField() ?>
                <input type="hidden" name="action"  value="collab-fold">
                <input type="hidden" name="app_id"  value="<?= (int)$a['id'] ?>">
                <input type="hidden" name="into_id" value="<?= (int)$first['id'] ?>">
                <button type="submit" class="btn btn-outline" style="font-size:.82rem;padding:.3rem .7rem;">
                  Fold #<?= (int)$a['id'] ?> under #<?= (int)$first['id'] ?> — cost it once
                </button>
              </form>
            <?php endforeach; ?>
          </div>
          <div style="color:var(--gray-500);font-size:.8rem;margin-top:.35rem;">
            Nothing is deleted — it keeps its approval and its days, and stops being
            chased for an invoice. Leave it if they really are two collaborations.
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($cgDupes): ?>
    <div style="background:#fffbeb;border:1.5px solid #fcd34d;border-radius:10px;
                padding:.9rem 1rem;margin-bottom:1rem;font-size:.88rem;">
      <strong>Possibly the same person twice.</strong>
      <?= count($cgDupes) === 1 ? 'One name appears' : count($cgDupes) . ' names appear' ?>
      under more than one address, so the <?= CG_DAY_CAP ?>-day cap cannot see their total.
      If it is one teacher, open their contact and list the other addresses there —
      as many as they have.
      <ul style="margin:.6rem 0 0;padding-left:1.1rem;">
        <?php foreach ($cgDupes as $d): ?>
          <li style="margin-bottom:.25rem;">
            <strong><?= htmlspecialchars($d['name']) ?></strong>
            <?php /* Oxford-less list: "a and b" for two, "a, b and c" beyond,
                     because three addresses is the case that prompted this. */
                  $ad = $d['addresses'];
                  $last = array_pop($ad);
                  $addrLine = $ad ? implode(', ', $ad) . ' and ' . $last : $last; ?>
            — <?= htmlspecialchars($addrLine) ?>
            <span style="color:var(--gray-500);">
              (<?= cgDaysWord($d['used']) ?> between them)</span>
            <a href="people.php?q=<?= urlencode($d['name']) ?>" style="margin-left:.35rem;">Open contact</a>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
    <?php endif; ?>

    <?php if ($ledger): ?>
    <details class="cg-section" <?= $cgReadOnly ? 'open' : '' ?>>
      <summary>
        <span>Days used by person — <?= count($ledger) ?> <?= count($ledger) === 1 ? 'teacher' : 'teachers' ?>
        this year</span>
      </summary>
      <div id="cg-days" class="cg-section-body">
        <?php // Compact by default. The notes matter, but all of them at once
              // turned a table into three lines of prose per teacher, and a
              // table nobody can scan is a table nobody reads. ?>
        <div style="display:flex;justify-content:flex-end;margin-bottom:.5rem;">
          <button type="button" id="cg-notes-toggle" class="cg-flag-link" data-open="0"
                  onclick="cgToggleNotes()">expand all</button>
        </div>
        <table style="width:100%;border-collapse:collapse;font-size:.86rem;">
          <thead>
            <tr style="text-align:left;color:var(--gray-500);font-size:.78rem;
                       text-transform:uppercase;letter-spacing:.04em;">
              <th style="padding:.4rem .5rem;" aria-sort="none">
                <button type="button" class="cg-sort" data-sort="name" onclick="cgSort('name')">Teacher<span class="cg-sort-ind"></span></button>
              </th>
              <th style="padding:.4rem .5rem;">Approved</th>
              <th style="padding:.4rem .5rem;">Pending</th>
              <th style="padding:.4rem .5rem;" aria-sort="descending">
                <button type="button" class="cg-sort" data-sort="used" onclick="cgSort('used')">Used<span class="cg-sort-ind"> ↓</span></button>
              </th>
              <th style="padding:.4rem .5rem;">Left</th>
            </tr>
          </thead>
          <?php // One tbody per teacher, so a row and its detail move together when sorted. ?>
          <?php $cgPos = 0; foreach ($ledger as $lp): ?>
          <tbody class="cg-person" data-name="<?= htmlspecialchars((string)$lp['name']) ?>"
                 data-pos="<?= $cgPos++ ?>">
              <?php
                /*
                 * One line per teacher, and one control that opens that teacher.
                 *
                 * Notes were shown as chips on every row, and "name match" was
                 * on most of them — it is how a collaborator is normally
                 * identified, not an exception, so it told the reader nothing
                 * while pushing the row onto a second line. Only what changes a
                 * decision stays on the surface: days claimed twice, and a name
                 * matching nobody. Everything else, including the breakdown of
                 * where the days came from, is behind the row's own toggle.
                 */
                $rowId     = 'cgp' . substr(md5((string)$lp['key']), 0, 8);
                $unmatched = strpos((string)$lp['key'], 'n:') === 0;
                $addrs     = $lp['emails'] ?? ($lp['email'] ? [$lp['email']] : []);

                /* On the row: only what changes a decision, and each one
                 * says what it means on hover. "name match" is how a
                 * collaborator is normally identified, not an exception — it
                 * was on most rows, which is a marker that teaches you to
                 * ignore markers. The dates below answer it. */
                $flags = [];

                if (!empty($lp['shared_days'])) {
                    $n = count($lp['shared_days']);
                    $flags[] = [$n . ' shared',
                        $n . ' ' . ($n === 1 ? 'day is' : 'days are') . ' claimed by more than '
                        . 'one application — counted once, because they can only be away once. '
                        . 'Outlined in the dates below.'];
                }
                if ($unmatched) {
                    $flags[] = ['no match',
                        'This name matched no contact and nobody who applied this year, so these '
                        . 'days sit under the name as typed. They may belong to someone already '
                        . 'listed here under their email address.'];
                }
              ?>
              <tr style="border-top:1px solid var(--border);">
                <td style="padding:.45rem .5rem;">
                  <button type="button" class="cg-row-btn" aria-expanded="false"
                          aria-controls="<?= $rowId ?>" onclick="cgRow(this, '<?= $rowId ?>')">
                    <svg class="cg-caret" width="12" height="12" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="3" aria-hidden="true"><polyline points="9 18 15 12 9 6"/></svg>
                    <strong><?= htmlspecialchars($lp['name']) ?></strong>
                    <?php if ($addrs): ?>
                      <span class="cg-em">· <?= htmlspecialchars($addrs[0]) ?></span>
                    <?php endif; ?>
                    <?php foreach ($flags as [$fText, $fWhy]): ?>
                      <span class="cg-chip warn" title="<?= htmlspecialchars($fWhy) ?>"><?= htmlspecialchars($fText) ?></span>
                    <?php endforeach; ?>
                  </button>
                </td>
                <td style="padding:.45rem .5rem;"><?= cgFmtDays($lp['approved']) ?></td>
                <td style="padding:.45rem .5rem;"><?= $lp['pending'] > 0 ? cgFmtDays($lp['pending']) : '—' ?></td>
                <td style="padding:.45rem .5rem;font-weight:700;"><?= cgFmtDays($lp['used']) ?></td>
                <td style="padding:.45rem .5rem;<?= $lp['over'] ? 'color:#991b1b;font-weight:700;' : '' ?>">
                  <?php if (empty($lp['capped'])): ?>
                    <span style="color:var(--gray-500);">not capped</span>
                  <?php else: ?>
                    <?= $lp['over'] ? 'over by ' . cgFmtDays($lp['used'] - CG_DAY_CAP) : cgFmtDays($lp['left']) ?>
                  <?php endif; ?>
                </td>
              </tr>
              <?php // Opened by the row above. Worth opening on every teacher,
                    // not only the flagged ones: "where do these days come
                    // from" is a question the page can now answer. ?>
              <tr id="<?= $rowId ?>" class="cg-rowdetail" hidden>
                <td colspan="5" style="padding:.1rem .5rem .8rem 1.6rem;">
                  <?php
                    /* The days themselves, which is what this panel is for:
                     * the figure in the table is checked against a district
                     * invoice one date at a time. Taken from the ledger's own
                     * day map, so a day two applications both claim appears
                     * once here exactly as it is counted once there. */
                    $dayMap = $lp['days'] ?? [];
                    ksort($dayMap);
                    $datesOfApp = [];
                    foreach ($dayMap as $d => $info) {
                        foreach ($info['apps'] as $aid) $datesOfApp[$aid][] = $d;
                    }
                  ?>
                  <?php if ($dayMap): ?>
                    <div class="cg-days">
                      <?php foreach ($dayMap as $d => $info): ?>
                        <span class="cg-day<?= $info['status'] === 'approved' ? '' : ' pend' ?><?=
                                 count($info['apps']) > 1 ? ' dbl' : '' ?>"
                              title="<?= htmlspecialchars(
                                  ($info['status'] === 'approved' ? 'Approved' : 'Awaiting a decision')
                                  . ' — #' . implode(', #', $info['apps'])
                                  . (count($info['apps']) > 1 ? ', which both claim this day' : '')) ?>">
                          <?= date('D M j', strtotime((string)$d)) ?><?=
                              isset($info['w']) && $info['w'] < 1 ? ' · ' . htmlspecialchars(cgPartLabel($info['w'])) : '' ?>
                        </span>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                  <?php if (count($addrs) > 1): ?>
                    <div class="cg-note quiet">One person across
                      <?= htmlspecialchars(implode(' and ', $addrs)) ?>.</div>
                  <?php endif; ?>
                  <?php /* The cap control lives in here now. Marking somebody
                           not capped happens a handful of times a year, and a
                           text box and a button on every row the rest of the
                           time is a column of furniture. */ ?>
                  <?php if (!$cgReadOnly): ?>
                    <form class="cg-cap" method="post">
                      <?= csrfField() ?>
                      <input type="hidden" name="person_key"   value="<?= htmlspecialchars($lp['key']) ?>">
                      <input type="hidden" name="person_email" value="<?= htmlspecialchars($lp['email']) ?>">
                      <input type="hidden" name="person_name"  value="<?= htmlspecialchars($lp['name']) ?>">
                      <?php if (empty($lp['capped'])): ?>
                        <span>Not capped &mdash; <?= htmlspecialchars($lp['exempt_reason']) ?></span>
                        <button type="submit" name="action" value="exempt_off">Apply the cap</button>
                      <?php else: ?>
                        <input type="text" name="reason" maxlength="200"
                               placeholder="why, e.g. district support teacher"
                               aria-label="Why the cap does not apply">
                        <button type="submit" name="action" value="exempt_on">Not capped</button>
                      <?php endif; ?>
                    </form>
                  <?php endif; ?>
                  <?php if (!empty($lp['apps'])): ?>
                    <div class="cg-note quiet" style="margin-top:.3rem;">
                      <?php foreach ($lp['apps'] as $ap): ?>
                        <div>
                          <?php /* All, not the default Review: Review lists pending
                                   grants only, so an approved one had no card to
                                   land on. A folded grant's card is its primary's. */
                                $apTo = (int)$ap['id'];
                                foreach ($allApps as $fa) {
                                    if ((int)$fa['id'] === $apTo && !empty($fa['duplicate_of'])) {
                                        $apTo = (int)$fa['duplicate_of'];
                                        break;
                                    }
                                } ?>
                          <a href="?view=all&amp;year=<?= (int)$year ?>#app-<?= $apTo ?>">#<?= (int)$ap['id'] ?></a>
                          · <?= htmlspecialchars($ap['role']) ?>
                          · <?= htmlspecialchars($ap['status']) ?>
                          · <?php
                              $ad = $datesOfApp[(int)$ap['id']] ?? [];
                              echo $ad
                                  ? htmlspecialchars(implode(', ', array_map(function ($d) {
                                        return date('M j', strtotime((string)$d));
                                    }, $ad)))
                                  : '<span title="No usable dates on this application, so these '
                                    . 'days could not be checked against the others.">'
                                    . cgDaysWord($ap['days']) . ', no dates</span>';
                            ?>
                          <?php if (empty($ap['exact'])): ?>
                            <?php /* Two words on the lines where it is true,
                                     rather than a paragraph on every teacher.
                                     The days CSV says the same thing, and the
                                     two have to agree about which days were
                                     attributed by matching a typed name. */ ?>
                            · <span style="color:var(--gray-400);"
                                    title="Matched by name. Collaborators are typed names, so this application's days were attributed by matching the name rather than by an email address.">by name</span>
                          <?php endif; ?>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                </td>
              </tr>
          </tbody>
          <?php endforeach; ?>
        </table>
        <?php
          /*
           * Folded away, and written as rules rather than paragraphs.
           *
           * Every one of these sentences was added to explain a figure that
           * had surprised someone, and together they became a wall of prose
           * under a table — which nobody reads, so the explaining stopped
           * working. Kept because a successor needs them, closed because a
           * working page should not have to argue for itself.
           */
        ?>
        <details class="cg-how">
          <summary>How these figures are worked out</summary>
          <dl>
            <dt>Days per teacher, not per application</dt>
            <dd>An application releases the lead <em>and</em> everyone named on it, each
                for the same days.</dd>

            <dt>A day counts once</dt>
            <dd>However many applications claim it — the same collaboration entered
                twice is one absence, not two. Applications with no usable dates can't
                be checked, and say so when opened.</dd>

            <dt>&ldquo;Not capped&rdquo;</dt>
            <dd>For teachers whose release costs the local nothing, a district support
                teacher say. They keep their days and lose the limit, and their days are
                not in <strong>Release days approved</strong>.</dd>

            <dt>Collaborators are typed names</dt>
            <dd>Matched against Contacts and against everyone who applied this year.
                <strong>no match</strong> means neither worked, so those days sit under
                the name as typed and may belong to someone already listed. Adding them
                to Contacts, or typing their address on the application, settles it.</dd>

          </dl>
        </details>
      </div>
    </details>
    <?php endif; ?>

    <?php if (!$cgReadOnly && in_array($view, ['followup', 'all'], true)): ?>
    <form class="cg-inv-upload" method="post" enctype="multipart/form-data">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="invoice-read">
      <label>District invoice
        <input type="file" name="invoice" accept="application/pdf,image/*" required>
      </label>
      <button type="submit" class="btn ft-save" data-busy="Reading…">Read it</button>
    </form>
    <?php endif; ?>

    <?php if ($cgInvReview !== null):
      $rvRows = $cgInvReview['rows'];
      $rvHit  = array_values(array_filter($rvRows, fn($r) => $r['match'] !== null));
      $rvMiss = count($rvRows) - count($rvHit); ?>
    <div class="cg-inv-review">
      <div class="cg-inv-head">
        <?php foreach ($cgInvReview['invoices'] as $iv): ?>
          <div><strong>Invoice <?= htmlspecialchars($iv['invoice_number'] ?: '?') ?></strong>
            <?= $iv['invoice_date'] ? '· ' . htmlspecialchars(date('M j, Y', strtotime($iv['invoice_date']) ?: time())) : '' ?>
            · <?= htmlspecialchars($iv['description']) ?>
            · $<?= number_format($iv['total'], 2) ?>
            <?php foreach ($iv['adjustments'] as $adj): ?>
              <span class="cg-inv-adj">less $<?= number_format((float)$adj['amount'], 2) ?> for <?= htmlspecialchars((string)$adj['label']) ?> — not applied</span>
            <?php endforeach; ?>
            <?php foreach ($iv['unsplit'] ?? [] as $us): ?>
              <span class="cg-inv-adj"><?= htmlspecialchars($us) ?> — not matched</span>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?>
      </div>
      <?php if (!$rvHit): ?>
        <p class="cg-inv-none">Nobody on this invoice matches a grant<?= $rvMiss ? ' (' . $rvMiss . ' released ' . ($rvMiss === 1 ? 'teacher' : 'teachers') . ', none on a grant)' : '' ?>.</p>
      <?php else: ?>
      <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="invoice-apply">
        <table class="cg-inv-table">
          <thead><tr><th></th><th>On the invoice</th><th>Date</th><th>Cost</th><th>Grant</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($rvHit as $i => $r): $m = $r['match']; ?>
            <tr>
              <td><input type="checkbox" name="pick[]" value="<?= $i ?>" aria-label="Save this one"
                         <?= ($m['label'] === 'match' && $m['already'] === '' && $r['invoice_number'] !== '') ? 'checked' : '' ?>
                         <?= ($m['already'] !== '' && empty($m['choices'])) || $r['invoice_number'] === '' ? 'disabled' : '' ?>>
                <input type="hidden" name="pick_date[<?= $i ?>]" value="<?= htmlspecialchars($r['date']) ?>">
                <input type="hidden" name="pick_app[<?= $i ?>]" value="<?= (int)$m['app_id'] ?>">
                <input type="hidden" name="pick_person[<?= $i ?>]" value="<?= htmlspecialchars($m['person']) ?>">
                <input type="hidden" name="pick_inv[<?= $i ?>]" value="<?= htmlspecialchars($r['invoice_number']) ?>">
                <input type="hidden" name="pick_cost[<?= $i ?>]" value="<?= htmlspecialchars((string)$r['cost']) ?>"></td>
              <td><?= htmlspecialchars($r['name']) ?></td>
              <td><?= $r['date'] ? date('M j', strtotime($r['date'])) : '—' ?></td>
              <td class="cg-grid-num">$<?= number_format($r['cost'], 2) ?></td>
              <td><?php if (!empty($m['choices'])): ?>
                  <select name="pick_target[<?= $i ?>]" class="ft-merge" aria-label="Which grant">
                    <option value="">Which grant?</option>
                    <?php foreach ($m['choices'] as $ch): ?>
                      <option value="<?= (int)$ch['app_id'] ?>|<?= htmlspecialchars($ch['person']) ?>"><?=
                        htmlspecialchars($ch['person'] . ' on ' . $ch['applicant'] . "'s grant") ?><?= $ch['already'] !== '' ? ' (already on it)' : '' ?></option>
                    <?php endforeach; ?>
                  </select>
                <?php else: ?>
                  <?= htmlspecialchars($m['person']) ?> <span class="cg-grid-none">on <?= htmlspecialchars($m['applicant']) ?>'s grant</span>
                <?php endif; ?></td>
              <td><span class="cg-costed<?= $m['label'] === 'match' || $m['already'] !== '' ? ' done' : '' ?>"><?=
                  $m['already'] === 'saved' ? 'already saved' : ($m['already'] === 'by hand' ? 'entered by hand' : ($m['label'] === 'match' ? 'match' : 'check')) ?></span>
                <?php if ($r['invoice_number'] === '') $m['why'][] = 'no invoice number could be read — enter this one by hand'; ?>
                <?php if ($m['why']): ?><span class="cg-inv-why"><?= htmlspecialchars(implode('; ', $m['why'])) ?></span><?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <div class="cg-inv-foot">
          <button type="submit" class="btn btn-approve">Save ticked costs</button>
          <?php if ($rvMiss): ?><span class="cg-grid-none"><?= $rvMiss ?> other released <?= $rvMiss === 1 ? 'teacher' : 'teachers' ?> on the invoice, not on a grant — not saved.</span><?php endif; ?>
        </div>
      </form>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (empty($shownApps)): ?>
      <div class="empty-state">
        <?php if (empty($apps)): ?>
          No applications yet for this school year.
        <?php elseif ($view === 'review'): ?>
          Nothing waiting for a decision. <a href="?view=all&amp;year=<?= $year ?>">See all
          <?= count($apps) ?> applications</a>.
        <?php elseif ($view === 'followup'): ?>
          Every approved grant has an invoice and a cost for each person on it.
          <a href="?view=all&amp;year=<?= $year ?>">See all applications</a>.
        <?php endif; ?>
      </div>

    <?php elseif ($cgReadOnly): ?>
      <!-- ══ READ ALL VIEW ════════════════════════════════════════ -->
      <div class="read-list">
        <?php foreach ($shownApps as $app):
          $sc   = $statusColour[$app['status']] ?? $statusColour['pending'];
          $days = (int)$app['days_requested'];
        ?>
        <div class="read-card">
          <div class="read-card-head">
            <div>
              <h3><?= htmlspecialchars($app['applicant_name']) ?></h3>
              <div class="rc-meta">
                <?= htmlspecialchars(implode(' · ', array_filter([trim((string)$app['school']),
                      trim((string)$app['position']),
                      'submitted ' . date('M j, Y', strtotime($app['submitted_at']))], 'strlen'))) ?>
              </div>
            </div>
            <span class="app-status-badge" style="background:<?= $sc['bg'] ?>;border-color:<?= $sc['border'] ?>;color:<?= $sc['text'] ?>;">
              <?= $sc['label'] ?>
            </span>
          </div>

          <div class="read-card-body">
            <?php $foldedR = $foldedUnder[(int)$app['id']] ?? []; ?>
            <?php if ($foldedR): ?>
            <?php // The read-through is the meeting copy, and this is the only
                  // place a folded application appears. Left out, an approved
                  // grant would be missing from the record read aloud. ?>
            <div class="read-fact" style="width:100%;">
              <strong>Also submitted separately for this collaboration:</strong>
              <?= htmlspecialchars(implode(', ', array_map(function ($f) {
                    return '#' . (int)$f['id'] . ' ' . $f['applicant_name']
                         . ' (' . ucfirst((string)$f['status']) . ')';
                  }, $foldedR))) ?> — costed here, not separately.
            </div>
            <?php endif; ?>
            <div class="read-facts">
              <div class="read-fact"><strong>Email:</strong> <a href="mailto:<?= htmlspecialchars($app['applicant_email']) ?>"><?= htmlspecialchars($app['applicant_email']) ?></a></div>
              <div class="read-fact"><strong>Time in role:</strong> <?= htmlspecialchars($app['years_in_role'] ?: '—') ?></div>
              <div class="read-fact"><strong>Days:</strong> <?= htmlspecialchars(cgDaysLine($app)) ?></div>
              <?php
                $pdDatesR = [];
                if (!empty($app['proposed_dates'])) {
                    $pdR = json_decode($app['proposed_dates'], true);
                    if (is_array($pdR)) $pdDatesR = $pdR;
                }
              ?>
              <?php if ($pdDatesR): ?>
              <div class="read-fact" style="width:100%;">
                <strong>Proposed dates:</strong>
                <?= htmlspecialchars(cgDateList($pdDatesR, $app['date_parts'] ?? null)) ?>
              </div>
              <?php endif; ?>
              <div class="read-fact">
                <strong>Collaborator:</strong>
                <?php if ($app['has_collaborator'] && $app['collaborator_name']): ?>
                  <?php // The print card. The name is plain text here: this is
                        // the copy taken to a meeting. ?>
                  <?= htmlspecialchars($app['collaborator_name']) ?>
                <?php elseif ($app['needs_partner']): ?>
                  <em>Needs help finding partner</em>
                <?php else: ?>
                  None identified
                <?php endif; ?>
              </div>
            </div>

            <div class="read-section-label">Collaboration description</div>
            <div class="read-text"><?= htmlspecialchars($app['collaboration_desc']) ?></div>

            <div class="read-section-label">Goals</div>
            <div class="read-text"><?= htmlspecialchars($app['goals']) ?></div>

            <?php if ($app['admin_notes']): ?>
              <div class="read-section-label">Admin notes</div>
              <div class="read-text" style="color:var(--gray-500);font-style:italic;"><?= htmlspecialchars($app['admin_notes']) ?></div>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>

    <?php else: ?>
      <?php
        /* All is a list to find something in, so it is a table: one line a
         * grant, sorted by clicking a heading, and the whole application —
         * every detail and action — opening underneath the line clicked.
         * Review and Follow-through stay as open cards: there the card is the
         * job. */
        $asTable = ($view === 'all');
        $statusRank = ['approved' => 0, 'pending' => 1, 'waitlisted' => 2, 'declined' => 3];
      ?>
      <?php if ($asTable): ?>
      <div class="cg-grid-wrap">
      <table class="cg-grid" id="cg-grid" data-sort="pos" data-dir="asc">
        <thead><tr>
          <?php foreach (['applicant' => 'Applicant', 'collab' => 'Collaborator', 'date' => 'Dates',
                          'status' => 'Status', 'costed' => 'Costed', 'cost' => 'Cost',
                          'invoice' => 'Invoice'] as $ck => $cl): ?>
            <th scope="col" aria-sort="none"><button type="button" class="cg-grid-sort"
                data-key="<?= $ck ?>" onclick="cgGridSort('<?= $ck ?>')"><?= $cl ?><span class="cg-grid-ind"></span></button></th>
          <?php endforeach; ?>
        </tr></thead>
      <?php else: ?>
      <!-- ══ REVIEW VIEW — accordion ══════════════════════════════ -->
      <div class="app-list">
      <?php endif; ?>
        <?php foreach ($shownApps as $gi => $app):
          $sc   = $statusColour[$app['status']] ?? $statusColour['pending'];
          $days = (int)$app['days_requested'];
        ?>
        <?php if ($asTable):
            $gPeople = cgGrantPeople($app, $foldedUnder[(int)$app['id']] ?? []);
            $gCollab = !empty($app['has_collaborator']) ? trim((string)$app['collaborator_name']) : '';
            $gDates  = cgReleaseDates($app);
            $gInv    = trim((string)($app['invoice_number'] ?? ''));
            $gCost   = $app['status'] === 'approved'
                     ? cgCostedCount($invLines[(int)$app['id']] ?? [], $gPeople) : null;
            // Least costed first, then finished; nothing to cost sorts last ('').
            $gCostKey = $gCost === null ? ''
                      : sprintf('%d-%06.3f', $gCost[0] >= $gCost[1] ? 1 : 0, $gCost[1] ? $gCost[0] / $gCost[1] : 1);
            $gInvKey = '';
            foreach ($invLines[(int)$app['id']] ?? [] as $l) {
                $n = trim((string)$l['invoice_number']);
                if ($n !== '' && ($gInvKey === '' || strnatcasecmp($n, $gInvKey) < 0)) $gInvKey = $n;
            } ?>
        <tbody class="cg-grid-item" data-pos="<?= $gi ?>"
               data-applicant="<?= htmlspecialchars((string)$app['applicant_name']) ?>"
               data-collab="<?= htmlspecialchars($gCollab) ?>"
               data-date="<?= htmlspecialchars($gDates[0] ?? '') ?>"
               data-status="<?= $statusRank[$app['status']] ?? 9 ?>"
               data-costed="<?= $gCostKey ?>"
               data-cost="<?= ($app['release_cost'] ?? null) !== null ? sprintf('%012.2f', (float)$app['release_cost']) : '' ?>"
               data-invoice="<?= htmlspecialchars($gInvKey) ?>">
          <tr class="cg-grid-line" onclick="cgGridOpen(<?= (int)$app['id'] ?>)">
            <td><button type="button" class="cg-grid-name" aria-expanded="false"
                        aria-controls="cg-detail-<?= (int)$app['id'] ?>"
                        onclick="event.stopPropagation();cgGridOpen(<?= (int)$app['id'] ?>)"><?=
                htmlspecialchars((string)$app['applicant_name']) ?></button></td>
            <td><?= $gCollab !== '' ? htmlspecialchars($gCollab) : '<span class="cg-grid-none">—</span>' ?></td>
            <td><?= $gDates ? htmlspecialchars(implode(', ', array_map(fn($d) => date('M j', strtotime($d)), $gDates)))
                            : '<span class="cg-grid-none">—</span>' ?></td>
            <td><span class="app-status-badge" style="background:<?= $sc['bg'] ?>;border-color:<?= $sc['border'] ?>;color:<?= $sc['text'] ?>;"><?= $sc['label'] ?></span></td>
            <td><?php if ($gCost !== null): ?><span class="cg-costed<?= $gCost[0] >= $gCost[1] ? ' done' : '' ?>"><?= $gCost[0] ?>/<?= $gCost[1] ?></span><?php
                else: ?><span class="cg-grid-none">—</span><?php endif; ?></td>
            <?php /* What the grant cost, all its people together. Only an approved
                     grant is in the year's figure above, so a cost left on one
                     declined since is shown greyed: still visible, not counted. */ ?>
            <td class="cg-grid-num"><?php if (($app['release_cost'] ?? null) === null): ?><span class="cg-grid-none">—</span><?php
                elseif ($app['status'] === 'approved'): ?>$<?= number_format((float)$app['release_cost'], 2) ?><?php
                else: ?><span class="cg-grid-none" title="Not in the year's cost — this grant is <?= htmlspecialchars($app['status']) ?>.">$<?= number_format((float)$app['release_cost'], 2) ?></span><?php endif; ?></td>
            <td><?= $gInv !== '' ? htmlspecialchars($gInv) : '<span class="cg-grid-none">—</span>' ?></td>
          </tr>
          <tr class="cg-grid-detail" id="cg-detail-<?= (int)$app['id'] ?>" hidden>
            <td colspan="7">
        <?php endif; ?>
        <?php $cardLocked = cgDecisionLocked($app);
              $cardRel    = cgReleaseDates($app); ?>
        <?php // Open where the card is the job: pending in Review, paperwork in
              // Follow-through. In All it opens from its table line. ?>
        <div class="app-card open" id="app-<?= $app['id'] ?>">

          <div class="app-card-head" onclick="toggleCard(<?= $app['id'] ?>)">
            <div style="flex:1;min-width:0;">
              <div class="app-name"><?= htmlspecialchars($app['applicant_name']) ?></div>
              <div class="app-meta">
                <?= htmlspecialchars(implode(' · ', array_filter([trim((string)$app['school']),
                      trim((string)$app['position']),
                      cgDaysWord(cgEffectiveDays($app)),
                      date('M j', strtotime($app['submitted_at']))], 'strlen'))) ?>
              </div>
            </div>
            <?php if ($app['status'] === 'approved'):
                [$hc, $hn] = cgCostedCount($invLines[(int)$app['id']] ?? [],
                                           cgGrantPeople($app, $foldedUnder[(int)$app['id']] ?? [])); ?>
              <span class="cg-costed<?= $hc >= $hn ? ' done' : '' ?>"><?= $hc ?>/<?= $hn ?> costed</span>
            <?php endif; ?>
            <span class="app-status-badge" style="background:<?= $sc['bg'] ?>;border-color:<?= $sc['border'] ?>;color:<?= $sc['text'] ?>;">
              <?= $sc['label'] ?>
            </span>
            <svg class="app-card-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 12 15 18 9"/></svg>
          </div>

          <div class="app-card-body">
            <?php /* In All, the opened line leads with the costs and folds
                     the rest: the application as submitted, and the
                     decision. Everything is still there, a click away. */ ?>
            <?php if ($asTable): ?><details class="cg-fold"><summary>Application</summary><div class="cg-fold-body"><?php endif; ?>
            <?php if (!empty($app['duplicate_of'])): ?>
            <?php /* It is here because it still needs deciding, not because it
                   * is an ordinary application. Unmarked it read as a second
                   * grant for the same days, which is what the folding was
                   * meant to stop someone believing. */ ?>
            <div style="background:#fffbeb;border:1px solid #fde68a;border-radius:8px;
                        padding:.6rem .8rem;margin-bottom:.9rem;font-size:.87rem;">
              Folded under <a href="#app-<?= (int)$app['duplicate_of'] ?>">#<?= (int)$app['duplicate_of'] ?></a>
              as the same collaboration — it will be costed there, not here. Still to be
              decided, which is why it is in this queue.
              <?php if (!$cgReadOnly): ?>
                <form method="POST" style="display:inline;margin-left:.4rem;">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="collab-unfold">
                  <input type="hidden" name="app_id" value="<?= (int)$app['id'] ?>">
                  <button type="submit" class="cg-flag-link">separate them again</button>
                </form>
              <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php
              /* Anything folded under this one. Shown here because it is the
               * only place it now appears: the row of its own is gone, and an
               * application that silently vanished from the year would be
               * worse than the double-costing this fixes. */
              $folded = $foldedUnder[(int)$app['id']] ?? [];
            ?>
            <?php if ($folded): ?>
            <div style="background:#f8fafc;border:1px solid var(--border);border-radius:8px;
                        padding:.7rem .85rem;margin-bottom:.9rem;font-size:.87rem;">
              <strong>Also submitted separately for this collaboration</strong>
              <?php foreach ($folded as $f): ?>
                <div style="margin-top:.35rem;display:flex;gap:.6rem;align-items:center;flex-wrap:wrap;">
                  <span>#<?= (int)$f['id'] ?> <?= htmlspecialchars($f['applicant_name']) ?>
                    <span style="color:var(--gray-500);">·
                      <?= htmlspecialchars(ucfirst((string)$f['status'])) ?> ·
                      <?= date('M j', strtotime((string)$f['submitted_at'])) ?></span></span>
                  <?php if (!$cgReadOnly): ?>
                  <form method="POST" style="display:inline;">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="collab-unfold">
                    <input type="hidden" name="app_id" value="<?= (int)$f['id'] ?>">
                    <button type="submit" class="cg-flag-link">separate them again</button>
                  </form>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
              <div style="color:var(--gray-500);font-size:.8rem;margin-top:.45rem;">
                Still decided on its own merits and still counted against the applicant's
                days; costed here, because it is one set of TTOCs.
              </div>
            </div>
            <?php endif; ?>
            <div class="app-detail-grid">
              <div class="app-detail-item">
                <div class="dl">Email</div>
                <div class="dd"><a href="mailto:<?= htmlspecialchars($app['applicant_email']) ?>"><?= htmlspecialchars($app['applicant_email']) ?></a></div>
              </div>
              <div class="app-detail-item">
                <div class="dl">Time in role</div>
                <div class="dd"><?= htmlspecialchars($app['years_in_role'] ?: '—') ?></div>
              </div>
              <div class="app-detail-item">
                <div class="dl">Days requested</div>
                <div class="dd">
                  <?= cgFmtDays($app['days_requested']) ?>
                  <?php /*
                   * The editor has always taken an id for a signed-in admin and
                   * has always let one edit a locked or declined application —
                   * it was simply never linked from here, so the only way in
                   * was to email the applicant a link and ask them to do it.
                   *
                   * Here rather than in the actions below, because days are what
                   * people ask to change. Days requested is the number of
                   * proposed dates, so the editor changes the dates and the
                   * count follows; a box for the number on its own would let the
                   * two disagree.
                   */ ?>
                  <?php // The print view renders its own read-only card and never
                        // reaches this markup, so no guard is needed here. ?>
                  <a class="cg-edit-link"
                     href="../collab-grant-edit.php?id=<?= (int)$app['id'] ?>"
                     title="Change the dates, and anything else on the application">change</a>
                </div>
              </div>
              <?php
                $pdDates = [];
                if (!empty($app['proposed_dates'])) {
                    $pd = json_decode($app['proposed_dates'], true);
                    if (is_array($pd)) $pdDates = $pd;
                }
              ?>
              <?php if ($pdDates): ?>
              <div class="app-detail-item">
                <div class="dl">Proposed dates</div>
                <div class="dd">
                  <?php $pdPart = cgPartsOf($app);
                        foreach ($pdDates as $pd): ?>
                    <span style="display:inline-block;background:#e8f5ed;border:1px solid #b3d9bf;border-radius:20px;padding:.15rem .65rem;font-size:.82rem;font-weight:600;color:#1a5c2e;margin:.1rem .2rem .1rem 0;">
                      <?= date('D, M j Y', strtotime($pd)) ?><?= isset($pdPart[$pd]) ? ' · ' . htmlspecialchars(cgPartLabel($pdPart[$pd])) : '' ?>
                    </span>
                  <?php endforeach; ?>
                </div>
              </div>
              <?php endif; ?>
              <?php /* Full width, below the short facts. As an ordinary
                       cell it stretched the row to its own height and left
                       a field of white under Email and Time in role. */ ?>
              <div class="app-detail-item" style="grid-column:1/-1;">
                <div class="dl">Collaborator</div>
                <div class="dd">
                  <?php if ($app['has_collaborator'] && $app['collaborator_name']): ?>
                    <?php /* Editable in place, one box per person. Applicants
                             type these from memory and get them wrong, and
                             this card is where you are when you notice.
                             Cut at the separators and nothing more, so the
                             boxes always show what the field holds and
                             saving puts back what was shown. Whether two
                             pieces are really two teachers is the ledger's
                             question, not this box's. */
                          $cNames = cgNameParts((string)$app['collaborator_name']); ?>
                    <span class="cg-printname"><?= htmlspecialchars($app['collaborator_name']) ?></span>
                    <form class="cg-rename" method="post">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="collab-rename">
                      <input type="hidden" name="app_id" value="<?= (int)$app['id'] ?>">
                      <div class="cg-names">
                        <?php // Completes from Contacts. A name that matches a
                              // contact is a name the ledger can count under
                              // one person, so picking from the list is also
                              // what stops a teacher's days splitting in two. ?>
                        <?php foreach (array_merge($cNames, ['']) as $cn): ?>
                          <input type="text" name="collaborator_name[]" maxlength="255"
                                 list="cg-contact-names" autocomplete="off"
                                 placeholder="<?= $cn === '' ? 'another collaborator' : '' ?>"
                                 value="<?= htmlspecialchars($cn) ?>"
                                 aria-label="Collaborator's name">
                        <?php endforeach; ?>
                      </div>
                      <button type="submit">Save</button>
                    </form>
                    <?php /* The collaborator's school is not shown. There is
                             one school on the application and there may be
                             several collaborators, so it cannot say whose it
                             is — and a label that might be about the wrong
                             person is worse than no label. */ ?>
                    <?php // Where the telling stands. A cleared row leaves the panel but
                          // must not leave the record: "we chose not to write to them" and
                          // "we emailed them" have to stay tellable apart for ever. ?>
                    <?php if (!empty($app['collab_notified_at'])): ?>
                      <div style="font-size:.78rem;color:var(--gray-500);font-weight:400;margin-top:.15rem;">
                        Emailed <?= htmlspecialchars(date('M j, Y', strtotime((string)$app['collab_notified_at']))) ?>
                      </div>
                    <?php elseif (!empty($app['collab_waived_at'])): ?>
                      <div style="font-size:.78rem;color:var(--gray-500);font-weight:400;margin-top:.15rem;">
                        Not emailed &mdash; cleared
                        <?= htmlspecialchars(date('M j, Y', strtotime((string)$app['collab_waived_at']))) ?><?php
                          if (trim((string)($app['collab_waived_by'] ?? '')) !== ''): ?>
                          by <?= htmlspecialchars($app['collab_waived_by']) ?><?php endif; ?>.
                        <form method="POST" style="display:inline;">
                          <?= csrfField() ?>
                          <input type="hidden" name="action" value="collab-unwaive">
                          <input type="hidden" name="app_id" value="<?= (int)$app['id'] ?>">
                          <button type="submit" class="cg-flag-link">Put it back on the list</button>
                        </form>
                      </div>
                    <?php endif; ?>
                  <?php elseif ($app['needs_partner']): ?>
                    <em style="color:var(--gray-500);">Needs help finding partner</em>
                  <?php else: ?>
                    <em style="color:var(--gray-500);">None</em>
                  <?php endif; ?>
                </div>
              </div>
            </div>

            <?php if ($view !== 'followup'): ?>
            <div class="app-text-label">Collaboration description</div>
            <div class="app-text-block"><?= htmlspecialchars($app['collaboration_desc']) ?></div>

            <div class="app-text-label">Goals</div>
            <div class="app-text-block"><?= htmlspecialchars($app['goals']) ?></div>
            <?php endif; ?>
            <?php if ($asTable): ?></div></details><?php endif; ?>



            <?php if ($asTable): ?><details class="cg-fold"><summary>Decision<?=
                $cardLocked ? ' <span class="cg-grid-none">· ' . htmlspecialchars(ucfirst((string)$app['status'])) . ', closed</span>' : '' ?></summary><div class="cg-fold-body"><?php endif; ?>
            <?php if ($cardLocked): ?>
              <p class="cg-closed"><?= htmlspecialchars(ucfirst((string)$app['status'])) ?><?=
                ($app['status'] === 'approved' && ($app['days_approved'] ?? null) !== null) ? ' for ' . htmlspecialchars(cgDaysWord($app['days_approved'])) : '' ?>.
                The release <?= count($cardRel) === 1 ? 'day was' : 'days were' ?>
                <?= htmlspecialchars(implode(', ', array_map(fn($d) => date('M j', strtotime($d)), $cardRel))) ?>,
                so the decision is closed.</p>
              <?php if (trim((string)$app['admin_notes']) !== ''): ?>
                <div class="app-text-label">Internal notes</div>
                <div class="app-text-block" style="font-style:italic;"><?= htmlspecialchars($app['admin_notes']) ?></div>
              <?php endif; ?>
            <?php elseif ($view !== 'followup'): ?>
            <div class="cg-decision">
              <?php
                // Both people on an application spend days, so the lead's standing
                // and the collaborator's are both worth seeing before deciding.
                $standings = [['Applicant', cgPersonDays($year, $app['applicant_email'], $app['applicant_name']), $app['applicant_name']]];
                if (trim((string)$app['collaborator_name']) !== '' && !empty($app['has_collaborator'])) {
                    /* Asked under the address the ledger counted them under,
                     * not under their name alone. Passing '' here looked them
                     * up by name, found nothing where the ledger had keyed
                     * them by the address the applicant typed, and reported a
                     * collaborator who had been emailed and charged a day as
                     * "0 of 3 days, no match". */
                    $standings[] = ['Collaborator',
                                    cgPersonDays($year, cgCollaboratorKeyEmail($app),
                                                 $app['collaborator_name']),
                                    $app['collaborator_name']];
                }
              ?>
              <?php
                /* The case worth acting on: the ledger is counting this
                 * collaborator under an address the contact list has never
                 * heard of, so the next application naming them without it
                 * starts a second row for the same teacher.
                 *
                 * Screened against the primary addresses already in memory
                 * before any of it reaches the database. Asked outright, every
                 * card on the page cost two queries to tell us there was
                 * nothing to offer. */
                $linkAddr = cgCollaboratorKeyEmail($app);
                /* Two questions, not one. Whether the address is on anybody's
                 * record is what is worth warning about; whether a contact can
                 * be named is only whether the one-press fix can be offered.
                 * Gating the warning on the offer hid it in the worse case of
                 * the two — an address nobody holds and a name matching
                 * nobody, which used to at least say "no match". */
                $addrOnFile = $linkAddr === '' || isset(cgContactPrimaries()[$linkAddr]);
                $linkTo     = $addrOnFile ? null : cgCollaboratorLinkTarget($app);
              ?>
              <div style="background:var(--off-white);border:1px solid var(--border);border-radius:8px;
                          padding:.7rem .85rem;margin:.75rem 0;font-size:.85rem;">
                <?php foreach ($standings as [$role, $p, $who]): ?>
                  <div class="cg-standing">
                    <span class="cg-standing-who"><?= htmlspecialchars($who) ?></span>
                    <span class="cg-standing-role"><?= $role ?></span>
                    <?php if (empty($p['capped'])): ?>
                      <span class="cg-standing-days"><?= cgDaysWord($p['used']) ?><?php
                        ?><?= $p['pending'] > 0 ? ' (' . cgFmtDays($p['pending']) . ' awaiting)' : '' ?></span>
                      <span class="cg-tag" title="<?= htmlspecialchars($p['exempt_reason']) ?>">not capped</span>
                    <?php else: ?>
                      <span class="cg-standing-days<?= $p['over'] ? ' over' : '' ?>">
                        <?= cgFmtDays($p['used']) ?> of <?= CG_DAY_CAP ?> days<?php
                          ?><?= $p['pending'] > 0 ? ' (' . cgFmtDays($p['pending']) . ' awaiting)' : '' ?>
                      </span>
                      <?php if ($p['over']): ?>
                        <span class="cg-tag over">over the limit</span>
                      <?php elseif ($p['used'] <= 0): ?>
                        <span class="cg-tag good">hasn't used the fund</span>
                      <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($role === 'Collaborator' && !$addrOnFile): ?>
                      <span class="cg-tag approx"
                            title="<?= htmlspecialchars($linkAddr) ?> is not on anybody's contact record, so days charged to it sit apart from the rest of theirs.">address not on file</span>
                      <?php if ($linkTo && !$cgReadOnly): ?>
                      <?php /* Its own form. As a button inside the decide form
                               it was that form's first submit, so Enter in
                               "Days to grant" fired this instead of approving,
                               and on OK it linked the address and threw the
                               typed days away. */ ?>
                      <?php // app-action-form, which @media print hides: a
                            // button nobody can press has no business on paper. ?>
                      <form class="cg-linkform" method="post" style="display:inline;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="link_collab_email">
                        <input type="hidden" name="app_id" value="<?= (int)$app['id'] ?>">
                        <?php // Checked against the page's own answer, never trusted. ?>
                        <input type="hidden" name="contact_id" value="<?= (int)$linkTo['id'] ?>">
                        <button type="submit" class="cg-linkbtn"
                                onclick="return confirm(<?= htmlspecialchars(json_encode(
                                    'Add ' . $linkAddr . ' to ' . $linkTo['name']
                                    . "'s contact?\n\nTheir collaboration days will count together from then on, here and on every other page."), ENT_QUOTES) ?>)">
                          link to <?= htmlspecialchars($linkTo['name']) ?>
                        </button>
                      </form>
                      <?php endif; ?>
                    <?php elseif (strpos((string)($p['key'] ?? ''), 'n:') === 0): ?>
                      <span class="cg-tag approx"
                            title="This name matched no contact and no applicant this year, so these days are attributed to the name as typed and could belong to someone else.">no match</span>
                    <?php elseif (!$p['exact']): ?>
                      <span class="cg-tag approx"
                            title="Part of this total comes from an application where the person was named as a collaborator. Collaborators are typed names, so those days were attributed by matching the name to this person rather than by an email address.">name match</span>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
                <?php if (!in_array($app['status'], ['approved', 'pending'], true)): ?>
                  <?php // Worth saying only when it is surprising: a declined or
                        // waitlisted application is not in the figures above. ?>
                  <div class="cg-standing-foot">Not counted above —
                    this application is <?= htmlspecialchars($app['status']) ?>.</div>
                <?php endif; ?>
              </div>

              <?php /* The decide form opens after the standings, so the
                       "link to …" button above can be a form of its own
                       without nesting one inside another. */ ?>
              <form class="app-action-form" method="post" id="decide-<?= (int)$app['id'] ?>">
              <?= csrfField() ?>
              <input type="hidden" name="app_id" value="<?= $app['id'] ?>">

              <?php if ($app['status'] === 'approved' && ($app['days_approved'] ?? null) !== null
                        && abs((float)$app['days_approved'] - (float)$app['days_requested']) > 0.001): ?>
                <div style="font-size:.84rem;color:#92400e;background:#fffbeb;border:1px solid #fde68a;
                            border-radius:8px;padding:.5rem .7rem;margin-bottom:.6rem;">
                  <?= cgDaysWord($app['days_approved']) ?>
                  granted, <?= cgFmtDays($app['days_requested']) ?> now requested.
                </div>
              <?php endif; ?>

              <?php $grantList = cgAppDayParts($app);
                    // What was decided per date, "not granted" included, when it
                    // still matches the dates listed; else what was asked.
                    $grantWas  = cgGrantedParts($app);
                    $isGranted = ($app['status'] ?? '') === 'approved' && ($app['days_approved'] ?? null) !== null;
                    // Approved before decisions were kept per date: the dates
                    // still say it when they add up to what was granted.
                    if (!$grantWas && $isGranted) $grantWas = cgAppDateWeights($app);
                    /* Granted, but the total cannot be put on particular dates
                     * (fewer granted than listed, or the dates moved since).
                     * Defaulting to what was asked would re-grant the lot on
                     * an unchanged re-approval, so each date has to be chosen. */
                    $mustChoose = $isGranted && !$grantWas;
                    $fieldCss  = 'border:1px solid var(--border);border-radius:7px;padding:.4rem .5rem;'
                               . 'font-size:.88rem;font-family:inherit;background:var(--white);'; ?>
              <?php if ($grantList): ?>
                <fieldset class="cg-grant-dates">
                  <legend>Days to grant</legend>
                  <input type="hidden" name="grant_by_date" value="1">
                  <?php foreach ($grantList as $gd => $gp):
                      $gv = $mustChoose ? '' : (array_key_exists($gd, $grantWas) ? cgFmtDays($grantWas[$gd]) : cgFmtDays($gp)); ?>
                    <label>
                      <span><?= date('D M j', strtotime($gd)) ?></span>
                      <select name="grant[<?= htmlspecialchars($gd) ?>]" style="<?= $fieldCss ?>"<?= $mustChoose ? ' required' : '' ?>>
                        <?php if ($mustChoose): ?><option value="" selected>Choose…</option><?php endif; ?>
                        <?php foreach (CG_DAY_PARTS as $pk => $pl): ?>
                          <option value="<?= (string)$pk ?>"<?= (string)$pk === $gv ? ' selected' : '' ?>><?=
                            htmlspecialchars($pl) ?><?= abs((float)$pk - $gp) < 0.001 && $gp < 1 ? ' — asked' : '' ?></option>
                        <?php endforeach; ?>
                        <option value="0"<?= $gv === '0' ? ' selected' : '' ?>>Not granted</option>
                      </select>
                    </label>
                  <?php endforeach; ?>
                  <span class="cg-field-note">Charged to both teachers on this application.</span>
                </fieldset>
              <?php else: ?>
              <label style="font-size:.85rem;font-weight:600;color:var(--gray-600);
                            display:block;margin-bottom:.6rem;max-width:230px;">
                Days to grant
                <input type="number" name="days_approved" min="0.01" max="<?= CG_DAY_CAP ?>" step="0.01" list="cg-part-days"
                       inputmode="decimal"
                       value="<?= cgFmtDays(($app['days_approved'] ?? null) !== null
                                        ? $app['days_approved'] : $app['days_requested']) ?>"
                       style="width:100%;border:1px solid var(--border);border-radius:7px;
                              padding:.45rem .6rem;font-size:.9rem;font-family:inherit;
                              box-sizing:border-box;margin-top:.25rem;">
                <span class="cg-field-note">Charged to both teachers on this application.</span>
              </label>
              <?php endif; ?>

              <?php /*
               * Edit takes the place Waitlist had.
               *
               * Editing on somebody's behalf is asked for far more often than
               * waitlisting, and it was folded away while Waitlist sat in the
               * decision row — so the common job was the hidden one. Waitlist
               * moves down with the other occasional actions rather than being
               * removed: it is a real status, applications are in it, and it
               * still shows on the card and in the figures.
               *
               * A link, not a submit: this form posts a decision, and Edit is
               * not one. It carries the button's look so the row reads as one
               * set of things you can do here.
               */ ?>
              <div class="app-action-btns">
                <button type="submit" name="action" value="approved"   class="btn btn-approve">✓ Approve &amp; notify applicant</button>
                <a href="../collab-grant-edit.php?id=<?= (int)$app['id'] ?>" class="btn btn-edit">Edit application</a>
                <button type="submit" name="action" value="declined"   class="btn btn-decline" formnovalidate>Decline</button>
                <?php if ($app['status'] !== 'pending'): ?>
                  <button type="submit" name="action" value="pending" formnovalidate class="btn" style="border:1px solid var(--border);background:#fff;color:var(--gray-500);">Reset to pending</button>
                <?php endif; ?>
              </div>

              <label style="font-size:.85rem;font-weight:600;color:var(--gray-600);">
                Internal notes
                <textarea name="admin_notes" rows="2" placeholder="Only you see these…"><?= htmlspecialchars($app['admin_notes'] ?? '') ?></textarea>
              </label>
              <div class="app-action-btns" style="margin-top:.5rem;">
                <button type="submit" name="action" value="save_notes" formnovalidate class="btn btn-edit">Save notes</button>
              </div>
            </form>
            </div>
            <?php else: ?>
              <?php if (trim((string)$app['admin_notes']) !== ''): ?>
                <div class="app-text-label">Internal notes</div>
                <div class="app-text-block" style="font-style:italic;"><?= htmlspecialchars($app['admin_notes']) ?></div>
              <?php endif; ?>
              <p class="cg-followup-hint"><a href="?view=all&amp;year=<?= $year ?>#app-<?= (int)$app['id'] ?>">Change the decision or the days →</a></p>
            <?php endif; ?>

            <?php if (!$cardLocked): ?>
            <?php /*
             * Kept out of the decision path on purpose — these are wanted
             * perhaps twice a term, and they used to sit between the goals and
             * the decision, which is the one place nothing should.
             *
             * But the summary said "other things you can do", which names
             * nothing, so the edit was effectively unfindable: somebody looking
             * for it read straight past this line and concluded the feature did
             * not exist. Folded away is fine. Unlabelled is not.
             */ ?>
            <details class="app-more">
              <summary><?= $view === 'followup'
                  ? 'Send them the edit link'
                  : 'Waitlist it, or send them the edit link' ?></summary>
              <div class="app-more-body">
                <?php /*
                 * Submits the decision form above rather than carrying its own.
                 *
                 * The handler writes admin_notes on every status change, so a
                 * separate form here would have had to repost the notes — and
                 * would still have thrown away anything typed into the box and
                 * not yet saved. Pointing at the real form keeps the notes, the
                 * day count and the token exactly as they are on screen.
                 */ ?>
                <?php // Only where the decision form exists. Follow-through does
                      // not render it, so the button had no owner there: the click
                      // did nothing at all while the summary promised otherwise. ?>
                <?php if ($view !== 'followup'): ?>
                <p style="margin:0 0 .6rem;">
                  <button type="submit" form="decide-<?= (int)$app['id'] ?>"
                          name="action" value="waitlisted" class="btn app-more-btn" formnovalidate>
                    Waitlist this application
                  </button>
                  <span class="app-more-note">Holds it without deciding; the days are not counted.</span>
                </p>
                <?php endif; ?>
                <?php if (!empty($app['edited_at'])): ?>
                <p class="app-more-note" style="margin:0 0 .6rem;">
                  Last changed <?= date('M j, Y', strtotime($app['edited_at'])) ?>
                  by <?= htmlspecialchars($app['edited_by']) ?>.
                </p>
                <?php endif; ?>
                <form method="post">
                  <?= csrfField() ?>
                  <input type="hidden" name="app_id" value="<?= (int)$app['id'] ?>">
                  <input type="hidden" name="action" value="resend_link">
                  <button type="submit" class="btn app-more-btn">
                    <?= !empty($app['link_sent_at']) ? 'Send the edit link again' : 'Email them the edit link' ?>
                  </button>
                  <?php if (!empty($app['link_sent_at'])): ?>
                    <span class="app-more-note">Sent
                      <?= date('M j, Y', strtotime($app['link_sent_at'])) ?></span>
                  <?php endif; ?>
                </form>
              </div>
            </details>
            <?php endif; ?>
            <?php if ($asTable): ?></div></details><?php endif; ?>

            <?php // Only once approved: before that there is no absence to log
                  // and no invoice to record, and an empty box invites guessing. ?>
            <?php if ($app['status'] === 'approved'): ?>
            <form class="app-action-form fulfil" method="post" style="margin-top:.6rem;">
              <?= csrfField() ?>
              <input type="hidden" name="app_id" value="<?= $app['id'] ?>">
              <input type="hidden" name="action" value="fulfilment">
              <?php if ($invBlind): ?><input type="hidden" name="inv_blind" value="1"><?php endif; ?>
              <?php /* One line. An invoice number and a dollar figure are
                       both about eight characters, and they had a full-width
                       box each, a heading each and a button on its own row
                       under them — four stacked bands for two short values. */ ?>
              <div class="ft-row">
                <span class="ft-head">Follow-through</span>
                <?php /* A row per person released: each is a TTOC of their
                         own, billed on its own invoice. A line for anyone no
                         longer on the grant, or for the grant as a whole (what
                         was recorded before lines had a person), stays shown
                         below them, so saving never drops a figure unseen. */
                      $myLines  = $invLines[(int)$app['id']] ?? [];
                      $myDetail = cgGrantPeopleDetail($app, $foldedUnder[(int)$app['id']] ?? []);
                      $myPeople = array_column(array_filter($myDetail, fn($d) => !$d['exempt']), 'name');
                      $myFree   = array_values(array_filter($myDetail, fn($d) => (bool)$d['exempt']));
                      $shownLines = [];
                      $used = [];
                      foreach ($myPeople as $pn) {
                          $found = false;
                          foreach ($myLines as $i => $ln) {
                              if (!isset($used[$i]) && cgNameKey((string)$ln['person']) === cgNameKey($pn)) {
                                  $used[$i] = true; $found = true;
                                  $shownLines[] = ['person' => $pn] + $ln;
                              }
                          }
                          if (!$found) $shownLines[] = ['person' => $pn, 'invoice_number' => '', 'amount' => null];
                      }
                      foreach ($myLines as $i => $ln) if (!isset($used[$i])) $shownLines[] = $ln;
                      [$costedN, $peopleN] = cgCostedCount($myLines, $myPeople); ?>
                <span class="ft-lines">
                  <?php foreach ($shownLines as $ln): $lp = (string)$ln['person']; ?>
                    <span class="ft-line">
                      <input type="hidden" name="inv_person[]" value="<?= htmlspecialchars($lp) ?>">
                      <span class="ft-who"><?= $lp !== '' ? htmlspecialchars($lp) : 'Whole grant' ?></span>
                      <?php /* A name nobody can identify — no address, no contact
                               of that spelling — is usually someone else on the
                               grant, misspelled. Offered nowhere else, and never
                               for a field holding several names it could not
                               split, which a merge would cut down to one. */
                            $mDet = null;
                            foreach ($myDetail as $md) if (cgNameKey($md['name']) === cgNameKey($lp)) $mDet = $md;
                            $mOffer = $lp !== '' && $mDet && !$mDet['known'] && $mDet['from']
                                   && count($myPeople) > 1 && !preg_match('/,|&|\/|\band\b/i', $lp); ?>
                      <?php if ($mOffer): ?>
                        <select name="inv_merge[]" class="ft-merge" aria-label="Same person as">
                          <option value="">Same person as…</option>
                          <?php foreach ($myPeople as $op): if (cgNameKey($op) === cgNameKey($lp)) continue; ?>
                            <option value="<?= htmlspecialchars($op) ?>"><?= htmlspecialchars($op) ?></option>
                          <?php endforeach; ?>
                        </select>
                      <?php else: ?>
                        <input type="hidden" name="inv_merge[]" value="">
                      <?php endif; ?>
                      <label class="ft-f">Invoice
                        <input type="text" name="invoice_number[]" maxlength="100" style="width:7.5rem;"
                               value="<?= htmlspecialchars((string)$ln['invoice_number']) ?>">
                      </label>
                      <label class="ft-f">Cost
                        <input type="number" name="release_cost[]" step="0.01" min="0"
                               placeholder="—" style="width:6.5rem;"
                               value="<?= $ln['amount'] !== null ? number_format((float)$ln['amount'], 2, '.', '') : '' ?>">
                      </label>
                    </span>
                  <?php endforeach; ?>
                  <?php foreach ($myFree as $fr): ?>
                    <span class="ft-line ft-free"><span class="ft-who"><?= htmlspecialchars($fr['name']) ?></span>
                      not capped, no cost<?= $fr['exempt'] !== 'not capped' ? ' — ' . htmlspecialchars($fr['exempt']) : '' ?></span>
                  <?php endforeach; ?>
                  <span class="ft-total"><?= $costedN ?> of <?= $peopleN ?> costed<?php
                    if (($app['release_cost'] ?? null) !== null): ?> · Total $<?= number_format((float)$app['release_cost'], 2) ?><?php endif; ?></span>
                </span>
                <button type="submit" class="btn ft-save">Save</button>
              </div>
            </form>
            <?php endif; ?>
          </div>
        </div>
        <?php if ($asTable): ?>
            </td>
          </tr>
        </tbody>
        <?php endif; ?>
        <?php endforeach; ?>
      <?php if ($asTable): ?>
      </table>
      </div>
      <?php else: ?>
      </div>
      <?php endif; ?>

    <?php endif; ?>

  </div>

  <script src="../js/site.js?v=<?= @filemtime(__DIR__ . '/../js/site.js') ?>"></script>
  <script>
    /* Opens the card a #app-N link points at — the Follow-through hint sends you to
 * All for a specific application, and it would otherwise arrive collapsed. */
(function () {
  function openHashCard() {
    if (!/^#app-\d+$/.test(location.hash)) return;
    var el = document.querySelector(location.hash);
    if (!el) return;
    el.classList.add('open');
    // In All the card sits in its table line's hidden detail row.
    var tr = el.closest('tr.cg-grid-detail');
    if (tr) cgGridOpen(parseInt(location.hash.slice(5), 10), true);
    el.scrollIntoView({ block: 'center' });
  }
  window.addEventListener('hashchange', openHashCard);
  openHashCard();
})();

/* All: open a grant's details under its line. */
function cgGridOpen(id, only) {
  var tr = document.getElementById('cg-detail-' + id);
  if (!tr) return;
  var show = only ? true : tr.hidden;
  tr.hidden = !show;
  var item = tr.closest('tbody');
  item.classList.toggle('is-open', show);
  var b = item.querySelector('.cg-grid-name');
  if (b) b.setAttribute('aria-expanded', show ? 'true' : 'false');
}

/* All: sort by a column. A second click on the same one reverses it. Empty
 * values — no invoice, no dates, nothing to cost — stay at the bottom either
 * way, so they never bury the lines that have something to sort on. */
function cgGridSort(key) {
  var t = document.getElementById('cg-grid');
  if (!t) return;
  var dir = (t.getAttribute('data-sort') === key && t.getAttribute('data-dir') === 'asc') ? 'desc' : 'asc';
  var items = Array.prototype.slice.call(t.querySelectorAll('tbody.cg-grid-item'));
  var cmp = function (a, b) {
    return a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' });
  };
  items.sort(function (x, y) {
    var a = x.getAttribute('data-' + key) || '', b = y.getAttribute('data-' + key) || '';
    if ((a === '') !== (b === '')) return a === '' ? 1 : -1;
    var c = cmp(a, b);
    if (dir === 'desc') c = -c;
    return c || (x.getAttribute('data-pos') - y.getAttribute('data-pos'));
  });
  items.forEach(function (it) { t.appendChild(it); });
  t.setAttribute('data-sort', key);
  t.setAttribute('data-dir', dir);
  t.querySelectorAll('.cg-grid-sort').forEach(function (b) {
    var on = b.getAttribute('data-key') === key;
    b.querySelector('.cg-grid-ind').textContent = on ? (dir === 'asc' ? ' ↑' : ' ↓') : '';
    b.parentNode.setAttribute('aria-sort', on ? (dir === 'asc' ? 'ascending' : 'descending') : 'none');
  });
}

function toggleCard(id) {
      var card = document.getElementById('app-' + id);
      if (card.closest('.cg-grid')) return;   // opened from its table line instead
      card.classList.toggle('open');
    }
  </script>
  <script src="../js/search.js?v=<?= @filemtime(__DIR__ . '/../js/search.js') ?>"></script>
<script src="../js/pending.js?v=<?= @filemtime(__DIR__ . '/../js/pending.js') ?>"></script>
</body>
</html>
