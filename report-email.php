<?php
/*
 * report-email.php — email a member the Form 6A they filled in on report.php.
 *
 * The PDF was made on their phone. It passes through here only to be sent:
 * written to a temp file because PHPMailer attaches from disk, and deleted in
 * the same request whether or not the send worked. Nothing about the incident
 * is stored. The site's email log records the address and the subject, as it
 * does for every email; the subject and body are generic on purpose, so the
 * log never says what happened to whom.
 *
 * This is a public endpoint that sends an attachment to any address, which is
 * what a spammer wants. So: POST only, same-origin only, Turnstile when it is
 * configured, a small per-IP hourly limit, and the file must be a PDF of a
 * sensible size.
 */
require_once __DIR__ . '/inc/env.php';
require_once __DIR__ . '/inc/turnstile.php';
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

$f = $_FILES['pdf'] ?? null;
if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
    reFail(422, 'The form did not arrive. Save the PDF instead.');
}
/*
 * Only the 6A goes out under our name. pdf.js fills a form by appending an
 * update to the original file, so a genuine upload is our copy of the form,
 * byte for byte, followed by field values and their appearances. Anything
 * else is refused: a different file, an update that adds pages, actions,
 * links or attachments, or one that touches objects other than form fields.
 * What someone can still send is the 6A with their own words in its boxes,
 * which is what the page does anyway.
 */
function reIsFilled6A(string $pdf): bool {
    $form = @file_get_contents(__DIR__ . '/forms/worksafebc-form-6a.pdf');
    if ($form === false || strlen($pdf) <= strlen($form)) return false;
    if (strncmp($pdf, $form, strlen($form)) !== 0) return false;
    $tail = substr($pdf, strlen($form));
    if (strlen($tail) > 512 * 1024) return false;        // a full fill appends about 28 KB
    // Stream bodies are encrypted bytes; only the dictionaries are readable.
    $dicts = preg_replace('/stream\r?\n.*?endstream/s', 'stream endstream', $tail);
    if ($dicts === null) return false;
    if (preg_match('#/(JS|JavaScript|URI|Launch|OpenAction|SubmitForm|ImportData|GoToR|GoToE|EmbeddedFile|EmbeddedFiles|FileAttachment|RichMedia|Movie|Sound|Image|Page|Pages|Catalog|AcroForm|Names|Outlines)\b#', $dicts)) return false;
    // Every object in the update must be a field, a widget, an appearance
    // stream, or the update's own cross-reference stream.
    if (!preg_match_all('/\b\d+\s+\d+\s+obj\b(.*?)\bendobj\b/s', $dicts, $m)) return false;
    foreach ($m[1] as $obj) {
        if (!preg_match('#/Widget\b|/Kids\b|/Subtype\s*/Form\b|/Type\s*/XRef\b#', $obj)) return false;
    }
    return true;
}
if ($f['size'] < 1000 || $f['size'] > 2 * 1024 * 1024) reFail(422, 'That file is not the form.');
if (!reIsFilled6A((string)file_get_contents($f['tmp_name']))) reFail(422, 'That file is not the form.');

if (turnstileCheck($_POST['cf-turnstile-response'] ?? '', turnstileClientIp()) === 'failed') {
    reFail(403, 'The spam check did not pass. Reload the page, or save the PDF instead.');
}

/*
 * Five an hour per connection, and thirty an hour for the whole site. Files
 * in the temp directory rather than a table: no schema, nothing in them but a
 * hash and some timestamps, and losing them costs nothing. A school's staff
 * share one address, so five, not one.
 *
 * Keyed on REMOTE_ADDR, as event-db.php's limits are. Not on
 * turnstileClientIp(): that prefers CF-Connecting-IP, which a caller talking
 * to the server directly can set to anything, getting a fresh allowance per
 * request. The site-wide cap stops volume whatever the address turns out to be.
 */
function reHit(string $key, int $max): bool {
    $file = rtrim(sys_get_temp_dir(), '/') . '/bvtu-report-' . sha1($key . '|report-email') . '.json';
    $now  = time();
    $fh   = @fopen($file, 'c+');
    if (!$fh) return true;                      // cannot count: do not block a member
    $ok = true;
    // One lock around read, check and write, so simultaneous requests queue
    // rather than all reading the same count and all passing.
    if (flock($fh, LOCK_EX)) {
        $hits = json_decode((string)stream_get_contents($fh), true) ?: [];
        $hits = array_values(array_filter($hits, function ($t) use ($now) { return is_int($t) && $t > $now - 3600; }));
        if (count($hits) >= $max) {
            $ok = false;
        } else {
            $hits[] = $now;
            ftruncate($fh, 0); rewind($fh);
            fwrite($fh, json_encode($hits));
            fflush($fh);
        }
        flock($fh, LOCK_UN);
    }
    fclose($fh);
    return $ok;
}
$peer = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
if (!reHit('ip:' . $peer, 5) || !reHit('site', 30)) {
    reFail(429, 'Too many emails from here just now. Save the PDF instead.');
}

$tmp = tempnam(sys_get_temp_dir(), 'bvtu6a');
$sent = false;
try {
    if ($tmp === false || !move_uploaded_file($f['tmp_name'], $tmp)) {
        // exit() skips finally, so tidy up here before reFail() ends the request.
        if ($tmp !== false) @unlink($tmp);
        reFail(500, 'It could not be sent. Save the PDF instead.');
    }
    $body = "Your Form 6A is attached.\n\n"
          . "1. Print it and sign it.\n"
          . "2. Give it to your principal or supervisor. Keep a copy.\n"
          . "3. Send a copy to your local president:\n"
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
} finally {
    if ($tmp !== false && is_file($tmp)) @unlink($tmp);
}

if (!$sent) reFail(502, 'It could not be sent. Save the PDF instead.');
echo json_encode(['ok' => true]);
