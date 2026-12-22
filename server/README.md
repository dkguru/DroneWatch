# Drone Watch shared server

Version 1.3.1, last updated 2026-12-22.

Two small services that let Drone Watch stations pool the drone flights they
record in one place:

| Service | File | What it does |
|---|---|---|
| Registration | `register.php` | A web page where a station owner enters an email address (and an optional station name), agrees that their uploads are shared, and gets an API key. |
| Upload API | `upload.php` | Takes drone positions from `drone_watch.py` (`[share]` section), checks the key, and stores them. |
| Public map | `map.php`, `mapdata.php`, `static/` | A map of every shared flight: numbered clusters that split as you zoom in, and the flight paths close up. |

They share one SQLite file, so there is no database server to run or pay for.

| File | What it is |
|---|---|
| `lib.php` | Shared code: settings, database schema, rate limits, key hashing. |
| `config.example.php` | Settings template. Copy to `config.php`. |
| `map.php` | The map page (Leaflet with OpenStreetMap tiles). |
| `mapdata.php` | Read-only JSON for the map: clusters or flight paths for the area in view. |
| `static/` | The map's script and style, and Leaflet 1.9.4 (served from the site itself, not a CDN). |
| `admin.php` | Command-line admin: list stations, stats, reset or disable a key. |
| `.htaccess` | Blocks web access to everything except the two pages, and sets safe PHP limits (Apache, LiteSpeed). |
| `.user.ini` | The same PHP limits for hosts that run PHP as FPM/CGI. |

You don't need any of this to open your own station's dashboard when you are
away from home. For that, put Tailscale on the Pi: see section 6.9 of the
[main README](../README.md#69-optional-reach-your-pi-from-anywhere-with-tailscale).

## What is stored

- **accounts:** email (never shown to anyone), station name, a keyed
  (HMAC-SHA256) hash of the API key (the key itself is never stored), creation time and IP, last
  upload, point count, and a disabled flag.
- **points:** one row per drone position: station, Remote ID, ID type, maker,
  aircraft type, time (UTC), latitude, longitude, altitude, height, speed,
  heading, and when the server got it.

There are no columns for the pilot or takeoff location, operator ID, self ID
text or anything about the station's home. Fields a client sends beyond the
ones above are ignored. A retried upload cannot create duplicates: a station
can store one position per drone per second.

**Size:** about 200 bytes per position including indexes. The scanner logs
one position every 2 seconds while a drone is in range, so a 10-minute flight
is about 300 positions, or 60 KB. 1 GB holds roughly 5 million positions.

## Hosting it cheaply

Anything that runs PHP 8.1 or newer with the `pdo_sqlite` extension works.
In order of effort:

1. **Shared PHP web hosting** (a few dollars a month, often already paid for).
   Upload the `server/` folder, for example as `public_html/dronewatch/`.
   The database goes two folders up by default (for example
   `/home/you/dronewatch-data/`), outside `public_html`, where the web server
   can never hand it out.
2. **A small Linux VM** (free tiers or the cheapest VPS plans) with nginx or
   Apache and PHP-FPM, plus a free Let's Encrypt certificate.
3. **The Raspberry Pi itself**, if it is reachable from the internet over
   HTTPS. Free, but it exposes your home connection, so 1 or 2 is better.

HTTPS is required: the pages refuse plain HTTP, because API keys and email
addresses would otherwise travel unencrypted.

### Install (shared hosting or Apache)

1. Copy the files in `server/` to the web folder, including the hidden
   `.htaccess` and `.user.ini`.
2. Copy `config.example.php` to `config.php` and edit it. Make sure the
   folder that holds `db_path` is outside the web root and writable by PHP.
   Behind Cloudflare, set `client_ip_header`.
3. Run `php admin.php check` over SSH (or your host's terminal), if you have
   one.
4. Open `https://your-site/dronewatch/register.php` and register a test
   station. The database is created on the first request.
5. Check that `https://your-site/dronewatch/lib.php`, `config.php`,
   `admin.php` and `README.md` all return 403 or 404.
5. On a station, put the key and `server = https://your-site/dronewatch` in
   `[share]`, then run `sudo python3 drone_watch.py --test-share`.

### nginx

nginx ignores `.htaccess`, so block the private files yourself:

```nginx
# in the http block (e.g. /etc/nginx/conf.d/dronewatch.conf):
limit_req_zone $binary_remote_addr zone=dronewatch_map:10m rate=5r/s;

location /dronewatch/ {
    client_max_body_size 5m;
    location ~ ^/dronewatch/(register|upload|map)\.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }
    location = /dronewatch/mapdata.php {
        limit_req zone=dronewatch_map burst=30 nodelay;
        limit_req_status 429;
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }
    location ~ ^/dronewatch/static/[A-Za-z0-9/_.-]+\.(js|css)$ {
        expires 1d;
        add_header X-Content-Type-Options nosniff;
    }
    return 404;
}
```

## Security

The data is valuable, so expect people to try to break in, spam it or fill
it with junk. What the server does about each:

| Threat | Protection |
|---|---|
| Stealing the database | Kept outside the web root; the pages refuse to run if it is inside (unless you override). File mode 600. Only register.php and upload.php are reachable; lib.php, config.php and admin.php answer 404 even if the .htaccess is missing. |
| Stealing keys | Keys are 160 random bits and only an HMAC of each is stored, with a secret made on first run. HTTPS is required (plain HTTP is refused), keys are only accepted in headers, never in the address, and the scanner refuses to send a key over plain HTTP. |
| Guessing keys | An address that sends 20 wrong keys in an hour is locked out for that hour. |
| SQL injection | Every query uses bound parameters with real (not emulated) prepared statements; SQLite's `trusted_schema` is off. |
| Script injection (XSS) | Everything shown on the page is escaped. Strict Content-Security-Policy (no scripts at all unless Turnstile is on), `nosniff`, no framing. Station names and drone text fields with `<`, `>` or control characters are refused. |
| Fake registrations, bots | Signed form token that expires after an hour and must be at least 3 seconds old, hidden honeypot field, Origin check against cross-site posts, 5 registrations per address and 100 in total per day, and optional Cloudflare Turnstile. With `verify_email`, the key goes by email and the page never says whether an address is registered. |
| Flooding the disk | At most 2000 points and 4 MB per upload, 120 uploads per hour and 200,000 points per day per station. JSON nesting is limited to the 3 levels a real upload uses. |
| Junk or fake data | Each point is checked: real calendar date, not in the future, not older than 400 days, coordinates in range, numbers only where numbers belong, IDs limited to the characters Remote ID uses. Every point records which station sent it, so `php admin.php purge EMAIL` removes a bad station's data and `disable` blocks it. |
| Information leaks | PHP errors are logged, never shown. Error replies say nothing about files, SQL or versions. `X-Powered-By` is removed. |

Nothing on a public server is perfectly safe. Also worth doing: keep PHP
updated, put the site behind Cloudflare (free) for DDoS protection, back up
the database file regularly, and check `php admin.php list` now and then for
stations uploading oddly large amounts.

## Registration

`register.php` shows a form with email, station name and an agreement box.
On success the key (`dw_` and 40 hex characters) is shown once. With
`'verify_email' => true` in `config.php` it is emailed instead, which proves
the address is real; this needs a host where PHP `mail()` works.

Each email address can register once. Lost keys are reset by the server's
owner with `php admin.php reset-key EMAIL`.

## Upload API

```
POST upload.php
Authorization: Bearer dw_...           (X-Api-Key: dw_... also works)
Content-Type: application/json

{"client": "drone_watch/1.3.0",
 "points": [{"t": "2026-12-18T04:31:07Z", "id": "1581F5FKD229400B1N6A",
             "id_type": "Serial number", "maker": "DJI", "ua_type": "Multirotor",
             "lat": 45.41012, "lon": -122.70031, "alt": 142.5, "h": 61.0,
             "spd": 4.2, "hdg": 270}]}
```

Required per point: `t` (UTC, ISO 8601 with `Z`), `id`, `lat`, `lon`. The
rest is optional. Up to 2000 points per request and 4 MB per body.

| Reply | Meaning |
|---|---|
| `200 {"ok": true, "station": "...", "accepted": n, "duplicates": n, "rejected": n}` | Stored. Rejected points failed validation (bad time, ID or position). |
| `400` | Body is not `{"points": [...]}`. |
| `401` / `403` | Unknown, malformed or disabled key. |
| `403` | Plain HTTP (HTTPS is required). |
| `405` / `415` | Not a POST, or not `Content-Type: application/json`. |
| `413` | Too many points or too large. |
| `429` | Upload or daily limit reached, or too many wrong keys from this address (`Retry-After` header). |

An empty `points` list only checks the key; `--test-share` uses that.

## Map

`map.php` shows every shared flight on an OpenStreetMap map. A flight is one
drone's positions with no gap longer than 10 minutes. Zoomed out, flights
are grouped into numbered clusters on a grid that gets finer as you zoom in;
clicking a cluster zooms to it. From zoom level 12, once at most 60 flights
are in view, the map draws each flight's path instead, with a popup for the
drone's maker, type, Remote ID, time, duration and highest point.

`mapdata.php?bbox=WEST,SOUTH,EAST,NORTH&z=ZOOM` is the data behind it. It is
read-only and only ever sends flight data: never which station recorded a
flight, and nothing about accounts. Every answer is bounded (at most 2000
clusters, or 60 paths of at most 1500 points each), each address may make
600 requests per 10 minutes (and nginx adds 5 per second), and the flight
summary it works from (`map_flights`) is rebuilt from the positions at most
every 2 minutes, by one request at a time.

## Admin

```
php admin.php list                 stations, uploads, last upload
php admin.php stats                totals and database size
php admin.php reset-key EMAIL      issue a new key (the old one stops working)
php admin.php disable EMAIL        refuse further uploads from that station
php admin.php enable EMAIL
php admin.php purge EMAIL          delete every position that station uploaded
php admin.php check                look for unsafe settings
```

### Web admin over Tailscale (manage.php)

`manage.php` shows the same list and stats in a browser and has buttons for
a new key, disable/enable and deleting a station's positions. It is never
public: the public site does not route to it, and it answers 404 unless the
request comes from 127.0.0.1 with a `Tailscale-User-Login` header naming a
login listed in `admin_logins` in `config.php`. Set it up with a second
nginx server that listens on `127.0.0.1:8081` and only serves
`/dronewatch/manage.php`, then:

```
sudo tailscale serve --bg --https=443 http://127.0.0.1:8081
```

Open `https://<machine>.<tailnet>.ts.net/` from a device on the tailnet.
`tailscale serve` adds the login header itself and drops any copy a client
sends.

Back up by copying the database file (or `sqlite3 db ".backup copy.db"`
while it is in use).
