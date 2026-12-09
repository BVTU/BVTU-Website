<?php
/*
 * report-email.php — email the Form 6A a member filled in on report.php to the
 * people they tick: themselves, their principal, their local president. Each
 * gets an email of their own, and the member's lists who else it went to, so
 * they have a record of reporting.
 *
 *   send = me,principal,president (any of them; the page ticks all three)
 *   email   the member's address: their copy, and the Reply-To on the others
 *   name    the member's name, for the others' subject lines
 *   school, admin [, oname, oemail]   with principal: see below
 *   union   bvtu | cupe, with president
 * Pages loaded before Dec 2026 send to=me or to=principal; both still work.
 *
 * To the principal: a listed administrator's address comes from
 * inc/sd54-schools.php by school and administrator number, never from the
 * request. Where the member's school has no one listed, they may pick any
 * listed administrator, or name someone else and type the address; that is
 * the one recipient taken from the request. It must be at sd54.bc.ca, and gets
 * the same limits as a listed one (ten an hour per recipient and per school).
 * The president's address is the union's, from reportUnions().
 *
 * The PDF was made on their phone. It passes through here only to be sent:
 * written to a temp file because PHPMailer attaches from disk, and deleted in
 * the same request whether or not the send worked. Nothing about the incident
 * is stored. The site's email log records the address and the subject, as it
 * does for every email. To the member, the subject and body are generic, so
 * the log never says what happened to whom. To a principal, the subject names
 * the member and school (a principal needs that), so the log records that
 * this person sent a 6A; still nothing about what happened.
 *
 * This is a public endpoint that sends an attachment to any address, which is
 * what a spammer wants. So: POST only, same-origin only, Turnstile when it is
 * configured, a small per-IP hourly limit, and the file must be a PDF of a
 * sensible size.
 */
require_once __DIR__ . '/inc/env.php';
reportItOr404();
require_once __DIR__ . '/inc/turnstile.php';
require_once __DIR__ . '/inc/pdf6a-check.php';
require_once __DIR__ . '/inc/sd54-schools.php';
require_once __DIR__ . '/inc/report-limit.php';
require_once __DIR__ . '/members/smtp.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reFail(int $code, string $msg): void {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') reFail(405, 'Not allowed.');

// Same origin. Browsers send Origin on a fetch POST; a page elsewhere cannot
// fake it, and a script without a browser gains nothing it could not get by
// loading report.php anyway — the limit below is what stops volume.
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
$host   = (string)($_SERVER['HTTP_HOST'] ?? '');
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== preg_replace('/:\d+$/', '', $host)) {
    reFail(403, 'Not allowed.');
}

$email = trim((string)($_POST['email'] ?? ''));
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
    reFail(422, 'Check the email address.');
}

// Who it goes to. The old two-button page: to=me, or to=principal, which
// copied the member and the president.
$legacy = (string)($_POST['to'] ?? '');
$send = $legacy === 'me' ? ['me'] : ($legacy === 'principal' ? ['me', 'principal', 'president']
      : array_values(array_unique(array_filter(explode(',', (string)($_POST['send'] ?? ''))))));
if (!$send || array_diff($send, ['me', 'principal', 'president'])) reFail(422, 'Choose who gets it.');
$toMe = in_array('me', $send, true); $toPrin = in_array('principal', $send, true); $toPres = in_array('president', $send, true);

$schools = sd54Schools();
$nameOk = function (string $n): bool { return (bool)preg_match("/^[\p{L}][\p{L} .'\x{2019}-]{0,59}$/u", $n); };
// The member's own school, for subject lines. Absent for "somewhere else".
$i = (string)($_POST['school'] ?? '');
$school = ctype_digit($i) ? ($schools[(int)$i] ?? null) : null;
$admin = $union = null; $who = '';
if ($toPrin) {
    // Who it goes to: "s:i", an administrator on the list (any school's, for a
    // school with none of its own); "other", someone the member names; or a
    // bare index into the member's school, as pages loaded before Dec 2026 send.
    $ref = (string)($_POST['admin'] ?? '');
    if ($ref === 'other') {
        $on = trim(preg_replace('/\s+/u', ' ', (string)($_POST['oname'] ?? '')));
        $oe = trim((string)($_POST['oemail'] ?? ''));
        if (!$nameOk($on)) reFail(422, 'Check their name.');
        if (!filter_var($oe, FILTER_VALIDATE_EMAIL) || strlen($oe) > 254) reFail(422, 'Check their email address.');
        // Every administrator is at the district, so this is no way to mail anyone else.
        if (!preg_match('/@sd54\.bc\.ca$/i', $oe)) reFail(422, 'Use their @sd54.bc.ca address.');
        $admin = ['name' => $on, 'email' => $oe];
    } elseif (preg_match('/^(\d{1,3}):(\d{1,3})$/', $ref, $m)) {
        $admin = $schools[(int)$m[1]]['admins'][(int)$m[2]] ?? null;
    } elseif ($school && ctype_digit($ref)) {
        $admin = $school['admins'][(int)$ref] ?? null;
    }
    if (!$admin || !filter_var($admin['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
        reFail(422, 'There is no address for that person. Save the PDF instead.');
    }
}
if ($toPres) {
    $union = reportUnions()[(string)($_POST['union'] ?? '')] ?? null;
    if (!$union) reFail(422, 'Choose your union.');
}
if ($toPrin || $toPres) {
    // The member's name, for the subject lines. Letters, spaces and name
    // punctuation only: it is shown to someone else under our name.
    $who = trim(preg_replace('/\s+/u', ' ', (string)($_POST['name'] ?? '')));
    if (!$nameOk($who)) reFail(422, 'Check your name.');
}

$f = $_FILES['pdf'] ?? null;
if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
    reFail(422, 'The form did not arrive. Save the PDF instead.');
}
if ($f['size'] < 1000 || $f['size'] > 2 * 1024 * 1024) reFail(422, 'That file is not the form.');

if (turnstileCheck($_POST['cf-turnstile-response'] ?? '', turnstileClientIp()) === 'failed') {
    reFail(403, 'The spam check did not pass. Reload the page, or save the PDF instead.');
}

// Five sends an hour per connection, thirty for the site; to a principal or a
// president, ten an hour per recipient, and to a principal ten per sending
// school: see inc/report-limit.php.
$peer = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
if (!reportRateHit('ip:' . $peer, 5, 'report-email') || !reportRateHit('site', 30, 'report-email')
    || ($toPrin && (!reportRateHit('to:' . strtolower($admin['email']), 10, 'report-email')
                    || !reportRateHit('school:' . ($school['name'] ?? '-'), 10, 'report-email')))
    || ($toPres && !reportRateHit('to:' . strtolower($union['email']), 10, 'report-email'))) {
    reFail(429, 'Too many emails from here just now. Save the PDF instead.');
}

// Only the 6A goes out under our name: see inc/pdf6a-check.php. Checked
// after the spam check and the rate limit, so parsing is never free.
$signed = false;
if (!pdf6aIsFilledForm((string)file_get_contents($f['tmp_name']), __DIR__ . '/forms/worksafebc-form-6a.pdf', $signed)) {
    reFail(422, 'That file is not the form.');
}

$tmp = tempnam(sys_get_temp_dir(), 'bvtu6a');
$sent = ['me' => false, 'principal' => false, 'president' => false];
try {
    if ($tmp === false || !move_uploaded_file($f['tmp_name'], $tmp)) {
        // exit() skips finally, so tidy up here before reFail() ends the request.
        if ($tmp !== false) @unlink($tmp);
        reFail(500, 'It could not be sent. Save the PDF instead.');
    }
    $pdf = [['path' => $tmp, 'name' => 'Form-6A.pdf']];
    $at = $school ? ', ' . $school['name'] : '';
    $from = "Sent from Report It, the reporting guide of the Bulkley Valley Teachers' Union and CUPE Local 2145.";
    // Others first, so the member's copy can say who has it.
    if ($toPrin) {
        $body = "Dear {$admin['name']},\n\n"
              . "{$who} filled in the attached WorkSafeBC Form 6A (Worker's Report of Injury or "
              . "Occupational Disease to Employer) and asked that it be sent to you. "
              . "Reply to this email to reach them.\n\n"
              . ($signed ? "They signed it on screen.\n\n" : "They will sign it when they see you.\n\n")
              . $from;
        $sent['principal'] = siteMailWithAttachments($admin['email'], 'Form 6A: ' . $who . $at, $body, $pdf, $email, $who);
    }
    if ($toPres) {
        $body = "{$who} sent you a copy of their WorkSafeBC Form 6A"
              . ($school ? " ({$school['name']})" : '') . ".\n\n"
              . ($sent['principal'] ? "It also went to their principal, {$admin['name']}.\n\n" : '')
              . "Reply to this email to reach them.\n\n" . $from;
        $sent['president'] = siteMailWithAttachments($union['email'], 'Form 6A copy: ' . $who . $at, $body, $pdf, $email, $who);
    }
    if ($toMe) {
        $went = [];
        if ($sent['principal']) $went[] = $admin['name'];
        if ($sent['president']) $went[] = 'the ' . $union['president'];
        // What is left to do: printing and signing, and whoever did not get it.
        $steps = $signed ? [] : ['Print it and sign it.'];
        if (!$sent['principal']) $steps[] = 'Give it to your principal or supervisor.';
        if (!$sent['president']) $steps[] = "Send a copy to your local president:\n"
            . "   BVTU (teachers): lp54@bctf.ca\n   CUPE 2145: president@cupe2145.ca";
        $list = '';
        foreach ($steps as $k => $line) $list .= ($k + 1) . '. ' . $line . "\n";
        $body = "Your Form 6A is attached.\n\n"
              . ($went ? 'It was also sent to ' . implode(' and ', $went) . ".\n\n" : '')
              . ($list !== '' ? $list . "\n" : '')
              . ($sent['principal'] ? "Keep this email: it is your record of reporting it.\n\n" : '')
              . "If you are hurt or have symptoms, report it to WorkSafeBC as well: 1-888-967-5377.\n\n"
              . "Bulkley Valley Teachers' Union and CUPE Local 2145";
        $sent['me'] = siteMailWithAttachments($email, 'Your form from the BVTU', $body, $pdf);
    }
} finally {
    if ($tmp !== false && is_file($tmp)) @unlink($tmp);
}

if (!array_filter($sent)) reFail(502, 'It could not be sent. Save the PDF instead.');
// The old page reads only ok, and says the principal (or the member) got it:
// for that page, ok means exactly that.
if (($legacy === 'principal' && !$sent['principal']) || ($legacy === 'me' && !$sent['me'])) {
    reFail(502, 'It could not be sent. Save the PDF instead.');
}
echo json_encode(['ok' => true, 'sent' => $sent]);
