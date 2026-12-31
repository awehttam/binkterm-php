<?php

declare(strict_types=1);

namespace BinktermPHP\Security;

use BinktermPHP\ActivityTracker;
use BinktermPHP\Auth;
use BinktermPHP\BbsConfig;
use BinktermPHP\Binkp\Config\BinkpConfig;
use BinktermPHP\Database;
use BinktermPHP\I18n\Translator;
use BinktermPHP\Mail;
use BinktermPHP\UserMeta;
use PDO;

/**
 * Out-of-band sign-in for the terminal server: emailed one-time codes and
 * authenticator app codes that replace the password, plus the per-user block on
 * password sign-in over plain Telnet.
 *
 * Signing in with a code is only reachable from the terminal daemons, which call
 * this class directly. There is deliberately no HTTP endpoint for it.
 */
class TerminalSignIn
{
    private const EMAIL_KEY = 'terminal_signin_email';
    private const BLOCK_KEY = 'terminal_block_plaintext';

    public const CODE_LIFETIME_SECONDS = 600;
    private const CODE_MAX_GUESSES = 5;
    private const SEND_WINDOW_SECONDS = 900;
    private const SENDS_PER_ACCOUNT = 3;
    private const SENDS_PER_IP = 10;

    private PDO $db;
    private UserMeta $meta;
    private AccountAuthenticator $authenticator;
    private Mail $mail;

    public function __construct(?PDO $db = null, ?Mail $mail = null)
    {
        $this->db = $db ?? Database::getLivePdo();
        $this->meta = new UserMeta();
        $this->authenticator = new AccountAuthenticator($this->meta);
        $this->mail = $mail ?? new Mail();
    }

    public static function isFeatureEnabled(): bool
    {
        return (bool)BbsConfig::getFeatureSetting('terminal_code_signin', true);
    }

    public function isMailAvailable(): bool
    {
        return $this->mail->isEnabled();
    }

    /**
     * @return array<string, bool> Current opt-in state. "_enabled" is what the
     *         user chose; "_active" is whether it works right now.
     */
    public function getStatus(int $userId): array
    {
        $feature = self::isFeatureEnabled();
        $verified = (string)$this->meta->getValue($userId, self::EMAIL_KEY);
        $current = $this->currentEmail($userId);

        $emailEnabled = $verified !== '';
        $emailMatches = $emailEnabled && strcasecmp($verified, $current) === 0;
        $emailActive = $feature && $emailMatches && $this->isMailAvailable();
        $totpEnabled = $this->authenticator->isEnabled($userId, AccountAuthenticator::USE_TERMINAL);
        $totpActive = $feature && $totpEnabled;
        $blockSet = $this->meta->getValue($userId, self::BLOCK_KEY) === '1';

        return [
            'feature'          => $feature,
            'mail_available'   => $this->isMailAvailable(),
            'has_email'        => $current !== '',
            'email_enabled'    => $emailEnabled,
            'email_active'     => $emailActive,
            'email_unverified' => $emailEnabled && !$emailMatches,
            'totp_enrolled'    => $this->authenticator->getSecret($userId) !== null,
            'totp_enabled'     => $totpEnabled,
            'totp_active'      => $totpActive,
            'block_set'        => $blockSet,
            'block_active'     => $blockSet && ($emailActive || $totpActive),
        ];
    }

    /** Whether a correct password must still be refused on plain Telnet. */
    public function isPlaintextPasswordBlocked(int $userId): bool
    {
        return $this->getStatus($userId)['block_active'];
    }

    // ===== OPT-IN =====

    /**
     * Send a confirmation code to the account's email address.
     *
     * @return string|null Challenge to pass to confirmEmail(), or null when no
     *         code could be sent (no address, no SMTP, send limit reached).
     */
    public function startEmailVerification(int $userId, string $ip): ?string
    {
        $email = $this->currentEmail($userId);
        if (!self::isFeatureEnabled() || !$this->isMailAvailable() || $email === '') {
            return null;
        }

        $identifier = 'verify:' . $userId;
        if (!$this->maySend($identifier, $ip)) {
            return null;
        }

        [$challenge, $code] = $this->storeCode('verify', $userId, $identifier, $ip, $email);
        $sent = $this->sendTranslated($userId, $email, 'ui.email.terminal_signin.verify', ['code' => $code]);

        return $sent ? $challenge : null;
    }

    public function confirmEmail(int $userId, string $challenge, string $code): bool
    {
        $row = $this->consumeCode('verify', $challenge, $code);
        if ($row === null || (int)$row['user_id'] !== $userId
            || strcasecmp((string)$row['email'], $this->currentEmail($userId)) !== 0) {
            return false;
        }

        $this->meta->setValue($userId, self::EMAIL_KEY, (string)$row['email']);
        $this->notify($userId, 'email_on');
        return true;
    }

    public function disableEmail(int $userId): void
    {
        $verified = (string)$this->meta->getValue($userId, self::EMAIL_KEY);
        if ($verified === '') {
            return;
        }
        $this->meta->setValue($userId, self::EMAIL_KEY, null);
        $this->clearBlockWithoutMethod($userId);
        $this->notify($userId, 'email_off', $verified);
    }

    public function enableTotp(int $userId, string $code): bool
    {
        if (!self::isFeatureEnabled()
            || !$this->authenticator->confirm($userId, $code, AccountAuthenticator::USE_TERMINAL)) {
            return false;
        }
        $this->notify($userId, 'totp_on');
        return true;
    }

    public function disableTotp(int $userId): void
    {
        $wasEnabled = $this->authenticator->isEnabled($userId, AccountAuthenticator::USE_TERMINAL);
        $this->authenticator->disable($userId, AccountAuthenticator::USE_TERMINAL);
        $this->clearBlockWithoutMethod($userId);
        if ($wasEnabled) {
            $this->notify($userId, 'totp_off');
        }
    }

    /** @return bool False when there is no active method to fall back on. */
    public function setBlock(int $userId, bool $blocked): bool
    {
        $status = $this->getStatus($userId);
        if ($blocked && !$status['email_active'] && !$status['totp_active']) {
            return false;
        }
        if ($blocked !== $status['block_set']) {
            $this->meta->setValue($userId, self::BLOCK_KEY, $blocked ? '1' : null);
            $this->notify($userId, $blocked ? 'block_on' : 'block_off');
        }
        return true;
    }

    /** Tell the verified address that the account email changed. */
    public function handleEmailChanged(int $userId, string $oldEmail, string $newEmail): void
    {
        $verified = (string)$this->meta->getValue($userId, self::EMAIL_KEY);
        if ($verified !== '' && strcasecmp(trim($oldEmail), trim($newEmail)) !== 0) {
            $this->notify($userId, 'email_changed', $verified);
        }
    }

    // ===== SIGN-IN =====

    /**
     * Prepare an emailed login code. The same kind of challenge is returned
     * whether or not the account exists or can receive a code, and nothing is
     * sent until the returned callable runs, so the caller can print its prompt
     * first.
     *
     * @return array{challenge: string, send: callable(): void}
     */
    public function createEmailLogin(string $username, string $ip): array
    {
        $user = $this->findUser($username);
        $identifier = LoginThrottle::normalizeIdentifier($user['username'] ?? $username);

        $recipient = null;
        if ($user !== null && $this->getStatus((int)$user['id'])['email_active']) {
            $recipient = (string)$user['email'];
        }

        $allowed = $this->maySend($identifier, $ip);
        if (!$allowed) {
            $recipient = null;
        }

        [$challenge, $code] = $this->storeCode(
            'login',
            $recipient !== null ? (int)$user['id'] : null,
            $identifier,
            $ip,
            $recipient
        );

        $send = function () use ($user, $recipient, $code): void {
            if ($recipient !== null) {
                $this->sendTranslated((int)$user['id'], $recipient, 'ui.email.terminal_signin.login', ['code' => $code]);
            }
        };

        return ['challenge' => $challenge, 'send' => $send];
    }

    /**
     * Complete a sign-in with an emailed code.
     *
     * @return array{session: string, csrf_token: string, username: string}|null
     */
    public function loginWithEmailCode(string $username, string $challenge, string $code, string $ip, string $service): ?array
    {
        return $this->attemptLogin($username, $ip, $service, function (array $user) use ($challenge, $code): bool {
            $row = $this->consumeCode('login', $challenge, $code);
            return $row !== null
                && (int)$row['user_id'] === (int)$user['id']
                && $this->getStatus((int)$user['id'])['email_active'];
        });
    }

    /**
     * Complete a sign-in with an authenticator app code.
     *
     * @return array{session: string, csrf_token: string, username: string}|null
     */
    public function loginWithTotp(string $username, string $code, string $ip, string $service): ?array
    {
        return $this->attemptLogin($username, $ip, $service, function (array $user) use ($code): bool {
            $userId = (int)$user['id'];
            $secret = $this->authenticator->getSecret($userId);
            return $secret !== null
                && $this->getStatus($userId)['totp_active']
                && Totp::verifyCode($secret, $code, $this->db, $userId);
        });
    }

    /**
     * Throttle, verify and open a session the same way a password login does.
     *
     * @param callable(array): bool $verify
     */
    private function attemptLogin(string $username, string $ip, string $service, callable $verify): ?array
    {
        $throttle = new LoginThrottle($this->db);
        if (!self::isFeatureEnabled() || !$throttle->isAllowed($username, $ip)) {
            return null;
        }

        $user = $this->findUser($username);
        if ($user === null || !$verify($user)) {
            $throttle->recordFailure($username, $ip);
            $throttle->cleanOld();
            return null;
        }
        $throttle->recordSuccess($username);

        $userId = (int)$user['id'];
        $auth = new Auth();
        $auth->updateLastLogin($userId);
        $sessionId = $auth->createSessionForConnection($userId, $service, $ip);
        $csrfToken = bin2hex(random_bytes(32));
        $this->meta->setValue($userId, 'csrf_token', $csrfToken);
        ActivityTracker::trackLogin($userId, $service, $ip);

        return ['session' => $sessionId, 'csrf_token' => $csrfToken, 'username' => (string)$user['username']];
    }

    // ===== INTERNALS =====

    /** Matches the account the way password login does (username or real name, active only). */
    private function findUser(string $username): ?array
    {
        $username = trim($username);
        $stmt = $this->db->prepare(
            'SELECT id, username, email FROM users
             WHERE (LOWER(username) = LOWER(?) OR LOWER(real_name) = LOWER(?)) AND is_active = TRUE
             LIMIT 1'
        );
        $stmt->execute([$username, $username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        return $user ?: null;
    }

    private function currentEmail(int $userId): string
    {
        $stmt = $this->db->prepare('SELECT email FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        return trim((string)$stmt->fetchColumn());
    }

    private function clearBlockWithoutMethod(int $userId): void
    {
        if ((string)$this->meta->getValue($userId, self::EMAIL_KEY) === ''
            && !$this->authenticator->isEnabled($userId, AccountAuthenticator::USE_TERMINAL)) {
            $this->meta->setValue($userId, self::BLOCK_KEY, null);
        }
    }

    private function maySend(string $identifier, string $ip): bool
    {
        $this->db->exec("DELETE FROM terminal_signin_codes WHERE created_at < NOW() - INTERVAL '1 hour'");

        if ($this->recentRequests('identifier', $identifier) >= self::SENDS_PER_ACCOUNT) {
            return false;
        }

        // Without TERMINAL_REGISTRATION_SECRET web requests from the terminal
        // all come from the server itself; a loopback address identifies nobody.
        if ($ip === '' || $ip === '::1' || str_starts_with($ip, '127.')) {
            return true;
        }
        return $this->recentRequests('ip_address', $ip) < self::SENDS_PER_IP;
    }

    /** Requests that resulted in a stored code, including ones for unknown accounts. */
    private function recentRequests(string $column, string $value): int
    {
        $column = $column === 'ip_address' ? 'ip_address' : 'identifier';
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM terminal_signin_codes
             WHERE $column = ? AND created_at > NOW() - INTERVAL '1 second' * ?"
        );
        $stmt->execute([$value, self::SEND_WINDOW_SECONDS]);
        return (int)$stmt->fetchColumn();
    }

    /** @return array{0: string, 1: string} Challenge and plain code. Only hashes are stored. */
    private function storeCode(string $purpose, ?int $userId, string $identifier, string $ip, ?string $email): array
    {
        $challenge = bin2hex(random_bytes(32));
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $stmt = $this->db->prepare(
            "INSERT INTO terminal_signin_codes
                 (purpose, user_id, identifier, ip_address, email, code_hash, challenge_hash, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW() + INTERVAL '1 second' * ?)"
        );
        $stmt->execute([
            $purpose,
            $userId,
            mb_substr($identifier, 0, 255),
            $ip !== '' ? $ip : null,
            $email,
            password_hash($code, PASSWORD_DEFAULT),
            hash('sha256', $challenge),
            self::CODE_LIFETIME_SECONDS,
        ]);

        return [$challenge, $code];
    }

    /** Count a guess and, when the code is right, use it up. */
    private function consumeCode(string $purpose, string $challenge, string $code): ?array
    {
        $stmt = $this->db->prepare(
            'UPDATE terminal_signin_codes SET attempts = attempts + 1
             WHERE challenge_hash = ? AND purpose = ? AND consumed_at IS NULL
               AND expires_at > NOW() AND attempts < ?
             RETURNING id, user_id, email, code_hash'
        );
        $stmt->execute([hash('sha256', $challenge), $purpose, self::CODE_MAX_GUESSES]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || !password_verify(trim($code), (string)$row['code_hash']) || $row['user_id'] === null) {
            return null;
        }

        $stmt = $this->db->prepare(
            'UPDATE terminal_signin_codes SET consumed_at = NOW() WHERE id = ? AND consumed_at IS NULL'
        );
        $stmt->execute([$row['id']]);

        return $stmt->rowCount() === 1 ? $row : null;
    }

    /** Email the verified address about a change to how the account signs in. */
    private function notify(int $userId, string $event, ?string $address = null): void
    {
        $address ??= (string)$this->meta->getValue($userId, self::EMAIL_KEY);
        if ($address !== '') {
            $this->sendTranslated($userId, $address, 'ui.email.terminal_signin.' . $event, []);
        }
    }

    /**
     * Send the "<key>.subject" / "<key>.body" pair from the common catalog, in
     * the recipient's saved language. The request that triggers a message may
     * come from nobody yet (login) or from someone else (an admin).
     */
    private function sendTranslated(int $userId, string $to, string $key, array $params): bool
    {
        $stmt = $this->db->prepare('SELECT locale FROM user_settings WHERE user_id = ?');
        $stmt->execute([$userId]);
        $locale = (string)$stmt->fetchColumn();

        try {
            $system = (string)BinkpConfig::getInstance()->getSystemName();
        } catch (\Throwable $e) {
            $system = 'BinktermPHP';
        }
        $params += ['system' => $system];

        $translator = new Translator();
        $subject = $translator->translate($key . '.subject', $params, $locale, ['common']);
        $body = $translator->translate($key . '.body', $params, $locale, ['common']);

        return $this->mail->sendMail($to, $subject, nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')), $body);
    }
}
