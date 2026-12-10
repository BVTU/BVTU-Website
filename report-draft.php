<?php
/*
 * report-draft.php: save Report It answers to finish later, and fetch them back.
 *
 *   POST action=save    email, iv, data, key, [replace], cf-turnstile-response
 *                       Stores the ciphertext, emails the member a link with
 *                       the key in its #fragment, deletes the draft it
 *                       replaces. Returns {ok, id}.
 *   GET  id=…           Returns {ok, iv, data}: ciphertext only.
 *   POST action=delete  id. The member finished or started over.
 *
 * What is stored and why it cannot be read: see inc/report-drafts.php. The key
 * arrives here once, only so it can be written into the email; it is checked
 * for shape and goes nowhere else.
 */
require_once __DIR__ . '/inc/env.php';
reportItOr404();
require_once __DIR__ . '/inc/turnstile.php';
require_once __DIR__ . '/inc/report-limit.php';
require_once __DIR__ . '/inc/report-drafts.php';
if (!function_exists('getDB')) require_once __DIR__ . '/members/db.php';
require_once __DIR__ . '/members/smtp.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function rdFail(int $code, string $msg): void {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

/*
 * The link's address. Never from the Host header, which a caller can set to
 * their own site and so have us mail out a link to it. Our host, or a local
 * development one; the path is the server's own, so the staging copy under
 * /test/ links to itself.
 */
function rdLink(string $id, string $key): string {
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if (in_array($host, ['bvtu.ca', 'www.bvtu.ca'], true))                  $origin = 'https://' . $host;
    elseif (preg_match('/^(localhost|127\.0\.0\.1)(:\d{1,5})?$/', $host))    $origin = 'http://' . $host;
    else                                                                     $origin = 'https://bvtu.ca';
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/report-draft.php'))), '/');
    return $origin . $dir . '/report/?d=' . $id . '#k=' . $key;
}

$method = (string)($_SERVER['REQUEST_METHOD'] ?? '');

if ($method === 'GET') {
    $id = (string)($_GET['id'] ?? '');
    if (!reportDraftIdOk($id)) rdFail(404, 'That link has expired.');
    // Guessing ids is hopeless (128 bits), but a loop of attempts still costs
    // database work: the same hourly limits as saving, more generously.
    $peer = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (!reportRateHit('ip:' . $peer, 60, 'report-draft-get')) rdFail(429, 'Try again in a while.');
    try {
        $d = reportDraftLoad(getDB(), $id);
    } catch (Throwable $e) {
        error_log('report-draft load: ' . $e->getMessage());
        rdFail(500, 'Your answers could not be opened just now. Try the link again later.');
    }
    if (!$d) rdFail(404, 'That link has expired.');
    echo json_encode(['ok' => true, 'iv' => $d['iv'], 'data' => $d['data']]);
    exit;
}

if ($method !== 'POST') rdFail(405, 'Not allowed.');

$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
$hostH  = (string)($_SERVER['HTTP_HOST'] ?? '');
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== preg_replace('/:\d+$/', '', $hostH)) {
    rdFail(403, 'Not allowed.');
}

$action = (string)($_POST['action'] ?? '');

if ($action === 'delete') {
    $id = (string)($_POST['id'] ?? '');
    try { reportDraftDelete(getDB(), $id); } catch (Throwable $e) { error_log('report-draft delete: ' . $e->getMessage()); }
    echo json_encode(['ok' => true]);
    exit;
}

if ($action !== 'save') rdFail(422, 'Not allowed.');

$email = trim((string)($_POST['email'] ?? ''));
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) rdFail(422, 'Check your email address.');
$iv   = (string)($_POST['iv'] ?? '');
$data = (string)($_POST['data'] ?? '');
$key  = (string)($_POST['key'] ?? '');
if (!reportDraftShapeOk($iv, $data) || !preg_match('/^[a-f0-9]{64}$/', $key)) rdFail(422, 'Your answers could not be saved.');
$replace = (string)($_POST['replace'] ?? '');

if (turnstileCheck($_POST['cf-turnstile-response'] ?? '', turnstileClientIp()) === 'failed') {
    rdFail(403, 'The spam check did not pass. Reload the page and try again.');
}
$peer = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
if (!reportRateHit('ip:' . $peer, 5, 'report-draft') || !reportRateHit('site', 30, 'report-draft')) {
    rdFail(429, 'Too many emails from here just now. Try again later.');
}

try {
    $db = getDB();
    $id = reportDraftSave($db, $iv, $data);
} catch (Throwable $e) {
    error_log('report-draft save: ' . $e->getMessage());
    rdFail(500, 'Your answers could not be saved just now.');
}

$days = REPORT_DRAFT_DAYS;
$body = "Pick up your Form 6A where you left off:\n\n"
      . rdLink($id, $key) . "\n\n"
      . "This link works for {$days} days. Anyone with it can open your answers, so don't forward it.\n\n"
      . "Bulkley Valley Teachers' Union and CUPE Local 2145";
if (!siteMail($email, 'Your Form 6A, to finish later', $body)) {
    try { reportDraftDelete($db, $id); } catch (Throwable $e) {}
    rdFail(502, 'The email could not be sent. Your answers are still on this device.');
}
// The link that replaced it works; the old one should not.
if ($replace !== '' && $replace !== $id) {
    try { reportDraftDelete($db, $replace); } catch (Throwable $e) {}
}
echo json_encode(['ok' => true, 'id' => $id]);
