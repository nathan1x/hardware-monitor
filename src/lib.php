<?php
// Shared by the parts of Hardware Monitor. The parts run as separate processes with separate state, so one failing leaves the other running.
const HM = 'hardware.monitor';
const HM_CODE = '@VERSION@'; // build.sh fills it in
$hm_env = fn($k, $d) => getenv($k) ?: $d;
define('HM_CONF', $hm_env('HM_CONF', '/boot/config/plugins/' . HM));   // kept over a reboot, written rarely
define('HM_RUN', $hm_env('HM_RUN', '/var/run/' . HM));                 // in RAM, written every minute
define('HM_EMHTTP', $hm_env('HM_EMHTTP', '/var/local/emhttp'));        // Unraid's own state, only read
define('HM_CRONTAB', $hm_env('HM_CRONTAB', '/etc/cron.d/root'));
define('HM_SCRIPTS', $hm_env('HM_SCRIPTS', '/boot/config/plugins/user.scripts/scripts'));
define('HM_SYSLOG', $hm_env('HM_SYSLOG', '/var/log/syslog'));
define('HM_SYS', $hm_env('HM_SYS', '/sys'));
define('HM_NOTIFY', $hm_env('HM_NOTIFY', '/usr/local/emhttp/webGui/scripts/notify'));
define('HM_OUT_ROOT', $hm_env('HM_OUT_ROOT', '/mnt/'));
define('HM_UPDATE_CRON', $hm_env('HM_UPDATE_CRON', '/usr/local/sbin/update_cron'));
const HM_FAILSAFE = 100;  // degrees written when the real temperature is not known: a fan curve then runs at its top
const HM_FRESH = 180;     // seconds in which another program's write counts as that program being active
const HM_TRIES = 3;       // failed readings in a row before the fail-safe and the alert

if (preg_match('#zoneinfo/(?:posix/)?(.+)$#', (string)@readlink('/etc/localtime'), $hm_m)) @date_default_timezone_set($hm_m[1]);
putenv('PATH=' . $hm_env('HM_PATH', '/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin'));

function hm_read_cfg(string $file): array {
    $out = [];
    foreach (@file($file, FILE_IGNORE_NEW_LINES) ?: [] as $l)
        if (preg_match('/^(\w+)="(.*)"\s*$/', $l, $m)) $out[$m[1]] = $m[2];
    return $out;
}
function hm_cfg(): array { return array_merge(hm_read_cfg(__DIR__ . '/default.cfg'), hm_read_cfg(HM_CONF . '/' . HM . '.cfg')); }

function hm_load(string $file): array {
    $d = json_decode((string)@file_get_contents($file), true);
    return is_array($d) ? $d : [];
}
/** Replaces a file of the plugin's own in one step */
function hm_save(string $file, string $text): void {
    @mkdir(dirname($file), 0755, true);
    if (@file_put_contents("$file.new", $text) !== strlen($text) || !@rename("$file.new", $file)) throw new RuntimeException("cannot write $file");
}
/** One process per part. The lock ends with the process, however it ends */
function hm_lock(string $part) {
    @mkdir(HM_RUN, 0755, true);
    $f = fopen(HM_RUN . "/$part.lock", 'c');
    return $f && flock($f, LOCK_EX | LOCK_NB) ? $f : null;
}
function hm_log(string $s): void { openlog(HM, 0, LOG_USER); syslog(LOG_NOTICE, $s); }

/** Sent in the background, so that a slow agent never holds up a reading */
function hm_notify(string $key, string $subject, string $text, string $level): void {
    hm_log("$subject. $text");
    if (!is_executable(HM_NOTIFY)) return;
    // Unraid names a notification's file after its event and the second, so each kind needs an event of its own
    $a = array_map('escapeshellarg', ['-e', "Hardware Monitor $key", '-s', $subject, '-d', $text, '-i', $level, '-l', '/Dashboard']);
    exec('timeout 60 ' . escapeshellarg(HM_NOTIFY) . ' ' . implode(' ', $a) . ' >/dev/null 2>&1 </dev/null &');
}
/** One notification when a problem starts, one when it ends. $bad null: not known now, so nothing changes */
function hm_alert(array &$alerts, string $key, ?bool $bad, string $subject, string $text, string $level = 'warning', string $ok = ''): void {
    if ($bad === null || $bad === isset($alerts[$key])) return;
    if ($bad) { $alerts[$key] = ['since' => time(), 'what' => $subject]; hm_notify($key, $subject, $text, $level); }
    else { $was = $alerts[$key]['what']; unset($alerts[$key]); hm_notify($key, 'Back to normal: ' . $was, $ok ?: 'The problem has ended.', 'normal'); }
}

function hm_array_started(): bool {
    $v = @file_get_contents(HM_EMHTTP . '/var.ini');
    return $v === false || !preg_match('/^fsState="?(\w*)/m', $v, $m) || $m[1] === 'Started';
}

// ---- the temperature file for the fan controller ----

/** User Scripts jobs on a schedule whose text names the temperature file: they write it too */
function hm_other_writers(string $file): array {
    $out = [];
    if ($file === '') return $out;
    preg_match_all('#' . preg_quote(HM_SCRIPTS, '#') . '/(.+?)/script\b#', preg_replace('/^\s*#.*$/m', '', (string)@file_get_contents(HM_CRONTAB)), $m);
    foreach (array_unique($m[1]) as $name)
        if (str_contains((string)@file_get_contents(HM_SCRIPTS . "/$name/script", false, null, 0, 262144), basename($file))) $out[] = $name;
    return $out;
}
/** Seconds since another program wrote the file, or null when the last write was the plugin's or there is none */
function hm_foreign_age(string $file): ?int {
    clearstatcache();
    $t = @filemtime($file);
    if (!$t || $t === (int)(hm_load(HM_RUN . '/wrote.json')['mtime'] ?? 0)) return null;
    return max(0, time() - $t);
}
/** Why this file must not be written, or '' */
function hm_out_problem(string $file): string {
    if (!str_starts_with($file, HM_OUT_ROOT) || str_contains($file, '/../') || str_ends_with($file, '/')) return 'the temperature file must be a full path under ' . HM_OUT_ROOT;
    // never made: a folder made before the pool is mounted would sit in its place
    if (!is_dir(dirname($file))) return 'the folder ' . dirname($file) . ' does not exist';
    if (is_dir($file)) return "$file is a folder";
    if (is_file($file)) {
        $old = @file_get_contents($file, false, null, 0, 64);
        if ($old === false || strlen($old) > 32 || !preg_match('/^\s*-?[\d.]*\s*$/', $old)) return "$file holds something other than a temperature, so it is left alone";
    }
    return '';
}
/** Writes in place: a container may have mounted the file itself, and it must never be seen empty */
function hm_write_temp(string $file, int $degrees): void {
    if ($why = hm_out_problem($file)) throw new RuntimeException($why);
    $text = $degrees * 1000 . "\n";
    $f = @fopen($file, 'c');
    if (!$f || fwrite($f, $text) !== strlen($text) || !ftruncate($f, strlen($text)) || !fclose($f)) throw new RuntimeException("cannot write $file");
    clearstatcache();
    hm_save(HM_RUN . '/wrote.json', json_encode(['mtime' => filemtime($file), 'file' => $file, 'degrees' => $degrees]));
}
/** The plugin stops writing. A temperature left behind would hold the fans at one speed for good, so the fail-safe takes its place */
function hm_release(): string {
    $file = hm_load(HM_RUN . '/wrote.json')['file'] ?? '';
    if ($file === '') return '';
    $age = hm_foreign_age($file);
    $msg = '';
    if (!hm_other_writers($file) && ($age === null || $age > HM_FRESH)) {
        try {
            hm_write_temp($file, HM_FAILSAFE);
            $msg = "Nothing writes $file any more. It now says " . HM_FAILSAFE . ' °C, so fans that follow it run at full speed until another program writes it.';
        } catch (Throwable $e) { $msg = "$file could not be set to the fail-safe: " . $e->getMessage() . '. Check the fans that follow it.'; }
        hm_log($msg);
    }
    @unlink(HM_RUN . '/wrote.json');
    return $msg;
}
