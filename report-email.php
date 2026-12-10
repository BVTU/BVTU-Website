<?php
/*
 * report-email.php — email the Form 6A a member filled in on report.php to
 * themselves and, if they tick it, their local president: an email each.
 *
 * Not to the principal. That comes from the member: they forward their copy,
 * or print it and hand it in. A principal then hears from someone they know,
 * not from a no-reply address, and the member's sent mail is their record.
 *
 *   send = me,president (either or both; the page ticks both)
 *   email   the member's address: their copy, and the Reply-To on the president's
 *   name    the member's name, for the president's subject line
 *   school  optional, for the president's subject line
 *   union   bvtu | cupe, with president
 * Pages loaded before Dec 2026 send to=me, which still works, or
 * to=principal, which is refused with a pointer to the PDF.
 *
 * The PDF was made on their phone. It passes through here only to be sent:
 * written to a temp file because PHPMailer attaches from disk, and deleted in
 * the same request whether or not the send worked. Nothing about the incident
 * is stored. The site's email log records the address and the subject, as it
 * does for every email. The member's subject is "Form 6A", so that it reads
 * right when they forward it to their principal: the log shows that address
 * got a 6A, never what happened. To the president, the subject
 * names the member and school (the president needs that), so the log records
 * that this person sent a 6A; still nothing about what happened.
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

// Who it goes to. The old page's to=principal sent to the principal, which
// this no longer does: it is told to hand the form in itself.
$legacy = (string)($_POST['to'] ?? '');
if ($legacy === 'principal') reFail(422, 'Save the PDF and give it to your principal.');
$send = $legacy === 'me' ? ['me']
      : array_values(array_unique(array_filter(explode(',', (string)($_POST['send'] ?? '')))));
if (!$send || array_diff($send, ['me', 'president'])) reFail(422, 'Choose who gets it.');
$toMe = in_array('me', $send, true); $toPres = in_array('president', $send, true);

$schools = sd54Schools();
// The member's own school, for the president's subject line. Absent for "somewhere else".
$i = (string)($_POST['school'] ?? '');
$school = ctype_digit($i) ? ($schools[(int)$i] ?? null) : null;
$union = null; $who = '';
if ($toPres) {
    $union = reportUnions()[(string)($_POST['union'] ?? '')] ?? null;
    if (!$union) reFail(422, 'Choose your union.');
    // The member's name, for the subject line. Letters, spaces and name
    // punctuation only: it is shown to someone else under our name.
    $who = trim(preg_replace('/\s+/u', ' ', (string)($_POST['name'] ?? '')));
    if (!preg_match("/^[\p{L}][\p{L} .'\x{2019}-]{0,59}$/u", $who)) reFail(422, 'Check your name.');
}

$f = $_FILES['pdf'] ?? null;
if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
    reFail(422, 'The form did not arrive. Save the PDF instead.');
}
if ($f['size'] < 1000 || $f['size'] > 2 * 1024 * 1024) reFail(422, 'That file is not the form.');

if (turnstileCheck($_POST['cf-turnstile-response'] ?? '', turnstileClientIp()) === 'failed') {
    reFail(403, 'The spam check did not pass. Reload the page, or save the PDF instead.');
}

// Five sends an hour per connection, thirty for the site, and ten an hour to
// a president: see inc/report-limit.php.
$peer = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
if (!reportRateHit('ip:' . $peer, 5, 'report-email') || !reportRateHit('site', 30, 'report-email')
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
$sent = ['me' => false, 'president' => false];
try {
    if ($tmp === false || !move_uploaded_file($f['tmp_name'], $tmp)) {
        // exit() skips finally, so tidy up here before reFail() ends the request.
        if ($tmp !== false) @unlink($tmp);
        reFail(500, 'It could not be sent. Save the PDF instead.');
    }
    $pdf = [['path' => $tmp, 'name' => 'Form-6A.pdf']];
    // The president's first, so the member's copy can say whether it went.
    if ($toPres) {
        $body = "{$who} sent you a copy of their WorkSafeBC Form 6A"
              . ($school ? " ({$school['name']})" : '') . ".\n\n"
              . "Reply to this email to reach them.\n\n"
              . "Sent from Report It, the reporting guide of the Bulkley Valley Teachers' Union and CUPE Local 2145.";
        $sent['president'] = siteMailWithAttachments($union['email'],
            'Form 6A copy: ' . $who . ($school ? ', ' . $school['name'] : ''), $body, $pdf, $email, $who);
    }
    if ($toMe) {
        // What is left to do: signing, the principal, and the president if they did not get it.
        $steps = $signed ? [] : ['Print it and sign it.'];
        $steps[] = $signed ? 'Forward this email to your principal or supervisor, or print it and hand it in.'
                           : 'Give it to your principal or supervisor.';
        if (!$sent['president']) $steps[] = "Send a copy to your local president:\n"
            . "   BVTU (teachers): lp54@bctf.ca\n   CUPE 2145: president@cupe2145.ca";
        $list = '';
        foreach ($steps as $k => $line) $list .= ($k + 1) . '. ' . $line . "\n";
        $body = "Your Form 6A is attached.\n\n"
              . ($sent['president'] ? "Your {$union['president']} has a copy.\n\n" : '')
              . $list . "\n"
              . "If you are hurt or have symptoms, report it to WorkSafeBC as well: 1-888-967-5377.\n\n"
              . "Bulkley Valley Teachers' Union and CUPE Local 2145";
        // On the test site this one still reaches the address typed, so people
        // trialling it get their (made-up) 6A; the president's goes to the test inbox.
        $sent['me'] = siteMailWithAttachments($email, 'Form 6A', $body, $pdf, '', '', '', [], [], true);
    }
} finally {
    if ($tmp !== false && is_file($tmp)) @unlink($tmp);
}

if (!array_filter($sent)) reFail(502, 'It could not be sent. Save the PDF instead.');
// The old page reads only ok, and says the member got it: for that page, ok means exactly that.
if ($legacy === 'me' && !$sent['me']) {
    reFail(502, 'It could not be sent. Save the PDF instead.');
}
echo json_encode(['ok' => true, 'sent' => $sent]);
