<?php

namespace BinktermPHP\TelnetServer;

use BinktermPHP\Security\TerminalSignIn;
use BinktermPHP\Binkp\Config\BinkpConfig;
use BinktermPHP\Binkp\Logger;
use BinktermPHP\BbsConfig;
use BinktermPHP\Config;
use BinktermPHP\I18n\Translator;
use BinktermPHP\Version;

/**
 * BbsSession — handles a single authenticated BBS session over any transport.
 *
 * Extracted from TelnetServer so that both the Telnet daemon and the SSH daemon
 * can share identical BBS logic (menus, mail, editor, polls, doors, etc.).
 *
 * Transport-specific differences are gated on $isSsh / $isTls:
 *  - SSH:    skips TELNET negotiation, ESC challenge, and echo IAC commands.
 *            The SSH layer handles terminal setup; BbsSession just reads/writes
 *            the plaintext channel socket.
 *  - Telnet: full TELNET protocol negotiation and anti-bot ESC challenge.
 *  - TLS:    banner shows the encrypted-connection indicator.
 */
class BbsSession
{
    // ===== TELNET PROTOCOL CONSTANTS =====
    private const IAC         = 255;
    private const OPT_BINARY  = 0;
    private const DONT        = 254;
    private const TELNET_DO   = 253;
    private const WONT        = 252;
    private const WILL        = 251;
    private const SB          = 250;
    private const SE          = 240;
    private const OPT_ECHO    = 1;
    private const OPT_SUPPRESS_GA = 3;
    private const OPT_NAWS    = 31;
    private const OPT_LINEMODE = 34;
    private const OPT_TTYPE   = 24;

    // ===== KEY SEQUENCE CONSTANTS =====
    private const KEY_UP     = "\033[A";
    private const KEY_DOWN   = "\033[B";
    private const KEY_RIGHT  = "\033[C";
    private const KEY_LEFT   = "\033[D";
    private const KEY_HOME   = "\033[H";
    private const KEY_END    = "\033[F";
    private const KEY_DELETE = "\033[3~";
    private const KEY_PGUP   = "\033[5~";
    private const KEY_PGDOWN = "\033[6~";
    private const KEY_SHIFT_TAB = "\033[Z";
    // Legacy ANSI-BBS/ANSI.SYS key sequences (used by SyncTerm and ZOC in
    // their classic ANSI-BBS/CP437 terminal mode, per Synchronet's cterm.c
    // ansi_keys table) instead of the xterm/vt220 sequences above.
    private const KEY_END_ALT    = "\033[K";
    private const KEY_PGUP_ALT   = "\033[V";
    private const KEY_PGDOWN_ALT = "\033[U";

    // ===== ANSI COLOR CONSTANTS =====
    private const ANSI_RESET   = "\033[0m";
    private const ANSI_BOLD    = "\033[1m";
    private const ANSI_DIM     = "\033[2m";
    private const ANSI_BLUE    = "\033[34m";
    private const ANSI_CYAN    = "\033[36m";
    private const ANSI_GREEN   = "\033[32m";
    private const ANSI_YELLOW  = "\033[33m";
    private const ANSI_MAGENTA = "\033[35m";
    private const ANSI_RED     = "\033[31m";
    private const ANSI_BG_BLUE = "\033[44m";

    // ===== IDLE TIMEOUT CONSTANTS =====
    /**
     * Idle-timeout defaults, in seconds.
     *
     * An authenticated session uses {@see AUTH_IDLE_WARNING_DEFAULT} /
     * {@see AUTH_IDLE_DISCONNECT_DEFAULT} (a server-side session-init response may
     * still override these with sysop-configured values).
     *
     * The pre-authentication phase — the login / register / reset-password
     * prompts — instead uses a deliberately short window
     * ({@see PREAUTH_IDLE_TIMEOUT_DEFAULT}, tunable via the
     * `TELNET_PREAUTH_IDLE_TIMEOUT` env var). Idle Telnet scanners routinely
     * connect and then sit silent; each such socket pins a forked handler.
     * Shortening only the pre-auth deadline releases those handlers in ~90s
     * instead of ~7 minutes without affecting a human who is reading the login
     * screen and typing — any keystroke before authentication refreshes the
     * timer. This is idle-socket hygiene, not a claim of abuse prevention.
     */
    public const AUTH_IDLE_WARNING_DEFAULT = 300;
    public const AUTH_IDLE_DISCONNECT_DEFAULT = 420;
    public const PREAUTH_IDLE_TIMEOUT_DEFAULT = 90;

    /**
     * Sentinel returned by {@see readTelnetLine()} when it consumed only Telnet
     * protocol chatter (negotiation, terminal reports) with no application line
     * started and nothing more immediately readable. It tells the idle-aware
     * caller to yield and re-check its deadline rather than block on the next
     * byte. Contains a NUL, so it can never collide with a real input line.
     */
    private const LINE_CHATTER_ONLY = "\x00chatter-only";

    /** @var resource */
    private $conn;

    /** Seconds between re-validations of the logged-in web auth session. */
    private const AUTH_SESSION_RECHECK_SECONDS = 30;
    private ?string $authSessionId = null;
    private int $authSessionCheckedAt = 0;
    private bool $authSessionRevoked = false;
    private string $apiBase;
    private bool $debug;
    private bool $insecure;
    private bool $isTls;
    private bool $isSsh;
    private bool $tlsEnabled;
    private int $tlsPort;
    private ?Logger $logger;
    private bool $asciiTextMode;
    private bool $syncTermStatusLineDisabled = false;
    /** @var string Terminal character set: 'utf8', 'cp437', or 'ascii' */
    private string $terminalCharset = 'ascii';
    /** @var bool Whether ANSI color is enabled for this terminal */
    private bool $ansiColorEnabled = true;
    /** @var bool Whether the terminal supports Sixel graphics (Primary DA attribute 4) */
    private bool $sixelSupported = false;
    private array $failedLoginAttempts = [];
    private Translator $translator;
    private string $systemLocale;
    private ?string $peerName;
    private ?string $peerIp;

    /**
     * Pre-authenticated session data supplied by SSH layer.
     * When set, the login UI is skipped and this session is used directly.
     * Keys: 'session' (cookie), 'username', 'csrf_token'.
     *
     * @var array|null
     */
    private ?array $preAuthSession;

    /**
     * @param resource    $conn           Bidirectional socket for this session
     * @param string      $apiBase        BBS API base URL
     * @param bool        $debug          Enable verbose debug output
     * @param bool        $insecure       Disable SSL cert verification on API calls
     * @param bool        $isTls          Connection arrived on the TLS port
     * @param bool        $isSsh          Connection arrived via SSH (skip TELNET protocol)
     * @param bool        $tlsEnabled     Whether TLS is enabled on the server (for banner hint)
     * @param int         $tlsPort        TLS port number (for banner hint)
     * @param Logger|null $logger          Logger instance, or null for no logging
     * @param array|null  $preAuthSession Pre-authenticated user data from SSH layer
     * @param string|null $peerName       Peer address captured at accept time
     * @param string|null $peerIp         Parsed peer IP captured at accept time
     */
    public function __construct(
        $conn,
        string $apiBase,
        bool $debug,
        bool $insecure,
        bool $isTls,
        bool $isSsh,
        bool $tlsEnabled = true,
        int $tlsPort = 8023,
        ?Logger $logger = null,
        ?array $preAuthSession = null,
        ?string $peerName = null,
        ?string $peerIp = null
    ) {
        $this->conn           = $conn;
        $this->apiBase        = rtrim($apiBase, '/');
        $this->debug          = $debug;
        $this->insecure       = $insecure;
        $this->isTls          = $isTls;
        $this->isSsh          = $isSsh;
        $this->tlsEnabled     = $tlsEnabled;
        $this->tlsPort        = $tlsPort;
        $this->logger         = $logger;
        // Conservative default for Telnet until terminal capabilities are known.
        $this->asciiTextMode  = !$this->isSsh;
        $this->preAuthSession = $preAuthSession;
        $this->translator     = new Translator();
        $this->systemLocale   = (string)Config::env('I18N_DEFAULT_LOCALE', 'en');
        $this->peerName       = $peerName;
        $this->peerIp         = $peerIp;
    }

    // ===== PUBLIC INTERFACE =====

    /**
     * Run the BBS session from start (banner / login) to finish (logout / disconnect).
     *
     * @param bool $forked True when running inside a pcntl_fork() child — causes
     *                     exit(0) instead of return on session end.
     */
    public function run(bool $forked): void
    {
        $conn = $this->conn;
        stream_set_timeout($conn, 300);
        stream_set_write_buffer($conn, 0); // Disable write buffering so banner/prompts are sent immediately

        // Make every API call for this session carry the real end-user address
        // (the daemon proxies all API traffic through the server). See
        // Auth::resolveClientIp(). Set here — one forked process per connection.
        TelnetUtils::setClientContext(
            $this->peerIp,
            Config::terminalRegistrationSecret()
        );

        $state = [
            'telnet_mode' => null,
            'input_echo'  => true,
            'cols'        => 80,
            'rows'        => 24,
            'terminal_type' => '',
            'terminal_info_logged' => false,
            'last_activity'          => time(),
            'idle_warned'            => false,
            'idle_warning_timeout'   => self::AUTH_IDLE_WARNING_DEFAULT,
            'idle_disconnect_timeout'=> self::AUTH_IDLE_DISCONNECT_DEFAULT,
            'pushback' => '',
            'locale'   => $this->systemLocale,
            'isTls'    => $this->isTls,
            'isSsh'    => $this->isSsh,
        ];

        // Seed terminal size and TERM type from SSH pty-req if provided. SSH conveys
        // TERM out-of-band (pty-req) rather than telnet's in-band TTYPE negotiation,
        // so this is the only way it reaches $state for SSH sessions.
        if ($this->preAuthSession !== null) {
            if (!empty($this->preAuthSession['cols'])) { $state['cols'] = (int)$this->preAuthSession['cols']; }
            if (!empty($this->preAuthSession['rows'])) { $state['rows'] = (int)$this->preAuthSession['rows']; }
            if (!empty($this->preAuthSession['term_type'])) {
                $state['terminal_type'] = strtoupper(trim((string)$this->preAuthSession['term_type']));
            }
            if (array_key_exists('sixel_supported', $this->preAuthSession)) {
                $this->sixelSupported = (bool)$this->preAuthSession['sixel_supported'];
            }
        }

        if ($this->debug) {
            $this->log("Connection initialized: screen size {$state['cols']}x{$state['rows']}");
        }

        $shouldThrottle = false;
        if (!$this->isSsh) {
            $shouldThrottle = BbsConfig::getTerminalThrottleSpeed();
        } else {
            $shouldThrottle = BbsConfig::getTerminalThrottleSsh();
        }

        if ($shouldThrottle) {
            $baud = BbsConfig::getTerminalThrottleBaud();
            TelnetUtils::setThrottleBaud($baud);
            if ($this->debug) {
                $this->log("Dialup baud throttling active at {$baud} baud");
            }
        } else {
            TelnetUtils::setThrottleBaud(0);
        }

        if (!$this->isSsh) {
            if ($this->detectRloginHandshake($conn, $state)) {
                if ($this->debug) { $this->log('RLogin startup: ANSI enabled via RLogin handshake'); }
                $this->probeSixelSupport($conn, $state);
            } else {
                $this->negotiateTelnet($conn);
                // TLS telnet clients commonly delay TELNET option replies until after
                // they see visible output. Blocking on TTYPE before the banner causes
                // a blank-screen stall on port 8023. Skip the TTYPE probe for TLS and
                // proceed immediately: charset stays at the conservative ASCII default
                // until saved settings are applied post-login (or the detection wizard
                // runs for new users). ANSI color is assumed because virtually all TLS
                // telnet clients are modern and color-capable.
                if ($this->isTls) {
                    $this->ansiColorEnabled = true;
                    TelnetUtils::setAnsiColorEnabled(true);
                    if ($this->debug) { $this->log('TLS startup: ANSI enabled; charset deferred to saved settings'); }
                    $this->probeSixelSupport($conn, $state);
                } else {
                    // Probe ANSI support before showing the banner by doing the TTYPE
                    // handshake properly: send TTYPE SEND only after receiving WILL TTYPE,
                    // then use the IS response to determine color capability.
                    // Default to no color until confirmed; SSH clients are assumed ANSI.
                    $this->ansiColorEnabled = false;
                    TelnetUtils::setAnsiColorEnabled(false);
                    if ($this->probeAnsiSupport($conn, $state)) {
                        $this->ansiColorEnabled = true;
                        TelnetUtils::setAnsiColorEnabled(true);
                        if ($this->debug) { $this->log('ANSI auto-detect: ANSI color enabled'); }
                        $this->probeSixelSupport($conn, $state);
                    } else {
                        if ($this->debug) { $this->log('ANSI auto-detect: TTYPE absent or dumb terminal, defaulting to plain ASCII'); }
                    }
                }
            }
        } else {
            // SSH capability probing is handled in SshSession before BbsSession
            // starts so that DA replies cannot leak into prompt input. At this
            // point sixelSupported may already be seeded via preAuthSession.
        }

        if (!$this->peerName || !$this->peerIp) {
            $this->writeLine($conn, "I don't know who you are.");
            $this->log("Connection with no peer address — dropped");
            fclose($conn);
            if ($forked) { exit(0); }
            return;
        }
        $peerName = $this->peerName;
        $peerIp   = $this->peerIp;

        if ($this->isRateLimited($peerIp)) {
            $this->writeLine($conn, '');
            $this->writeLine($conn, $this->colorize(
                $this->t('ui.terminalserver.server.rate_limited', 'Too many failed login attempts. Please try again later.', [], $state['locale']),
                self::ANSI_RED
            ));
            $this->writeLine($conn, '');
            $this->log("Rate limited connection from {$peerName}");
            fclose($conn);
            if ($forked) { exit(0); }
            return;
        }

        $this->showLoginBanner($conn, $state);

        // if (!$this->isSsh && !$this->requireEscapeKey($conn, $state)) {
        //     $this->log("Bot/timeout on ESC challenge from {$peerName} - connection dropped");
        //     fclose($conn);
        //     if ($forked) { exit(0); }
        //     return;
        // }

        // ===== LOGIN / REGISTER =====

        $loginResult = null;

        if ($this->preAuthSession !== null && isset($this->preAuthSession['session'])) {
            // SSH: already authenticated at the protocol layer
            $loginResult = $this->preAuthSession;
        } else {
            // Shorten the idle deadline for the pre-auth prompts only. Applied
            // here, inside the interactive-login branch, so an SSH session
            // (already authenticated at the protocol layer, handled above) never
            // enters this window.
            $this->applyPreAuthIdleDefaults($state);

            $showQwkTransfer = BbsConfig::isFeatureEnabled('qwk');
            while ($loginResult === null) {
                $this->writeLine($conn, $this->t('ui.terminalserver.server.login_menu.prompt', 'Would you like to:', [], $state['locale']));
                $this->writeLine($conn, $this->t('ui.terminalserver.server.login_menu.login',   '  (L) Login to existing account', [], $state['locale']));
                $this->writeLine($conn, $this->t('ui.terminalserver.server.login_menu.reset_password', '  (R) Reset lost password', [], $state['locale']));
                $this->writeLine($conn, $this->t('ui.terminalserver.server.login_menu.register','  (N) Register new account', [], $state['locale']));
                $this->writeLine($conn, $this->t('ui.terminalserver.server.login_menu.login_setup', '  (T) Login and run terminal setup', [], $state['locale']));
                if ($showQwkTransfer) {
                    $this->writeLine($conn, $this->t('ui.terminalserver.server.login_menu.qwk_transfer', '  (K) QWK transfer', [], $state['locale']));
                }
                $this->writeLine($conn, $this->t('ui.terminalserver.server.login_menu.quit',    '  (Q) Quit', [], $state['locale']));
                $this->writeLine($conn, '');
                $choice = $this->prompt($conn, $state, $this->t('ui.terminalserver.server.login_menu.choice', 'Your choice: ', [], $state['locale']), true);
                $normalizedChoice = strtolower(trim((string)$choice));

                if ($choice === null || $normalizedChoice === 'q') {
                    $this->writeLine($conn, $this->colorize(
                        $this->t('ui.terminalserver.server.goodbye', 'Goodbye!', [], $state['locale']),
                        self::ANSI_CYAN
                    ));
                    fclose($conn);
                    if ($forked) { exit(0); }
                    return;
                }

                if ($normalizedChoice === 'r') {
                    $this->attemptLostPasswordReset($conn, $state);
                    $this->writeLine($conn, '');
                    continue;
                }

                if ($normalizedChoice === 'n') {
                    $registrationResult = $this->attemptRegistration($conn, $state);
                    if ($registrationResult !== null) {
                        if (!empty($registrationResult['session'])) {
                            $loginResult = $registrationResult;
                            break;
                        }
                        $this->writeLine($conn, $this->t('ui.terminalserver.server.press_enter_disconnect', 'Press Enter to disconnect.', [], $state['locale']));
                        $this->readLineWithIdleCheck($conn, $state);
                        fclose($conn);
                        if ($forked) { exit(0); }
                        return;
                    }
                    $this->writeLine($conn, '');
                    continue;
                }

                $qwkTransferMode = $showQwkTransfer && $normalizedChoice === 'k';
                $forceTerminalSetup = $normalizedChoice === 't';
                if ($normalizedChoice !== 'l' && !$qwkTransferMode && !$forceTerminalSetup) {
                    $this->writeLine($conn, $this->colorize(
                        $this->t('ui.terminalserver.server.login_menu.invalid_choice', 'Invalid selection.', [], $state['locale']),
                        self::ANSI_RED
                    ));
                    $this->writeLine($conn, '');
                    continue;
                }

                $this->writeLine($conn, '');
                $maxAttempts = 3;
                for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                    $attemptedUsername = '';
                    $loginResult = $this->attemptLogin($conn, $state, $attemptedUsername, $qwkTransferMode);

                    // Idle timeout or disconnect: nothing was submitted, so it
                    // is not a failed login and there is nobody to prompt again.
                    if ($loginResult === null && !empty($state['input_closed'])) {
                        $this->log("Connection from {$peerName} closed at the login prompt");
                        if (is_resource($conn)) { fclose($conn); }
                        if ($forked) { exit(0); }
                        return;
                    }

                    if ($loginResult !== null) {
                        $loginResult['qwk_transfer_mode'] = $qwkTransferMode;
                        $loginResult['force_terminal_setup'] = $forceTerminalSetup;
                        $this->writeLine($conn, $this->colorize(
                            $this->t('ui.terminalserver.server.login.success', 'Login successful.', [], $state['locale']),
                            self::ANSI_GREEN
                        ));
                        $this->writeLine($conn, '');
                        break 2;
                    }

                    $this->recordFailedLogin($peerIp);
                    $userLabel = $attemptedUsername !== '' ? " (user: {$attemptedUsername})" : '';
                    $this->log("Failed login attempt from {$peerName}{$userLabel} (attempt {$attempt}/{$maxAttempts})");

                    if ($attempt < $maxAttempts) {
                        $remaining = $maxAttempts - $attempt;
                        $this->writeLine($conn, $this->colorize(
                            $this->t('ui.terminalserver.server.login.failed_remaining', 'Login failed. {remaining} attempt(s) remaining.', ['remaining' => $remaining], $state['locale']),
                            self::ANSI_RED
                        ));
                        $this->writeLine($conn, '');
                    } else {
                        $this->writeLine($conn, $this->colorize(
                            $this->t('ui.terminalserver.server.login.failed_max', 'Login failed. Maximum attempts exceeded.', [], $state['locale']),
                            self::ANSI_RED
                        ));
                        $this->writeLine($conn, '');
                    }
                }

                if ($loginResult === null) {
                    $this->log("Login failed (max attempts) from {$peerName}");
                    fclose($conn);
                    if ($forked) { exit(0); }
                    return;
                }
            }
        }

        // ===== POST-LOGIN SETUP =====

        // Restore normal authenticated idle semantics after the short pre-auth
        // window (a no-op for SSH, which never shortened them). A server-side
        // session-init response further below may still override these.
        $this->applyAuthenticatedIdleDefaults($state);

        $session   = $loginResult['session'];
        $username  = $loginResult['username'];
        $loginTime = time();

        $state['csrf_token'] = $loginResult['csrf_token'] ?? null;
        TelnetUtils::setCsrfToken($state['csrf_token']);

        $initResp = TelnetUtils::apiRequest($this->apiBase, 'GET', '/api/config/session-init', null, $session);
        $initData = $initResp['data'] ?? [];

        $userSettings = $initData['user'] ?? [];
        $state['user_timezone']     = $userSettings['timezone']    ?? 'UTC';
        $state['user_date_format']  = $userSettings['date_format'] ?? 'Y-m-d H:i:s';
        $state['username']          = $username;
        $state['qwk_transfer_mode'] = !empty($loginResult['qwk_transfer_mode']);
        $userLocale = $userSettings['locale'] ?? '';
        if ($userLocale !== '' && $this->translator->isSupportedLocale($userLocale)) {
            $state['locale'] = $userLocale;
        }

        $auth       = new \BinktermPHP\Auth();
        // Pass the real peer IP so the freshly created session records the user's
        // address rather than the server's (the daemon's API calls all originate
        // from the server). $this->peerIp is already the true client for PubTerm
        // sessions via the PROXY header.
        $userRecord = $auth->validateSession(
            $session,
            ($peerIp !== null && filter_var($peerIp, FILTER_VALIDATE_IP) !== false) ? $peerIp : null
        );
        $state['is_admin'] = !empty($userRecord['is_admin']);
        $state['user_id']  = (int)($userRecord['user_id'] ?? $userRecord['id'] ?? 0);
        if ($userRecord) {
            $this->authSessionId = (string)$session;
            $this->authSessionCheckedAt = time();
        }

        // Persist the negotiated terminal type so other subsystems (e.g. RLogin
        // door launches from the web UI) can fall back to "whatever client this
        // user last connected with" when a door doesn't specify its own terminal type.
        if ($state['user_id'] > 0 && !empty($state['terminal_type'])) {
            try {
                (new \BinktermPHP\UserMeta())->setValue($state['user_id'], 'last_terminal_type', $state['terminal_type']);
            } catch (\Throwable $e) {
                // Non-critical — never block login on this.
            }
        }

        $this->clearFailedLogins($peerIp);

        $transport = $this->isSsh ? 'ssh' : 'telnet';
        $this->log("Login: {$username} from {$peerName} via {$transport}");

        // The login event for this session was already recorded, tagged with
        // this transport and the caller IP, by the boundary that issued the
        // session (POST /api/auth/login, or /api/register for an auto-approved
        // terminal registration). Recording it again here double-counted every
        // Telnet/SSH login in Today's Callers and the total login count.

        $config = BinkpConfig::getInstance();
        $this->setTerminalTitle($conn, $config->getSystemName());

        $netmailHandler       = new NetmailHandler($this, $this->apiBase);
        $echomailHandler      = new EchomailHandler($this, $this->apiBase);
        $chatHandler          = new ChatHandler($this, $this->apiBase);
        $shoutboxHandler      = new ShoutboxHandler($this, $this->apiBase);
        $bulletinsHandler     = new BulletinsHandler($this, $this->apiBase);
        $pollsHandler         = new PollsHandler($this, $this->apiBase);
        $doorHandler          = new DoorHandler($this, $this->apiBase);
        $fileHandler          = new FileHandler($this, $this->apiBase, $this->isSsh);
        $freqHandler          = new FreqHandler($this, $this->apiBase, $this->isSsh);
        $interestsHandler     = new InterestsHandler($this, $this->apiBase);
        $subscriptionsHandler = new SubscriptionsHandler($this, $this->apiBase);
        $qwkHandler          = new QwkMenuHandler($this, $this->apiBase, $this->isSsh);
        $bbsListHandler       = new BbsListHandler($this, $this->apiBase);
        $nodelistHandler      = new NodelistBrowserHandler($this, $this->apiBase);

        // Load saved terminal settings and apply them to the session
        $terminalSettingsHandler = new TerminalSettingsHandler($this, $this->apiBase);
        $terminalSettingsHandler->loadSettings($conn, $state, $session, $initData['terminal'] ?? null);
        $settingsHandler = new SettingsHandler($this, $this->apiBase);

        // Run the detection wizard if no terminal settings have been saved yet, or the
        // user explicitly requested a re-run via the (T) login menu option.
        $forceTerminalSetup = !empty($loginResult['force_terminal_setup']);
        if ((($state['terminal_charset'] ?? null) === null || $forceTerminalSetup) && empty($state['qwk_transfer_mode'])) {
            $terminalSettingsHandler->runDetectionWizard($conn, $state, $session);
        }

        if (!empty($state['qwk_transfer_mode'])) {
            $this->log("Menu: {$username} -> QWK Offline Mail (direct)");
            $logoutRequested = $qwkHandler->show($conn, $state, $session, true);
            if ($logoutRequested) {
                $this->logoutSession($session);
            }
            $this->writeLine($conn, '');
            $this->writeLine($conn, $this->colorize(
                $this->t('ui.terminalserver.server.goodbye', 'Goodbye!', [], $state['locale']),
                self::ANSI_CYAN
            ));
            if (is_resource($conn)) { fflush($conn); }
            $this->logDuration("Logout", $username, $loginTime);
            $this->setTerminalTitle($conn, '');
            fclose($conn);
            if ($forked) { exit(0); }
            return;
        }

        $this->showSystemNews($conn, $state);
        $bulletinsHandler->showUnread($conn, $state, $session);
        $shoutboxHandler->show($conn, $state, $session, 20, false);

        if (Config::env('ENABLE_INTERESTS') === 'true') {
            $interestsHandler->showOnboardingHintIfNeeded($conn, $state, $session);
        }

        $dashboardStats = MailUtils::getDashboardStats($this->apiBase, $session);

        $idleData = $initData['idle'] ?? [];
        if (!empty($idleData['warn_seconds'])) {
            $state['idle_warning_timeout'] = (int)$idleData['warn_seconds'];
        }
        if (!empty($idleData['disconnect_seconds'])) {
            $state['idle_disconnect_timeout'] = (int)$idleData['disconnect_seconds'];
        }

        $menuKeys = is_array($initData['term_menu_keys'] ?? null)
            ? $initData['term_menu_keys']
            : [
                'netmail' => 'n', 'echomail' => 'e', 'shoutbox' => 's', 'bulletins' => 'u',
                'polls'   => 'p', 'doors'    => 'd', 'files'    => 'f', 'settings'  => 't',
                'interests' => 'i', 'subscriptions' => 'a', 'whosonline' => 'w', 'qwk' => 'k',
                'bbslist' => 'b', 'nodelist'  => 'l', 'localchat' => 'c', 'quit' => 'q',
                'freqrequests' => 'r',
            ];
        // Computes active menu items, key→action map, and section arrays from current state.
        // Called by both $renderMainMenu (TUI) and the LineShell chooseFromList path.
        $computeMenuData = function () use (&$state, &$dashboardStats, $menuKeys): array {
            $locale = $state['locale'];

            $showShoutbox   = BbsConfig::isFeatureEnabled('shoutbox');
            $showPolls      = BbsConfig::isFeatureEnabled('voting_booth');
            $showDoors      = BbsConfig::isFeatureEnabled('webdoors');
            $showFiles      = \BinktermPHP\FileAreaManager::isFeatureEnabled();
            $showFreq       = \BinktermPHP\Freq\FreqWebAccess::isEnabledFor(!empty($state['is_admin']));
            $showInterests  = Config::env('ENABLE_INTERESTS') === 'true';
            $showQwk        = BbsConfig::isFeatureEnabled('qwk');
            $showBbsList    = BbsConfig::isFeatureEnabled('bbs_directory');
            $showNodelist   = $this->nodelistHasEntries();

            $netmailKey       = $menuKeys['netmail']   ?? null;
            $echomailKey      = $menuKeys['echomail']  ?? null;
            $settingsKey      = $menuKeys['settings']  ?? null;
            $quitKey          = $menuKeys['quit']      ?? null;
            $localchatKey     = BbsConfig::isFeatureEnabled('chat') && isset($menuKeys['localchat']) ? $menuKeys['localchat'] : null;
            $shoutboxOption   = $showShoutbox  && isset($menuKeys['shoutbox'])  ? $menuKeys['shoutbox']  : null;
            $bulletinsOption  = $menuKeys['bulletins'] ?? null;
            $pollsOption      = $showPolls     && isset($menuKeys['polls'])     ? $menuKeys['polls']     : null;
            $doorsOption      = $showDoors     && isset($menuKeys['doors'])     ? $menuKeys['doors']     : null;
            $filesOption      = $showFiles     && isset($menuKeys['files'])     ? $menuKeys['files']     : null;
            $freqOption       = $showFreq      && isset($menuKeys['freqrequests']) ? $menuKeys['freqrequests'] : null;
            $interestsOption  = $showInterests && isset($menuKeys['interests']) ? $menuKeys['interests'] : null;
            $subscriptionsOption = $menuKeys['subscriptions'] ?? null;
            $qwkOption        = $showQwk       && isset($menuKeys['qwk'])       ? $menuKeys['qwk']       : null;
            $bbsListOption    = $showBbsList   && isset($menuKeys['bbslist'])   ? $menuKeys['bbslist']   : null;
            $nodelistOption   = $showNodelist  && isset($menuKeys['nodelist'])  ? $menuKeys['nodelist']  : null;
            $whosOnlineOption = $menuKeys['whosonline'] ?? null;

            $norm = fn(string $text, string $prefix): string =>
                $this->normalizeTerminalTextForClient($this->stripMenuHotkeyPrefix($text, $prefix), $state);

            $lblNetmail    = $norm($this->t('ui.terminalserver.server.menu.netmail',    'N) Netmail ({count} unread)', ['count' => $dashboardStats['unread_netmail']], $locale), 'N');
            $lblEchomail   = $norm($this->t('ui.terminalserver.server.menu.echomail',   'E) Echomail ({count} new)',   ['count' => $dashboardStats['new_echomail']], $locale), 'E');
            $lblQwk        = $norm($this->t('ui.terminalserver.server.menu.qwk',        'K) QWK Offline Mail', [], $locale), 'K');
            $lblChat       = $norm($this->t('ui.terminalserver.server.menu.chat',       'C) Local Chat', [], $locale), 'C');
            $lblWhosOnline = $norm($this->t('ui.terminalserver.server.menu.whos_online', "W) Who's Online", [], $locale), 'W');
            $lblShoutbox   = $norm($this->t('ui.terminalserver.server.menu.shoutbox',   'S) Shoutbox', [], $locale), 'S');
            $lblBulletins  = $norm($this->t('ui.terminalserver.server.menu.bulletins',  'U) Bulletins', [], $locale), 'U');
            $lblPolls      = $norm($this->t('ui.terminalserver.server.menu.polls',      'P) Polls', [], $locale), 'P');
            $lblDoors      = $norm($this->t('ui.terminalserver.server.menu.doors',      'D) Door Games', [], $locale), 'D');
            $lblFiles      = $norm($this->t('ui.terminalserver.server.menu.files',      'F) Files', [], $locale), 'F');
            $lblFreq       = $norm($this->t('ui.terminalserver.server.menu.freqrequests', 'R) File Requests', [], $locale), 'R');
            $lblBbsList    = $norm($this->t('ui.terminalserver.server.menu.bbs_list',   'B) BBS Directory', [], $locale), 'B');
            $lblNodelist   = $norm($this->t('ui.terminalserver.server.menu.nodelist',   'L) Node List', [], $locale), 'L');
            $lblSettings   = $norm($this->t('ui.terminalserver.server.menu.settings',   'T) Settings', [], $locale), 'T');
            $lblInterests  = $norm($this->t('ui.terminalserver.server.menu.interests',  'I) Interests', [], $locale), 'I');
            $lblSubscriptions = $norm($this->t('ui.terminalserver.server.menu.subscriptions', 'A) Subscriptions', [], $locale), 'A');
            $lblQuit       = $norm($this->t('ui.terminalserver.server.menu.quit',       'Q) Quit', [], $locale), 'Q');

            // Two-column section arrays for TUI rendering: [UPPER_KEY, label]
            $messagingItems = [];
            if ($netmailKey !== null)      $messagingItems[] = [strtoupper($netmailKey), $lblNetmail];
            if ($echomailKey !== null)     $messagingItems[] = [strtoupper($echomailKey), $lblEchomail];
            if ($qwkOption !== null)       $messagingItems[] = [strtoupper($qwkOption), $lblQwk];
            if ($bulletinsOption !== null) $messagingItems[] = [strtoupper($bulletinsOption), $lblBulletins];

            $communityItems = [];
            if ($whosOnlineOption !== null) $communityItems[] = [strtoupper($whosOnlineOption), $lblWhosOnline];
            if ($localchatKey !== null)    $communityItems[] = [strtoupper($localchatKey), $lblChat];
            if ($pollsOption !== null)     $communityItems[] = [strtoupper($pollsOption), $lblPolls];
            if ($shoutboxOption !== null)  $communityItems[] = [strtoupper($shoutboxOption), $lblShoutbox];
            if ($doorsOption !== null)     $communityItems[] = [strtoupper($doorsOption), $lblDoors];

            $exploreItems = [];
            if ($bbsListOption !== null)   $exploreItems[] = [strtoupper($bbsListOption), $lblBbsList];
            if ($nodelistOption !== null)  $exploreItems[] = [strtoupper($nodelistOption), $lblNodelist];

            $filesItems = [];
            if ($filesOption !== null) $filesItems[] = [strtoupper($filesOption), $lblFiles];
            if ($freqOption !== null)  $filesItems[] = [strtoupper($freqOption), $lblFreq];
            $settingsItems = [];
            if ($settingsKey !== null)     $settingsItems[] = [strtoupper($settingsKey), $lblSettings];
            if ($subscriptionsOption !== null && $interestsOption !== null) {
                // Subscriptions and Interests share one row (two entries in one cell).
                $settingsItems[] = [
                    'pair',
                    [
                        [strtoupper($subscriptionsOption), $lblSubscriptions],
                        [strtoupper($interestsOption), $lblInterests],
                    ],
                ];
            } elseif ($subscriptionsOption !== null) {
                $settingsItems[] = [strtoupper($subscriptionsOption), $lblSubscriptions];
            } elseif ($interestsOption !== null) {
                $settingsItems[] = [strtoupper($interestsOption), $lblInterests];
            }

            // key → action map (TUI single-key dispatch)
            $keyToAction = [];
            foreach ([
                'netmail'    => $netmailKey,    'echomail'   => $echomailKey,
                'shoutbox'   => $shoutboxOption,'bulletins'  => $bulletinsOption,
                'polls'      => $pollsOption,   'localchat'  => $localchatKey,
                'interests'  => $interestsOption,'qwk'       => $qwkOption,
                'subscriptions' => $subscriptionsOption,
                'doors'      => $doorsOption,   'files'      => $filesOption,
                'freqrequests' => $freqOption,
                'bbslist'    => $bbsListOption, 'nodelist'   => $nodelistOption,
                'whosonline' => $whosOnlineOption,'settings' => $settingsKey,
                'quit'       => $quitKey,
            ] as $_action => $_key) {
                if ($_key !== null) {
                    $keyToAction[$_key] = $_action;
                }
            }

            // Flat ordered items for LineShell chooseFromList (quit omitted — null return = quit)
            $flatItems = [];
            foreach ([
                'netmail'    => [$netmailKey, $lblNetmail],
                'echomail'   => [$echomailKey, $lblEchomail],
                'qwk'        => [$qwkOption, $lblQwk],
                'bulletins'  => [$bulletinsOption, $lblBulletins],
                'whosonline' => [$whosOnlineOption, $lblWhosOnline],
                'localchat'  => [$localchatKey, $lblChat],
                'polls'      => [$pollsOption, $lblPolls],
                'shoutbox'   => [$shoutboxOption, $lblShoutbox],
                'doors'      => [$doorsOption, $lblDoors],
                'bbslist'    => [$bbsListOption, $lblBbsList],
                'nodelist'   => [$nodelistOption, $lblNodelist],
                'files'      => [$filesOption, $lblFiles],
                'freqrequests' => [$freqOption, $lblFreq],
                'settings'   => [$settingsKey, $lblSettings],
                'subscriptions' => [$subscriptionsOption, $lblSubscriptions],
                'interests'  => [$interestsOption, $lblInterests],
            ] as $_action => [$_key, $_label]) {
                if ($_key !== null) {
                    $flatItems[] = ['action' => $_action, 'label' => $_label, 'key' => $_key];
                }
            }

            return [
                'keyToAction'    => $keyToAction,
                'flatItems'      => $flatItems,
                'messagingItems' => $messagingItems,
                'communityItems' => $communityItems,
                'exploreItems'   => $exploreItems,
                'filesItems'     => $filesItems,
                'settingsItems'  => $settingsItems,
                'quitKey'        => $quitKey,
                'quitLabel'      => $lblQuit,
                'locale'         => $locale,
            ];
        };

        $keyToAction = [];
        $renderMainMenu = function () use ($conn, &$state, &$dashboardStats, $config, &$keyToAction, $computeMenuData): void {
            $cols       = $state['cols'] ?? 80;
            $termRows   = $state['rows'] ?? 24;
            $menuWidth  = min(76, $cols - 4);
            $innerWidth = $menuWidth - 4;
            $menuLeft   = max(0, (int)floor(($cols - $menuWidth) / 2));
            $menuPad    = str_repeat(' ', $menuLeft);
            $systemName = $config->getSystemName();
            $chars      = $this->getLineDrawingChars();
            $boxTop     = $this->encodeForTerminal($chars['tl'] . str_repeat($chars['h_bold'], $menuWidth - 2) . $chars['tr']);
            $boxBottom  = $this->encodeForTerminal($chars['bl'] . str_repeat($chars['h_bold'], $menuWidth - 2) . $chars['br']);
            $divider    = $this->encodeForTerminal($chars['l_tee'] . str_repeat($chars['h'], $menuWidth - 2) . $chars['r_tee']);

            $this->safeWrite($conn, "\033[2J\033[H");

            $currentUtc = gmdate('Y-m-d H:i:s');
            $timeStr    = TelnetUtils::formatUserDate($currentUtc, $state, false);
            $statusLine = $this->buildMainMenuStatusLine($systemName, $timeStr, $cols, $state);
            $this->safeWrite($conn, "\033[1;1H");
            $this->safeWrite($conn, $statusLine . "\r");
            $this->safeWrite($conn, "\033[2;1H");
            $this->writeLine($conn, '');
            $styleProfile = TelnetUtils::getStyleProfile($state);
            $panelScheme = $styleProfile['panel'] ?? [];
            $listScheme = $styleProfile['list'] ?? [];
            $borderColor = (string)($panelScheme['border'] ?? (self::ANSI_BLUE . self::ANSI_BOLD));
            $dividerColor = (string)($panelScheme['divider'] ?? self::ANSI_BLUE);
            $titleBarColor = (string)($panelScheme['title_bar'] ?? (self::ANSI_BG_BLUE . self::ANSI_CYAN . self::ANSI_BOLD));
            $titleTextColor = (string)($listScheme['title'] ?? (self::ANSI_CYAN . self::ANSI_BOLD));

            $this->writeLine($conn, $menuPad . $this->colorize($boxTop, $borderColor));
            $titleLabel = $this->normalizeTerminalTextForClient(
                $this->t('ui.terminalserver.server.menu.title', 'Main Menu', [], $state['locale']),
                $state
            );
            $titleText = $this->mbStrPad($titleLabel, $innerWidth, ' ', STR_PAD_BOTH);
            $titleLine = $this->colorize($this->encodeForTerminal($chars['v']), $borderColor)
                . $this->colorize(' ' . $titleText . ' ', $titleBarColor !== '' ? $titleBarColor : $titleTextColor)
                . $this->colorize($this->encodeForTerminal($chars['v']), $borderColor);
            $this->writeLine($conn, $menuPad . $titleLine);
            $this->writeLine($conn, $menuPad . $this->colorize($divider, $dividerColor));

            $data = $computeMenuData();
            $keyToAction    = $data['keyToAction'];
            $messagingItems = $data['messagingItems'];
            $communityItems = $data['communityItems'];
            $exploreItems   = $data['exploreItems'];
            $filesItems     = $data['filesItems'];
            $settingsItems  = $data['settingsItems'];
            $quitKey        = $data['quitKey'];
            $quitLabel      = $data['quitLabel'];
            $locale         = $data['locale'];

            $colWidth = (int)floor(($menuWidth - 6) / 2);
            $empty    = str_repeat(' ', $colWidth);

            $rows = [];
            $anyPrevSection = false;

            if (!empty($messagingItems)) {
                $rows[] = [$this->menuHeaderCol($this->t('ui.terminalserver.server.menu.section.messaging', 'Messaging', [], $locale), $colWidth, $state), $empty];
                for ($j = 0; $j < count($messagingItems); $j += 2) {
                    $rows[] = [
                        $this->menuItemCol($messagingItems[$j][0], $messagingItems[$j][1], $colWidth, $state),
                        isset($messagingItems[$j + 1]) ? $this->menuItemCol($messagingItems[$j + 1][0], $messagingItems[$j + 1][1], $colWidth, $state) : $empty,
                    ];
                }
                $anyPrevSection = true;
            }

            if (!empty($communityItems) || !empty($exploreItems)) {
                if ($anyPrevSection) {
                    $rows[] = [$empty, $empty];
                }
                $rows[] = [
                    !empty($communityItems) ? $this->menuHeaderCol($this->t('ui.terminalserver.server.menu.section.community', 'Community', [], $locale), $colWidth, $state) : $empty,
                    !empty($exploreItems) ? $this->menuHeaderCol($this->t('ui.terminalserver.server.menu.section.explore', 'Explore', [], $locale), $colWidth, $state) : $empty,
                ];
                $maxSection2 = max(count($communityItems), count($exploreItems));
                for ($j = 0; $j < $maxSection2; $j++) {
                    $rows[] = [
                        isset($communityItems[$j]) ? $this->menuItemCol($communityItems[$j][0], $communityItems[$j][1], $colWidth, $state) : $empty,
                        isset($exploreItems[$j]) ? $this->menuItemCol($exploreItems[$j][0], $exploreItems[$j][1], $colWidth, $state) : $empty,
                    ];
                }
                $anyPrevSection = true;
            }

            if (!empty($filesItems) || !empty($settingsItems)) {
                if ($anyPrevSection) {
                    $rows[] = [$empty, $empty];
                }
                $rows[] = [
                    !empty($filesItems) ? $this->menuHeaderCol($this->t('ui.terminalserver.server.menu.section.files', 'Files', [], $locale), $colWidth, $state) : $empty,
                    !empty($settingsItems) ? $this->menuHeaderCol($this->t('ui.terminalserver.server.menu.section.settings', 'Settings', [], $locale), $colWidth, $state) : $empty,
                ];
                // Quit goes at the bottom of the Files column, after one blank line.
                $leftItems = $filesItems;
                if ($quitKey !== null) {
                    if (!empty($leftItems)) {
                        $leftItems[] = null;
                    }
                    $leftItems[] = [strtoupper($quitKey), $quitLabel];
                    $quitKey = null;
                }
                $maxSection3 = max(count($leftItems), count($settingsItems));
                for ($j = 0; $j < $maxSection3; $j++) {
                    $rows[] = [
                        isset($leftItems[$j]) ? $this->menuItemCol($leftItems[$j][0], $leftItems[$j][1], $colWidth, $state) : $empty,
                        isset($settingsItems[$j]) ? $this->menuSettingsCell($settingsItems[$j], $colWidth, $state) : $empty,
                    ];
                }
            }

            if ($quitKey !== null) {
                $rows[] = [$this->menuItemCol(strtoupper($quitKey), $quitLabel, $colWidth, $state), $empty];
            }

            $maxMenuRows = max(0, $termRows - 8);
            if (count($rows) > $maxMenuRows) {
                $rows = array_slice($rows, 0, $maxMenuRows);
            }

            foreach ($rows as [$left, $right]) {
                $line = $this->colorize($this->encodeForTerminal($chars['v']), $dividerColor)
                    . ' ' . $left . '  ' . $right . ' '
                    . $this->colorize($this->encodeForTerminal($chars['v']), $dividerColor);
                $this->writeLine($conn, $menuPad . $line);
            }

            $this->writeLine($conn, $menuPad . $this->colorize($boxBottom, $borderColor));

            $boxStartRow  = 3;
            $boxBottomRow = 6 + count($rows);
            $this->renderMenuWidgets($conn, $state, $dashboardStats, $menuLeft, $menuWidth, $boxStartRow, $boxBottomRow, $termRows);

            $this->writeLine($conn, '');
        };

        // ===== MAIN MENU LOOP =====
        while (true) {
            $this->logTerminalInfoOnce($state);

            if (!is_resource($conn) || feof($conn)) {
                $this->logDuration("Connection lost", $username, $loginTime);
                break;
            }

            // Recreate shell each iteration so a resize can switch TUI ↔ Line
            $shell  = TerminalShellFactory::create($this, $state);
            if (method_exists($shell, 'getStyleProfile')) {
                $styleProfile = $shell->getStyleProfile();
                if (is_array($styleProfile) && $styleProfile !== []) {
                    $state['_shell_style_profile'] = $styleProfile;
                } else {
                    unset($state['_shell_style_profile']);
                }
            } else {
                unset($state['_shell_style_profile']);
            }
            $action = null;

            if ($shell instanceof TuiShell) {
                // TUI path: framed box (or custom art) + single-key dispatch
                if (($this->sixelSupported && TelnetUtils::showSixelScreenIfExists("mainmenu.sixel", $this, $conn))
                    || TelnetUtils::showScreenIfExists("mainmenu.ans", $this, $conn)) {
                    $this->writeLine($conn, '');
                    $menuData    = $computeMenuData();
                    $keyToAction = $menuData['keyToAction'];
                } else {
                    $renderMainMenu();
                }

                $lastRenderCols = $state['cols'] ?? 80;
                $lastRenderRows = $state['rows'] ?? 24;

                $choice      = '';
                $promptShown = false;
                while ($choice === '') {
                    if (!$promptShown) {
                        $this->safeWrite($conn, $this->colorize(
                            $this->t('ui.terminalserver.server.menu.select_option', 'Select option:', [], $state['locale']),
                            self::ANSI_DIM
                        ));
                        $promptShown = true;
                    }

                    $wasIdleWarned = $state['idle_warned'] ?? false;
                    [$key, $timedOut, $shouldDisconnect] = $this->readTelnetKeyWithTimeout($conn, $state);

                    if ($shouldDisconnect) {
                        $this->logDuration("Idle timeout", $username, $loginTime);
                        break 2;
                    }
                    if ($key === null) {
                        $this->logDuration("Disconnected", $username, $loginTime);
                        break 2;
                    }

                    // Detect terminal resize (NAWS updated $state during readTelnetKeyWithTimeout).
                    // Checked before the timeout skip: a NAWS-only read surfaces as a timeout.
                    $currentCols = $state['cols'] ?? 80;
                    $currentRows = $state['rows'] ?? 24;
                    if ($currentCols !== $lastRenderCols || $currentRows !== $lastRenderRows) {
                        continue 2; // restart outer loop to re-render menu at new dimensions
                    }
                    if ($timedOut) { continue; }

                    if (str_starts_with($key, 'CHAR:')) {
                        $char = strtolower(substr($key, 5));
                        if (isset($keyToAction[$char]) || ctype_digit($char)) {
                            $choice = $char;
                        }
                    }

                    // If a non-menu key dismissed the idle warning, redraw the menu so the
                    // user gets visible confirmation that the session is still active.
                    if ($wasIdleWarned && !($state['idle_warned'] ?? false) && $choice === '') {
                        continue 2;
                    }
                }

                if ($choice === '' || $choice === null) { break; }
                $action = $keyToAction[$choice] ?? null;

            } else {
                // LineShell path: plain numbered list via chooseFromList
                $menuData  = $computeMenuData();
                $flatItems = $menuData['flatItems'];
                $title     = $this->t('ui.terminalserver.server.menu.title', 'Main Menu', [], $state['locale']);
                $listItems = array_map(
                    fn($item) => '[' . strtoupper((string)($item['key'] ?? '')) . '] ' . $item['label'],
                    $flatItems
                );
                $keyToIndex = [];
                foreach ($flatItems as $idx => $item) {
                    if (!empty($item['key'])) {
                        $keyToIndex[(string)$item['key']] = $idx;
                    }
                }

                $selectedIndex = $shell->chooseFromList($conn, $state, $title, $listItems, [
                    'preamble_fn' => function () use ($conn): bool {
                        if ($this->sixelSupported && TelnetUtils::showSixelScreenIfExists('mainmenu.sixel', $this, $conn)) {
                            return true;
                        }
                        return TelnetUtils::showScreenIfExists('mainmenu.ans', $this, $conn);
                    },
                    'prompt' => $this->t('ui.terminalserver.server.menu.select_option', 'Select option:', [], $state['locale']) . ' ',
                    'key_to_index' => $keyToIndex,
                    'quit_keys' => array_filter(['q', $menuData['quitKey'] ?? null]),
                    'show_numbers' => false,
                ]);
                $action = $selectedIndex !== null ? ($flatItems[$selectedIndex]['action'] ?? null) : 'quit';
            }

            if ($action === 'netmail') {
                $this->log("Menu: {$username} -> Netmail");
                $netmailHandler->show($conn, $state, $session);
                $dashboardStats = MailUtils::getDashboardStats($this->apiBase, $session);
            } elseif ($action === 'echomail') {
                $this->log("Menu: {$username} -> Echomail");
                $echomailHandler->showEchoareas($conn, $state, $session);
                $dashboardStats = MailUtils::getDashboardStats($this->apiBase, $session);
            } elseif ($action === 'shoutbox') {
                $this->log("Menu: {$username} -> Shoutbox");
                $shoutboxHandler->show($conn, $state, $session, 20);
            } elseif ($action === 'bulletins') {
                $this->log("Menu: {$username} -> Bulletins");
                $bulletinsHandler->show($conn, $state, $session);
                $dashboardStats = MailUtils::getDashboardStats($this->apiBase, $session);
            } elseif ($action === 'polls') {
                $this->log("Menu: {$username} -> Polls");
                $pollsHandler->show($conn, $state, $session);
            } elseif ($action === 'localchat') {
                $this->log("Menu: {$username} -> Local Chat");
                $chatHandler->show($conn, $state, $session);
            } elseif ($action === 'interests') {
                $this->log("Menu: {$username} -> Interests");
                $interestsHandler->show($conn, $state, $session);
            } elseif ($action === 'subscriptions') {
                $this->log("Menu: {$username} -> Subscriptions");
                $subscriptionsHandler->show($conn, $state, $session);
            } elseif ($action === 'qwk') {
                $this->log("Menu: {$username} -> QWK Offline Mail");
                $qwkHandler->show($conn, $state, $session);
            } elseif ($action === 'doors') {
                $this->log("Menu: {$username} -> Door Games");
                $doorHandler->show($conn, $state, $session);
            } elseif ($action === 'files') {
                $this->log("Menu: {$username} -> Files");
                $fileHandler->show($conn, $state, $session);
            } elseif ($action === 'freqrequests') {
                $this->log("Menu: {$username} -> File Requests");
                $freqHandler->show($conn, $state, $session);
            } elseif ($action === 'bbslist') {
                $this->log("Menu: {$username} -> BBS Directory");
                $bbsListHandler->show($conn, $state, $session);
            } elseif ($action === 'nodelist') {
                $this->log("Menu: {$username} -> Node List");
                $nodelistHandler->show($conn, $state, $session);
            } elseif ($action === 'whosonline') {
                $this->log("Menu: {$username} -> Who's Online");
                $this->showWhosOnline($conn, $state, $session, $shell instanceof TuiShell ? $renderMainMenu : null);
            } elseif ($action === 'settings') {
                $this->log("Menu: {$username} -> Settings");
                $settingsHandler->show($conn, $state, $session);
            } elseif ($action === 'quit') {
                if (!($this->sixelSupported && TelnetUtils::showSixelScreenIfExists('bye.sixel', $this, $conn))) {
                    TelnetUtils::showScreenIfExists('bye.ans', $this, $conn);
                }
                $this->writeLine($conn, '');
                $this->writeLine($conn, $this->colorize(
                    $this->t('ui.terminalserver.server.farewell', 'Thank you for visiting, have a great day!', [], $state['locale']),
                    self::ANSI_CYAN . self::ANSI_BOLD
                ));
                $this->writeLine($conn, '');
                try {
                    $siteUrl = Config::getSiteUrl();
                    $this->writeLine($conn, $this->colorize(
                        $this->t('ui.terminalserver.server.visit_web', 'Come back and visit us on the web at {url}', ['url' => $siteUrl], $state['locale']),
                        self::ANSI_YELLOW
                    ));
                } catch (\Exception $e) {}
                $this->writeLine($conn, '');
                if (is_resource($conn)) { fflush($conn); }
                sleep(2);
                $this->logDuration("Logout", $username, $loginTime);
                $this->setTerminalTitle($conn, '');
                break;
            }
        }

        $this->logoutSession($session);
        fclose($conn);
        if ($forked) { exit(0); }
    }

    // ===== TRANSLATION =====

    /**
     * Translate a terminal server UI string from the 'terminalserver' catalog namespace.
     */
    /**
     * Whether this terminal session's web auth session has been revoked or has
     * expired since login (self-service "revoke session"/"revoke all", a
     * password reset, account deactivation, expiry). Re-validated at most every
     * AUTH_SESSION_RECHECK_SECONDS; once revoked it stays revoked. A database
     * error is not treated as revocation.
     */
    public function authSessionRevoked(): bool
    {
        if ($this->authSessionRevoked) {
            return true;
        }
        if ($this->authSessionId === null) {
            return false;
        }
        $now = time();
        if ($now - $this->authSessionCheckedAt < self::AUTH_SESSION_RECHECK_SECONDS) {
            return false;
        }
        $this->authSessionCheckedAt = $now;

        try {
            try {
                $user = (new \BinktermPHP\Auth())->validateSession($this->authSessionId);
            } catch (\Throwable $e) {
                // This process is long-lived: after a Postgres restart its shared
                // connection is dead. Reconnect and retry once so revocation checks resume.
                if (\BinktermPHP\Database::heal($e) === null) {
                    throw $e;
                }
                $user = (new \BinktermPHP\Auth())->validateSession($this->authSessionId);
            }
        } catch (\Throwable $e) {
            $this->log('Auth session re-check failed: ' . $e->getMessage());
            return false;
        }
        if ($user) {
            return false;
        }

        $this->log('Auth session revoked or expired; disconnecting');
        return $this->authSessionRevoked = true;
    }

    /**
     * Tell the caller their session ended elsewhere and signal disconnect.
     *
     * @return array{0:null,1:bool,2:bool}
     */
    private function disconnectRevokedSession($conn, array $state): array
    {
        $this->writeLine($conn, '');
        $this->writeLine($conn, $this->colorize($this->t('ui.terminalserver.server.session_revoked', 'Your session was signed out elsewhere - disconnecting...', [], $state['locale'] ?? ''), self::ANSI_YELLOW));
        $this->writeLine($conn, '');

        return [null, false, true];
    }

    public function t(string $key, string $fallback, array $params = [], string $locale = ''): string
    {
        $result = $this->translator->translate($key, $params, $locale !== '' ? $locale : null, ['terminalserver']);
        if ($result === $key) {
            foreach ($params as $k => $v) {
                $fallback = str_replace('{' . $k . '}', (string)$v, $fallback);
            }
            return $this->asciiTextMode ? $this->normalizeTerminalAscii($fallback) : $fallback;
        }
        return $this->asciiTextMode ? $this->normalizeTerminalAscii($result) : $result;
    }

    // ===== I/O HELPERS =====

    /**
     * Write to the connection, suppressing notices on broken pipes.
     * Respects emulated dialup baud throttling when enabled.
     */
    public function safeWrite($conn, string $data): void
    {
        TelnetUtils::safeWrite($conn, $data);
    }

    /**
     * Write a CRLF-terminated line.
     */
    public function writeLine($conn, string $text = ''): void
    {
        $this->safeWrite($conn, $text . "\r\n");
    }

    /**
     * Wrap text in an ANSI color sequence.
     */
    private function colorize(string $text, string $color): string
    {
        if (!$this->ansiColorEnabled) {
            return $text;
        }
        return $color . $text . self::ANSI_RESET;
    }

    /**
     * Colorize text, respecting the terminal's ANSI color capability.
     *
     * Public version used by handler classes that need color-aware output.
     */
    public function colorizeForTerminal(string $text, string $color): string
    {
        if (!$this->ansiColorEnabled) {
            return $text;
        }
        return TelnetUtils::colorize($text, $color);
    }

    /**
     * Build one main-menu line with blue borders, cyan hotkey, and regular text label.
     */
    private function renderMainMenuOptionLine(string $hotkey, string $translatedLine, int $menuWidth, array $state): string
    {
        $styleProfile = TelnetUtils::getStyleProfile($state);
        $panelScheme = $styleProfile['panel'] ?? [];
        $listScheme = $styleProfile['list'] ?? [];
        $borderColor = (string)($panelScheme['divider'] ?? self::ANSI_BLUE);
        $keyColor = (string)($listScheme['title'] ?? (self::ANSI_CYAN . self::ANSI_BOLD));
        $label = $this->normalizeTerminalTextForClient($this->stripMenuHotkeyPrefix($translatedLine, $hotkey), $state);
        $hotkeyPrefix = strtoupper($hotkey) . ') ';
        $innerWidth = $menuWidth - 2;
        $labelWidth = max(0, $innerWidth - 1 - strlen($hotkeyPrefix));
        $labelPadded = $this->fitTerminalLabel($label, $labelWidth, $state);

        $chars = $this->getLineDrawingChars();

        return $this->colorize($this->encodeForTerminal($chars['v']), $borderColor)
            . ' '
            . $this->colorize(strtoupper($hotkey), $keyColor)
            . $this->colorize(')', $borderColor)
            . ' '
            . $labelPadded
            . $this->colorize($this->encodeForTerminal($chars['v']), $borderColor);
    }

    /**
     * Render a single column menu item for the two-column main menu layout.
     * Returns a string exactly $colWidth visible characters wide.
     */
    private function menuItemCol(string $key, string $label, int $colWidth, array $state): string
    {
        $styleProfile = TelnetUtils::getStyleProfile($state);
        $panelScheme = $styleProfile['panel'] ?? [];
        $listScheme = $styleProfile['list'] ?? [];
        $borderColor = (string)($panelScheme['divider'] ?? self::ANSI_BLUE);
        $keyColor = (string)($listScheme['title'] ?? (self::ANSI_CYAN . self::ANSI_BOLD));
        $labelPadded = $this->fitTerminalLabel($label, max(0, $colWidth - 3), $state);
        return $this->colorize(strtoupper($key), $keyColor)
            . $this->colorize(')', $borderColor)
            . ' '
            . $labelPadded;
    }

    /**
     * Render one cell of the Settings column. A normal item is [KEY, label]; a
     * pair is ['pair', [[KEY, label], [KEY, label]]] and puts two items side by
     * side inside the one cell, sized to the first label.
     *
     * @param array $item [key, label] or ['pair', [[key, label], [key, label]]]
     */
    private function menuSettingsCell(array $item, int $colWidth, array $state): string
    {
        if ($item[0] !== 'pair') {
            return $this->menuItemCol($item[0], $item[1], $colWidth, $state);
        }

        [$first, $second] = $item[1];
        $secondMin = mb_strlen($second[1]) + 3;
        $firstWidth = min(mb_strlen($first[1]) + 5, $colWidth - $secondMin);
        $firstWidth = max(8, $firstWidth);

        return $this->menuItemCol($first[0], $first[1], $firstWidth, $state)
            . $this->menuItemCol($second[0], $second[1], max(0, $colWidth - $firstWidth), $state);
    }

    /**
     * Render a category header for the two-column main menu layout.
     * Returns a string exactly $colWidth visible characters wide.
     */
    private function menuHeaderCol(string $text, int $colWidth, array $state): string
    {
        $styleProfile = TelnetUtils::getStyleProfile($state);
        $listScheme = $styleProfile['list'] ?? [];
        $headerColor = (string)($listScheme['title'] ?? (self::ANSI_CYAN . self::ANSI_BOLD));
        $label  = '[' . $text . ']';
        $padded = $this->fitTerminalLabel($label, $colWidth, $state);
        return $this->colorize($padded, $headerColor);
    }

    /**
     * Route dashboard widget rendering to sidebar or bottom bar depending on
     * how much horizontal space is available beside the menu.
     *
     * Sidebar threshold: at least 16 columns to the right of the menu box.
     * Below that, falls back to a single-line stats bar written below the box.
     *
     * @param resource $conn
     */
    private function renderMenuWidgets(
        $conn, array $state, array $stats,
        int $menuLeft, int $menuWidth,
        int $boxStartRow, int $boxBottomRow, int $termRows
    ): void {
        $cols         = $state['cols'] ?? 80;
        $sidebarStart = $menuLeft + $menuWidth + 2; // 1-indexed, 1-col gap after menu right edge
        $sidebarAvail = $cols - $sidebarStart + 1;

        if ($sidebarAvail >= 16) {
            $panelWidth = min(22, $sidebarAvail);
            $this->renderDashboardSidebar(
                $conn, $state, $stats,
                $sidebarStart, $panelWidth,
                $boxStartRow, $boxBottomRow, $termRows
            );
        } else {
            // Show bottom bar only if there is at least one spare row below the box
            $promptRow = $boxBottomRow + 2; // blank line + prompt
            if ($termRows > $promptRow) {
                $this->renderDashboardBottomBar($conn, $state, $stats, $menuLeft, $menuWidth);
            }
        }
    }

    /**
     * Draw a dashboard stats panel to the right of the menu using ANSI absolute
     * cursor positioning. Saves and restores cursor so the calling code resumes
     * writing the prompt at the correct location.
     *
     * Widgets are shown in priority order and dropped from the bottom when
     * there is insufficient vertical space: netmail → echomail → online →
     * bulletins → credits.
     *
     * @param resource $conn
     */
    private function renderDashboardSidebar(
        $conn, array $state, array $stats,
        int $startCol, int $panelWidth,
        int $boxStartRow, int $maxRow, int $termRows
    ): void {
        $innerWidth = $panelWidth - 2;
        if ($innerWidth < 8) { return; }

        $availRows = min($maxRow, $termRows - 2) - $boxStartRow + 1;
        if ($availRows < 5) { return; }

        $locale = $state['locale'];
        $chars  = $this->getLineDrawingChars();

        $title   = $this->t('ui.terminalserver.dashboard.title',           'Dashboard', [], $locale);
        $lblNM   = $this->t('ui.terminalserver.dashboard.label.netmail',   'New Netmail',   [], $locale);
        $lblECH  = $this->t('ui.terminalserver.dashboard.label.echomail',  'New Echomail',  [], $locale);
        $lblOL   = $this->t('ui.terminalserver.dashboard.label.online',    'Online',    [], $locale);
        $lblBull = $this->t('ui.terminalserver.dashboard.label.bulletins', 'Bulletins', [], $locale);
        $lblCred = $this->t('ui.terminalserver.dashboard.label.credits',   'Credits',   [], $locale);

        // Build widget rows; each entry is either 'DIVIDER' or ['label', value].
        // header = 3 rows (top + title + divider), bottom border = 1 row.
        $widgetEntries = [];
        $widgetEntries[] = [$lblNM,  $stats['unread_netmail']];
        $widgetEntries[] = [$lblECH, $stats['new_echomail']];
        $rowsUsed = 3 + count($widgetEntries) + 1; // header + stats + bottom

        if ($rowsUsed + 2 <= $availRows) { // divider + online
            $widgetEntries[] = 'DIVIDER';
            $widgetEntries[] = [$lblOL, $stats['online_count']];
            $rowsUsed += 2;
        }
        if ($rowsUsed + 1 <= $availRows) { // bulletins (same divider group)
            $widgetEntries[] = [$lblBull, $stats['unread_bulletins']];
            $rowsUsed++;
        }
        if ($stats['credit_balance'] !== null && $rowsUsed + 2 <= $availRows) {
            $widgetEntries[] = 'DIVIDER';
            $widgetEntries[] = [$lblCred, $stats['credit_balance']];
        }

        $v      = $chars['v'];
        $topBar = $this->encodeForTerminal($chars['tl'] . str_repeat($chars['h'], $innerWidth) . $chars['tr']);
        $divBar = $this->encodeForTerminal($chars['l_tee'] . str_repeat($chars['h'], $innerWidth) . $chars['r_tee']);
        $botBar = $this->encodeForTerminal($chars['bl'] . str_repeat($chars['h'], $innerWidth) . $chars['br']);

        $styleProfile = TelnetUtils::getStyleProfile($state);
        $panelScheme = $styleProfile['panel'] ?? [];
        $listScheme = $styleProfile['list'] ?? [];
        $borderColor = (string)($panelScheme['divider'] ?? self::ANSI_BLUE);
        $headerColor = (string)($listScheme['title'] ?? (self::ANSI_CYAN . self::ANSI_BOLD));

        $titlePadded = $this->fitTerminalLabel($title, $innerWidth, $state);
        $titleLine   = $this->colorize($this->encodeForTerminal($v), $borderColor)
            . $this->colorize($titlePadded, $headerColor)
            . $this->colorize($this->encodeForTerminal($v), $borderColor);

        $lines   = [];
        $lines[] = $this->colorize($topBar, $borderColor);
        $lines[] = $titleLine;
        $lines[] = $this->colorize($divBar, $borderColor);

        $countWidth = min(5, $innerWidth - 2);
        $labelWidth = max(0, $innerWidth - $countWidth - 1);

        foreach ($widgetEntries as $entry) {
            if ($entry === 'DIVIDER') {
                $lines[] = $this->colorize($divBar, $borderColor);
                continue;
            }
            [$label, $value] = $entry;
            $labelStr  = $this->fitTerminalLabel($label, $labelWidth, $state);
            $countStr  = str_pad((string)(int)$value, $countWidth, ' ', STR_PAD_LEFT);
            $innerLine = $this->colorize($labelStr, self::ANSI_DIM)
                . ' '
                . $this->colorize($countStr, self::ANSI_BOLD);
            $lines[]   = $this->colorize($this->encodeForTerminal($v), $borderColor)
                . $innerLine
                . $this->colorize($this->encodeForTerminal($v), $borderColor);
        }
        $lines[] = $this->colorize($botBar, $borderColor);

        foreach ($lines as $i => $line) {
            $row = $boxStartRow + $i;
            if ($row > min($maxRow, $termRows - 1)) { break; }
            $this->safeWrite($conn, "\033[{$row};{$startCol}H");
            $this->safeWrite($conn, $line);
        }
        // Return cursor to the line immediately after the menu box so the
        // calling code can continue writing the blank spacer and prompt there.
        // Using an explicit absolute move instead of \033[s]/\033[u because
        // save/restore is not reliably supported across all terminal emulators.
        $this->safeWrite($conn, "\033[" . ($maxRow + 1) . ";1H");
    }

    /**
     * Render a compact one-line stats bar below the menu box.
     * Used on narrow screens that have no room for a sidebar.
     *
     * @param resource $conn
     */
    private function renderDashboardBottomBar(
        $conn, array $state, array $stats,
        int $menuLeft, int $menuWidth
    ): void {
        $locale  = $state['locale'];
        $lblNM   = $this->t('ui.terminalserver.dashboard.label.netmail',   'New Netmail',   [], $locale);
        $lblECH  = $this->t('ui.terminalserver.dashboard.label.echomail',  'New Echomail',  [], $locale);
        $lblOL   = $this->t('ui.terminalserver.dashboard.label.online',    'Online',    [], $locale);
        $lblBull = $this->t('ui.terminalserver.dashboard.label.bulletins', 'Bulletins', [], $locale);
        $lblCred = $this->t('ui.terminalserver.dashboard.label.credits',   'Credits',   [], $locale);

        $separator = $this->dashboardBottomBarSeparator($state);
        $dot    = $this->colorize($separator, self::ANSI_BLUE);
        $dotLen = $this->terminalTextWidth($separator, $state);
        $parts  = [];
        $parts[] = $this->colorize($lblNM  . ': ', self::ANSI_DIM) . $this->colorize((string)$stats['unread_netmail'],   self::ANSI_BOLD);
        $parts[] = $this->colorize($lblECH . ': ', self::ANSI_DIM) . $this->colorize((string)$stats['new_echomail'],     self::ANSI_BOLD);
        $parts[] = $this->colorize($lblOL  . ': ', self::ANSI_DIM) . $this->colorize((string)$stats['online_count'],     self::ANSI_BOLD);
        if ($stats['unread_bulletins'] > 0) {
            $parts[] = $this->colorize($lblBull . ': ', self::ANSI_DIM) . $this->colorize((string)$stats['unread_bulletins'], self::ANSI_BOLD);
        }
        if ($stats['credit_balance'] !== null) {
            $parts[] = $this->colorize($lblCred . ': ', self::ANSI_DIM) . $this->colorize((string)$stats['credit_balance'], self::ANSI_BOLD);
        }

        $padLen  = $menuLeft + 1; // columns used by left-margin indent
        $pad     = str_repeat(' ', $padLen);
        $avail   = max(1, ($state['cols'] ?? 80) - $padLen);

        // Strip ANSI escapes to measure visible column width.
        $visLen  = static function (string $s): int {
            return mb_strwidth(preg_replace('/\x1b\[[0-9;]*m/', '', $s), 'UTF-8');
        };

        // Pack parts greedily onto lines; wrap when the next part would overflow.
        $lines      = [];
        $curLine    = '';
        $curLen     = 0;
        foreach ($parts as $i => $part) {
            $partLen = $visLen($part);
            if ($curLine === '') {
                $curLine = $part;
                $curLen  = $partLen;
            } elseif ($curLen + $dotLen + $partLen <= $avail) {
                $curLine .= $dot . $part;
                $curLen  += $dotLen + $partLen;
            } else {
                $lines[]  = $curLine;
                $curLine  = $part;
                $curLen   = $partLen;
            }
        }
        if ($curLine !== '') {
            $lines[] = $curLine;
        }

        foreach ($lines as $line) {
            $this->writeLine($conn, $pad . $line);
        }
    }

    /**
     * Return a charset-safe separator for the narrow-screen dashboard stats bar.
     */
    private function dashboardBottomBarSeparator(array $state): string
    {
        if ($this->shouldUseAsciiFallback($state) || $this->terminalCharset === 'cp437') {
            return ' | ';
        }

        return ' · ';
    }

    /**
     * Build the fallback main-menu header row, preferring the BBS name over
     * the clock when the terminal is too narrow to show both cleanly.
     */
    private function buildMainMenuStatusLine(string $systemName, string $timeStr, int $width, array $state): string
    {
        if ($width <= 0) {
            return '';
        }

        $styleProfile = TelnetUtils::getStyleProfile($state);
        $statusScheme = $styleProfile['status_bar'] ?? [];
        $statusColor = (string)($statusScheme['fill'] ?? self::ANSI_BLUE);

        $systemName = $this->normalizeTerminalTextForClient($systemName, $state);
        $timeStr    = $this->normalizeTerminalTextForClient($timeStr, $state);

        $systemWidth = $this->terminalTextWidth($systemName, $state);
        $timeWidth   = $this->terminalTextWidth($timeStr, $state);
        $gapWidth    = 2;

        if ($systemWidth + $gapWidth + $timeWidth <= $width) {
            return TelnetUtils::buildStatusBar([
                ['text' => $systemName, 'color' => $statusColor],
                ['text' => str_repeat(' ', $width - $systemWidth - $timeWidth), 'color' => $statusColor],
                ['text' => $timeStr, 'color' => $statusColor],
            ], $width);
        }

        return TelnetUtils::buildStatusBar([
            ['text' => $this->truncateTerminalLabel($systemName, $width, $state, true), 'color' => $statusColor],
        ], $width);
    }

    /**
     * Fit a menu label to a fixed terminal cell width.
     */
    private function fitTerminalLabel(string $label, int $width, array $state): string
    {
        if ($width <= 0) {
            return '';
        }

        if ($this->shouldUseAsciiFallback($state)) {
            if (strlen($label) > $width) {
                $label = substr($label, 0, $width);
            }
            return str_pad($label, $width);
        }

        $trimmed = mb_strimwidth($label, 0, $width, '', 'UTF-8');
        $pad = max(0, $width - mb_strwidth($trimmed, 'UTF-8'));
        return $trimmed . str_repeat(' ', $pad);
    }

    /**
     * Truncate terminal text to a target width, optionally with an ellipsis.
     */
    private function truncateTerminalLabel(string $label, int $width, array $state, bool $withEllipsis = false): string
    {
        if ($width <= 0) {
            return '';
        }

        $ellipsis = $withEllipsis ? '...' : '';
        $ellipsisWidth = $withEllipsis ? 3 : 0;

        if ($this->shouldUseAsciiFallback($state) || $this->terminalCharset === 'cp437') {
            if (strlen($label) <= $width) {
                return $label;
            }
            if (!$withEllipsis || $width <= $ellipsisWidth) {
                return substr($label, 0, $width);
            }
            return substr($label, 0, $width - $ellipsisWidth) . $ellipsis;
        }

        if (mb_strwidth($label, 'UTF-8') <= $width) {
            return $label;
        }
        if (!$withEllipsis || $width <= $ellipsisWidth) {
            return mb_strimwidth($label, 0, $width, '', 'UTF-8');
        }
        return mb_strimwidth($label, 0, $width, $ellipsis, 'UTF-8');
    }

    /**
     * Measure terminal text width for the current session charset mode.
     */
    private function terminalTextWidth(string $text, array $state): int
    {
        if ($this->shouldUseAsciiFallback($state) || $this->terminalCharset === 'cp437') {
            return strlen($text);
        }

        return mb_strwidth($text, 'UTF-8');
    }

    /**
     * Normalize text for the current client based on terminal capability detection.
     */
    private function normalizeTerminalTextForClient(string $text, array $state): string
    {
        return match ($this->terminalCharset) {
            'utf8'  => $text,
            'cp437' => $this->convertToCP437($text),
            default => $this->normalizeTerminalAscii($text),
        };
    }

    /**
     * Return true when this session should use ASCII-safe text rendering.
     */
    private function shouldUseAsciiFallback(array $state): bool
    {
        if ($this->isSsh) {
            // SSH clients are typically UTF-8 capable.
            return false;
        }

        $ttype = strtoupper((string)($state['terminal_type'] ?? ''));
        if ($ttype === '') {
            // Conservative default for telnet clients when unknown.
            return true;
        }

        $utf8Hints = ['UTF-8', 'UTF8', 'XTERM', 'ALACRITTY', 'KITTY', 'WEZTERM', 'ITERM', 'VTE'];
        foreach ($utf8Hints as $hint) {
            if (str_contains($ttype, $hint)) {
                return false;
            }
        }

        $asciiHints = ['ANSI', 'VT100', 'VT220', 'IBM', 'PCANSI', 'CP437', 'DUMB'];
        foreach ($asciiHints as $hint) {
            if (str_contains($ttype, $hint)) {
                return true;
            }
        }

        return true;
    }

    /**
     * Transliterate to 7-bit ASCII for terminals that do not render UTF-8 reliably.
     */
    private function normalizeTerminalAscii(string $text): string
    {
        if (!preg_match('/[^\x20-\x7E]/', $text)) {
            return $text;
        }

        if (function_exists('iconv')) {
            $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
            if (is_string($ascii) && $ascii !== '') {
                return $ascii;
            }
        }

        return preg_replace('/[^\x20-\x7E]/', '', $text) ?? $text;
    }

    /**
     * Apply terminal settings from state to session properties.
     */
    public function applyTerminalSettings(array $state): void
    {
        $charset = $state['terminal_charset'] ?? null;
        if ($charset === 'utf8') {
            $this->terminalCharset = 'utf8';
            $this->asciiTextMode   = false;
        } elseif ($charset === 'cp437') {
            $this->terminalCharset = 'cp437';
            $this->asciiTextMode   = false;
        } elseif ($charset === 'ascii') {
            $this->terminalCharset = 'ascii';
            $this->asciiTextMode   = true;
        } else {
            // No saved preference — auto-detect from terminal negotiation
            $fallback = $this->shouldUseAsciiFallback($state);
            $this->terminalCharset = $fallback ? 'ascii' : 'utf8';
            $this->asciiTextMode   = $fallback;
        }
        $this->ansiColorEnabled = ($state['terminal_ansi_color'] ?? 'yes') !== 'no';
        TelnetUtils::setAnsiColorEnabled($this->ansiColorEnabled);
    }

    /**
     * Encode a UTF-8 string for the current terminal's character set.
     */
    public function encodeForTerminal(string $text): string
    {
        return match ($this->terminalCharset) {
            'utf8'  => $text,
            'cp437' => $this->convertToCP437($text),
            default => $this->normalizeTerminalAscii($text),
        };
    }

    /**
     * Convert a UTF-8 string to CP437, transliterating where possible.
     */
    private function convertToCP437(string $text): string
    {
        if (!preg_match('/[^\x20-\x7E\r\n\t]/', $text)) {
            return $text;
        }
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'CP437//TRANSLIT//IGNORE', $text);
            if (is_string($converted) && $converted !== '') {
                return $converted;
            }
        }
        return preg_replace('/[^\x20-\x7E\r\n\t]/', '', $text) ?? $text;
    }

    /**
     * Get line drawing characters for the active terminal character set and
     * the configured border style. Falls back toward simpler styles when the
     * client's charset cannot render the requested glyphs.
     *
     * @return array{h:string,h_bold:string,v:string,tl:string,tr:string,bl:string,br:string,l_tee:string,r_tee:string,shadow_char:string}
     */
    private function getLineDrawingChars(): array
    {
        // Border glyphs depend on character-set capability, not color
        // preference. Monochrome UTF-8/CP437 sessions should still keep their
        // line-drawing characters; only ASCII terminals need ASCII framing.
        if ($this->terminalCharset === 'ascii') {
            return $this->borderGlyphs('ascii');
        }

        $configured = \BinktermPHP\AppearanceConfig::getTermBorderStyle();
        $style = $this->resolveEffectiveBorderStyle($configured);
        return $this->borderGlyphs($style);
    }

    /**
     * Resolve the effective border style for the current client charset.
     * UTF-8-only styles fall back on cp437 terminals; all non-ascii styles
     * fall back to ascii on ASCII-only terminals.
     */
    private function resolveEffectiveBorderStyle(string $style): string
    {
        if ($this->terminalCharset === 'utf8') {
            return $style;
        }
        // cp437: heavy and rounded require UTF-8 codepoints not in the CP437 set
        return match ($style) {
            'heavy'   => 'classic',
            'rounded' => 'single',
            default   => $style,
        };
    }

    /**
     * Return the glyph set for the given resolved border style name.
     *
     * @return array{h:string,h_bold:string,v:string,tl:string,tr:string,bl:string,br:string,l_tee:string,r_tee:string,shadow_char:string}
     */
    private function borderGlyphs(string $style): array
    {
        return match ($style) {
            'double' => [
                'h' => '═', 'h_bold' => '═', 'v' => '║',
                'tl' => '╔', 'tr' => '╗', 'bl' => '╚', 'br' => '╝',
                'l_tee' => '╠', 'r_tee' => '╣', 'shadow_char' => '',
            ],
            'single' => [
                'h' => '─', 'h_bold' => '─', 'v' => '│',
                'tl' => '┌', 'tr' => '┐', 'bl' => '└', 'br' => '┘',
                'l_tee' => '├', 'r_tee' => '┤', 'shadow_char' => '',
            ],
            'heavy' => [
                'h' => '━', 'h_bold' => '━', 'v' => '┃',
                'tl' => '┏', 'tr' => '┓', 'bl' => '┗', 'br' => '┛',
                'l_tee' => '┣', 'r_tee' => '┫', 'shadow_char' => '',
            ],
            'rounded' => [
                'h' => '─', 'h_bold' => '─', 'v' => '│',
                'tl' => '╭', 'tr' => '╮', 'bl' => '╰', 'br' => '╯',
                'l_tee' => '├', 'r_tee' => '┤', 'shadow_char' => '',
            ],
            'minimal' => [
                'h' => '─', 'h_bold' => '─', 'v' => ' ',
                'tl' => '─', 'tr' => '─', 'bl' => '─', 'br' => '─',
                'l_tee' => '─', 'r_tee' => '─', 'shadow_char' => '',
            ],
            'mixed' => [
                'h' => '═', 'h_bold' => '═', 'v' => '│',
                'tl' => '╒', 'tr' => '╕', 'bl' => '╘', 'br' => '╛',
                'l_tee' => '╞', 'r_tee' => '╡', 'shadow_char' => '',
            ],
            'shadow' => [
                'h' => '─', 'h_bold' => '═', 'v' => '│',
                'tl' => '╔', 'tr' => '╗', 'bl' => '╚', 'br' => '╝',
                'l_tee' => '╠', 'r_tee' => '╣', 'shadow_char' => '▒',
            ],
            'ascii' => [
                'h' => '-', 'h_bold' => '=', 'v' => '|',
                'tl' => '+', 'tr' => '+', 'bl' => '+', 'br' => '+',
                'l_tee' => '+', 'r_tee' => '+', 'shadow_char' => '',
            ],
            default => [ // 'classic' — double corners/tees, single sides and divider
                'h' => '─', 'h_bold' => '═', 'v' => '│',
                'tl' => '╔', 'tr' => '╗', 'bl' => '╚', 'br' => '╝',
                'l_tee' => '╠', 'r_tee' => '╣', 'shadow_char' => '',
            ],
        };
    }

    /**
     * Public wrapper so helper classes can reuse the terminal's frame glyphs.
     *
     * @return array{h:string,h_bold:string,v:string,tl:string,tr:string,bl:string,br:string,l_tee:string,r_tee:string}
     */
    public function getTerminalLineDrawingChars(): array
    {
        return $this->getLineDrawingChars();
    }

    /**
     * Return the resolved terminal character set for this session ('utf8', 'cp437', or 'ascii').
     *
     * Prefer this over reading $state['terminal_charset'] directly — the instance property
     * is authoritative and handles fallback inference (e.g. SSH clients, TTYPE negotiation)
     * that the raw state key does not capture.
     */
    public function getTerminalCharset(): string
    {
        return $this->terminalCharset;
    }

    /**
     * Remove a translated menu line's leading "<key>) " prefix if present.
     */
    private function stripMenuHotkeyPrefix(string $line, string $hotkey): string
    {
        $pattern = '/^\s*' . preg_quote($hotkey, '/') . '\)\s*/iu';
        $stripped = preg_replace($pattern, '', $line, 1);
        return $stripped ?? $line;
    }

    /**
     * Show a prompt, read a line.  Disables echo for passwords when $echo=false.
     */
    public function prompt($conn, array &$state, string $label, bool $echo = true): ?string
    {
        $this->setEcho($conn, $state, $echo);
        $this->safeWrite($conn, $label);
        $value = $this->readLineWithIdleCheck($conn, $state);
        if (!$echo) {
            $this->setEcho($conn, $state, true);
        }
        return $value;
    }

    /**
     * Control server-side echo.  For Telnet, sends IAC WILL/DONT ECHO commands.
     * SSH terminals manage echo via PTY settings negotiated at the SSH layer.
     */
    private function setEcho($conn, array &$state, bool $enable): void
    {
        $state['input_echo'] = $enable;
        if (!$this->isSsh && empty($state['is_rlogin'])) {
            $this->sendTelnetCommand($conn, self::WILL, self::OPT_ECHO);
            $this->sendTelnetCommand($conn, self::DONT, self::OPT_ECHO);
        }
    }

    /**
     * Read a line, looping through idle-timeout warnings.
     *
     * Returns null on Ctrl-C, and also when no more input can arrive, in which
     * case $state['input_closed'] is set.
     */
    public function readLineWithIdleCheck($conn, array &$state): ?string
    {
        while (true) {
            [$line, $timedOut, $shouldDisconnect] = $this->readTelnetLineWithTimeout($conn, $state);
            if ($shouldDisconnect) {
                $state['input_closed'] = true;
                return null;
            }
            if ($timedOut) { continue; }
            if ($line === null && (!is_resource($conn) || feof($conn))) {
                $state['input_closed'] = true;
            }
            return $line;
        }
    }

    /**
     * Read a single key token, looping through idle-timeout warnings.
     * Returns normalized tokens: UP, DOWN, LEFT, RIGHT, HOME, END,
     * ENTER, BACKSPACE, CHAR:<c>, or null on disconnect.
     */
    public function readKeyWithIdleCheck($conn, array &$state): ?string
    {
        $startRows = $state['rows'] ?? null;
        $startCols = $state['cols'] ?? null;
        while (true) {
            [$key, $timedOut, $shouldDisconnect] = $this->readTelnetKeyWithTimeout($conn, $state);
            if ($shouldDisconnect) { return null; }
            if ($timedOut) {
                // A NAWS update is folded into protocol chatter by readRawChar().
                // Hand control back to the caller (with an empty token) so its
                // resize check can repaint immediately instead of waiting for
                // the next real keypress.
                if (($state['rows'] ?? null) !== $startRows || ($state['cols'] ?? null) !== $startCols) {
                    return '';
                }
                continue;
            }
            return $key;
        }
    }

    /**
     * Key reader for editable line input (the shared line editor / text fields).
     *
     * Same idle-timeout looping and token set as {@see readKeyWithIdleCheck()},
     * but over {@see readKeyWithTimeout()}, which does NOT apply the menu-style
     * "swallow a queued line terminator after a printable" peek. That peek is
     * right for single-key menus ("L<Enter>") but wrong for a text field: it
     * eats an LF that should have submitted the line, so a multi-line paste runs
     * on forever instead of ending at the first newline. `readKeyWithTimeout()`
     * still collapses a real CR-LF pair into one ENTER.
     *
     * @return string|null a normalised token, or null on disconnect
     */
    public function readLineKeyWithIdleCheck($conn, array &$state): ?string
    {
        while (true) {
            [$key, $timedOut, $shouldDisconnect] = $this->readKeyWithTimeout($conn, $state, 30000);
            if ($shouldDisconnect) { return null; }
            if ($timedOut || $key === null) { continue; }
            return $key;
        }
    }

    /**
     * Read a single key token with an upper-bound timeout.
     *
     * Returns [string|null $key, bool $timedOut, bool $shouldDisconnect].
     * This is intended for interactive full-screen handlers that need to
     * interleave input with periodic polling/redraw work.
     */
    public function readKeyWithTimeout($conn, array &$state, int $timeoutMs): array
    {
        if ($this->authSessionRevoked()) {
            return $this->disconnectRevokedSession($conn, $state);
        }
        $elapsed   = time() - ($state['last_activity'] ?? time());
        $warnAt    = (int)($state['idle_warning_timeout'] ?? 300);
        $disconnAt = (int)($state['idle_disconnect_timeout'] ?? 420);

        if ($elapsed >= $disconnAt) {
            $this->writeLine($conn, '');
            $this->writeLine($conn, $this->colorize($this->t('ui.terminalserver.server.idle.disconnect', 'Idle timeout - disconnecting...', [], $state['locale'] ?? $this->systemLocale), self::ANSI_YELLOW));
            $this->writeLine($conn, '');
            return [null, true, true];
        }
        if (empty($state['idle_warned']) && $elapsed >= $warnAt) {
            $this->writeLine($conn, '');
            $this->writeLine($conn, $this->colorize($this->t('ui.terminalserver.server.idle.warning_key', 'Are you still there? (Press any key to continue)', [], $state['locale'] ?? $this->systemLocale), self::ANSI_YELLOW . self::ANSI_BOLD));
            $this->writeLine($conn, '');
            $state['idle_warned'] = true;
            return ['', true, false];
        }

        $idleRemainingMs = (($state['idle_warned'] ?? false) ? $disconnAt : $warnAt) - $elapsed;
        $idleRemainingMs = max(0, $idleRemainingMs * 1000);
        $waitMs = max(0, min($timeoutMs, $idleRemainingMs, 30000));

        $read = [$conn];
        $write = $except = null;
        $sec = (int)floor($waitMs / 1000);
        $usec = ($waitMs % 1000) * 1000;
        $hasData = @stream_select($read, $write, $except, $sec, $usec);
        if ($hasData === false) { return [null, false, true]; }
        if ($hasData === 0) {
            if ((time() - ($state['last_activity'] ?? time())) >= $disconnAt) {
                return [null, true, true];
            }
            return ['', true, false];
        }

        $char = $this->readRawChar($conn, $state);
        if ($char === null) {
            return [null, false, true];
        }
        // Protocol chatter (negotiation, device reports, bracketed-paste
        // markers) that readRawChar folded away. Not a keypress — let the
        // caller's loop re-read rather than surfacing an empty token that a
        // text field would mistake for Esc/cancel.
        if ($char === "\x00") {
            return ['', true, false];
        }

        $state['last_activity'] = time();
        $state['idle_warned'] = false;

        if ($char === self::KEY_UP) { return ['UP', false, false]; }
        if ($char === self::KEY_DOWN) { return ['DOWN', false, false]; }
        if ($char === self::KEY_LEFT) { return ['LEFT', false, false]; }
        if ($char === self::KEY_RIGHT) { return ['RIGHT', false, false]; }
        if ($char === self::KEY_HOME) { return ['HOME', false, false]; }
        if ($char === self::KEY_END || $char === self::KEY_END_ALT) { return ['END', false, false]; }
        if ($char === self::KEY_PGUP || $char === self::KEY_PGUP_ALT) { return ['PGUP', false, false]; }
        if ($char === self::KEY_PGDOWN || $char === self::KEY_PGDOWN_ALT) { return ['PGDOWN', false, false]; }
        if ($char === self::KEY_SHIFT_TAB) { return ['SHIFT_TAB', false, false]; }
        if ($char === self::KEY_DELETE) { return ['DELETE', false, false]; }
        // Standalone ESC. readRawChar() returns a bare 0x1B only when no escape
        // sequence followed within its disambiguation window; real sequences
        // come back multi-byte. Report it as 'ESC' rather than an empty token.
        if (strlen($char) === 1 && ord($char) === 27) { return ['ESC', false, false]; }

        $ord = ord($char[0]);
        if ($ord === 9) { return ['TAB', false, false]; }
        if ($ord === 13) {
            $read = [$conn];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 0, 50000) > 0) {
                $next = $this->readRawChar($conn, $state);
                if ($next !== null && ord($next) !== 10 && ord($next) !== 0) {
                    $state['pushback'] = ($state['pushback'] ?? '') . $next;
                }
            }
            return ['ENTER', false, false];
        }
        if ($ord === 10) { return ['ENTER', false, false]; }
        if ($ord === 8 || $ord === 127) { return ['BACKSPACE', false, false]; }
        if ($ord >= 32 && $ord < 127) { return ['CHAR:' . $char, false, false]; }
        // A reassembled UTF-8 codepoint (readRawChar returns the whole sequence).
        if (strlen($char) > 1 && ($ord & 0xC0) === 0xC0) { return ['CHAR:' . $char, false, false]; }
        if ($ord === 3) { return ['CTRL_C', false, false]; }
        if ($ord === 5) { return ['CTRL_E', false, false]; }
        if ($ord === 11) { return ['CTRL_K', false, false]; }
        if ($ord === 13) { return ['ENTER', false, false]; }
        if ($ord === 26) { return ['CTRL_Z', false, false]; }

        return ['', false, false];
    }

    // ===== PROTOCOL NEGOTIATION (TELNET / RLOGIN) =====

    /**
     * Detect and consume RFC 1282 RLogin client handshake if present.
     * An RLogin client initiates the session by sending:
     *   \0 client_username \0 server_username \0 terminal_type/speed \0
     * Unlike Telnet (which begins with nothing or IAC 0xFF), RLogin always starts with 0x00.
     */
    private function detectRloginHandshake($conn, array &$state): bool
    {
        $read = [$conn];
        $write = $except = null;
        if (@stream_select($read, $write, $except, 0, 200000) < 1) {
            return false;
        }

        $peek = @stream_socket_recvfrom($conn, 1, STREAM_PEEK);
        if ($peek !== "\x00") {
            return false;
        }

        // Consume leading null byte
        @fread($conn, 1);

        $fields = [];
        $current = '';
        $deadline = microtime(true) + 1.0;
        while (count($fields) < 3 && microtime(true) < $deadline) {
            $char = @fread($conn, 1);
            if ($char === false || $char === '') {
                $r = [$conn];
                if (@stream_select($r, $write, $except, 0, 50000) < 1) {
                    break;
                }
                continue;
            }
            if ($char === "\x00") {
                $fields[] = $current;
                $current = '';
            } else {
                $current .= $char;
            }
        }
        if ($current !== '' && count($fields) < 3) {
            $fields[] = $current;
        }

        $clientUser = $fields[0] ?? '';
        $serverUser = $fields[1] ?? '';
        $termSpeed  = $fields[2] ?? '';

        $termParts = explode('/', $termSpeed);
        $termType = strtoupper(trim($termParts[0] ?? 'ANSI'));
        if ($termType === '') {
            $termType = 'ANSI';
        }

        $state['terminal_type'] = $termType;
        $state['is_rlogin'] = true;
        if ($clientUser !== '') {
            $state['rlogin_client_user'] = $clientUser;
        }
        $this->recordTerminalType($conn, $state, $termType);

        // Send the RFC 1282 single null-byte ACK
        $this->safeWrite($conn, "\x00");

        $this->ansiColorEnabled = true;
        TelnetUtils::setAnsiColorEnabled(true);

        if ($this->debug) {
            $this->log("RLogin handshake accepted: client='{$clientUser}' server='{$serverUser}' term='{$termType}'");
        }

        return true;
    }

    /**
     * Send initial TELNET option negotiations to the client.
     */
    private function negotiateTelnet($conn): void
    {
        // Do NOT negotiate OPT_BINARY: if the client accepts binary mode it stops
        // interpreting 0xFF as IAC, but our ZMODEM layer always doubles 0xFF for
        // telnet transport.  Leaving binary mode un-negotiated keeps both sides
        // consistent — the client continues to IAC-unescape incoming data and
        // IAC-escape outgoing data.
        //
        // Do NOT send DO LINEMODE: some clients (e.g. ZOC) pause display rendering
        // while waiting for the server to send a linemode subnegotiation (IAC SB
        // LINEMODE MODE … IAC SE) that never comes, producing a blank-screen hang
        // until the user presses a key.  A BBS needs character-at-a-time mode;
        // WILL ECHO + WILL SUPPRESS-GA already establish that without linemode.
        //
        // WILL ECHO + DONT ECHO must be sent early so the client disables its own
        // local echo (pty ECHO flag) before the sixel probe sends ESC[c.  Without
        // this, the terminal generates the DA1 response and the telnet client echoes
        // it back to the screen as visible text (^[[?63;...c) before the banner.
        $this->sendTelnetCommand($conn, self::WILL,      self::OPT_ECHO);
        $this->sendTelnetCommand($conn, self::DONT,      self::OPT_ECHO);
        $this->sendTelnetCommand($conn, self::TELNET_DO, self::OPT_NAWS);
        $this->sendTelnetCommand($conn, self::WILL,      self::OPT_SUPPRESS_GA);
        $this->sendTelnetCommand($conn, self::TELNET_DO, self::OPT_TTYPE);
    }

    /**
     * Send a three-byte IAC command.
     */
    private function sendTelnetCommand($conn, int $cmd, int $opt): void
    {
        $this->safeWrite($conn, chr(self::IAC) . chr($cmd) . chr($opt));
    }

    /**
     * Send "TERMINAL-TYPE SEND" subnegotiation request.
     */
    private function requestTerminalType($conn): void
    {
        $this->safeWrite($conn, chr(self::IAC) . chr(self::SB) . chr(self::OPT_TTYPE) . chr(1) . chr(self::IAC) . chr(self::SE));
    }

    /**
     * Probe whether the remote terminal supports ANSI escape sequences by
     * sending a Device Status Report (DSR, ESC[6n) and waiting for a Cursor
     * Position Report (CPR, ESC[row;colR) in response.
     *
     * ANSI-capable terminals reply within a few hundred milliseconds.
     * Dumb terminals, raw TCP clients, and bots produce no response.
     *
     * Any bytes read that are not part of the CPR (e.g. lingering TELNET
     * subnegotiation data) are pushed back into $state['pushback'] so that
     * subsequent reads are not disrupted.
     *
     * @param resource $conn
     * @param array    &$state Session state (pushback used for leftover bytes)
     * @return bool True if a CPR response was received (ANSI supported)
     */
    private function probeAnsiSupport($conn, array &$state): bool
    {
        // Perform the RFC 1091 TTYPE handshake at connection start and use the
        // terminal-type string to determine ANSI color support.
        //
        // We send TTYPE SEND only after receiving IAC WILL TTYPE from the client
        // (proper RFC sequence).  Sending it immediately — before the client
        // acknowledges DO TTYPE — causes many clients to ignore the request.
        //
        // We do NOT send ESC[6n (DSR/CPR): several clients (notably SyncTerm)
        // pause display rendering while waiting to send the CPR reply, producing
        // a blank-screen hang until the user presses a key.

        $buf            = '';
        $deadline       = microtime(true) + 2.0;
        $inSb           = false;
        $sbOpt          = -1;
        $sbData         = '';
        $ttype          = '';
        $sentTtypeSend  = false;

        while (microtime(true) < $deadline) {
            if (!is_resource($conn) || feof($conn)) {
                break;
            }
            $read  = [$conn];
            $write = $except = null;
            $usec  = max(0, (int)(($deadline - microtime(true)) * 1_000_000));
            if (@stream_select($read, $write, $except, 0, $usec) < 1) {
                break;
            }

            $chunk = @fread($conn, 256);
            if ($chunk === false || $chunk === '') {
                if (feof($conn)) { break; }
                continue;
            }

            $i   = 0;
            $len = strlen($chunk);
            while ($i < $len) {
                $byte = ord($chunk[$i]);

                // Inside a subnegotiation — accumulate until IAC SE
                if ($inSb) {
                    if ($byte === self::IAC && $i + 1 < $len && ord($chunk[$i + 1]) === self::SE) {
                        if ($sbOpt === self::OPT_NAWS && strlen($sbData) >= 4) {
                            $w = (ord($sbData[0]) << 8) | ord($sbData[1]);
                            $h = (ord($sbData[2]) << 8) | ord($sbData[3]);
                            if ($w > 0) { $state['cols'] = $w; }
                            if ($h > 0) { $state['rows'] = $h; }
                            if ($this->debug) { $this->log("probe NAWS: {$w}x{$h}"); }
                        } elseif ($sbOpt === self::OPT_TTYPE && strlen($sbData) >= 2 && ord($sbData[0]) === 0) {
                            $ttype = trim(substr($sbData, 1));
                            $this->recordTerminalType($conn, $state, $ttype);
                        }
                        $inSb   = false;
                        $sbOpt  = -1;
                        $sbData = '';
                        $i += 2; // skip IAC SE
                    } else {
                        $sbData .= $chunk[$i];
                        $i++;
                    }
                    continue;
                }

                // IAC command handling
                if ($byte === self::IAC && $i + 1 < $len) {
                    $cmd = ord($chunk[$i + 1]);
                    if (in_array($cmd, [self::TELNET_DO, self::DONT, self::WILL, self::WONT], true)) {
                        $opt = ($i + 2 < $len) ? ord($chunk[$i + 2]) : -1;
                        // Send TTYPE SEND as soon as the client agrees to TTYPE
                        if ($cmd === self::WILL && $opt === self::OPT_TTYPE && !$sentTtypeSend) {
                            $this->requestTerminalType($conn);
                            $sentTtypeSend = true;
                        }
                        $i += ($opt >= 0) ? 3 : 2;
                        continue;
                    }
                    if ($cmd === self::SB && $i + 2 < $len) {
                        $sbOpt  = ord($chunk[$i + 2]);
                        $sbData = '';
                        $inSb   = true;
                        $i += 3; // IAC SB OPT
                        continue;
                    }
                    // Unknown IAC — skip the IAC byte only
                    $i++;
                    continue;
                }

                $buf .= $chunk[$i];
                $i++;
            }

            // Stop as soon as we have the TTYPE IS response
            if ($ttype !== '') {
                break;
            }
        }

        // Push back any non-IAC bytes accumulated (e.g. early keystrokes)
        if ($buf !== '') {
            $state['pushback'] = $buf . ($state['pushback'] ?? '');
        }

        // ANSI color: enabled for any recognised terminal type except DUMB / empty
        $ttypeUpper = strtoupper(trim($ttype));
        return $ttypeUpper !== '' && $ttypeUpper !== 'DUMB' && $ttypeUpper !== 'UNKNOWN';
    }

    /**
     * Query the terminal for Sixel graphics support via Primary Device Attributes (ESC[c).
     *
     * Sends the DA1 request and waits briefly for the response (ESC[?<params>c).
     * If attribute 4 appears in the parameter list the terminal supports Sixels.
     * Any non-DA bytes received are pushed back into $state['pushback'] so
     * subsequent reads are not disrupted.
     *
     * @param resource $conn
     * @param array    &$state Session state
     */
    private function probeSixelSupport($conn, array &$state): void
    {
        // Check the pushback buffer first: probeAnsiSupport drains all non-IAC
        // bytes (including ESC sequences) into state['pushback'].  If the
        // terminal sent a proactive DA1 response during the TTYPE exchange we
        // will find it there without needing to send a second ESC[c request.
        $existing = $state['pushback'] ?? '';
        if ($this->debug && $existing !== '') {
            $this->log('Sixel probe pushback: ' . bin2hex($existing));
        }
        if (preg_match('/\033\[\?([0-9;]+)c/', $existing, $m, PREG_OFFSET_CAPTURE)) {
            $attrs = explode(';', $m[1][0]);
            $this->sixelSupported = in_array('4', $attrs, true);
            // Strip the DA1 response from pushback so it is not echoed back
            // to the terminal as if it were user input.
            $daStart = $m[0][1];
            $daEnd   = $daStart + strlen($m[0][0]);
            $state['pushback'] = substr($existing, 0, $daStart) . substr($existing, $daEnd);
            if ($this->debug) {
                $this->log('Sixel probe (from pushback): ' . ($this->sixelSupported ? 'supported' : 'not supported'));
            }
            return;
        }

        // Primary Device Attributes request: CSI c
        $this->safeWrite($conn, "\033[c");

        $deadline = microtime(true) + 1.5;
        $buf      = '';

        while (microtime(true) < $deadline) {
            if (!is_resource($conn) || feof($conn)) {
                break;
            }
            $read  = [$conn];
            $write = $except = null;
            $usec  = max(0, (int)(($deadline - microtime(true)) * 1_000_000));
            if (@stream_select($read, $write, $except, 0, $usec) < 1) {
                break;
            }

            $chunk = @fread($conn, 256);
            if ($chunk === false || $chunk === '') {
                if (feof($conn)) { break; }
                continue;
            }
            $buf .= $chunk;

            // Only break early when the full DA response pattern is present.
            // Breaking on any 'c' could fire prematurely on late telnet
            // negotiation data or other terminal responses arriving in the
            // same read window before the DA reply comes through.
            if (preg_match('/\033\[\?[0-9;]*c/', $buf)) {
                break;
            }
        }

        if ($this->debug) {
            $this->log('Sixel probe raw: ' . bin2hex($buf));
        }

        // Parse Primary DA response: ESC [ ? <params> c
        if (preg_match('/\033\[\?([0-9;]+)c/', $buf, $matches)) {
            $attrs = explode(';', $matches[1]);
            $this->sixelSupported = in_array('4', $attrs, true);

            // Push back any bytes that follow the DA response
            $daEnd    = strpos($buf, $matches[0]) + strlen($matches[0]);
            $leftover = substr($buf, $daEnd);
            if ($leftover !== '') {
                $state['pushback'] = $leftover . ($state['pushback'] ?? '');
            }
        } else {
            // No DA1 response (ESC[?...c) received. Strip any other device
            // attribute responses (DA2 ESC[>...c, DA3 ESC[=...c) before
            // pushing back — they are terminal protocol replies to our probe,
            // not user input, and must not be injected into the input stream.
            $leftover = preg_replace('/\033\[[?>=]?[0-9;]*c/', '', $buf);
            if ($leftover !== '') {
                $state['pushback'] = $leftover . ($state['pushback'] ?? '');
            }
        }

        if ($this->debug) {
            $this->log('Sixel probe: ' . ($this->sixelSupported ? 'supported' : 'not supported'));
        }
    }

    /**
     * Multibyte-aware str_pad. Pads $str to $length visual columns using mb_strlen
     * so that UTF-8 strings with accented characters align correctly in the terminal.
     */
    private function mbStrPad(string $str, int $length, string $padStr = ' ', int $padType = STR_PAD_RIGHT): string
    {
        $pad = max(0, $length - mb_strlen($str, 'UTF-8'));
        $padding = str_repeat($padStr, $pad);
        if ($padType === STR_PAD_BOTH) {
            $left  = (int)floor($pad / 2);
            $right = $pad - $left;
            return str_repeat($padStr, $left) . $str . str_repeat($padStr, $right);
        }
        if ($padType === STR_PAD_LEFT) {
            return $padding . $str;
        }
        return $str . $padding;
    }

    // ===== RATE LIMITING =====

    private function isRateLimited(string $ip): bool
    {
        $this->cleanupOldLoginAttempts();
        return count($this->failedLoginAttempts[$ip] ?? []) >= 5;
    }

    private function cleanupOldLoginAttempts(): void
    {
        $cutoff = time() - 60;
        foreach ($this->failedLoginAttempts as $ip => $attempts) {
            $this->failedLoginAttempts[$ip] = array_filter($attempts, fn($t) => $t > $cutoff);
            if (empty($this->failedLoginAttempts[$ip])) {
                unset($this->failedLoginAttempts[$ip]);
            }
        }
    }

    private function recordFailedLogin(string $ip): void
    {
        $this->cleanupOldLoginAttempts();
        $this->failedLoginAttempts[$ip][] = time();
    }

    private function clearFailedLogins(string $ip): void
    {
        unset($this->failedLoginAttempts[$ip]);
    }

    // ===== BANNER =====

    /**
     * Display the login banner with system info and connection type indicator.
     */
    private function showLoginBanner($conn, array &$state): void
    {
        $this->writeLine($conn, '');
        $this->writeLine($conn, $this->colorize(
            $this->t('ui.terminalserver.server.banner.title', 'BinktermPHP Terminal', [], $state['locale']),
            self::ANSI_MAGENTA . self::ANSI_BOLD
        ));

        if ($this->isSsh) {
            $this->writeLine($conn, $this->colorize('Connected via SSH', self::ANSI_GREEN));
        } elseif ($this->isTls) {
            $this->writeLine($conn, $this->colorize(
                $this->t('ui.terminalserver.server.banner.tls', 'Connected using TLS', [], $state['locale']),
                self::ANSI_GREEN
            ));
        } elseif ($this->tlsEnabled && $this->tlsPort) {
            $this->writeLine($conn, $this->colorize(
                $this->t('ui.terminalserver.server.banner.no_tls', 'Connected without TLS - use port {port} for an encrypted connection', ['port' => $this->tlsPort], $state['locale']),
                self::ANSI_YELLOW
            ));
        }
        $this->writeLine($conn, '');

        if ($this->sixelSupported && TelnetUtils::showSixelScreenIfExists("login.sixel", $this, $conn)) {
            return;
        }

        if (TelnetUtils::showScreenIfExists("login.ans", $this, $conn)) {
            return;
        }

        $config  = BinkpConfig::getInstance();
        $siteUrl = '';
        try { $siteUrl = Config::getSiteUrl(); } catch (\Exception $e) {}

        $rawLines = [
            ['text' => '', 'color' => self::ANSI_DIM, 'center' => false],
            ['text' => $this->t('ui.terminalserver.server.banner.system',   'System: ',   [], $state['locale']) . $config->getSystemName(),     'color' => self::ANSI_CYAN, 'center' => false],
            ['text' => $this->t('ui.terminalserver.server.banner.location', 'Location: ', [], $state['locale']) . $config->getSystemLocation(), 'color' => self::ANSI_DIM,  'center' => false],
            ['text' => $this->t('ui.terminalserver.server.banner.origin',   'Origin: ',   [], $state['locale']) . $config->getSystemOrigin(),   'color' => self::ANSI_DIM,  'center' => false],
        ];
        if ($siteUrl !== '') {
            $rawLines[] = ['text' => '', 'color' => self::ANSI_DIM, 'center' => false];
            $rawLines[] = ['text' => $this->t('ui.terminalserver.server.banner.web', 'Web: ', [], $state['locale']) . $siteUrl, 'color' => self::ANSI_YELLOW, 'center' => false];
        }

        $maxLen = 0;
        foreach ($rawLines as $entry) { $maxLen = max($maxLen, strlen($entry['text'])); }
        $frameWidth = max(48, min(90, $maxLen + 6));
        $innerWidth = $frameWidth - 4;
        $chars      = $this->getLineDrawingChars();
        $border     = $this->encodeForTerminal($chars['tl'] . str_repeat($chars['h'], $frameWidth - 2) . $chars['tr']);
        $bottomBorder = $this->encodeForTerminal($chars['bl'] . str_repeat($chars['h'], $frameWidth - 2) . $chars['br']);
        $cols       = $state['cols'] ?? 80;
        $leftPad    = str_repeat(' ', max(0, (int)floor(($cols - $frameWidth) / 2)));

        $this->writeLine($conn, '');
        $this->writeLine($conn, $leftPad . $this->colorize($border, self::ANSI_MAGENTA));
        foreach ($rawLines as $entry) {
            $text    = $entry['text'];
            $wrapped = wordwrap($text, $innerWidth, "\n", true);
            foreach (explode("\n", $wrapped) as $part) {
                $padded  = $entry['center']
                    ? $this->mbStrPad($part, $innerWidth, ' ', STR_PAD_BOTH)
                    : $this->mbStrPad($part, $innerWidth);
                $line = $chars['v'] . ' ' . $padded . ' ' . $chars['v'];
                $this->writeLine($conn, $leftPad . $this->colorize($this->encodeForTerminal($line), $entry['color']));
            }
        }
        $this->writeLine($conn, $leftPad . $this->colorize($bottomBorder, self::ANSI_MAGENTA));
        $this->writeLine($conn, '');

        if ($siteUrl !== '') {
            $visitLine = $this->t('ui.terminalserver.server.banner.visit_web', 'For a good time visit us on the web @ {url}', ['url' => $siteUrl], $state['locale']);
            $visitPad  = str_repeat(' ', max(0, (int)floor(($cols - strlen($visitLine)) / 2)));
            $this->writeLine($conn, $visitPad . $this->colorize($visitLine, self::ANSI_YELLOW));
            $this->writeLine($conn, '');
        }
    }

    // ===== ANTI-BOT =====

    /**
     * Require the user to press ESC twice before login.
     * Skipped for SSH connections (SSH auth already proves interactivity).
     */
    private function requireEscapeKey($conn, array &$state): bool
    {
        $this->writeLine($conn, '');
        $this->writeLine($conn, $this->colorize(
            $this->t('ui.terminalserver.server.press_esc', 'Press ESC twice to continue...', [], $state['locale']),
            self::ANSI_CYAN
        ));

        $escCount = 0;
        $deadline = time() + 30;
        stream_set_timeout($conn, 2);

        while ($escCount < 2 && time() < $deadline) {
            if (!is_resource($conn) || feof($conn)) { break; }

            $read = [$conn]; $write = $except = null;
            if (@stream_select($read, $write, $except, 2, 0) < 1) { continue; }

            $char = fread($conn, 1);
            if ($char === false || $char === '') {
                if (feof($conn)) { break; }
                continue;
            }

            $byte = ord($char);

            // After CR line termination, swallow one optional LF on next read
            // without using stream_select() lookahead on wrapped streams.
            if (!empty($state['skip_lf_once'])) {
                $state['skip_lf_once'] = false;
                if ($byte === 10) {
                    continue;
                }
            }
            if (!$this->isSsh && empty($state['is_rlogin']) && $byte === self::IAC) {
                $cmd = fread($conn, 1);
                if ($cmd !== false) {
                    $cmdByte = ord($cmd);
                    if (in_array($cmdByte, [self::TELNET_DO, self::DONT, self::WILL, self::WONT], true)) {
                        fread($conn, 1); // consume option byte
                    } elseif ($cmdByte === self::SB) {
                        // Consume subnegotiation data until IAC SE
                        while (($sb = fread($conn, 1)) !== false) {
                            if (ord($sb) === self::IAC) {
                                $next = fread($conn, 1);
                                if ($next !== false && ord($next) === self::SE) { break; }
                            }
                        }
                    }
                }
                continue;
            }
            if ($byte === 0x1B) {
                $escCount++;
                $this->safeWrite($conn, $this->colorize('*', self::ANSI_GREEN));
            }
        }

        stream_set_timeout($conn, 300);

        if ($escCount >= 2) {
            $this->writeLine($conn, '');
            $this->writeLine($conn, '');
            return true;
        }
        return false;
    }

    // ===== WHO'S ONLINE =====

    /**
     * Returns true if the nodelist table contains at least one entry.
     */
    private function nodelistHasEntries(): bool
    {
        try {
            $db   = \BinktermPHP\Database::getLivePdo();
            $stmt = $db->query("SELECT 1 FROM nodelist LIMIT 1");
            return (bool)$stmt->fetch();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Show the who's-online list and wait for a keypress.
     */
    private function showWhosOnline($conn, array &$state, string $session, ?callable $redrawFn = null): void
    {
        $shell = TerminalShellFactory::create($this, $state);
        $response = $this->apiRequest('GET', '/api/whosonline', null, $session);
        $rawUsers = $response['data']['users']          ?? [];
        $minutes  = $response['data']['online_minutes'] ?? 15;
        $users    = [];
        $seenUserIds = [];

        foreach ($rawUsers as $user) {
            $userId = (int)($user['user_id'] ?? 0);
            if ($userId > 0) {
                if (isset($seenUserIds[$userId])) {
                    continue;
                }
                $seenUserIds[$userId] = true;
            }
            $users[] = $user;
        }

        if (!$users) {
            $shell->showAlert(
                $conn,
                $state,
                $this->t('ui.terminalserver.server.whos_online.title', "Who's Online (last {minutes} minutes)", ['minutes' => $minutes], $state['locale']),
                $this->t('ui.terminalserver.server.whos_online.empty', 'No users online.', [], $state['locale']),
                'info'
            );
            return;
        }

        $locale = $state['locale'] ?? 'en';
        $isAdmin = !empty($state['is_admin']);
        $title = $this->t('ui.terminalserver.server.whos_online.title', "Who's Online (last {minutes} minutes)", ['minutes' => $minutes], $locale);
        $items = array_map(function(array $user) use ($isAdmin): string {
            $parts = [$user['username'] ?? 'Unknown'];
            if (!empty($user['location'])) {
                $parts[] = $user['location'];
            }
            if ($isAdmin) {
                if (!empty($user['activity'])) {
                    $parts[] = $user['activity'];
                }
                if (!empty($user['service'])) {
                    $parts[] = $user['service'];
                }
            }
            return implode(' | ', $parts);
        }, $users);

        while (true) {
            $result = $shell->showSelectableDialog(
                $conn,
                $state,
                $title,
                $items,
                $this->t('ui.terminalserver.server.whos_online.status_view', 'View Profile', [], $locale),
                $this->t('ui.terminalserver.server.whos_online.status_back', 'Back', [], $locale),
                0,
                $redrawFn
            );

            if ($result === null || ($result['action'] ?? '') === 'quit') {
                if ($redrawFn !== null) {
                    $redrawFn();
                }
                return;
            }

            $selectedUser = $users[$result['index'] ?? -1] ?? null;
            if ($selectedUser === null || empty($selectedUser['user_id'])) {
                continue;
            }

            $profileResp = $this->apiRequest('GET', '/api/user/public-profile/' . (int)$selectedUser['user_id'], null, $session);
            if (($profileResp['status'] ?? 0) !== 200 || !is_array($profileResp['data']['profile'] ?? null)) {
                $shell->showAlert(
                    $conn,
                    $state,
                    $this->t('ui.terminalserver.profile.title', 'User Profile', [], $locale),
                    $this->t('ui.terminalserver.profile.load_failed', 'Failed to load user profile.', [], $locale),
                    'error'
                );
                continue;
            }

            $shell->showPublicProfileViewer($conn, $state, $profileResp['data']['profile']);
            if ($redrawFn !== null) {
                $redrawFn();
            }
        }
    }

    /**
     * Show system news from data/systemnews.md before entering the shoutbox.
     */
    private function showSystemNews($conn, array &$state): void
    {
        $markdown = \BinktermPHP\AppearanceConfig::getSystemNewsMarkdown();
        if ($markdown === null || trim($markdown) === '') {
            return;
        }

        $ansiEnabled = $this->ansiColorEnabled;
        $renderLines = function(int $contentWidth) use ($markdown, $ansiEnabled): array {
            $rendered = TerminalMarkupRenderer::render('markdown', $markdown, $contentWidth);
            if (!$ansiEnabled) {
                $rendered = array_map(
                    static fn(string $line): string => preg_replace('/\033\[[0-9;]*m/', '', $line) ?? $line,
                    $rendered
                );
            }
            return $rendered;
        };

        $cols = max(10, (int)($state['cols'] ?? 80));
        $boxWidth = max(10, min($cols - 2, 96));
        $lines = $renderLines(max(6, $boxWidth - 4));

        $shell = TerminalShellFactory::create($this, $state);
        $shell->showPagedBox(
            $conn,
            $state,
            'SYSTEM NEWS',
            $lines,
            $this->t('ui.terminalserver.server.press_continue', 'Press any key to continue...', [], $state['locale']),
            4,
            [],
            ['lines_fn' => $renderLines]
        );
    }

    /**
     * Display the configured house rules during registration and require the
     * prospective user to explicitly accept them before continuing.
     *
     * @return bool True when the user accepted (or no house rules are configured),
     *              false when they declined or aborted.
     */
    private function showHouseRulesAndConfirm($conn, array &$state): bool
    {
        $markdown = \BinktermPHP\AppearanceConfig::getHouseRulesMarkdown();
        if ($markdown === null || trim($markdown) === '') {
            // No custom house rules configured — fall back to the built-in
            // default rule set (the same keys the web "House Rules" modal
            // renders via templates/rules.twig when no override exists).
            $loc = $state['locale'] !== '' ? $state['locale'] : null;
            $rule = function(string $key, string $fallback) use ($loc): string {
                $r = $this->translator->translate($key, [], $loc, ['common']);
                return $r === $key ? $fallback : $r;
            };
            $lines = [
                $rule('ui.rules.intro', 'Be excellent to each other and help keep this system welcoming for everyone.'),
                '',
            ];
            $lines[] = '- ' . $rule('ui.rules.item_1', 'Keep it civil. No harassment, hate speech, or personal attacks.');
            $lines[] = '- ' . $rule('ui.rules.item_2', 'No spam or flooding.');
            $lines[] = '- ' . $rule('ui.rules.item_3', 'Respect privacy. Do not share private information without consent.');
            $lines[] = '- ' . $rule('ui.rules.item_4', 'Follow Fidonet etiquette and local network policies.');
            $lines[] = '- ' . $rule('ui.rules.item_5', 'Sysop decisions are final.');
            $markdown = implode("\n", $lines);
        }

        $ansiEnabled = $this->ansiColorEnabled;
        $renderLines = function(int $contentWidth) use ($markdown, $ansiEnabled): array {
            $rendered = TerminalMarkupRenderer::render('markdown', $markdown, $contentWidth);
            if (!$ansiEnabled) {
                $rendered = array_map(
                    static fn(string $line): string => preg_replace('/\033\[[0-9;]*m/', '', $line) ?? $line,
                    $rendered
                );
            }
            return $rendered;
        };

        $cols = max(10, (int)($state['cols'] ?? 80));
        $boxWidth = max(10, min($cols - 2, 96));
        $lines = $renderLines(max(6, $boxWidth - 4));

        $shell = TerminalShellFactory::create($this, $state);
        $shell->showPagedBox(
            $conn,
            $state,
            $this->t('ui.terminalserver.server.registration.house_rules_title', 'HOUSE RULES', [], $state['locale']),
            $lines,
            $this->t('ui.terminalserver.server.press_continue', 'Press any key to continue...', [], $state['locale']),
            4,
            [],
            ['lines_fn' => $renderLines]
        );

        $this->writeLine($conn, '');
        $answer = $this->prompt($conn, $state, $this->t(
            'ui.terminalserver.server.registration.house_rules_prompt',
            'Type YES to accept the house rules and continue: ',
            [], $state['locale']
        ), true);
        $answer = strtolower(trim((string)$answer));

        if (!in_array($answer, ['yes', 'y', 'i agree', 'agree'], true)) {
            $this->writeLine($conn, $this->colorize($this->t(
                'ui.terminalserver.server.registration.house_rules_declined',
                'You must accept the house rules to register.',
                [], $state['locale']
            ), self::ANSI_RED));
            $this->writeLine($conn, '');
            return false;
        }

        $this->writeLine($conn, '');
        return true;
    }

    // ===== AUTHENTICATION =====

    /**
     * Interactive registration flow.
     *
     * @return array|null Login payload when auto-login succeeds, a non-empty
     *                    array without session keys when registration succeeded
     *                    but remains pending, or null on failure/cancel.
     */
    private function attemptRegistration($conn, array &$state): ?array
    {
        $this->writeLine($conn, '');
        $this->writeLine($conn, $this->colorize(
            $this->t('ui.terminalserver.server.registration.title', '=== New User Registration ===', [], $state['locale']),
            self::ANSI_CYAN . self::ANSI_BOLD
        ));
        $this->writeLine($conn, '');
        $this->writeLine($conn, $this->t('ui.terminalserver.server.registration.intro',       'Please provide the following information to create your account.', [], $state['locale']));
        $this->writeLine($conn, $this->colorize($this->t('ui.terminalserver.server.registration.cancel_hint', '(Type "cancel" at any prompt to abort registration)', [], $state['locale']), self::ANSI_DIM));
        $this->writeLine($conn, '');

        if (!$this->showHouseRulesAndConfirm($conn, $state)) {
            return null;
        }

        $fields = [
            ['key' => 'ui.terminalserver.server.registration.username', 'fallback' => \BinktermPHP\Config::allowSpacesInUsernames() ? 'Username (3-20 chars, letters/numbers/underscore/spaces): ' : 'Username (3-20 chars, letters/numbers/underscore): ', 'echo' => true,  'var' => 'username'],
            ['key' => 'ui.terminalserver.server.registration.password', 'fallback' => 'Password (min 8 characters): ',                        'echo' => false, 'var' => 'password'],
            ['key' => 'ui.terminalserver.server.registration.confirm',  'fallback' => 'Confirm password: ',                                   'echo' => false, 'var' => 'confirm'],
        ];
        $data = [];
        foreach ($fields as $f) {
            $val = $this->prompt($conn, $state, $this->t($f['key'], $f['fallback'], [], $state['locale']), $f['echo']);
            if (!$f['echo']) { $this->writeLine($conn, ''); }
            if ($val === null || strtolower(trim($val)) === 'cancel') { return null; }
            $data[$f['var']] = trim($val);
        }

        if ($data['password'] !== $data['confirm']) {
            $this->writeLine($conn, $this->colorize(
                $this->t('ui.terminalserver.server.registration.password_mismatch', 'Error: Passwords do not match.', [], $state['locale']),
                self::ANSI_RED
            ));
            $this->writeLine($conn, '');
            return null;
        }

        // Real name (required)
        $val = $this->prompt($conn, $state, $this->t('ui.terminalserver.server.registration.realname', 'Real Name: ', [], $state['locale']), true);
        if ($val === null || strtolower(trim($val)) === 'cancel') { return null; }
        $data['realname'] = trim($val);

        // Email (required)
        do {
            $val = $this->prompt($conn, $state, $this->t('ui.terminalserver.server.registration.email', 'Email: ', [], $state['locale']), true);
            if ($val === null || strtolower(trim($val)) === 'cancel') { return null; }
            $val = trim($val);
            if (empty($val) || !filter_var($val, FILTER_VALIDATE_EMAIL)) {
                $this->writeLine($conn, $this->colorize(
                    $this->t('ui.terminalserver.server.registration.email_invalid', 'A valid email address is required.', [], $state['locale']),
                    self::ANSI_RED
                ));
            }
        } while (empty($val) || !filter_var($val, FILTER_VALIDATE_EMAIL));
        $data['email'] = $val;

        // Location (optional)
        $val = $this->prompt($conn, $state, $this->t('ui.terminalserver.server.registration.location', 'Location (optional): ', [], $state['locale']), true);
        if ($val === null || strtolower(trim($val)) === 'cancel') { return null; }
        $data['location'] = trim($val);

        // Reason for joining (required)
        do {
            $val = $this->prompt($conn, $state, $this->t('ui.terminalserver.server.registration.reason', 'Reason for joining: ', [], $state['locale']), true);
            if ($val === null || strtolower(trim($val)) === 'cancel') { return null; }
            $val = trim($val);
            if (empty($val)) {
                $this->writeLine($conn, $this->colorize(
                    $this->t('ui.terminalserver.server.registration.reason_required', 'Please provide a reason for joining.', [], $state['locale']),
                    self::ANSI_RED
                ));
            }
        } while (empty($val));
        $data['reason'] = $val;

        $this->writeLine($conn, '');
        $this->writeLine($conn, $this->t('ui.terminalserver.server.registration.submitting', 'Submitting registration...', [], $state['locale']));

        try {
            $result = $this->apiRequest('POST', '/api/register', [
                'username'  => $data['username'],
                'password'  => $data['password'],
                'real_name' => $data['realname'],
                'email'     => $data['email'],
                'location'  => $data['location'],
                'reason'    => $data['reason'],
            ], null);

            if ($result['status'] === 200 || $result['status'] === 201) {
                $autoApproved = !empty($result['data']['auto_approved']);
                $this->writeLine($conn, '');
                $this->writeLine($conn, $this->colorize($this->t('ui.terminalserver.server.registration.success', 'Registration successful!', [], $state['locale']), self::ANSI_GREEN . self::ANSI_BOLD));
                $this->writeLine($conn, '');
                if (!$autoApproved) {
                    $this->writeLine($conn, $this->t('ui.terminalserver.server.registration.pending',        'Your account has been created and is pending approval.', [], $state['locale']));
                    $this->writeLine($conn, $this->t('ui.terminalserver.server.registration.pending_review', 'You will be notified once an administrator has reviewed your registration.', [], $state['locale']));
                    $this->writeLine($conn, '');
                    return ['registered' => true];
                }

                if (!empty($result['cookie'])) {
                    return [
                        'session'    => $result['cookie'],
                        'username'   => $data['username'],
                        'csrf_token' => $result['data']['csrf_token'] ?? null,
                    ];
                }

                $this->writeLine($conn, $this->colorize('Error: Registration succeeded but automatic login did not start.', self::ANSI_RED));
                $this->writeLine($conn, '');
                return null;
            }

            $errorMsg = $result['data']['error'] ?? 'Registration failed';
            $this->writeLine($conn, '');
            $this->writeLine($conn, $this->colorize('Error: ' . $errorMsg, self::ANSI_RED));
            $this->writeLine($conn, '');
            return null;
        } catch (\Throwable $e) {
            $this->writeLine($conn, '');
            $this->writeLine($conn, $this->colorize('Error: ' . $e->getMessage(), self::ANSI_RED));
            $this->writeLine($conn, '');
            return null;
        }
    }

    /**
     * Begin the lost-password reset flow used by the web form.
     */
    private function attemptLostPasswordReset($conn, array &$state): void
    {
        $this->writeLine($conn, '');
        $this->writeLine($conn, $this->colorize(
            $this->t('ui.terminalserver.server.reset_password.title', '=== Password Reset ===', [], $state['locale']),
            self::ANSI_CYAN . self::ANSI_BOLD
        ));
        $this->writeLine($conn, '');
        $this->writeLine($conn, $this->t(
            'ui.terminalserver.server.reset_password.intro',
            'Enter your username, real name, or email address and we will email you a password reset link if the account exists.',
            [],
            $state['locale']
        ));
        $this->writeLine($conn, $this->colorize(
            $this->t('ui.terminalserver.server.reset_password.cancel_hint', '(Press Enter on a blank prompt to cancel)', [], $state['locale']),
            self::ANSI_DIM
        ));
        $this->writeLine($conn, '');

        $identifier = $this->prompt(
            $conn,
            $state,
            $this->t(
                'ui.terminalserver.server.reset_password.identifier_prompt',
                'Username, real name, or email: ',
                [],
                $state['locale']
            ),
            true
        );

        if ($identifier === null || trim($identifier) === '') {
            return;
        }

        $this->writeLine($conn, '');
        $this->writeLine($conn, $this->t(
            'ui.terminalserver.server.reset_password.submitting',
            'Requesting password reset...',
            [],
            $state['locale']
        ));

        try {
            $result = $this->apiRequest('POST', '/api/auth/forgot-password', [
                'usernameOrEmail' => trim($identifier),
            ], null);
        } catch (\Throwable $e) {
            $this->log("Password reset request failed: " . $e->getMessage());
            $this->writeLine($conn, '');
            $this->writeLine($conn, $this->colorize(
                $this->t(
                    'ui.terminalserver.server.reset_password.failed',
                    'Failed to process password reset request.',
                    [],
                    $state['locale']
                ),
                self::ANSI_RED
            ));
            $this->writeLine($conn, '');
            $this->writeLine($conn, $this->colorize(
                $this->t('ui.terminalserver.server.press_any_key', 'Press any key to return...', [], $state['locale']),
                self::ANSI_YELLOW
            ));
            $this->readRawChar($conn, $state);
            return;
        }

        if ($result['status'] >= 200 && $result['status'] < 300 && !empty($result['data']['success'])) {
            $this->writeLine($conn, '');
            $this->writeLine($conn, $this->colorize(
                $this->t(
                    'ui.terminalserver.server.reset_password.success',
                    'If an account with that username, real name, or email exists, a password reset link has been sent.',
                    [],
                    $state['locale']
                ),
                self::ANSI_GREEN
            ));
            $this->writeLine($conn, $this->t(
                'ui.terminalserver.server.reset_password.check_email',
                'Please check your email inbox and spam folder for the reset link.',
                [],
                $state['locale']
            ));
        } else {
            $errorMessage = trim((string)($result['data']['error'] ?? ''));
            $this->log(
                'Password reset request failed'
                . ($result['status'] ? " (HTTP {$result['status']})" : '')
                . ($errorMessage !== '' ? ": {$errorMessage}" : '')
            );
            $this->writeLine($conn, '');
            $this->writeLine($conn, $this->colorize(
                $this->t(
                    'ui.terminalserver.server.reset_password.failed',
                    'Failed to process password reset request.',
                    [],
                    $state['locale']
                ),
                self::ANSI_RED
            ));
        }

        $this->writeLine($conn, '');
        $this->writeLine($conn, $this->colorize(
            $this->t('ui.terminalserver.server.press_any_key', 'Press any key to return...', [], $state['locale']),
            self::ANSI_YELLOW
        ));
        $this->readRawChar($conn, $state);
    }

    /** True for connections that carry what the user types in clear text. */
    public function isPlaintextConnection(): bool
    {
        return !$this->isSsh && !$this->isTls;
    }

    /**
     * Prompt for username + password and call the login API. Unless this is a
     * QWK transfer, pressing Enter at the password prompt offers code sign-in.
     * QWK automation parses these prompts, so they stay unchanged there.
     *
     * @return array|null ['session'=>..., 'username'=>..., 'csrf_token'=>...] or null on failure
     */
    private function attemptLogin($conn, array &$state, string &$attemptedUsername = '', bool $qwkTransfer = false): ?array
    {
        $username = $this->prompt($conn, $state, $this->t('ui.terminalserver.server.login.username_prompt', 'Username: ', [], $state['locale']), true);
        if ($username === null) { return null; }
        $attemptedUsername = $username;

        // The sysop may have changed the setting since the daemon started.
        \BinktermPHP\BbsConfig::reload();
        $offerCode = !$qwkTransfer && TerminalSignIn::isFeatureEnabled();
        $password = $this->prompt($conn, $state, $offerCode
            ? $this->t('ui.terminalserver.server.login.password_or_code_prompt', 'Password (or press Enter to use a code): ', [], $state['locale'])
            : $this->t('ui.terminalserver.server.login.password_prompt', 'Password: ', [], $state['locale']), false);
        if ($password === null) { return null; }
        $this->writeLine($conn, '');

        if ($offerCode && $password === '') {
            return $this->attemptCodeLogin($conn, $state, $username);
        }

        $transport = $this->isSsh ? 'ssh' : 'telnet';
        try {
            $result = $this->apiRequest('POST', '/api/auth/login', [
                'username' => $username,
                'password' => $password,
                'service'  => $transport,
                'plaintext' => $this->isPlaintextConnection(),
            ], null);
        } catch (\Throwable $e) {
            $this->writeLine($conn, $this->colorize('Login failed: ' . $e->getMessage(), self::ANSI_RED));
            return null;
        }

        if ($result['status'] !== 200 || empty($result['cookie'])) {
            // Shown after every failure, so it does not reveal who blocked
            // password sign-in.
            if ($offerCode && $this->isPlaintextConnection()) {
                $this->writeLine($conn, $this->t('ui.terminalserver.server.login.code_hint', 'Tip: press Enter at the password prompt to sign in with a code.', [], $state['locale']));
            }
            return null;
        }

        return [
            'session'    => $result['cookie'],
            'username'   => $username,
            'csrf_token' => $result['data']['csrf_token'] ?? null,
        ];
    }

    /**
     * Sign in with an emailed or authenticator code instead of a password. Both
     * choices are offered for every username so the menu reveals nothing about
     * the account.
     *
     * @return array|null Same shape as attemptLogin()
     */
    private function attemptCodeLogin($conn, array &$state, string $username): ?array
    {
        $locale = $state['locale'];
        $transport = $this->isSsh ? 'ssh' : 'telnet';
        $ip = (string)$this->peerIp;

        try {
            $signIn = new TerminalSignIn();
            $mail = $signIn->isMailAvailable();

            if ($mail) {
                $this->writeLine($conn, $this->t('ui.terminalserver.server.code_login.email_option', '  (E) Email me a code', [], $locale));
            }
            $this->writeLine($conn, $this->t('ui.terminalserver.server.code_login.totp_option', '  (A) Authenticator app code', [], $locale));
            $choice = $this->prompt($conn, $state, $this->t('ui.terminalserver.server.code_login.choice_prompt', 'Choice (Enter to cancel): ', [], $locale), true);
            if ($choice === null) { return null; }
            $choice = strtolower(trim($choice));

            if ($choice === 'a') {
                $code = $this->prompt($conn, $state, $this->t('ui.terminalserver.server.code_login.totp_prompt', 'Authenticator code: ', [], $locale), true);
                if ($code === null || trim($code) === '') { return null; }
                $result = $signIn->loginWithTotp($username, trim($code), $ip, $transport);
                if ($result === null) {
                    $this->writeCodeRejected($conn, $locale);
                }
                return $result;
            }

            if ($choice !== 'e' || !$mail) {
                return null;
            }

            $request = $signIn->createEmailLogin($username, $ip);
            $this->writeLine($conn, $this->t('ui.terminalserver.server.code_login.email_sent', 'If that account uses emailed codes, one is on its way.', [], $locale));

            // Waiting for mail takes longer than typing a password.
            $idle = [$state['idle_warning_timeout'], $state['idle_disconnect_timeout']];
            $state['idle_warning_timeout'] = $state['idle_disconnect_timeout'] = max($idle[1], 300);

            // Send after the message above, and never answer a guess sooner than
            // this, so response time does not show whether mail was sent.
            $earliestReply = time() + 8;
            $request['send']();

            $result = null;
            for ($try = 1; $try <= 3 && $result === null; $try++) {
                $code = $this->prompt($conn, $state, $this->t('ui.terminalserver.server.code_login.email_prompt', 'Emailed code (Enter to cancel): ', [], $locale), true);
                if ($code === null || trim($code) === '') { break; }
                if (time() < $earliestReply) {
                    sleep($earliestReply - time());
                }
                $result = TerminalSignIn::isFeatureEnabled()
                    ? (new TerminalSignIn())->loginWithEmailCode($username, $request['challenge'], trim($code), $ip, $transport)
                    : null;
                if ($result === null) {
                    $this->writeCodeRejected($conn, $locale);
                    // The last failure is counted by the caller.
                    if ($try < 3) {
                        $this->recordFailedLogin($ip);
                    }
                }
            }
            [$state['idle_warning_timeout'], $state['idle_disconnect_timeout']] = $idle;

            return $result;
        } catch (\Throwable $e) {
            \BinktermPHP\Database::heal($e);
            $this->log('Code sign-in failed: ' . $e->getMessage());
            $this->writeLine($conn, $this->colorize(
                $this->t('ui.terminalserver.server.code_login.unavailable', 'Code sign-in is unavailable right now.', [], $locale),
                self::ANSI_RED
            ));
            return null;
        }
    }

    private function writeCodeRejected($conn, string $locale): void
    {
        $this->writeLine($conn, $this->colorize(
            $this->t('ui.terminalserver.server.code_login.rejected', 'That code was not accepted.', [], $locale),
            self::ANSI_RED
        ));
    }

    // ===== READ WITH IDLE TIMEOUT =====

    /**
     * Pre-authentication idle timeout, in seconds.
     *
     * {@see PREAUTH_IDLE_TIMEOUT_DEFAULT}, overridable via the
     * `TELNET_PREAUTH_IDLE_TIMEOUT` env var. Values below 15s are rejected as a
     * misconfiguration (they would cut off a human mid-login) and fall back to
     * the default.
     */
    public static function preAuthIdleTimeoutSeconds(): int
    {
        $seconds = (int) Config::env(
            'TELNET_PREAUTH_IDLE_TIMEOUT',
            (string) self::PREAUTH_IDLE_TIMEOUT_DEFAULT
        );

        return $seconds >= 15 ? $seconds : self::PREAUTH_IDLE_TIMEOUT_DEFAULT;
    }

    /**
     * Apply the short pre-auth idle window to the session state. Called only on
     * the interactive-login path (never for an SSH protocol-authenticated
     * session). Warning and disconnect deadlines are set equal so the pre-auth
     * phase disconnects in one clean step with the existing idle message.
     */
    private function applyPreAuthIdleDefaults(array &$state): void
    {
        $seconds = self::preAuthIdleTimeoutSeconds();
        $state['idle_warned']             = false;
        $state['idle_warning_timeout']    = $seconds;
        $state['idle_disconnect_timeout'] = $seconds;
    }

    /**
     * Restore the normal authenticated-session idle deadlines. Called once at
     * the start of post-login setup, before any idle-aware read; a server-side
     * session-init response may subsequently override these values.
     */
    private function applyAuthenticatedIdleDefaults(array &$state): void
    {
        $state['idle_warned']             = false;
        $state['idle_warning_timeout']    = self::AUTH_IDLE_WARNING_DEFAULT;
        $state['idle_disconnect_timeout'] = self::AUTH_IDLE_DISCONNECT_DEFAULT;
    }

    /**
     * Read a line from the socket with idle-timeout management.
     * Returns [string|null $line, bool $timedOut, bool $shouldDisconnect].
     */
    private function readTelnetLineWithTimeout($conn, array &$state): array
    {
        if ($this->authSessionRevoked()) {
            return $this->disconnectRevokedSession($conn, $state);
        }
        $elapsed    = time() - $state['last_activity'];
        $warnAt     = $state['idle_warning_timeout'];
        $disconnAt  = $state['idle_disconnect_timeout'];

        if ($elapsed >= $disconnAt) {
            $this->writeLine($conn, '');
            $this->writeLine($conn, $this->colorize($this->t('ui.terminalserver.server.idle.disconnect', 'Idle timeout - disconnecting...', [], $state['locale']), self::ANSI_YELLOW));
            $this->writeLine($conn, '');
            return [null, true, true];
        }
        if (!$state['idle_warned'] && $elapsed >= $warnAt) {
            $this->writeLine($conn, '');
            $this->writeLine($conn, $this->colorize($this->t('ui.terminalserver.server.idle.warning_line', 'Are you still there? (Press Enter to continue)', [], $state['locale']), self::ANSI_YELLOW . self::ANSI_BOLD));
            $this->writeLine($conn, '');
            $state['idle_warned'] = true;
            return ['', true, false];
        }

        $timeout = $state['idle_warned']
            ? min($disconnAt - $elapsed, 30)
            : min($warnAt - $elapsed, 30);

        $read = [$conn]; $write = $except = null;
        $hasData = @stream_select($read, $write, $except, (int)$timeout, 0);
        if ($hasData === false) { return [null, false, true]; }
        if ($hasData === 0)     { return ['', true, false]; }

        $line = $this->readTelnetLine($conn, $state);
        if ($line === self::LINE_CHATTER_ONLY) {
            // Only Telnet protocol chatter was available — not user input. Loop
            // back to the idle-deadline check without refreshing last_activity.
            return ['', true, false];
        }
        if ($line !== null) {
            $state['last_activity'] = time();
            $state['idle_warned']   = false;
        }
        return [$line, false, false];
    }

    /**
     * Read a single key with idle-timeout management.
     * Returns [string|null $key, bool $timedOut, bool $shouldDisconnect].
     */
    private function readTelnetKeyWithTimeout($conn, array &$state): array
    {
        if ($this->authSessionRevoked()) {
            return $this->disconnectRevokedSession($conn, $state);
        }
        $elapsed   = time() - $state['last_activity'];
        $warnAt    = $state['idle_warning_timeout'];
        $disconnAt = $state['idle_disconnect_timeout'];

        if ($elapsed >= $disconnAt) {
            $this->writeLine($conn, '');
            $this->writeLine($conn, $this->colorize($this->t('ui.terminalserver.server.idle.disconnect', 'Idle timeout - disconnecting...', [], $state['locale']), self::ANSI_YELLOW));
            $this->writeLine($conn, '');
            return [null, true, true];
        }
        if (!$state['idle_warned'] && $elapsed >= $warnAt) {
            $this->writeLine($conn, '');
            $this->writeLine($conn, $this->colorize($this->t('ui.terminalserver.server.idle.warning_key', 'Are you still there? (Press any key to continue)', [], $state['locale']), self::ANSI_YELLOW . self::ANSI_BOLD));
            $this->writeLine($conn, '');
            $state['idle_warned'] = true;
            return ['', true, false];
        }

        $timeout = $state['idle_warned']
            ? min($disconnAt - $elapsed, 30)
            : min($warnAt - $elapsed, 30);

        $read = [$conn]; $write = $except = null;
        $hasData = @stream_select($read, $write, $except, (int)$timeout, 0);
        if ($hasData === false) { return [null, false, true]; }
        if ($hasData === 0)     { return ['', true, false]; }

        $char = $this->readRawChar($conn, $state);
        if ($char === null) { return [null, false, true]; }
        // Protocol chatter folded away by readRawChar (negotiation, device
        // reports, bracketed-paste markers) — not a keypress; re-read.
        if ($char === "\x00") { return ['', true, false]; }

        $state['last_activity'] = time();
        $state['idle_warned']   = false;

        if ($char === self::KEY_UP)    { return ['UP',    false, false]; }
        if ($char === self::KEY_DOWN)  { return ['DOWN',  false, false]; }
        if ($char === self::KEY_LEFT)  { return ['LEFT',  false, false]; }
        if ($char === self::KEY_RIGHT) { return ['RIGHT', false, false]; }
        if ($char === self::KEY_HOME)   { return ['HOME',   false, false]; }
        if ($char === self::KEY_END || $char === self::KEY_END_ALT)       { return ['END',    false, false]; }
        if ($char === self::KEY_PGUP || $char === self::KEY_PGUP_ALT)     { return ['PGUP',   false, false]; }
        if ($char === self::KEY_PGDOWN || $char === self::KEY_PGDOWN_ALT) { return ['PGDOWN', false, false]; }
        if ($char === self::KEY_SHIFT_TAB) { return ['SHIFT_TAB', false, false]; }
        if ($char === self::KEY_DELETE)    { return ['DELETE',    false, false]; }

        $ord = ord($char[0]);
        if ($ord === 9)                          { return ['TAB',       false, false]; }
        if ($ord === 13) {
            $read = [$conn]; $write = $except = null;
            if (@stream_select($read, $write, $except, 0, 50000) > 0) {
                $next = $this->readRawChar($conn, $state);
                if ($next !== null && ord($next) !== 10 && ord($next) !== 0) {
                    $state['pushback'] = ($state['pushback'] ?? '') . $next;
                }
            }
            return ['ENTER', false, false];
        }
        if ($ord === 10)                         { return ['ENTER',     false, false]; }
        if ($ord === 8 || $ord === 127)          { return ['BACKSPACE', false, false]; }
        // A reassembled UTF-8 codepoint (readRawChar returns the whole sequence).
        // No line-terminator peek: multibyte input only occurs in text fields.
        if (strlen($char) > 1 && ($ord & 0xC0) === 0xC0) { return ['CHAR:' . $char, false, false]; }
        if ($ord >= 32 && $ord < 127) {
            // Menu hotkeys are often typed as "L<Enter>" or similar. Swallow an
            // immediately queued line terminator so prompt-driven submenu screens
            // do not see that leftover Enter as an empty response and auto-exit.
            $read = [$conn]; $write = $except = null;
            if (@stream_select($read, $write, $except, 0, 50000) > 0) {
                $next = $this->readRawChar($conn, $state);
                if ($next !== null) {
                    $nextOrd = ord($next[0]);
                    if ($nextOrd === 13) {
                        // Telnet clients commonly send CRLF or CRNUL for Enter.
                        // We already consumed the CR; discard one immediate trailing
                        // LF/NUL as part of the same terminator sequence.
                        $read = [$conn]; $write = $except = null;
                        if (@stream_select($read, $write, $except, 0, 50000) > 0) {
                            $trail = $this->readRawChar($conn, $state);
                            if ($trail !== null) {
                                $trailOrd = ord($trail[0]);
                                if ($trailOrd !== 10 && $trailOrd !== 0) {
                                    $state['pushback'] = ($state['pushback'] ?? '') . $trail;
                                }
                            }
                        }
                    } elseif ($nextOrd !== 10 && $nextOrd !== 0) {
                        $state['pushback'] = ($state['pushback'] ?? '') . $next;
                    }
                }
            }
            return ['CHAR:' . $char, false, false];
        }
        if ($ord === 11)                         { return ['CTRL_K',   false, false]; }

        return ['', false, false];
    }

    /**
     * Read a full line from the socket, processing TELNET protocol bytes in-band.
     */
    private function readTelnetLine($conn, array &$state): ?string
    {
        if (!is_resource($conn) || feof($conn)) { return null; }
        $meta = stream_get_meta_data($conn);
        if ($meta['timed_out']) { return null; }

        $line = '';
        while (true) {
            $char = $this->readRawChar($conn, $state);
            if ($char === null) {
                return null;
            }
            if ($char === "\x00") {
                // Telnet protocol chatter, not user input. If no line has begun
                // and nothing more is waiting, yield to the idle-aware caller
                // instead of blocking on the next byte — the idle deadline is
                // only re-checked between lines, so a client that streams
                // chatter but never presses Enter would otherwise sit past it.
                if ($line === '' && ($state['pushback'] ?? '') === '') {
                    $r = [$conn]; $w = $e = null;
                    if (@stream_select($r, $w, $e, 0, 0) < 1) {
                        return self::LINE_CHATTER_ONLY;
                    }
                }
                continue;
            }

            $byte = ord($char[0]);

            if ($byte === 10 || $byte === 13) {
                if ($byte === 13) { $state['skip_lf_once'] = true; }
                if (!empty($state['input_echo'])) { $this->safeWrite($conn, "\r\n"); }
                // A multi-line paste ends here; anything still queued behind the
                // terminator belongs to no prompt on this screen. Drop it so it
                // cannot execute against the next menu / prompt / password field.
                $this->drainPendingInput($conn, $state);
                return $line;
            }
            if ($byte === 3) {
                if (!empty($state['input_echo'])) { $this->safeWrite($conn, "^C\r\n"); }
                $this->drainPendingInput($conn, $state);
                return null;
            }
            if ($byte === 8 || $byte === 127) {
                if ($line !== '') {
                    $line = mb_substr($line, 0, max(0, mb_strlen($line, 'UTF-8') - 1), 'UTF-8');
                    if (!empty($state['input_echo'])) { $this->safeWrite($conn, "\x08 \x08"); }
                }
                continue;
            }
            if ($byte === 0) { continue; }

            // A reassembled UTF-8 codepoint: keep it (append + echo the whole
            // sequence). Other multi-byte tokens (ANSI key sequences) and ESC are
            // not text and are ignored in line mode.
            if (strlen($char) > 1) {
                if (($byte & 0xC0) === 0xC0) {
                    $line .= $char;
                    if (!empty($state['input_echo'])) { $this->safeWrite($conn, $char); }
                }
                continue;
            }
            if ($byte === 27 || $byte < 32) {
                continue;
            }

            $line .= chr($byte);
            if (!empty($state['input_echo'])) { $this->safeWrite($conn, chr($byte)); }
        }
    }

    // ===== EDITOR =====

    /**
     * Read multiline input: full-screen editor if terminal is tall enough, else line-by-line.
     */
    public function readMultiline($conn, array &$state, int $cols, string $initialText = '', array $editorContext = []): string
    {
        if (($state['rows'] ?? 0) >= 15) {
            return $this->fullScreenEditor($conn, $state, $initialText, $editorContext);
        }

        if ($initialText !== '') {
            $this->writeLine($conn, $this->t('ui.terminalserver.editor.starting_text', 'Starting with quoted text. Enter your reply below.', [], $state['locale']));
            $this->writeLine($conn, '');
            foreach (explode("\n", $initialText) as $l) { $this->writeLine($conn, $l); }
            $this->writeLine($conn, '');
        }

        $this->writeLine($conn, $this->t('ui.terminalserver.editor.instructions', 'Enter message text. End with a single "." line. Type "/abort" to cancel.', [], $state['locale']));
        $lines = $initialText !== '' ? explode("\n", $initialText) : [];

        while (true) {
            $this->safeWrite($conn, '> ');
            $line = $this->readLineWithIdleCheck($conn, $state);
            if ($line === null)            { break; }
            if (trim($line) === '/abort')  { return ''; }
            if (trim($line) === '.')       { break; }
            $lines[] = $line;
        }

        $text = implode("\n", $lines);
        return $text;
    }

    /**
     * Full-screen vi-style message editor.
     */
    private function fullScreenEditor($conn, array &$state, string $initialText = '', array $editorContext = []): string
    {
        $rows      = $state['rows'] ?? 24;
        $cols      = $state['cols'] ?? 80;
        if ($this->debug) { $this->log("Editor: {$cols}x{$rows}"); }

        $title     = $editorContext['title'] ?? $this->t('ui.terminalserver.editor.title', 'MESSAGE EDITOR - FULL SCREEN MODE', [], $state['locale']);
        $saveHandler = $editorContext['save_handler'] ?? null;
        $draftEnabled = is_callable($saveHandler);
        $shortcuts = $editorContext['shortcuts'] ?? $this->t(
            $draftEnabled ? 'ui.terminalserver.editor.shortcuts_with_draft' : 'ui.terminalserver.editor.shortcuts',
            $draftEnabled
                ? 'Ctrl+S=Save Draft  Ctrl+K=Help  Ctrl+Z=Send  Ctrl+C=Cancel'
                : 'Ctrl+K=Help  Ctrl+Z=Send  Ctrl+C=Cancel',
            [],
            $state['locale']
        );
        $saved     = $editorContext['saved'] ?? $this->t('ui.terminalserver.editor.saved', 'Message saved and ready to send.', [], $state['locale']);

        $lines     = $initialText !== '' ? explode("\n", $initialText) ?: [''] : [''];
        $cursorRow = 0;
        $cursorCol = 0;
        $viewTop   = 0;

        $chars         = $this->getLineDrawingChars();
        $ansi          = $this->ansiColorEnabled;
        $rst           = self::ANSI_RESET;
        $editorScheme  = TelnetUtils::getStyleProfile($state)['dialog'] ?? [];
        $bg            = (string)($editorScheme['bg'] ?? self::ANSI_BG_BLUE);
        $frame         = (string)($editorScheme['frame'] ?? ($bg . "\033[1;37m"));
        $body          = (string)($editorScheme['body'] ?? ($bg . "\033[37m"));
        $footerBody    = $body;
        $topBorder     = '';
        $midBorder     = '';
        $bottomBorder  = '';
        $footerText    = '';
        $defaultFooterText = '';
        $editorWidth   = 0;
        $maxRows       = 0;
        $cursorBaseCol = 3;
        $footerNoticeActive = false;

        $rebuildLayout = function () use (
            &$state,
            &$rows,
            &$cols,
            &$chars,
            &$topBorder,
            &$midBorder,
            &$bottomBorder,
            &$footerText,
            &$defaultFooterText,
            &$footerBody,
            &$editorWidth,
            &$maxRows,
            $title,
            $shortcuts,
            $body
        ): void {
            $rows       = $state['rows'] ?? 24;
            $cols       = $state['cols'] ?? 80;
            $chars      = $this->getLineDrawingChars();
            $innerWidth = max(18, $cols - 2);
            $editorWidth = max(10, $innerWidth - 2);
            $maxRows     = max(3, $rows - 4);

            $titleLine = ' ' . $title . ' ';
            $titleLen  = mb_strlen($titleLine);
            $totalHz   = max(0, $innerWidth - $titleLen);
            $topBorder = $this->encodeForTerminal(
                $chars['tl']
                . str_repeat($chars['h_bold'], (int)floor($totalHz / 2))
                . $titleLine
                . str_repeat($chars['h_bold'], (int)ceil($totalHz / 2))
                . $chars['tr']
            );
            $midBorder = $this->encodeForTerminal(
                $chars['l_tee'] . str_repeat($chars['h'], $innerWidth) . $chars['r_tee']
            );
            $bottomBorder = $this->encodeForTerminal(
                $chars['bl'] . str_repeat($chars['h'], $innerWidth) . $chars['br']
            );

            $footerPlain = mb_substr($shortcuts, 0, $editorWidth);
            $defaultFooterText = $this->encodeForTerminal($this->mbStrPad($footerPlain, $editorWidth, ' ', STR_PAD_BOTH));
            $footerText  = $defaultFooterText;
            $footerBody  = $body;
        };

        $rebuildLayout();
        [$lines, $cursorRow, $cursorCol] = $this->wrapEditorLines($lines, $cursorRow, $cursorCol, $editorWidth);

        $this->setEcho($conn, $state, false);
        $this->safeWrite($conn, "\033[?25h");

        // Keep the viewport in sync with the cursor. Returns nothing; mutates $viewTop.
        $recalcView = function () use (&$lines, &$viewTop, &$maxRows, &$cursorRow): void {
            $maxTop = max(0, count($lines) - $maxRows);
            if ($viewTop > $maxTop) {
                $viewTop = $maxTop;
            }
            if ($cursorRow < $viewTop) {
                $viewTop = $cursorRow;
            } elseif ($cursorRow >= $viewTop + $maxRows) {
                $viewTop = $cursorRow - $maxRows + 1;
            }
        };

        // Place the terminal cursor at the current edit position. Only append the
        // cursor-show escape when a preceding paint hid it.
        $positionCursor = function (bool $showCursor) use ($conn, &$cursorRow, &$cursorCol, &$viewTop, $cursorBaseCol): void {
            $displayRow = 2 + ($cursorRow - $viewTop);
            $displayCol = $cursorBaseCol + $cursorCol;
            $this->safeWrite($conn, "\033[{$displayRow};{$displayCol}H" . ($showCursor ? "\033[?25h" : ''));
        };

        // Repaint a single body row (index relative to $viewTop). Each row is fully
        // padded to $editorWidth and written with an absolute cursor move, so stale
        // characters are overwritten without a screen erase.
        $paintRow = function (int $viewIdx) use ($conn, &$lines, &$viewTop, &$editorWidth, &$chars, $ansi, $frame, $body, $rst): void {
            $vert = $this->encodeForTerminal($chars['v']);
            $line = $lines[$viewTop + $viewIdx] ?? '';
            $text = $this->encodeForTerminal($this->mbStrPad(mb_substr($line, 0, $editorWidth), $editorWidth));
            $row  = 2 + $viewIdx;
            if ($ansi) {
                $this->safeWrite(
                    $conn,
                    "\033[{$row};1H" . $frame . $vert . $body . ' ' . $text . ' ' . $frame . $vert . $rst
                );
            } else {
                $this->safeWrite($conn, "\033[{$row};1H" . $vert . ' ' . $text . ' ' . $vert);
            }
        };

        $paintBodyRows = function () use (&$maxRows, $paintRow): void {
            for ($idx = 0; $idx < $maxRows; $idx++) {
                $paintRow($idx);
            }
        };

        /*
         * Render modes:
         *   'full'   — clear screen, redraw borders + body + separator + footer.
         *              Used on entry, resize, return from help, footer-notice change,
         *              and for every non-ANSI session.
         *   'body'   — repaint the body region in place; borders and footer untouched.
         *              Used for structural edits (line split/join, delete-line) and scroll.
         *   'line'   — repaint only the cursor's row. Used when typing does not change
         *              the line count or scroll the view.
         *   'cursor' — emit only a cursor-position escape. Used for pure cursor movement.
         *
         * 'line' and 'cursor' upgrade themselves to 'body' if the edit turned out to
         * scroll the viewport. Only 'full' and 'body' toggle the cursor off/on.
         */
        $renderEditor = function (string $mode = 'full') use (
            $conn,
            &$lines,
            &$cursorRow,
            &$cursorCol,
            &$viewTop,
            &$editorWidth,
            &$maxRows,
            &$topBorder,
            &$midBorder,
            &$bottomBorder,
            &$footerText,
            &$footerBody,
            &$chars,
            $ansi,
            $frame,
            $body,
            $rst,
            $recalcView,
            $positionCursor,
            $paintRow,
            $paintBodyRows
        ): void {
            if (!$ansi) {
                $mode = 'full';
            }

            $prevViewTop = $viewTop;
            $recalcView();
            $viewScrolled = ($viewTop !== $prevViewTop);

            if ($mode === 'cursor' && !$viewScrolled) {
                $positionCursor(false);
                return;
            }

            if ($mode === 'line' && !$viewScrolled) {
                $paintRow($cursorRow - $viewTop);
                $positionCursor(false);
                return;
            }

            if ($mode === 'cursor' || $mode === 'line' || $mode === 'body') {
                // 'body', or a 'line'/'cursor' request that scrolled the viewport.
                $this->safeWrite($conn, "\033[?25l");
                $paintBodyRows();
                $positionCursor(true);
                return;
            }

            // 'full'
            $vert = $this->encodeForTerminal($chars['v']);
            $this->safeWrite($conn, "\033[2J\033[H\033[?25l");

            if ($ansi) {
                $this->safeWrite($conn, "\033[1;1H" . $frame . $topBorder . $rst);
            } else {
                $this->safeWrite($conn, "\033[1;1H" . $topBorder);
            }

            $paintBodyRows();

            $separatorRow = $maxRows + 2;
            $footerRow    = $maxRows + 3;
            $bottomRow    = $maxRows + 4;
            if ($ansi) {
                $this->safeWrite($conn, "\033[{$separatorRow};1H" . $frame . $midBorder . $rst);
                $this->safeWrite(
                    $conn,
                    "\033[{$footerRow};1H" . $frame . $vert . $footerBody . ' ' . $footerText . ' ' . $frame . $vert . $rst
                );
                $this->safeWrite($conn, "\033[{$bottomRow};1H" . $frame . $bottomBorder . $rst);
            } else {
                $this->safeWrite($conn, "\033[{$separatorRow};1H" . $midBorder);
                $this->safeWrite($conn, "\033[{$footerRow};1H" . $vert . ' ' . $footerText . ' ' . $vert);
                $this->safeWrite($conn, "\033[{$bottomRow};1H" . $bottomBorder);
            }

            $positionCursor(true);
        };

        $renderEditor();
        $lastRows = $rows;
        $lastCols = $cols;

        while (true) {
            $char = $this->readRawChar($conn, $state);
            if ($char === null) { $this->setEcho($conn, $state, true); return ''; }

            $newRows = $state['rows'] ?? $lastRows;
            $newCols = $state['cols'] ?? $lastCols;
            if ($newRows !== $lastRows || $newCols !== $lastCols) {
                $lastRows = $newRows;
                $lastCols = $newCols;
                $rebuildLayout();
                [$lines, $cursorRow, $cursorCol] = $this->wrapEditorLines($lines, $cursorRow, $cursorCol, $editorWidth);
                $renderEditor();
                if ($char === "\x00") {
                    continue;
                }
            } elseif ($char === "\x00") {
                continue;
            }

            if ($footerNoticeActive) {
                $footerNoticeActive = false;
                $footerBody = $body;
                $footerText = $defaultFooterText;
            }

            $ord = ord($char[0]);

            if ($ord === 26) { break; }  // Ctrl+Z — send
            if ($ord === 3)  { $this->setEcho($conn, $state, true); $this->writeLine($conn, ''); $this->writeLine($conn, $this->colorize($this->t('ui.terminalserver.editor.cancelled', 'Message cancelled.', [], $state['locale']), self::ANSI_RED)); return ''; }
            if ($ord === 19 && $draftEnabled) { // Ctrl+S — save draft
                $draftResult = $saveHandler(implode("\n", $lines));
                $noticeText = '';
                $noticeColor = self::ANSI_GREEN;
                if (is_array($draftResult) && !empty($draftResult['success'])) {
                    $noticeText = trim((string)($draftResult['message'] ?? ''));
                    if ($noticeText === '') {
                        $noticeText = $this->t('ui.terminalserver.editor.draft_saved', 'Draft saved.', [], $state['locale']);
                    }
                } else {
                    $noticeText = trim((string)($draftResult['error'] ?? ''));
                    if ($noticeText === '') {
                        $noticeText = $this->t('ui.terminalserver.editor.draft_save_failed', 'Failed to save draft.', [], $state['locale']);
                    }
                    $noticeColor = self::ANSI_RED;
                }
                $noticePlain = mb_substr($noticeText, 0, $editorWidth);
                $footerText = $this->encodeForTerminal($this->mbStrPad($noticePlain, $editorWidth, ' ', STR_PAD_BOTH));
                if ($ansi) {
                    $footerBody = $bg . ($noticeColor === self::ANSI_RED ? "\033[1;31m" : "\033[1;32m");
                }
                $footerNoticeActive = true;
                $renderEditor();
                continue;
            }
            if ($ord === 25) { // Ctrl+Y — delete line
                if (count($lines) > 1) { array_splice($lines, $cursorRow, 1); if ($cursorRow >= count($lines)) { $cursorRow = count($lines) - 1; } $cursorCol = min($cursorCol, strlen($lines[$cursorRow])); }
                else { $lines[0] = ''; $cursorCol = 0; }
                $renderEditor('body');
                continue;
            }
            if ($ord === 11) { $this->showEditorHelp($conn, $state, $editorContext); $renderEditor(); continue; }  // Ctrl+K
            if ($ord === 1)  { $cursorCol = 0; $renderEditor('cursor'); continue; }  // Ctrl+A
            if ($ord === 5)  { $cursorCol = strlen($lines[$cursorRow]); $renderEditor('cursor'); continue; }  // Ctrl+E

            if ($char === self::KEY_UP)    { if ($cursorRow > 0)                    { $cursorRow--; $cursorCol = min($cursorCol, strlen($lines[$cursorRow])); } $renderEditor('cursor'); continue; }
            if ($char === self::KEY_DOWN)  { if ($cursorRow < count($lines) - 1)    { $cursorRow++; $cursorCol = min($cursorCol, strlen($lines[$cursorRow])); } $renderEditor('cursor'); continue; }
            if ($char === self::KEY_LEFT)  { if ($cursorCol > 0) { $cursorCol--; } elseif ($cursorRow > 0) { $cursorRow--; $cursorCol = strlen($lines[$cursorRow]); } $renderEditor('cursor'); continue; }
            if ($char === self::KEY_RIGHT) { if ($cursorCol < strlen($lines[$cursorRow])) { $cursorCol++; } elseif ($cursorRow < count($lines) - 1) { $cursorRow++; $cursorCol = 0; } $renderEditor('cursor'); continue; }
            if ($char === self::KEY_HOME)  { $cursorCol = 0; $renderEditor('cursor'); continue; }
            if ($char === self::KEY_END)   { $cursorCol = strlen($lines[$cursorRow]); $renderEditor('cursor'); continue; }

            if ($ord === 13 || $ord === 10) {
                if ($ord === 13) {
                    $next = $this->readRawChar($conn, $state);
                    if ($next !== null && ord($next[0]) !== 10) { $state['pushback'] = ($state['pushback'] ?? '') . $next; }
                }
                $before = substr($lines[$cursorRow], 0, $cursorCol);
                $after  = substr($lines[$cursorRow], $cursorCol);
                $lines[$cursorRow] = $before;
                array_splice($lines, $cursorRow + 1, 0, [$after]);
                $cursorRow++; $cursorCol = 0;
                $renderEditor('body');
                continue;
            }

            if ($ord === 8 || $ord === 127) {
                $preLineCount = count($lines);
                if ($cursorCol > 0) {
                    $lines[$cursorRow] = substr($lines[$cursorRow], 0, $cursorCol - 1) . substr($lines[$cursorRow], $cursorCol);
                    $cursorCol--;
                } elseif ($cursorRow > 0) {
                    $prev = $lines[$cursorRow - 1];
                    $cursorCol = strlen($prev);
                    $lines[$cursorRow - 1] = $prev . $lines[$cursorRow];
                    array_splice($lines, $cursorRow, 1);
                    $cursorRow--;
                }
                [$lines, $cursorRow, $cursorCol] = $this->wrapEditorLines($lines, $cursorRow, $cursorCol, $editorWidth);
                $renderEditor(count($lines) === $preLineCount ? 'line' : 'body');
                continue;
            }
            if ($char === self::KEY_DELETE) {
                $preLineCount = count($lines);
                if ($cursorCol < strlen($lines[$cursorRow])) {
                    $lines[$cursorRow] = substr($lines[$cursorRow], 0, $cursorCol) . substr($lines[$cursorRow], $cursorCol + 1);
                } elseif ($cursorRow < count($lines) - 1) {
                    $lines[$cursorRow] .= $lines[$cursorRow + 1];
                    array_splice($lines, $cursorRow + 1, 1);
                }
                [$lines, $cursorRow, $cursorCol] = $this->wrapEditorLines($lines, $cursorRow, $cursorCol, $editorWidth);
                $renderEditor(count($lines) === $preLineCount ? 'line' : 'body');
                continue;
            }
            if ($ord >= 32 && $ord < 127) {
                $preLineCount = count($lines);
                $lines[$cursorRow] = substr($lines[$cursorRow], 0, $cursorCol) . $char . substr($lines[$cursorRow], $cursorCol);
                $cursorCol++;
                [$lines, $cursorRow, $cursorCol] = $this->wrapEditorLines($lines, $cursorRow, $cursorCol, $editorWidth);
                $renderEditor(count($lines) === $preLineCount ? 'line' : 'body');
            }
        }

        $this->setEcho($conn, $state, true);
        $this->safeWrite($conn, "\033[" . ($maxRows + 5) . ";1H");
        $this->writeLine($conn, '');
        $this->writeLine($conn, $this->colorize($saved, self::ANSI_GREEN));
        $this->writeLine($conn, '');

        while (count($lines) > 0 && trim($lines[count($lines) - 1]) === '') { array_pop($lines); }
        return implode("\n", $lines);
    }

    /**
     * Hard-wrap editor buffer lines to the current terminal width.
     *
     * @param string[] $lines
     * @return array{0: string[], 1: int, 2: int}
     */
    private function wrapEditorLines(array $lines, int $cursorRow, int $cursorCol, int $width): array
    {
        $width = max(10, $width);

        for ($row = 0; $row < count($lines); $row++) {
            while (strlen($lines[$row]) > $width) {
                $breakAt = $this->findEditorWrapColumn($lines[$row], $width);
                $removeSpace = ($breakAt < strlen($lines[$row]) && $lines[$row][$breakAt] === ' ');
                $left = substr($lines[$row], 0, $breakAt);
                $right = substr($lines[$row], $breakAt + ($removeSpace ? 1 : 0));

                $lines[$row] = rtrim($left, ' ');
                array_splice($lines, $row + 1, 0, [$right]);

                if ($cursorRow > $row) {
                    $cursorRow++;
                } elseif ($cursorRow === $row && $cursorCol > $breakAt) {
                    $cursorRow++;
                    $cursorCol -= $breakAt + ($removeSpace ? 1 : 0);
                }
            }
        }

        $cursorRow = min(max(0, $cursorRow), count($lines) - 1);
        $cursorCol = min(max(0, $cursorCol), strlen($lines[$cursorRow]));

        return [$lines, $cursorRow, $cursorCol];
    }

    /**
     * Choose a wrap point at or before width, preferring word boundaries.
     */
    private function findEditorWrapColumn(string $line, int $width): int
    {
        $candidate = substr($line, 0, $width + 1);
        $spaceAt = strrpos($candidate, ' ');

        if ($spaceAt !== false && $spaceAt > 0) {
            return $spaceAt;
        }

        return $width;
    }

    /**
     * Display editor help overlay and wait for a keypress.
     */
    private function showEditorHelp($conn, array &$state, array $editorContext = []): void
    {
        $helpTitle = $editorContext['help_title'] ?? $this->t('ui.terminalserver.editor.help.title', 'MESSAGE EDITOR HELP', [], $state['locale']);
        $helpSave = $editorContext['help_save'] ?? $this->t('ui.terminalserver.editor.help.save', 'Ctrl+Z = Save message and send', [], $state['locale']);
        $helpCancel = $editorContext['help_cancel'] ?? $this->t('ui.terminalserver.editor.help.cancel', 'Ctrl+C = Cancel and discard message', [], $state['locale']);
        $helpDraft = $editorContext['help_draft'] ?? $this->t('ui.terminalserver.editor.help.save_draft', 'Ctrl+S = Save draft and keep editing', [], $state['locale']);
        $draftEnabled = is_callable($editorContext['save_handler'] ?? null);
        $helpLines = [
            $this->t('ui.terminalserver.editor.help.navigate', 'Arrow Keys = Navigate cursor', [], $state['locale']),
            $this->t('ui.terminalserver.editor.help.edit', 'Backspace/Delete = Edit text', [], $state['locale']),
            $this->t('ui.terminalserver.editor.help.help', 'Ctrl+K = Help', [], $state['locale']),
            $this->t('ui.terminalserver.editor.help.start_of_line', 'Ctrl+A = Start of line', [], $state['locale']),
            $this->t('ui.terminalserver.editor.help.end_of_line', 'Ctrl+E = End of line', [], $state['locale']),
            $this->t('ui.terminalserver.editor.help.delete_line', 'Ctrl+Y = Delete entire line', [], $state['locale']),
            ...($draftEnabled ? [$helpDraft] : []),
            $helpSave,
            $helpCancel,
            '',
            $this->t('ui.terminalserver.server.press_any_key', 'Press any key to return...', [], $state['locale']),
        ];

        $helpScheme = TelnetUtils::getStyleProfile($state)['help_overlay'] ?? [];
        $ansi = $this->ansiColorEnabled;
        $rst  = self::ANSI_RESET;
        $bg   = (string)($helpScheme['bg'] ?? self::ANSI_BG_BLUE);
        $frame = (string)($helpScheme['frame'] ?? ($bg . "\033[1;37m"));
        $body  = (string)($helpScheme['body'] ?? ($bg . "\033[37m"));
        $chars = $this->getLineDrawingChars();
        $topBorder = '';
        $bottomBorder = '';
        $startRow = 1;
        $startCol = 1;
        $innerWidth = 0;

        $rebuildLayout = function () use (
            &$state,
            &$chars,
            &$topBorder,
            &$bottomBorder,
            &$startRow,
            &$startCol,
            &$innerWidth,
            $helpTitle,
            $helpLines
        ): void {
            $rows = $state['rows'] ?? 24;
            $cols = $state['cols'] ?? 80;
            $chars = $this->getLineDrawingChars();

            $longest = mb_strlen($helpTitle) + 4;
            foreach ($helpLines as $line) {
                $longest = max($longest, mb_strlen($line) + 2);
            }

            $innerWidth = max(24, min($longest, $cols - 6));
            $boxWidth   = $innerWidth + 2;
            $boxHeight  = count($helpLines) + 2;
            $startRow   = max(1, (int)round(($rows - $boxHeight) / 2));
            $startCol   = max(1, (int)round(($cols - $boxWidth) / 2));

            $titleLine   = ' ' . $helpTitle . ' ';
            $titleLen    = mb_strlen($titleLine);
            $totalHz     = max(0, $innerWidth - $titleLen);
            $topBorder   = $this->encodeForTerminal(
                $chars['tl']
                . str_repeat($chars['h_bold'], (int)floor($totalHz / 2))
                . $titleLine
                . str_repeat($chars['h_bold'], (int)ceil($totalHz / 2))
                . $chars['tr']
            );
            $bottomBorder = $this->encodeForTerminal(
                $chars['bl'] . str_repeat($chars['h'], $innerWidth) . $chars['br']
            );
        };

        $render = function () use (
            $conn,
            &$state,
            &$chars,
            &$topBorder,
            &$bottomBorder,
            &$startRow,
            &$startCol,
            &$innerWidth,
            $helpLines,
            $ansi,
            $frame,
            $body,
            $rst
        ): void {
            $vert = $this->encodeForTerminal($chars['v']);
            $this->safeWrite($conn, "\033[2J\033[H\033[?25l");
            if ($ansi) {
                $this->safeWrite($conn, "\033[{$startRow};{$startCol}H" . $frame . $topBorder . $rst);
            } else {
                $this->safeWrite($conn, "\033[{$startRow};{$startCol}H" . $topBorder);
            }

            foreach ($helpLines as $idx => $line) {
                $row    = $startRow + 1 + $idx;
                $padded = $this->encodeForTerminal($this->mbStrPad(mb_substr($line, 0, $innerWidth - 2), $innerWidth - 2));
                if ($ansi) {
                    $this->safeWrite(
                        $conn,
                        "\033[{$row};{$startCol}H" . $frame . $vert . $body . ' ' . $padded . ' ' . $frame . $vert . $rst
                    );
                } else {
                    $this->safeWrite($conn, "\033[{$row};{$startCol}H" . $vert . ' ' . $padded . ' ' . $vert);
                }
            }

            $bottomRow = $startRow + count($helpLines) + 1;
            if ($ansi) {
                $this->safeWrite($conn, "\033[{$bottomRow};{$startCol}H" . $frame . $bottomBorder . $rst);
            } else {
                $this->safeWrite($conn, "\033[{$bottomRow};{$startCol}H" . $bottomBorder);
            }
            $this->safeWrite($conn, "\033[?25h");
        };

        $rebuildLayout();
        $render();
        $lastRows = $state['rows'] ?? 24;
        $lastCols = $state['cols'] ?? 80;

        while (true) {
            $key = $this->readKeyWithIdleCheck($conn, $state);
            $newRows = $state['rows'] ?? $lastRows;
            $newCols = $state['cols'] ?? $lastCols;
            if ($newRows !== $lastRows || $newCols !== $lastCols) {
                $lastRows = $newRows;
                $lastCols = $newCols;
                $rebuildLayout();
                $render();
                continue;
            }
            if ($key === null || $key === 'ENTER' || $key === 'CHAR:q' || $key === 'CHAR:Q' || chr(11) === ($key[0] ?? '')) {
                break;
            }
            break;
        }
        $this->safeWrite($conn, "\033[?25h");
    }

    // ===== RAW CHARACTER READ =====

    /**
     * Read one character from the socket, handling TELNET IAC and ANSI escape sequences.
     * Returns null on disconnect.
     */
    /**
     * Discard input that is queued *right now* — pushback plus whatever is
     * already sitting in the socket buffer — without blocking.
     *
     * Called at the submit / cancel boundary of a line reader: a multi-line
     * paste (or a "hotkey<Enter>" burst) leaves trailing bytes that belong to no
     * field on the current screen, and if left queued they run as keystrokes
     * against the next menu, prompt or — worst — a password field. This is the
     * correct place to drop them: the caller has just accepted one line of input
     * and nothing else on this screen is waiting to read.
     *
     * It never blocks and never waits for new bytes, so genuine typed-ahead
     * input that arrives *after* this call is unaffected.
     */
    /**
     * True when another input byte is available *right now* (pushback or the
     * socket buffer), without blocking. A line-input widget uses this to
     * coalesce a paste burst: process every queued key first, redraw once,
     * instead of once per character (a per-char full-box redraw storm makes a
     * paste look like it vanished on some clients).
     */
    public function hasBufferedInput($conn, array &$state): bool
    {
        if (($state['pushback'] ?? '') !== '') {
            return true;
        }
        if (!is_resource($conn) || feof($conn)) {
            return false;
        }
        $r = [$conn]; $w = $ex = null;

        return @stream_select($r, $w, $ex, 0, 0) > 0;
    }

    public function drainPendingInput($conn, array &$state): void
    {
        $state['skip_lf_once'] = false;

        if (!is_resource($conn) || feof($conn)) {
            $state['pushback'] = '';
            return;
        }
        // Drain through readRawChar so IAC / NAWS / CHARSET negotiation that is
        // interleaved with the pasted bytes is still processed (readRawChar
        // returns "\x00" for that) — only real input tokens are discarded.
        // Bounded so a hostile flood cannot spin here forever.
        for ($i = 0; $i < 8192; $i++) {
            if (($state['pushback'] ?? '') === '') {
                $r = [$conn]; $w = $ex = null;
                if (@stream_select($r, $w, $ex, 0, 0) < 1) {
                    return;
                }
            }
            $c = $this->readRawChar($conn, $state);
            if ($c === null) {
                return;
            }
        }
    }

    public function readRawChar($conn, array &$state): ?string
    {
        if (!is_resource($conn) || feof($conn)) { return null; }

        $char = $this->nextByte($conn, $state);
        if ($char === null) { return null; }

        $byte = ord($char);

        // Consume the LF or NUL that follows a CR in non-binary telnet mode.
        if (!empty($state['skip_lf_once'])) {
            $state['skip_lf_once'] = false;
            if ($byte === 10 || $byte === 0) {
                return $this->readRawChar($conn, $state);
            }
        }

        // Handle TELNET IAC sequences
        if (!$this->isSsh && empty($state['is_rlogin']) && $byte === self::IAC) {
            $cmd = $this->nextByte($conn, $state);
            if ($cmd === null) { return null; }
            $cmdByte = ord($cmd);
            if ($cmdByte === self::IAC) { return chr(self::IAC); }
            if (in_array($cmdByte, [self::TELNET_DO, self::DONT, self::WILL, self::WONT], true)) {
                $opt = $this->nextByte($conn, $state); // consume option byte
                if ($opt !== null && $cmdByte === self::WILL && ord($opt) === self::OPT_TTYPE) {
                    $this->requestTerminalType($conn);
                }
                // Mirror the SB branch: if nothing else is waiting, return the
                // protocol-chatter marker rather than blocking on the next byte.
                if (($state['pushback'] ?? '') === '') {
                    $rr = [$conn]; $rw = $rex = null;
                    if (@stream_select($rr, $rw, $rex, 0, 0) < 1) {
                        return "\x00";
                    }
                }
                return $this->readRawChar($conn, $state); // skip negotiation; return next real char
            }
            if ($cmdByte === self::SB) {
                $optByte = $this->nextByte($conn, $state);
                $sbOpt = $optByte === null ? null : ord($optByte);
                $sbData = '';
                // Consume subnegotiation until IAC SE
                while (true) {
                    $b = $this->nextByte($conn, $state);
                    if ($b === null) { break; }
                    if (ord($b) === self::IAC) {
                        $next = $this->nextByte($conn, $state);
                        if ($next !== null && ord($next) === self::SE) { break; }
                        if ($next !== null && ord($next) === self::IAC) {
                            $sbData .= chr(self::IAC);
                            continue;
                        }
                        continue;
                    }
                    $sbData .= $b;
                }
                if ($sbOpt === self::OPT_NAWS && strlen($sbData) >= 4) {
                    $w = (ord($sbData[0]) << 8) + ord($sbData[1]);
                    $h = (ord($sbData[2]) << 8) + ord($sbData[3]);
                    if ($w > 0) { $state['cols'] = $w; }
                    if ($h > 0) { $state['rows'] = $h; }
                    if ($this->debug) { $this->log("NAWS (rawchar): {$w}x{$h}"); }
                }
                if ($sbOpt === self::OPT_TTYPE && strlen($sbData) >= 2 && ord($sbData[0]) === 0) {
                    $ttype = trim(substr($sbData, 1));
                    $this->recordTerminalType($conn, $state, $ttype);
                }
                // If no more data is waiting right now, return immediately rather than
                // blocking on the next fread. Key-wait loops that check for state changes
                // (cols/rows) will detect the update on the next iteration without needing
                // the user to press a key. Already-buffered pushback bytes count as
                // "waiting" too, since they don't require a socket read to consume.
                if (($state['pushback'] ?? '') === '') {
                    $rr = [$conn]; $rw = $rex = null;
                    if (@stream_select($rr, $rw, $rex, 0, 0) < 1) {
                        return "\x00";
                    }
                }
                return $this->readRawChar($conn, $state); // more data available — read next char
            }
            // Unknown IAC command — skip and read next real char
            return $this->readRawChar($conn, $state);
        }

        // ANSI escape sequences (arrow keys, etc.)
        if ($byte === 27) {
            // Use a non-blocking peek (50 ms) before each follow-up read so that a
            // standalone ESC keypress (0x1B with no following bytes) does not block the
            // session indefinitely on a blocking socket. Bytes already sitting in the
            // pushback buffer (e.g. leftover terminal-response bytes from capability
            // probing) are consumed immediately without waiting.
            $next1 = $this->nextByte($conn, $state, 50000);
            if ($next1 === null) { return chr(27); }
            if ($next1 === '[') {
                $next2 = $this->nextByte($conn, $state, 50000);
                if ($next2 === null) { return chr(27); }
                // '<' handles SGR mouse reports (ESC[<b;x;yM / ...m), mode 1006 — the
                // default extended mouse-tracking format. Without it here, a mouse
                // report falls through to the generic ESC[<char> return below, which
                // only consumes 3 bytes and leaves the rest of the report queued on
                // the socket to desync whatever the next read interprets as a keypress.
                if ($next2 === '?' || $next2 === '>' || $next2 === '=' || $next2 === '<') {
                    $seq = $next2;
                    while (true) {
                        $next = $this->nextByte($conn, $state, 50000);
                        if ($next === null) {
                            return "\x00";
                        }

                        $seq .= $next;
                        if (preg_match('/^[0-9;?<>=]*[A-Za-z~]$/', $seq)) {
                            // Terminal-generated CSI responses such as DA/CPR
                            // are protocol chatter, not user input.
                            return "\x00";
                        }
                    }
                }
                if (ctype_digit($next2)) {
                    $seq = $next2;
                    while (true) {
                        $next = $this->nextByte($conn, $state, 50000);
                        if ($next === null) {
                            return chr(27) . '[' . $next2;
                        }

                        if ($next === '~') {
                            // Bracketed-paste markers (DECSET 2004): many clients
                            // emit ESC[200~ / ESC[201~ around a paste even when
                            // the server has not enabled the mode. Treat them as
                            // protocol chatter; the pasted text flows through.
                            if ($seq === '200' || $seq === '201') {
                                return "\x00";
                            }
                            return chr(27) . '[' . $seq . '~';
                        }

                        $seq .= $next;
                        if (preg_match('/^[0-9;]*([A-Za-z])$/', $seq, $m)) {
                            // Parametrised / modified cursor and navigation keys
                            // (e.g. ESC[1D for Left, ESC[1;5D for Ctrl-Left)
                            // behave as the bare ESC[D arrow; normalise them so
                            // the key readers decode them. Anything else ending
                            // in a letter (CPR ESC[..R, DSR, DA, SGR ...) is a
                            // terminal-generated report, not a keypress.
                            if (in_array($m[1], ['A', 'B', 'C', 'D', 'H', 'F'], true)) {
                                return chr(27) . '[' . $m[1];
                            }
                            return "\x00";
                        }

                        if (!preg_match('/^[0-9;]+$/', $seq)) {
                            return "\x00";
                        }
                    }
                }
                return chr(27) . '[' . $next2;
            }
            if ($next1 === 'O') {
                // SS3 - application cursor-key mode (DECCKM). A terminal in that
                // mode sends ESC O A/B/C/D for the arrows and ESC O H/F for
                // Home/End; normalise to the bare CSI form the key readers know.
                $next2 = $this->nextByte($conn, $state, 50000);
                if ($next2 !== null && in_array($next2, ['A', 'B', 'C', 'D', 'H', 'F'], true)) {
                    return chr(27) . '[' . $next2;
                }
                // Not an SS3 cursor key: hand the bytes back in order and report
                // the bare ESC (same as the generic fall-through below).
                $state['pushback'] = 'O' . ($next2 ?? '') . ($state['pushback'] ?? '');
                return chr(27);
            }
            // Preserve ordering: put the unconsumed byte back at the front of
            // pushback, since it may itself have come from pushback ahead of
            // other still-buffered bytes.
            $state['pushback'] = $next1 . ($state['pushback'] ?? '');
            return chr(27);
        }

        // UTF-8 multi-byte lead byte (0xC2-0xF4). Reassemble the whole codepoint
        // so callers see one character, not raw continuation bytes. Only the
        // input readers benefit — IAC (0xFF) and ESC (0x1B) are handled above and
        // are never valid lead bytes, and arrow/key sequences are pure ASCII, so
        // this cannot disturb them. On a truncated / invalid sequence the bytes
        // read are pushed back and the lead byte is returned alone.
        if ($byte >= 0xC2 && $byte <= 0xF4) {
            $need = $byte >= 0xF0 ? 3 : ($byte >= 0xE0 ? 2 : 1);
            $seq  = $char;
            for ($i = 0; $i < $need; $i++) {
                $cont = $this->nextByte($conn, $state, 50000);
                if ($cont === null || (ord($cont) & 0xC0) !== 0x80) {
                    if ($cont !== null) {
                        $state['pushback'] = $cont . ($state['pushback'] ?? '');
                    }
                    if (strlen($seq) > 1) {
                        $state['pushback'] = substr($seq, 1) . ($state['pushback'] ?? '');
                    }
                    return $char;
                }
                $seq .= $cont;
            }

            return $seq;
        }

        return chr($byte);
    }

    /**
     * Read the next raw byte, preferring any already-buffered pushback bytes
     * over the socket. This lets ESC/IAC sequence parsing in readRawChar()
     * apply uniformly regardless of whether a byte was pushed back earlier
     * (e.g. leftover terminal-response bytes from capability probing) or is
     * fresh off the wire — otherwise pushback bytes bypass CSI recognition
     * entirely and leak into the input stream as literal characters.
     *
     * @param int|null $waitUsec Microseconds to wait for a fresh socket byte
     *                           (used for escape-sequence continuation bytes);
     *                           null blocks on fread() for the first byte of a read.
     */
    private function nextByte($conn, array &$state, ?int $waitUsec = null): ?string
    {
        if (($state['pushback'] ?? '') !== '') {
            $char = $state['pushback'][0];
            $state['pushback'] = substr($state['pushback'], 1);
            return $char;
        }
        if (!is_resource($conn) || feof($conn)) { return null; }
        if ($waitUsec !== null) {
            $r = [$conn]; $w = $ex = null;
            if (@stream_select($r, $w, $ex, 0, $waitUsec) < 1) {
                return null;
            }
        }
        $char = fread($conn, 1);
        if ($char === false || $char === '') { return null; }
        return $char;
    }

    // ===== TERMINAL TITLE =====

    /**
     * Set the terminal window title via ANSI OSC escape.
     */
    private function setTerminalTitle($conn, string $title): void
    {
        $this->safeWrite($conn, "\033]0;{$title}\007");
    }

    // ===== API =====

    /**
     * Make an HTTP API request with exponential-backoff retry.
     *
     * @return array ['status'=>int, 'data'=>array|null, 'cookie'=>string|null, 'error'=>string|null]
     */
    public function apiRequest(string $method, string $path, ?array $payload, ?string $session, int $maxRetries = 3): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('PHP curl extension is required.');
        }

        $url     = $this->apiBase . $path;
        $attempt = 0;

        while ($attempt <= $maxRetries) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST  => $method,
                CURLOPT_TIMEOUT        => 10,
                CURLOPT_HEADER         => false,
            ]);

            $headers = ['Accept: application/json'];
            if ($payload !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
                $headers[] = 'Content-Type: application/json';
            }

            // The daemon proxies every user's API traffic through the server, so
            // tell the web side the real end-user address (authenticated with the
            // shared terminal secret) on every request. This keeps the session's
            // recorded IP — and registration screening — pointed at the user, not
            // the server. See Auth::resolveClientIp().
            $terminalSecret = Config::terminalRegistrationSecret();
            if ($terminalSecret !== ''
                && $this->peerIp !== null
                && filter_var($this->peerIp, FILTER_VALIDATE_IP) !== false) {
                $headers[] = 'X-Binkterm-Client-IP: ' . $this->peerIp;
                $headers[] = 'X-Binkterm-Client-Token: ' . $terminalSecret;
            }

            if ($path === '/api/register') {
                $terminalSource = $this->isSsh ? 'ssh' : 'telnet';
                $headers[] = 'X-Binkterm-Registration-Source: ' . $terminalSource;
                if ($terminalSecret !== '') {
                    $headers[] = 'X-Binkterm-Registration-Token: ' . $terminalSecret;
                }
            }
            if ($session) {
                curl_setopt($ch, CURLOPT_COOKIE, 'binktermphp_session=' . $session);
            }

            $cookie = null;
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, function($curl, $header) use (&$cookie) {
                $prefix = 'Set-Cookie: binktermphp_session=';
                if (stripos($header, $prefix) === 0) {
                    $cookie = strtok(trim(substr($header, strlen($prefix))), ';');
                }
                return strlen($header);
            });
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            if ($this->insecure) {
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
            }

            $response  = curl_exec($ch);
            $status    = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            $curlErrno = curl_errno($ch);
            curl_close($ch);

            $data = (is_string($response) && $response !== '') ? json_decode($response, true) : null;

            $shouldRetry = ($curlErrno !== 0 || $status >= 500 || $status === 0);
            if (!$shouldRetry || $attempt >= $maxRetries) {
                return ['status' => $status, 'data' => $data, 'cookie' => $cookie, 'error' => $curlError ?: null, 'errno' => $curlErrno ?: null, 'url' => $url, 'attempts' => $attempt + 1];
            }

            usleep((int)(0.5 * pow(2, $attempt) * 1000000));
            $attempt++;
        }

        return ['status' => 0, 'data' => null, 'cookie' => null, 'error' => 'Max retries exceeded', 'errno' => 0, 'url' => $url, 'attempts' => $maxRetries + 1];
    }

    // ===== LOGGING =====

    /**
     * Log a session-level message.
     */
    private function log(string $message): void
    {
        $this->logger?->info($message);
    }

    /**
     * Public wrapper for INFO-level session logging from handler classes.
     */
    public function logInfo(string $message): void
    {
        $this->log($message);
    }

    /**
     * Log a user action from a handler class.
     *
     * Handlers receive a BbsSession reference and call this to emit
     * INFO-level action entries to the session log file.
     *
     * @param string $username The authenticated username
     * @param string $action   A short action description, e.g. "Echomail: read area FIDONET.NODE"
     */
    public function logAction(string $username, string $action): void
    {
        $this->logger?->info("Action [{$username}]: {$action}");
    }

    /**
     * Store and log the detected TELNET terminal type.
     * Logs once per distinct value per session.
     */
    private function recordTerminalType($conn, array &$state, string $ttype): void
    {
        $normalized = strtoupper(trim($ttype));
        if ($normalized === '') {
            return;
        }
        if (($state['terminal_type'] ?? '') === $normalized) {
            return;
        }
        $state['terminal_type'] = $normalized;
        $this->asciiTextMode = $this->shouldUseAsciiFallback($state);
        // Keep terminalCharset in sync: if it was set to 'utf8' (e.g. by saved
        // settings from a previous session) but TTYPE now reveals the terminal
        // can't handle UTF-8, downgrade to ascii. cp437 is only set via the
        // interactive detection wizard, never inferred from TTYPE alone.
        if ($this->terminalCharset === 'utf8' && $this->asciiTextMode) {
            $this->terminalCharset = 'ascii';
        }
        $this->applyTerminalQuirks($conn, $normalized);
        $this->log("TTYPE detected: {$normalized}");
    }

    /**
     * Apply one-time terminal-specific compatibility tweaks.
     *
     * SyncTERM commonly reserves a local bottom status line, which leaves the
     * BBS rendering against fewer visible rows than the negotiated size would
     * suggest. Ask SyncTERM to disable that local status line so the bottom row
     * becomes part of the main display area again.
     *
     * @param resource $conn
     */
    private function applyTerminalQuirks($conn, string $terminalType): void
    {
        if ($this->syncTermStatusLineDisabled) {
            return;
        }

        if (str_contains($terminalType, 'SYNCTERM')) {
            // VT320 DECSSDT: CSI 0 $ ~ = no status line. SyncTERM will return
            // the bottom row to the main display area instead of reserving it
            // for its own local indicator bar.
            $this->safeWrite($conn, "\033[0\$~");
            $this->syncTermStatusLineDisabled = true;
            if ($this->debug) {
                $this->log('Applied SyncTERM compatibility: disabled local status line');
            }
        }
    }

    /**
     * Log terminal capability summary once per session.
     */
    private function logTerminalInfoOnce(array &$state): void
    {
        if (!empty($state['terminal_info_logged'])) {
            return;
        }
        $state['terminal_info_logged'] = true;

        $sixel = $this->sixelSupported ? 'yes' : 'no';
        $ttype = strtoupper((string)($state['terminal_type'] ?? ''));
        if ($ttype !== '') {
            $ascii = $this->shouldUseAsciiFallback($state) ? 'yes' : 'no';
            $this->asciiTextMode = ($ascii === 'yes');
            $this->log("Client terminal profile: TTYPE={$ttype}, ascii_fallback={$ascii}, sixel={$sixel}");
            return;
        }

        if ($this->isSsh) {
            $this->asciiTextMode = false;
            $this->log("Client terminal profile: SSH session, assumed utf8-capable, sixel={$sixel}");
            return;
        }

        $this->asciiTextMode = true;
        $this->log("Client terminal profile: TTYPE not received, ascii_fallback=yes, sixel={$sixel}");
    }

    /**
     * Log a session duration event (logout / disconnect / idle timeout).
     */
    private function logDuration(string $event, string $username, int $loginTime): void
    {
        $duration = time() - $loginTime;
        $this->log("{$event}: {$username} (session duration: " . floor($duration / 60) . "m " . ($duration % 60) . "s)");
    }

    /**
     * Explicitly invalidate the authenticated session.
     */
    private function logoutSession(string $sessionId): void
    {
        if ($sessionId === '') {
            return;
        }

        try {
            $this->apiRequest('POST', '/api/auth/logout', null, $sessionId);
        } catch (\Throwable $e) {
            $this->log('Logout failed for terminal session: ' . $e->getMessage());
        }
    }
}

