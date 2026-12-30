#!/bin/bash
# usage: build.sh VERSION [FILE]. Writes hardware.monitor.plg, or FILE, which holds every file itself
cd "$(dirname "$0")" || exit 1
V=${1:-$(date +%Y.%m.%d)}; OUT=${2:-hardware.monitor.plg}; D=/usr/local/emhttp/plugins/hardware.monitor
{
cat <<X
<?xml version='1.0' standalone='yes'?>
<PLUGIN name="hardware.monitor" author="nathan1x" version="$V" launch="Settings/HardwareMonitor" icon="heartbeat" pluginURL="https://raw.githubusercontent.com/nathan1x/hardware-monitor/main/hardware.monitor.plg" min="6.12.0">
<CHANGES>
###$V
- A drive that is slow to wake up once is only logged. Twice in 24 hours still warns, with a limit of its own.
- Any other time a drive stops answering warns as before.

###2026.12.30b
- Fixed: a reading could be taken for a hanging storcli right after it started. Three of those in a row set the fans to full speed for no reason.
- Every failed reading is in the system log, with how long it took.
- The first count of UPS errors covers the whole last 24 hours.
- Clearer notifications.

###2026.12.30a
- First version: HBA temperature with a fan control file, drive cable errors and timeouts, UPS connection and battery.
</CHANGES>
X
# Unraid's installer never overwrites a file that exists, so an update has to take the old ones away first
cat <<X
<FILE Run="/bin/bash">
<INLINE><![CDATA[
rm -rf $D
]]></INLINE>
</FILE>
X
for f in default.cfg lib.php hba.php watch.php view.php tile.php check.php save.php HardwareMonitor.page HardwareMonitorTile.page disks_mounted; do
    m=0644; n=$f; [ $f != disks_mounted ] || { m=0755; n=event/$f; }
    grep -q ']]>' "src/$f" && { echo "$f holds ]]>" >&2; exit 1; }
    printf '<FILE Name="%s/%s" Mode="%s">\n<INLINE><![CDATA[' "$D" "$n" "$m"; sed "s/@VERSION@/$V/" "src/$f"; printf ']]></INLINE>\n</FILE>\n'
done
cat <<X
<FILE Run="/bin/bash">
<INLINE><![CDATA[
mkdir -p /boot/config/plugins/hardware.monitor
chmod 755 $D/event $D/event/disks_mounted
# The schedule counts only once Unraid has registered the plugin, which it does after this
if [ -e /boot/config/plugins/hardware.monitor/hardware.monitor.cron ]; then
    setsid bash -c 'for i in {1..60}; do [ -e /var/log/plugins/hardware.monitor.plg ] && break; sleep 1; done; /usr/local/sbin/update_cron' >/dev/null 2>&1 </dev/null &
fi
echo "Hardware Monitor is installed. Every part is off until you turn it on in Settings, User Utilities, Hardware Monitor."
]]></INLINE>
</FILE>
<FILE Run="/bin/bash" Method="remove">
<INLINE><![CDATA[
rm -f /boot/config/plugins/hardware.monitor/hardware.monitor.cron
/usr/local/sbin/update_cron
/usr/bin/php $D/hba.php release
rm -rf $D /var/run/hardware.monitor
echo "Hardware Monitor is removed. Its settings stay in /boot/config/plugins/hardware.monitor."
]]></INLINE>
</FILE>
</PLUGIN>
X
} > "$OUT"
