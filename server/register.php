<?php
// SPDX-License-Identifier: CC-BY-ND-4.0
// Copyright (c) 2026 Kianna Angelo and Jesper Angelo <kj@angelo.net>
// https://github.com/dkguru/DroneWatch
// Version 1.2.0, last updated 2026-12-18
//
// Service 1: register a Drone Watch station and get an API key.
// GET shows the form, POST creates the account. The key is shown once (or
// emailed, with 'verify_email' => true) and only its hash is stored.

require __DIR__ . '/lib.php';

header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'");
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$cfg = settings();
$error = '';
$key = '';
$mailed = false;
$email = '';
$station = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim((string)($_POST['email'] ?? ''));
    $station = trim((string)($_POST['station'] ?? ''));
    if (($_POST['website'] ?? '') !== '') {
        $error = 'Registration failed.';                       // honeypot field filled in: a bot
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        $error = 'Please enter a valid email address.';
    } elseif (!preg_match('/^[^\x00-\x1f\x7f]{0,40}$/u', $station)) {
        $error = 'The station name can be up to 40 characters.';
    } elseif (empty($_POST['agree'])) {
        $error = 'Please tick the box to agree that the flight data you upload is shared publicly.';
    } elseif (!rate_ok('register', client_ip(), (int)$cfg['registrations_per_ip_per_day'], 86400)) {
        $error = 'Too many registrations from your address today. Please try again tomorrow.';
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
                $headers = $cfg['mail_from'] ? ['From' => $cfg['mail_from']] : [];
                $mailed = mail($email, $cfg['site_name'] . ': your API key', $body, $headers);
                if (!$mailed) {
                    db()->prepare('DELETE FROM accounts WHERE email = ?')->execute([$email]);
                    $error = 'We could not send the email. Please try again later.';
                }
            } else {
                $key = $new;
            }
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE')) {
                $error = 'That email address is already registered. If you lost your key, ask the site owner to reset it.';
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
<p class="sub">Register your Drone Watch station to share the drone flights it records.</p>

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
  <div class="ok"><strong>Check your email.</strong> We sent your API key to <?= h($email) ?>.</div>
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

    <div class="hp" aria-hidden="true">
      <label for="website">Leave this empty</label>
      <input type="text" id="website" name="website" tabindex="-1">
    </div>

    <label class="check"><input type="checkbox" name="agree" value="1" required>
      I agree that the drone flight data my station uploads is shared publicly with other users.</label>

    <button type="submit">Get my API key</button>
  </form>
<?php endif; ?>
</main></body>
</html>
