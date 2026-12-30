#!/usr/bin/env php
<?php

/*
 * Known Attacker List Updater
 *
 * Downloads NetAPI's compromised IP list (https://netapi.com/compromised-ips/,
 * CC BY 4.0) and refreshes the known_attacker_ips cache table used by the
 * registration screening feature. Addresses not seen in the current download
 * are pruned.
 *
 * Normally invoked automatically by scripts/binkp_scheduler.php on a 6-hour
 * interval; can also be run by hand.
 *
 * Usage: php scripts/update_known_attacker_list.php [--verbose]
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/functions.php';

use BinktermPHP\Database;
use BinktermPHP\Net\KnownAttackerListUpdater;

$verbose = in_array('--verbose', $argv, true) || in_array('-v', $argv, true);

$db = Database::getInstance()->getPdo();
$logger = getServerLogger();

$updater = new KnownAttackerListUpdater($db, static function (string $msg) use ($verbose) {
    if ($verbose) {
        echo $msg . "\n";
    }
});

$result = $updater->run();

if ($result['status'] === 'ok') {
    $logger->info(sprintf(
        'update_known_attacker_list: refreshed known_attacker_ips (%d current, %d pruned)',
        $result['total'],
        $result['pruned']
    ));
    exit(0);
}

$logger->error('update_known_attacker_list: ' . ($result['error'] ?? 'unknown error'));
fwrite(STDERR, 'Known attacker list update failed: ' . ($result['error'] ?? 'unknown error') . "\n");
exit(1);
