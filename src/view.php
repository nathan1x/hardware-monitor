<?php
// What the Dashboard tile and the settings page show, from the parts' state
require_once __DIR__ . '/lib.php';

/** Rows of [icon, label, text, colour class] and the list of open problems */
function hm_rows(): array {
    $c = hm_cfg();
    $h = hm_load(HM_RUN . '/hba.json');
    $w = hm_load(HM_RUN . '/watch.json');
    $now = time();
    $late = fn($s) => isset($s['at']) && $now - $s['at'] > 240;
    $sum = fn($ev) => array_sum(array_column($ev, 1));
    $rows = [];
    if ($c['HBA'] === 'yes') {
        if (!$h) $r = ['Waiting for the first reading', ''];
        elseif ($late($h)) $r = ['No reading for ' . intdiv($now - $h['at'], 60) . ' min', 'red-text'];
        elseif ($h['state'] === 'waiting') $r = ['Waiting for the array to start', ''];
        elseif ($h['state'] === 'failed') $r = ['Cannot be read: ' . $h['why'], 'red-text'];
        else $r = ["{$h['temp']} °C", isset($h['alerts']['hba-temperature']) ? 'orange-text' : 'green-text'];
        $rows[] = ['thermometer-half', 'HBA', ...$r];
        if ($c['OUT_FILE'] !== '' && $h && $h['state'] !== 'waiting') {
            $wr = $h['writer'] ?? '';
            $rows[] = ['refresh', 'Fan file', ...(($h['writewhy'] ?? '') !== '' ? ['Not written: ' . $h['writewhy'], 'red-text']
                : ($wr === 'plugin' ? [$h['fails'] >= HM_TRIES ? 'Fail-safe, ' . HM_FAILSAFE . ' °C' : 'Written by this plugin', $h['fails'] >= HM_TRIES ? 'red-text' : 'green-text']
                : ['Not written: ' . substr($wr, 9), 'orange-text']))];
        }
    }
    if ($c['DRIVES'] === 'yes') {
        $crc = array_sum(array_map($sum, $w['crcev'] ?? [])); $tmo = array_sum(array_map($sum, $w['tmo'] ?? []));
        $rows[] = ['hdd-o', 'Drives, 24 h', ...(!$w ? ['Waiting for the first reading', ''] : ($late($w) ? ['Not checked for ' . intdiv($now - $w['at'], 60) . ' min', 'red-text']
            : ["$crc new cable errors, $tmo timeouts", $crc || $tmo ? 'orange-text' : 'green-text']))];
    }
    if ($c['UPS'] === 'yes') {
        $u = $w['ups'] ?? []; $n = $sum($w['usb'] ?? []);
        $on = in_array('OL', explode(' ', $u['ups.status'] ?? ''));
        $rows[] = ['plug', 'UPS', ...(!$w ? ['Waiting for the first reading', ''] : ($late($w) ? ['Not checked for ' . intdiv($now - $w['at'], 60) . ' min', 'red-text']
            : ($u ? [($on ? 'On mains' : 'On battery or not on mains (' . $u['ups.status'] . ')') . (isset($u['battery.runtime']) ? ', ' . round($u['battery.runtime'] / 60) . ' min of runtime' : ''), $on ? 'green-text' : 'orange-text']
            : ['Not reporting: ' . $w['upswhy'], 'red-text'])))];
        if ($w) $rows[] = ['usb', 'UPS connection, 24 h', "$n USB errors", isset($w['alerts']['ups-usb']) ? 'orange-text' : ($n ? '' : 'green-text')];
    }
    return [$rows, [...array_values($h['alerts'] ?? []), ...array_values($w['alerts'] ?? [])]];
}
function hm_html(): string {
    [$rows, $alerts] = hm_rows();
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
    if (!$rows) return '<div>No part is turned on yet. <a href="/Settings/HardwareMonitor">Set it up</a></div>';
    $o = '';
    foreach ($rows as [$icon, $label, $text, $class]) $o .= "<div class='hm-row' style='display:flex;white-space:normal'><span style='flex:0 0 13em'><i class='fa fa-fw fa-$icon'></i> {$e($label)}</span><span class='$class' style='flex:1;min-width:0;overflow-wrap:anywhere'>{$e($text)}</span></div>";
    foreach ($alerts as $a) $o .= "<div class='hm-row orange-text' style='white-space:normal'><i class='fa fa-fw fa-warning'></i> {$e($a['what'])}, since {$e(date('M j H:i', $a['since']))}</div>";
    return $o;
}
/** The last days on which something was counted */
function hm_history(): string {
    $days = array_slice(array_reverse(hm_load(HM_RUN . '/watch.json')['days'] ?? [], true), 0, 14, true);
    $o = "<table class='hm-days'><thead><tr><td>Day</td><td>New cable errors</td><td>Drive timeouts</td><td>Slow wake-ups</td><td>UPS USB errors</td></tr></thead><tbody>";
    foreach ($days as $d => $n) $o .= '<tr><td>' . htmlspecialchars($d) . '</td><td>' . (int)($n['crc'] ?? 0) . '</td><td>' . (int)($n['timeout'] ?? 0) . '</td><td>' . (int)($n['wake'] ?? 0) . '</td><td>' . (int)($n['ups'] ?? 0) . '</td></tr>';
    return $days ? "$o</tbody></table>" : '';
}
