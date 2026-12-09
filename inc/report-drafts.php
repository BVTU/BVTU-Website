<?php
declare(strict_types=1);
/*
 * inc/report-drafts.php: Report It answers saved to finish later.
 *
 * The phone encrypts the answers (AES-GCM, a fresh random key each time)
 * before sending them. This table holds only that ciphertext and its IV. The
 * key goes in the emailed link, after the #, which browsers never send to a
 * server; report-draft.php sees it once, to write the email, and never stores
 * it. The mail log strips it (siteMailRedact removes long letter-and-digit runs
 * from links). So the union holds drafts it cannot read.
 *
 * A draft lasts REPORT_DRAFT_DAYS. Expired rows are deleted whenever any
 * draft is saved or opened, so no cron job is needed. A draft is also deleted
 * when the member finishes or starts over.
 *
 * Every function takes the PDO, so this can be tested against SQLite; the SQL
 * is plain enough for both. Times are UTC strings written by PHP, so MySQL's
 * session time zone never enters into it.
 */

const REPORT_DRAFT_DAYS = 14;

function reportDraftTable(PDO $db): void {
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS report_drafts (
        id         CHAR(32)    NOT NULL PRIMARY KEY,
        iv         VARCHAR(24) NOT NULL,
        data       MEDIUMTEXT  NOT NULL,
        expires_at CHAR(19)    NOT NULL
    )");
    $done = true;
}

function reportDraftNow(): string { return gmdate('Y-m-d H:i:s'); }

function reportDraftPrune(PDO $db): void {
    reportDraftTable($db);
    $db->prepare("DELETE FROM report_drafts WHERE expires_at < ?")->execute([reportDraftNow()]);
}

function reportDraftIdOk(string $id): bool { return (bool)preg_match('/^[a-f0-9]{32}$/', $id); }

/** Ciphertext and IV must be base64 of a sensible size: the answers, not a file store. */
function reportDraftShapeOk(string $iv, string $data): bool {
    return (bool)preg_match('#^[A-Za-z0-9+/]{16}$#', $iv)                       // 12 bytes
        && strlen($data) >= 24 && strlen($data) <= 96000
        && (bool)preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $data);
}

/** Store a draft; returns its new id. */
function reportDraftSave(PDO $db, string $iv, string $data): string {
    reportDraftPrune($db);
    $id = bin2hex(random_bytes(16));
    $db->prepare("INSERT INTO report_drafts (id, iv, data, expires_at) VALUES (?,?,?,?)")
       ->execute([$id, $iv, $data, gmdate('Y-m-d H:i:s', time() + REPORT_DRAFT_DAYS * 86400)]);
    return $id;
}

/** ['iv' => ..., 'data' => ...] or null if there is no such draft, or it has expired. */
function reportDraftLoad(PDO $db, string $id): ?array {
    if (!reportDraftIdOk($id)) return null;
    reportDraftPrune($db);
    $st = $db->prepare("SELECT iv, data FROM report_drafts WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ? ['iv' => (string)$row['iv'], 'data' => (string)$row['data']] : null;
}

function reportDraftDelete(PDO $db, string $id): void {
    if (!reportDraftIdOk($id)) return;
    reportDraftTable($db);
    $db->prepare("DELETE FROM report_drafts WHERE id = ?")->execute([$id]);
}
