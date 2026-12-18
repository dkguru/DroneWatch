# Drone Watch shared server

Version 1.2.0, last updated 2026-12-18.

Two small services that let Drone Watch stations pool the drone flights they
record in one place:

| Service | File | What it does |
|---|---|---|
| Registration | `register.php` | A web page where a station owner enters an email address (and an optional station name), agrees that their uploads are shared, and gets an API key. |
| Upload API | `upload.php` | Takes drone positions from `drone_watch.py` (`[share]` section), checks the key, and stores them. |

Both share one SQLite file, so there is no database server to run or pay for.
There is no viewing interface yet; the data is stored so one can be added later.

| File | What it is |
|---|---|
| `lib.php` | Shared code: settings, database schema, rate limits, key hashing. |
| `config.example.php` | Settings template. Copy to `config.php`. |
| `admin.php` | Command-line admin: list stations, stats, reset or disable a key. |
| `.htaccess`, `data/.htaccess` | Block web access to everything except the two pages (Apache). |

## What is stored

- **accounts:** email (never shown to anyone), station name, a SHA-256 hash of
  the API key (the key itself is never stored), creation time and IP, last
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
   The `.htaccess` files protect the code and the database on Apache and
   LiteSpeed hosts. Better still, set `db_path` in `config.php` to a folder
   outside `public_html`.
2. **A small Linux VM** (free tiers or the cheapest VPS plans) with nginx or
   Apache and PHP-FPM, plus a free Let's Encrypt certificate.
3. **The Raspberry Pi itself**, if it is reachable from the internet over
   HTTPS. Free, but it exposes your home connection, so 1 or 2 is better.

Use HTTPS: API keys travel in a request header.

### Install (shared hosting or Apache)

1. Copy the files in `server/` to the web folder.
2. Copy `config.example.php` to `config.php` and edit it. Make sure the
   folder that holds `db_path` is writable by the web server.
3. Open `https://your-site/dronewatch/register.php` and register a test
   station. The database is created on the first request.
4. Check that `https://your-site/dronewatch/lib.php`, `config.php` and
   `data/` all return 403 or 404.
5. On a station, put the key and `server = https://your-site/dronewatch` in
   `[share]`, then run `sudo python3 drone_watch.py --test-share`.

### nginx

nginx ignores `.htaccess`, so block the private files yourself:

```nginx
location /dronewatch/ {
    location ~ ^/dronewatch/(register|upload)\.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }
    return 404;
}
```

## Registration

`register.php` shows a form with email, station name and an agreement box.
On success the key (`dw_` and 40 hex characters) is shown once. With
`'verify_email' => true` in `config.php` it is emailed instead, which proves
the address is real; this needs a host where PHP `mail()` works.

Each email address can register once. Lost keys are reset by the server's
owner with `php admin.php reset-key EMAIL`. A hidden honeypot field and a
limit of 5 registrations per IP address per day keep out simple bots.

## Upload API

```
POST upload.php
Authorization: Bearer dw_...           (X-Api-Key: dw_... also works)
Content-Type: application/json

{"client": "drone_watch/1.2.0",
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
| `413` | Too many points or too large. |
| `429` | More than 120 uploads per key per hour (`Retry-After` header). |

An empty `points` list only checks the key; `--test-share` uses that.

## Admin

```
php admin.php list                 stations, uploads, last upload
php admin.php stats                totals and database size
php admin.php reset-key EMAIL      issue a new key (the old one stops working)
php admin.php disable EMAIL        refuse further uploads from that station
php admin.php enable EMAIL
```

Back up by copying the database file (or `sqlite3 db ".backup copy.db"`
while it is in use).
