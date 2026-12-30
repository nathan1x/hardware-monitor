<?php
// Reads the HBA's temperature and passes it on to the fan controller's file.
//   cron    the every-minute run
//   check   reads once and says what a run would do; writes and sends nothing
//   release stops writing the file: see hm_release
require_once __DIR__ . '/lib.php';

/** A process as 'pid start-time', or '' when it has ended. Never by its command line: that looks empty for a moment whenever a process starts a program */
function hm_process(int $pid): string {
    // the start time is the 20th field after the name, which can hold spaces and brackets itself
    $f = explode(' ', substr((string)strrchr((string)@file_get_contents("/proc/$pid/stat"), ')'), 2));
    return $pid > 0 && isset($f[19]) && !in_array($f[0], ['Z', 'X']) ? "$pid $f[19]" : '';
}
/** Is the storcli of an earlier run still there? One stuck in the kernel cannot be killed, and more of them would not help */
function hm_running(string $pidfile): bool {
    $was = trim((string)@file_get_contents($pidfile));
    return $was !== '' && hm_process((int)$was) === $was;
}
/** Degrees, or an exception that says why not. storcli runs on its own: this process never waits for it without end */
function hm_hba_temp(array $c, string $tag): int {
    if (!is_file($c['STORCLI']) || !is_executable($c['STORCLI'])) throw new RuntimeException("storcli is not at {$c['STORCLI']}, or cannot be run");
    $limit = (int)(getenv('HM_STORCLI_TIMEOUT') ?: 20);
    $dir = HM_RUN . "/storcli-$tag"; // storcli leaves its own log in the folder it runs in
    @mkdir($dir, 0755, true);
    if (@filesize("$dir/storcli.log") > 1048576) @unlink("$dir/storcli.log");
    if (hm_running("$dir/pid")) throw new RuntimeException('storcli is still stuck from an earlier reading');
    $out = "$dir/out." . getmypid();
    $pid = (int)exec('cd ' . escapeshellarg($dir) . " && { setsid timeout -k 3 $limit " . escapeshellarg($c['STORCLI']) . ' /c' . (int)$c['CONTROLLER']
        . ' show temperature >' . escapeshellarg($out) . ' 2>&1 </dev/null & echo $!; }');
    file_put_contents("$dir/pid", hm_process($pid));
    for ($end = microtime(true) + $limit + 5; hm_running("$dir/pid") && microtime(true) < $end;) usleep(100000);
    $stuck = hm_running("$dir/pid");
    $text = (string)@file_get_contents($out);
    @unlink($out);
    if ($stuck) throw new RuntimeException('storcli does not answer and cannot be stopped');
    @unlink("$dir/pid");
    if (!preg_match('/ROC temperature\s*\(Degree Cel[sc]ius\)[\s:=|]*(-?\d+)/i', $text, $m)) {
        $said = trim(preg_replace('/\s+/', ' ', $text));
        throw new RuntimeException($said === '' ? 'storcli gave no answer' : 'storcli gave no temperature: ' . mb_strimwidth($said, 0, 160, '...'));
    }
    if ($m[1] < 5 || $m[1] > 115) throw new RuntimeException("storcli gave $m[1] °C, which cannot be right");
    return (int)$m[1];
}
/** Who writes the file now: '' for the plugin, or the reason it holds back */
function hm_stand_by(array $c, array $s): string {
    $jobs = hm_other_writers($c['OUT_FILE']);
    $age = hm_foreign_age($c['OUT_FILE']);
    if ($age === null || $age > HM_FRESH) return '';
    if ($jobs) return 'the user script ' . implode(' and ', $jobs) . ' writes it';
    // no script on a schedule: a write from before the plugin's first is the last of the old script
    return isset(hm_load(HM_RUN . '/wrote.json')['mtime']) && empty($s['jobs']) ? 'another program writes it' : '';
}

function hm_hba_run(array $c): void {
    $file = HM_RUN . '/hba.json';
    $s = hm_load($file) + ['fails' => 0, 'badwrites' => 0, 'alerts' => []];
    $s['at'] = time();
    if (!hm_array_started()) { $s['state'] = 'waiting'; hm_save($file, json_encode($s)); return; }
    $name = "HBA {$c['CONTROLLER']}";
    $began = microtime(true);
    try {
        $s['temp'] = hm_hba_temp($c, 'run');
        [$s['state'], $s['good'], $s['fails'], $s['why']] = ['ok', time(), 0, ''];
    } catch (Throwable $e) {
        [$s['state'], $s['why']] = ['failed', $e->getMessage()];
        $s['fails']++;
        hm_log(sprintf('%s reading failed, %d in a row, after %.1f s: %s', $name, $s['fails'], microtime(true) - $began, $s['why']));
    }
    $lost = $s['fails'] >= HM_TRIES;

    $s['writer'] = 'off';
    if ($c['OUT_FILE'] !== '') {
        $wait = hm_stand_by($c, $s);
        $s['jobs'] = hm_other_writers($c['OUT_FILE']);
        $s['writer'] = $wait === '' ? 'plugin' : "standby: $wait";
        // the first failures leave the last temperature in place
        if ($wait === '' && ($s['state'] === 'ok' || $lost)) {
            try { hm_write_temp($c['OUT_FILE'], $lost ? HM_FAILSAFE : $s['temp']); $s['badwrites'] = 0; $s['writewhy'] = ''; }
            catch (Throwable $e) { $s['badwrites']++; $s['writewhy'] = $e->getMessage(); }
        } elseif ($wait !== '') { $s['badwrites'] = 0; $s['writewhy'] = ''; }
    } else { $s['badwrites'] = 0; $s['writewhy'] = ''; }

    $fans = $s['writer'] === 'plugin' ? ' The fan file says ' . HM_FAILSAFE . ' °C meanwhile, so the fans that follow it run at full speed.' : '';
    hm_alert($s['alerts'], 'hba-reading', $lost, "$name temperature cannot be read", ucfirst($s['why']) . ".$fans", 'alert', "It reads " . ($s['temp'] ?? '?') . ' °C.');
    hm_alert($s['alerts'], 'hba-file', $s['badwrites'] >= HM_TRIES, 'Fan temperature file cannot be written', ucfirst($s['writewhy'] ?? '') . '. Check the fans that follow it.', 'alert', 'The file is written again.');
    if ($s['state'] === 'ok' && ($max = (int)$c['HBA_LIMIT']) > 0) {
        $hot = $s['temp'] > $max ? true : ($s['temp'] <= $max - 5 ? false : null); // 5 degrees apart, so it does not flap
        hm_alert($s['alerts'], 'hba-temperature', $hot, "$name is hot", "It is at {$s['temp']} °C; the limit is $max °C.", 'warning', "It is at {$s['temp']} °C.");
    } elseif ((int)$c['HBA_LIMIT'] === 0) unset($s['alerts']['hba-temperature']);
    hm_save($file, json_encode($s));
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) return;
$c = hm_cfg();
switch ($argv[1] ?? '') {
    case 'cron':
        if ($c['HBA'] !== 'yes' || !($lock = hm_lock('hba'))) exit;
        sleep((int)(getenv('HM_DELAY') === false ? 10 : getenv('HM_DELAY'))); // behind a script that runs on the minute, to see whether it wrote
        if (($c = hm_cfg())['HBA'] === 'yes') hm_hba_run($c); // read again: it may have been turned off meanwhile
        break;
    case 'check':
        try { echo 'HBA: ' . ($t = hm_hba_temp($c, 'check')) . " °C (limit {$c['HBA_LIMIT']} °C)\n"; }
        catch (Throwable $e) { echo 'HBA: PROBLEM: ' . $e->getMessage() . "\n"; $t = null; }
        if ($c['OUT_FILE'] === '') { echo "Fan file: none set, so nothing is written\n"; break; }
        if ($why = hm_out_problem($c['OUT_FILE'])) { echo "Fan file: PROBLEM: $why\n"; break; }
        clearstatcache();
        echo "Fan file: {$c['OUT_FILE']} " . (is_file($c['OUT_FILE']) ? 'says ' . trim((string)file_get_contents($c['OUT_FILE'])) . ', written ' . (time() - filemtime($c['OUT_FILE'])) . ' s ago' : 'does not exist yet') . "\n";
        $wait = hm_stand_by($c, hm_load(HM_RUN . '/hba.json'));
        echo $wait !== '' ? "Fan file: the plugin holds back, as $wait. It takes over within minutes once that stops\n"
            : 'Fan file: the plugin ' . ($c['HBA'] === 'yes' ? 'writes it' : 'would write it once this part is on') . ($t === null ? '' : ', now as ' . $t * 1000) . "\n";
        break;
    case 'release':
        for ($i = 0; !($lock = hm_lock('hba')) && $i < 90; $i++) usleep(500000); // a run on its way would write after this one
        echo ($m = hm_release()) === '' ? '' : "$m\n";
        break;
    default: fwrite(STDERR, "usage: hba.php cron|check|release\n"); exit(1);
}
