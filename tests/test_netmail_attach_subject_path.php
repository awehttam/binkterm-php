#!/usr/bin/env php
<?php

/**
 * End-to-end check of netmail file attaches whose subject is a path (issue #545).
 *
 * Delivers one netmail per subject form through the real packet processor and
 * checks that the file is attached. Packets and received files live in a
 * private directory under data/, so the real inbound directory and any running
 * daemon are not involved. The database and file storage are the real ones.
 *
 * Usage: php tests/test_netmail_attach_subject_path.php <username> [--keep]
 *
 *   --keep  leave the netmails and attachments in place to view in the web UI
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/functions.php';

use BinktermPHP\BinkdProcessor;
use BinktermPHP\Binkp\Config\BinkpConfig;
use BinktermPHP\Binkp\InboundReceipts;
use BinktermPHP\Database;
use BinktermPHP\FileAreaManager;

const SENDER_NET = 1;
const SENDER_NODE = 2;
const SENDER_ADDRESS = '999:1/2';

function fail(string $message): void
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/** Write a one-message FTS-0001 packet from the fictitious sender. */
function writePacket(string $path, string $destAddress, string $toName, string $subject): void
{
    preg_match('/^(\d+):(\d+)\/(\d+)(?:\.(\d+))?/', $destAddress, $m) || fail("Bad address: {$destAddress}");
    [$zone, $net, $node, $point] = [(int)$m[1], (int)$m[2], (int)$m[3], (int)($m[4] ?? 0)];

    $header = pack('v12', SENDER_NODE, $node, (int)date('Y'), (int)date('n') - 1, (int)date('j'), 0, 0, 0, 0, 2, SENDER_NET, $net);
    $header .= str_repeat("\0", 10);              // product code, no password
    $header .= pack('vv', 999, $zone);            // zones
    $header = str_pad($header, 58, "\0");

    $body = "\x01INTL {$zone}:{$net}/{$node} " . SENDER_ADDRESS . "\r"
        . ($point ? "\x01TOPT {$point}\r" : '')
        . "\x01MSGID: " . SENDER_ADDRESS . ' ' . bin2hex(random_bytes(4)) . "\r"
        . "Test file attach for issue 545.\r";

    $message = pack('v7', 2, SENDER_NODE, $node, SENDER_NET, $net, 0x0011, 0) // private + file attach
        . date('d M y  H:i:s') . "\0"
        . substr($toName, 0, 35) . "\0"
        . "Attach Test\0"
        . $subject . "\0"
        . $body . "\0";

    file_put_contents($path, $header . $message . pack('v', 0));
}

$args = array_slice($argv, 1);
$keep = in_array('--keep', $args, true);
$args = array_values(array_diff($args, ['--keep']));
if (count($args) !== 1) {
    fail('Usage: php tests/test_netmail_attach_subject_path.php <username> [--keep]');
}

if (!FileAreaManager::isFeatureEnabled()) {
    fail('The file areas feature is disabled, so attachments are never stored.');
}

$db = Database::getInstance()->getPdo();
$stmt = $db->prepare(
    'SELECT u.id, u.username, u.real_name, us.forward_netmail_email
     FROM users u LEFT JOIN user_settings us ON us.user_id = u.id
     WHERE LOWER(u.username) = LOWER(?)'
);
$stmt->execute([$args[0]]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$user) {
    fail("No such user: {$args[0]}");
}

$destAddress = BinkpConfig::getInstance()->getSystemAddress();
if (!$destAddress) {
    fail('No system address is configured.');
}

$workDir = dirname(__DIR__) . '/data/attach_test_' . bin2hex(random_bytes(4));
mkdir($workDir, 0775, true) || fail("Cannot create {$workDir}");

$processor = new BinkdProcessor();
(new ReflectionProperty(BinkdProcessor::class, 'inboundPath'))->setValue($processor, $workDir);

// A user's FTN address takes priority over the name, so confirm who gets the mail
$recipient = (new ReflectionMethod(BinkdProcessor::class, 'findTargetUser'))
    ->invoke($processor, $destAddress, $user['username']);
if ((int)$recipient !== (int)$user['id']) {
    rmdir($workDir);
    fail("Netmail to {$destAddress} would go to user id " . ($recipient ?? 'none')
        . ", not {$user['username']}. Pass that user's username instead.");
}
if (!empty($user['forward_netmail_email'])) {
    echo "Note: {$user['username']} has netmail forwarding enabled and may receive email.\n";
}

$receipts = new InboundReceipts($workDir);
$forms = [
    'drive and directories' => 'C:\\DIR\\%s',
    'drive only'            => 'C:%s',
    'forward slashes'       => '/dir/%s',
    'bare name'             => '%s',
];
$failures = 0;

foreach ($forms as $label => $form) {
    $file = 'T' . strtoupper(bin2hex(random_bytes(3))) . '.DAT';
    $subject = sprintf($form, $file);
    $packet = bin2hex(random_bytes(4)) . '.pkt';
    $session = 'attach-test-' . bin2hex(random_bytes(4));

    file_put_contents("{$workDir}/{$file}", "attach test {$session}\n");
    writePacket("{$workDir}/{$packet}", $destAddress, $user['username'], $subject);
    foreach ([$file, $packet] as $name) {
        $receipts->record($name, "{$workDir}/{$name}", $name, SENDER_ADDRESS, true, $session);
    }

    $netmail = false;
    $attachment = false;
    try {
        $processor->processPacket("{$workDir}/{$packet}");

        $stmt = $db->prepare('SELECT id FROM netmail WHERE user_id = ? AND subject = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$user['id'], $subject]);
        $netmail = $stmt->fetchColumn();

        if ($netmail !== false) {
            $stmt = $db->prepare("SELECT id, filename, storage_path FROM files WHERE message_id = ? AND message_type = 'netmail'");
            $stmt->execute([$netmail]);
            $attachment = $stmt->fetch(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
        echo "  error: {$e->getMessage()}\n";
    }

    $passed = $attachment && $attachment['filename'] === $file && is_file($attachment['storage_path']);
    $failures += $passed ? 0 : 1;
    printf(
        "%s  %-22s %-24s %s\n",
        $passed ? 'PASS' : 'FAIL',
        $label,
        $subject,
        $netmail === false ? 'netmail not stored' : ($attachment ? "attached as {$attachment['filename']}" : 'no attachment')
    );

    if (!$keep) {
        if ($attachment) {
            (new FileAreaManager())->deleteFile((int)$attachment['id'], (int)$user['id'], true);
        }
        if ($netmail !== false) {
            $db->prepare('DELETE FROM netmail WHERE id = ?')->execute([$netmail]);
        }
        $db->prepare('DELETE FROM packets WHERE filename = ?')->execute([$packet]);
    }
}

// Remove the private directory, including anything a failed case left behind
foreach (array_merge(glob("{$workDir}/.receipts/*") ?: [], glob("{$workDir}/*") ?: []) as $path) {
    if (is_file($path)) {
        unlink($path);
    }
}
@rmdir("{$workDir}/.receipts");
rmdir($workDir);

echo $keep ? "\nKept: open {$user['username']}'s netmail to view them.\n" : "\nTest data removed.\n";
exit($failures ? 1 : 0);
