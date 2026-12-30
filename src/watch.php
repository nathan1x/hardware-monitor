<?php
// Watches the drives and the UPS, from what Unraid and NUT already know. It never talks to a drive, so it never wakes one.
//   cron    the every-minute run
//   check   reads once and says what it finds; changes and sends nothing
require_once __DIR__ . '/lib.php';

const HM_DAY = 86400;

/** device => [slot, id] of the drives Unraid has assigned */
function hm_drives(): array {
    $out = [];
    foreach (@parse_ini_file(HM_EMHTTP . '/disks.ini', true, INI_SCANNER_RAW) ?: [] as $d) {
        $d = array_map(fn($v) => is_string($v) ? trim($v, '"') : $v, $d);
        if (($d['device'] ?? '') !== '' && ($d['name'] ?? '') !== '') $out[$d['device']] = ['slot' => $d['name'], 'id' => $d['id'] ?? $d['name']];
    }
    return $out;
}
function hm_label(string $slot, string $dev): string { return ucfirst(preg_replace('/(?<=^disk|^parity)(\d+)$/', ' $1', $slot)) . ($slot === $dev ? '' : " ($dev)"); }

/** The cable error count in Unraid's own copy of a drive's SMART table, or null: NVMe drives have none, sleeping ones keep the last */
function hm_crc(string $slot): ?int {
    return preg_match('/^\s*199\s+\S+\s+\S+\s+\d+\s+\d+\s+\S+\s+\S+\s+\S+\s+\S+\s+(\d+)/m', (string)@file_get_contents(HM_EMHTTP . '/smart/' . basename($slot)), $m) ? (int)$m[1] : null;
}
/** The drive a kernel line is about, as its device name */
function hm_device_of(string $hctl, string $ata): string {
    if ($hctl !== '') return basename((glob(HM_SYS . "/class/scsi_device/$hctl/device/block/*") ?: [''])[0]);
    foreach (glob(HM_SYS . '/block/sd*') ?: [] as $b) if (str_contains((string)realpath($b), "/ata$ata/")) return basename($b);
    return '';
}
function hm_time_of(string $line, int $now): int {
    if (preg_match('/^\d{4}-\d\d-\d\dT\S+/', $line, $m)) return strtotime($m[0]) ?: $now;
    if (!preg_match('/^[A-Z][a-z]{2}\s+\d+ \d\d:\d\d:\d\d/', $line, $m) || !($t = strtotime(preg_replace('/\s+/', ' ', $m[0])))) return $now;
    return $t > $now + HM_DAY ? (strtotime(preg_replace('/^(\S+)\s+(\d+) /', '$1 $2 ' . (date('Y', $now) - 1) . ' ', $m[0])) ?: $now) : $t; // it has no year: December, read in January
}
/** New lines of the system log since the last run, its rotated file included */
function hm_syslog(array &$s, int $now): Generator {
    clearstatcache();
    $files = [];
    $ino = @fileinode(HM_SYSLOG);
    if (isset($s['ino']) && $ino !== $s['ino'] && @fileinode(HM_SYSLOG . '.1') === $s['ino']) $files[] = [HM_SYSLOG . '.1', $s['pos']];
    if (!isset($s['ino']) && is_file(HM_SYSLOG . '.1')) $files[] = [HM_SYSLOG . '.1', 0]; // the first run: the last 24 hours can reach into it
    $from = isset($s['ino']) && $ino === $s['ino'] && $s['pos'] <= @filesize(HM_SYSLOG) ? $s['pos'] : 0;
    $files[] = [HM_SYSLOG, $from];
    // without a position, lines up to the last time seen were counted before the plugin was put in again
    $since = isset($s['ino']) ? 0 : (int)($s['seen'] ?? 0);
    $s['ino'] = $ino; $s['pos'] = $from;
    foreach ($files as [$file, $pos]) {
        if (!($f = @fopen($file, 'r'))) continue;
        if (fstat($f)['size'] - $pos > 50e6) $pos = fstat($f)['size'] - 50000000;
        fseek($f, $pos);
        while (($l = fgets($f)) !== false && str_ends_with($l, "\n")) {
            if ($file === HM_SYSLOG) $s['pos'] = ftell($f);
            if (!preg_match('/\b(sd|ata|nvme|usbhid-ups)/', $l)) continue;
            $t = hm_time_of($l, $now);
            if ($t <= $since) continue;
            $s['seen'] = max($s['seen'] ?? 0, min($t, $now));
            yield [$t, $l];
        }
        fclose($f);
    }
}
/**
 * What a log line reports, or null: ['ups', ''], ['timeout', device], ['abort', device] for a command given up, which the line after it
 * names, and ['command', device, is it the wake-up]. Unraid wakes a drive with hdparm -S0, which is ATA IDLE: e3, the 15th byte
 */
function hm_line(string $l): ?array {
    if (preg_match('/\busbhid-ups(\[\d+\])?: .*(error|fail|no such device|timed? ?out|broken pipe)/i', $l)) return ['ups', ''];
    if (!preg_match('/\bkernel:/', $l)) return null;
    // only a first abort can be a slow wake-up: a reset means that giving up on the command was not enough
    if (preg_match('/\bsd (\d+:\d+:\d+:\d+): .*attempting (\w+ (?:abort|reset))/', $l, $m)) return [$m[2] === 'task abort' ? 'abort' : 'timeout', hm_device_of($m[1], '') ?: "SCSI $m[1]"];
    if (preg_match('/\[(sd[a-z]+)\].* CDB: /', $l, $m)) return ['command', $m[1], (bool)preg_match('/\b85(?: [0-9a-f]{2}){13} e3\b/', $l)];
    if (preg_match('/\[(sd[a-z]+)\].*DID_TIME_OUT/', $l, $m)) return ['timeout', $m[1]];
    if (preg_match('/\bata(\d+)(\.\d+)?: .*(\(timeout\)|exception .*frozen)/', $l, $m)) return ['timeout', hm_device_of('', $m[1]) ?: "SATA port $m[1]"];
    if (preg_match('/\bnvme (nvme\d+): .*\btimeout\b/', $l, $m)) return ['timeout', "$m[1]n1"];
    return null;
}
/** name => value from NUT, or an exception that says why not */
function hm_ups(string $name): array {
    if ($name === '') {
        exec('timeout -k 2 10 upsc -l 127.0.0.1 2>/dev/null', $l, $rc);
        $name = trim($l[0] ?? '');
        if ($name === '') throw new RuntimeException($rc === 127 ? 'NUT is not installed' : 'NUT names no UPS, or is not running');
    }
    if (!preg_match('/^[\w.-]+(@[\w.:-]+)?$/', $name)) throw new RuntimeException('the UPS name is not valid');
    if (!str_contains($name, '@')) $name .= '@127.0.0.1';
    exec('timeout -k 2 10 upsc ' . escapeshellarg($name) . ' 2>&1', $l2, $rc);
    $v = [];
    foreach ($l2 as $x) if (preg_match('/^([\w.]+): (.*)$/', $x, $m)) $v[$m[1]] = trim($m[2]);
    if ($rc !== 0 || !isset($v['ups.status'])) throw new RuntimeException('NUT says: ' . mb_strimwidth(trim(implode(' ', array_slice($l2, -2))) ?: "no answer (code $rc)", 0, 160, '...'));
    return $v;
}
$hm_sum = fn(array $ev) => array_sum(array_column($ev, 1));
/** Over its limit, or down to half of it, or in between (null: stays as it is). A limit of 0 is off */
function hm_over(int $n, int $limit): ?bool { return $limit < 1 ? false : ($n >= $limit ? true : ($n <= intdiv($limit, 2) ? false : null)); }

/** Brings the state up to now, and gives the drives that were slow to wake up. It sends and logs nothing, so a check can use it on a copy */
function hm_collect(array $c, array &$s, int $now): array {
    $s += ['crc' => [], 'crcev' => [], 'tmo' => [], 'wake' => [], 'open' => [], 'usb' => [], 'days' => [], 'alerts' => [], 'upsfails' => 0, 'lowrun' => 0];
    $s['at'] = $now;
    $today = date('Y-m-d', $now);
    $add = function (int $t, string $what, int $n) use (&$s) { $d = date('Y-m-d', $t); $s['days'][$d][$what] = ($s['days'][$d][$what] ?? 0) + $n; };
    $drives = hm_drives();
    $s['days'][$today] ??= [];

    if ($c['DRIVES'] === 'yes') foreach ($drives as $dev => $d) {
        if (($n = hm_crc($d['slot'])) === null) continue;
        $old = $s['crc'][$d['id']]['n'] ?? $n;
        if ($n > $old) { $s['crcev'][$d['slot']][] = [$now, $n - $old]; $add($now, 'crc', $n - $old); }
        $s['crc'][$d['id']] = ['n' => $n, 'slot' => $d['slot']];
    }
    $slow = [];
    $stall = function (string $kind, string $slot, int $t) use (&$s, &$slow, $add) {
        $last = ($s[$kind][$slot] ?? []) ? end($s[$kind][$slot]) : [0];
        if (abs($t - $last[0]) < 60) return; // the lines of one stall
        $s[$kind][$slot][] = [$t, 1];
        $add($t, $kind === 'wake' ? 'wake' : 'timeout', 1);
        if ($kind === 'wake') $slow[] = $slot;
    };
    foreach (hm_syslog($s, $now) as [$t, $l]) {
        if (!($e = hm_line($l))) continue;
        $n = preg_match('/message repeated (\d+) times/', $l, $m) ? (int)$m[1] : 1;
        if ($e[0] === 'ups') {
            if ($c['UPS'] !== 'yes') continue;
            $h = intdiv($t, 3600) * 3600; // by the hour: there are many
            $s['usb'][$h] = [$h, ($s['usb'][$h][1] ?? 0) + $n];
            $add($t, 'ups', $n);
        } elseif ($c['DRIVES'] === 'yes') {
            $slot = $drives[$e[1]]['slot'] ?? $e[1];
            if ($e[0] === 'command') {
                if (isset($s['open'][$slot]) && $t - $s['open'][$slot] <= 5) { $stall($e[2] ? 'wake' : 'tmo', $slot, $s['open'][$slot]); unset($s['open'][$slot]); }
                continue;
            }
            if (isset($s['open'][$slot])) { $stall('tmo', $slot, $s['open'][$slot]); unset($s['open'][$slot]); }
            if ($e[0] === 'abort') $s['open'][$slot] = $t; else $stall('tmo', $slot, $t);
        }
    }
    // its command was never named: a stall like any other. One of the last seconds waits for the next run
    foreach ($s['open'] as $slot => $t) if ($t < $now - 5) { $stall('tmo', $slot, $t); unset($s['open'][$slot]); }
    foreach (['crcev', 'tmo', 'wake'] as $k) {
        foreach ($s[$k] as $slot => $ev) $s[$k][$slot] = array_values(array_filter($ev, fn($e) => $e[0] > $now - HM_DAY));
        $s[$k] = array_filter($s[$k]);
    }
    $s['usb'] = array_filter($s['usb'], fn($e) => $e[0] > $now - HM_DAY);
    ksort($s['days']);
    $s['days'] = array_slice($s['days'], -90, null, true);

    if ($c['UPS'] === 'yes') {
        try { $s['ups'] = array_intersect_key(hm_ups($c['UPS_NAME']), array_flip(['ups.status', 'ups.load', 'battery.charge', 'battery.runtime'])); $s['upswhy'] = ''; $s['upsfails'] = 0; }
        catch (Throwable $e) { $s['ups'] = []; $s['upswhy'] = $e->getMessage(); $s['upsfails']++; }
    } else { $s['ups'] = []; $s['upsfails'] = 0; }
    return $slow;
}

function hm_watch_alerts(array $c, array &$s, array $drives): void {
    global $hm_sum;
    $a = &$s['alerts'];
    $dev = array_flip(array_map(fn($d) => $d['slot'], $drives));
    $slots = array_unique([...array_keys($dev), ...array_keys($s['crcev']), ...array_keys($s['tmo']), ...array_keys($s['wake'])]);
    // an alert of a drive that is gone, or of a part that was turned off, ends without a word
    foreach (array_keys($a) as $k) {
        [$kind, $slot] = explode(':', $k, 2) + [1 => ''];
        if (in_array($kind, ['cable', 'timeout', 'wake']) ? $c['DRIVES'] !== 'yes' || !in_array($slot, $slots) : str_starts_with($k, 'ups') && $c['UPS'] !== 'yes') unset($a[$k]);
    }
    if ($c['DRIVES'] === 'yes') foreach ($slots as $slot) {
        $name = hm_label($slot, $dev[$slot] ?? $slot);
        $n = $hm_sum($s['crcev'][$slot] ?? []);
        hm_alert($a, "cable:$slot", hm_over($n, (int)$c['CRC_LIMIT']), "Cable errors on $name are rising", "$n new CRC errors in 24 hours. The data is sent again, so nothing is lost, but its cable or slot needs a look.", 'warning', 'Few or no new CRC errors in the last 24 hours.');
        $n = $hm_sum($s['tmo'][$slot] ?? []);
        hm_alert($a, "timeout:$slot", hm_over($n, (int)$c['TIMEOUT_LIMIT']), "$name stopped answering", "The system log shows it timed out $n time" . ($n === 1 ? '' : 's') . ' in 24 hours.', 'warning', 'No new timeouts in the last 24 hours.');
        $n = $hm_sum($s['wake'][$slot] ?? []);
        hm_alert($a, "wake:$slot", hm_over($n, (int)$c['WAKE_LIMIT']), "$name is often slow to wake up", "It took too long to spin up $n times in 24 hours. Once in a while is harmless; more often can be an ageing drive or weak power.", 'warning', 'It is no longer often slow to wake up.');
    }
    if ($c['UPS'] === 'yes') {
        $n = $hm_sum($s['usb']);
        hm_alert($a, 'ups-usb', hm_over($n, (int)$c['UPS_ERRORS']), 'UPS connection has many errors', "$n USB errors in 24 hours. Some UPS models log many while they work normally. If it is far more than usual, try another USB port or cable.", 'warning', "$n USB errors in the last 24 hours.");
        hm_alert($a, 'ups-silent', $s['upsfails'] >= 5 ? true : ($s['upsfails'] === 0 ? false : null), 'UPS is not reporting', "{$s['upswhy']}. A power cut may not shut the server down cleanly.", 'alert', 'The UPS reports again.');
        $st = explode(' ', $s['ups']['ups.status'] ?? '');
        if ($s['ups']) hm_alert($a, 'ups-battery', in_array('RB', $st), 'UPS asks for a new battery', 'It reports that its battery has to be replaced.', 'warning', 'It no longer asks for a new battery.');
        // only on mains and charged: a low runtime on battery is NUT's to act on
        $run = is_numeric($s['ups']['battery.runtime'] ?? null) ? $s['ups']['battery.runtime'] / 60 : null;
        $min = (int)$c['UPS_RUNTIME'];
        if ($min < 1) unset($a['ups-runtime']);
        elseif ($run !== null && in_array('OL', $st) && ($s['ups']['battery.charge'] ?? 0) >= 95) {
            $s['lowrun'] = $run < $min ? $s['lowrun'] + 1 : 0;
            hm_alert($a, 'ups-runtime', $s['lowrun'] >= 5 ? true : ($run >= $min + 2 ? false : null), 'UPS battery would not last long', sprintf('Fully charged, it gives %.0f minutes at the present load; the limit is %d.', $run, $min), 'warning', sprintf('It gives %.0f minutes.', $run));
        }
    }
}
/** The HBA part runs on its own. If it has stopped, its file would hold the fans at one speed, so this one steps in */
function hm_guard_hba(array $c, array &$s, int $now): void {
    if ($c['HBA'] !== 'yes' || !hm_array_started()) { unset($s['alerts']['hba-stopped']); return; }
    $since = max((int)@filemtime(HM_CONF . '/' . HM . '.cfg'), (int)(hm_load(HM_RUN . '/hba.json')['at'] ?? 0), $s['first'] ?? $now);
    $stopped = $now - $since > 300;
    clearstatcache();
    if ($stopped && $c['OUT_FILE'] !== '' && $now - (int)@filemtime($c['OUT_FILE']) > 300)
        try { hm_write_temp($c['OUT_FILE'], HM_FAILSAFE); } catch (Throwable $e) { hm_log($e->getMessage()); }
    hm_alert($s['alerts'], 'hba-stopped', $stopped, 'HBA temperature readings have stopped', 'None for ' . intdiv($now - $since, 60) . ' minutes.' . ($c['OUT_FILE'] === '' ? '' : ' If nothing else writes the fan file, it says ' . HM_FAILSAFE . ' °C, so the fans that follow it run at full speed.'), 'alert', 'The HBA is read again.');
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) return;
$c = hm_cfg();
$ram = HM_RUN . '/watch.json'; $rom = HM_CONF . '/history.json';
$s = hm_load($ram);
if (!$s) { $s = hm_load($rom); unset($s['ino'], $s['pos'], $s['first'], $s['at']); } // a reboot has emptied the log too
$now = time();
switch ($argv[1] ?? '') {
    case 'cron':
        if (!($lock = hm_lock('watch'))) exit;
        $s['first'] ??= $now; // the guard counts from here after a start
        // what is worth a write to the boot drive: a new day, a drive's count, a timeout, an alert
        $sig = fn($s) => md5(json_encode([$s['crc'] ?? [], array_key_last($s['days'] ?? []), array_sum(array_column($s['days'] ?? [], 'timeout')), array_sum(array_column($s['days'] ?? [], 'wake')), array_keys($s['alerts'] ?? [])]));
        $was = $sig($s);
        $s += ['alerts' => []];
        hm_guard_hba($c, $s, $now); // first: it matters most
        hm_save($ram, json_encode($s)); // so that a failure below does not send its alert again every minute
        $why = '';
        try {
            $dev = array_flip(array_map(fn($d) => $d['slot'], hm_drives()));
            foreach (hm_collect($c, $s, $now) as $slot) hm_log(hm_label($slot, $dev[$slot] ?? $slot) . ' was slow to wake up. Only logged: ' . $hm_sum($s['wake'][$slot] ?? []) . " in 24 hours, the limit is {$c['WAKE_LIMIT']}");
            hm_watch_alerts($c, $s, hm_drives());
        } catch (Throwable $e) { $why = $e->getMessage() . ' at line ' . $e->getLine(); }
        hm_alert($s['alerts'], 'watcher', $why !== '', 'Drive and UPS watcher has a fault', "$why. HBA readings go on without it.", 'warning', 'It works again.');
        hm_save($ram, json_encode($s));
        if ($sig($s) !== $was) hm_save($rom, json_encode($s));
        break;
    case 'check':
        $c['DRIVES'] = $c['UPS'] = 'yes';
        hm_collect($c, $s, $now);
        $list = hm_drives();
        $n = 0;
        foreach ($list as $dev => $d) if (($x = hm_crc($d['slot'])) !== null) { $n++; if ($x) echo hm_label($d['slot'], $dev) . ": $x CRC errors in its life\n"; }
        echo 'Drives: ' . count($list) . " assigned, $n with a cable error count" . ($n ? '' : '. PROBLEM: Unraid has no SMART tables to read yet') . "\n";
        foreach ($s['tmo'] as $slot => $ev) echo hm_label($slot, $slot) . ': ' . $hm_sum($ev) . " timeouts in 24 hours\n";
        foreach ($s['wake'] as $slot => $ev) echo hm_label($slot, $slot) . ': ' . $hm_sum($ev) . " slow wake-ups in 24 hours (limit {$c['WAKE_LIMIT']})\n";
        if (!is_readable(HM_SYSLOG)) echo "System log: PROBLEM: cannot be read\n";
        $u = $s['ups'];
        echo $u ? "UPS: {$u['ups.status']}, charge " . ($u['battery.charge'] ?? '?') . ' %, load ' . ($u['ups.load'] ?? '?') . ' %, runtime ' . (isset($u['battery.runtime']) ? round($u['battery.runtime'] / 60) . ' min' : '?') . "\n" : "UPS: PROBLEM: {$s['upswhy']}\n";
        echo 'UPS connection: ' . $hm_sum($s['usb']) . " USB errors in 24 hours (limit {$c['UPS_ERRORS']})\n";
        break;
    default: fwrite(STDERR, "usage: watch.php cron|check\n"); exit(1);
}
