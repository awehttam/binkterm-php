<?php

declare(strict_types=1);

namespace BinktermPHP\Security;

use BinktermPHP\UserMeta;

/**
 * The account-level authenticator app (TOTP) enrollment.
 *
 * One secret is shared by every feature that signs a user in with an
 * authenticator code. Each feature ("use") has its own enabled flag, and the
 * secret is deleted only when no use is left.
 */
class AccountAuthenticator
{
    public const USE_PACKETBBS = 'packetbbs';
    public const USE_TERMINAL = 'terminal';

    private const FLAGS = [
        self::USE_PACKETBBS => 'packet_bbs_totp_enabled',
        self::USE_TERMINAL  => 'terminal_totp_enabled',
    ];

    private const SECRET_KEY = 'totp_secret';
    private const PENDING_KEY = 'totp_pending_secret';

    private UserMeta $meta;

    public function __construct(?UserMeta $meta = null)
    {
        $this->meta = $meta ?? new UserMeta();
    }

    public function getSecret(int $userId): ?string
    {
        $secret = $this->meta->getValue($userId, self::SECRET_KEY);
        return ($secret === null || $secret === '') ? null : $secret;
    }

    public function isEnabled(int $userId, string $use): bool
    {
        return $this->meta->getValue($userId, self::FLAGS[$use]) === '1' && $this->getSecret($userId) !== null;
    }

    /**
     * Create a new pending secret. The active secret keeps working until the
     * new one is confirmed with a code.
     */
    public function beginSetup(int $userId): string
    {
        $secret = Totp::generateSecret();
        $this->meta->setValue($userId, self::PENDING_KEY, $secret);
        return $secret;
    }

    public function hasPendingSetup(int $userId): bool
    {
        return (string)$this->meta->getValue($userId, self::PENDING_KEY) !== '';
    }

    /**
     * Turn a use on by confirming a code. A pending secret is promoted to the
     * active one; without a pending secret the code must match the existing one.
     */
    public function confirm(int $userId, string $code, string $use): bool
    {
        $pending = (string)$this->meta->getValue($userId, self::PENDING_KEY);
        if ($pending !== '' && Totp::verifyCode($pending, $code)) {
            $this->meta->setValue($userId, self::SECRET_KEY, $pending);
            $this->meta->setValue($userId, self::PENDING_KEY, null);
            $this->meta->setValue($userId, self::FLAGS[$use], '1');
            return true;
        }

        $secret = $this->getSecret($userId);
        if ($secret !== null && Totp::verifyCode($secret, $code)) {
            $this->meta->setValue($userId, self::FLAGS[$use], '1');
            return true;
        }

        return false;
    }

    public function disable(int $userId, string $use): void
    {
        $this->meta->setValue($userId, self::FLAGS[$use], null);
        $this->meta->setValue($userId, self::PENDING_KEY, null);

        foreach (self::FLAGS as $flag) {
            if ($this->meta->getValue($userId, $flag) === '1') {
                return;
            }
        }
        $this->meta->setValue($userId, self::SECRET_KEY, null);
    }
}
