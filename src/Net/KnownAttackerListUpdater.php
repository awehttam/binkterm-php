<?php

namespace BinktermPHP\Net;

use BinktermPHP\Config;

/**
 * Downloads NetAPI's list of addresses that recently attacked its honeypots and
 * refreshes the known_attacker_ips cache table used by the registration
 * screening feature.
 *
 * The list is published under CC BY 4.0, which requires a link to
 * https://netapi.com/compromised-ips/ wherever the data is shown or shared.
 *
 * Shared by scripts/update_known_attacker_list.php (manual/cron use) and the
 * binkp scheduler's gated refresh.
 */
class KnownAttackerListUpdater extends CachedListUpdater
{
    public const LIST_NAME = 'known_attacker_ips';

    public function listName(): string
    {
        return self::LIST_NAME;
    }

    protected function valueColumn(): string
    {
        return 'ip_address';
    }

    protected function valuePlaceholder(): string
    {
        return '?::inet';
    }

    protected function entryNoun(): string
    {
        return 'attacker IPs';
    }

    protected function sourceUrl(): string
    {
        return Config::env('KNOWN_ATTACKER_LIST_URL', 'https://netapi.com/api2/netapi-compromised-ips.txt');
    }

    protected function parseLine(string $line): ?string
    {
        return filter_var($line, FILTER_VALIDATE_IP) !== false ? $line : null;
    }
}
