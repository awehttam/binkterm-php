<?php

namespace BinktermPHP\Binkp;

use BinktermPHP\Freq\FreqResponseRouter;

/**
 * Records which binkp peer delivered each file in the inbound directory, so a
 * netmail file attach can only claim a file sent by the same system that sent
 * the netmail (GHSA-59m8-5j37-x2jc).
 *
 * Receipts are JSON files in a ".receipts" subdirectory of inbound. Remote
 * filenames are reduced to their basename on receipt, so a peer cannot write
 * there.
 */
class InboundReceipts
{
    private const DIRECTORY = '.receipts';

    public function __construct(private string $inboundPath)
    {
    }

    /**
     * Record the delivery of a file.
     *
     * @param string $localName    Name the file has (or is about to have) in inbound
     * @param string $contentPath  Where the file's bytes are right now
     * @param string $originalName Name the peer sent it as
     * @param string $peer         Peer FTN address
     * @param bool   $secure       Whether the session was authenticated
     * @param string $sessionId    Identifier of the receiving session
     */
    public function record(
        string $localName,
        string $contentPath,
        string $originalName,
        string $peer,
        bool $secure,
        string $sessionId
    ): void {
        $this->write([
            'name'        => $localName,
            'original'    => $originalName,
            'peer'        => $peer,
            'secure'      => $secure,
            'session'     => $sessionId,
            'size'        => filesize($contentPath),
            'sha256'      => hash_file('sha256', $contentPath),
            'received_at' => time(),
        ]);
    }

    /**
     * Give a file unpacked from a bundle the same provenance as the bundle.
     *
     * @param array<string,mixed> $bundleReceipt
     */
    public function inherit(array $bundleReceipt, string $localName): void
    {
        $path = $this->inboundPath . '/' . $localName;
        $this->record(
            $localName,
            $path,
            $localName,
            (string)$bundleReceipt['peer'],
            (bool)$bundleReceipt['secure'],
            (string)$bundleReceipt['session']
        );
    }

    /**
     * Receipt for a file in inbound, or null if there is none or the file is no
     * longer the one that was recorded.
     *
     * @return array<string,mixed>|null
     */
    public function get(string $localName): ?array
    {
        $receiptPath = $this->receiptPath($localName);
        if (!is_file($receiptPath)) {
            return null;
        }

        $receipt = json_decode((string)file_get_contents($receiptPath), true);
        if (!is_array($receipt) || ($receipt['name'] ?? null) !== $localName) {
            return null;
        }

        $path = $this->inboundPath . '/' . $localName;
        clearstatcache(true, $path);
        if (!is_file($path)
            || filesize($path) !== $receipt['size']
            || hash_file('sha256', $path) !== $receipt['sha256']
        ) {
            return null;
        }

        return $receipt;
    }

    /**
     * Find the file a netmail file attach refers to.
     *
     * A file qualifies when it arrived in the same session as the packet, or
     * both arrived in authenticated sessions from the same address. A file from
     * the packet's own session is preferred (oldest first), otherwise the most
     * recently received one is used.
     *
     * @param array<string,mixed> $packetReceipt Receipt of the packet carrying the netmail
     * @param string              $requestedName Filename from the netmail subject
     * @return string|null Name of the file in inbound
     */
    public function findAttachment(array $packetReceipt, string $requestedName): ?string
    {
        $wanted = strtolower(self::sanitizeFilename($requestedName));
        $sameSession = [];
        $samePeer = [];

        foreach (glob($this->inboundPath . '/' . self::DIRECTORY . '/*.json') ?: [] as $receiptPath) {
            $stored = json_decode((string)file_get_contents($receiptPath), true);
            if (!is_array($stored)
                || strtolower(self::sanitizeFilename((string)($stored['original'] ?? ''))) !== $wanted
            ) {
                continue;
            }

            $receipt = $this->get((string)($stored['name'] ?? ''));
            if ($receipt === null || $this->isProtocolFile($receipt['name'])) {
                continue;
            }

            if ($receipt['session'] === $packetReceipt['session']) {
                $sameSession[$receipt['name']] = $receipt['received_at'];
            } elseif ($receipt['secure'] && $packetReceipt['secure']
                && $receipt['peer'] !== '' && $receipt['peer'] === $packetReceipt['peer']
            ) {
                $samePeer[$receipt['name']] = $receipt['received_at'];
            }
        }

        if ($sameSession) {
            asort($sameSession);
            return (string)array_key_first($sameSession);
        }
        if ($samePeer) {
            arsort($samePeer);
            return (string)array_key_first($samePeer);
        }

        return null;
    }

    public function remove(string $localName): void
    {
        $receiptPath = $this->receiptPath($localName);
        if (is_file($receiptPath)) {
            @unlink($receiptPath);
        }
    }

    /**
     * Delete receipts older than the given age. Age is used rather than the
     * file's presence because a packet in inbound/error/ can be retried later.
     */
    public function prune(int $maxAgeSeconds = 2592000): void
    {
        foreach (glob($this->inboundPath . '/' . self::DIRECTORY . '/*.json') ?: [] as $receiptPath) {
            $mtime = @filemtime($receiptPath);
            if ($mtime !== false && $mtime < time() - $maxAgeSeconds) {
                @unlink($receiptPath);
            }
        }
    }

    /**
     * File name named by a netmail file attach subject, which may be a full
     * path from the sending system. DOS separators and drive letters are
     * removed here because basename() only understands them on Windows.
     */
    public static function filenameFromSubject(string $subject): string
    {
        $name = basename(str_replace('\\', '/', trim($subject)));

        return preg_replace('/^[A-Za-z]:/', '', $name);
    }

    public static function sanitizeFilename(string $filename): string
    {
        return preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);
    }

    /**
     * Mail and file-echo traffic, which is never deliverable as an attachment
     * even to a netmail from the same peer: a hub's netmail can originate
     * anywhere behind it.
     */
    private function isProtocolFile(string $localName): bool
    {
        $extension = strtolower(pathinfo($localName, PATHINFO_EXTENSION));
        if ($extension === 'meta' || $extension === 'tmp') {
            return true;
        }
        if (preg_match('/^([0-9a-f]{8}\.(su|mo|tu|we|th|fr|sa)[0-9a-z]|.*\.(su|mo|tu|we|th|fr|sa)[0-9])$/i', $localName)) {
            return true;
        }
        if (FreqResponseRouter::isInfrastructureFile($localName, $this->inboundPath . '/' . $localName)) {
            return true;
        }

        // Data files still waiting for TIC processing
        $ticFiles = array_merge(
            glob($this->inboundPath . '/*.tic') ?: [],
            glob($this->inboundPath . '/*.TIC') ?: []
        );
        foreach ($ticFiles as $ticPath) {
            if (preg_match('/^File\s+(.+)$/im', (string)file_get_contents($ticPath), $matches)
                && strcasecmp(trim($matches[1]), $localName) === 0
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string,mixed> $receipt
     */
    private function write(array $receipt): void
    {
        $directory = $this->inboundPath . '/' . self::DIRECTORY;
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException("Cannot create receipt directory: {$directory}");
        }

        $json = json_encode($receipt, JSON_INVALID_UTF8_SUBSTITUTE);
        if (@file_put_contents($this->receiptPath($receipt['name']), $json, LOCK_EX) === false) {
            throw new \RuntimeException("Cannot write receipt for: {$receipt['name']}");
        }
    }

    private function receiptPath(string $localName): string
    {
        return $this->inboundPath . '/' . self::DIRECTORY . '/' . sha1($localName) . '.json';
    }
}
