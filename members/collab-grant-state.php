<?php
/**
 * collab-grant-state.php — whether Collaboration Grant applications are open,
 * readable without a database.
 *
 * The database (collab_grant_fund.apps_open) is the record. This file is a copy
 * for index.php, which never touches the database (see forum-state.php for
 * why). Written when the switch is flipped, and repaired by collab-grant.php
 * whenever it notices the two disagree, so a deploy cannot leave it stale for long.
 *
 * Missing or unreadable means open: the home page card is an invitation, and
 * getting it wrong the other way would hide a program that is running.
 *
 * Deliberately requires nothing. Include it from anywhere.
 */

function cgStatePath(): string { return __DIR__ . '/collab-grant-state.json'; }

function cgStateOpen(): bool {
    $raw = @file_get_contents(cgStatePath());
    if ($raw === false) return true;
    $d = json_decode($raw, true);
    return !is_array($d) || !array_key_exists('open', $d) || !empty($d['open']);
}

function cgWriteState(bool $open): bool {
    $json = json_encode(['open' => $open]);
    $tmp  = cgStatePath() . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || !@rename($tmp, cgStatePath())) {
        @unlink($tmp);
        error_log('cgWriteState: could not write ' . cgStatePath());
        return false;
    }
    return true;
}
