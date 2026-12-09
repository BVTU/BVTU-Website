<?php
declare(strict_types=1);
/*
 * inc/report-limit.php: how often the public Report It endpoints may be used.
 *
 * Files in the temp directory rather than a table: no schema, nothing in them
 * but a hash and some timestamps, and losing them costs nothing. A school's
 * staff share one address, so the per-address limits are small but not one.
 *
 * Key on REMOTE_ADDR, as event-db.php's limits are. Not on
 * turnstileClientIp(): that prefers CF-Connecting-IP, which a caller talking
 * to the server directly can set to anything, getting a fresh allowance per
 * request. Pair every per-address limit with a site-wide one, which stops
 * volume whatever the address turns out to be.
 *
 * $scope keeps each endpoint's counts apart: report-email, report-draft.
 * Returns false when $key has already been used $max times in the last hour.
 */
function reportRateHit(string $key, int $max, string $scope): bool {
    $file = rtrim(sys_get_temp_dir(), '/') . '/bvtu-report-' . sha1($key . '|' . $scope) . '.json';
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
