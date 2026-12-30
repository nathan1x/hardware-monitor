<?php // saves the settings page; Unraid checks the csrf token before this runs
require_once __DIR__ . '/lib.php';
$old = hm_cfg();
$c = [];
foreach (hm_read_cfg(__DIR__ . '/default.cfg') as $k => $default) {
    $v = str_replace(["\r", "\n", '"'], '', trim((string)($_POST[$k] ?? $old[$k])));
    if (in_array($k, ['HBA', 'DRIVES', 'UPS'])) $v = $v === 'yes' ? 'yes' : 'no';
    elseif (is_numeric($default)) $v = (string)max(0, min(100000, ctype_digit($v) ? (int)$v : (int)$old[$k]));
    $c[$k] = $v;
}
$no = [];
if ($c['HBA'] === 'yes') {
    if (!str_starts_with($c['STORCLI'], '/')) $no[] = 'enter the full path of storcli64';
    if ($c['OUT_FILE'] !== '' && ($why = hm_out_problem($c['OUT_FILE'])) && hm_array_started()) $no[] = $why;
}
if ($c['UPS_NAME'] !== '' && !preg_match('/^[\w.-]+(@[\w.:-]+)?$/', $c['UPS_NAME'])) $no[] = 'the UPS name is not valid';
if ($no) { http_response_code(400); exit(htmlspecialchars(implode('; ', $no))); }
$text = '';
foreach ($c as $k => $v) $text .= "$k=\"$v\"\n";
try {
    hm_save(HM_CONF . '/' . HM . '.cfg', $text);
    $said = '';
    if ($c['HBA'] !== 'yes' || $c['OUT_FILE'] !== $old['OUT_FILE']) $said = trim((string)shell_exec('/usr/bin/php ' . escapeshellarg(__DIR__ . '/hba.php') . ' release 2>&1'));
    // each part has a line, and so a process, of its own
    $on = ['hba' => $c['HBA'] === 'yes', 'watch' => in_array('yes', [$c['HBA'], $c['DRIVES'], $c['UPS']])];
    $cron = '';
    foreach (array_keys(array_filter($on)) as $part) $cron .= '* * * * * /usr/bin/php ' . __DIR__ . "/$part.php cron > /dev/null 2>&1\n";
    $file = HM_CONF . '/' . HM . '.cron';
    if ($cron === '') @unlink($file); else hm_save($file, "# Generated schedule of Hardware Monitor:\n$cron\n");
    exec(escapeshellarg(HM_UPDATE_CRON) . ' >/dev/null 2>&1');
    foreach (array_keys(array_filter($on)) as $part) exec('/usr/bin/php ' . escapeshellarg(__DIR__ . "/$part.php") . ' cron >/dev/null 2>&1 </dev/null &');
    echo 'Saved.', $said === '' ? '' : ' ' . htmlspecialchars($said);
} catch (Throwable $e) { http_response_code(500); echo htmlspecialchars($e->getMessage()); }
