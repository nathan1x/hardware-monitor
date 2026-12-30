#!/bin/bash
# Installs the .plg the way Unraid's installer does (files that exist are skipped) in a private namespace, then runs every part
# against stand-ins for storcli, NUT, the drives' SMART tables and the system log. No real hardware is touched. Needs root, PHP and unshare.
if [ "$1" != in ]; then exec unshare -mpf --mount-proc bash "$0" in "${PLG:-$(cd "$(dirname "$0")/.." && pwd)/hardware.monitor.plg}"; fi
exec 3<"$2"; mount -t tmpfs t /tmp; cat <&3 >/tmp/hm.plg; exec 3<&-; mkdir -p /boot /mnt /usr/local/emhttp /var/local /var/log
for m in /boot /mnt /usr/local/emhttp /var/local /var/log /run; do mount -t tmpfs t $m; done; [ -L /var/run ] || mount --bind /run /var/run
T=$(mktemp -d); mkdir $T/bin
D=/usr/local/emhttp/plugins/hardware.monitor; C=/boot/config/plugins/hardware.monitor; R=/var/run/hardware.monitor; S=/var/local/emhttp
U=/boot/config/plugins/user.scripts/scripts/Old_Monitor; OUT=/mnt/pool/cc/temp.txt
mkdir -p $S/smart /mnt/pool/cc /mnt/pool/tools $U /var/log/plugins /etc/cron.d /usr/local/emhttp/webGui/scripts; F=0
export HM_CRONTAB=$T/crontab HM_UPDATE_CRON=$T/bin/update_cron HM_SYS=$T/sys HM_DELAY=0 HM_STORCLI_TIMEOUT=2 HM_PATH=$T/bin:/usr/bin:/bin; touch $HM_CRONTAB
ok() { if eval "$2"; then echo "ok   $1"; else echo "FAIL $1"; F=1; fi; }

printf '#!/bin/bash\necho x >>%s/cronruns\n' $T >$T/bin/update_cron
printf '#!/bin/bash\nprintf "%%s|" "$@" >>%s/notes; echo >>%s/notes\n' $T $T >/usr/local/emhttp/webGui/scripts/notify
cat >/mnt/pool/tools/storcli64 <<X
#!/bin/bash
echo "\$PWD \$*" >>$T/calls
case \$(cat $T/hba) in
  hang) sleep 60;; none) echo "Status = Failure"; echo "Description = Controller 0 not found"; exit 1;; empty) ;;
  *) printf 'CLI Version = 007.1\nController = 0\nStatus = Success\nDescription = None\n\nController Properties :\n=====================\n\n--------------------------------------\nCtrl_Prop                       Value \n--------------------------------------\nROC temperature(Degree Celsius) %s    \n--------------------------------------\n' "\$(cat $T/hba)";;
esac
X
cat >$T/bin/upsc <<X
#!/bin/bash
[ "\$1" = -l ] && { echo myups; exit; }
case \$(cat $T/ups) in down) echo "Error: Data stale" >&2; exit 1;; esac
[ "\$1" = myups@127.0.0.1 ] || { echo "Error: Unknown UPS" >&2; exit 1; }
echo "Init SSL without certificate database" >&2; echo "battery.charge: 100"; echo "battery.runtime: \$(cut -d' ' -f2 $T/ups)"; echo "ups.load: 24"; echo "ups.status: \$(cut -d' ' -f1 $T/ups | tr _ ' ')"
X
chmod +x $T/bin/* /mnt/pool/tools/storcli64 /usr/local/emhttp/webGui/scripts/notify
echo 'fsState="Started"' >$S/var.ini
cat >$S/disks.ini <<'X'
["parity"]
name="parity"
device="sdw"
id="MODEL_AAA"
["disk4"]
name="disk4"
device="sdx"
id="MODEL_BBB"
["disk5"]
name="disk5"
device="sdy"
id="MODEL_CCC"
["pool"]
name="pool"
device="nvme0n1"
id="MODEL_DDD"
X
smart() { { printf 'smartctl 7.5\nCopyright\n\n=== START OF READ SMART DATA SECTION ===\nSMART Attributes Data Structure revision number: 16\nVendor Specific SMART Attributes with Thresholds:\nID# ATTRIBUTE_NAME          FLAG     VALUE WORST THRESH TYPE      UPDATED  WHEN_FAILED RAW_VALUE\n  1 Raw_Read_Error_Rate     0x000b   100   100   016    Pre-fail  Always       -       0\n'; printf '199 UDMA_CRC_Error_Count    0x000a   200   200   000    Old_age   Always       -       %s\n' $2; } >$S/smart/$1; }
smart parity 0; smart disk4 500; smart disk5 0; echo "SMART/Health Information (NVMe Log 0x02)" >$S/smart/pool
mkdir -p "$T/sys/class/scsi_device/1:0:7:0/device/block/sdy" $T/sys/block $T/sys/devices/ata5/host5/block/sdz; ln -s $T/sys/devices/ata5/host5/block/sdz $T/sys/block/sdz
L=/var/log/syslog; log() { echo "$(date -d "${2:-now}" '+%b %e %H:%M:%S') tower $1" >>$L; }
echo 42 >$T/hba; echo "OL 1800" >$T/ups; touch $T/notes $L
notes() { sleep .3; cat $T/notes; : >$T/notes; }
hba() { php $D/hba.php cron; }; watch() { php $D/watch.php cron; }
get() { cat $OUT 2>/dev/null; }; age() { touch -d "-$1 seconds" $OUT; }
save() { php -r '$_POST = []; parse_str($argv[1], $_POST); register_shutdown_function(fn() => print("|" . (http_response_code() ?: 200))); chdir("/"); require "'$D'/save.php";' "$1"; for i in {1..40}; do pgrep -f "$D/.*cron" >/dev/null || break; sleep .1; done; }

cat >$T/inst.php <<'P'
<?php $x = simplexml_load_file($argv[1], null, LIBXML_NOCDATA);
foreach ($x->FILE as $f) { $a = $f->attributes(); if ((string)($a->Method ?: 'install') !== $argv[2]) continue; $n = (string)$a->Name;
  if ($n) { if (!file_exists(dirname($n))) mkdir(dirname($n), 0770, true); if (!file_exists($n)) file_put_contents($n, trim($f->INLINE) . PHP_EOL); chmod($n, octdec($a->Mode)); }
  elseif ($a->Run) { file_put_contents('/tmp/i.sh', str_replace('/usr/local/sbin/update_cron', getenv('HM_UPDATE_CRON'), $f->INLINE)); passthru("$a->Run /tmp/i.sh", $rc); if ($rc) { echo "run failed $rc\n"; exit(1); } } }
P
echo "== install"
mkdir -p $D; echo '<?php echo "old";' >$D/hba.php
php $T/inst.php /tmp/hm.plg install >/dev/null; ok "installs over older code" "! grep -q old\\\" $D/hba.php && [ -x $D/event/disks_mounted ]"
ln -s /tmp/hm.plg /var/log/plugins/hardware.monitor.plg
hba; watch; ok "everything is off at first: no file, no schedule, no storcli call" "[ ! -e $OUT ] && [ ! -e $C/hardware.monitor.cron ] && [ ! -e $T/calls ]"
page() { php -d display_errors=1 -d error_reporting=-1 -r '$t = file_get_contents("'$D/$1'"); eval("?>" . substr($t, strpos($t, "\n---\n") + 5)); echo $mytiles["hardware.monitor"]["column1"] ?? "";' 2>&1; }
printf '#!/bin/bash\nT=$(/mnt/pool/tools/storcli64 /c0 show temperature)\necho $T >%s\n' $OUT >$U/script
ok "the settings page fills in the old script's paths" "page HardwareMonitor.page | grep -q \"name='STORCLI' value='/mnt/pool/tools/storcli64'\" && page HardwareMonitor.page | grep -q \"value='$OUT'\""
ok "the pages give no PHP errors" "! page HardwareMonitor.page | grep -E 'Warning|Notice|Fatal|Deprecated' && page HardwareMonitorTile.page | grep -q 'No part is turned on'"

echo "== settings"
ok "a relative storcli path is refused" "save 'HBA=yes&STORCLI=storcli' | grep -q '|400'"
echo "important text that is no temperature" >/mnt/pool/cc/notes.txt
ok "a file that holds something else is refused" "save 'HBA=yes&STORCLI=/mnt/pool/tools/storcli64&OUT_FILE=/mnt/pool/cc/notes.txt' | grep -q '|400'"
ok "a missing folder is refused and not made" "save 'HBA=yes&STORCLI=/mnt/pool/tools/storcli64&OUT_FILE=/mnt/nopool/x.txt' | grep -q '|400' && [ ! -e /mnt/nopool ]"
ok "a path outside /mnt is refused" "save 'HBA=yes&STORCLI=/mnt/pool/tools/storcli64&OUT_FILE=/etc/passwd2' | grep -q '|400'"
echo "* * * * * /usr/local/emhttp/plugins/user.scripts/startCustom.php $U/script > /dev/null 2>&1" >$HM_CRONTAB
echo 41000 >$OUT; ino=$(stat -c %i $OUT)
ok "good settings are saved, each part gets its own cron line" "save 'HBA=yes&STORCLI=/mnt/pool/tools/storcli64&OUT_FILE=$OUT&HBA_LIMIT=65' | grep -q 'Saved.|200' && [ \$(grep -c '^\* \* \* \* \* .*cron' $C/hardware.monitor.cron) = 2 ] && [ -e $T/cronruns ]"

echo "== taking over from the old script"
hba; ok "while the old script writes, the plugin leaves the file alone" "[ \$(get) = 41000 ] && grep -q 'standby: the user script Old_Monitor' $R/hba.json"
ok "and Check now says so, writing nothing" "php $D/hba.php check | grep -q 'holds back' && [ \$(get) = 41000 ]"
age 200; hba; ok "the old script is on the schedule but has stopped: the plugin writes" "[ \$(get) = 42000 ]"
sleep 1.1; echo 40000 >$OUT; hba; ok "it writes again: the plugin holds back again" "[ \$(get) = 40000 ]"
: >$HM_CRONTAB; hba; ok "the old script is turned off: the plugin takes over at its next run" "[ \$(get) = 42000 ] && [ \$(stat -c %i $OUT) = $ino ]"
echo 44 >$T/hba; hba; ok "and goes on every minute, in millidegrees, in the same file" "[ \$(get) = 44000 ] && [ \$(stat -c %i $OUT) = $ino ]"
sleep 1.1; echo 39000 >$OUT; hba; ok "an unknown program writes it too: the plugin holds back" "[ \$(get) = 39000 ]"
age 200; hba; ok "and comes back once that one is quiet" "[ \$(get) = 44000 ]"; notes >/dev/null

echo "== failures"
echo none >$T/hba; hba; hba; ok "two failed readings keep the last temperature and stay quiet" "[ \$(get) = 44000 ] && [ -z \"\$(notes)\" ]"
hba; n=$(notes); ok "the third writes 100 °C and sends one alert" "[ \$(get) = 100000 ] && [ \$(echo \"\$n\" | grep -c 'cannot be read.*|alert|') = 1 ] && echo \"\$n\" | grep -q 'not found'"
hba; ok "no second alert" "[ \$(get) = 100000 ] && [ -z \"\$(notes)\" ]"
echo 45 >$T/hba; hba; ok "a good reading puts it right, with one notice" "[ \$(get) = 45000 ] && notes | grep -q 'Solved.*|normal|'"
for v in empty 0 255; do echo 45 >$T/hba; hba; echo $v >$T/hba; hba; ok "reading '$v' counts as a failure" "[ \$(get) = 45000 ] && grep -q '\"state\":\"failed\"' $R/hba.json"; done
notes >/dev/null; echo 45 >$T/hba; hba; echo hang >$T/hba; s=$SECONDS; hba; ok "a storcli that hangs is stopped" "[ $((SECONDS-s)) -lt 6 ] && ! pgrep -f tools/storcli64 && grep -q failed $R/hba.json"
bash -c 'exec -a storcli64 sleep 50' & sleep .2; echo "$! $(sed 's/.*) //' /proc/$!/stat | cut -d' ' -f20)" >$R/storcli-run/pid; n=$(wc -l <$T/calls); echo 45 >$T/hba; hba; hba; hba
ok "one that cannot be stopped is not started again, and the fail-safe is written" "[ \$(wc -l <$T/calls) = $n ] && [ \$(get) = 100000 ]"; kill %1; wait 2>/dev/null; hba; notes >/dev/null
ok "storcli runs in the plugin's own folder" "[ -z \"\$(grep -v '^$R/storcli' $T/calls)\" ] || { grep -v '^/run/hardware.monitor/storcli' $T/calls | grep . ; [ \$? = 1 ]; }"
sed -i 's/Started/Stopped/' $S/var.ini; rm $OUT; echo none >$T/hba; for i in 1 2 3 4; do hba; done; ok "nothing is written or sent while the array is stopped" "[ ! -e $OUT ] && [ -z \"\$(notes)\" ]"; sed -i 's/Stopped/Started/' $S/var.ini
echo 45 >$T/hba; hba; ok "after the start it writes again" "[ \$(get) = 45000 ]"
echo '{broken' >$R/hba.json; hba; ok "a damaged state file does not stop it" "[ \$(get) = 45000 ]"
echo "my notes, not a temperature at all, honestly" >$OUT; for i in 1 2 3; do age 300; hba; done; ok "a file that turned into something else is not overwritten, and reported" "grep -q notes $OUT && notes | grep -q 'cannot be written.*|alert|'"; echo 1000 >$OUT; age 300; hba; notes >/dev/null

printf '#!/usr/bin/perl\n$0 = "x"; select(undef, undef, undef, 1); exec @ARGV;\n' >$T/bin/setsid; chmod +x $T/bin/setsid
echo 47 >$T/hba; age 300; hba; ok "a storcli that is still starting is waited for, not taken for one that hangs" "[ \$(get) = 47000 ] && grep -q '\"state\":\"ok\"' $R/hba.json"; rm $T/bin/setsid

echo "== temperature limit"
echo 65 >$T/hba; hba; ok "at the limit: quiet" "[ -z \"\$(notes)\" ]"; echo 66 >$T/hba; hba; ok "above it: one warning" "[ \$(notes | grep -c 'is hot.*|warning|') = 1 ]"
hba; echo 62 >$T/hba; hba; ok "no more while it is hot or just below" "[ -z \"\$(notes)\" ]"; echo 60 >$T/hba; hba; ok "5 below: one notice" "[ \$(notes | grep -c 'Solved.*|normal|') = 1 ]"

echo "== the other part steps in"
watch; notes >/dev/null; old=$(($(date +%s)-400)); sed -i -E "s/\"at\":[0-9]+/\"at\":$old/" $R/hba.json; sed -i -E "s/\"first\":[0-9]+/\"first\":$old/" $R/watch.json; touch -d "-400 seconds" $C/hardware.monitor.cfg; age 400
watch; ok "readings have stopped: the watcher writes 100 °C and sends an alert" "[ \$(get) = 100000 ] && notes | grep -q 'have stopped.*|alert|'"
hba; watch; ok "they are back: temperature and notice" "[ \$(get) = 60000 ] && notes | grep -q 'Solved: HBA'"

echo "== drives"
save "HBA=yes&STORCLI=/mnt/pool/tools/storcli64&OUT_FILE=$OUT&DRIVES=yes&CRC_LIMIT=10&TIMEOUT_LIMIT=1&UPS=yes&UPS_ERRORS=5&UPS_RUNTIME=10" >/dev/null; watch
ok "old cable errors are the starting point, not news" "[ -z \"\$(notes)\" ]"
smart disk4 503; watch; ok "3 new ones: counted, quiet" "[ -z \"\$(notes)\" ] && grep -q '\"crc\":3' $R/watch.json"
smart disk4 511; watch; watch; ok "11 in 24 hours: one warning" "[ \$(notes | grep -c 'Cable errors on Disk 4 (sdx).*11 new.*|warning|') = 1 ]"
log 'kernel: sd 1:0:7:0: attempting task abort!scmd(0x00000000), outstanding for 15000 ms & timeout 15000 ms'; log 'kernel: sd 1:0:7:0: [sdy] tag#1 CDB: ATA command pass through(16)'; log 'kernel: sd 1:0:7:0: attempting device reset! scmd(0x0)'; log 'kernel: sd 1:0:7:0: Power-on or device reset occurred'
watch; ok "a stalled drive: found by its SCSI address, its lines count as one" "[ \$(notes | grep -c 'Disk 5 (sdy) stopped answering.*timed out 1 time in') = 1 ]"
log 'kernel: ata5.00: exception Emask 0x0 SAct 0x0 SErr 0x0 action 0x6 frozen'; log 'kernel: nvme nvme0: I/O tag 12 (100c) opcode 0x2 (I/O Cmd) QID 4 timeout, aborting req_op:READ(0) size:4096'; watch; n=$(notes)
ok "SATA and NVMe stalls too" "echo \"\$n\" | grep -q 'Sdz stopped' && echo \"\$n\" | grep -q 'Pool (nvme0n1) stopped'"
log 'kernel: sd 1:0:7:0: [sdy] Attached SCSI disk'; log 'sshd[1]: timeout for sd 1:0:7:0: attempting task abort'; watch; ok "other lines do not count" "[ -z \"\$(notes)\" ]"

printf '{"crc":[],"tmo":"x","usb":[],"days":[],"alerts":[],"crcev":[],"first":1}' >$T/bad; cp $R/watch.json $T/good; cp $T/bad $R/watch.json; watch; watch; ok "a fault in this part is reported once, and does not stop the HBA part" "[ \$(notes | grep -c 'has a fault') = 1 ] && hba && [ \$(get) = 60000 ]"; cp $T/good $R/watch.json; notes >/dev/null

echo "== slow wake-ups"
cp $L $T/log; cp $R/watch.json $T/good; cp $C/history.json $T/hist; cdb() { log "kernel: sd 1:0:7:0: [sdy] tag#2436 CDB: $1" "$2"; }; E3='opcode=0x85 85 06 20 00 00 00 00 00 00 00 00 00 00 40 e3 00'; AB='kernel: sd 1:0:7:0: attempting task abort!scmd(0x000000005e806818), outstanding for 15111 ms & timeout 15000 ms'
php -r '$f = $argv[1]; $s = json_decode(file_get_contents($f), true); $s["tmo"] = $s["alerts"] = $s["crcev"] = []; file_put_contents($f, json_encode($s));' $R/watch.json; : >$T/notes
log 'emhttpd: spinning up /dev/sdy' '-5 hours'; log "$AB" '-5 hours'; cdb "$E3" '-5 hours'; log 'kernel: sd 1:0:7:0: task abort: SUCCESS scmd(0x000000005e806818)' '-5 hours'; watch; watch
ok "one slow wake-up: counted, but no notification and nothing on the tile" "[ -z \"\$(notes)\" ] && grep -q '\"wake\":1' $R/watch.json && php $D/tile.php | grep -q ' 0 timeouts' && php $D/watch.php check | grep -q 'Disk 5: 1 slow wake-ups'"
log "$AB" '-4 hours'; cdb "$E3" '-4 hours'; watch; ok "a second one in 24 hours: one warning" "[ \$(notes | grep -c 'Disk 5 (sdy) is often slow to wake up.*|warning|') = 1 ]"
log "$AB" '-3 hours'; cdb 'opcode=0x88 88 00 00 00 00 00 12 34 56 78 00 00 00 08 00 00' '-3 hours'; watch; ok "a read that stalls still warns at the first time" "[ \$(notes | grep -c 'Disk 5 (sdy) stopped answering.*1 time in') = 1 ]"
reset() { php -r '$f = $argv[1]; $s = json_decode(file_get_contents($f), true); $s["tmo"] = $s["alerts"] = $s["wake"] = $s["crcev"] = []; file_put_contents($f, json_encode($s));' $R/watch.json; }; reset
log "$AB" '-2 hours'; cdb 'opcode=0x85 85 08 0e 00 d0 00 01 00 00 00 4f 00 c2 00 b0 00' '-2 hours'; watch; ok "so does a SMART read" "notes | grep -q 'stopped answering'"; reset
log "$AB" '-100 minutes'; cdb "$E3" '-100 minutes'; log 'kernel: sd 1:0:7:0: attempting device reset! scmd(0x000000005e806818)' '-100 minutes'; cdb "$E3" '-100 minutes'; watch; ok "and a wake-up that needs a reset" "notes | grep -q 'stopped answering'"; reset
log "$AB" '-80 minutes'; watch; ok "and one whose command the log does not name" "notes | grep -q 'stopped answering'"; reset
log "$AB"; watch; a=$(notes); cdb "$E3"; watch; ok "a command named only after a run has started is still seen as a wake-up" "[ -z \"\$a\$(notes)\" ] && ! grep -q '\"open\":{' $R/watch.json"
cat $T/log >$L; cp $T/good $R/watch.json; cp $T/hist $C/history.json; watch; notes >/dev/null

echo "== UPS"
for i in 1 2 3 4; do log "usbhid-ups[123]: nut_libusb_get_report: Input/Output Error"; done; watch; ok "4 USB errors: quiet" "[ -z \"\$(notes)\" ]"
mv $L $L.1; echo "$(date '+%b %e %H:%M:%S') tower usbhid-ups[123]: nut_libusb_get_report: Input/Output Error" >>$L.1; log "usbhid-ups[123]: nut_libusb_get_report: Input/Output Error"
watch; ok "the log is rotated: none is lost or counted twice (6)" "notes | grep -q 'many errors.*|6 USB errors'"
printf '%s tower usbhid-ups[1]: nut_libusb_get_report: Input/Out' "$(date '+%b %e %H:%M:%S')" >>$L; watch; echo 'put Error' >>$L; watch; ok "a half-written line waits for its end" "grep -q '\"ups\":7' $R/watch.json"
log "usbhid-ups[1]: nut_libusb_get_report: Input/Output Error" "-30 hours"; watch; ok "a line from yesterday is not in the 24 hours" "php -r '\$s = json_decode(file_get_contents(\"$R/watch.json\"), true); exit(array_sum(array_column(\$s[\"usb\"], 1)) === 7 ? 0 : 1);'"
echo down >$T/ups; for i in 1 2 3 4; do watch; done; ok "4 minutes of silence: quiet" "[ -z \"\$(notes)\" ]"; watch; watch; ok "the fifth: one alert" "[ \$(notes | grep -c 'not reporting.*Data stale.*|alert|') = 1 ]"
echo "OL 480" >$T/ups; watch; ok "it is back: one notice" "[ \$(notes | grep -c 'Solved: UPS') = 1 ]"; for i in 1 2 3 4; do watch; done; ok "8 minutes of runtime on mains: one warning" "[ \$(notes | grep -c 'would not last long') = 1 ]"
echo "OB_DISCHRG 300" >$T/ups; for i in 1 2 3 4 5 6; do watch; done; ok "on battery nothing is added to NUT's own messages" "[ -z \"\$(notes)\" ]"
echo "OL_RB 1800" >$T/ups; watch; n=$(notes); ok "the battery flag warns, the runtime is fine again" "echo \"\$n\" | grep -q 'asks for a new battery' && echo \"\$n\" | grep -q 'Solved.*last long'"
echo "OL 1800" >$T/ups; watch; notes >/dev/null

echo "== reboot"
cp -a $C $T/conf; m=$(stat -c %Y $C/history.json); sleep 1.1; watch; watch; ok "quiet minutes write nothing to the boot drive" "[ $m = \$(stat -c %Y $C/history.json) ]"
rm -rf $R; watch; ok "the state in RAM is gone: nothing is announced or counted again" "[ -z \"\$(notes)\" ] && grep -q '\"crc\":11' $R/watch.json && ! grep -q '\"timeout\":[4-9]' $R/watch.json"
age 100; rm $R/hba.json; hba; ok "the first run after a boot writes at once" "[ \$(get) = 60000 ]"

echo "== pages"
h=$(php -d display_errors=1 -d error_reporting=-1 $D/tile.php 2>&1); ok "the tile shows the readings, without errors" "echo \"\$h\" | grep -q '60 °C' && echo \"\$h\" | grep -q 'On mains, 30 min' && ! echo \"\$h\" | grep -E 'Warning|Deprecated|Fatal'"
sed -i -E "s/\"at\":[0-9]+/\"at\":$old/" $R/hba.json; ok "a reading that has gone old is not shown as current" "php $D/tile.php | grep -q 'No reading for' && ! php $D/tile.php | grep -q '60 °C'"; hba
n=$(php $D/hba.php check; php $D/watch.php check); echo "$n" | sed 's/^/     /'; ok "Check now covers all parts" "[ \$(echo \"\$n\" | grep -c 'HBA: 60\|Disk 4 (sdx): 511\|UPS: OL') = 3 ]"
ok "no drive serial in the messages or the tile" "! echo \"\$n\$h\" | grep -q MODEL_"

echo "== turning it off, and removal"
save "HBA=no" >$T/o; ok "HBA part off: the file gets 100 °C, and Save says so" "[ \$(get) = 100000 ] && grep -q 'full speed' $T/o"
save "HBA=yes" >/dev/null; hba; echo "* * * * * x $U/script" >$HM_CRONTAB; sleep 1.1; echo 43000 >$OUT; save "HBA=no" >/dev/null; ok "with the old script back on, its file is left alone" "[ \$(get) = 43000 ]"
: >$HM_CRONTAB; save "HBA=yes" >/dev/null; age 300; hba; ok "on again" "[ \$(get) = 60000 ]"
php $T/inst.php /tmp/hm.plg install >/dev/null; ok "an update keeps settings and schedule" "grep -q 'HBA=\"yes\"' $C/hardware.monitor.cfg && [ -e $C/hardware.monitor.cron ]"; hba; ok "and goes on writing" "[ \$(get) = 60000 ]"
php $T/inst.php /tmp/hm.plg remove >$T/o; ok "removal: fail-safe written, code, schedule and state gone, settings kept" "[ \$(get) = 100000 ] && grep -q 'full speed' $T/o && [ ! -e $D ] && [ ! -e $R ] && [ ! -e $C/hardware.monitor.cron ] && [ -e $C/hardware.monitor.cfg ]"
[ $F = 0 ] && echo "ALL OK"; exit $F
