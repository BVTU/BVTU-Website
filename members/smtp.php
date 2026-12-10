<?php
/**
 * smtp.php — Site-wide SMTP mail helper using PHPMailer.
 *
 * Configuration comes from config.php constants:
 *   SMTP_HOST      e.g. 'smtp.hostinger.com'
 *   SMTP_PORT      e.g. 587
 *   SMTP_USER      e.g. 'noreply@bvtu.ca'
 *   SMTP_PASS      the account password
 *   SMTP_FROM_NAME e.g. 'BVTU Member Portal'
 *
 * Usage:
 *   siteMail('someone@example.com', 'Subject', 'Body text');
 *   siteMail('someone@example.com', 'Subject', '<p>HTML</p>', true);
 *
 * Returns true on success, false on failure (errors logged to PHP error_log).
 */

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/lib/phpmailer/Exception.php';
require_once __DIR__ . '/lib/phpmailer/PHPMailer.php';
require_once __DIR__ . '/lib/phpmailer/SMTP.php';

/**
 * Where an account's mail actually goes.
 *
 * The one place that decides it, because every email the site sends passes
 * through here. The President signs in with a personal address and reads
 * union mail at lp54@bctf.ca; expense claims were arriving in the wrong
 * inbox. This changes the envelope only — the account's email is still its
 * identity everywhere else, so who may sign what does not move.
 */
/*
 * siteIsTest() lives in inc/env.php and is required here rather than declared
 * again. Two unguarded copies of the same function is a fatal on any page that
 * loads both the shared nav and the mailer — which is most of them.
 */
require_once __DIR__ . '/../inc/env.php';

/**
 * The subject as it should arrive, tagged on the test site with who it would
 * really have gone to — which is most of what you want to check.
 */
function siteMailSubject(string $subject, string $realTo): string {
    if (!siteIsTest()) return $subject;
    return '[TEST → ' . ($realTo !== '' ? $realTo : 'nobody') . '] ' . $subject;
}

function siteDeliveryAddress(string $account): string {
    /*
     * Every email on the test site goes to one inbox instead of the member it
     * names. This is the single most important thing about having a staging
     * copy: the test site may well be pointed at the live database, and without
     * this, opening a page that happens to send would mail real members real
     * notices about things that did not happen.
     *
     * With no inbox configured we return nothing and let the send fail. A test
     * server that cannot mail anyone is a nuisance; one that quietly falls
     * through to the real address is the exact accident this prevents.
     */
    if (siteIsTest()) {
        $inbox = siteTestInbox();
        if ($inbox === '') {
            error_log('siteDeliveryAddress: SITE_ENV is test but SITE_TEST_INBOX is not set — '
                    . 'refusing to deliver to ' . $account);
        }
        return $inbox;
    }

    static $cache = [];
    $key = strtolower(trim($account));
    if ($key === '') return $account;
    if (array_key_exists($key, $cache)) return $cache[$key];

    $to = $account;
    try {
        require_once __DIR__ . '/db.php';
        $s = getDB()->prepare("SELECT notify_email FROM members WHERE LOWER(email)=? LIMIT 1");
        $s->execute([$key]);
        $alt = trim((string)$s->fetchColumn());
        if ($alt !== '' && filter_var($alt, FILTER_VALIDATE_EMAIL)) $to = $alt;
    } catch (\Throwable $e) {
        /* \Throwable, not Exception: this file aliases PHPMailer's own
         * Exception at the top, so `catch (Exception $e)` here catches that
         * class and NOT the PDOException this exists to swallow — which would
         * escape siteMail() altogether and 500 the password-reset page on any
         * database where the column has not been added yet. */
        error_log('siteDeliveryAddress: ' . $e->getMessage());
    }
    return $cache[$key] = $to;
}

/**
 * Take the one-time links out of a message before it is kept.
 *
 * The log stores what was sent so it can be read back afterwards, and some of
 * these emails exist only to carry a link that acts as a password: a reset
 * link, an invitation, a cancel-my-registration link. Keeping those verbatim
 * would turn the log into a drawer of live keys, readable by anyone who can
 * open the page or a database backup.
 *
 * Two rules rather than one. The first names the parameters this site actually
 * uses for capability links; the second removes any long opaque run left in a
 * URL, so a link shape nobody remembered to add to the first rule is still
 * caught. What survives is the wording, which is the thing worth reading.
 *
 * The second rule takes unbroken letters and digits only. Our tokens are hex;
 * our slugs are lowercase words joined by hyphens. Allowing hyphens into that
 * run would redact "mental-health-first-aid" out of the handout email and make
 * the log less useful for no gain in safety.
 */
function siteMailRedact(string $body): string {
    $body = preg_replace(
        '/\b((?:token|t|key|code|auth|secret)=)[A-Za-z0-9_\-\.]{10,}/i',
        '$1[one-time link removed]',
        $body
    );
    return (string)preg_replace_callback('#https?://[^\s"\'<>]+#i', function (array $m): string {
        return (string)preg_replace('/[A-Za-z0-9]{24,}/', '[removed]', $m[0]);
    }, (string)$body);
}

function _siteMailLog(string $to, string $subject, bool $ok, string $err = '', string $body = '', bool $isHtml = false): void {
    /* Only a bare address can be resolved; the CC path hands this a composed
     * label ("someone@x (cc ...)"), which is not an account and must be left
     * as written rather than looked up and silently not annotated. */
    if (strpos($to, ' ') === false) {
        $delivered = siteDeliveryAddress($to);
        if (strcasecmp($delivered, $to) !== 0) $to .= ' -> ' . $delivered;
    }
    static $tableReady = false;
    static $hasBody = false;
    try {
        require_once __DIR__ . '/db.php';
        $db = getDB();
        if (!$tableReady) {
            $db->exec("CREATE TABLE IF NOT EXISTS site_email_log (
                id        INT AUTO_INCREMENT PRIMARY KEY,
                sent_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
                to_email  VARCHAR(255) NOT NULL,
                subject   VARCHAR(500) NOT NULL,
                status    VARCHAR(10)  NOT NULL,
                error_msg VARCHAR(500),
                body      MEDIUMTEXT,
                is_html   TINYINT(1) NOT NULL DEFAULT 0,
                INDEX idx_sent (sent_at),
                INDEX idx_to   (to_email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            // Best effort for a table that predates these two columns; a host
            // that will not ALTER loses the readback, not the logging.
            foreach (['body' => 'MEDIUMTEXT',
                      'is_html' => 'TINYINT(1) NOT NULL DEFAULT 0'] as $col => $type) {
                try {
                    $has = (int)$db->query(
                        "SELECT COUNT(*) FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='site_email_log'
                           AND COLUMN_NAME='{$col}'"
                    )->fetchColumn();
                    if (!$has) $db->exec("ALTER TABLE site_email_log ADD COLUMN {$col} {$type}");
                } catch (\Throwable $e) { /* logging must not fail over this */ }
            }
            // Whether the readback columns are really there. Naming them in the
            // INSERT regardless would mean a failed ALTER stopped ALL logging —
            // the opposite of what the best-effort catch above is for.
            try {
                $db->query("SELECT body, is_html FROM site_email_log LIMIT 1");
                $hasBody = true;
            } catch (\Throwable $e) {
                $hasBody = false;
            }
            $tableReady = true;

            /*
             * Prune old bodies here, on the write path, not when somebody opens
             * the log. A page that is only ever read should not quietly perform
             * an irreversible UPDATE — least of all a staging copy pointed at
             * the live database. Once per request that sends mail is plenty.
             */
            // Never from the test site: smtp.php's own diversion exists because
            // staging may well be pointed at the live database, and this is a
            // write. Reading live rows there is survivable; blanking them is not.
            if ($hasBody && !siteIsTest()) {
                try {
                    $db->exec("UPDATE site_email_log SET body = NULL
                               WHERE body IS NOT NULL
                                 AND sent_at < DATE_SUB(NOW(), INTERVAL 180 DAY)");
                } catch (\Throwable $e) { /* a log that cannot tidy itself still logs */ }
            }
        }
        if ($hasBody) {
            $db->prepare("INSERT INTO site_email_log (to_email, subject, status, error_msg, body, is_html)
                          VALUES (?,?,?,?,?,?)")
               ->execute([$to, $subject, $ok ? 'sent' : 'failed', $err ?: null,
                          $body !== '' ? siteMailRedact($body) : null, $isHtml ? 1 : 0]);
        } else {
            $db->prepare("INSERT INTO site_email_log (to_email, subject, status, error_msg)
                          VALUES (?,?,?,?)")
               ->execute([$to, $subject, $ok ? 'sent' : 'failed', $err ?: null]);
        }
    } catch (\Throwable $e) {
        error_log('siteMailLog: ' . $e->getMessage());
    }
}

/**
 * Like siteMail(), with file attachments and an optional Reply-To.
 *
 * From stays the authenticated SMTP mailbox. Putting someone else's address
 * there — lp54@bctf.ca, say — means the recipient's server checks that domain's
 * SPF record, doesn't find this host, and bins the message. Reply-To carries
 * the human address instead, which is unauthenticated and so unaffected.
 *
 * $attachments: [ ['path' => '/abs/path', 'name' => 'shown_name.jpg'], ... ]
 */
function siteMailWithAttachments(
    string $to,
    string $subject,
    string $body,
    array $attachments = [],
    string $replyTo = '',
    string $replyToName = '',
    string $fromNameOverride = '',
    array $cc = [],
    array $bcc = [],
    bool $toOnTest = false
): bool {
    // $toOnTest: on the test site, deliver to $to itself rather than the test
    // inbox. Only for a copy sent to the address the visitor just typed (Report
    // It's own copy), so people trialling the test site get theirs. CC and BCC
    // are redirected as ever.
    $cfg = __DIR__ . '/config.php';
    if (file_exists($cfg)) require_once $cfg;
    $realTo = $toOnTest && siteIsTest();   // after config.php, which may set SITE_ENV

    $host = defined('SMTP_HOST') ? SMTP_HOST : null;
    $port = defined('SMTP_PORT') ? (int)SMTP_PORT : 587;
    $user = defined('SMTP_USER') ? SMTP_USER : null;
    $pass = defined('SMTP_PASS') ? SMTP_PASS : null;
    $fromName = $fromNameOverride ?: (defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'BVTU Member Portal');

    if (!$host || !$user || !$pass) {
        error_log('siteMailWithAttachments: SMTP not configured');
        return false;
    }

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = $host;
        $mail->SMTPAuth   = true;
        $mail->Username   = $user;
        $mail->Password   = $pass;
        $mail->SMTPSecure = ($port === 465) ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = $port;

        $mail->setFrom($user, $fromName);
        if ($replyTo) {
            $mail->addReplyTo($replyTo, $replyToName ?: $replyTo);
        } else {
            $mail->addReplyTo($user, $fromName);
        }
        $mail->addAddress($realTo ? $to : siteDeliveryAddress($to));
        foreach ($cc as $addr) {
            // Redirected the same way as the To: line. bctf-forms.php CCs the
            // President, which is the very inbox this feature exists to fix.
            if (filter_var($addr, FILTER_VALIDATE_EMAIL)) $mail->addCC(siteDeliveryAddress($addr));
        }
        foreach ($bcc as $addr) {
            // Redirected too. On the test site every copy lands in one inbox and
            // PHPMailer drops the duplicates, so the subject tag below is where
            // a tester sees who would have been copied.
            if (filter_var($addr, FILTER_VALIDATE_EMAIL)) $mail->addBCC(siteDeliveryAddress($addr));
        }

        foreach ($attachments as $a) {
            if (!empty($a['path']) && file_exists($a['path'])) {
                $mail->addAttachment($a['path'], $a['name'] ?? basename($a['path']));
            }
        }

        $mail->isHTML(false);
        $mail->CharSet = 'UTF-8';
        // Tagged on test with the address it would really have gone to.
        $mail->Subject = $realTo ? '[TEST] ' . $subject : siteMailSubject($subject, $to
            . ($cc  ? ' cc '  . implode(', ', $cc)  : '')
            . ($bcc ? ' bcc ' . implode(', ', $bcc) : ''));
        $mail->Body    = $body;

        $mail->send();
        // The log is keyed on one recipient, so record the copies in the subject
        // rather than leaving them invisible.
        $logTo = $to;
        $dest  = $realTo ? $to : siteDeliveryAddress($to);
        if (strcasecmp($dest, $to) !== 0) $logTo .= ' -> ' . $dest;
        // false, not $isHtml: this function has no such parameter — naming one
        // raised an undefined-variable notice on every attachment email — and
        // it calls isHTML(false) above, so what it sends is plain text. Logging
        // it as HTML would have the log strip_tags() a plain body and silently
        // delete anything between angle brackets.
        _siteMailLog($logTo . ($cc ? ' (cc ' . implode(', ', $cc) . ')' : '') . ($bcc ? ' (bcc ' . implode(', ', $bcc) . ')' : ''), $subject, true, '', $body, false);
        return true;
    } catch (Exception $e) {
        $err = $mail->ErrorInfo;
        error_log("siteMailWithAttachments failed to {$to}: " . $err);
        _siteMailLog($to, $subject, false, $err, $body, false);
        return false;
    }
}

/**
 * Turn the label/value detail rows into tables with inline styles.
 *
 * The rows are two spans laid side by side by a flexbox rule in <style>. Gmail
 * and Outlook drop that rule, and the label runs straight into the value
 * ("Paid bySarah"). A table cell with inline styles keeps its width everywhere.
 */
function siteMailInlineRows(string $html): string {
    return (string)preg_replace_callback(
        '#<div class="row( pay)?"><span class="lbl">(.*?)</span><span class="val">(.*?)</span></div>#s',
        function (array $m): string {
            $pay = $m[1] !== '';
            $lbl = 'padding:5px 12px 5px 0;width:130px;vertical-align:top;font-size:13px;'
                 . ($pay ? 'color:#1a6b35;font-weight:700;' : 'color:#6b7280;');
            $val = 'padding:5px 0;vertical-align:top;color:#111827;font-weight:600;font-size:'
                 . ($pay ? '14px;' : '13px;');
            return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"'
                 . ' style="border-collapse:collapse;border-bottom:1px solid #eef0f3;"><tr>'
                 . '<td style="' . $lbl . '">' . $m[2] . '</td>'
                 . '<td style="' . $val . '">' . $m[3] . '</td>'
                 . '</tr></table>';
        },
        $html
    );
}

/** Plain-text alternative that keeps a space between cells and a break between blocks. */
function siteMailPlainText(string $html): string {
    $html = (string)preg_replace('#<(style|head)\b.*?</\1>#is', '', $html);
    $html = (string)preg_replace('#</td>\s*<td#i', '</td> <td', $html);
    $html = (string)preg_replace('#<br\s*/?>|</(p|div|tr|table|h[1-6]|li)>#i', "\n", $html);
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
    $text = (string)preg_replace("/[ \t]+/", ' ', $text);
    return trim((string)preg_replace("/\n\s*\n+/", "\n\n", $text));
}

function siteMail(string $to, string $subject, string $body, bool $isHtml = false): bool {
    // Load config if not already loaded
    $cfg = __DIR__ . '/config.php';
    if (file_exists($cfg)) require_once $cfg;

    $host     = defined('SMTP_HOST')      ? SMTP_HOST      : null;
    $port     = defined('SMTP_PORT')      ? (int)SMTP_PORT : 587;
    $user     = defined('SMTP_USER')      ? SMTP_USER      : null;
    $pass     = defined('SMTP_PASS')      ? SMTP_PASS      : null;
    $fromName = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'BVTU Member Portal';
    $fromAddr = $user ?: 'lp54@bctf.ca';

    if (!$host || !$user || !$pass) {
        error_log("siteMail: SMTP not configured (SMTP_HOST/SMTP_USER/SMTP_PASS missing in config.php)");
        return false;
    }

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = $host;
        $mail->SMTPAuth   = true;
        $mail->Username   = $user;
        $mail->Password   = $pass;
        $mail->SMTPSecure = ($port === 465) ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = $port;

        $mail->setFrom($fromAddr, $fromName);
        $mail->addReplyTo($fromAddr, $fromName);
        $mail->addAddress(siteDeliveryAddress($to));

        $mail->isHTML($isHtml);
        $mail->CharSet = 'UTF-8';
        // Tagged on test with the address it would really have gone to.
        $mail->Subject = siteMailSubject($subject, $to);
        if ($isHtml) {
            $body = siteMailInlineRows($body);
            $mail->AltBody = siteMailPlainText($body);
        }
        $mail->Body    = $body;

        $mail->send();
        _siteMailLog($to, $subject, true, '', $body, $isHtml);
        return true;
    } catch (Exception $e) {
        $err = $mail->ErrorInfo;
        error_log("siteMail failed to {$to}: " . $err);
        _siteMailLog($to, $subject, false, $err, $body, $isHtml);
        return false;
    }
}
