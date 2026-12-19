<?php
// SPDX-License-Identifier: CC-BY-ND-4.0
// Copyright (c) 2026 Kianna Angelo and Jesper Angelo <kj@angelo.net>
// https://github.com/dkguru/DroneWatch
// Version 1.3.0, last updated 2026-12-18
//
// Command-line admin for the shared server (blocked from the web).
//   php admin.php list                 stations, uploads, last upload
//   php admin.php stats                totals
//   php admin.php reset-key EMAIL      issue a new key (the old one stops working)
//   php admin.php disable EMAIL        refuse further uploads from this station
//   php admin.php enable EMAIL
//   php admin.php purge EMAIL          delete every position that station uploaded
//   php admin.php check                look for unsafe settings

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';

[$cmd, $arg] = [$argv[1] ?? '', $argv[2] ?? ''];
$db = db();

function find(PDO $db, string $email): array
{
    $q = $db->prepare('SELECT * FROM accounts WHERE email = ?');
    $q->execute([$email]);
    $a = $q->fetch(PDO::FETCH_ASSOC);
    if (!$a) { fwrite(STDERR, "No station registered with $email\n"); exit(1); }
    return $a;
}

switch ($cmd) {
    case 'list':
        printf("%-4s %-32s %-24s %-10s %10s  %s\n", 'id', 'email', 'station', 'status', 'points', 'last upload (UTC)');
        foreach ($db->query('SELECT * FROM accounts ORDER BY id') as $a) {
            printf("%-4d %-32s %-24s %-10s %10d  %s\n", $a['id'], $a['email'], $a['station'],
                $a['disabled'] ? 'disabled' : 'active', $a['points'],
                $a['last_upload'] ? gmdate('Y-m-d H:i', $a['last_upload']) : '-');
        }
        break;
    case 'stats':
        $r = $db->query('SELECT COUNT(*) n, COUNT(DISTINCT uas_id) d, MIN(ts) a, MAX(ts) b FROM points')->fetch();
        printf("Stations: %d\nPoints:   %d\nDrones:   %d\nFrom:     %s\nTo:       %s\nDB size:  %.1f MB\n",
            $db->query('SELECT COUNT(*) FROM accounts')->fetchColumn(), $r['n'], $r['d'],
            $r['a'] ? gmdate('Y-m-d H:i', $r['a']) : '-', $r['b'] ? gmdate('Y-m-d H:i', $r['b']) : '-',
            filesize(settings()['db_path']) / 1048576);
        break;
    case 'reset-key':
        $a = find($db, $arg);
        $key = new_api_key();
        $db->prepare('UPDATE accounts SET key_hash = ? WHERE id = ?')->execute([key_hash($key), $a['id']]);
        echo "New key for {$a['email']}: $key\n";
        break;
    case 'disable':
    case 'enable':
        $a = find($db, $arg);
        $db->prepare('UPDATE accounts SET disabled = ? WHERE id = ?')->execute([$cmd === 'disable' ? 1 : 0, $a['id']]);
        echo "{$a['email']}: {$cmd}d\n";
        break;
    case 'purge':
        $a = find($db, $arg);
        $q = $db->prepare('DELETE FROM points WHERE account_id = ?');
        $q->execute([$a['id']]);
        $db->prepare('UPDATE accounts SET points = 0 WHERE id = ?')->execute([$a['id']]);
        echo "Deleted {$q->rowCount()} positions from {$a['email']}. Run 'php admin.php disable {$a['email']}' to stop new ones.\n";
        break;
    case 'check':
        $cfg = settings();
        $ok = true;
        $warn = function (string $m) use (&$ok) { $ok = false; echo "WARNING: $m\n"; };
        if (!is_file(__DIR__ . '/config.php')) $warn('no config.php; using built-in defaults');
        $dbp = $cfg['db_path'];
        if (str_starts_with(realpath(dirname($dbp)) ?: dirname($dbp), __DIR__)) {
            $warn("the database ($dbp) is inside the code folder, which is probably inside the web root");
        }
        $perm = @fileperms($dbp);
        if ($perm !== false && ($perm & 0o077)) $warn(sprintf('database file permissions are %o; 600 is safer', $perm & 0o777));
        if (!$cfg['require_https']) $warn('require_https is off: keys can travel unencrypted');
        if ($cfg['db_in_web_root_ok']) $warn('db_in_web_root_ok is on: only safe on Apache with the .htaccess files');
        if (!is_file(__DIR__ . '/.htaccess')) $warn('.htaccess is missing (fine on nginx if you block everything but register.php and upload.php)');
        if ($ok) echo "No problems found. Also open lib.php, config.php and admin.php in a browser: each must give 403 or 404.\n";
        break;
    default:
        fwrite(STDERR, "Usage: php admin.php list | stats | check | reset-key EMAIL | disable EMAIL | enable EMAIL | purge EMAIL\n");
        exit(1);
}
