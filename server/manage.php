<?php
// SPDX-License-Identifier: CC-BY-ND-4.0
// Copyright (c) 2026 Kianna Angelo and Jesper Angelo <kj@angelo.net>
// https://github.com/dkguru/DroneWatch
// Version 1.3.0, last updated 2026-12-18
//
// Web admin for the shared server, reachable only over Tailscale.
// `tailscale serve` passes requests to a web server that listens on 127.0.0.1
// only, and adds a Tailscale-User-Login header with the signed-in user. This
// page answers 404 unless the request comes from 127.0.0.1 and that user is
// listed in admin_logins in config.php. The public site never routes to it.

declare(strict_types=1);

require __DIR__ . '/lib.php';

$login = strtolower(trim((string)($_SERVER['HTTP_TAILSCALE_USER_LOGIN'] ?? '')));
$allowed = array_map('strtolower', (array)(settings()['admin_logins'] ?? []));
if (PHP_SAPI === 'cli' || !is_local_request() || $login === '' || !in_array($login, $allowed, true)) {
    http_response_code(404);
    exit;
}

start_request('text/html; charset=utf-8',
    "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$db = db();
$token = hash_hmac('sha256', "admin|$login", server_secret());
$msg = '';
$newKey = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $site = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin');
    if (!hash_equals($token, (string)($_POST['token'] ?? '')) || !in_array($site, ['same-origin', 'none'], true)) {
        fail(403, 'form could not be checked; reload the page');
    }
    $id = (int)($_POST['id'] ?? 0);
    $q = $db->prepare('SELECT * FROM accounts WHERE id = ?');
    $q->execute([$id]);
    $a = $q->fetch(PDO::FETCH_ASSOC);
    $action = (string)($_POST['action'] ?? '');
    if (!$a) {
        $msg = 'No such station.';
    } elseif ($action === 'reset-key') {
        $newKey = new_api_key();
        $db->prepare('UPDATE accounts SET key_hash = ? WHERE id = ?')->execute([key_hash($newKey), $id]);
        $msg = "New key for {$a['email']} (the old one no longer works). Copy it now, it is shown only once:";
    } elseif ($action === 'disable' || $action === 'enable') {
        $db->prepare('UPDATE accounts SET disabled = ? WHERE id = ?')->execute([$action === 'disable' ? 1 : 0, $id]);
        $msg = "{$a['email']}: {$action}d.";
    } elseif ($action === 'purge') {
        if (($_POST['confirm'] ?? '') !== 'yes') {
            $msg = 'Tick "really delete" to delete a station\'s positions.';
        } else {
            $d = $db->prepare('DELETE FROM points WHERE account_id = ?');
            $d->execute([$id]);
            $db->prepare('UPDATE accounts SET points = 0 WHERE id = ?')->execute([$id]);
            $msg = "Deleted {$d->rowCount()} positions from {$a['email']}.";
        }
    } else {
        $msg = 'Unknown action.';
    }
    error_log("dronewatch-shared: admin $login: $action station $id");
}

$r = $db->query('SELECT COUNT(*) n, COUNT(DISTINCT uas_id) d, MIN(ts) a, MAX(ts) b FROM points')->fetch();
$stations = $db->query('SELECT * FROM accounts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$size = filesize(settings()['db_path']) / 1048576;
$t = fn($ts) => $ts ? gmdate('Y-m-d H:i', (int)$ts) : '-';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Drone Watch shared server: admin</title>
<style>
  body { font: 15px/1.45 system-ui, sans-serif; margin: 0; background: #0d1117; color: #e6edf3; }
  main { max-width: 1100px; margin: 0 auto; padding: 24px; }
  h1 { font-size: 22px; margin: 0 0 4px; } .sub { color: #8b949e; margin: 0 0 20px; }
  .stats { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 20px; }
  .stat { background: #161b22; border: 1px solid #30363d; border-radius: 8px; padding: 10px 14px; min-width: 120px; }
  .stat b { display: block; font-size: 20px; } .stat span { color: #8b949e; font-size: 13px; }
  table { width: 100%; border-collapse: collapse; background: #161b22; border: 1px solid #30363d; border-radius: 8px; }
  th, td { text-align: left; padding: 8px 10px; border-bottom: 1px solid #30363d; vertical-align: middle; }
  th { color: #8b949e; font-weight: 600; font-size: 13px; }
  td.num { text-align: right; font-variant-numeric: tabular-nums; }
  form { display: inline-block; margin: 2px 4px 2px 0; }
  button { background: #21262d; color: #e6edf3; border: 1px solid #30363d; border-radius: 6px; padding: 4px 10px; cursor: pointer; font: inherit; font-size: 13px; }
  button:hover { border-color: #8b949e; } button.danger { color: #ff7b72; }
  .msg { background: #12261e; border: 1px solid #2ea043; border-radius: 8px; padding: 10px 14px; margin-bottom: 16px; }
  code { background: #0d1117; border: 1px solid #30363d; padding: 2px 6px; border-radius: 4px; user-select: all; }
  .off { color: #ff7b72; } .on { color: #3fb950; } small { color: #8b949e; }
</style>
</head>
<body>
<main>
  <h1>Drone Watch shared server</h1>
  <p class="sub">Admin, signed in on Tailscale as <?= h($login) ?>. Times are UTC.</p>
  <?php if ($msg): ?><div class="msg"><?= h($msg) ?><?php if ($newKey): ?><br><code><?= h($newKey) ?></code><?php endif; ?></div><?php endif; ?>
  <div class="stats">
    <div class="stat"><b><?= count($stations) ?></b><span>stations</span></div>
    <div class="stat"><b><?= number_format((int)$r['n']) ?></b><span>positions</span></div>
    <div class="stat"><b><?= number_format((int)$r['d']) ?></b><span>drones</span></div>
    <div class="stat"><b><?= h($t($r['a'])) ?></b><span>first position</span></div>
    <div class="stat"><b><?= h($t($r['b'])) ?></b><span>last position</span></div>
    <div class="stat"><b><?= sprintf('%.1f MB', $size) ?></b><span>database</span></div>
  </div>
  <table>
    <tr><th>ID</th><th>Email</th><th>Station</th><th>Status</th><th class="num">Positions</th><th>Registered</th><th>Last upload</th><th>Actions</th></tr>
    <?php if (!$stations): ?><tr><td colspan="8"><small>No stations registered yet.</small></td></tr><?php endif; ?>
    <?php foreach ($stations as $a): ?>
    <tr>
      <td><?= (int)$a['id'] ?></td>
      <td><?= h($a['email']) ?></td>
      <td><?= h($a['station']) ?></td>
      <td class="<?= $a['disabled'] ? 'off' : 'on' ?>"><?= $a['disabled'] ? 'disabled' : 'active' ?></td>
      <td class="num"><?= number_format((int)$a['points']) ?></td>
      <td><?= h($t($a['created'] ?? null)) ?></td>
      <td><?= h($t($a['last_upload'])) ?></td>
      <td>
        <form method="post"><input type="hidden" name="token" value="<?= h($token) ?>"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
          <button name="action" value="reset-key">New key</button></form>
        <form method="post"><input type="hidden" name="token" value="<?= h($token) ?>"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
          <button name="action" value="<?= $a['disabled'] ? 'enable' : 'disable' ?>"><?= $a['disabled'] ? 'Enable' : 'Disable' ?></button></form>
        <form method="post"><input type="hidden" name="token" value="<?= h($token) ?>"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
          <label><input type="checkbox" name="confirm" value="yes"> <small>really delete</small></label>
          <button name="action" value="purge" class="danger">Delete positions</button></form>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
</main>
</body>
</html>
