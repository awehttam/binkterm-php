#!/usr/bin/env php
<?php

chdir(__DIR__);

// Packet processing script - run this via cron or as a service

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/functions.php';

use BinktermPHP\BinkdProcessor;
use BinktermPHP\Binkp\Config\BinkpConfig;
use BinktermPHP\Binkp\InboundReceipts;
use BinktermPHP\Binkp\Logger;
use BinktermPHP\Config;
use BinktermPHP\Database;
use BinktermPHP\FileAreaManager;
use BinktermPHP\Hub\HubFanout;
use BinktermPHP\TicFileGenerator;
use BinktermPHP\TicFileProcessor;

// Initialize database
Database::getInstance();

$logger = new Logger(
    Config::getLogPath('packets.log'),
    Config::env('PROCESS_PACKETS_LOG_LEVEL', 'INFO'),
    true
);

// Ensure only one instance runs at a time
$lockFile = __DIR__ . '/../data/run/process_packets.lock';
if (!is_dir(dirname($lockFile))) {
    mkdir(dirname($lockFile), 0755, true);
}
error_clear_last();
$lockFh = @fopen($lockFile, 'c');
if ($lockFh === false) {
    $reason = error_get_last()['message'] ?? 'Unknown filesystem error';
    $logger->error("Cannot open/create packet processor lock {$lockFile}: {$reason}. Check the execution user's write permissions.");
    exit(1);
}
if (!flock($lockFh, LOCK_EX | LOCK_NB, $wouldBlock)) {
    fclose($lockFh);
    if ($wouldBlock) {
        $logger->warning('Another instance of process_packets.php is already running. Exiting.');
        exit(0);
    }
    $logger->error("Cannot acquire packet processor lock {$lockFile}: flock failed without contention.");
    exit(1);
}

/**
 * Process TIC files from inbound directory.
 */
function processInboundTicFiles(TicFileProcessor $ticProcessor, Logger $logger): int
{
    $inboundPath = __DIR__ . '/../data/inbound';
    $processedCount = 0;

    // Find all .tic files (both lowercase and uppercase)
    $ticFiles = array_merge(
        glob($inboundPath . '/*.tic') ?: [],
        glob($inboundPath . '/*.TIC') ?: []
    );
    if (!$ticFiles || count($ticFiles) === 0) {
        return 0;
    }

    foreach ($ticFiles as $ticPath) {
        $ticFilename = basename($ticPath);

        // Determine data filename (TIC usually references filename without .tic)
        // Read first few lines to get the File field
        $ticContent = file_get_contents($ticPath);
        if (preg_match('/^File\s+(.+)$/im', $ticContent, $matches)) {
            $dataFilename = trim($matches[1]);
            $dataPath = $inboundPath . '/' . $dataFilename;

            if (file_exists($dataPath)) {
                // Both TIC and data file exist - process them
                $logger->info("Processing TIC: $ticFilename -> $dataFilename");

                $result = $ticProcessor->processTicFile($ticPath, $dataPath);

                if ($result['success']) {
                    // Done straight away, before another file can arrive under the data file's name
                    $receipts = new InboundReceipts(BinkpConfig::getInstance()->getInboundPath());
                    $receipts->remove($dataFilename);
                    $receipts->remove($ticFilename);

                    $logger->info("  OK Stored in area: {$result['area']} (file_id={$result['file_id']})");

                    if (isset($result['duplicate']) && $result['duplicate']) {
                        $logger->warning("  WARN Duplicate file (skipped)");
                    } else {
                        // Fan out to subscribed hub node downlinks/points, and relay
                        // onward to the file area's configured uplink(s), unless it
                        // came from that uplink or is already in its Seenby trail
                        // (docs/proposals/HubPointSystemJuly2026.md Phase 4).
                        try {
                            (new HubFanout())->fanoutFile((int)$result['file_id']);
                        } catch (\Throwable $e) {
                            $logger->error("Failed to fan out inbound TIC file to hub node subscribers: " . $e->getMessage());
                        }

                        try {
                            $fileAreaManager = new FileAreaManager();
                            $fileRecord = $fileAreaManager->getFileById((int)$result['file_id']);
                            $fileAreaRecord = $fileRecord ? $fileAreaManager->getFileAreaById((int)$fileRecord['file_area_id']) : null;
                            if ($fileRecord && $fileAreaRecord) {
                                $ticGenerator = new TicFileGenerator();
                                $createdTics = $ticGenerator->createTicFilesForUplinks($fileRecord, $fileAreaRecord);
                                if (count($createdTics) > 0) {
                                    $logger->info("  Relayed inbound TIC file to " . count($createdTics) . " uplink(s)");
                                }
                            }
                        } catch (\Throwable $e) {
                            $logger->error("Failed to relay inbound TIC file to uplinks: " . $e->getMessage());
                        }
                    }

                    // Clean up TIC file (data file was cleaned up by processor)
                    unlink($ticPath);
                    $processedCount++;
                } else {
                    $errMsg  = $result['error']      ?? 'unknown error';
                    $errCode = $result['error_code'] ?? '';
                    $logger->error("[TIC] FAILED {$ticFilename}/{$dataFilename}: [{$errCode}] {$errMsg}");

                    // Move failed TIC to .failed directory for manual review
                    $failedDir = $inboundPath . '/.failed';
                    if (!is_dir($failedDir)) {
                        mkdir($failedDir, 0755, true);
                    }
                    rename($ticPath, $failedDir . '/' . $ticFilename);
                    if (file_exists($dataPath)) {
                        rename($dataPath, $failedDir . '/' . $dataFilename);
                    }
                }
            } else {
                // TIC exists but data file missing - will be retried next run
                $logger->warning("TIC file without data file: $ticFilename (waiting for $dataFilename)");
            }
        } else {
            $logger->error("Invalid TIC file (no File field): $ticFilename");
            unlink($ticPath);
        }
    }

    return $processedCount;
}

// Create processors
$processor    = new BinkdProcessor();
$ticProcessor = new TicFileProcessor();

try {
    $logger->info('Starting packet processing...');

    // Process inbound packets
    $processed = $processor->processInboundPackets();
    $logger->info("Processed {$processed} inbound packets");

    // Process TIC files (if feature is enabled)
    if (\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
        $ticProcessed = processInboundTicFiles($ticProcessor, $logger);
        if ($ticProcessed > 0) {
            $logger->info("Processed {$ticProcessed} TIC files");
        }
    }

    // Clean up old packet records (older than 6 months)
    $cleaned = $processor->cleanupOldPackets();
    if ($cleaned) {
        $logger->info("Cleaned up {$cleaned} old packet records");
    }

    // Delete stale unprocessed files only when explicitly enabled in .env.
    // Default behavior is to quarantine them in data/inbound/unprocessed/.
    $deleteUnprocessedFiles = filter_var(
        (string) Config::env('BINKP_DELETE_UNPROCESSED_FILES', 'false'),
        FILTER_VALIDATE_BOOLEAN
    );

    // Handle stale unrecognized/unprocessed files in inbound.
    // TIC files are left in place because they may still be waiting for their data file.
    $inboundPath    = __DIR__ . '/../data/inbound';
    $unprocessedDir = $inboundPath . '/unprocessed';
    $leftover       = array_filter(glob($inboundPath . '/*') ?: [], 'is_file');
    $staleCutoff    = time() - 86400;

    if (!$deleteUnprocessedFiles && !is_dir($unprocessedDir)) {
        mkdir($unprocessedDir, 0755, true);
    }

    foreach ($leftover as $file) {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if ($ext === 'tic') {
            continue; // Leave TIC files — they may still be waiting for their data file
        }
        if ($ext === 'tmp') {
            // Being received by a binkp session, unless untouched for a day
            if ((int)@filemtime($file) < $staleCutoff) {
                @unlink($file);
            }
            continue;
        }

        $mtime = @filemtime($file);
        if ($mtime === false || $mtime > $staleCutoff) {
            continue;
        }

        if (!$deleteUnprocessedFiles) {
            $dest = $unprocessedDir . '/' . basename($file);
            if (rename($file, $dest)) {
                $logger->info('Moved stale unprocessed file to unprocessed/: ' . basename($file));
            }
            continue;
        }

        if (unlink($file)) {
            $logger->info('Deleted stale unprocessed file: ' . basename($file));
        }
    }

    (new InboundReceipts(BinkpConfig::getInstance()->getInboundPath()))->prune();

    // TODO: Process outbound queue (send pending messages)

    $logger->info('Packet processing completed');
} catch (Exception $e) {
    $logger->error('Error: ' . $e->getMessage());
    flock($lockFh, LOCK_UN);
    fclose($lockFh);
    exit(1);
}

flock($lockFh, LOCK_UN);
fclose($lockFh);
