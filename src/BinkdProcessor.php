<?php

/*
 * Copright Matthew Asham and BinktermPHP Contributors
 * 
 * Redistribution and use in source and binary forms, with or without modification, are permitted provided that the 
 * following conditions are met:
 * 
 * Redistributions of source code must retain the above copyright notice, this list of conditions and the following disclaimer.
 * Redistributions in binary form must reproduce the above copyright notice, this list of conditions and the following disclaimer in the documentation and/or other materials provided with the distribution.
 * Neither the name of the copyright holder nor the names of its contributors may be used to endorse or promote products derived from this software without specific prior written permission.
 * THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS" AND ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE IMPLIED WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE ARE DISCLAIMED. IN NO EVENT SHALL THE COPYRIGHT HOLDER OR CONTRIBUTORS BE LIABLE FOR ANY DIRECT, INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR CONSEQUENTIAL DAMAGES (INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR SERVICES; LOSS OF USE, DATA, OR PROFITS; OR BUSINESS INTERRUPTION) HOWEVER CAUSED AND ON ANY THEORY OF LIABILITY, WHETHER IN CONTRACT, STRICT LIABILITY, OR TORT (INCLUDING NEGLIGENCE OR OTHERWISE) ARISING IN ANY WAY OUT OF THE USE OF THIS SOFTWARE, EVEN IF ADVISED OF THE POSSIBILITY OF SUCH DAMAGE
 * 
 */


namespace BinktermPHP;

use BinktermPHP\Binkp\InboundReceipts;
use BinktermPHP\Binkp\Config\BinkpConfig;
use BinktermPHP\Binkp\Logger;
use BinktermPHP\Version;

class BinkdProcessor
{
    private $db;
    private $inboundPath;

    /** @var array<string,mixed>|null Delivery receipt of the packet being processed */
    private ?array $packetReceipt = null;

    /** @var array<string,mixed>|null Delivery receipt of the bundle being unpacked */
    private ?array $bundleReceipt = null;

    private $outboundPath;
    private $config;
    private Logger $logger;

    /**
     * When set, this UTC timestamp string is used as date_received on all inserted
     * echomail and netmail rows instead of the database DEFAULT (NOW()).
     * Format: 'YYYY-MM-DD HH:MM:SS' UTC.
     */
    public ?string $receivedDateOverride = null;

    /**
     * When true, use the fixed-width FTS-0001 field parser that correctly handles
     * both zero-padded (spec-compliant) and non-padded mailers.
     * When false (default), use the original null-terminated parser.
     */
    public bool $useFixedWidthParser = false;

    /**
     * When true (default), run the gap-detect parser in shadow mode alongside
     * the null-terminated parser. Differences are logged but the null-terminated
     * parser's results are used for import. Set to false once the gap-detect
     * parser is promoted to production via useGapDetectParser.
     */
    public bool $shadowGapDetectParser = true;

    /**
     * When true, use the gap-detect parser for import instead of null-terminated.
     * Enable this once shadow mode confirms the parsers agree on all packets.
     */
    public bool $useGapDetectParser = false;

    public function __construct()
    {
        $this->db = Database::getInstance()->getPdo();
        $this->config = BinkpConfig::getInstance();
        $this->inboundPath = $this->config->getInboundPath();
        $this->outboundPath = $this->config->getOutboundPath();
        $this->logger = new Logger(Config::getLogPath('packets.log'), 'INFO', false);
    }

    /**
     * Log a message to the packets log file
     */
    private function log(string $message): void
    {
        $this->logger->info($message);
    }

    public function processInboundPackets()
    {
        $processed = 0;
        //$this->log("[BINKD] Starting packet processing - inbound path: " . $this->inboundPath);

        // Process individual packet files (both lowercase and uppercase)
        $pktFiles = array_merge(
            glob($this->inboundPath . '/*.pkt') ?: [],
            glob($this->inboundPath . '/*.PKT') ?: []
        );
        foreach ($pktFiles as $file) {
            try {
                if ($this->processPacket($file)) {
                    $processed++;
                    // Removed while the packet still holds its name, so this
                    // cannot delete the receipt of a newly received namesake
                    (new InboundReceipts($this->inboundPath))->remove(basename($file));
                    $this->handleProcessedPacket($file);
                }
            } catch (\Exception $e) {
                $this->logPacketError($file, $e->getMessage());
                $this->moveToErrorDir($file);
            }
        }
        
        // Process compressed bundles (various formats)
        // Include both lowercase and uppercase patterns for case-sensitive filesystems
        // Only match FTN day-of-week bundle extensions — these are unambiguously
        // packet bundles. Generic archive extensions (.zip, .arc, .arj, .lzh, .rar)
        // are intentionally excluded because they may be regular file attachments.
        $bundlePatterns = [
            '/*.su?',    // Sunday bundles: .su0, .su1, etc.
            '/*.mo?',    // Monday bundles: .mo0, .mo1, etc.
            '/*.tu?',    // Tuesday bundles: .tu0, .tu1, etc.
            '/*.we?',    // Wednesday bundles: .we0, .we1, etc.
            '/*.th?',    // Thursday bundles: .th0, .th1, etc.
            '/*.fr?',    // Friday bundles: .fr0, .fr1, etc.
            '/*.sa?',    // Saturday bundles: .sa0, .sa1, etc.
            '/*.SU?',    // Sunday bundles (uppercase)
            '/*.MO?',    // Monday bundles (uppercase)
            '/*.TU?',    // Tuesday bundles (uppercase)
            '/*.WE?',    // Wednesday bundles (uppercase)
            '/*.TH?',    // Thursday bundles (uppercase)
            '/*.FR?',    // Friday bundles (uppercase)
            '/*.SA?',    // Saturday bundles (uppercase)
        ];
        
        foreach ($bundlePatterns as $pattern) {
            $bundleFiles = glob($this->inboundPath . $pattern);
            if ($bundleFiles && count($bundleFiles) > 0) {
                $this->log("[BINKD] Found " . count($bundleFiles) . " files matching pattern: " . $pattern);
            }
            foreach ($bundleFiles as $file) {
                try {
                    $this->log("[BINKD] Processing bundle: " . basename($file));
                    $extractedCount = $this->processBundle($file);
                    if ($extractedCount > 0) {
                        $this->log("[BINKD] Extracted $extractedCount packets from bundle");
                        $processed += $extractedCount;
                        (new InboundReceipts($this->inboundPath))->remove(basename($file));
                        $this->handleProcessedPacket($file);
                    } else {
                        $this->log("[BINKD] Bundle was empty or contained no processable packets");
                    }
                } catch (\Exception $e) {
                    $this->log("[BINKD] ERROR processing bundle: " . $e->getMessage());
                    $this->logPacketError($file, $e->getMessage());
                    $this->moveToErrorDir($file);
                }
            }
        }
        
        return $processed;
    }

    public function processPacket($filename)
    {
        $packetName = basename($filename);
        $this->logPacket($filename, 'IN', 'pending');
        $this->loadPacketReceipt($filename);

        // Check for metadata file indicating insecure session
        $metadataFile = $filename . '.meta';
        $isInsecureSession = false;
        $remoteAddress = null;

        if (file_exists($metadataFile)) {
            $raw = file_get_contents($metadataFile);
            $metadata = $raw !== false ? json_decode($raw, true) : null;

            if (is_array($metadata) && json_last_error() === JSON_ERROR_NONE) {
                $isInsecureSession = $metadata['insecure_session'] ?? false;
                $remoteAddress = $metadata['remote_address'] ?? null;

                if ($isInsecureSession) {
                    $this->log("[BINKD] Packet $packetName received via INSECURE session from $remoteAddress");
                }
            } else {
                $this->log("[BINKD] Metadata parse failed for $packetName");
            }

            // Clean up metadata file
            @unlink($metadataFile);
        }

        $handle = null;
        try {
            $handle = fopen($filename, 'rb');
            if (!$handle) {
                $error = "Cannot open packet file: $packetName";
                $this->log("[BINKD] $error");
                throw new \Exception($error);
            }

            // Read packet header (58 bytes)
            $header = fread($handle, 58);
            if (strlen($header) < 58) {
                $error = "Invalid packet header in $packetName: only " . strlen($header) . " bytes read, expected 58";
                $this->log("[BINKD] $error");
                throw new \Exception($error);
            }
            $binkpConfig = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();

            try {
                $packetInfo = $this->parsePacketHeader($header);
                $packetInfo['packet_name'] = $packetName;
                $origAddress = $packetInfo['origZone'] . ':' . $packetInfo['origNet'] . '/' . $packetInfo['origNode'];
                $destAddress = $packetInfo['destZone'] . ':' . $packetInfo['destNet'] . '/' . $packetInfo['destNode'];

                $this->log("[BINKD] Processing packet $packetName from $origAddress to $destAddress");

                // Validate packet password if one is configured for this uplink
                $expectedPktPassword = $binkpConfig->getPktPasswordForAddress($origAddress);
                if ($expectedPktPassword !== '') {
                    $incomingPktPassword = $packetInfo['pkt_password'] ?? '';
                    if (!hash_equals(strtolower($expectedPktPassword), strtolower($incomingPktPassword))) {
                        $error = "Packet password mismatch for $packetName from $origAddress — rejecting packet";
                        $this->log("[BINKD] SECURITY: $error");
                        throw new \Exception($error);
                    }
                    $this->log("[BINKD] Packet password verified for $origAddress");
                }
            } catch (\Exception $e) {
                $error = "Failed to parse packet header for $packetName: " . $e->getMessage();
                $this->log("[BINKD] $error");
                throw new \Exception($error);
            }

            // Process messages in packet
            $messageCount      = 0;
            $failedMessages    = 0;
            $echomailRejected  = false;
            $hasUndeliverable  = false;

            while (!feof($handle)) {
                try {
                    $message = $this->readMessage($handle, $packetInfo);

                    if ($message) {
                        // Security check: reject echomail from insecure sessions unless the
                        // sending node is a configured uplink with allow_insecure_echomail enabled.
                        if ($isInsecureSession && !$this->isNetmailMessage($message, true)) {
                            $nodeAddress = $metadata['node_address'] ?? ($metadata['remote_address'] ?? '');
                            if (!$nodeAddress || !$this->config->uplinkAllowsInsecureEchomail($nodeAddress)) {
                                $echomailRejected = true;
                                $this->log("[BINKD] SECURITY: Rejecting echomail from insecure session - packet $packetName (node: $nodeAddress)");
                                break; // Stop processing this packet
                            }
                            $this->log("[BINKD] Allowing echomail from insecure session for trusted uplink $nodeAddress - packet $packetName");
                        }

                        $msgUndeliverable = false;
                        $this->storeMessage($message, $packetInfo, $isInsecureSession, $msgUndeliverable);
                        $hasUndeliverable = $hasUndeliverable || $msgUndeliverable;
                        $messageCount++;
                    }
                } catch (\Exception $e) {
                    $failedMessages++;
                    $this->log("[BINKD] Failed to process message #" . ($messageCount + $failedMessages) . " in $packetName: " . $e->getMessage());
                    // Continue processing other messages
                }
            }

            // If echomail was rejected, throw error to move packet to error dir
            if ($echomailRejected) {
                $error = "Packet $packetName rejected: echomail not allowed from insecure sessions";
                $this->log("[BINKD] $error");
                $this->logPacket($filename, 'IN', 'error');
                throw new \Exception($error);
            }

            // Preserve a copy of the original packet if any message was undeliverable
            if ($hasUndeliverable) {
                $baseDir      = dirname(__DIR__);
                $undeliverDir = $baseDir . '/data/undeliverable';
                if (!is_dir($undeliverDir)) {
                    @mkdir($undeliverDir, 0755, true);
                }
                $dest = $undeliverDir . '/' . date('Ymd_His') . '_' . $packetName;
                if (@copy($filename, $dest)) {
                    $this->log("[BINKD] Undeliverable packet preserved to: data/undeliverable/" . basename($dest));
                } else {
                    $this->log("[BINKD] WARNING: Could not preserve undeliverable packet $packetName");
                }
            }

            $this->log("[BINKD] Packet $packetName processed: $messageCount messages stored, $failedMessages failed");
            $this->logPacket($filename, 'IN', 'processed');
            
            // Return true even if some messages failed, as long as the packet was readable
            return true;
            
        } catch (\Exception $e) {
            $error = "Packet processing failed for $packetName: " . $e->getMessage();
            $this->log("[BINKD] $error");
            $this->logPacket($filename, 'IN', 'error');
            throw $e;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    /**
     * Process a kept/archived packet file for reimport purposes.
     * Unlike processPacket(), this method skips password validation and insecure-session
     * checks — kept packets have already been received and verified. Duplicate messages
     * are silently skipped by the existing MSGID check in storeEchomail/storeNetmail.
     *
     * Set $this->receivedDateOverride before calling to stamp date_received on imported rows.
     *
     * @return array{imported:int,skipped_duplicate:int,failed:int}
     */
    public function processKeptPacket(string $filename): array
    {
        $packetName = basename($filename);
        $this->log("[RESCAN] Processing kept packet $packetName");

        // Kept packets have no delivery receipt, so they claim no attachments
        $this->packetReceipt = null;

        $handle = fopen($filename, 'rb');
        if (!$handle) {
            throw new \RuntimeException("Cannot open packet file: $filename");
        }

        $header = fread($handle, 58);
        if (strlen($header) < 58) {
            fclose($handle);
            throw new \RuntimeException("Packet header too short in $packetName");
        }

        $packetInfo = $this->parsePacketHeader($header);
        $packetInfo['packet_name'] = $packetName;

        $imported = 0;
        $failed   = 0;

        while (!feof($handle)) {
            try {
                $message = $this->readMessage($handle, $packetInfo);
                if (!$message) {
                    continue;
                }
                $undeliverable = false;
                $this->storeMessage($message, $packetInfo, false, $undeliverable);
                $imported++;
            } catch (\Exception $e) {
                $failed++;
                $this->log("[RESCAN] Failed to process message in $packetName: " . $e->getMessage());
            }
        }

        fclose($handle);
        $this->log("[RESCAN] $packetName: $imported imported, $failed failed");

        return ['imported' => $imported, 'failed' => $failed];
    }

    /**
     * Note who delivered a packet. Packets unpacked from a bundle take the
     * bundle's receipt.
     */
    private function loadPacketReceipt(string $filename): void
    {
        $this->packetReceipt = $this->bundleReceipt;

        if ($this->packetReceipt === null && realpath(dirname($filename)) === realpath($this->inboundPath)) {
            $this->packetReceipt = (new InboundReceipts($this->inboundPath))->get(basename($filename));
        }
    }

    private function parsePacketHeader($header)
    {
        // Basic FTS-0001 packet header parsing (58 bytes)
        if (strlen($header) < 58) {
            throw new \Exception('Packet header too short: ' . strlen($header) . ' bytes');
        }
        //xdebug_break();
        // Parse first 24 bytes: standard FTS-0001 header
        $data = unpack('vorigNode/vdestNode/vyear/vmonth/vday/vhour/vminute/vsecond/vbaud/vpacketVersion/vorigNet/vdestNet', substr($header, 0, 24));
        
        if ($data === false) {
            throw new \Exception('Failed to parse packet header');
        }
        
        // Try to extract zone information from extended headers
        $origZone = 1; // Default to zone 1
        $destZone = 1; // Default to zone 1
        
        if (strlen($header) >= 58) {
            // Try FSC-39 (Type-2e) format first: origZone at offset 0x22 (34), destZone at 0x24 (36)
            if (strlen($header) >= 38) {
                $zoneData = unpack('vorigZone/vdestZone', substr($header, 34, 4));
                if ($zoneData && $zoneData['origZone'] > 0 && $zoneData['destZone'] > 0) {
                    $origZone = $zoneData['origZone'];
                    $destZone = $zoneData['destZone'];
                }
                // If FSC-39 zones are zero, try FSC-48 (Type-2+) format: origZone at 0x2E (46), destZone at 0x30 (48)
                elseif (strlen($header) >= 50) {
                    $zoneData = unpack('vorigZone/vdestZone', substr($header, 46, 4));
                    if ($zoneData && $zoneData['origZone'] > 0 && $zoneData['destZone'] > 0) {
                        $origZone = $zoneData['origZone'];
                        $destZone = $zoneData['destZone'];
                    }
                }
            }
        } else {
            $this->log("FUNKY!  ".__FILE__.":".__LINE__);
            echo __FILE__.":".__LINE__;
            echo "funky";exit;
        }

        // Extract 8-byte packet password (bytes 26-33), null-terminated
        $pktPassword = rtrim(substr($header, 26, 8), "\0");

        return [
            'origNode'    => $data['origNode'],
            'destNode'    => $data['destNode'],
            'origNet'     => $data['origNet'],
            'destNet'     => $data['destNet'],
            'origZone'    => $origZone,
            'destZone'    => $destZone,
            'year'        => $data['year'],
            'month'       => $data['month'],
            'day'         => $data['day'],
            'hour'        => $data['hour'],
            'minute'      => $data['minute'],
            'second'      => $data['second'],
            'pkt_password' => $pktPassword,
        ];
    }

    private function readMessage($handle, $packetInfo = null)
    {
        // Read message header (2 bytes message type)
        $msgType = fread($handle, 2);
        if (strlen($msgType) < 2) {
            return null;
        }
        
        $type = unpack('v', $msgType)[1];
        if ($type === 0) {
            // Normal end-of-packet marker
            return null;
        }
        if ($type !== 2) {
            $offset = ftell($handle) - 2;
            $this->log(sprintf(
                '[BINKD] Unexpected message type 0x%04X at offset %d in packet %s — stopping packet analysis',
                $type,
                $offset,
                $packetInfo['packet_name'] ?? 'unknown'
            ), 'WARNING');
            return null;
        }

        // Read message structure (12 bytes)
        $msgHeader = fread($handle, 12);
        if (strlen($msgHeader) < 12) {
            return null;
        }
        
        // Parse message header
        $header = unpack('vorigNode/vdestNode/vorigNet/vdestNet/vattr/vcost', $msgHeader);
        
        // Read header string fields and message body.
        $preFieldsPos = ftell($handle);

        if ($this->useGapDetectParser) {
            // Gap-detect parser: null-terminated reads + padding skip when gap is all zeros.
            [$dateTimeRaw, $toNameRaw, $fromNameRaw, $subjectRaw] = $this->readMessageFieldsGapDetect($handle);
        } elseif ($this->useFixedWidthParser) {
            // Fixed-width parser (experimental, not validated for production).
            $dateTimeRaw = $this->readFixedStringRaw($handle, 20);
            $toNameRaw   = $this->readFixedStringRaw($handle, 36);
            $fromNameRaw = $this->readFixedStringRaw($handle, 36);
            $subjectRaw  = $this->readFixedStringRaw($handle, 72);
        } else {
            // Original null-terminated parser (production default).
            $dateTimeRaw = $this->readNullStringRaw($handle);
            $toNameRaw   = $this->readNullStringRaw($handle);
            $fromNameRaw = $this->readNullStringRaw($handle);
            $subjectRaw  = $this->readNullStringRaw($handle);
        }

        // Read message text until null terminator
        $messageTextRaw = '';
        while (($char = fread($handle, 1)) !== false && ord($char) !== 0) {
            $messageTextRaw .= $char;
        }
        $postBodyPos = ftell($handle);

        // Shadow mode: run gap-detect parser on the same bytes and compare.
        // Differences are logged but do not affect what gets imported.
        if (!$this->useGapDetectParser && $this->shadowGapDetectParser) {
            fseek($handle, $preFieldsPos);
            [$shDateTime, $shToName, $shFromName, $shSubject] = $this->readMessageFieldsGapDetect($handle);
            $shBodyRaw = '';
            while (($char = fread($handle, 1)) !== false && ord($char) !== 0) {
                $shBodyRaw .= $char;
            }
            fseek($handle, $postBodyPos);

            $extractMsgid = function (string $body): string {
                foreach (preg_split('/[\r\n]+/', $body) as $line) {
                    if (str_starts_with($line, "\x01MSGID:")) {
                        return trim(substr($line, 7));
                    }
                }
                return '';
            };

            $diffs = [];
            if ($shDateTime !== $dateTimeRaw) $diffs[] = 'dateTime: old=' . json_encode($dateTimeRaw) . ' new=' . json_encode($shDateTime);
            if ($shToName   !== $toNameRaw)   $diffs[] = 'toName: old='   . json_encode($toNameRaw)   . ' new=' . json_encode($shToName);
            if ($shFromName !== $fromNameRaw) $diffs[] = 'fromName: old=' . json_encode($fromNameRaw) . ' new=' . json_encode($shFromName);
            if ($shSubject  !== $subjectRaw)  $diffs[] = 'subject: old='  . json_encode($subjectRaw)  . ' new=' . json_encode($shSubject);

            $oldMsgid = $extractMsgid($messageTextRaw);
            $newMsgid = $extractMsgid($shBodyRaw);
            if ($oldMsgid !== $newMsgid) $diffs[] = 'msgid: old=' . json_encode($oldMsgid) . ' new=' . json_encode($newMsgid);

            if (!empty($diffs)) {
                $pkt = $packetInfo['packet_name'] ?? 'unknown';
                $this->log(sprintf('[BINKD] Parser shadow diff in %s at offset %d:', $pkt, $preFieldsPos), 'WARNING');
                foreach ($diffs as $diff) {
                    $this->log('  ' . $diff, 'WARNING');
                }
            }
        }

        // CHRS is authoritative. When it is absent, prefer explicit area/network
        // defaults before falling back to the historical guess order.
        $packetDomain = $this->resolvePacketDomain($packetInfo);
        $rawEchoareaTag = $this->extractRawEchoareaTag($messageTextRaw);
        $detectedEncoding = $this->extractChrsKludge($messageTextRaw);
        $preferredEncoding = $detectedEncoding ?? $this->resolveMissingChrsCharset($packetDomain, $rawEchoareaTag);

        $decodedMessage = \BinktermPHP\MessageCharsetConverter::decodeToUtf8WithCharset($messageTextRaw, $preferredEncoding);
        $effectiveEncoding = $decodedMessage['charset'];
        $messageText = $decodedMessage['text'];

        // Apply the same chosen charset to the header fields from the same packet.
        $dateTime = $this->convertToUtf8($dateTimeRaw, $effectiveEncoding);
        $toName = $this->convertToUtf8($toNameRaw, $effectiveEncoding);
        $fromName = $this->convertToUtf8($fromNameRaw, $effectiveEncoding);
        $subject = $this->convertToUtf8($subjectRaw, $effectiveEncoding);

        // Use packet zone information as fallback if not available in message header
        $origZone = $packetInfo['origZone'] ?? 1;
        $destZone = $packetInfo['destZone'] ?? 1;
        $origPoint = 0;
        $destPoint = 0;


        // Parse INTL kludge line for correct zone information in netmail
        //if (($header['attr'] & 0x0001) && strpos($messageText, "\x01INTL") !== false) {
        $destNet = $header['destNet'];
        $destNode = $header['destNode'];
        $origNet = $header['origNet'];
        $origNode = $header['origNode'];

        if (strpos($messageText, "\x01INTL") !== false) {
            $lines = explode("\n", $messageText);
            foreach ($lines as $line) {
                if (strpos($line, "\x01INTL") !== false) {
                    // INTL format: \x01INTL dest_zone:net/node.point orig_zone:net/node.point
                    $res=preg_match('/\x01INTL\s+(\d+):(\d+)\/(\d+)(?:\.(\d+))?\s+(\d+):(\d+)\/(\d+)(?:\.(\d+))?/', $line, $matches);
                    if ($res) {
                        // Extract ALL address components from INTL kludge (not just zone and point)
                        $destZone = (int)$matches[1];
                        $destNet = (int)$matches[2];
                        $destNode = (int)$matches[3];
                        $destPoint = isset($matches[4]) && $matches[4] !== '' ? (int)$matches[4] : 0;
                        $origZone = (int)$matches[5];
                        $origNet = (int)$matches[6];
                        $origNode = (int)$matches[7];
                        $origPoint = isset($matches[8]) && $matches[8] !== '' ? (int)$matches[8] : 0;
                        $this->log("[BINKD] Found INTL kludge: dest $destZone:$destNet/$destNode" . ($destPoint ? ".$destPoint" : "") . ", orig $origZone:$origNet/$origNode" . ($origPoint ? ".$origPoint" : ""));
                        break;
                    }
                }
            }
        }

        // FMPT/TOPT kludges provide point information when INTL lacks it (or isn't present)
        if (strpos($messageText, "\x01FMPT") !== false || strpos($messageText, "\x01TOPT") !== false || strpos($messageText, "\x01FOPT") !== false) {
            $lines = explode("\n", $messageText);
            foreach ($lines as $line) {
                if ($origPoint === 0 && preg_match('/\x01(?:FMPT|FOPT)\s+(\d+)/', $line, $matches)) {
                    $origPoint = (int)$matches[1];
                    $this->log("[BINKD] Found FMPT/FOPT kludge: orig point $origPoint");
                }
                if ($destPoint === 0 && preg_match('/\x01TOPT\s+(\d+)/', $line, $matches)) {
                    $destPoint = (int)$matches[1];
                    $this->log("[BINKD] Found TOPT kludge: dest point $destPoint");
                }
                if ($origPoint > 0 && $destPoint > 0) {
                    break;
                }
            }
        }

        // When a point is identified via FMPT but origNode=0 in the message header,
        // some FTN software (e.g. Synchronet) encodes boss net/node in the PACKET
        // header rather than the message header or an INTL kludge (which is often
        // omitted for intra-zone mail). Fall back to the packet-level boss address.
        if ($origPoint > 0 && $origNode === 0) {
            $packetOrigNet  = (int)($packetInfo['origNet']  ?? 0);
            $packetOrigNode = (int)($packetInfo['origNode'] ?? 0);
            if ($packetOrigNet > 0 || $packetOrigNode > 0) {
                $origNet  = $packetOrigNet;
                $origNode = $packetOrigNode;
                $this->log("[BINKD] Point mail with origNode=0 in message header — using packet boss address: {$origZone}:{$origNet}/{$origNode}.{$origPoint}");
            }
        }

        $origAddr = $origZone . ':' . $origNet . '/' . $origNode;
        if ($origPoint > 0) {
            $origAddr .= '.' . $origPoint;
        }
        $binkpConfig = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();
        // Prefer the message author's network when it can be resolved.
        // Echomail authors may be outside the configured uplink route, however,
        // so retain the packet's known network domain as the fallback.
        $domain = $binkpConfig->getDomainByAddress($origAddr) ?: $packetDomain;

        $destAddr = $destZone . ':' . $destNet . '/' . $destNode;
        if ($destPoint > 0) {
            $destAddr .= '.' . $destPoint;
        }

        $ret =  [
            'domain'=>$domain,
            'origAddr' => $origAddr,
            'destAddr' => $destAddr, 
            'fromName' => trim($fromName),
            'toName' => trim($toName),
            'subject' => trim($subject),
            'dateTime' => trim($dateTime),
            'text' => $messageText,
            'textRaw' => $messageTextRaw ?? null,
            'detectedEncoding' => $effectiveEncoding,
            'attributes' => $header['attr']
        ];

        return $ret;
    }

    private function readNullString($handle, $maxLen, $encoding = null)
    {
        $string = '';
        $count = 0;
        
        while ($count < $maxLen) {
            $char = fread($handle, 1);
            if ($char === false || ord($char) === 0) {
                break;
            }
            $string .= $char;
            $count++;
        }
        
        // Convert from detected/default encoding to UTF-8 for database storage
        return $this->convertToUtf8($string, $encoding);
    }

    /**
     * Read an FTN fixed-size string field, handling both spec-compliant (zero-padded)
     * and non-compliant (bare null-terminated) mailers.
     *
     * Reads byte-by-byte until a null terminator, then peeks ahead and skips any
     * consecutive zero bytes up to the field boundary. This correctly handles:
     * - Non-padded mailers: null found early, no zeros follow → stop immediately.
     * - Padded mailers: null found early, zeros follow to field end → skip padding.
     * - Full-width strings: null at position $len-1 → nothing extra to skip.
     *
     * Sets $paddingSkipped to true if zero-padding bytes were consumed.
     */
    private function readNullStringRaw($handle): string
    {
        $string = '';
        while (($char = fread($handle, 1)) !== false && $char !== '' && ord($char) !== 0) {
            $string .= $char;
        }
        return $string;
    }

    /**
     * Read all four FTS-0001 fixed-size string fields using gap-detection.
     *
     * Each field is read null-terminated. After all four fields are consumed,
     * the total bytes read is compared to the expected 164-byte block
     * (20+36+36+72). If the gap bytes are all zeros they are padding from a
     * spec-compliant mailer and are consumed. If any byte is non-zero the gap
     * bytes belong to the message body (non-padded mailer) and are left in the
     * stream.
     *
     * @return array{string, string, string, string} [dateTime, toName, fromName, subject]
     */
    private function readMessageFieldsGapDetect($handle): array
    {
        $prePos = ftell($handle);

        $dateTime = $this->readNullStringRaw($handle);
        $toName   = $this->readNullStringRaw($handle);
        $fromName = $this->readNullStringRaw($handle);
        $subject  = $this->readNullStringRaw($handle);

        $consumed = ftell($handle) - $prePos;
        $expected = 20 + 36 + 36 + 72; // 164
        $gap      = $expected - $consumed;

        if ($gap > 0) {
            $gapBytes = fread($handle, $gap);
            if ($gapBytes !== false && ltrim($gapBytes, "\0") !== '') {
                // Non-zero bytes in gap — body content, not padding; seek back
                fseek($handle, -strlen($gapBytes), SEEK_CUR);
            }
            // All zeros — padding from spec-compliant mailer, consumed correctly
        }

        return [$dateTime, $toName, $fromName, $subject];
    }

    private function readFixedStringRaw($handle, int $len): string
    {
        $raw = fread($handle, $len);
        if ($raw === false || $raw === '') {
            return '';
        }

        $pos = strpos($raw, "\0");
        if ($pos === false) {
            // No null found — string fills the entire field width
            return $raw;
        }

        // If any byte after the null is non-zero, those bytes belong to the
        // next field (non-padded mailer) — seek back so they are read correctly.
        $afterNull = substr($raw, $pos + 1);
        if ($afterNull !== '' && ltrim($afterNull, "\0") !== '') {
            fseek($handle, -strlen($afterNull), SEEK_CUR);
        }
        // If all bytes after the null are zero, they are padding — already consumed.

        return substr($raw, 0, $pos);
    }

    private function convertToUtf8($string, $preferredEncoding = null)
    {
        return \BinktermPHP\MessageCharsetConverter::decodeToUtf8WithCharset(
            (string)$string,
            is_string($preferredEncoding) ? $preferredEncoding : null
        )['text'];
    }

    private function splitFtnLines(string $text): array
    {
        $normalized = str_replace("\r\n", "\n", $text);
        $normalized = str_replace("\r", "\n", $normalized);
        return explode("\n", $normalized);
    }

    private function normalizeDetectedEncoding(?string $encoding, ?string $rawBody = null): ?string
    {
        return ArtFormatDetector::normalizeDetectedEncoding($encoding, $rawBody);
    }

    /**
     * Extract character encoding from CHRS kludge line
     * CHRS format: "CHRS: <charset> <level>"
     * Example: "CHRS: CP866 2" or "CHRS: UTF-8 4"
     * 
     * @param string $messageText The raw message text
     * @return string|null The detected encoding or null if no CHRS kludge found
     */
    private function extractChrsKludge($messageText)
    {
        // Normalize line endings for consistent parsing
        $messageText = str_replace("\r\n", "\n", $messageText);
        $messageText = str_replace("\r", "\n", $messageText);
        
        $lines = explode("\n", $messageText);
        
        foreach ($lines as $line) {
            // Look for CHRS kludge line (starts with \x01CHRS: or plain CHRS:)
            if (preg_match('/^(?:\x01)?CHRS:\s*([A-Za-z0-9\-]+)(?:\s+\d+)?/', trim($line), $matches)) {
                $charset = strtoupper(trim($matches[1]));
                
                // Map common CHRS values to iconv/mbstring compatible encoding names
                $encodingMap = [
                    'IBMPC' => 'CP437',
                    'IBM437' => 'CP437',
                    'CP437' => 'CP437',
                    'CP850' => 'CP850', 
                    'CP852' => 'CP852',
                    'CP866' => 'CP866',
                    'CP1250' => 'Windows-1250',
                    'CP1251' => 'Windows-1251',
                    'CP1252' => 'Windows-1252',
                    'ISO-8859-1' => 'ISO-8859-1',
                    'ISO-8859-2' => 'ISO-8859-2',
                    'ISO-8859-5' => 'ISO-8859-5',
                    'UTF-8' => 'UTF-8',
                    'KOI8-R' => 'KOI8-R',
                    'KOI8-U' => 'KOI8-U'
                ];
                
                $encoding = $encodingMap[$charset] ?? $charset;
                //$this->log("[BINKD] Found CHRS kludge: $charset -> using encoding: $encoding");
                return $encoding;
            }
        }
        
        return null; // No CHRS kludge found
    }

    private function resolvePacketDomain(?array $packetInfo): ?string
    {
        if ($packetInfo === null) {
            return null;
        }

        $origZone = (int)($packetInfo['origZone'] ?? 0);
        $origNet = (int)($packetInfo['origNet'] ?? 0);
        $origNode = (int)($packetInfo['origNode'] ?? 0);
        if ($origZone <= 0 || ($origNet <= 0 && $origNode <= 0)) {
            return null;
        }

        $address = $origZone . ':' . $origNet . '/' . $origNode;
        try {
            $config = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();

            // An incoming packet from a configured uplink has an authoritative
            // domain regardless of which outbound routing patterns it serves.
            $uplink = $config->getUplinkByAddress($address);
            if ($uplink !== null && !empty($uplink['domain'])) {
                return $uplink['domain'];
            }

            return $config->getDomainByAddress($address) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function extractRawEchoareaTag(string $messageTextRaw): ?string
    {
        foreach ($this->splitFtnLines($messageTextRaw) as $index => $line) {
            if ($index !== 0 || !str_starts_with($line, 'AREA:')) {
                continue;
            }

            $areaLine = trim(substr($line, 5));
            $parts = preg_split('/[\s\x01-\x1F]+/', $areaLine);
            $tag = strtoupper(trim((string)($parts[0] ?? '')));
            return $tag !== '' ? $tag : null;
        }

        return null;
    }

    private function resolveMissingChrsCharset(?string $domain, ?string $echoareaTag): ?string
    {
        if ($echoareaTag !== null && $domain !== null && $domain !== '') {
            $stmt = $this->db->prepare("
                SELECT missing_chrs_charset
                FROM echoareas
                WHERE UPPER(tag) = UPPER(?)
                  AND LOWER(COALESCE(domain, '')) = LOWER(?)
                LIMIT 1
            ");
            $stmt->execute([$echoareaTag, $domain]);
            $charset = \BinktermPHP\MessageCharsetConverter::normalizeSupportedCharset($stmt->fetchColumn());
            if ($charset !== null) {
                return $charset;
            }
        }

        if ($domain !== null && $domain !== '') {
            $network = (new \BinktermPHP\NetworkManager($this->db))->getByDomain($domain);
            $charset = \BinktermPHP\MessageCharsetConverter::normalizeSupportedCharset($network['missing_chrs_charset'] ?? null);
            if ($charset !== null) {
                return $charset;
            }
        }

        return null;
    }

    private function storeMessage($message, $packetInfo = null, $isInsecureSession = false, bool &$undeliverable = false)
    {
        // Determine if this is netmail or echomail based on FidoNet standards
        // Use comprehensive detection that works with raw message text
        $isNetmail = $this->isNetmailMessage($message, true);

        if ($isNetmail) {
            $this->storeNetmail($message, $packetInfo, $isInsecureSession, $undeliverable);
        } else {
            $this->storeEchomail($message, $packetInfo, $message['domain']);
        }
    }

    /**
     * Determine if a message is netmail or echomail based on FidoNet standards
     * This function examines the raw message text before any processing
     *
     * @param array $message The message array with 'text', 'attributes', 'toName', etc.
     * @param bool $isIncomingPacket Whether this message came from an incoming FTN packet
     * @return bool true if netmail, false if echomail
     */
    private function isNetmailMessage($message, bool $isIncomingPacket = false)
    {
        // These checks are only reliable for externally-received packets.
        // Internally-composed netmail may lack the Private attribute or have no toName set.
        if ($isIncomingPacket) {
            // Echomail broadcast: toName is "All" AND Private bit (0x0001) is not set.
            // A real person named "All" receiving legitimate netmail would have the Private bit set.
            $toName = $message['toName'] ?? '';
            $privateFlag = ($message['attributes'] ?? 0) & 0x0001;
            if (strcasecmp($toName, 'All') === 0 && !$privateFlag) {
                return false; // Echomail broadcast without proper AREA:/SEEN-BY: headers
            }
        }

        $messageText = $message['text'] ?? '';

        // Normalize line endings for consistent parsing
        $messageText = str_replace("\r\n", "\n", $messageText);
        $messageText = str_replace("\r", "\n", $messageText);

        $lines = explode("\n", $messageText);
        if (empty($lines)) {
            // Empty message - default to netmail for safety
            return true;
        }

        $firstLine = trim($lines[0]);

        // Primary check: Echomail ALWAYS has AREA: as the first line
        if (strpos($firstLine, 'AREA:') === 0) {
            return false; // This is echomail
        }

        // Secondary check: scan entire message for AREA: line
        // Handles malformed echomail where AREA: is not exactly the first line
        foreach ($lines as $line) {
            if (strpos(trim($line), 'AREA:') === 0) {
                return false; // Found AREA: line, this is echomail
            }
        }

        // Tertiary check: SEEN-BY and PATH lines appear at the end of echomail,
        // after the message body (with or without SOH prefix depending on software)
        foreach ($lines as $line) {
            $trimmed = trim($line);
            // Strip SOH prefix if present
            if (strlen($trimmed) > 0 && ord($trimmed[0]) === 0x01) {
                $trimmed = substr($trimmed, 1);
            }
            if (strpos($trimmed, 'SEEN-BY:') === 0 || strpos($trimmed, 'PATH:') === 0) {
                return false; // This is echomail
            }
        }

        // Final fallback: If no clear indicators, assume netmail
        // In FidoNet, when in doubt, treat as netmail for security/privacy
        return true;
    }

    private function hasAreaKludgeLine($messageText)
    {
        // Normalize line endings and check first line for AREA: kludge
        $messageText = str_replace("\r\n", "\n", $messageText);
        $messageText = str_replace("\r", "\n", $messageText);
        
        $lines = explode("\n", $messageText);
        if (empty($lines)) {
            return false;
        }
        
        $firstLine = trim($lines[0]);
        return strpos($firstLine, 'AREA:') === 0;
    }

    private function storeNetmail($message, $packetInfo = null, $isInsecureSession = false, bool &$undeliverable = false)
    {
        // Intercept Areafix/Filefix robot netmail (To: "AreaFix"/"FileFix" at
        // one of our own AKAs, from a registered hub node/point). Must run
        // before both the hub-node routing and FREQ intercept below - this is
        // mail addressed to us to be processed as a command, not delivered
        // or routed anywhere.
        if ((new \BinktermPHP\Hub\HubAreafixProcessor())->processIncoming($message)) {
            return;
        }

        // Route transit netmail addressed to a registered hub node/point,
        // if enabled. Must run before the FREQ intercept below — a FREQ
        // addressed to a hub node isn't a FREQ for us to intercept.
        if ((new \BinktermPHP\Hub\HubNetmailRouter())->routeIfHubNode($message)) {
            return;
        }

        // Intercept inbound netmail FREQs (FILE_REQUEST attribute 0x0800).
        // These are protocol requests, not user mail — log and discard rather than deliver.
        if (($message['attributes'] ?? 0) & 0x0800) {
            $this->processInboundNetmailFreq($message);
            return;
        }

        // Find target user using hybrid matching approach
        $userId = $this->findTargetUser($message['destAddr'], $message['toName']);

        // Before giving up as undeliverable, check whether this came from one
        // of our own registered hub nodes/points — if so, it's the point
        // using us as its boss to relay mail onward, not misaddressed mail.
        if ($userId === null && (new \BinktermPHP\Hub\HubNetmailRouter())->relayIfFromHubNode($message)) {
            return;
        }

        // Drop undeliverable netmail — no user matched by address or name.
        // The old sysop catch-all has been removed to prevent misrouted echomail
        // (which typically has no AREA:/SEEN-BY/PATH markers and an unrecognised
        // toName) from silently landing in the sysop inbox.
        // The caller will preserve the original packet file for sysop review.
        if ($userId === null) {
            $msgid = '';
            if (preg_match('/^\x01MSGID:\s*(.+)$/mi', $message['text'] ?? '', $m)) {
                $msgid = ' msgid=' . trim($m[1]);
            }
            $this->log("[BINKD] Dropping undeliverable netmail:"
                . " pkt=" . ($packetInfo['packet_name'] ?? 'unknown')
                . " from=" . $message['fromName'] . " <" . $message['origAddr'] . ">"
                . " to=" . $message['toName'] . " <" . $message['destAddr'] . ">"
                . " subj=" . $message['subject']
                . " date=" . $message['dateTime']
                . $msgid);
            $undeliverable = true;
            return;
        }
        
        // Parse netmail message text to separate kludges from content
        $messageText = $message['text'];
        $messageTextRaw = $message['textRaw'] ?? '';
        $lines = $this->splitFtnLines($messageText);
        $rawLines = $this->splitFtnLines($messageTextRaw);
        $cleanedLines = [];
        $cleanedRawLines = [];
        $kludgeLines = [];
        $bottomKludges = [];
        $tzutcOffset = null;
        $messageId = null;
        $originalAuthorAddress = null;
        $replyAddress = null;

        foreach ($lines as $index => $line) {
            $rawLine = $rawLines[$index] ?? '';
            // Process kludge lines (lines starting with \x01) in netmail
            if (strlen($line) > 0 && ord($line[0]) === 0x01) {
                // Separate bottom kludges (FTS-4009: Via and PATH go after message text)
                // Via: ^AVia 1:153/757 @... or ^AVia: 1:153/757 @...
                // PATH: ^APATH: 1/1 2/2 (rare in netmail but handled for consistency)
                if (preg_match('/^\x01Via[:\s]+\d+:\d+\/\d+/i', $line) ||
                    preg_match('/^\x01PATH:/i', $line)) {
                    $bottomKludges[] = $line;
                } else {
                    $kludgeLines[] = $line;
                }
                
                // Extract TZUTC offset for proper date calculation
                if (strpos($line, "\x01TZUTC:") === 0) {
                    $tzutcLine = trim(substr($line, 7)); // Remove "\x01TZUTC:" prefix
                    // TZUTC format: "-HHMM" or "HHMM" (e.g., "-0500", "0100")
                    // Note: FidoNet TZUTC never uses + sign; unsigned values are always positive
                    if (preg_match('/^(-)?(\d{2})(\d{2})/', $tzutcLine, $matches)) {
                        $hours = (int)$matches[2];
                        $minutes = (int)$matches[3];
                        $totalMinutes = ($hours * 60) + $minutes;
                        // If matches[1] is '-', offset is negative; if empty string (no sign), offset is positive
                        $tzutcOffset = ($matches[1] === '-') ? -$totalMinutes : $totalMinutes;
                        //error_log("DEBUG: Found TZUTC offset in netmail: {$tzutcLine} = {$tzutcOffset} minutes");
                    }
                }
                
                // Extract MSGID for original author address
                if (strpos($line, "\x01MSGID:") === 0) {
                    $messageId = trim(substr($line, 7)); // Remove "\x01MSGID:" prefix
                    
                    // Extract original author address from MSGID
                    // MSGID formats:
                    // 1. Standard: "1:123/456 12345678"
                    // 2. With point: "1:123/456.7 12345678"
                    // 3. Opaque@addr: "244652.syncdata@1:103/705 2d1da177"
                    // 4. Addr@domain: "618:618/1@micronet 6695bee3"
                    if (preg_match('/^(\d+:\d+\/\d+(?:\.\d+)?)(?:@\S+)?\s+/', $messageId, $matches) ||
                        preg_match('/^(?:[^@\s]+@)(\d+:\d+\/\d+(?:\.\d+)?)\s+/', $messageId, $matches)) {
                        $originalAuthorAddress = $matches[1];
                        //error_log("DEBUG: Extracted original author address from netmail MSGID: " . $originalAuthorAddress);
                    }
                }
                
                // Extract REPLYADDR kludge for reply addressing
                if (strpos($line, "\x01REPLYADDR ") === 0) {
                    $replyAddrLine = trim(substr($line, 11)); // Remove "\x01REPLYADDR " prefix
                    
                    // REPLYADDR format: "1:123/456" or "1:123/456.0"
                    if (preg_match('/^(\d+:\d+\/\d+(?:\.\d+)?)/', $replyAddrLine, $matches)) {
                        $replyAddress = $matches[1];
                        $this->log("DEBUG: Found REPLYADDR kludge in netmail: " . $replyAddress);
                    }
                }
                
                continue; // Don't include kludge lines in message body
            }
            
            // Include non-kludge lines in cleaned message text
            $cleanedLines[] = $line;
            $cleanedRawLines[] = $rawLine;
        }
        
        // Create clean message text without kludges
        $cleanMessageText = implode("\n", $cleanedLines);
        $cleanMessageRaw = implode("\n", $cleanedRawLines);
        $kludgeText = implode("\n", $kludgeLines);
        $bottomKludgeText = implode("\n", $bottomKludges);
        $messageCharset = $this->normalizeDetectedEncoding($message['detectedEncoding'] ?? null, $messageTextRaw);

        // Use addresses from kludges if available (more reliable than INTL kludge)
        // Priority: REPLYADDR > MSGID original author > message envelope
        $fromAddr = $replyAddress ?: ($originalAuthorAddress ?: $message['origAddr']);

        // Extract REPLY MSGID from kludges to populate reply_to_id for threading
        $replyToId = null;
        $replyMsgId = $this->extractReplyFromKludge($kludgeText);
        if ($replyMsgId) {
            // Look up parent message by its message_id to get database ID
            $parentStmt = $this->db->prepare("SELECT id FROM netmail WHERE message_id = ? LIMIT 1");
            $parentStmt->execute([$replyMsgId]);
            $parent = $parentStmt->fetch();
            if ($parent) {
                $replyToId = $parent['id'];
            }
        }

        if ($this->receivedDateOverride !== null) {
            $stmt = $this->db->prepare("
                INSERT INTO netmail (user_id, from_address, to_address, from_name, to_name, subject, message_text, raw_message_bytes, message_charset, art_format, date_written, date_received, attributes, message_id, original_author_address, reply_address, kludge_lines, bottom_kludges, reply_to_id, received_insecure)
                VALUES (:user_id, :from_address, :to_address, :from_name, :to_name, :subject, :message_text, :raw_message_bytes, :message_charset, :art_format, :date_written, :date_received, :attributes, :message_id, :original_author_address, :reply_address, :kludge_lines, :bottom_kludges, :reply_to_id, :received_insecure)
                RETURNING id
            ");
        } else {
            $stmt = $this->db->prepare("
                INSERT INTO netmail (user_id, from_address, to_address, from_name, to_name, subject, message_text, raw_message_bytes, message_charset, art_format, date_written, attributes, message_id, original_author_address, reply_address, kludge_lines, bottom_kludges, reply_to_id, received_insecure)
                VALUES (:user_id, :from_address, :to_address, :from_name, :to_name, :subject, :message_text, :raw_message_bytes, :message_charset, :art_format, :date_written, :attributes, :message_id, :original_author_address, :reply_address, :kludge_lines, :bottom_kludges, :reply_to_id, :received_insecure)
                RETURNING id
            ");
        }

        $dateWritten = $this->parseFidonetDate($message['dateTime'], $packetInfo, $tzutcOffset);

        $stmt->bindValue(':user_id', $userId);
        $stmt->bindValue(':from_address', $fromAddr);
        $stmt->bindValue(':to_address', $message['destAddr']);
        $stmt->bindValue(':from_name', $message['fromName']);
        $stmt->bindValue(':to_name', $message['toName']);
        $stmt->bindValue(':subject', $message['subject']);
        $stmt->bindValue(':message_text', $cleanMessageText);
        $stmt->bindValue(':raw_message_bytes', $cleanMessageRaw !== '' ? $cleanMessageRaw : null, $cleanMessageRaw !== '' ? \PDO::PARAM_LOB : \PDO::PARAM_NULL);
        $stmt->bindValue(':message_charset', $messageCharset);
        $stmt->bindValue(':art_format', null, \PDO::PARAM_NULL);
        $stmt->bindValue(':date_written', $dateWritten);
        $stmt->bindValue(':attributes', $message['attributes']);
        $stmt->bindValue(':message_id', $messageId);
        $stmt->bindValue(':original_author_address', $originalAuthorAddress);
        $stmt->bindValue(':reply_address', $replyAddress);
        $stmt->bindValue(':kludge_lines', $kludgeText);
        $stmt->bindValue(':bottom_kludges', !empty($bottomKludgeText) ? $bottomKludgeText : null);
        $stmt->bindValue(':reply_to_id', $replyToId);
        $stmt->bindValue(':received_insecure', $isInsecureSession ? 'true' : 'false');
        if ($this->receivedDateOverride !== null) {
            $stmt->bindValue(':date_received', $this->receivedDateOverride);
        }
        $stmt->execute();
        $insertedRow = $stmt->fetch(\PDO::FETCH_ASSOC);
        $netmailId = $insertedRow ? (int)$insertedRow['id'] : 0;

        $this->log("[BINKD] Stored netmail for userId $userId; messageId=".$messageId." from=".$message['fromName']."@".$fromAddr." to ".$message['toName'].'@'.$message['destAddr']);

        // Check for file attachments (bit 4 = 0x0010 in FidoNet attributes)
        if (($message['attributes'] ?? 0) & 0x0010) {
            $this->processNetmailAttachment($userId, $message, $netmailId, $fromAddr);
        }

        // Forward to email if recipient has forwarding enabled.
        // Attachment processing runs first so the files table is populated before we query it.
        $fwdAttachments = [];
        $attStmt = $this->db->prepare(
            "SELECT storage_path, filename FROM files
             WHERE message_id = ? AND message_type = 'netmail' AND owner_id = ? AND subfolder = 'attachments'
             LIMIT 5"
        );
        $attStmt->execute([$netmailId, (int)$userId]);
        foreach ($attStmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!empty($row['storage_path']) && file_exists($row['storage_path'])) {
                $fwdAttachments[] = ['path' => $row['storage_path'], 'filename' => $row['filename']];
            }
        }
        \BinktermPHP\Mail::maybeForwardNetmail(
            (int)$userId,
            (string)($message['fromName'] ?? ''),
            (string)$fromAddr,
            (string)($message['subject'] ?? ''),
            (string)$cleanMessageText,
            $fwdAttachments
        );

        // Auto-import AreaFix / FileFix replies from uplinks
        if (!$isInsecureSession) {
            try {
                $imported = (new \BinktermPHP\AreaFixManager())->processIncomingReply([
                    'from_address'     => $fromAddr,
                    'to_address'       => $message['destAddr'],
                    'from_name'        => $message['fromName'],
                    'subject'          => $message['subject'],
                    'message_text'     => $cleanMessageText,
                    'is_insecure'      => false,
                    'packet_orig_addr' => $packetInfo['origAddr'] ?? null,
                ]);
                if ($imported && !empty($imported['count'])) {
                    $this->log("[BINKD] AreaFix auto-imported {$imported['count']} areas for domain '{$imported['domain']}' from {$fromAddr}");
                }
            } catch (\Throwable $e) {
                $this->log("[BINKD] AreaFix auto-import warning: " . $e->getMessage());
            }
        }
    }

    /**
     * Process an inbound netmail marked FILE_REQUEST (0x0800).
     * Resolves filenames from the Subject, queues fulfilled files for delivery,
     * and logs every attempt. The netmail is NOT stored in the inbox.
     *
     * @param array $message Parsed message array from readMessage()
     */
    private function processInboundNetmailFreq(array $message): void
    {
        $fromAddr = $message['origAddr'] ?? $message['fromAddr'] ?? '';
        $subject  = trim($message['subject'] ?? '');
        $body     = $message['text'] ?? '';

        $this->log("[BINKD] FREQ netmail from {$fromAddr}: {$subject}");

        if ($subject === '' || $fromAddr === '') {
            $this->log("[BINKD] FREQ netmail has no subject or origin address — ignoring");
            return;
        }

        try {
            $resolver = new \BinktermPHP\Freq\FreqResolver();
            $queued   = $resolver->processNetmailFreq($subject, $body, $fromAddr);
            $this->log("[BINKD] FREQ netmail from {$fromAddr}: queued {$queued} file(s) for delivery");
        } catch (\Exception $e) {
            $this->log("[BINKD] FREQ resolution error for {$fromAddr}: " . $e->getMessage(), 'ERROR');
        }
    }

    /**
     * Process file attachments in netmail messages
     * FidoNet standard: bit 4 (0x0010) indicates file attachment, subject contains filename
     *
     * @param int $userId Target user ID
     * @param array $message Message data
     * @param int $netmailId Database ID of the stored netmail
     * @param string $fromAddr Sender's FidoNet address
     */
    private function processNetmailAttachment($userId, $message, $netmailId, $fromAddr)
    {
        if (!FileAreaManager::isFeatureEnabled()) {
            $this->log("[BINKD] File attachment detected but file areas feature is disabled");
            return;
        }

        // Extract filename from subject (FidoNet standard)
        // Subject may contain full path like "C:\FILES\DOCUMENT.TXT" or just "DOCUMENT.TXT"
        $subject = trim($message['subject'] ?? '');
        if (empty($subject)) {
            $this->log("[BINKD] File attach bit set but subject is empty");
            return;
        }

        $requestedName = InboundReceipts::filenameFromSubject($subject);
        $filename = InboundReceipts::sanitizeFilename($requestedName);

        if (empty($filename)) {
            $this->log("[BINKD] Could not extract valid filename from subject: {$subject}");
            return;
        }

        if ($this->packetReceipt === null) {
            $this->log("[BINKD] File attachment not delivered, no record of who sent the packet: {$filename}");
            return;
        }

        // Only a file delivered by the same system as the netmail qualifies
        $receipts = new InboundReceipts($this->inboundPath);
        $localName = $receipts->findAttachment($this->packetReceipt, $requestedName);
        if ($localName === null) {
            $this->log("[BINKD] File attachment not found from {$this->packetReceipt['peer']}: {$filename}");
            return;
        }
        $filePath = $this->inboundPath . '/' . $localName;

        // Store the attachment using FileAreaManager
        try {
            $fileAreaManager = new FileAreaManager();
            $fileId = $fileAreaManager->storeNetmailAttachment(
                $userId,
                $filePath,
                $filename,
                $netmailId,
                $fromAddr
            );
            $receipts->remove($localName);

            $this->log("[BINKD] Stored netmail attachment: {$filename} -> file_id={$fileId} for netmail_id={$netmailId}");
        } catch (\Exception $e) {
            $this->log("[BINKD] Failed to store netmail attachment: {$filename} - " . $e->getMessage());
        }
    }

    /** Records an incoming echomail message into the database
     * @param $message
     * @param $packetInfo
     * @return void
     */
    private function storeEchomail($message, $packetInfo = null, $domain)
    {
        //$this->log("[BINKD] storeEchomail called - packet sender address: " . $message['origAddr']);

        // Extract echo area from message text (should be first line)
        // Handle different line ending formats (FTN uses \r\n or \r)
        $messageText = $message['text'];
        $messageTextRaw = $message['textRaw'] ?? '';
        $lines = $this->splitFtnLines($messageText);
        $rawLines = $this->splitFtnLines($messageTextRaw);
        $echoareaTag = 'UNKNOWN';
        $hasAreaLine = false;
        $cleanedLines = [];
        $cleanedRawLines = [];
        $kludgeLines = [];
        $bottomKludges = [];
        $messageId = null;
        $originLine = null;
        $originalAuthorAddress = null;
        $tzutcOffset = null;

        foreach ($lines as $i => $line) {
            $rawLine = $rawLines[$i] ?? '';
            // Extract AREA: tag from first line
            if ($i === 0 && strpos($line, 'AREA:') === 0) {
                // Extract just the echoarea name, strip any control characters or extra data
                $areaLine = trim(substr($line, 5));
                // Split on any whitespace or control characters and take first part
                $parts = preg_split('/[\s\x01-\x1F]+/', $areaLine);
                $echoareaTag = strtoupper($parts[0]);
                // Ensure we have a valid echoarea tag
                if (empty($echoareaTag) || strlen($echoareaTag) > 50) {
                    $echoareaTag = 'MALFORMED';
                } else {
                    $hasAreaLine = true;
                }
                $kludgeLines[] = "AREA:" . $areaLine;   // No space after AREA:
                continue; // Don't include AREA: line in message body
            }

            // Process kludge lines (lines starting with \x01)
            if (strlen($line) > 0 && ord($line[0]) === 0x01) {
                // Separate bottom kludges (FTS-4009: Via and PATH go after message text)
                // Via: ^AVia 1:153/757 @... or ^AVia: 1:153/757 @...
                // PATH: ^APATH: 1/1 2/2
                if (preg_match('/^\x01Via[:\s]+\d+:\d+\/\d+/i', $line) ||
                    preg_match('/^\x01PATH:/i', $line)) {
                    $bottomKludges[] = $line;
                } else {
                    $kludgeLines[] = $line;
                }
                
                // Extract MSGID for storage and original author address
                if (strpos($line, "\x01MSGID:") === 0) {
                    $messageId = trim(substr($line, 7)); // Remove "\x01MSGID:" prefix
                    
                    // Extract original author address from MSGID
                    // MSGID formats:
                    // 1. Standard:   "1:123/456 12345678"
                    // 2. With point: "1:123/456.7 12345678"
                    // 3. Opaque@addr: "244652.syncdata@1:103/705 2d1da177"
                    // 4. Addr@domain: "618:618/1@micronet 6695bee3"
                    if (preg_match('/^(\d+:\d+\/\d+(?:\.\d+)?)(?:@\S+)?\s+/', $messageId, $matches) ||
                        preg_match('/^(?:[^@\s]+@)(\d+:\d+\/\d+(?:\.\d+)?)\s+/', $messageId, $matches)) {
                        $originalAuthorAddress = $matches[1];
                        //$this->log("[BINKD] Extracted original author address from echomail MSGID: " . $originalAuthorAddress . " (raw MSGID: " . $messageId . ")");
                    } else {
                        $this->log("[BINKD] WARNING: Could not extract address from echomail MSGID: " . $messageId);
                    }
                }
                
                // Extract TZUTC offset for proper date calculation
                if (strpos($line, "\x01TZUTC:") === 0) {
                    $tzutcLine = trim(substr($line, 7)); // Remove "\x01TZUTC:" prefix
                    // TZUTC format: "-HHMM" or "HHMM" (e.g., "-0500", "0100")
                    // Note: FidoNet TZUTC never uses + sign; unsigned values are always positive
                    if (preg_match('/^(-)?(\d{2})(\d{2})/', $tzutcLine, $matches)) {
                        $hours = (int)$matches[2];
                        $minutes = (int)$matches[3];
                        $totalMinutes = ($hours * 60) + $minutes;
                        // If matches[1] is '-', offset is negative; if empty string (no sign), offset is positive
                        $tzutcOffset = ($matches[1] === '-') ? -$totalMinutes : $totalMinutes;
                        //error_log("DEBUG: Found TZUTC offset: {$tzutcLine} = {$tzutcOffset} minutes");
                    }
                }
                
                //error_log("Echomail kludge line: " . $line);
                continue; // Don't include in message body
            }
            
            // Process SEEN-BY and PATH lines for storage (FTS-4009: bottom kludges)
            if (strpos($line, 'SEEN-BY:') === 0 || strpos($line, 'PATH:') === 0) {
                $bottomKludges[] = $line;
                //error_log("Echomail control line: " . $line);
                continue; // Don't include in message body
            }
            
            // Check for origin line (starts with " * Origin:")
            if (strpos($line, ' * Origin:') === 0) {
                $originLine = $line;
                
                // Extract original author address from Origin line
                // Origin format: " * Origin: System Name (1:123/456)"
                if(!$originalAuthorAddress){
                    if (preg_match('/\((\d+:\d+\/\d+(?:\.\d+)?)\)/', $line, $matches)) {
                        $originalAuthorAddress = $matches[1];
                        //$this->log("[BINKD] Extracted original author address from Origin line: " . $originalAuthorAddress . " (raw Origin: " . $line . ")");
                    } else {
                        $this->log("[BINKD] WARNING: Could not extract address from Origin line: " . $line);
                    }
                }
                
                $cleanedLines[] = $line; // Keep origin line in message body
                $cleanedRawLines[] = $rawLine;
                continue;
            }
            
            $cleanedLines[] = $line;
            $cleanedRawLines[] = $rawLine;
        }
        
        $messageText = implode("\n", $cleanedLines);
        $messageTextRaw = implode("\n", $cleanedRawLines);

        // Drop if no valid AREA: line was found — malformed echomail with no area tag
        if (!$hasAreaLine) {
            $pktName = $packetInfo['packet_name'] ?? '?';
            $this->log("[BINKD] Dropping echomail with no valid AREA: line from " . ($message['fromName'] ?? '?') . " <" . ($message['origAddr'] ?? '?') . "> subject=\"" . ($message['subject'] ?? '') . "\" packet={$pktName}");
            return;
        }

        // Get or create echoarea
        $echoarea = $this->getOrCreateEchoarea($echoareaTag, $domain, $refusal);
        if (!$echoarea) {
            $pktName = $packetInfo['packet_name'] ?? '?';
            $this->log("[BINKD] Dropping echomail AREA:{$echoareaTag} from " . ($message['fromName'] ?? '?') . " <" . ($message['origAddr'] ?? '?') . "> packet={$pktName}: " . ($refusal ?? 'area unavailable'));
            return;
        }

        //$this->log("DEBUG: Parsing FidoNet datetime ".$message['dateTime']." TZUTC OFFSET ".$tzutcOffset);
        $dateWritten = $this->parseFidonetDate($message['dateTime'], $packetInfo, $tzutcOffset);
        //$this->log("DEBUG: dateWritten is $dateWritten");
        //$dateWritten = $this->parseFidonetDate($message['dateTime'], $packetInfo);  // Don't use tzutcOFfset because we want to record exactly what they sent to us.
        $kludgeText = implode("\n", $kludgeLines);
        $bottomKludgeText = implode("\n", $bottomKludges);
        $messageCharset = $this->normalizeDetectedEncoding($message['detectedEncoding'] ?? null, $message['textRaw'] ?? '');

        // Extract REPLY MSGID from kludges to populate reply_to_id for threading
        $replyToId = null;
        $replyMsgId = $this->extractReplyFromKludge($kludgeText);
        if ($replyMsgId) {
            $this->log("[BINKD]: Looking up parent - REPLY: '" . $replyMsgId . "' (len: " . strlen($replyMsgId) . "), echoarea_id: " . $echoarea['id']);

            // Look up parent message by its message_id to get database ID
            $parentStmt = $this->db->prepare("SELECT id, message_id FROM echomail WHERE message_id = ? AND echoarea_id = ? LIMIT 1");
            $parentStmt->execute([$replyMsgId, $echoarea['id']]);
            $parent = $parentStmt->fetch();
            if ($parent) {
                $replyToId = $parent['id'];
                $this->log("[BINKD]: Found parent message ID: " . $replyToId . ", MSGID: '" . $parent['message_id'] . "'");
            } else {
                // Try without echoarea restriction to see if parent exists in different area
                $debugStmt = $this->db->prepare("SELECT id, message_id, echoarea_id FROM echomail WHERE message_id = ? LIMIT 1");
                $debugStmt->execute([$replyMsgId]);
                $debugParent = $debugStmt->fetch();
                if ($debugParent) {
                    $this->log("[BINKD]: WARNING: Parent found in different echoarea (id: " . $debugParent['echoarea_id'] . ") - cross-area reply?");
                } else {
                    $this->log("[BINKD]: Parent message not found - may arrive later (out-of-order) or MSGID mismatch");
                }
            }
        }

        // Check for duplicate MSGID to prevent duplicate messages during rescans
        if (!empty($messageId)) {
            $dupCheckStmt = $this->db->prepare("SELECT id FROM echomail WHERE message_id = ? AND echoarea_id = ? LIMIT 1");
            $dupCheckStmt->execute([$messageId, $echoarea['id']]);
            $existingMessage = $dupCheckStmt->fetch();

            if ($existingMessage) {
                $this->log("[BINKD]: Skipping duplicate message - MSGID '" . $messageId . "' already exists in echoarea '" . $echoareaTag . "' (id: " . $existingMessage['id'] . ")");
                return; // Skip this message
            }
        }

        // Use original author address from MSGID if available, otherwise fall back to packet sender
        $fromAddress = $originalAuthorAddress ?: $message['origAddr'];

        $this->log("[BINKD]: Storing echomail - MSGID: '" . ($messageId ?: 'none') . "' (len: " . strlen($messageId ?: '') . ")" .
                  ", MSGID author: " . ($originalAuthorAddress ?: 'none') .
                  ", Packet sender: " . $message['origAddr'] .
                  ", Using: " . $fromAddress .
                  ($replyToId ? ", Reply to ID: " . $replyToId : "").
                    ', Subject: '.$message['subject'].
                    ', Area: '.$echoareaTag.'@'.$domain
        );

        if ($this->receivedDateOverride !== null) {
            $stmt = $this->db->prepare("
                INSERT INTO echomail (echoarea_id, from_address, from_name, to_name, subject, message_text, raw_message_bytes, message_charset, art_format, date_written, date_received, message_id, origin_line, kludge_lines, bottom_kludges, reply_to_id)
                VALUES (:echoarea_id, :from_address, :from_name, :to_name, :subject, :message_text, :raw_message_bytes, :message_charset, :art_format, :date_written, :date_received, :message_id, :origin_line, :kludge_lines, :bottom_kludges, :reply_to_id)
                RETURNING id
            ");
        } else {
            $stmt = $this->db->prepare("
                INSERT INTO echomail (echoarea_id, from_address, from_name, to_name, subject, message_text, raw_message_bytes, message_charset, art_format, date_written, message_id, origin_line, kludge_lines, bottom_kludges, reply_to_id)
                VALUES (:echoarea_id, :from_address, :from_name, :to_name, :subject, :message_text, :raw_message_bytes, :message_charset, :art_format, :date_written, :message_id, :origin_line, :kludge_lines, :bottom_kludges, :reply_to_id)
                RETURNING id
            ");
        }
        $stmt->bindValue(':echoarea_id', $echoarea['id']);
        $stmt->bindValue(':from_address', $fromAddress);
        $stmt->bindValue(':from_name', $message['fromName']);
        $stmt->bindValue(':to_name', $message['toName']);
        $stmt->bindValue(':subject', $message['subject']);
        $stmt->bindValue(':message_text', $messageText);
        $stmt->bindValue(':raw_message_bytes', $messageTextRaw !== '' ? $messageTextRaw : null, $messageTextRaw !== '' ? \PDO::PARAM_LOB : \PDO::PARAM_NULL);
        $stmt->bindValue(':message_charset', $messageCharset);
        $stmt->bindValue(':art_format', null, \PDO::PARAM_NULL);
        $stmt->bindValue(':date_written', $dateWritten);
        $stmt->bindValue(':message_id', $messageId);
        $stmt->bindValue(':origin_line', $originLine);
        $stmt->bindValue(':kludge_lines', $kludgeText);
        $stmt->bindValue(':bottom_kludges', !empty($bottomKludgeText) ? $bottomKludgeText : null);
        $stmt->bindValue(':reply_to_id', $replyToId);
        if ($this->receivedDateOverride !== null) {
            $stmt->bindValue(':date_received', $this->receivedDateOverride);
        }
        $stmt->execute();
        $insertedRow = $stmt->fetch(\PDO::FETCH_ASSOC);
        $newId = $insertedRow ? (int)$insertedRow['id'] : 0;

        // Backfill reply_to_id for any messages that arrived before their parent.
        // When a reply is stored before the message it references, reply_to_id is
        // left NULL because the parent's row doesn't exist yet. Now that the parent
        // has been inserted, find orphaned replies in the same echoarea whose REPLY
        // kludge matches this message's MSGID and wire them up.
        if (!empty($messageId) && $newId) {
            $backfillStmt = $this->db->prepare("
                UPDATE echomail
                SET reply_to_id = ?
                WHERE echoarea_id = ?
                  AND reply_to_id IS NULL
                  AND kludge_lines ~ ?
            ");
            // Match the REPLY kludge value — anchored to avoid partial MSGID matches.
            $pattern = '(^|\n)\x01REPLY:\s*' . preg_quote($messageId, null) . '\s*(\n|$)';
            $backfillStmt->execute([$newId, $echoarea['id'], $pattern]);
            $backfilled = $backfillStmt->rowCount();
            if ($backfilled > 0) {
                $this->log("[BINKD]: Backfilled reply_to_id for {$backfilled} orphaned reply(ies) referencing MSGID '{$messageId}'");
            }
        }

        if ($newId > 0) {
            // Update message count and cache last-post info for the echolist display.
            $this->db->prepare("
                UPDATE echoareas
                SET message_count     = message_count + 1,
                    last_post_subject = ?,
                    last_post_author  = ?,
                    last_post_date    = NOW()
                WHERE id = ?
            ")->execute([
                mb_substr($message['subject'] ?? '', 0, 255),
                mb_substr($message['fromName'] ?? '', 0, 100),
                $echoarea['id'],
            ]);

            try {
                (new \BinktermPHP\Hub\HubFanout())->fanout($newId);
            } catch (\Throwable $e) {
                $this->log("[BINKD] Hub fanout failed for echomail #{$newId}: " . $e->getMessage());
            }

            try {
                $packetSenderAddr = '';
                if ($packetInfo !== null) {
                    $packetOrigZone = (int)($packetInfo['origZone'] ?? 0);
                    $packetOrigNet  = (int)($packetInfo['origNet']  ?? 0);
                    $packetOrigNode = (int)($packetInfo['origNode'] ?? 0);
                    if ($packetOrigZone > 0 && ($packetOrigNet > 0 || $packetOrigNode > 0)) {
                        $packetSenderAddr = $packetOrigZone . ':' . $packetOrigNet . '/' . $packetOrigNode;
                    }
                }
                $this->relayEchomailToUplinkIfNeeded($newId, $echoareaTag, $domain, $message['origAddr'], $packetSenderAddr, $bottomKludgeText);
            } catch (\Throwable $e) {
                $this->log("[BINKD] Uplink relay failed for echomail #{$newId}: " . $e->getMessage());
            }
        }

        //$this->log("[BINKD] Stored echomail in echoarea id ".$echoarea['id']." from=".$fromAddress." messageId=".$messageId."  subject=".$message['subject']);
    }

    /**
     * Relay a newly-stored inbound echomail message to the echoarea's
     * configured uplink, unless the uplink already has it (we received it
     * from that same uplink, or its address is already in the message's
     * SEEN-BY). Without this, echomail posted by a registered downlink/point
     * would only ever be distributed to other downlinks, never forwarded up
     * to the real network - only half of real FTN hub relay behavior.
     */
    private function relayEchomailToUplinkIfNeeded(int $messageId, string $echoareaTag, string $domain, string $origAddr, string $packetSenderAddr, string $bottomKludgeText): void
    {
        $messageHandler = new \BinktermPHP\MessageHandler();
        $uplinkAddress = $messageHandler->getEchoareaUplink($echoareaTag, $domain);
        if (!$uplinkAddress) {
            return;
        }

        $uplinkParts = \BinktermPHP\Echomail\EchomailSeenBy::parseFtnAddressParts($uplinkAddress);

        // Guard 1: message-header author address. This is the ORIGINAL
        // poster's address, baked into the message body - it stays constant
        // as the message hops across the network, so it only matches the
        // uplink when the uplink itself authored the message (rare). Cheap
        // to check and worth keeping, but it is not a general "did this come
        // from our uplink" test - see Guard 2 for that.
        $origParts = \BinktermPHP\Echomail\EchomailSeenBy::parseFtnAddressParts(trim($origAddr));
        if ($origAddr !== '' && $origParts['net'] === $uplinkParts['net'] && $origParts['node'] === $uplinkParts['node']) {
            // Received directly from this uplink - don't send it straight back.
            return;
        }

        // Guard 2: packet-header sender address. Unlike $origAddr (Guard 1),
        // $packetSenderAddr comes from the .pkt file's own header, which
        // every tosser rewrites fresh at each hop to identify who is
        // physically handing over THIS packet. That makes it the reliable
        // way to tell "we just received this from our own uplink" - a boss
        // commonly omits or strips SEEN-BY/PATH on point-bound links (points
        // aren't expected to relay further), which would otherwise leave
        // Guards 3/4 below with nothing to catch the bounce-back on.
        $packetSenderParts = \BinktermPHP\Echomail\EchomailSeenBy::parseFtnAddressParts(trim($packetSenderAddr));
        if ($packetSenderAddr !== '' && $packetSenderParts['net'] === $uplinkParts['net'] && $packetSenderParts['node'] === $uplinkParts['node']) {
            // This packet was handed to us directly by the uplink - don't send it straight back.
            return;
        }

        // Guard 3: SEEN-BY. Standard FTN loop prevention - if the uplink's
        // net/node is already listed as having seen this message (via some
        // other path), it doesn't need us to send it again.
        $rawSeenBy = \BinktermPHP\Echomail\EchomailSeenBy::parseSeenBy($bottomKludgeText);
        if (\BinktermPHP\Echomail\EchomailSeenBy::seenByContains($rawSeenBy, $uplinkAddress)) {
            // Uplink already has a copy via some other path.
            return;
        }

        // Guard 4: PATH. SEEN-BY and PATH are supposed to stay in sync, but
        // not every upstream tosser/gateway keeps them that way - some write
        // PATH without a matching SEEN-BY entry for less-common nets. Relying
        // on SEEN-BY alone can then relay a message straight back to a link
        // that already touched it, which real tossers reject as a loop
        // (their own address already present in the incoming PATH).
        $rawPath = \BinktermPHP\Echomail\EchomailSeenBy::parsePath($bottomKludgeText);
        if (\BinktermPHP\Echomail\EchomailSeenBy::pathContains($rawPath, $uplinkAddress)) {
            // Uplink's address is already in PATH - it has already handled this message.
            return;
        }

        if ($messageHandler->spoolOutboundEchomail($messageId, $echoareaTag, $domain)) {
            $messageHandler->flushImmediateOutboundPolls();
        }
    }

    /**
     * Find (or auto-create) the network echo area an inbound message belongs to.
     *
     * Returns null, with $refusal set, when the message must not be stored:
     * without a resolved network domain the lookup would match (or create)
     * a domain-less area, which is how local areas are stored; a match that
     * is a local area must never receive network mail; and a tag that matches
     * more than one area (domains differing only by case) is ambiguous.
     */
    private function getOrCreateEchoarea($tag, $domain, ?string &$refusal = null)
    {
        $refusal = null;
        $tag = strtoupper($tag);
        // Normalize domain the same way EchoareaImporter/NetworkManager do, so a
        // mixed-case value in binkp.json's uplink config still matches the
        // lowercased domain that was stored when the area was created/imported.
        $domain = ($domain !== null && $domain !== false) ? strtolower(trim((string)$domain)) : null;
        if ($domain === '') {
            $domain = null;
        }
        if ($domain === null) {
            $refusal = 'network domain could not be resolved';
            return null;
        }

        $matches = $this->findEchoareasByTagAndDomain($tag, $domain);
        if (count($matches) > 1) {
            $refusal = count($matches) . " areas match {$tag}@{$domain} (domain differs only by case)";
            return null;
        }
        $echoarea = $matches[0] ?? false;

        if (!$echoarea) {
            $stmt = $this->db->prepare("INSERT INTO echoareas (tag, description, is_active, domain) VALUES (?, ?, TRUE,?)");
            $stmt->execute([$tag, 'Auto-created: ' . $tag . '@' . ($domain ?? ''), $domain]);

            $echoarea = $this->findEchoareaByTagAndDomain($tag, $domain);
            $this->log("Auto-Creating new echomail area '$tag'@'" . ($domain ?? '') . "'");
        } else {
            //$this->log("getOrCreateEchoarea: Found echomail area tag $tag@$domain");
        }

        if ($echoarea && !empty($echoarea['is_local'])) {
            $refusal = "area {$tag}@{$domain} is a local area";
            return null;
        }

        return $echoarea;
    }

    private function findEchoareaByTagAndDomain(string $tag, ?string $domain)
    {
        if ($domain === null) {
            $stmt = $this->db->prepare("SELECT * FROM echoareas WHERE tag = ? AND (domain IS NULL OR domain = '')");
            $stmt->execute([$tag]);
        } else {
            $stmt = $this->db->prepare("SELECT * FROM echoareas WHERE tag = ? AND LOWER(domain) = LOWER(?)");
            $stmt->execute([$tag, $domain]);
        }

        return $stmt->fetch();
    }

    /**
     * Every echo area matching a tag in a (case-insensitive) network domain.
     * echoareas is unique on (tag, domain) case-sensitively, so more than one
     * row can match when domains differ only by case.
     *
     * @return array<int, array<string, mixed>>
     */
    private function findEchoareasByTagAndDomain(string $tag, string $domain): array
    {
        $stmt = $this->db->prepare("SELECT * FROM echoareas WHERE tag = ? AND LOWER(domain) = LOWER(?) ORDER BY id");
        $stmt->execute([$tag, $domain]);

        return $stmt->fetchAll() ?: [];
    }

    private function parseFidonetDate($dateStr, $packetInfo = null, $tzutcOffsetMinutes = null)
    {
        // Parse Fidonet date format - can be incomplete like "Aug 25  17:42:39"
        $dateStr = trim($dateStr);

        // Debug: Log the raw date string being parsed
        //error_log("DEBUG: Parsing Fidonet date: '$dateStr'");
        
        // Handle malformed date format (missing day) - starts with month name
        if (preg_match('/^\s*(\w{3})\s+(\d{1,2})\s+(\d{1,2}):(\d{2}):(\d{2})/', $dateStr, $matches)) {
            //error_log("DEBUG: Malformed date pattern matched for '$dateStr'");
            $monthName = $matches[1];
            $year2digit = (int)$matches[2]; // This is actually the year, not day
            $hour = (int)$matches[3];
            $minute = (int)$matches[4];
            $second = (int)$matches[5];
            
            // Convert 2-digit year to 4-digit using Fidonet convention
            if ($year2digit >= 80) {
                $year4digit = 1900 + $year2digit;  // 80-99 = 1980-1999
            } else {
                $year4digit = 2000 + $year2digit;  // 00-79 = 2000-2079
            }
            
            // Use packet date for the day if available, otherwise use current day
            $day = 1; // Default fallback
            if ($packetInfo && isset($packetInfo['day'])) {
                $day = $packetInfo['day'];
            } else {
                $day = date('j'); // Current day as fallback
            }
            
            $fullDateStr = "$day $monthName $year4digit $hour:$minute:$second";
            //error_log("DEBUG: Reconstructed malformed date '$dateStr' as '$fullDateStr'");
            $timestamp = strtotime($fullDateStr);
            if ($timestamp) {
                $parsedDate = date('Y-m-d H:i:s', $timestamp);
                return $this->applyTzutcOffset($parsedDate, $tzutcOffsetMinutes);
            }
        }

        //$this->log(__FILE__.":".__LINE__." fall through");
        // Handle incomplete date format (missing year only) - "Aug 29  11:05:00" 
        if (preg_match('/^(\w{3})\s+(\d{1,2})\s+(\d{1,2}):(\d{2}):(\d{2})$/', $dateStr, $matches)) {
            //error_log("DEBUG: Incomplete date pattern matched for '$dateStr'");
            $monthName = $matches[1];
            $day = (int)$matches[2];
            $hour = (int)$matches[3];
            $minute = (int)$matches[4];
            $second = (int)$matches[5];
            
            // Use current year as fallback, but cap at 2024 for sanity
            $currentYear = date('Y');

            
            $year = $currentYear;
            if ($packetInfo && isset($packetInfo['year'])) {
                $year = $packetInfo['year'];
                // Handle Y2K: if packet year is < 1980, it's probably 20xx
                if ($year < 1980 && $year > 70) {
                    $year += 1900; // 70-99 = 1970-1999
                } elseif ($year < 70) {
                    $year += 2000; // 00-69 = 2000-2069
                }
                
                // Sanity check: don't allow years beyond 2024
                //if ($year > 2024) {
//                  $year = $currentYear;
  //            }
            }
            
            $fullDateStr = "$day $monthName $year $hour:$minute:$second";
            $timestamp = strtotime($fullDateStr);
            if ($timestamp) {
                $parsedDate = date('Y-m-d H:i:s', $timestamp);
                return $this->applyTzutcOffset($parsedDate, $tzutcOffsetMinutes);
            }
        }
        //$this->log(__FILE__.":".__LINE__." fall through");
        // Handle full date format: "01 Jan 70  02:34:56" or "24 Aug 25  17:37:38"
        if (preg_match('/(\d{1,2})\s+(\w{3})\s+(\d{2})\s+(\d{1,2}):(\d{2}):(\d{2})/', $dateStr, $matches)) {
            //error_log("DEBUG: Full date pattern matched for '$dateStr'");
            $day = (int)$matches[1];
            $monthName = $matches[2];
            $year2digit = (int)$matches[3];
            $hour = (int)$matches[4];
            $minute = (int)$matches[5];
            $second = (int)$matches[6];
            
            //error_log("DEBUG: Full date pattern matched - day: $day, month: $monthName, year2: $year2digit, time: $hour:$minute:$second");
            
            // Convert 2-digit year to 4-digit using Fidonet convention
            if ($year2digit >= 80) {
                $year4digit = 1900 + $year2digit;  // 80-99 = 1980-1999
            } else {
                $year4digit = 2000 + $year2digit;  // 00-79 = 2000-2079
            }
            
            $fullDateStr = "$day $monthName $year4digit $hour:$minute:$second";
            //error_log("DEBUG: Reconstructed full date: '$fullDateStr'");
            $timestamp = strtotime($fullDateStr);
            if ($timestamp) {
                $parsedDate = date('Y-m-d H:i:s', $timestamp);
                //error_log("DEBUG: Parsed to: '$parsedDate'");
                return $this->applyTzutcOffset($parsedDate, $tzutcOffsetMinutes);
            }
        }
        //$this->log(__FILE__.":".__LINE__." fall through");
        // Fallback to original parsing for non-standard formats
        $timestamp = strtotime($dateStr);
        if ($timestamp) {
            $parsedDate = date('Y-m-d H:i:s', $timestamp);
            return $this->applyTzutcOffset($parsedDate, $tzutcOffsetMinutes);
        }
        
        $fallbackDate = date('Y-m-d H:i:s'); // Current time as fallback
        return $this->applyTzutcOffset($fallbackDate, $tzutcOffsetMinutes);
    }
    
    private function applyTzutcOffset($dateString, $tzutcOffsetMinutes)
    {
        // If no TZUTC offset is available, return the date as-is
        if ($tzutcOffsetMinutes === null) {
            return $dateString;
        }
//        $this->log(__FILE__.":".__LINE__." dateString=$dateString");
        try {
            // The raw date from the message is in the sender's local timezone
            // TZUTC tells us the offset from UTC (+0200 means sender is UTC+2, -0800 means UTC-8)
            // Create a timezone for the sender using their TZUTC offset
            $offsetHours = floor($tzutcOffsetMinutes / 60);
            $offsetMins = abs($tzutcOffsetMinutes % 60);
            $senderTzString = sprintf('%+03d:%02d', $offsetHours, $offsetMins);
            $senderTz = new \DateTimeZone($senderTzString);

            // Parse the date in the sender's timezone
            $dt = new \DateTime($dateString, $senderTz);

            // Convert to UTC
            $dt->setTimezone(new \DateTimeZone('UTC'));
            $result = $dt->format('Y-m-d H:i:s');
            //$this->log("DEBUG: Converted from {$senderTzString} to UTC: '{$dateString}' -> '{$result}'");
            //$this->log(__FILE__.":".__LINE__." returning $result");
            return $result;
        } catch (\Exception $e) {
            $this->log("DEBUG: Failed to apply TZUTC offset: " . $e->getMessage());
            $this->log(__FILE__.":".__LINE__." returning $dateString");
            return $dateString; // Return original date if offset application fails
        }
    }

    /**
     * Create an outbound packet containing the given messages
     *
     * @param array $messages Array of message data
     * @param string $destAddr Destination FTN address
     * @param string|null $outputPath Optional custom output path (default: outbound directory)
     * @return string Path to the created packet file
     */
    public function createOutboundPacket($messages, $destAddr, $outputPath = null)
    {
        $filename = $outputPath ?? ($this->outboundPath . '/' . substr(uniqid(), -8).'.pkt');
        $packetName = basename($filename);
        $handle = fopen($filename, 'wb');

        if (!$handle) {
            throw new \Exception('Cannot create outbound packet: ' . $filename);
        }

        // Write packet header
        $this->writePacketHeader($handle, $destAddr);

        // Write messages and log details
        foreach ($messages as $message) {
            $this->writeMessage($handle, $message);

            // Log message details for tracing
            $msgType = !empty($message['is_echomail']) ? 'echomail' : 'netmail';
            $fromName = $message['from_name'] ?? 'unknown';
            $fromAddr = $message['from_address'] ?? 'unknown';
            $toName = $message['to_name'] ?? 'unknown';
            $toAddr = $message['to_address'] ?? $destAddr;
            $subject = $message['subject'] ?? '(no subject)';
            $areaTag = $message['echoarea_tag'] ?? '';

            if ($msgType === 'echomail') {
                $this->log("[BINKD] Packet {$packetName}: Writing {$msgType} - area={$areaTag}, from=\"{$fromName}\" <{$fromAddr}>, subject=\"{$subject}\"");
            } else {
                $this->log("[BINKD] Packet {$packetName}: Writing {$msgType} - from=\"{$fromName}\" <{$fromAddr}> to=\"{$toName}\" <{$toAddr}>, subject=\"{$subject}\"");
            }
        }

        // Write packet terminator
        fwrite($handle, pack('v', 0));
        fclose($handle);

        $this->log("[BINKD] Created outbound packet {$packetName} with " . count($messages) . " message(s) destined for {$destAddr}");
        $this->logPacket($filename, 'OUT', 'created');
        return $filename;
    }

    private function writePacketHeader($handle, $destAddr)
    {
        // Parse destination address (format: zone:net/node or zone:net/node.point)
        $destAddr = trim($destAddr);
        list($destZone, $destNetNode) = explode(':', $destAddr);
        list($destNet, $destNodePoint) = explode('/', $destNetNode);

        // Parse node and point
        $destNodeParts = explode('.', $destNodePoint);
        $destNode = (int)$destNodeParts[0];
        $destPoint = isset($destNodeParts[1]) ? (int)$destNodeParts[1] : 0;

        // Cast to integers for pack()
        $destZone = (int)$destZone;
        $destNet = (int)$destNet;

        // Parse origin address — prefer uplink-specific 'me' address, fall back to system address
        $myAddress = $this->config->getOriginAddressByDestination($destAddr);
        if (!$myAddress) {
            $myAddress = $this->config->getSystemAddress();
            if (!$myAddress) {
                throw new \Exception("No configured origin address for destination $destAddr — cannot build packet header");
            }
            $this->log("writePacketHeader: no uplink match for $destAddr, using system address $myAddress");
        }
        $this->log("writePacketHeader using origin address $myAddress for $destAddr");
        list($origZone, $origNetNode) = explode(':', $myAddress);
        list($origNet, $origNodePoint) = explode('/', $origNetNode);

        // Parse node and point
        $origNodeParts = explode('.', $origNodePoint);
        $origNode = (int)$origNodeParts[0];
        $origPoint = isset($origNodeParts[1]) ? (int)$origNodeParts[1] : 0;

        // Cast to integers for pack()
        $origZone = (int)$origZone;
        $origNet = (int)$origNet;

        $this->log("writePacketHeader: origZone=$origZone destZone=$destZone origNet=$origNet destNet=$destNet origNode=$origNode destNode=$destNode origPoint=$origPoint destPoint=$destPoint");

        $now = time();
        
        // Standard FTS-0001 58-byte packet header
        $header = pack('vvvvvvvvvvvv',
            $origNode,           // 0-1:   Origin node
            $destNode,           // 2-3:   Destination node  
            date('Y', $now),     // 4-5:   Year
            date('n', $now) - 1, // 6-7:   Month (0-based)
            date('j', $now),     // 8-9:   Day
            date('G', $now),     // 10-11: Hour
            date('i', $now),     // 12-13: Minute
            date('s', $now),     // 14-15: Second
            0,                   // 16-17: Baud rate
            2,                   // 18-19: Packet version (2)
            $origNet,            // 20-21: Origin net
            $destNet             // 22-23: Destination net
        );
        
        // Remaining 34 bytes - FSC-0048 Type 2+ format (Binkd-compatible)
        // Bytes 24-25: Product code and revision
        // 0xFE is reserved by FTS-0001 for products without an allocated FTSC product code
        $header .= pack('CC', 0xFE, 0);      // 24-25: prodCodeLo (0xFE = unregistered), prodRev

        // Bytes 26-33: Packet password (8 bytes, null-padded)
        $pktPassword = $this->config->getPktPasswordForAddress($destAddr);
        $header .= str_pad(substr($pktPassword, 0, 8), 8, "\0");  // 26-33: Password

        // Bytes 34-37: Zone information (FSC-0039/0045)
        $header .= pack('vv', $origZone, $destZone);    // 34-37: origZone, destZone

        // Bytes 38-41: AuxNet and capability word copy
        // cwCopy must be the byte-swapped value of capWord (FSC-0048 validation)
        $capWord = 0x0001;  // bit 0: Type-2+ capability
        $cwCopy  = 0x0100;  // byte-swapped capWord
        $header .= pack('vv', 0, $cwCopy);   // 38-41: auxNet, cwCopy

        // Bytes 42-45: Extended product info and capability word
        $header .= pack('CCv', 0xFE, 0, $capWord); // 42-45: prodCodeHi (0xFE = unregistered), revision, capWord

        // Bytes 46-49: Duplicate zone info (FSC-0048 compatibility)
        $header .= pack('vv', $origZone, $destZone);    // 46-49: origZone_, destZone_

        // Bytes 50-53: Point information (FSC-0048)
        $header .= pack('vv', $origPoint, $destPoint);  // 50-53: origPoint, destPoint

        // Bytes 54-57: Product data
        $header .= pack('V', 0);             // 54-57: prodData (32-bit)
        
        // Verify we have exactly 58 bytes
        if (strlen($header) !== 58) {
            throw new \Exception('Invalid packet header length: ' . strlen($header));
        }
        
        fwrite($handle, $header);
    }

    private function writeMessage($handle, $message)
    {
        // Parse origin address (format: zone:net/node or zone:net/node.point)
        $fromAddress = trim($message['from_address']);
        $toAddress = trim($message['to_address']);
        
        // Debug logging
        //$this->log("DEBUG: Writing message from: " . $fromAddress . " to: " . $toAddress);
        
        $origParts = $this->parseFtnAddressParts($fromAddress);
        $origZone = $origParts['zone'];
        $origNet = $origParts['net'];
        $origNodePoint = $origParts['node_point'];
        $origNode = $origParts['node'];

        // Parse destination address
        $destParts = $this->parseFtnAddressParts($toAddress);
        $destZone = $destParts['zone'];
        $destNet = $destParts['net'];
        $destNodePoint = $destParts['node_point'];
        $destNode = $destParts['node'];
        
        // Message text with proper FTN control lines
        $messageText = $message['message_text'];
        
        // Normalize line endings to bare CR per FTS-0001 (LF must not be emitted by compliant writers)
        $messageText = str_replace(["\r\n", "\r", "\n"], "\r", $messageText);

        // Convert body to target charset when the stored kludge lines specify a non-UTF-8
        // encoding (e.g. CP437). The database always stores message_text as UTF-8; the
        // CHRS kludge is the authoritative source for what the packet should contain.
        $packetBodyCharset = 'UTF-8';
        if (!empty($message['kludge_lines']) &&
            preg_match('/\x01CHRS:\s*([A-Za-z0-9_\-]+)/i', $message['kludge_lines'], $chrsMatch)) {
            $packetBodyCharset = strtoupper(trim($chrsMatch[1]));
        }
        if ($packetBodyCharset !== 'UTF-8') {
            $converted = @iconv('UTF-8', $packetBodyCharset . '//IGNORE', $messageText);
            if ($converted !== false) {
                $messageText = $converted;
            }
            // If iconv fails, leave the body as UTF-8 (graceful degradation)
        }
        
        // Determine message type based on attributes and content
        $isNetmail = ($message['attributes'] ?? 0) & 0x0001; // Private bit set
        // For echomail detection, we need a different approach since we'll add the kludge line
        // We can pass this information via a message flag or detect it differently
        $isEchomail = !$isNetmail && isset($message['is_echomail']) && $message['is_echomail'];
        
        // Debug logging
        //$this->log("DEBUG: Message attributes: " . ($message['attributes'] ?? 0));
        //$this->log("DEBUG: Message text starts with: " . substr($messageText, 0, 50));
        //$this->log("DEBUG: Detected as netmail: " . ($isNetmail ? 'YES' : 'NO'));
        //$this->log("DEBUG: Detected as echomail: " . ($isEchomail ? 'YES' : 'NO'));

        // For echomail, keep the actual destination address in message header
        
        // Write message type (2 bytes)
        fwrite($handle, pack('v', 2));
        
        // Write message header (14 bytes total) - MUST come immediately after message type
        $msgHeader = pack('vvvvvv',
            $origNode,      // Origin node
            $destNode,      // Destination node
            $origNet,       // Origin net
            $destNet,       // Destination net
            $message['attributes'] ?? 0, // Attributes
            0               // Cost
        );
        
        fwrite($handle, $msgHeader);
        
        // Null-terminated strings (after message header)
        // Create Fidonet date format - database stores UTC, convert to configured system timezone
        // IMPORTANT: Must use the same timezone as generateTzutc() for TZUTC kludge consistency
        $dateWritten = $message['date_written'];
        $systemTimezone = $this->config->getSystemTimezone();
        if ($dateWritten) {
            // Parse as UTC date and convert to configured system timezone for Fidonet packet
            $dt = new \DateTime($dateWritten, new \DateTimeZone('UTC'));
            $dt->setTimezone(new \DateTimeZone($systemTimezone));
            $fidonetDate = $dt->format('d M y  H:i:s');
        } else {
            // Fallback to current time in configured system timezone
            $dt = new \DateTime('now', new \DateTimeZone($systemTimezone));
            $fidonetDate = $dt->format('d M y  H:i:s');
        }
        // Convert header strings to packet charset (same encoding applied to the body above)
        $toNamePkt   = $message['to_name']   ?? '';
        $fromNamePkt = $message['from_name'] ?? '';
        $subjectPkt  = $message['subject']   ?? '';
        if ($packetBodyCharset !== 'UTF-8') {
            $c = $packetBodyCharset . '//IGNORE';
            $toNamePkt   = @iconv('UTF-8', $c, $toNamePkt)   ?: $toNamePkt;
            $fromNamePkt = @iconv('UTF-8', $c, $fromNamePkt) ?: $fromNamePkt;
            $subjectPkt  = @iconv('UTF-8', $c, $subjectPkt)  ?: $subjectPkt;
        }
        fwrite($handle, $fidonetDate . "\0");
        fwrite($handle, substr($toNamePkt,   0, 35) . "\0");
        fwrite($handle, substr($fromNamePkt, 0, 35) . "\0");
        fwrite($handle, substr($subjectPkt,  0, 71) . "\0");
        
        // Add appropriate kludge lines based on message type
        $kludgeLines = '';
        
        if ($isNetmail) {
            // Use stored kludges from database if available
            if (!empty($message['kludge_lines'])) {
                // Convert stored kludges to packet format (bare CR per FTS-0001)
                $storedKludges = str_replace(["\r\n", "\n"], "\r", $message['kludge_lines']);
                $kludgeLines .= $storedKludges . "\r";
            } else {
                // Fallback to generating kludges if not stored (for backward compatibility)
                // Add TZUTC kludge line for netmail
                $tzutc = \generateTzutc();
                $kludgeLines .= "\x01TZUTC: {$tzutc}\r";

                // Add MSGID kludge (required for netmail)
                $msgId = $this->generateMessageId($message['from_name'], $message['to_name'], $message['subject'], $fromAddress);
                $msgidAddress = $this->buildMsgidAddress($fromAddress, $message['from_domain'] ?? null);
                $kludgeLines .= "\x01MSGID: {$msgidAddress} {$msgId}\r";

                // Add reply address information - REPLYADDR is always the sender
                $kludgeLines .= "\x01REPLYADDR {$fromAddress}\r";

                // Only add REPLYTO if message has a different reply-to address
                // For now, we don't add redundant REPLYTO that matches REPLYADDR

                // Add INTL kludge for zone routing (required for inter-zone mail).
                // Per FTS-0001 INTL addresses must be zone:net/node only — no point suffix.
                list($fromZone, $fromNetNodeRaw) = explode(':', $fromAddress);
                list($fromNet, $fromNodePoint) = explode('/', $fromNetNodeRaw);
                $fromNodeOnly = explode('.', $fromNodePoint)[0];

                list($toZone, $toNetNodeRaw) = explode(':', $toAddress);
                list($toNet, $toNodePoint) = explode('/', $toNetNodeRaw);
                $toNodeOnly = explode('.', $toNodePoint)[0];

                $kludgeLines .= "\x01INTL {$toZone}:{$toNet}/{$toNodeOnly} {$fromZone}:{$fromNet}/{$fromNodeOnly}\r";

                // Add FMPT/TOPT kludges for point addressing if needed
                if (strpos($fromAddress, '.') !== false) {
                    list($mainAddr, $fmptPoint) = explode('.', $fromAddress);
                    $kludgeLines .= "\x01FMPT {$fmptPoint}\r";
                }
                if (strpos($toAddress, '.') !== false) {
                    list($mainAddr, $toptPoint) = explode('.', $toAddress);
                    $kludgeLines .= "\x01TOPT {$toptPoint}\r";
                }

                // Add FLAGS kludge for netmail attributes
                $flags = [];
                if (($message['attributes'] ?? 0) & 0x0001) $flags[] = 'PVT'; // Private
                if (($message['attributes'] ?? 0) & 0x0004) $flags[] = 'RCV'; // Received
                if (($message['attributes'] ?? 0) & 0x0008) $flags[] = 'SNT'; // Sent
                if (!empty($flags)) {
                    $kludgeLines .= "\x01FLAGS " . implode(' ', $flags) . "\r";
                }
            }
        } elseif ($isEchomail) {
            // Use stored kludges from database if available
            if (!empty($message['kludge_lines'])) {
                // Convert stored kludges to packet format (bare CR per FTS-0001).
                // Stored kludges include the original AREA: line (kept for
                // display/history), but a fresh AREA: line is always built
                // separately below from echoarea_tag - drop the stored one
                // here so it isn't written into the packet twice.
                $storedLines = preg_split('/\r\n|\r|\n/', $message['kludge_lines']) ?: [];
                $storedLines = array_filter($storedLines, static fn(string $line): bool => stripos($line, 'AREA:') !== 0);
                $storedKludges = implode("\r", $storedLines);
                $kludgeLines .= $storedKludges . "\r";
            } else {
                // Fallback to generating kludges if not stored (for backward compatibility)
                // Add TZUTC kludge line for echomail
                $tzutc = \generateTzutc();
                $kludgeLines .= "\x01TZUTC: {$tzutc}\r";

                // Add MSGID kludge (required for echomail)
                $msgId = $this->generateMessageId($message['from_name'], $message['to_name'], $message['subject'], $fromAddress);
                $msgidAddress = $this->buildMsgidAddress($fromAddress, $message['echoarea_domain'] ?? $message['from_domain'] ?? null);
                $kludgeLines .= "\x01MSGID: {$msgidAddress} {$msgId}\r";

                // Add REPLY kludge if this is a reply to another message
                if (!empty($message['reply_to_id'])) {
                    $originalMsgId = $this->getOriginalMessageId($message['reply_to_id'], 'echomail');
                    if ($originalMsgId) {
                        $kludgeLines .= "\x01REPLY: {$originalMsgId}\r";
                    }
                }
            }
        }

        // Relay/transit messages (netmail passed through from another system
        // via HubNetmailRouter) already carry their true originator's PID and
        // tearline embedded in the preserved kludge_lines/message_text -
        // adding our own on top would duplicate both. skip_default_pid_tearline
        // suppresses that for those callers only; default (unset) behavior for
        // every other caller — genuinely new/local messages — is unchanged.
        $skipPidTearline = !empty($message['skip_default_pid_tearline']);

        if (!$skipPidTearline) {
            $kludgeLines .= "\x01PID: BinktermPHP " . Version::getVersion() . " " . PHP_OS_FAMILY . "\r";
        }
        // For echomail, add AREA control field first (plain text, no ^A prefix)
        $areaLine = '';
        if ($isEchomail && isset($message['echoarea_tag'])) {
            $areaLine = "AREA:{$message['echoarea_tag']}\r";  // No Space after AREA
        }

        $messageText = $areaLine . $kludgeLines . $messageText;

        // Add tearline and origin
        if (!empty($messageText) && !str_ends_with($messageText, "\r")) {
            $messageText .= "\r";
        }
        // Origin line should show the actual system address (including point if it's a point system)
        $systemAddress = $fromAddress; // Use the full system address including point

        if (!$skipPidTearline) {
            $messageText .= "\r";
            $messageText .= Version::getTearlineWithComponent($message['tearline_component'] ?? null) . "\r";

            // Origin line is echomail-only per FTS-0004. Skipped along with the
            // tearline above for relay/transit messages whose message_text
            // already carries the true originator's tearline+origin - adding
            // ours on top would duplicate both.
            if ($isEchomail) {
                $originText = " * Origin: ";
                $origin = $this->config->getSystemOrigin();
                if (!empty($origin)) {
                    $originText .= $origin;
                } else {
                    $originText .= $this->config->getSystemName();
                }

                $originText .= " (" . $systemAddress . ")";

                $messageText .= $originText;
            }
        }

        // Add bottom kludges (Via lines, etc.) after origin per FTS-4009.001
        // These appear after message text but before SEEN-BY/PATH
        if (!empty($message['bottom_kludges'])) {
            $messageText .= "\r";
            $bottomKludges = str_replace(["\r\n", "\n"], "\r", $message['bottom_kludges']);
            $messageText .= $bottomKludges;
        }

        // Add echomail-specific control lines after bottom kludges. Callers that
        // already provide a fully-formed SEEN-BY/PATH set in bottom_kludges (e.g.
        // BinktermPHP\Hub\HubFanout, which merges accumulated SEEN-BY/PATH across
        // hops) set skip_default_seenby_path to avoid this single-hop synthesis
        // duplicating what they already wrote.
        if ($isEchomail && empty($message['skip_default_seenby_path'])) {
            $messageText .= "\r";

            // Parse system address for SEEN-BY and PATH lines
            $systemParts = $this->parseFtnAddressParts($systemAddress);
            $net = $systemParts['net'];
            $nodePoint = $systemParts['node_point'];
            $hostNode = $systemParts['node'];

            // Add SEEN-BY line (required for echomail) - uses host node only
            $messageText .= "SEEN-BY: {$net}/{$hostNode}\r";

            // Add PATH line (required for echomail routing) - includes point if present
            if (strpos($nodePoint, '.') !== false) {
                // Point system: include full node.point in PATH
                $messageText .= "\x01PATH: {$net}/{$nodePoint}\r";
            } else {
                // Regular node: just net/node
                $messageText .= "\x01PATH: {$net}/{$hostNode}\r";
            }
        }
        
        fwrite($handle, $messageText . "\0");
    }

    /**
     * Parse an FTN address into normalized parts without emitting notices for malformed input.
     *
     * @return array{zone:int,net:int,node:int,point:int,node_point:string}
     */
    private function parseFtnAddressParts(string $address): array
    {
        $address = trim($address);
        if ($address === '') {
            return [
                'zone' => 0,
                'net' => 0,
                'node' => 0,
                'point' => 0,
                'node_point' => '0',
            ];
        }

        $zoneParts = explode(':', $address, 2);
        $zone = isset($zoneParts[1]) ? (int)trim($zoneParts[0]) : 0;
        $netNode = isset($zoneParts[1]) ? trim($zoneParts[1]) : trim($zoneParts[0]);

        $netNodeParts = explode('/', $netNode, 2);
        $net = (int)trim($netNodeParts[0]);
        $nodePoint = isset($netNodeParts[1]) ? trim($netNodeParts[1]) : '0';

        $nodePointParts = explode('.', $nodePoint, 2);
        $node = (int)trim($nodePointParts[0]);
        $point = isset($nodePointParts[1]) ? (int)trim($nodePointParts[1]) : 0;

        return [
            'zone' => $zone,
            'net' => $net,
            'node' => $node,
            'point' => $point,
            'node_point' => $point > 0 ? $node . '.' . $point : (string)$node,
        ];
    }

    private function logPacket($filename, $direction, $status)
    {
        $stmt = $this->db->prepare("
            INSERT INTO packets (filename, packet_type, status, created_at) 
            VALUES (?, ?, ?, NOW())
        ");
        $stmt->execute([basename($filename), $direction, $status]);
    }

    private function logPacketError($filename, $error)
    {
        $stmt = $this->db->prepare("
            INSERT INTO packets (filename, packet_type, status, error_message, created_at) 
            VALUES (?, 'IN', 'error', ?, NOW())
        ");
        $stmt->execute([basename($filename), $error]);
    }

    private function findTargetUser($destAddr, $toName)
    {
        // Strategy 1: Exact address match
        $stmt = $this->db->prepare("SELECT id FROM users WHERE fidonet_address = ? LIMIT 1");
        $stmt->execute([$destAddr]);
        $user = $stmt->fetch();
        if ($user) {
            return $user['id'];
        }
        
        // Strategy 2: Point address match - extract host address for point routing
        if (strpos($destAddr, '.') !== false) {
            // Extract host address (remove point)
            list($hostAddr, $point) = explode('.', $destAddr);
            $stmt = $this->db->prepare("SELECT id FROM users WHERE fidonet_address = ? LIMIT 1");
            $stmt->execute([$hostAddr]);
            $user = $stmt->fetch();
            if ($user) {
                return $user['id'];
            }
        }
        
        // Strategies 3/4 below are name-based fallbacks for mail that's genuinely
        // ours but whose address didn't cleanly resolve above - not a way to claim
        // mail that's address-wise for a different system. Without this guard, a
        // registered point relaying transit netmail through us to a third system,
        // using a generic To: name like "sysop", would get misdelivered into our
        // own local sysop's inbox instead of relayed onward (destAddr here is
        // clearly not ours, so name matching must not override that).
        if (!$this->isOwnAddress($destAddr)) {
            return null;
        }

        // Strategy 3: Special case for 'sysop' - lookup from binkd.config
        if (!empty($toName) && strtolower($toName) === 'sysop') {
            $sysopName = $this->config->getSystemSysop();
            if (!empty($sysopName)) {
                $stmt = $this->db->prepare("
                    SELECT id FROM users
                    WHERE LOWER(real_name) = LOWER(?) OR LOWER(username) = LOWER(?)
                    LIMIT 1
                ");
                $stmt->execute([$sysopName, $sysopName]);
                $user = $stmt->fetch();
                if ($user) {
                    return $user['id'];
                }
            }
        }

        // Strategy 4: Name-based matching (case-insensitive)
        if (!empty($toName)) {
            $stmt = $this->db->prepare("
                SELECT id FROM users
                WHERE LOWER(real_name) = LOWER(?) OR LOWER(username) = LOWER(?)
                LIMIT 1
            ");
            $stmt->execute([$toName, $toName]);
            $user = $stmt->fetch();
            if ($user) {
                return $user['id'];
            }
        }

        // No match found — return null so caller can decide how to handle undeliverable mail
        return null;
    }

    /**
     * True if $addr is empty (treated as "could be ours" - preserves prior
     * behavior for legacy/malformed packets with no usable destination) or
     * matches one of our own configured AKAs (system address or an uplink's
     * "me" address), comparing at the host (net/node) level so a point
     * suffix on either side doesn't prevent the match.
     */
    private function isOwnAddress(string $addr): bool
    {
        $addr = trim($addr);
        if ($addr === '') {
            return true;
        }

        $hostAddr = strpos($addr, '.') !== false ? explode('.', $addr, 2)[0] : $addr;

        foreach ((new \BinktermPHP\Hub\HubNodeManager())->getConfiguredAkas() as $aka) {
            $akaHost = strpos($aka, '.') !== false ? explode('.', $aka, 2)[0] : $aka;
            if ($addr === $aka || $hostAddr === $akaHost) {
                return true;
            }
        }

        return false;
    }

    private function processBundle($bundleFile)
    {
        $extension = strtolower(pathinfo($bundleFile, PATHINFO_EXTENSION));
        $processed = 0;
        $this->bundleReceipt = (new InboundReceipts($this->inboundPath))->get(basename($bundleFile));
        $tempDir = $this->inboundPath . '/temp_' . time() . '_' . rand(1000, 9999);
        
        try {
            // Create temporary extraction directory
            if (!mkdir($tempDir, 0755, true)) {
                throw new \Exception("Cannot create temporary directory: $tempDir");
            }
            
            // Handle different bundle formats
            if ($extension === 'zip') {
                $processed = $this->extractZipBundle($bundleFile, $tempDir);
            } elseif ($this->isFidonetDayBundle($extension)) {
                // Fidonet daily bundles (su0, mo1, etc.) may be ZIP, ARC, ARJ, LZH, RAR, etc.
                $processed = $this->extractBundleWithFallback($bundleFile, $tempDir, true);
            } elseif (in_array($extension, ['arc', 'arj', 'lzh', 'rar'])) {
                $processed = $this->extractBundleWithFallback($bundleFile, $tempDir, false);
            } else {
                throw new \Exception("Unknown bundle format: $extension (file: $bundleFile)");
            }
            
        } finally {
            // Always clean up temporary directory
            $this->cleanupTempDir($tempDir);
            $this->bundleReceipt = null;
        }
        
        $this->logPacket($bundleFile, 'IN', $processed > 0 ? 'processed' : 'empty');
        return $processed;
    }
    
    private function extractZipBundle($bundleFile, $tempDir)
    {
        $zip = new \ZipArchive();
        $result = $zip->open($bundleFile);
        
        if ($result !== TRUE) {
            throw new \Exception("Cannot open bundle file: $bundleFile (Error code: $result)");
        }
        
        try {
            // Extract all files to temporary directory
            if (!$zip->extractTo($tempDir)) {
                throw new \Exception("Cannot extract bundle to: $tempDir");
            }
            
            $zip->close();
            return $this->processExtractedPackets($tempDir);
        } catch (\Exception $e) {
            $zip->close();
            throw $e;
        }
    }

    private function extractBundleWithFallback(string $bundleFile, string $tempDir, bool $tryZipFirst): int
    {
        $errors = [];

        if ($tryZipFirst) {
            try {
                return $this->extractZipBundle($bundleFile, $tempDir);
            } catch (\Exception $e) {
                $errors[] = 'zip: ' . $e->getMessage();
            }
        }

        try {
            $processed = $this->extractExternalBundle($bundleFile, $tempDir);
            if ($processed >= 0) {
                return $processed;
            }
        } catch (\Exception $e) {
            $errors[] = 'external: ' . $e->getMessage();
        }

        if (!$tryZipFirst) {
            try {
                return $this->extractZipBundle($bundleFile, $tempDir);
            } catch (\Exception $e) {
                $errors[] = 'zip: ' . $e->getMessage();
            }
        }

        $detail = !empty($errors) ? ' (' . implode('; ', $errors) . ')' : '';
        throw new \Exception("Unsupported bundle format or extractor missing: " . basename($bundleFile) . $detail);
    }

    private function extractExternalBundle(string $bundleFile, string $tempDir): int
    {
        $commands = $this->getBundleExtractors();

        foreach ($commands as $commandTemplate) {
            $result = $this->runExtractorCommand($commandTemplate, $bundleFile, $tempDir);
            if ($result['exit_code'] === 0) {
                $this->log("[BINKD] Bundle extracted $bundleFile -> $tempDir using $commandTemplate");
                return $this->processExtractedPackets($tempDir);
            }

            $this->log("[BINKD] Bundle extractor failed ({$commandTemplate}): " . trim($result['stderr'] ?: $result['stdout']));
        }

        throw new \Exception("No external bundle extractor succeeded");
    }

    private function getBundleExtractors(): array
    {
        $raw = \BinktermPHP\Config::env('ARCMAIL_EXTRACTORS');
        if ($raw) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && !empty($decoded)) {
                return $decoded;
            }
        }

        return [
            '7z x -y -o{dest} {archive}',
            'unzip -o {archive} -d {dest}'
        ];
    }

    private function runExtractorCommand(string $commandTemplate, string $bundleFile, string $tempDir): array
    {
        $archive = escapeshellarg($bundleFile);
        $dest = escapeshellarg($tempDir);
        $command = str_replace(['{archive}', '{dest}'], [$archive, $dest], $commandTemplate);

        $descriptorSpec = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ];

        $this->log("runExtractorCommand($commandTemplate, $bundleFile, $tempDir", 'DEBUG');
        $process = proc_open($command, $descriptorSpec, $pipes, $this->inboundPath);
        if (!is_resource($process)) {
            return [
                'exit_code' => 1,
                'stdout' => '',
                'stderr' => 'Failed to start extractor command'
            ];
        }

        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return [
            'exit_code' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr
        ];
    }

    /**
     * Ensure a path is strictly underneath an allowed base directory.
     * Resolves symlinks and `..` segments before comparing.
     * Returns false if the path escapes the base or cannot be resolved.
     *
     * @param string $path     Path to check
     * @param string $base     Allowed base directory (must already exist)
     * @return bool
     */
    private function pathIsUnder(string $path, string $base): bool
    {
        $realBase = realpath($base);
        if ($realBase === false) {
            return false;
        }
        // For files that don't exist yet, resolve the parent directory
        $realPath = realpath($path);
        if ($realPath === false) {
            $realPath = realpath(dirname($path));
            if ($realPath === false) {
                return false;
            }
        }
        return str_starts_with($realPath . DIRECTORY_SEPARATOR, $realBase . DIRECTORY_SEPARATOR);
    }

    private function processExtractedPackets(string $tempDir): int
    {
        $processed = 0;

        // Guard: tempDir must be inside inbound to prevent operating on arbitrary paths
        if (!$this->pathIsUnder($tempDir, $this->inboundPath)) {
            $this->log("[BINKD] Security: tempDir '$tempDir' is outside inbound path, aborting extraction");
            return 0;
        }

        // Recursively find all files in the extracted bundle (archives may extract
        // into subdirectories, e.g. RETROPCK/ inside the temp dir)
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tempDir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        $pktFiles = [];
        $otherFiles = [];
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            // Guard: skip any file that escaped the temp dir via symlink or traversal
            if (!$this->pathIsUnder($file->getPathname(), $tempDir)) {
                $this->log("[BINKD] Security: skipping file outside tempDir: " . $file->getPathname());
                continue;
            }
            $ext = strtolower($file->getExtension());
            if ($ext === 'pkt') {
                $pktFiles[] = $file->getPathname();
            } else {
                $otherFiles[] = $file->getPathname();
            }
        }

        $this->log("[BINKD] Found " . count($pktFiles) . " packet files in extracted bundle");

        foreach ($pktFiles as $pktFile) {
            try {
                $this->log("[BINKD] Processing extracted packet: " . basename($pktFile));
                if ($this->processPacket($pktFile)) {
                    $processed++;
                }
                unlink($pktFile);
            } catch (\Exception $e) {
                $this->log("Error processing extracted packet $pktFile: " . $e->getMessage());
                $this->moveToErrorDir($pktFile);
            }
        }

        // Move any non-pkt files back to inbound so TIC processing can find them
        // (e.g. NIXLIST.Z65 or RETRONET.z65 bundled inside a day archive)
        foreach ($otherFiles as $file) {
            $dest = $this->inboundPath . '/' . basename($file);
            if (rename($file, $dest)) {
                $this->log("[BINKD] Moved non-packet file to inbound: " . basename($file));
                if ($this->bundleReceipt !== null) {
                    (new InboundReceipts($this->inboundPath))->inherit($this->bundleReceipt, basename($file));
                }
            } else {
                $this->log("[BINKD] Failed to move non-packet file to inbound: " . basename($file));
                unlink($file);
            }
        }

        return $processed;
    }

    /**
     * Recursively delete a temporary extraction directory.
     * Includes a path guard to prevent deletion of files outside inbound.
     *
     * @param string $tempDir Path to the temporary directory
     */
    private function cleanupTempDir(string $tempDir): void
    {
        if (!is_dir($tempDir)) {
            return;
        }

        // Guard: refuse to operate on anything outside the inbound directory
        if (!$this->pathIsUnder($tempDir, $this->inboundPath)) {
            $this->log("[BINKD] Security: refusing to clean up tempDir '$tempDir' outside inbound path");
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tempDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            // Guard each item individually against path traversal
            if (!$this->pathIsUnder($item->getPathname(), $tempDir)) {
                $this->log("[BINKD] Security: skipping item outside tempDir during cleanup: " . $item->getPathname());
                continue;
            }
            if ($item->isFile()) {
                unlink($item->getPathname());
            } elseif ($item->isDir()) {
                rmdir($item->getPathname());
            }
        }

        rmdir($tempDir);
    }

    private function isFidonetDayBundle($extension)
    {
        // Check for Fidonet daily bundle extensions: su0-suz, mo0-moz, etc.
        // ArcMail bundle sequence characters are base-36, not just decimal digits.
        if (strlen($extension) !== 3) {
            return false;
        }
        
        $dayPrefix = substr($extension, 0, 2);
        $daySequence = substr($extension, 2, 1);
        
        $validPrefixes = ['su', 'mo', 'tu', 'we', 'th', 'fr', 'sa'];
        return in_array($dayPrefix, $validPrefixes) && ctype_alnum($daySequence);
    }

    private function moveToErrorDir($file)
    {
        $errorDir = $this->inboundPath . '/error';
        if (!is_dir($errorDir)) {
            mkdir($errorDir, 0755, true);
        }
        $destFile = $errorDir . '/' . basename($file);
        
        // Handle duplicate filenames by appending timestamp
        if (file_exists($destFile)) {
            $pathInfo = pathinfo($destFile);
            $destFile = $errorDir . '/' . $pathInfo['filename'] . '_' . time() . '.' . $pathInfo['extension'];
        }
        
        rename($file, $destFile);
    }

    private function handleProcessedPacket($file)
    {
        if ($this->config->getPreserveProcessedPackets()) {
            // Move to processed folder
            $processedDir = $this->config->getProcessedPacketsPath();
            $destFile = $processedDir . DIRECTORY_SEPARATOR . basename($file);
            
            // Handle duplicate filenames by appending timestamp
            if (file_exists($destFile)) {
                $pathInfo = pathinfo($destFile);
                $destFile = $processedDir . DIRECTORY_SEPARATOR . $pathInfo['filename'] . '_' . time() . '.' . $pathInfo['extension'];
            }
            
            rename($file, $destFile);
            $this->log("[BINKD] Moved processed packet to: " . basename($destFile));
        } else {
            // Delete the packet (default behavior)
            unlink($file);
        }
    }

    /**
     * Generate message ID using CRC32B hash
     * Format: <8-character-hex-crc32>
     */
    private function generateMessageId($fromName, $toName, $subject, $nodeAddress)
    {
        // Get current timestamp in microseconds for more uniqueness
        $timestamp = microtime(true);
        
        // Create the data string to hash (from, to, subject, timestamp)
        $dataString = $fromName . $toName . $subject . $timestamp;
        
        // Generate CRC32B hash and convert to uppercase hex (8 characters)
        $crc32 = sprintf('%08X', crc32($dataString));
        
        return $crc32;
    }
    
    /**
     * Get the original message's MSGID for REPLY kludge generation
     */
    private function getOriginalMessageId($messageId, $messageType = 'netmail')
    {
        $table = $messageType === 'echomail' ? 'echomail' : 'netmail';
        
        $stmt = $this->db->prepare("SELECT message_id FROM {$table} WHERE id = ?");
        $stmt->execute([$messageId]);
        $originalMessage = $stmt->fetch();
        
        if (!$originalMessage || empty($originalMessage['message_id'])) {
            return null;
        }
        
        // Return the stored MSGID (format: "address hash")
        return $originalMessage['message_id'];
    }

    /**
     * Clean up old packet records older than 6 months
     * Returns the number of records deleted
     */
    public function cleanupOldPackets()
    {
        $stmt = $this->db->prepare("
            DELETE FROM packets 
            WHERE created_at < NOW() - INTERVAL '6 months'
        ");
        
        $stmt->execute();
        $deletedCount = $stmt->rowCount();

        if($deletedCount)
            $this->log("[BINKD] Cleaned up {$deletedCount} old packet records");

        return $deletedCount;
    }

    /**
     * Extract REPLY MSGID from kludge lines for threading
     */
    private function extractReplyFromKludge($kludgeLines)
    {
        if (empty($kludgeLines)) {
            return null;
        }

        // Look for REPLY: line in kludge
        $lines = explode("\n", $kludgeLines);
        foreach ($lines as $line) {
            $line = trim($line);
            // Check for REPLY kludge (starts with \x01 or ^A)
            if (preg_match('/^\x01REPLY:\s*(.+)$/i', $line, $matches)) {
                return trim($matches[1]);
            }
            // Also handle ^A notation (visible ^A character)
            if (preg_match('/^\^AREPLY:\s*(.+)$/i', $line, $matches)) {
                return trim($matches[1]);
            }
            // Also handle plain REPLY: without control character
            if (preg_match('/^REPLY:\s*(.+)$/i', $line, $matches)) {
                return trim($matches[1]);
            }
        }

        return null;
    }

    private function buildMsgidAddress(string $fromAddress, ?string $domain = null): string
    {
        if (strpos($fromAddress, '@') !== false) {
            return $fromAddress;
        }

        $resolvedDomain = trim((string)($domain ?? ''));
        if ($resolvedDomain === '') {
            try {
                $resolvedDomain = (string)($this->config->getDomainByAddress($fromAddress) ?: '');
            } catch (\Throwable $e) {
                $resolvedDomain = '';
            }
        }

        return $resolvedDomain !== '' ? $fromAddress . '@' . $resolvedDomain : $fromAddress;
    }
}

