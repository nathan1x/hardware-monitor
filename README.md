# Hardware Monitor for Unraid

An Unraid plugin that watches three things Unraid does not show well: the temperature of a Broadcom/LSI HBA, drives with bad cables or stalls, and the connection to your UPS. You get one Unraid notification when something goes over its limit and one when it is back to normal. The current readings are on a Dashboard tile.

It can also pass the HBA's temperature on to a fan controller such as [CoolerControl](https://gitlab.com/coolercontrol/coolercontrol), through a small file.

> **Status:** new. Readings and the fan file's takeover from an older script work on a real server with Unraid 7.4, an LSI 9305-16i and a CyberPower UPS. Failures, such as a lost reading or a silent UPS, have only been tested against stand-ins.

## Install

In Unraid, open **Plugins > Install Plugin** and paste:

```
https://raw.githubusercontent.com/nathan1x/hardware-monitor/main/hardware.monitor.plg
```

Then open **Settings > User Utilities > Hardware Monitor**. Every part is off until you turn it on and save. **Check now** reads everything once and shows the result; it writes and sends nothing.

Needs Unraid 6.12 or newer. The HBA part needs Broadcom's `storcli64`, which you have to download yourself. The UPS part needs the NUT plugin.

## What it watches

| Part | Source | Warns when |
| --- | --- | --- |
| HBA | `storcli64 /cN show temperature`, every minute | It is above the limit (65 °C), or cannot be read three times in a row |
| Drives: cable errors | SMART attribute 199, from the copy Unraid already keeps | One drive gets 10 new CRC errors in 24 hours |
| Drives: timeouts | The system log | One drive stops answering |
| Drives: slow wake-ups | The system log | One drive takes too long to spin up twice in 24 hours; a single time is only logged |
| UPS: connection | The system log | NUT's USB driver logs 50 errors in 24 hours |
| UPS: state | `upsc`, every minute | NUT gets no data for 5 minutes, the UPS asks for a new battery, or a full battery would last less than 10 minutes |

All limits can be changed, and 0 turns a warning off. Some CyberPower models log thousands of USB errors a day with NUT while they work normally ([NUT issue 2854](https://github.com/networkupstools/nut/issues/2854)): set that limit well above your usual count. Old CRC errors are the starting point: only new ones count. No drive is ever spoken to, so none is woken up.

Unraid also has its own warning for each rise of a drive's CRC count. This plugin's warning is for a count that keeps rising.

## The temperature file for fans

Set **Temperature file for fan control** to the file your fan controller reads. The plugin writes the temperature there every minute, in thousandths of a degree (`42000` for 42 °C).

Fans that follow a file have a weak spot: a file that is no longer updated looks like a steady temperature. So:

- **A reading fails.** The last temperature stays for two failed readings. From the third on the file says `100000` (100 °C), so the fans run at the top of their curve until a reading works again. You get an alert.
- **The HBA part itself stops.** The other part, which is a separate process, notices after five minutes, writes the same value and sends an alert.
- **You turn the HBA part off, or remove the plugin.** The file gets `100000` too, unless another program writes it.
- **Both parts stop**, for example because cron does not run. Then nothing updates the file. The plugin cannot help there.

The file is never written while the array is stopped, no folder is ever made, and a file that holds anything other than a number is left alone.

### Replacing a script that writes the file

You can set the plugin up while your old script still runs. It holds back as long as the script writes the file, and the Dashboard tile says so. Turn the script's schedule off in User Scripts, and the plugin takes over at its next run, within about a minute. Turn the schedule back on, and the plugin holds back again. If another kind of program was writing the file, the plugin takes over after three quiet minutes.

## Updates and removal

Updates come from this repository through Unraid's **Check for Updates**. Settings are in `/boot/config/plugins/hardware.monitor` and stay after a removal.

## How it is built

- `src/`: `hba.php` and `watch.php` are the two parts, each with its own cron line, process and state. `lib.php` is what they share. The rest is the settings page and the tile.
- `build.sh VERSION` puts everything into `hardware.monitor.plg`.
- `tests/run.sh` installs that file in a private namespace the way Unraid does, and runs all parts against stand-ins. It needs root, PHP and `unshare`, and takes about 30 seconds.

State that changes every minute stays in RAM. The boot drive is written once a day, and when a drive's count, a timeout or an alert changes.

## License

[MIT](LICENSE)
