<?php
/**
 * claude.php — every call the site makes to Claude goes through here.
 *
 * Why it exists: on 2026-11-30 Anthropic retired claude-sonnet-4-5, which six
 * receipt-scan pages named in their own copy of the same curl block. Every scan
 * failed from that day, and the page said only "Upload failed". Three things
 * stop that happening again:
 *
 *   1. CLAUDE_MODELS — one place that says which model does which job. Moving
 *      to a new model is a one-line change here, tried on the test site first.
 *
 *   2. A stand-in. If Anthropic answers that the model does not exist, the
 *      newest model of the same kind (Sonnet for Sonnet) is looked up, the
 *      request is retried on it, and the webmaster is emailed. The stand-in is
 *      remembered until CLAUDE_MODELS is changed by hand, so the lookup happens
 *      once, not on every receipt. It is a stopgap: a new model can read
 *      differently, and only a person trying it can say it reads well.
 *
 *   3. A weekly check (claudeWeeklyCheck), run lazily by whichever page calls
 *      Claude first that week, and by the Approvals page. It emails when a
 *      model here is gone, or is within 60 days of a retirement date written
 *      into CLAUDE_MODELS when Anthropic announces one.
 *
 * Reading the reply: newer models think before they answer, so content[0] is
 * often a thinking block. claudeCall() joins the TEXT blocks and returns them,
 * so no page has to know that.
 *
 * Nothing here may stop a page working. The database and mail are best effort;
 * a failure in either is logged and the call goes on.
 */

require_once __DIR__ . '/../inc/env.php'; // loads config.php

/*
 * Which model does which job.
 *
 *   model    — the model ID, exactly as Anthropic lists it.
 *   retires  — optional, YYYY-MM-DD: fill in when Anthropic emails a
 *              deprecation notice, and the weekly check warns 60 days ahead.
 *   effort   — optional output_config.effort. Models from 4.6 on think first,
 *              and thinking is paid out of max_tokens; reading a receipt needs
 *              little of it. Leave out for models that reject effort (Haiku 4.5).
 *   fallbacks— optional: ask Anthropic to re-route a refused request (beta).
 */
const CLAUDE_MODELS = [
    // Receipts on member claims, Pro-D claims and the President's vouchers.
    'receipts'  => ['model' => 'claude-sonnet-5-5', 'effort' => 'low', 'fallbacks' => true],
    // The surname off a new member's BCTF form.
    'bctf_form' => ['model' => 'claude-opus-5', 'effort' => 'low'],
    // School District release-time invoices for collaboration grants.
    'invoices'  => ['model' => 'claude-opus-5-5', 'effort' => 'low', 'fallbacks' => true],
    // The public "Ask" search box.
    'ask'       => ['model' => 'claude-haiku-4-5'],
    // The Contract Assistant.
    'contract'  => ['model' => 'claude-opus-5-5', 'effort' => 'medium', 'fallbacks' => true],
];

const CLAUDE_FALLBACK_BETA = 'server-side-fallback-2026-07-01';

/** The model this job runs on now: the stand-in if one was needed, else CLAUDE_MODELS. */
function claudeModelFor(string $job): string {
    $configured = CLAUDE_MODELS[$job]['model'] ?? '';
    $state = claudeStateGet($job);
    if ($state && $state['configured'] === $configured && !empty($state['standin'])) {
        return $state['standin'];
    }
    return $configured;
}

/**
 * Send one request. $body is the Messages API body without 'model'.
 * $opts: timeout (seconds, default 60), version (anthropic-version header).
 *
 * Returns:
 *   ok     — true when Claude answered and the answer was not refused
 *   text   — the text blocks joined (never a thinking block)
 *   stop   — stop_reason
 *   usage  — the usage array
 *   model  — the model that answered
 *   http   — HTTP status (0 = no connection)
 *   error  — a short reason when !ok, for the log or a tooltip
 *   data   — the decoded reply
 */
function claudeCall(string $job, array $body, array $opts = []): array {
    $fail = function (string $why, int $http = 0, string $model = '') {
        return ['ok' => false, 'text' => '', 'stop' => '', 'usage' => [], 'model' => $model,
                'http' => $http, 'error' => $why, 'data' => []];
    };
    if (!defined('CLAUDE_API_KEY') || !CLAUDE_API_KEY) return $fail('The Claude API key is not set up on this server.');
    if (!array_key_exists($job, CLAUDE_MODELS)) return $fail('Unknown Claude job: ' . $job);

    claudeScheduleCheck();

    $model = claudeModelFor($job);
    $isStandin = $model !== CLAUDE_MODELS[$job]['model'];
    $res = claudeSend($job, $model, $body, $opts, $isStandin);

    // The model is gone. Find the newest of its kind, retry once, tell someone.
    if (claudeIsMissingModel($res)) {
        $standin = claudeNewestLike($model);
        if ($standin && $standin !== $model) {
            $retry = claudeSend($job, $standin, $body, $opts, true);
            if ($retry['ok']) {
                claudeStateSet($job, ['standin' => $standin, 'note' => $model . ' retired; using ' . $standin]);
                claudeAlert($job, 'switched',
                    "Anthropic no longer offers {$model}, which the site uses for \"{$job}\".\n\n"
                  . "It has switched to {$standin} on its own, and that worked. It is a stand-in: "
                  . "try a few on the test site, then set the model in members/claude.php (CLAUDE_MODELS). "
                  . "This email will not repeat for this switch.");
                return $retry;
            }
            claudeAlert($job, 'failed',
                "Anthropic no longer offers {$model}, which the site uses for \"{$job}\". "
              . "The site tried {$standin} instead and that failed too (HTTP {$retry['http']}: {$retry['error']}).\n\n"
              . "Until members/claude.php is updated, this feature is not working.");
            return $retry;
        }
        claudeAlert($job, 'failed',
            "Anthropic no longer offers {$model}, which the site uses for \"{$job}\", "
          . "and no newer model of the same kind could be found.\n\n"
          . "Until members/claude.php is updated, this feature is not working.");
    }
    return $res;
}

/** One request to one model. A stand-in gets no beta parameters and more room. */
function claudeSend(string $job, string $model, array $body, array $opts, bool $isStandin): array {
    $cfg     = CLAUDE_MODELS[$job];
    $version = $opts['version'] ?? '2023-06-01';
    $timeout = (int)($opts['timeout'] ?? 60);

    $body = ['model' => $model] + $body;
    $headers = [
        'x-api-key: ' . CLAUDE_API_KEY,
        'anthropic-version: ' . $version,
        'content-type: application/json',
    ];
    if (!$isStandin) {
        if (!empty($cfg['effort'])) {
            $body['output_config'] = ($body['output_config'] ?? []) + ['effort' => $cfg['effort']];
        }
        if (!empty($cfg['fallbacks'])) {
            $body['fallbacks'] = 'default';
            $headers[] = 'anthropic-beta: ' . CLAUDE_FALLBACK_BETA;
        }
    } else {
        // An unknown model may think first; give it room to answer as well.
        $body['max_tokens'] = max((int)($body['max_tokens'] ?? 0), 4000);
    }

    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body),
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeout,
    ]);
    $response = curl_exec($ch);
    $http     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    $data = is_string($response) ? json_decode($response, true) : null;
    $out  = ['ok' => false, 'text' => '', 'stop' => '', 'usage' => [], 'model' => $model,
             'http' => $http, 'error' => '', 'data' => is_array($data) ? $data : []];

    if ($response === false || $http === 0) {
        $out['error'] = 'No answer from Claude' . ($curlErr ? ' (' . $curlErr . ')' : '') . '.';
        error_log("claudeCall[$job/$model]: " . $out['error']);
        return $out;
    }
    if ($http !== 200 || !is_array($data)) {
        $out['error'] = 'Claude returned HTTP ' . $http
                      . (isset($data['error']['message']) ? ': ' . $data['error']['message'] : '') . '.';
        error_log("claudeCall[$job/$model]: HTTP $http " . substr((string)$response, 0, 500));
        return $out;
    }

    $text = '';
    foreach ($data['content'] ?? [] as $b) {
        if (($b['type'] ?? '') === 'text') $text .= (string)($b['text'] ?? '');
    }
    $out['text']  = $text;
    $out['stop']  = (string)($data['stop_reason'] ?? '');
    $out['usage'] = $data['usage'] ?? [];
    $out['model'] = (string)($data['model'] ?? $model);

    if ($out['stop'] === 'refusal') {
        $out['error'] = 'Claude declined this one.';
    } elseif (trim($text) === '' && $out['stop'] === 'max_tokens') {
        $out['error'] = 'Claude ran out of room before answering.';
        error_log("claudeCall[$job/$model]: max_tokens with no text");
    } elseif (trim($text) === '') {
        $out['error'] = 'Claude returned an empty answer.';
    } else {
        $out['ok'] = true;
    }
    return $out;
}

/** JSON out of a reply, with any ```json fences taken off. Null if it is not JSON. */
function claudeJson(string $text): ?array {
    $t = preg_replace('/^```(?:json)?\s*/i', '', trim($text));
    $t = preg_replace('/\s*```$/', '', $t);
    $v = json_decode($t, true);
    return is_array($v) ? $v : null;
}

/** Did Anthropic say the model does not exist (retired or mistyped)? */
function claudeIsMissingModel(array $res): bool {
    if ($res['http'] !== 404 && $res['http'] !== 400) return false;
    $err = $res['data']['error'] ?? [];
    $type = (string)($err['type'] ?? '');
    $msg  = strtolower((string)($err['message'] ?? ''));
    return $type === 'not_found_error' || ($type === 'invalid_request_error' && strpos($msg, 'model') !== false
                                           && (strpos($msg, 'not found') !== false || strpos($msg, 'retired') !== false
                                               || strpos($msg, 'deprecated') !== false));
}

/** Every model Anthropic offers this key: id => created_at. Null if the list could not be read. */
function claudeListModels(): ?array {
    static $cache = null;
    if ($cache !== null) return $cache;
    if (!defined('CLAUDE_API_KEY') || !CLAUDE_API_KEY) return null;
    $out = [];
    $after = '';
    for ($page = 0; $page < 5; $page++) {
        $ch = curl_init('https://api.anthropic.com/v1/models?limit=100' . ($after !== '' ? '&after_id=' . rawurlencode($after) : ''));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['x-api-key: ' . CLAUDE_API_KEY, 'anthropic-version: 2023-06-01'],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
        ]);
        $resp = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = is_string($resp) ? json_decode($resp, true) : null;
        if ($http !== 200 || !is_array($data) || !isset($data['data'])) {
            error_log('claudeListModels: HTTP ' . $http . ' ' . substr((string)$resp, 0, 300));
            return null;
        }
        foreach ($data['data'] as $m) {
            if (!empty($m['id'])) $out[$m['id']] = (string)($m['created_at'] ?? '');
        }
        if (empty($data['has_more']) || empty($data['last_id'])) break;
        $after = (string)$data['last_id'];
    }
    return $cache = $out;
}

/**
 * Is this model really gone? The list names models by their full dated ID, so
 * a short name such as claude-haiku-4-5 is missing from it while still
 * working. Asking for the model by name settles it: 404 means gone. Anything
 * else (a network error, a 5xx) is not evidence, and says no.
 */
function claudeModelGone(string $model): bool {
    $ch = curl_init('https://api.anthropic.com/v1/models/' . rawurlencode($model));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['x-api-key: ' . CLAUDE_API_KEY, 'anthropic-version: 2023-06-01'],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
    ]);
    curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $http === 404;
}

/** "opus", "sonnet" or "haiku" — or '' for anything else, which never gets a stand-in. */
function claudeFamily(string $model): string {
    return preg_match('/^claude-(opus|sonnet|haiku)-/', $model, $m) ? $m[1] : '';
}

/** The newest model Anthropic lists of the same kind as $model. */
function claudeNewestLike(string $model): ?string {
    $family = claudeFamily($model);
    $list = claudeListModels();
    if ($family === '' || !$list) return null;
    $best = null; $bestAt = '';
    foreach ($list as $id => $at) {
        if (claudeFamily($id) !== $family) continue;
        if ($best === null || strcmp($at, $bestAt) > 0) { $best = $id; $bestAt = $at; }
    }
    return $best;
}

/**
 * Run the check once this request's page has gone to the browser, so nobody
 * waits on it: it can make several calls to Anthropic, and a slow answer
 * there must not hold up a receipt or the Approvals page. Once per request.
 */
function claudeScheduleCheck(): void {
    static $scheduled = false;
    if ($scheduled) return;
    $scheduled = true;
    register_shutdown_function(function () {
        try {
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            ignore_user_abort(true);
            if (function_exists('litespeed_finish_request'))   litespeed_finish_request();
            elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            @set_time_limit(120);
            claudeWeeklyCheck();
        } catch (\Throwable $e) {
            error_log('claudeScheduleCheck: ' . $e->getMessage());
        }
    });
}

/**
 * Once a week: is every model in CLAUDE_MODELS still offered, and is any of
 * them within 60 days of a retirement date? Each warning is emailed until it
 * has gone out once. Called after the response (claudeScheduleCheck).
 */
function claudeWeeklyCheck(bool $force = false): void {
    $state = claudeStateGet('__weekly');
    $due = $force || !$state || empty($state['alerted_at'])
        || strtotime($state['alerted_at']) < time() - 7 * 86400;
    // A model changed in CLAUDE_MODELS is checked now, not next week.
    foreach (CLAUDE_MODELS as $job => $cfg) {
        $s = claudeStateGet($job);
        if ($s && $s['configured'] !== $cfg['model']) { $due = true; break; }
    }

    if ($due) {
        // Recorded first, so a slow or failing check does not run on every request.
        claudeStateSet('__weekly', ['alerted_at' => date('Y-m-d H:i:s')]);
        $list = claudeListModels();
        foreach (CLAUDE_MODELS as $job => $cfg) {
            $note = null;
            if ($list !== null && !isset($list[$cfg['model']]) && claudeModelGone($cfg['model'])) {
                $newest = claudeNewestLike($cfg['model']);
                $note = $cfg['model'] . ' is no longer offered'
                      . ($newest ? '; the newest of its kind is ' . $newest : '') . '.';
            } elseif (!empty($cfg['retires'])) {
                $days = (int)floor((strtotime($cfg['retires']) - time()) / 86400);
                if ($days <= 60) {
                    $note = $cfg['model'] . ' retires on ' . $cfg['retires']
                          . ($days >= 0 ? " ({$days} days)." : '.');
                }
            }
            claudeStateSet($job, ['note' => $note]);
        }
    }

    /* Each warning is emailed once it has actually gone out — checked on every
     * call, not only weekly, so a failed send is retried the next day. A
     * delivered warning costs one row read here. */
    foreach (CLAUDE_MODELS as $job => $cfg) {
        $s = claudeStateGet($job);
        if (!empty($s['note']) && $s['configured'] === $cfg['model']) {
            claudeAlert($job, 'warning',
                $s['note'] . "\n\nSet a newer model for \"{$job}\" in members/claude.php (CLAUDE_MODELS) and try it on the test site.",
                $s['note']);
        }
    }
}

/** The current warnings (job => sentence), from the database only — no call
 *  to Anthropic, so a page can show them without waiting. */
function claudeWarnings(): array {
    $warnings = [];
    foreach (CLAUDE_MODELS as $job => $cfg) {
        $s = claudeStateGet($job);
        // Written about a model that has since been replaced: no longer true.
        if (!$s || $s['configured'] !== $cfg['model']) continue;
        if (!empty($s['standin'])) {
            $warnings[$job] = $cfg['model'] . ' retired; running on ' . $s['standin'] . ' until it is replaced.';
        } elseif (!empty($s['note'])) {
            $warnings[$job] = $s['note'];
        }
    }
    return $warnings;
}

/** Who hears about it: CLAUDE_ALERT_EMAIL, else the addresses the site already alerts. */
function claudeAlertTo(): string {
    foreach (['CLAUDE_ALERT_EMAIL', 'TOKEN_ALERT_EMAIL', 'EXPENSE_ADMIN_EMAIL', 'PROD_ADMIN_EMAIL'] as $c) {
        if (defined($c) && constant($c)) return (string)constant($c);
    }
    return 'lp54@bctf.ca';
}

/**
 * Email the webmaster, at most one attempt a day per job and kind.
 *
 * $once: a warning that should arrive exactly once. It is recorded only when
 * the mail actually went, so a day the mail server was down is retried the
 * next day instead of being taken as delivered. Returns whether it was sent.
 */
function claudeAlert(string $job, string $kind, string $body, ?string $once = null): bool {
    $key = '__alert_' . $job . '_' . $kind;
    $s = claudeStateGet($key);
    if ($once !== null && $s && ($s['note'] ?? null) === $once) return true;
    if ($s && !empty($s['alerted_at']) && strtotime($s['alerted_at']) > time() - 86400) return false;
    claudeStateSet($key, ['alerted_at' => date('Y-m-d H:i:s')]);
    error_log("claudeAlert[$job/$kind]: " . str_replace("\n", ' ', $body));
    $sent = false;
    try {
        require_once __DIR__ . '/smtp.php';
        $subject = $kind === 'warning' ? 'BVTU site: a Claude model needs replacing'
                 : ($kind === 'switched' ? 'BVTU site: switched to a stand-in Claude model'
                                         : 'BVTU site: Claude is not working for ' . $job);
        $sent = siteMail(claudeAlertTo(), $subject, $body);
    } catch (Throwable $e) {
        error_log('claudeAlert: mail failed: ' . $e->getMessage());
    }
    if (!$sent) {
        error_log("claudeAlert[$job/$kind]: not sent; will try again tomorrow");
    } elseif ($once !== null) {
        claudeStateSet($key, ['note' => $once]);
    }
    return $sent;
}

/* ── Remembered state: one small table, best effort ──────────────────────── */

function claudeDb(): ?PDO {
    static $pdo = false;
    if ($pdo !== false) return $pdo;
    $pdo = null;
    if (!defined('DB_HOST')) return null;
    try {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT            => 5,
        ]);
        $pdo->exec("CREATE TABLE IF NOT EXISTS claude_model_state (
            job        VARCHAR(80)  NOT NULL PRIMARY KEY,
            configured VARCHAR(80)  NOT NULL DEFAULT '',
            standin    VARCHAR(80)  NULL,
            note       VARCHAR(255) NULL,
            alerted_at DATETIME     NULL,
            updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {
        error_log('claudeDb: ' . $e->getMessage());
        $pdo = null;
    }
    return $pdo;
}

function claudeStateGet(string $job): ?array {
    $db = claudeDb();
    if (!$db) return null;
    try {
        $st = $db->prepare('SELECT * FROM claude_model_state WHERE job = ?');
        $st->execute([$job]);
        $row = $st->fetch();
        return $row ?: null;
    } catch (Throwable $e) {
        error_log('claudeStateGet: ' . $e->getMessage());
        return null;
    }
}

/** Upsert. The configured model is always written with it, so a stand-in
 *  stops applying the moment CLAUDE_MODELS is changed. */
function claudeStateSet(string $job, array $fields): void {
    $db = claudeDb();
    if (!$db) return;
    $fields['configured'] = CLAUDE_MODELS[$job]['model'] ?? '';
    $cols = array_keys($fields);
    $updates = array_map(function ($c) { return "$c = VALUES($c)"; }, $cols);
    // A stand-in chosen for an older configured model must not carry over to
    // a new one. MySQL applies these left to right, so this goes before the
    // configured column is overwritten.
    if (!array_key_exists('standin', $fields)) {
        array_unshift($updates, 'standin = IF(configured = VALUES(configured), standin, NULL)');
    }
    $sql = 'INSERT INTO claude_model_state (job, ' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols)) . ')'
         . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);
    try {
        $db->prepare($sql)->execute(array_merge([$job], array_values($fields)));
    } catch (Throwable $e) {
        error_log('claudeStateSet: ' . $e->getMessage());
    }
}
