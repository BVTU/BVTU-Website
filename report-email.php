<?php
/*
 * report-email.php — email the Form 6A a member filled in on report.php,
 * to themselves (to=me) or to their principal (to=principal).
 *
 * To the principal: a listed administrator's address comes from
 * inc/sd54-schools.php by school and administrator number, never from the
 * request. Where the member's school has no one listed, they may pick any
 * listed administrator, or name someone else and type the address; that is
 * the one recipient taken from the request, and it gets the same checks and
 * limits (ten an hour per recipient), and the member is always copied, so
 * nothing goes to a principal without the member seeing it.
 * The member is CC'd and is the Reply-To, so the principal answers them and
 * they have proof it went. The local president they chose is BCC'd, as the
 * page tells them before they send.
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

$to = (string)($_POST['to'] ?? 'me');
if ($to !== 'me' && $to !== 'principal') reFail(422, 'Not allowed.');
$school = $union = null; $who = '';
if ($to === 'principal') {
    $schools = sd54Schools();
    $nameOk = function (string $n): bool { return (bool)preg_match("/^[\p{L}][\p{L} .'\x{2019}-]{0,59}$/u", $n); };
    // The member's own school, for the subject line. Absent for "somewhere else".
    $i = (string)($_POST['school'] ?? '');
    $school = ctype_digit($i) ? ($schools[(int)$i] ?? null) : null;
    // Who it goes to: "s:i", an administrator on the list (any school's, for a
    // school with none of its own); "other", someone the member names; or a
    // bare index into the member's school, as pages loaded before Dec 2026 send.
    $ref = (string)($_POST['admin'] ?? '');
    $admin = null;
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
    $union = reportUnions()[(string)($_POST['union'] ?? '')] ?? null;
    if (!$union) reFail(422, 'Choose your union.');
    // The member's name, for the principal's subject line. Letters, spaces and
    // name punctuation only: it is shown to someone else under our name.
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

// Five an hour per connection, thirty for the site; to a principal, ten per
// recipient and ten per sending school: see inc/report-limit.php.
$peer = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
if (!reportRateHit('ip:' . $peer, 5, 'report-email') || !reportRateHit('site', 30, 'report-email')
    || ($to === 'principal' && (!reportRateHit('to:' . strtolower($admin['email']), 10, 'report-email')
                                || !reportRateHit('school:' . ($school['name'] ?? '-'), 10, 'report-email')))) {
    reFail(429, 'Too many emails from here just now. Save the PDF instead.');
}

// Only the 6A goes out under our name: see inc/pdf6a-check.php. Checked
// after the spam check and the rate limit, so parsing is never free.
$signed = false;
if (!pdf6aIsFilledForm((string)file_get_contents($f['tmp_name']), __DIR__ . '/forms/worksafebc-form-6a.pdf', $signed)) {
    reFail(422, 'That file is not the form.');
}

$tmp = tempnam(sys_get_temp_dir(), 'bvtu6a');
$sent = false;
try {
    if ($tmp === false || !move_uploaded_file($f['tmp_name'], $tmp)) {
        // exit() skips finally, so tidy up here before reFail() ends the request.
        if ($tmp !== false) @unlink($tmp);
        reFail(500, 'It could not be sent. Save the PDF instead.');
    }
    if ($to === 'principal') {
        $body = "Dear {$admin['name']},\n\n"
              . "{$who} filled in the attached WorkSafeBC Form 6A (Worker's Report of Injury or "
              . "Occupational Disease to Employer) and asked that it be sent to you. They are copied; "
              . "reply to this email to reach them.\n\n"
              . ($signed ? "They signed it on screen.\n\n" : "They will sign it when they see you.\n\n")
              . "Sent from Report It, the reporting guide of the Bulkley Valley Teachers' Union "
              . "and CUPE Local 2145.";
        $sent = siteMailWithAttachments(
            $admin['email'],
            'Form 6A: ' . $who . ($school ? ', ' . $school['name'] : ''),
            $body,
            [['path' => $tmp, 'name' => 'Form-6A.pdf']],
            $email, $who, '',
            [$email],
            [$union['email']]
        );
    } else {
    // Signed on screen: nothing to print or sign, so the steps start at giving it.
    $steps = $signed ? [] : ['Print it and sign it.'];
    $steps[] = 'Give it to your principal or supervisor. Keep a copy.';
    $steps[] = 'Send a copy to your local president:';
    $list = '';
    foreach ($steps as $k => $line) $list .= ($k + 1) . '. ' . $line . "\n";
    $body = "Your Form 6A is attached.\n\n"
          . $list
          . "   BVTU (teachers): lp54@bctf.ca\n"
          . "   CUPE 2145: president@cupe2145.ca\n\n"
          . "If you are hurt or have symptoms, report it to WorkSafeBC as well: 1-888-967-5377.\n\n"
          . "Bulkley Valley Teachers' Union and CUPE Local 2145";
    $sent = siteMailWithAttachments(
        $email,
        'Your form from the BVTU',
        $body,
        [['path' => $tmp, 'name' => 'Form-6A.pdf']]
    );
    }
} finally {
    if ($tmp !== false && is_file($tmp)) @unlink($tmp);
}

if (!$sent) reFail(502, 'It could not be sent. Save the PDF instead.');
echo json_encode(['ok' => true]);
