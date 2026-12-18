<?php
// SPDX-License-Identifier: CC-BY-ND-4.0
// Copyright (c) 2026 Kianna Angelo and Jesper Angelo <kj@angelo.net>
// https://github.com/dkguru/DroneWatch
// Version 1.2.0, last updated 2026-12-18
//
// Command-line admin for the shared server (blocked from the web).
//   php admin.php list                 stations, uploads, last upload
//   php admin.php stats                totals
//   php admin.php reset-key EMAIL      issue a new key (the old one stops working)
//   php admin.php disable EMAIL        refuse further uploads from this station
//   php admin.php enable EMAIL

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
    default:
        fwrite(STDERR, "Usage: php admin.php list | stats | reset-key EMAIL | disable EMAIL | enable EMAIL\n");
        exit(1);
}
