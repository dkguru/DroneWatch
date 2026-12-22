# Drone Watch

A Raspberry Pi monitor for drones flying over a private property. It listens for
the Remote ID broadcasts that drones are required to send, shows every drone in
range on a live web dashboard, and keeps a timestamped log that can be handed to
the police or the FAA.

| File | What it is |
|---|---|
| `drone_watch.py` | The scanner. It receives and decodes Remote ID, tracks drones, and writes the log and the live status. |
| `dashboard/index.php` | The web dashboard. It shows a live map, contact list, history, CSV export, configuration viewer and email-report buttons. It never changes the log. |
| `drone_watch.conf.example` | Settings template: home location, radius and email alerts. Installed as `/etc/drone_watch.conf`. |
| `systemd/drone-watch.service` | Service file that starts the scanner at boot. |
| `README.md` | This document. |
| `server/` | Optional shared server: a registration page that hands out API keys and an upload API that stores flight paths from every station. See section 7.6. |
| `site/` | The website at https://dronewatch.angelo.net/ (static HTML and CSS, no scripts), its nginx snippet, and `build_docs.py`, which makes the documentation pages from the README files. |
| `windows/` | Start scripts and an autostart installer for running on Windows (Bluetooth only). See section 10. |
| `.gitattributes` | Keeps Windows line endings in the `windows/` scripts. |
| `LICENSE` | CC BY-ND 4.0 license. |

Repository: https://github.com/dkguru/DroneWatch
Documentation on the web: https://dronewatch.angelo.net/docs/
Discord: https://discord.gg/9aCRePjVne
Version: **1.3.1**, last updated 2026-12-22.
Authors: Kianna Angelo and Jesper Angelo, kj@angelo.net. Idea by Kianna Angelo.
Copyright notice: https://dkguru.wordpress.com/copyright/
License: [CC BY-ND 4.0](https://creativecommons.org/licenses/by-nd/4.0/). See section 11.

**Want to help test?** Join the [Drone Watch Discord server](https://discord.gg/9aCRePjVne).
Beta testers are welcome, and it is also the place for questions, ideas and
bug reports.

**New in 1.3.1:** this documentation can be read on the website, at
<https://dronewatch.angelo.net/docs/>, and Drone Watch has a Discord server.
The scanner, dashboard and shared server work as in 1.3.0.

**New in 1.3.0:** `--share-history` uploads your whole log to the shared
server in one go, the shared server has a public map of every shared flight
(<https://dronewatch.angelo.net/dronewatch/map.php>), and the server no longer
stalls when several stations upload at the same time.

---

## 1. Background

Drones flying low over a house are a growing nuisance and a privacy concern.
When you see one from the yard, it is usually hard to tell:

- whether it is the same drone that came last week
- how high and how close it actually came
- where the pilot was standing
- what you would need to show the police to get anything done

Since 16 March 2024, the FAA has required most drones flown in the United
States to broadcast **Remote ID**. Remote ID works like a digital license plate.
Every few hundred milliseconds the drone sends an unencrypted radio message
containing:

- its serial number (or a session ID)
- its position, altitude, speed and heading
- its status (on the ground, airborne, emergency)
- the position of the pilot's controller, or the takeoff point

Anyone with a suitable receiver can pick these messages up. The broadcast was
designed to be received by the public. Phone apps such as *Drone Scanner* and
*OpenDroneID* show the same data.

This project turns a Raspberry Pi into a permanent, unattended receiver for
those broadcasts.

## 2. Purpose

The goal is to **monitor and document drones that fly over my house**:

1. **Know when it happens.** Get a live view of every drone in radio range,
   with drones inside the property radius highlighted.
2. **Know who to point to.** Record the drone's Remote ID serial number, its
   manufacturer, and the pilot or takeoff location the drone itself reports.
3. **Build a record.** Log every sighting with a timestamp, so repeat visits by
   the same drone can be shown with dates, times, heights and distances.
4. **Hand it over properly.** Export the record (CSV) for local police or the
   FAA. They are the ones who can resolve a serial number to an owner.

### What it deliberately does not do

- **It does not identify the owner by name.** The broadcast does not contain
  the owner's identity. The FAA registration database that links serial numbers
  to owners is only open to authorized law enforcement, through the FAA DiSCVR
  tool. No hobby or commercial receiver can do this lookup. The program records
  exactly what police need in order to run that lookup themselves.
- **It does not interfere with drones.** It only receives. Jamming, spoofing,
  taking control of, or shooting at a drone is a federal crime: drones are
  aircraft under federal law, and the FCC prohibits jamming. It is also
  dangerous. This tool is for documentation only.
- **It does not record video or audio** of anyone.

### Legal context (Oregon). This is not legal advice.

- Oregon law (ORS 837.380) gives property owners a civil claim against a drone
  operator who has flown over their property before and has been told not to.
  A log that shows repeat flights over the property after you gave notice is
  exactly the kind of evidence that claim needs. Check the current text of the
  statute, or ask a lawyer, before relying on it.
- Under ORS 837.370, operating a drone over private property in a way meant to
  harass or annoy the occupants is an offense. Report that to local police.
- Pilot positions are part of a public broadcast. Use them to report to the
  authorities, not to confront anyone.

---

## 3. How it works

```
 Drone ──BLE advertisement──┐
       ──Wi-Fi beacon───────┤
                            ▼
              ┌──────────────────────────┐
              │      drone_watch.py      │   decode ASTM F3411 messages
              │  BLE scanner (bleak)     │   merge per transmitter
              │  Wi-Fi sniffer (scapy)   │   distance to home, radius check
              └─────────┬────────────────┘
          every 2 s     │        every packet (max 1 per 2 s per drone)
                        ▼                         ▼
     /var/lib/drone_watch/status.json   /var/lib/drone_watch/drone_watch.db
       (heartbeat + drones in range)        (SQLite log of all sightings)
                        │                         │
                        └──────────┬──────────────┘
                                   ▼
                       dashboard/index.php (Apache + PHP)
          ?api=status  ?api=history  ?api=csv  ?api=config  (read-only)
          ?api=report → requests/  ──►  scanner emails it  ──►  results/
                                   │
                                   ▼
                    Browser: map, live contacts, history
```

### The Remote ID protocol, briefly

Remote ID uses the **ASTM F3411 / Open Drone ID** message format. Every message
is exactly 25 bytes. The first byte holds the message type (high 4 bits) and
the protocol version (low 4 bits).

| Type | Message | What we take from it |
|---|---|---|
| 0x0 | Basic ID | Serial number / session ID, ID type, aircraft type |
| 0x1 | Location/Vector | Status, lat/lon, altitudes, height above takeoff, speed, heading |
| 0x3 | Self-ID | Free text the pilot entered, e.g. "Roof inspection" |
| 0x4 | System | Operator or takeoff location |
| 0x5 | Operator ID | Operator registration number (required in the EU, usually blank in the US) |
| 0xF | Message Pack | Several of the above bundled into one transmission |

The messages are carried in one of these ways:

- **Bluetooth LE**: service data with the 16-bit UUID `0xFFFA`, then the app
  code `0x0D`, a counter byte, and the message.
- **Wi-Fi Beacon**: a vendor-specific information element (ID 221) with the
  OUI `FA:0B:BC` and type `0x0D`, then a counter byte and a message pack.
- **Wi-Fi NAN** (Neighbor Awareness Networking): not decoded yet. See Limitations.

The first four characters of an ANSI/CTA-2063-A serial number are a
manufacturer code. For example, `1581` is DJI and `1748` is Autel. The program
shows the maker for the codes it knows and the raw code otherwise.

---

## 4. Coding thoughts and choices

**Python for the scanner.** Python runs on every Pi, has good libraries for
both radios (`bleak` for Bluetooth, `scapy` for Wi-Fi), and the protocol is
simple enough to decode by hand with `struct`. That keeps dependencies down
and the decoding readable.

**Decoding ASTM F3411 by hand.** Ready-made decoders such as `opendroneid-core-c`
exist, but they need compiling on the Pi. The format is small and fixed, so a
few dozen lines of `struct.unpack` are easier to audit and maintain. Fields
the standard marks as "unknown" are turned into `None`, so the display shows
"–" instead of a misleading zero: latitude `0`, altitude `0`, speed `255` and
vertical speed `63` all mean unknown.

**Tracking by transmitter MAC, not by serial.** A drone often sends its
Location messages before its Basic ID message arrives. If drones were tracked
by serial number, the early position data would have nowhere to go. Grouping
by the radio's MAC address lets the program merge every message type from one
drone into a single record. The serial number fills in as soon as it is
received. The history view then groups by serial number.

**Bluetooth first, Wi-Fi optional.** The Pi's built-in Bluetooth can receive
BLE Remote ID with no extra hardware, and most DJI drones and add-on broadcast
modules use BLE. Wi-Fi reception needs monitor mode, which the Pi's built-in
Wi-Fi chip does not support, so Wi-Fi is an option you turn on with `--wifi`
once you add a USB adapter.

**Channel hopping.** Wi-Fi Remote ID beacons usually sit on channel 6, but
some use 1, 11 or 5 GHz channel 149. The sniffer cycles through them every
0.5 s and visits channel 6 more often than the others.

**Logging throttled to one row per drone every 2 s.** Drones broadcast several
times a second. Logging every packet would fill the SD card and wear it out
without adding useful evidence. One row every two seconds still gives a
detailed flight path.

**SQLite as the log.** One file, no server process, safe if the power is cut
mid-write, and readable by Python, PHP, the command-line `sqlite3` tool or a
spreadsheet after export. It is the simplest format that is still solid
enough to use as evidence.

**A separate `status.json` heartbeat.** The dashboard needs two things the
database cannot easily give it: *is the scanner alive right now?* and *what
is in range this second?* The scanner writes a small JSON file every 2 seconds.
It writes to a temporary file and then renames it over the real one. The
rename is atomic, so the web page never reads a half-written file. If the
heartbeat is more than 10 s old, the dashboard shows OFFLINE.

**Data in `/var/lib/drone_watch`.** The scanner runs as root, because Wi-Fi
sniffing needs raw sockets. The web server runs as `www-data`. Root's home
folder is not readable by `www-data`, so the data lives in a standard system
data folder. The folder is set to mode 755 and the files to 644: readable by
the web server but writable only by the scanner. You can change the folder
with the environment variable `DRONE_WATCH_DIR`, which both programs read.

**PHP for the dashboard, in one file.** PHP needs no build step, runs under
the Apache that is easy to install on a Pi, and has SQLite built in through
PDO. One `index.php` serves both the page and its small JSON API (`?api=...`),
so installing it is a single copy command.

**The dashboard cannot change the log.** It opens the database with
`PRAGMA query_only`, so the evidence log cannot be changed from the web.

The only thing the dashboard writes is a small report request in a drop-box
folder. That folder has mode 1733: the web server can add files but cannot
list or delete them. The scanner, which holds the mail password, does the
sending. This means a compromised web page can never read the password, and
can never send mail to anyone except the configured recipients.
User-controlled text, such as the Self-ID message a drone broadcasts, is
HTML-escaped before display. Anyone can put anything in a broadcast, so it is
treated as untrusted input.

**Timestamps.** Sightings are stored in local time in ISO format
(`2026-11-21T13:18:57`). The SQL filters wrap the column in `datetime(ts)`
before comparing. A plain string comparison against SQLite's
`2026-11-21 13:18:57` format would get the order wrong within the same day.

**Map with Leaflet and OpenStreetMap tiles.** Leaflet is small and needs no
API key. CARTO's dark basemap was the first choice, but it now requires an API
key, so the dashboard uses standard OpenStreetMap tiles and darkens them with a
CSS filter to fit the radar style. The drone, its 10-minute trail
and the operator position are drawn together, with a dotted line connecting
drone and pilot, which is usually the most useful thing to see at a glance.

**Polling instead of WebSockets.** The page fetches the status every 2 s and
the history every 30 s. On a home network this is negligible load, and it
avoids running another server process on the Pi.

---

### Lessons learned while building it

- **The web page must not hold secrets.** The first idea was for PHP to send
  report emails, but that would have needed the mail password readable by the
  web server. Instead, the scanner does all sending and writing, and the
  dashboard only drops requests in a drop-box folder (`requests/`). Renames
  use the same path.
- **Report failures in the page, not only in a log.** The original dashboard
  showed only "can't reach the server" when PHP crashed, which hid a missing
  `php-sqlite3` driver. The API now returns errors as JSON and the page shows
  them.
- **Don't depend on a free service staying free.** CARTO's dark map tiles
  started requiring an API key. The dashboard now uses OpenStreetMap tiles
  with a CSS filter. It also keeps working if the map library can't load.
- **Python version.** Raspberry Pi OS Bookworm has Python 3.11, which does
  not allow backslashes inside f-string expressions (3.12 does). The code is
  checked to compile on Python 3.9 to 3.13.
- **Make version drift visible.** The dashboard compares its own version with
  the one the scanner reports, because a half-copied or forgotten file was the
  most common problem.
- **Serial first, MAC as fallback.** Remote ID location messages often arrive
  before the serial. Alerts wait up to 15 s for the serial, so one drone
  doesn't produce two emails.
- **Restarts must not repeat alerts.** Recent visits are read back from the
  log at startup.

## 5. Hardware

| Part | Notes |
|---|---|
| Raspberry Pi 4 or 5 (a 3B+ works) | Built-in Bluetooth is enough for BLE Remote ID |
| microSD card, 32 GB or more, good quality | Endurance cards last longer with constant logging |
| Official power supply | Undervoltage causes Bluetooth and USB dropouts |
| *Optional:* USB Wi-Fi adapter with monitor mode | Needed for Wi-Fi Remote ID. Tested: TP-Link Archer T4U v3 (RTL8812BU, in-kernel driver, appears as `wlan1`). Also known to work: Alfa AWUS036ACM and other MT7612U/MT7610U adapters. The Pi's built-in `wlan0` cannot do monitor mode. |
| *Optional:* external antenna / USB Bluetooth 5 dongle | Adds range. Place the Pi high, near a window or in a weatherproof box outdoors. |

Typical reception range is a few hundred meters for BLE and more for Wi-Fi,
depending on the drone, antennas and obstacles.

---

## 6. Software installation

These steps were written for Raspberry Pi OS (Bookworm, 64-bit). Run all of
them on the Pi.

### 6.1 Update the system and install packages

```bash
sudo apt update && sudo apt full-upgrade -y
sudo apt install -y git python3-pip bluez iw sqlite3 \
                    apache2 php libapache2-mod-php php-sqlite3
sudo pip3 install bleak scapy --break-system-packages
```

### 6.2 Install the programs

```bash
git clone https://github.com/dkguru/DroneWatch.git
cd DroneWatch

sudo mkdir -p /opt/drone_watch /var/lib/drone_watch
sudo cp drone_watch.py /opt/drone_watch/
sudo chmod 755 /opt/drone_watch/drone_watch.py

sudo cp dashboard/index.php /var/www/html/index.php
sudo rm -f /var/www/html/index.html     # remove Apache's default page
```

### 6.3 Create the settings file

All settings live in `/etc/drone_watch.conf`. Install the template and protect
it, because it will hold your mail password:

```bash
sudo cp drone_watch.conf.example /etc/drone_watch.conf
sudo chmod 600 /etc/drone_watch.conf
sudo nano /etc/drone_watch.conf
```

Fill in:

- **`[home]`:** your property's `lat` and `lon`, and `radius_m`. To get the
  coordinates, open Google Maps or OpenStreetMap, right-click the middle of
  your property and copy the latitude and longitude. Choose a radius in meters
  that covers your property line plus a margin. 50–150 m is typical for a
  residential lot.
- **`[alerts]`:** `enabled = yes` and `new_after_minutes` (default 30). See
  section 7.1.
- **`[email]`:** your mail server and recipients.

  For Gmail, follow section 6.3.1 below.

  For Outlook or Microsoft 365, use `smtp.office365.com`, port 587,
  `starttls`. If your provider uses port 465, set `security = ssl`.

Check the mail settings:

```bash
sudo python3 /opt/drone_watch/drone_watch.py --test-email
```

`--home lat,lon` and `--radius` on the command line still work, and override
the file.

### 6.3.1 Setting up Gmail for alerts

Gmail no longer accepts your normal account password from programs like
Drone Watch. Google switched off "less secure app" sign-ins in September 2024.
Instead you create an **App Password**: a 16-character password that only
this program uses, and that you can revoke at any time without changing your
real password.

**1. Choose the account.** A separate Gmail account just for the Pi, such as
`dronewatch.yourname@gmail.com`, is the safest choice. An app password gives
full access to its mailbox, and it is stored on the Pi in plain text. If the
Pi is ever lost or compromised, only that throwaway account is exposed. The
alerts can still be sent *to* your normal address.

**2. Turn on 2-Step Verification.** Google only offers App Passwords on
accounts that use it.

1. Sign in to the sending account and open https://myaccount.google.com/security
2. Under *How you sign in to Google*, open **2-Step Verification** and turn
   it on. A phone number or the Google Authenticator app is enough.

**3. Create the App Password.**

1. Open https://myaccount.google.com/apppasswords. Google may ask you to
   sign in again.
2. Under *App name*, type `Drone Watch` and click **Create**.
3. Google shows a 16-character password in four groups, for example
   `abcd efgh ijkl mnop`. Copy it now. Google will not show it again. If you
   lose it, delete it and create a new one.

**4. Put it in the settings file** on the Pi:

```bash
sudo nano /etc/drone_watch.conf
```

```ini
[email]
smtp_host = smtp.gmail.com
smtp_port = 587
security = starttls
username = dronewatch.yourname@gmail.com
password = abcdefghijklmnop
from = Drone Watch <dronewatch.yourname@gmail.com>
to = you@yourdomain.com, someone.else@example.com
dashboard_url = http://<pi-address>/
```

- `password` is the App Password **without the spaces**.
- `username` and `from` must be the account that owns the App Password.
  Gmail rewrites a different `from` address to the account's own address
  anyway.
- `to` can be any addresses, Gmail or not, separated by commas.
- If port 587 is blocked on your network, use `smtp_port = 465` and
  `security = ssl`.

Then protect the file and send a test email:

```bash
sudo chmod 600 /etc/drone_watch.conf
sudo python3 /opt/drone_watch/drone_watch.py --test-email
sudo systemctl restart drone-watch
```

**5. Make the alerts get noticed (optional).** In the receiving mailbox,
create a filter for the subject `Drone over home` that applies a label, stars
the message and marks it important. Then turn on notifications for that
label in the Gmail phone app.

**Gmail problems**

| Error from `--test-email` | Cause and fix |
|---|---|
| `Application-specific password required` | You used the normal account password. Create an App Password (step 3). |
| `Username and Password not accepted` (535 5.7.8) | Typo, spaces left in, or the App Password was revoked. Changing the Google account password also revokes all App Passwords. Create a new one. |
| The *App passwords* page says the setting is not available | 2-Step Verification is off. Or the account is in Advanced Protection, or is a Google Workspace account whose administrator has disabled App Passwords. Use a personal Gmail account for the Pi instead. |
| `Connection timed out` / `Network is unreachable` | The Pi can't reach smtp.gmail.com on that port. Check its internet access, or try port 465 with `security = ssl`. |
| Alerts land in Spam | Mark one as *Not spam*, or add a filter that never sends `Drone over home` to Spam. |

To stop the Pi sending mail at any time, delete the App Password at
https://myaccount.google.com/apppasswords. Nothing else on the account is
affected.

### 6.4 Test it by hand

```bash
sudo python3 /opt/drone_watch/drone_watch.py
```

The first line shows the home location, the radius, and whether email alerts
are on.

A live table appears in the terminal. Open `http://<pi-address>/` in a browser
on your network. The dashboard should show **SCANNING**. To find the Pi's
address, run `hostname -I`. Stop the scanner with Ctrl+C.

To test without a drone nearby, install a Remote ID simulator app on an
Android phone, or wait for a nearby flight.

### 6.5 Optional: enable Wi-Fi reception

Plug in the USB adapter, then find its name (usually `wlan1`):

```bash
iw dev
```

Put it in monitor mode:

```bash
sudo ip link set wlan1 down
sudo iw dev wlan1 set type monitor
sudo ip link set wlan1 up
```

Stop NetworkManager from managing the adapter, so it doesn't switch the
adapter back to normal mode:

```bash
sudo nmcli device set wlan1 managed no
```

Then add `--wifi wlan1` when you run the scanner.

### 6.6 Run it automatically at boot (systemd)

The repository includes a ready-made service file:

```bash
sudo cp systemd/drone-watch.service /etc/systemd/system/
```

The included file is set up for a USB Wi-Fi adapter named `wlan1`. If you only
use Bluetooth, remove its four `ExecStartPre` lines and `--wifi wlan1`.

For reference, a Bluetooth-only version of
`/etc/systemd/system/drone-watch.service` looks like this:

```ini
[Unit]
Description=Drone Watch Remote ID scanner
After=bluetooth.target network.target
Wants=bluetooth.target

[Service]
Type=simple
# Wi-Fi adapter only: uncomment these four lines and add "--wifi wlan1" to ExecStart.
# Use the USB adapter's name in EVERY line (the built-in wlan0 cannot do monitor mode).
# The "-" after "=" lets the scanner still start with Bluetooth if a Wi-Fi step fails.
# ExecStartPre=-/usr/bin/nmcli device set wlan1 managed no
# ExecStartPre=-/usr/sbin/ip link set wlan1 down
# ExecStartPre=-/usr/sbin/iw dev wlan1 set type monitor
# ExecStartPre=-/usr/sbin/ip link set wlan1 up
ExecStart=/usr/bin/python3 /opt/drone_watch/drone_watch.py --config /etc/drone_watch.conf
Environment=DRONE_WATCH_DIR=/var/lib/drone_watch
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

Enable and start it:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now drone-watch
systemctl status drone-watch          # check it is running
journalctl -u drone-watch -f          # follow its log
```

### 6.7 Optional: password-protect the dashboard

The dashboard shows pilot locations, so keep it off the public internet. To
open it when you are away from home, use Tailscale (section 6.9). To add a password on your home network:

```bash
sudo apt install -y apache2-utils
sudo htpasswd -c /etc/apache2/.htpasswd jesper
```

Add this to `/etc/apache2/sites-available/000-default.conf`, inside `<VirtualHost>`:

```apache
<Directory /var/www/html>
    AuthType Basic
    AuthName "Drone Watch"
    AuthUserFile /etc/apache2/.htpasswd
    Require valid-user
</Directory>
```

Then reload Apache:

```bash
sudo systemctl reload apache2
```

---

### 6.8 Updating the Pi to a new version

Most problems during development came from the Pi running a different file
than intended: a copy cut short, an old copy, or only one of the two programs
updated. Follow these steps for every update.

**1. Get the files onto the Pi byte for byte.** The best way is Git, on the Pi:

```bash
cd ~/DroneWatch && git pull
```

From a Windows PC, `scp` also works:

```powershell
scp drone_watch.py dashboard\index.php pi@<pi-address>:~/DroneWatch/
```

Never paste a program into `nano`. Long files get cut off, which happened
here at line 529 of 843, and the scanner then crashes on start with
`SyntaxError: unterminated triple-quoted f-string literal`.

**2. Check the files before installing them:**

```bash
wc -l ~/DroneWatch/drone_watch.py                   # compare with the line count in the release notes / your PC
python3 -m py_compile ~/DroneWatch/drone_watch.py && echo OK
grep -c DASHBOARD_VERSION ~/DroneWatch/index.php    # 0 = old dashboard
```

**3. Install both programs and restart:**

```bash
sudo cp ~/DroneWatch/drone_watch.py /opt/drone_watch/
sudo cp ~/DroneWatch/index.php /var/www/html/index.php
sudo systemctl restart drone-watch
python3 /opt/drone_watch/drone_watch.py --version
journalctl -u drone-watch -n 5
```

**4. Reload the dashboard with Ctrl+F5.** The footer shows both versions.
A yellow **⚠ versions differ** means one of the two files is still old.

**Check the source too.** If the Pi still shows the old version after a
careful copy, the copy on your PC may be old. Files in a OneDrive folder can
be put back to an older version by sync, and Git commands such as `checkout`
and `stash` replace files. Run `git status` and `git log -1` on the PC, and
check the version near the top of each file, before copying.

**Releasing a new version.** Change the version and date in both programs
together:
- `__version__` and `__updated__` near the top of `drone_watch.py`
- `DASHBOARD_VERSION` and `DASHBOARD_UPDATED` in `index.php`
- the "Version" lines in the other files' headers

If a README changed, rebuild the website's documentation pages too:

```bash
python3 -m pip install markdown-it-py linkify-it-py
python3 site/build_docs.py
```

Then commit, tag and push:

```bash
git commit -am "Version X.Y.Z: ..."
git tag vX.Y.Z
git push --follow-tags
```

### 6.9 Optional: reach your Pi from anywhere with Tailscale

The dashboard normally works only on your home network. Never forward a port
on your router to it: that would show your home location, the drone log and
pilot locations to the whole internet.

[Tailscale](https://tailscale.com) is a safer way. It makes a private,
encrypted network between your own devices, so your phone or laptop can open
the dashboard from anywhere while nobody else can. Nothing on the router has
to change. The Personal plan is free (up to 6 users, checked December 2026).

**1. Install it on the Pi** and sign in:

```bash
curl -fsSL https://tailscale.com/install.sh | sh
sudo tailscale up
```

`tailscale up` prints a web address. Open it on any device and sign in, or
create an account. The Pi then joins your private network, which Tailscale
calls a *tailnet*. It reconnects by itself after a restart.

**2. Install it on your phone or laptop** from https://tailscale.com/download
and sign in with the **same account**. Leave Tailscale switched on when you
are away from home.

**3. Find the Pi's name and address.** On the Pi:

```bash
tailscale status     # every device, with its address and name
tailscale ip -4      # the Pi's own address, which starts with 100.
```

**4. Open the dashboard** at `http://<pi-name>/`, for example
`http://raspberrypi/`, or at `http://<100.x.y.z>/` with the address from step
3. To check that it really works from outside, switch off Wi-Fi on the phone
and use mobile data. The address starts with `http://`, but Tailscale encrypts
everything between your devices.

**5. Stop the Pi from being signed out.** By default a device has to sign in
again every 180 days, and you can't reach it until it does. Open the
[Machines page](https://login.tailscale.com/admin/machines), click the menu
next to the Pi and choose **Disable key expiry**. If the Pi is ever lost or
stolen, remove it on the same page.

**6. Make the links in emails work away from home (optional).** Set the
dashboard address in `/etc/drone_watch.conf`, then restart the scanner with
`sudo systemctl restart drone-watch`:

```ini
[email]
dashboard_url = http://<pi-name>/
```

The links then only open on devices that have Tailscale switched on.

**Good to know**

- SSH works the same way: `ssh pi@<pi-name>`, with your own user name on the
  Pi. So does `scp`, for updating the Pi (section 6.8).
- Anyone you invite to your tailnet can normally open the dashboard. For a
  second lock, add a password as in section 6.7.
- Don't switch on *Tailscale Funnel* for the dashboard. Funnel publishes it
  to the whole internet.

| Problem | Check |
|---|---|
| The name doesn't open but the 100.x.y.z address does | Turn on *MagicDNS* on the [DNS page](https://login.tailscale.com/admin/dns). It is on by default in tailnets made since October 2022. |
| Neither opens | Is Tailscale switched on, and signed in to the same account, on both devices? Run `tailscale status` on the Pi. |
| It worked for months, then stopped | The Pi's key expired. On the Pi, at home, run `sudo tailscale up --force-reauth`, then do step 5. |

## 7. Using it

| Task | How |
|---|---|
| Watch live | Open `http://<pi-address>/`. Away from home, use Tailscale (section 6.9). Drones inside your radius are red. Tap a contact to zoom to it. |
| Email a report on a drone | Click **✉ EMAIL REPORT** next to the drone, in the live list or the history table. See 7.2. |
| Name a drone | Click the drone in the live list or the history table, type a name, and click **SAVE**. See 7.4. |
| Check the settings | Click **SHOW CONFIGURATION** at the bottom of the dashboard. See 7.3. |
| History in the terminal | `sudo python3 /opt/drone_watch/drone_watch.py --report` |
| Only drones that came inside the radius | add `--inside-only` |
| Export evidence | Click **EXPORT CSV** on the dashboard, or `sqlite3 -header -csv /var/lib/drone_watch/drone_watch.db "select * from sightings" > sightings.csv` |
| Back up the log | Copy `/var/lib/drone_watch/drone_watch.db` off the Pi regularly |

### 7.1 Email alerts

When a **new** drone enters your home area, Drone Watch sends an email
containing:

- the drone's Remote ID serial, maker and type
- its distance from home, height and speed
- map links to the drone's position and the operator's location
- a link to the dashboard

**What counts as "new":** a drone that has *not* been inside the home area
during the last `new_after_minutes` minutes (default 30, set in
`/etc/drone_watch.conf`).

- A drone that hovers or circles over the house sends **one** email.
- If it leaves and comes back within the window, it is treated as the same
  visit, and no email is sent.
- If it comes back after the window, it sends a new email.
- Restarting the scanner does not re-send alerts. It reads the recent visits
  back from the log.

**How drones are identified.** Drones are matched by their Remote ID serial.
A drone's position often arrives a moment before its serial, so the alert
waits up to `wait_for_id_seconds` (default 15) for it. If no serial arrives,
the email uses the radio's MAC address instead. When the serial arrives later,
it does not trigger a second email.

**Where alerts are recorded.** Every alert is logged in the `alerts` table of
the database, including ones not emailed because alerts are disabled. View
them with:

```bash
sqlite3 /var/lib/drone_watch/drone_watch.db "select * from alerts"
```

Delivery results appear in `journalctl -u drone-watch`, as lines beginning
`[alert]`.

Sending happens in the background, so a slow or failing mail server never
stops the scanner.

### 7.2 Emailed sighting reports

Every drone in the live list and the history table has an **✉ EMAIL REPORT**
button. It emails a formatted report on that drone to the `to` addresses in
`/etc/drone_watch.conf`. The report contains:

- the drone's Remote ID, maker and type, plus any note or operator ID the
  pilot broadcast
- the latest sighting: when it happened, how long it lasted, the closest
  distance to home, the maximum height and speed, whether it entered the home
  area, and map links to the closest point and the operator
- a **flight path map** of the latest sighting, shown in the email itself:
  the track, where it started and ended, the points inside the home area, the
  operator or takeoff spot, and the home radius
- a **GPX file** attached to the email with every logged position from all of
  the drone's sightings (one track segment per visit, with times and
  altitude). It opens in Google Earth, gpx.studio and most map apps, and is
  handy evidence to hand to the police
- a count of how many times the drone has been seen and how many of those
  visits came inside the home area
- a table of **previous sightings**, newest first, up to 50, with date,
  duration, closest distance, maximum height, whether it came inside, and the
  operator location

**Map background.** The flight path map is drawn by the scanner itself and
needs no extra software. With the Python imaging library installed
(`sudo apt install python3-pil`, on Windows `py -m pip install pillow`) it is
drawn on OpenStreetMap tiles, which the scanner downloads for each report;
without it, or if the tiles can't be fetched within a few seconds, the track is
drawn on a plain background. Set `map_tiles = no` in the `[email]` section to
never fetch tiles.

A "sighting" here is one visit. Log entries less than `new_after_minutes`
apart count as the same visit, which is the same rule the email alerts use.

**How it works.** The web page cannot read the mail password, because the
settings file is readable only by root. Instead, the dashboard drops a small
request file into `/var/lib/drone_watch/requests/`. The scanner picks it up
within about 2 seconds, builds the report from the log and sends it. It then
writes the result to `/var/lib/drone_watch/results/`, and the button changes
to **✓ SENT** or **✕ FAILED**. Hover over the button to see the reason.

**Safety limits:**
- Reports only ever go to the configured `to` addresses, never to an address
  given by the web page.
- The button only works from the dashboard itself. It sends a POST request
  with a custom header, so a link or another website can't trigger it.
- At most 20 reports are sent per hour.
- If the scanner is offline, the button says so, because the scanner is what
  sends the email.

### 7.3 Viewing the configuration

**SHOW CONFIGURATION**, at the bottom of the dashboard, opens a read-only
view of the scanner's current settings:

- **Scanner:** config file, data folder, receivers
- **Home area:** location and radius
- **Alerts:** the alert settings
- **Email:** the mail settings, with the password shown only as "set" or
  "not set"
- **Sharing:** the shared-map settings and the last upload, with the API key
  shown only as "set" or "not set"
- **Dashboard:** checks for the dashboard itself, such as the PHP SQLite
  driver and whether the report queue is ready

The scanner publishes these settings in `status.json`, with the password
removed. To change a setting, edit `/etc/drone_watch.conf` and restart the
scanner.

### 7.4 Naming drones

Drones you recognize, such as your own, a neighbor's or a regular visitor,
can be given a name. A named drone shows as **name (...last 4 characters of
the serial)**, for example `My Skydio 2 (...W52F)`. This label appears in:

- the live list, the map and the history table
- the drone details window
- alert emails and sighting reports

To name a drone, **click it** in the live list or the history table. This
opens its details window, which shows:

- the full Remote ID serial and the maker
- first and last seen, the number of log entries, closest distance and
  maximum height
- an **EMAIL REPORT** button, and **SHOW ON MAP** if the drone is in range now

Type a name of up to 40 characters, then click **SAVE** or press Enter. To
remove a name, click **REMOVE NAME**.

The full serial is never hidden:
- it appears in small type under the name in the live list
- it appears when you hover over a history row
- it appears in the details window
- emails show both the name and the full Remote ID

Names are stored by the scanner in the `drone_names` table of the database.
Like the report button, the dashboard sends a request that the scanner
carries out, so the web page never writes to the database itself. The scanner
must be running to rename a drone.

### 7.5 Reporting a drone

1. Filter the history to the period in question and export the CSV.
2. Note the drone's **Remote ID serial**, the dates and times, the closest
   distance, the height, and the **operator location**.
3. Contact your local police non-emergency line and ask them to look up the
   serial number in FAA DiSCVR. You can also report unsafe flying to the FAA
   through your local Flight Standards District Office.
4. If you want to rely on Oregon's civil remedy, keep a record of when and how
   you notified the operator that you don't want drones over your property.

---

### 7.6 Sharing flight paths (optional)

Drone Watch can upload the drone flights it records to a shared server, so
that everyone running Drone Watch can later see drones recorded all over the
place. It is **off** unless you switch it on.

**What is shared:** for every logged position, the drone's Remote ID serial
(or session ID), its ID type, maker and aircraft type, the time, and its
latitude, longitude, altitude, height, speed and heading.

**What is never shared:** the pilot or takeoff location, the operator ID, the
free-text "self ID" message, your home location and radius, the MAC address
and the signal strength. The scanner leaves them out before sending, and the
server ignores them even if a client sends them.

Be aware that the drones you record are, by nature, near your receiver: a
map of all your uploads shows roughly where your station is (within the
receiver's range, usually a few hundred metres to a kilometre).

To switch it on:

1. Open the shared server's registration page,
   <https://dronewatch.angelo.net/dronewatch/register.php>, and register with your
   email address. Copy the API key it shows: it is shown only once.
2. Add it to `/etc/drone_watch.conf`:

   ```ini
   [share]
   enabled = yes
   server = https://dronewatch.angelo.net/dronewatch
   api_key = dw_...
   ```

3. Check the key: `sudo python3 drone_watch.py --test-share`
4. Restart: `sudo systemctl restart drone-watch`

The scanner uploads new positions every `interval_minutes` (default 5). It
remembers how far it got, so nothing is lost or sent twice when the network
or the server is down; it catches up when it is back. By default only what is
recorded after you switch sharing on is uploaded; set `upload_history = yes`
before the first start to send your whole log, or run
`sudo python3 drone_watch.py --share-history` and restart the scanner to send
it later (positions the server already has are skipped). The result of the last upload
is shown under **Sharing** in **SHOW CONFIGURATION**, and in the service log
(`journalctl -u drone-watch`).

Everything shared appears on the public map at
<https://dronewatch.angelo.net/dronewatch/map.php>, grouped into clusters
that split into single flights as you zoom in.

If you lose your key, ask the server's owner to reset it. The server side is
in `server/`; see `server/README.md` for how to host one.

## 8. Troubleshooting

| Symptom | Check |
|---|---|
| Dashboard says "no status file" | Is the service running (`systemctl status drone-watch`)? Does `/var/lib/drone_watch/status.json` exist? |
| Dashboard says OFFLINE | The scanner stopped or crashed. Check `journalctl -u drone-watch`. |
| Blank page or a PHP error | `sudo tail /var/log/apache2/error.log`. Is `php-sqlite3` installed? |
| No drones ever appear | `bluetoothctl show` should list a powered controller. Test with a phone Remote ID simulator. |
| Bluetooth errors on start | `sudo systemctl restart bluetooth`. Also run `rfkill list` and `sudo rfkill unblock bluetooth`. |
| Wi-Fi sniffer sees nothing | Confirm monitor mode with `iw dev wlan1 info`, which should say "type monitor". Not all adapters support it. |
| Map is grey | The browser has no internet access. The map tiles load from the internet. |
| EMAIL REPORT says *report queue not available* | Restart the scanner (`sudo systemctl restart drone-watch`). It creates the queue folders when it starts. |
| EMAIL REPORT says ✕ FAILED | Hover over the button for the reason, or check `journalctl -u drone-watch \| grep report`. Mail problems are the same as for alerts (below). |
| Footer says *⚠ versions differ* | The dashboard (`/var/www/html/index.php`) and the scanner (`/opt/drone_watch/drone_watch.py`) are from different releases, usually because only one was copied or a copy was cut short. Copy both again and restart the scanner. `python3 /opt/drone_watch/drone_watch.py --version` shows the scanner's version. |
| No alert emails | Run `--test-email`. Check `journalctl -u drone-watch \| grep alert`. Gmail needs an App Password (see 6.3.1). Check that `enabled = yes`. |
| Scanner restarts every few seconds with `SyntaxError` | The installed `drone_watch.py` is cut short. Compare `wc -l /opt/drone_watch/drone_watch.py` with the original, then copy it again with `git pull` or `scp` (see 6.8). |
| `--version` gives *unrecognized arguments* | The installed scanner is older than 1.0.0. Install the new one (see 6.8). |
| PHP log: *could not find driver* | `sudo apt install php-sqlite3 && sudo systemctl restart apache2`. Without the SQLite driver, the dashboard shows "server error" and OFFLINE even though the scanner runs. |
| Map shows *API KEY REQUIRED* tiles | An old dashboard that still uses CARTO tiles. Install the current `index.php`, which uses OpenStreetMap. |
| Map area says *Map unavailable* | The browser could not load the Leaflet library from unpkg.com. The rest of the dashboard still works. |
| Service fails: *iw ... Operation not supported (-95)* | A Wi-Fi line in the service file names `wlan0`, the built-in chip, which cannot do monitor mode. Use the USB adapter (`wlan1`) in every line, and keep the `-` after `=` so Bluetooth still starts if Wi-Fi setup fails. |
| systemd: *bad unit file setting* | The service file was damaged when pasted. Copy `systemd/drone-watch.service` from the repository, then run `sudo systemd-analyze verify /etc/systemd/system/drone-watch.service`. |
| Git on Windows: *index.lock: File exists* | An earlier Git command was interrupted. Delete `.git\index.lock` and run the command again. |
| Push rejected: *non-fast-forward* on the first push | GitHub created starter files (README, LICENSE). Run `git fetch`, then `git push --force-with-lease -u origin main` to replace them, or merge with `--allow-unrelated-histories`. |
| Home location didn't change | Edit `/etc/drone_watch.conf`, then `sudo systemctl restart drone-watch`. A `--home` in the service file overrides the config file. |

---

## 9. Limitations and future ideas

- **Owner identity is not available** to anyone except law enforcement.
- **Drones without Remote ID** are invisible: older drones, home-builds, some
  drones under 250 g flown recreationally, and anyone breaking the rules.
- **Wi-Fi NAN** Remote ID is not decoded yet. Many phones and some drones use
  it. Adding it means parsing NAN service discovery frames sent to
  `51:6f:9a:01:00:00`.
- **Bluetooth 5 Long Range** (coded PHY) needs a controller and BlueZ setup
  that supports extended advertising. The Pi's built-in radio may only pick up
  legacy advertisements.
- **Windows support is Bluetooth only** and has had less testing than the
  Raspberry Pi. See section 10.
- **The manufacturer table is short.** Add codes to `MANUFACTURERS` in
  `drone_watch.py` as you see new ones.
- Possible additions:
  - phone push notifications (e.g. ntfy) in addition to email
  - a photo trigger on a camera pointed at the sky
  - a print-ready PDF incident report per drone

---

## 10. Running on Windows

Since version 1.1.0, both programs also run on Windows 10 and 11. The Pi
remains the recommended setup for a permanent monitor. Windows is useful for
trying out changes before copying them to the Pi, or as a second,
Bluetooth-only receiver in another part of the house.

### 10.1 Caveats: read these first

| | Raspberry Pi (Linux) | Windows |
|---|---|---|
| Bluetooth Remote ID | Yes | Yes, through Windows' own Bluetooth system. Needs a Bluetooth 4.0 (LE) or newer adapter. |
| Wi-Fi Remote ID | Yes, with a monitor-mode USB adapter | **No.** Windows drivers almost never allow monitor mode. The scanner ignores `--wifi` on Windows and says so. |
| Runs without anyone signed in | Yes (systemd service) | **No.** Windows only gives Bluetooth access to programs in a signed-in session. The autostart tasks start at sign-in and stop at sign-out. |
| Survives sleep | n/a | **No.** Scanning stops while the PC sleeps. Set *Sleep* to *Never* in Power settings if you want continuous monitoring. |
| Web server | Apache | PHP's built-in server (`php -S`). It's single-threaded and meant for development, which is fine for a few viewers on a home network. Don't expose it to the internet. |
| Protecting the mail password | `/etc/drone_watch.conf` readable only by root | `C:\ProgramData\DroneWatch` is readable by every user on the PC by default. Restrict the file yourself (see 10.3). |
| Dashboard can't touch the mail password | Yes, the scanner and web server run as different users | Only partly: both run as you. The dashboard still never reads the password or writes the database, but nothing on Windows enforces that. |
| Reception range | Pi near a window or outdoors | Usually shorter. A PC indoors, often under a desk, receives weaker signals. An external USB Bluetooth adapter on a short extension cable helps. |
| Tested | On the real Pi, with real drones | The Windows code paths are tested by simulation only (paths, file handling, console output). It hasn't yet been run on a Windows PC with a real drone. |

Other details:

- **Bluetooth timing.** Windows may report advertisements less often than
  Linux, so tracks can look less smooth. Data and alerts work the same.
- **Bluetooth 5 Long Range** Remote ID is not received, same as on the Pi.
- **Map tiles and the map library** still load from the internet, as on the Pi.
- **Firewall.** The first time the dashboard starts, Windows asks whether
  PHP may accept connections. Allow *Private networks* only.

### 10.2 Install

1. **Python 3.11 or newer.** Get it from https://www.python.org/downloads/
   and tick *Add python.exe to PATH*, or run
   `winget install Python.Python.3.12`. Then install the Bluetooth library:
   ```powershell
   py -m pip install bleak
   ```
   `scapy` is not needed on Windows.
2. **PHP 8.x.** Download the zip, the "Thread Safe" x64 build, from
   https://windows.php.net/download/. Unzip it to `C:\php` and add `C:\php`
   to your PATH.

   Copy `C:\php\php.ini-production` to `C:\php\php.ini`. In `php.ini`, remove
   the `;` in front of these lines:
   ```ini
   extension_dir = "ext"
   extension=pdo_sqlite
   extension=sqlite3
   ```
   Check with `php -m`. The list must include `pdo_sqlite`.
3. **Get the code:**
   ```powershell
   git clone https://github.com/dkguru/DroneWatch.git
   cd DroneWatch
   ```

### 10.3 Settings

Windows uses `C:\ProgramData\DroneWatch\` for both the settings file and the
data, instead of `/etc` and `/var/lib`.

```powershell
mkdir $env:ProgramData\DroneWatch -Force
copy drone_watch.conf.example $env:ProgramData\DroneWatch\drone_watch.conf
notepad $env:ProgramData\DroneWatch\drone_watch.conf
```

Fill in `[home]`, `[alerts]` and `[email]` exactly as on the Pi (section 6.3).
Then restrict the file so only you and administrators can read the mail
password:

```powershell
icacls "$env:ProgramData\DroneWatch\drone_watch.conf" /inheritance:r /grant:r "${env:USERNAME}:F" "Administrators:F" "SYSTEM:F"
py drone_watch.py --test-email
```

### 10.4 Run it

To test by hand, use two PowerShell windows, both opened in the DroneWatch
folder:

```powershell
py drone_watch.py                             # window 1: scanner (live table in the terminal)
php -S 0.0.0.0:8080 -t dashboard              # window 2: dashboard
```

Open http://localhost:8080/. From another device, use
`http://<pc-address>:8080/`. The footer shows both versions, and
**SHOW CONFIGURATION** shows *platform: Windows*.

To start both automatically when you sign in, run this once:

```powershell
powershell -ExecutionPolicy Bypass -File windows\install-autostart.ps1
```

This registers two Task Scheduler tasks, *DroneWatch Scanner* and
*DroneWatch Dashboard*, which run hidden and restart if they stop. Their
output goes to `C:\ProgramData\DroneWatch\scanner.log` and `dashboard.log`.
To remove them, add `-Remove` to the same command.

### 10.5 Windows troubleshooting

| Symptom | Check |
|---|---|
| `py` or `php` is not recognized | It isn't on the PATH. Reopen PowerShell after installing, or use the full path, e.g. `C:\php\php.exe`. |
| Dashboard: *PHP SQLite driver missing* | Enable `extension=pdo_sqlite` and `extension_dir = "ext"` in `C:\php\php.ini`, then restart the dashboard. |
| Scanner exits with a Bluetooth error | Bluetooth must be switched on in Settings > Bluetooth & devices. Check that the PC has a Bluetooth LE adapter, and that you're signed in (not running as a service). |
| No drones, even with one flying nearby | Move the PC or a USB Bluetooth adapter closer to a window, test with a phone Remote ID simulator, and check `scanner.log`. |
| Other devices can't open the dashboard | Allow PHP through Windows Defender Firewall on *Private* networks, and make sure the network is set to *Private*. |
| Tasks run but stop overnight | The PC went to sleep, or you signed out. See 10.1. |

---

## 11. License

Copyright (c) 2026 Kianna Angelo and Jesper Angelo, kj@angelo.net.
Idea by Kianna Angelo.
See https://dkguru.wordpress.com/copyright/.

Drone Watch is licensed under the **Creative Commons Attribution-NoDerivatives
4.0 International License** ([CC BY-ND 4.0](https://creativecommons.org/licenses/by-nd/4.0/)).
The full legal text is in [`LICENSE`](LICENSE).

**You may:**
- use this software, including commercially
- copy it and share it unchanged

**As long as you:**
- credit Kianna Angelo and Jesper Angelo
- link to the license
- link to this repository

**You may not** distribute modified versions. Changes you make for your own
use on your own Pi are fine, but you may not share them. To get a fix or
feature included, open an issue or contact the author.
