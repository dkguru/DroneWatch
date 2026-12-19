<?php
// SPDX-License-Identifier: CC-BY-ND-4.0
// Copyright (c) 2026 Kianna Angelo and Jesper Angelo <kj@angelo.net>
// https://github.com/dkguru/DroneWatch
// Version 1.3.0, last updated 2026-12-18
//
// Service 1: register a Drone Watch station and get an API key.
// GET shows the form, POST creates the account. The key is shown once (or
// emailed, with 'verify_email' => true) and only its hash is stored.

declare(strict_types=1);
require __DIR__ . '/lib.php';

$cfg = settings();
$turnstile = $cfg['turnstile_site_key'] !== '' && $cfg['turnstile_secret'] !== '';
$ts_origin = 'https://challenges.cloudflare.com';
start_request('text/html; charset=utf-8',
    "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"
    . ($turnstile ? "; script-src $ts_origin; frame-src $ts_origin; connect-src $ts_origin" : ''));

/** Optional Cloudflare Turnstile check ("are you a person"), when configured. */
function turnstile_ok(string $token): bool
{
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'timeout' => 10, 'ignore_errors' => true,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => http_build_query(['secret' => settings()['turnstile_secret'],
                                       'response' => $token, 'remoteip' => client_ip()]),
    ]]);
    $r = @file_get_contents('https://challenges.cloudflare.com/turnstile/v0/siteverify', false, $ctx);
    $j = is_string($r) ? json_decode($r, true) : null;
    return is_array($j) && ($j['success'] ?? false) === true;
}

/** Browsers send Origin on form posts; a post from another site is refused. */
function same_origin(): bool
{
    $site = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
    if ($site !== '') return $site === 'same-origin' || $site === 'none';   // modern browsers say it directly
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '' || $origin === 'null') return true;   // older browsers; the form token still applies
    $u = parse_url($origin);
    $host = ($u['host'] ?? '') . (isset($u['port']) ? ':' . $u['port'] : '');
    return $host !== '' && strcasecmp($host, (string)($_SERVER['HTTP_HOST'] ?? '')) === 0;
}

function send_key_mail(string $to, string $subject, string $body): bool
{
    $from = settings()['mail_from'];
    $headers = ['Content-Type' => 'text/plain; charset=utf-8'];
    if ($from !== '' && !preg_match('/[\r\n]/', $from)) $headers['From'] = $from;
    return mail($to, $subject, $body, $headers);
}

$error = '';
$key = '';
$mailed = false;
$email = '';
$station = '';

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, POST');
    fail(405, 'method not allowed');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $str = fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    $email = trim($str('email'));
    $station = trim($str('station'));
    $why = $str('dw_hp_x') !== '' ? 'honeypot filled' : (!form_token_ok($str('token')) ? 'bad or stale token'
         : (!same_origin() ? 'cross-site origin' : ''));
    if ($why !== '') {
        error_log("dronewatch-shared: registration refused ($why) from " . client_ip());
        // Bot (honeypot filled, too fast, stale or forged form) or a form posted from another site.
        $error = 'The form expired or could not be checked. Please reload the page and try again.';
    } elseif (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($station) > 160 || !preg_match('/^[^\p{C}<>]{0,40}$/u', $station)) {
        $error = 'The station name can be up to 40 characters, without < or >.';
    } elseif ($str('agree') !== '1') {
        $error = 'Please tick the box to agree that the flight data you upload is shared publicly.';
    } elseif (!rate_ok('register', client_ip(), (int)$cfg['registrations_per_ip_per_day'], 86400)
              || !rate_ok('register-all', '*', (int)$cfg['registrations_per_day'], 86400)) {
        $error = 'Too many registrations right now. Please try again tomorrow.';
    } elseif ($turnstile && !turnstile_ok($str('cf-turnstile-response'))) {
        $error = 'The "are you a person" check failed. Please try again.';
    } else {
        $new = new_api_key();
        try {
            db()->prepare('INSERT INTO accounts (email, station, key_hash, created, created_ip) VALUES (?,?,?,?,?)')
                ->execute([$email, $station, key_hash($new), time(), client_ip()]);
            if ($cfg['verify_email']) {
                $body = "Your Drone Watch API key:\n\n    $new\n\n"
                      . "Put it in the [share] section of your drone_watch.conf:\n\n"
                      . "    [share]\n    enabled = yes\n    api_key = $new\n\n"
                      . "Then restart the scanner. Keep the key private: anyone with it can upload as you.\n";
                $mailed = send_key_mail($email, $cfg['site_name'] . ': your API key', $body);
                if (!$mailed) {
                    db()->prepare('DELETE FROM accounts WHERE email = ?')->execute([$email]);
                    $error = 'We could not send the email. Please try again later.';
                }
            } else {
                $key = $new;
            }
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE') && $cfg['verify_email']) {
                // Same answer as a new registration, so the page never reveals who is registered.
                send_key_mail($email, $cfg['site_name'] . ': already registered',
                    "Someone (hopefully you) tried to register this address again. It already has an API key.\n"
                    . "If you lost it, ask the site owner to reset it. If this wasn't you, ignore this email.\n");
                $mailed = true;
            } elseif (str_contains($e->getMessage(), 'UNIQUE')) {
                $error = 'This email address cannot be registered again. If you lost your key, ask the site owner to reset it.';
            } else {
                error_log('register: ' . $e->getMessage());
                $error = 'Something went wrong on our side. Please try again later.';
            }
        }
    }
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($cfg['site_name']) ?>: register</title>
<style>
  body { font: 16px/1.5 system-ui, sans-serif; background: #0d1417; color: #e4ecea; margin: 0; }
  main { max-width: 560px; margin: 40px auto; padding: 0 20px; }
  h1 { font-size: 22px; margin-bottom: 4px; }
  p.sub { color: #8fa3a0; margin-top: 0; }
  label { display: block; margin-top: 16px; font-weight: 600; }
  input[type=email], input[type=text] { width: 100%; box-sizing: border-box; padding: 10px; margin-top: 4px;
    border: 1px solid #2f3f42; border-radius: 6px; background: #142024; color: inherit; font-size: 16px; }
  .check { display: flex; gap: 10px; font-weight: normal; align-items: flex-start; }
  .check input { margin-top: 5px; }
  button { margin-top: 20px; padding: 10px 20px; border: 0; border-radius: 6px; background: #3fb68b;
    color: #0d1417; font-weight: 700; font-size: 16px; cursor: pointer; }
  .hp { position: absolute; left: -9999px; }
  .err { background: #4a1f22; border: 1px solid #a3424a; padding: 10px 14px; border-radius: 6px; }
  .ok { background: #173a2e; border: 1px solid #3fb68b; padding: 14px; border-radius: 6px; }
  code, pre { font-family: ui-monospace, Consolas, monospace; }
  pre { background: #142024; padding: 12px; border-radius: 6px; overflow-x: auto; user-select: all; }
  small { color: #8fa3a0; }
</style>
</head>
<body><main>
<h1><?= h($cfg['site_name']) ?></h1>
<p class="sub">Register your Drone Watch station to share the drone flights it records. <a href="map.php">See the map of shared flights</a>.</p>

<?php if ($key): ?>
  <div class="ok">
    <strong>Your station is registered.</strong> This is your API key. Copy it now: it is shown only once
    and we store only a scrambled copy.
    <pre><?= h($key) ?></pre>
    Add it to your <code>drone_watch.conf</code> and restart the scanner:
    <pre>[share]
enabled = yes
api_key = <?= h($key) ?></pre>
    Keep the key private. Anyone who has it can upload data as your station.
  </div>
<?php elseif ($mailed): ?>
  <div class="ok"><strong>Check your email.</strong> We sent an email to <?= h($email) ?> with what to do next.</div>
<?php else: ?>
  <?php if ($error): ?><p class="err"><?= h($error) ?></p><?php endif; ?>
  <p>What gets shared: each drone's Remote ID, type and maker, and its flight path (position, height,
    speed and heading, with the time). <strong>Never</strong> the pilot or takeoff location, the operator ID,
    your home location or anything else about your station.</p>
  <form method="post" autocomplete="off">
    <label for="email">Email address</label>
    <input type="email" id="email" name="email" required maxlength="254" value="<?= h($email) ?>">
    <small>Only used to contact you about your station. Never shown to others.</small>

    <label for="station">Station name (optional)</label>
    <input type="text" id="station" name="station" maxlength="40" value="<?= h($station) ?>"
           placeholder="e.g. West Linn backyard">

    <input type="hidden" name="token" value="<?= h(form_token()) ?>">
    <div class="hp" aria-hidden="true">
      <label for="dw_hp_x">Leave this empty</label>
      <input type="text" id="dw_hp_x" name="dw_hp_x" tabindex="-1" autocomplete="off"
             data-lpignore="true" data-1p-ignore data-bwignore data-form-type="other">
    </div>

    <label class="check"><input type="checkbox" name="agree" value="1" required>
      I agree that the drone flight data my station uploads is shared publicly with other users.</label>

<?php if ($turnstile): ?>
    <div class="cf-turnstile" data-sitekey="<?= h($cfg['turnstile_site_key']) ?>" data-theme="dark" style="margin-top:16px"></div>
    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
<?php endif; ?>
    <button type="submit">Get my API key</button>
  </form>
<?php endif; ?>
</main></body>
</html>
