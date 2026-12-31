<?php

use BinktermPHP\ActivityTracker;
use BinktermPHP\AddressBookController;
use BinktermPHP\AdminController;
use BinktermPHP\Auth;
use BinktermPHP\BulletinManager;
use BinktermPHP\Config;
use BinktermPHP\Database;
use BinktermPHP\I18n\LocaleResolver;
use BinktermPHP\I18n\Translator;
use BinktermPHP\MessageHandler;
use BinktermPHP\PgpKeyService;
use BinktermPHP\Reactions\ReactionException;
use BinktermPHP\Reactions\ReactionManager;
use BinktermPHP\RouteHelper;
use BinktermPHP\UserCredit;
use BinktermPHP\UserMeta;
use Pecee\SimpleRouter\SimpleRouter;

function sanitizeFilenameForWindows(string $name, string $fallback = 'message'): string
{
    $safe = preg_replace('/[<>:"\/\\\\|?*\x00-\x1F]/', '_', $name);
    $safe = preg_replace('/\s+/', ' ', (string)$safe);
    $safe = trim($safe);
    $safe = rtrim($safe, '. ');

    if ($safe === '') {
        $safe = $fallback;
    }

    $upper = strtoupper($safe);
    $reserved = [
        'CON', 'PRN', 'AUX', 'NUL',
        'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9',
        'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9'
    ];
    if (in_array($upper, $reserved, true)) {
        $safe = '_' . $safe;
    }

    if (strlen($safe) > 120) {
        $safe = substr($safe, 0, 120);
    }

    return $safe;
}

if (!function_exists('apiJsonBody')) {
    /** @return array<string, mixed> The decoded JSON request body. */
    function apiJsonBody(): array
    {
        $input = json_decode((string)file_get_contents('php://input'), true);
        return is_array($input) ? $input : [];
    }

    /** Emit an error and return false unless current_password matches. */
    function apiRequireCurrentPassword(array $user, array $input): bool
    {
        if (password_verify((string)($input['current_password'] ?? ''), (string)($user['password_hash'] ?? ''))) {
            return true;
        }
        apiError('errors.user.profile.current_password_incorrect', apiLocalizedText('errors.user.profile.current_password_incorrect', 'Current password is incorrect', $user), 400);
        return false;
    }

    function apiTerminalSignInLocale(array $user): string
    {
        $translator = new \BinktermPHP\I18n\Translator();
        return (new \BinktermPHP\I18n\LocaleResolver($translator))->resolveLocale(null, $user);
    }

    /** Create a pending authenticator secret and print it with its QR code. */
    function apiStartAuthenticatorSetup(array $user, string $label): void
    {
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        try {
            $secret = (new \BinktermPHP\Security\AccountAuthenticator())->beginSetup($userId);
            try {
                $systemName = trim((string)\BinktermPHP\Binkp\Config\BinkpConfig::getInstance()->getSystemName());
            } catch (\Exception $e) {
                $systemName = '';
            }
            $issuer = $systemName !== '' ? $systemName : $label;
            $uri    = \BinktermPHP\Security\Totp::getOtpauthUri($secret, (string)($user['username'] ?? ('user' . $userId)), $issuer);
            $qrCode = \BinktermPHP\Security\Totp::getQrCodeDataUri($uri);
            echo json_encode(['success' => true, 'secret' => $secret, 'uri' => $uri, 'qr_code' => $qrCode]);
        } catch (\Exception $e) {
            apiError('errors.packetbbs_totp.setup_failed', apiLocalizedText('errors.packetbbs_totp.setup_failed', 'Failed to set up authenticator. Please try again.', $user), 500);
        }
    }
}

if (!function_exists('apiError')) {
    function apiError(string $errorCode, string $message, ?int $status = null, array $extra = []): void
    {
        if ($status !== null) {
            http_response_code($status);
        }
        echo json_encode(array_merge([
            'success' => false,
            'error_code' => $errorCode,
            'error' => $message,
        ], $extra));
        exit;
    }
}

if (!function_exists('apiLocalizedText')) {
    function apiLocalizedText(string $key, string $fallback, ?array $user = null, array $params = [], string $namespace = 'errors'): string
    {
        static $translator = null;
        static $resolver = null;
        if ($translator === null || $resolver === null) {
            $translator = new Translator();
            $resolver = new LocaleResolver($translator);
        }

        if ($user === null) {
            try {
                $auth = new Auth();
                $resolvedUser = $auth->getCurrentUser();
                if (is_array($resolvedUser)) {
                    $user = $resolvedUser;
                }
            } catch (\Throwable $e) {
                // Fall back to default locale when no user context is available.
            }
        }

        $resolvedLocale = $resolver->resolveLocale((string)($user['locale'] ?? ''), $user);
        $translated = $translator->translate($key, $params, $resolvedLocale, [$namespace]);
        return $translated === $key ? $fallback : $translated;
    }
}

if (!function_exists('apiLocalizeErrorPayload')) {
    function apiLocalizeErrorPayload(array $payload, ?array $user = null): array
    {
        if (!empty($payload['error_code'])) {
            $payload['error'] = apiLocalizedText((string)$payload['error_code'], (string)($payload['error'] ?? ''), $user);
        }
        return $payload;
    }
}

SimpleRouter::group(['prefix' => '/api'], function() {

    /**
     * Public verification endpoint for LovlyNet registry and other network registries.
     * Returns the system name and software version to prove site ownership.
     * No authentication required.
     */
    SimpleRouter::get('/verify', function() {
        header('Content-Type: application/json');

        $binkpConfig = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();

        echo json_encode([
            'system_name' => $binkpConfig->getSystemName(),
            'software' => \BinktermPHP\Version::getFullVersion()
        ]);
    });

    SimpleRouter::post('/auth/login', function() {
        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $username = $input['username'] ?? '';
        $password = $input['password'] ?? '';
        $service = $input['service'] ?? 'web';
        // Browser logins send the "Remember me" checkbox; clients that do not
        // send it (terminal daemons, older scripts) keep the persistent cookie.
        $remember = is_array($input) && array_key_exists('remember', $input)
            ? $input['remember'] === true
            : true;

        if (empty($username) || empty($password)) {
            apiError('errors.auth.missing_credentials', apiLocalizedText('errors.auth.missing_credentials', 'Username and password required'), 400);
            return;
        }

        if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/', trim((string)$service))) {
            apiError('errors.auth.invalid_service', apiLocalizedText('errors.auth.invalid_service', 'Invalid service name'), 400);
            return;
        }

        // Shared failed-login throttle for every interactive credential login
        // (Web, Telnet, TLS-Telnet, SSH initial password auth, SSH fallback
        // BbsSession login) -- they all reach this one route. For the terminal
        // daemons Auth::resolveClientIp() yields the end-user IP from the
        // authenticated X-Binkterm-Client-IP header. A throttled attempt returns
        // the identical generic failure as a wrong password below -- no lockout
        // signal, no username-enumeration signal.
        $clientIp = Auth::resolveClientIp();
        $loginThrottle = new \BinktermPHP\Security\LoginThrottle();
        if (!$loginThrottle->isAllowed($username, $clientIp)) {
            apiError('errors.auth.invalid_credentials', apiLocalizedText('errors.auth.invalid_credentials', 'Invalid credentials'), 401);
            return;
        }

        // The terminal daemon flags unencrypted connections. A user who blocked
        // password sign-in there gets the same failure as a wrong password.
        $auth = new Auth();
        $sessionId = false;
        $authUser = $auth->authenticateCredentials($username, $password);
        if ($authUser) {
            $blocked = !empty($input['plaintext'])
                && (new \BinktermPHP\Security\TerminalSignIn())->isPlaintextPasswordBlocked((int)$authUser['id']);
            if (!$blocked) {
                $sessionId = $auth->createAuthenticatedSession((int)$authUser['id'], $service)['session_id'];
            }
        }

        if ($sessionId) {
            // Successful auth: retire this identifier's failure counter. The
            // source-IP counter is deliberately left to age out on its own so
            // holding one valid account cannot reset an IP spray counter.
            $loginThrottle->recordSuccess($username);

            setcookie('binktermphp_session', $sessionId, Config::getSessionCookieOptions($remember));
            if ($service === 'web' && session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['show_login_bulletins_for_session'] = $sessionId;
            }
            // Record the one login event for this successful login and retrieve
            // the CSRF token for the response. This route is the single login
            // boundary for Web, Telnet, TLS-Telnet and SSH, so the event carries
            // $service and the real caller IP; the terminal daemons must not
            // emit a second one after they get their session back from here.
            $csrfToken = null;
            try {
                $db = Database::getInstance()->getPdo();
                $stmt = $db->prepare("SELECT user_id FROM user_sessions WHERE session_id = ?");
                $stmt->execute([$sessionId]);
                $row = $stmt->fetch();
                if ($row) {
                    $userId = (int)$row['user_id'];
                    ActivityTracker::trackLogin($userId, $service, Auth::resolveClientIp());
                    $meta      = new UserMeta();
                    $csrfToken = $meta->getValue($userId, 'csrf_token');
                }
            } catch (\Exception $e) {
                // Tracking errors must not break login
            }
            echo json_encode(['success' => true, 'csrf_token' => $csrfToken]);
        } else {
            // Count only a real credential attempt that returned false --
            // never a malformed request, network error, or client disconnect.
            $loginThrottle->recordFailure($username, $clientIp);
            $loginThrottle->cleanOld();
            apiError('errors.auth.invalid_credentials', apiLocalizedText('errors.auth.invalid_credentials', 'Invalid credentials'), 401);
        }
    });

    /**
     * GET /api/auth/csrf-token
     *
     * Returns the current session's per-user CSRF token. The token is rotated
     * on every login of the same user (Auth::createAuthenticatedSession), so a
     * page or terminal session that cached it can become stale when the user
     * logs in elsewhere; clients call this once to re-sync after a 403
     * errors.auth.invalid_csrf_token and retry. Read-only: it never rotates the
     * token, and it discloses nothing beyond what every authenticated page
     * render already embeds (meta csrf-token); cross-origin pages cannot read
     * the response.
     */
    SimpleRouter::get('/auth/csrf-token', function() {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        $user = RouteHelper::requireAuth();

        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        echo json_encode(['success' => true, 'csrf_token' => (new UserMeta())->getValue($userId, 'csrf_token')]);
    });

    SimpleRouter::post('/auth/logout', function() {
        header('Content-Type: application/json');

        $sessionId = $_COOKIE['binktermphp_session'] ?? null;
        if ($sessionId) {
            $auth = new Auth();
            $auth->logout($sessionId);
            setcookie('binktermphp_session', '', time() - 3600, '/');
        }

        echo json_encode(['success' => true]);
    });

    // Gateway token verification endpoint for external services (bbslinkgateway, etc.)
    SimpleRouter::post('/auth/verify-gateway-token', function() {
        header('Content-Type: application/json');

        // Verify API key
        $apiKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
        $expectedKey = Config::env('BBSLINK_API_KEY');

        if (empty($expectedKey) || $apiKey !== $expectedKey) {
            //error_log($expectedKey." != ".$apiKey);
            apiError('errors.auth.invalid_api_key', apiLocalizedText('errors.auth.invalid_api_key', 'Invalid API key'), 401, ['valid' => false]);
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $userId = $input['userid'] ?? $input['user_id'] ?? null;
        $token = $input['token'] ?? '';

        if (empty($userId) || empty($token)) {
            apiError('errors.auth.gateway_token_missing_fields', apiLocalizedText('errors.auth.gateway_token_missing_fields', 'userid and token are required'), 400, ['valid' => false]);
            return;
        }

        $auth = new Auth();
        $userInfo = $auth->verifyGatewayToken((int)$userId, $token);

        if ($userInfo) {
            //error_log("Verified gateway token succesfully");
            echo json_encode([
                'valid' => true,
                'userInfo' => $userInfo
            ]);
        } else {
            //error_log("Invalid or expired token userId=$userId, token=$token" );
            apiError('errors.auth.invalid_or_expired_gateway_token', apiLocalizedText('errors.auth.invalid_or_expired_gateway_token', 'Invalid or expired token'), 400, ['valid' => false]);
        }
    });

    // Generate gateway token for authenticated user
    SimpleRouter::post('/auth/gateway-token', function() {
        header('Content-Type: application/json');

        $user = RouteHelper::requireAuth();

        $input = json_decode(file_get_contents('php://input'), true);
        $door = $input['door'] ?? null;
        $ttl = $input['ttl'] ?? 300; // Default 5 minutes

        // Cap TTL at 10 minutes for security
        $ttl = min((int)$ttl, 600);
        $auth = new Auth();
        $token = $auth->generateGatewayToken($user['user_id'], $door, $ttl);

        echo json_encode([
            'success' => true,
            'userid' => $user['user_id'],
            'token' => $token,
            'expires_in' => $ttl
        ]);
    });

    SimpleRouter::post('/auth/forgot-password', function() {
        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $usernameOrEmail = $input['usernameOrEmail'] ?? '';

        if (empty($usernameOrEmail)) {
            apiError('errors.auth.username_or_email_required', apiLocalizedText('errors.auth.username_or_email_required', 'Username or email is required'), 400);
            return;
        }

        $controller = new \BinktermPHP\PasswordResetController();
        $result = $controller->requestPasswordReset($usernameOrEmail);
        $result = apiLocalizeErrorPayload($result);

        echo json_encode($result);
    });

    SimpleRouter::post('/auth/validate-reset-token', function() {
        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $token = $input['token'] ?? '';

        if (empty($token)) {
            apiError('errors.auth.token_required', apiLocalizedText('errors.auth.token_required', 'Token is required'), 400, ['valid' => false]);
            return;
        }

        $controller = new \BinktermPHP\PasswordResetController();
        $tokenData = $controller->validateToken($token);

        if ($tokenData) {
            echo json_encode(['valid' => true]);
        } else {
            apiError('errors.auth.invalid_or_expired_token', apiLocalizedText('errors.auth.invalid_or_expired_token', 'Invalid or expired token'), 400, ['valid' => false]);
        }
    });

    SimpleRouter::post('/auth/reset-password', function() {
        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $token = $input['token'] ?? '';
        $newPassword = $input['newPassword'] ?? '';

        if (empty($token) || empty($newPassword)) {
            apiError('errors.auth.token_and_password_required', apiLocalizedText('errors.auth.token_and_password_required', 'Token and new password are required'), 400);
            return;
        }

        $controller = new \BinktermPHP\PasswordResetController();
        $result = $controller->resetPassword($token, $newPassword);
        $result = apiLocalizeErrorPayload($result);

        if (!$result['success']) {
            http_response_code(400);
        }

        echo json_encode($result);
    });

    SimpleRouter::post('/register', function() {
        header('Content-Type: application/json');

        // Start session for anti-spam checks
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        // Accept both JSON and form data
        $data = [];
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($contentType, 'application/json') !== false) {
            $input = file_get_contents('php://input');
            $data = json_decode($input, true) ?? [];
        } else {
            $data = $_POST;
        }

        $registrationSource = strtolower(trim((string)($_SERVER['HTTP_X_BINKTERM_REGISTRATION_SOURCE'] ?? 'web')));
        $registrationToken = trim((string)($_SERVER['HTTP_X_BINKTERM_REGISTRATION_TOKEN'] ?? ''));
        $terminalClientIpHeader = trim((string)($_SERVER['HTTP_X_BINKTERM_CLIENT_IP'] ?? ''));
        $expectedRegistrationToken = \BinktermPHP\Config::terminalRegistrationSecret();
        $isTerminalRegistration = in_array($registrationSource, ['telnet', 'ssh'], true)
            && $expectedRegistrationToken !== ''
            && hash_equals($expectedRegistrationToken, $registrationToken);
        if (in_array($registrationSource, ['telnet', 'ssh'], true) && $expectedRegistrationToken === '') {
            getServerLogger()->warning(
                'Terminal registration received but TERMINAL_REGISTRATION_SECRET is unset or still the published default; '
                . 'treating it as a browser registration. Set a site-specific secret in .env and restart the terminal daemons.'
            );
        }
        $registrationIpAddress = $_SERVER['REMOTE_ADDR'] ?? '';
        if ($isTerminalRegistration && filter_var($terminalClientIpHeader, FILTER_VALIDATE_IP) !== false) {
            $registrationIpAddress = $terminalClientIpHeader;
        }

        // Terminal clients cannot satisfy browser-only anti-spam challenges, so allow
        // authenticated terminal-origin requests to skip those checks.
        // Anti-spam validation 1: Honeypot field
        if (!$isTerminalRegistration && !empty($data['website'])) {
            // Silent rejection - don't tell bots why they failed
            apiError('errors.register.invalid_submission', apiLocalizedText('errors.register.invalid_submission', 'Invalid submission'), 400);
            return;
        }

        // Anti-spam validation 2: Time-based check
        if (!$isTerminalRegistration) {
            $registrationTime = $_SESSION['registration_time'] ?? 0;
            $currentTime = time();
            $timeTaken = $currentTime - $registrationTime;

            if ($timeTaken < 3) {
                // Too fast - likely a bot
                apiError('errors.register.too_fast', apiLocalizedText('errors.register.too_fast', 'Please take your time filling out the form.'), 400);
                return;
            }

            if ($timeTaken > 1800) {
                // 30 minutes - session likely expired
                apiError('errors.register.session_expired', apiLocalizedText('errors.register.session_expired', 'Session expired. Please refresh the page and try again.'), 400);
                return;
            }
        }

        // Anti-spam validation 4: Rate limiting by IP
        $ipAddress = $registrationIpAddress;
        try {
            $db = Database::getInstance()->getPdo();

            // Check registration attempts in last 24 hours
            $rateLimitStmt = $db->prepare("
                SELECT COUNT(*) as attempt_count
                FROM registration_attempts
                WHERE ip_address = ?
                AND attempt_time > NOW() - INTERVAL '24 hours'
            ");
            $rateLimitStmt->execute([$ipAddress]);
            $rateLimitResult = $rateLimitStmt->fetch();

            if ($rateLimitResult && $rateLimitResult['attempt_count'] >= 3) {
                apiError('errors.register.rate_limited', apiLocalizedText('errors.register.rate_limited', 'Too many registration attempts. Please try again later.'), 429);
                return;
            }

            // Log this attempt
            $logAttemptStmt = $db->prepare("
                INSERT INTO registration_attempts (ip_address, attempt_time, success)
                VALUES (?, NOW(), FALSE)
            ");
            $logAttemptStmt->execute([$ipAddress]);

        } catch (Exception $e) {
            getServerLogger()->error("Rate limit check failed: " . $e->getMessage());
            // Continue with registration if rate limit check fails
        }

        // Clear the session timestamp
        unset($_SESSION['registration_time']);

        $username = $data['username'] ?? '';
        $password = $data['password'] ?? '';
        $email = $data['email'] ?? '';
        $realName = $data['real_name'] ?? '';
        $location = $data['location'] ?? '';
        $reason = $data['reason'] ?? '';

        // Validate required fields
        if (empty($username) || empty($password) || empty($realName)) {
            apiError('errors.register.required_fields', apiLocalizedText('errors.register.required_fields', 'Username, password, and real name are required'), 400);
            return;
        }

        if ($isTerminalRegistration) {
            if (empty($email)) {
                apiError('errors.register.email_required', apiLocalizedText('errors.register.email_required', 'Email address is required'), 400);
                return;
            }
            if (empty($reason)) {
                apiError('errors.register.reason_required', apiLocalizedText('errors.register.reason_required', 'Reason for joining is required'), 400);
                return;
            }
        }

        // Normalize and validate username format. Spaces are allowed only when
        // USERNAMES_ALLOW_SPACES=true is set in .env (defaults to false).
        $username = \BinktermPHP\Config::normalizeUsername($username);
        $usernameFormatKey = \BinktermPHP\Config::allowSpacesInUsernames()
            ? 'errors.register.invalid_username_format_spaces'
            : 'errors.register.invalid_username_format';
        if (!preg_match(\BinktermPHP\Config::getUsernameRegex(), $username)) {
            apiError($usernameFormatKey, apiLocalizedText($usernameFormatKey, 'Username must be 3-20 characters, letters, numbers, and underscores only'), 400);
            return;
        }

        if (\BinktermPHP\UserRestrictions::isRestrictedUsername($username)
            || \BinktermPHP\UserRestrictions::isRestrictedRealName($realName)) {
            apiError('errors.register.restricted_name', apiLocalizedText('errors.register.restricted_name', 'This username or real name is not allowed'), 400);
            return;
        }

        // Validate password length
        if (strlen($password) < 8) {
            apiError('errors.register.weak_password', apiLocalizedText('errors.register.weak_password', 'Password must be at least 8 characters long'), 400);
            return;
        }

        try {
            $db = Database::getInstance()->getPdo();

            // Check if username or real_name already exists in users or pending_users (case-insensitive).
            // Also cross-check: new username must not match any existing real_name, and new real_name
            // must not match any existing username — otherwise netmail could be misrouted.
            $checkStmt = $db->prepare("
                SELECT 1 FROM users WHERE LOWER(username) = LOWER(?) OR LOWER(username) = LOWER(?) OR LOWER(real_name) = LOWER(?) OR LOWER(real_name) = LOWER(?)
                UNION
                SELECT 1 FROM pending_users WHERE (LOWER(username) = LOWER(?) OR LOWER(username) = LOWER(?) OR LOWER(real_name) = LOWER(?) OR LOWER(real_name) = LOWER(?)) AND status = 'pending'
            ");
            $checkStmt->execute([$username, $realName, $username, $realName, $username, $realName, $username, $realName]);

            if ($checkStmt->fetch()) {
                apiError('errors.register.user_exists', apiLocalizedText('errors.register.user_exists', 'A user with this username or name already exists. Please try logging in or contact the sysop for assistance.'), 409);
                return;
            }

            // Hash password
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);

            // Get client info
            $ipAddress = $registrationIpAddress;
            $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';

            // Check for referral code in session
            $referralCode = $_SESSION['referral_code'] ?? null;
            $referrerId = null;

            if ($referralCode) {
                // Look up referrer by code (only active users can refer)
                $referrerStmt = $db->prepare("SELECT id FROM users WHERE referral_code = ? AND is_active = TRUE");
                $referrerStmt->execute([$referralCode]);
                $referrer = $referrerStmt->fetch(PDO::FETCH_ASSOC);

                if ($referrer) {
                    $referrerId = (int)$referrer['id'];

                    // Prevent self-referral (in case user is logged in)
                    if (isset($_SESSION['user']['id']) && $_SESSION['user']['id'] == $referrerId) {
                        $referrerId = null;
                    }
                }

                // Clear referral code from session
                unset($_SESSION['referral_code']);
            }

            // Insert pending user
            $insertStmt = $db->prepare("
                INSERT INTO pending_users (username, password_hash, email, real_name, location, reason, ip_address, user_agent, referral_code, referrer_id, registration_source)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                RETURNING id
            ");

            $insertStmt->execute([
                $username,
                $passwordHash,
                $email ?: null,
                $realName,
                $location ?: null,
                $reason ?: null,
                $ipAddress,
                $userAgent,
                $referralCode,
                $referrerId,
                $registrationSource,
            ]);

            $pendingUserRow = $insertStmt->fetch(\PDO::FETCH_ASSOC);
            $pendingUserId = $pendingUserRow ? (int)$pendingUserRow['id'] : 0;
            $requiresApproval = \BinktermPHP\BbsConfig::shouldRequireRegistrationApproval();
            $handler = new MessageHandler();

            // Risk screening: compute IP/email risk signals and, when in enforce
            // mode, downgrade an otherwise auto-approved signup to manual review.
            try {
                $screening = new \BinktermPHP\RegistrationScreening($db);
                if ($screening->isEnabled() && $pendingUserId > 0) {
                    $screenResult = $screening->screen($ipAddress, $email ?: null);
                    $forcedReview = !empty($screenResult['force_manual_review']);

                    $screenStmt = $db->prepare("
                        UPDATE pending_users
                        SET risk_score = ?, risk_flags = ?, screening_forced_review = ?
                        WHERE id = ?
                    ");
                    $screenStmt->execute([
                        (int)$screenResult['risk_score'],
                        json_encode($screenResult['flags']),
                        $forcedReview ? 'true' : 'false',
                        $pendingUserId,
                    ]);

                    if ($forcedReview && !$requiresApproval) {
                        $requiresApproval = true;
                        $flagTypes = array_map(static fn($f) => $f['type'], $screenResult['flags']);
                        getServerLogger()->warning(sprintf(
                            'Registration screening forced manual review for pending user #%d (score %d, signals: %s)',
                            $pendingUserId,
                            (int)$screenResult['risk_score'],
                            implode(', ', $flagTypes) ?: 'none'
                        ));
                    }
                }
            } catch (\Throwable $e) {
                // Screening must never break registration.
                getServerLogger()->error('Registration screening error: ' . $e->getMessage());
            }

            $newUserId = 0;
            if ($requiresApproval) {
                // Send notification to sysop
                try {
                    $handler->sendRegistrationNotification($pendingUserId, $username, $realName, $email, $reason, $ipAddress);
                } catch (Exception $e) {
                    // Log error but don't fail registration
                    getServerLogger()->error("Failed to send registration notification: " . $e->getMessage());
                }
            } else {
                $newUserId = (int)$handler->approveUserRegistration($pendingUserId, 0, 'Auto-approved by registration setting');
            }

            // Mark registration attempt as successful
            try {
                $updateAttemptStmt = $db->prepare("
                    UPDATE registration_attempts
                    SET success = TRUE
                    WHERE id = (
                        SELECT id
                        FROM registration_attempts
                        WHERE ip_address = ?
                        ORDER BY attempt_time DESC
                        LIMIT 1
                    )
                ");
                $updateAttemptStmt->execute([$ipAddress]);
            } catch (Exception $e) {
                getServerLogger()->error("Failed to update registration attempt: " . $e->getMessage());
            }

            $response = [
                'success' => true,
                'auto_approved' => !$requiresApproval,
                'message_code' => $requiresApproval
                    ? 'ui.register.submitted_success'
                    : 'ui.register.auto_approved_success'
            ];

            if (!$requiresApproval && $newUserId > 0) {
                $service = $isTerminalRegistration ? $registrationSource : 'web';
                $auth = new Auth();
                $session = $auth->createAuthenticatedSession($newUserId, $service);
                $sessionId = $session['session_id'];

                setcookie('binktermphp_session', $sessionId, Config::getSessionCookieOptions());

                if ($service === 'web' && session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION['show_login_bulletins_for_session'] = $sessionId;
                }

                try {
                    ActivityTracker::trackLogin($newUserId, $service, Auth::resolveClientIp());
                } catch (\Throwable $e) {
                    // Tracking errors must not break registration
                }

                $response['csrf_token'] = $session['csrf_token'];
            }

            echo json_encode($response);

        } catch (Exception $e) {
            getServerLogger()->error("Registration error: " . $e->getMessage());
            apiError('errors.register.failed', apiLocalizedText('errors.register.failed', 'Registration failed. Please try again later.'), 500);
        }
    });

    SimpleRouter::post('/account/reminder', function() {
        header('Content-Type: application/json');

        // Get form data
        $username = $_POST['username'] ?? '';

        // Validate required fields
        if (empty($username)) {
            apiError('errors.reminder.username_required', apiLocalizedText('errors.reminder.username_required', 'Username is required'), 400);
            return;
        }

        try {
            $handler = new MessageHandler();

            // Check if user exists and hasn't logged in
            if (!$handler->canSendReminder($username)) {
                apiError('errors.reminder.user_not_found_or_logged_in', apiLocalizedText('errors.reminder.user_not_found_or_logged_in', 'User not found or already logged in'), 404);
                return;
            }

            // Send reminder
            $result = $handler->sendAccountReminder($username);

            if ($result['success']) {
                echo json_encode([
                    'success' => true,
                    'message_code' => 'ui.api.reminder.sent',
                    'email_sent' => $result['email_sent'] ?? false
                ]);
            } else {
                apiError('errors.reminder.send_failed', apiLocalizedText('errors.reminder.send_failed', 'Failed to send reminder. Please try again later.'), 400);
            }

        } catch (Exception $e) {
            getServerLogger()->error("Account reminder error: " . $e->getMessage());
            apiError('errors.reminder.send_failed', apiLocalizedText('errors.reminder.send_failed', 'Failed to send reminder. Please try again later.'), 500);
        }
    });

    SimpleRouter::get('/notify/state', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        if (!$userId) {
            http_response_code(400);
            apiError('errors.notify.user_id_missing', apiLocalizedText('errors.notify.user_id_missing', 'Unable to resolve user session', $user));
            return;
        }

        $defaults = [
            'mailLastCounts' => ['netmail' => 0, 'echomail' => 0],
            'mailUnread' => ['netmail' => false, 'echomail' => false],
            'chatLastTotal' => 0,
            'chatUnread' => false,
            'filesLastMaxId' => 0,
            'filesUnread' => false
        ];

        $meta = new UserMeta();
        $raw = $meta->getValue((int)$userId, 'notify_state');
        $state = null;
        if ($raw) {
            $decoded = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $state = $decoded;
            }
        }

        echo json_encode(['state' => $state ?? $defaults]);
    });

    SimpleRouter::post('/notify/state', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        if (!$userId) {
            http_response_code(400);
            apiError('errors.notify.user_id_missing', apiLocalizedText('errors.notify.user_id_missing', 'Unable to resolve user session', $user));
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $state = $input['state'] ?? null;
        if (!is_array($state)) {
            http_response_code(400);
            apiError('errors.notify.invalid_state', apiLocalizedText('errors.notify.invalid_state', 'Invalid notification state payload', $user));
            return;
        }

        $normalized = [
            'mailLastCounts' => [
                'netmail' => max(0, (int)($state['mailLastCounts']['netmail'] ?? 0)),
                'echomail' => max(0, (int)($state['mailLastCounts']['echomail'] ?? 0))
            ],
            'mailUnread' => [
                'netmail' => !empty($state['mailUnread']['netmail']),
                'echomail' => !empty($state['mailUnread']['echomail'])
            ],
            'chatLastTotal' => max(0, (int)($state['chatLastTotal'] ?? 0)),
            'chatUnread' => !empty($state['chatUnread']),
            'filesLastMaxId' => max(0, (int)($state['filesLastMaxId'] ?? 0)),
            'filesUnread' => !empty($state['filesUnread'])
        ];

        $meta = new UserMeta();
        $meta->setValue((int)$userId, 'notify_state', json_encode($normalized));

        echo json_encode(['success' => true, 'state' => $normalized]);
    });

    SimpleRouter::post('/notify/seen', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $isAdmin = !empty($user['is_admin']);
        if (!$userId) {
            http_response_code(400);
            apiError('errors.notify.user_id_missing', apiLocalizedText('errors.notify.user_id_missing', 'Unable to resolve user session', $user));
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $target = strtolower((string)($input['target'] ?? ''));
        if (!in_array($target, ['netmail', 'echomail', 'chat', 'files', 'file-approvals'], true)) {
            http_response_code(400);
            apiError('errors.notify.invalid_target', apiLocalizedText('errors.notify.invalid_target', 'Invalid notification target', $user));
            return;
        }

        // file-approvals target is admin-only
        if ($target === 'file-approvals' && !$isAdmin) {
            http_response_code(403);
            apiError('errors.auth.forbidden', 'Forbidden');
            return;
        }

        $meta = new UserMeta();
        $currentCount = (int)($input['current_count'] ?? 0);

        // Chat/files/echomail use max row IDs; netmail uses a count
        if ($target === 'chat') {
            $meta->setValue((int)$userId, 'last_chat_max_id', (string)$currentCount);
        } elseif ($target === 'files') {
            $meta->setValue((int)$userId, 'last_files_max_id', (string)$currentCount);
        } elseif ($target === 'file-approvals') {
            $meta->setValue((int)$userId, 'last_pending_files_max_id', (string)$currentCount);
        } elseif ($target === 'echomail') {
            $meta->setValue((int)$userId, 'last_visit_echomail_max_id', (string)$currentCount);
        } else {
            $meta->setValue((int)$userId, 'last_' . $target . '_count', (string)$currentCount);
        }

        echo json_encode(['success' => true, 'target' => $target, 'count' => $currentCount]);
    });

    SimpleRouter::get('/dashboard/stats', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');
        $db = Database::getInstance()->getPdo();
        echo json_encode((new \BinktermPHP\DashboardStatsService($db))->getStats($user));
    });

    SimpleRouter::get('/dashboard/door-activity', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');
        $db = Database::getInstance()->getPdo();
        echo json_encode((new \BinktermPHP\DoorActivityService($db))->getActivity($user));
    });

    SimpleRouter::post('/dashboard/layout', function() {
        $user = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

        header('Content-Type: application/json');

        $body = json_decode(file_get_contents('php://input'), true);
        if (!is_array($body)) {
            apiError('errors.dashboard.invalid_layout', apiLocalizedText('errors.dashboard.invalid_layout', 'Invalid layout data.', $user), 400);
            return;
        }

        $handler = new MessageHandler();

        // Reset flag: clear saved layout so defaults are used on next load
        if (!empty($body['reset'])) {
            $handler->updateUserSettings($userId, ['dashboard_layout' => null]);
            echo json_encode(['success' => true]);
            return;
        }

        $bbsConfig = \BinktermPHP\BbsConfig::getConfig();
        $creditsConfig = $bbsConfig['credits'] ?? [];
        $referralEnabled = !empty($creditsConfig['enabled']) && !empty($creditsConfig['referral_enabled']);
        $packetBbsNodesExist = \BinktermPHP\BbsConfig::isFeatureEnabled('meshcore')
            && (new \BinktermPHP\PacketBbs\PacketBbsNodeService())->getNodeCount() > 0;
        $conditions = [
            'referral_enabled'      => $referralEnabled,
            'packetbbs_nodes_exist' => $packetBbsNodesExist,
        ];
        $availableCards = \BinktermPHP\DashboardCardRegistry::getAvailableCards($user, $conditions);

        $layout =\BinktermPHP\DashboardCardRegistry::validateLayout($body, $availableCards);
        if ($layout === null) {
            apiError('errors.dashboard.invalid_layout', apiLocalizedText('errors.dashboard.invalid_layout', 'Invalid layout data.', $user), 400);
            return;
        }

        $handler->updateUserSettings($userId, ['dashboard_layout' => $layout]);

        echo json_encode(['success' => true]);
    });

    SimpleRouter::get('/bulletins', function() {
        $user = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

        header('Content-Type: application/json');
        $manager = new BulletinManager();
        echo json_encode([
            'success' => true,
            'bulletins' => $manager->getActiveBulletins($userId),
            'unread_count' => $manager->getUnreadCount($userId),
            'bulletin_display_mode' => \BinktermPHP\BbsConfig::getBulletinDisplayMode(),
        ]);
    });

    SimpleRouter::post('/bulletins/{id}/read', function($id) {
        $user = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

        header('Content-Type: application/json');
        (new BulletinManager())->markRead($userId, (int)$id);
        echo json_encode(['success' => true]);
    });

    SimpleRouter::post('/bulletins/read-all', function() {
        $user = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $payload = json_decode(file_get_contents('php://input'), true);
        $ids = is_array($payload) ? ($payload['ids'] ?? []) : [];

        header('Content-Type: application/json');
        if (!is_array($ids)) {
            apiError('errors.bulletins.invalid_ids', apiLocalizedText('errors.bulletins.invalid_ids', 'Invalid bulletin list.', $user), 400);
            return;
        }

        (new BulletinManager())->markAllRead($userId, $ids);
        echo json_encode(['success' => true]);
    });

    SimpleRouter::get('/polls/active', function() {
        $user = RouteHelper::requireAuth();
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();
        $pollStmt = $db->prepare("
            SELECT id, question
            FROM polls
            WHERE is_active = TRUE
            ORDER BY created_at DESC
        ");
        $pollStmt->execute();
        $polls = $pollStmt->fetchAll();

        if (!$polls) {
            echo json_encode(['polls' => []]);
            return;
        }

        $pollIds = array_map(function($row) {
            return (int)$row['id'];
        }, $polls);

        $placeholders = implode(',', array_fill(0, count($pollIds), '?'));
        $optionsStmt = $db->prepare("
            SELECT id, poll_id, option_text
            FROM poll_options
            WHERE poll_id IN ($placeholders)
            ORDER BY sort_order, id
        ");
        $optionsStmt->execute($pollIds);
        $options = $optionsStmt->fetchAll();
        $optionsByPoll = [];
        foreach ($options as $opt) {
            $optionsByPoll[$opt['poll_id']][] = [
                'id' => (int)$opt['id'],
                'option_text' => $opt['option_text']
            ];
        }

        $voteStmt = $db->prepare("
            SELECT poll_id
            FROM poll_votes
            WHERE user_id = ? AND poll_id IN ($placeholders)
            GROUP BY poll_id
        ");
        $voteStmt->execute(array_merge([$userId], $pollIds));
        $votedPolls = $voteStmt->fetchAll();
        $votedPollIds = array_map(function($row) {
            return (int)$row['poll_id'];
        }, $votedPolls);
        $votedLookup = array_flip($votedPollIds);

        $resultsByPoll = [];
        $totalVotesByPoll = [];
        if (!empty($votedPollIds)) {
            $resultPlaceholders = implode(',', array_fill(0, count($votedPollIds), '?'));
            $resultsStmt = $db->prepare("
                SELECT o.poll_id, o.id, o.option_text, COUNT(v.id) as votes
                FROM poll_options o
                LEFT JOIN poll_votes v ON v.option_id = o.id
                WHERE o.poll_id IN ($resultPlaceholders)
                GROUP BY o.poll_id, o.id, o.option_text
                ORDER BY o.sort_order, o.id
            ");
            $resultsStmt->execute($votedPollIds);
            $results = $resultsStmt->fetchAll();
            foreach ($results as $row) {
                $pollId = (int)$row['poll_id'];
                $resultsByPoll[$pollId][] = [
                    'option_id' => (int)$row['id'],
                    'option_text' => $row['option_text'],
                    'votes' => (int)$row['votes']
                ];
                $totalVotesByPoll[$pollId] = ($totalVotesByPoll[$pollId] ?? 0) + (int)$row['votes'];
            }
        }

        $unvoted = [];
        $voted   = [];
        foreach ($polls as $poll) {
            $pollId = (int)$poll['id'];
            $hasVoted = isset($votedLookup[$pollId]);
            $entry = [
                'id' => $pollId,
                'question' => $poll['question'],
                'options' => $optionsByPoll[$pollId] ?? [],
                'has_voted' => $hasVoted
            ];
            if ($hasVoted) {
                $entry['results'] = $resultsByPoll[$pollId] ?? [];
                $entry['total_votes'] = $totalVotesByPoll[$pollId] ?? 0;
                $voted[] = $entry;
            } else {
                $unvoted[] = $entry;
            }
        }

        echo json_encode(['polls' => array_merge($unvoted, $voted)]);
    });

    SimpleRouter::post('/polls/{id}/vote', function($id) {
        $user = RouteHelper::requireAuth();
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        header('Content-Type: application/json');

        $payload = json_decode(file_get_contents('php://input'), true);
        $optionId = isset($payload['option_id']) ? (int)$payload['option_id'] : 0;
        if ($optionId <= 0) {
            http_response_code(400);
            apiError('errors.polls.option_required', apiLocalizedText('errors.polls.option_required', 'A poll option is required', $user));
            return;
        }

        $db = Database::getInstance()->getPdo();
        $pollStmt = $db->prepare("SELECT id FROM polls WHERE id = ? AND is_active = TRUE");
        $pollStmt->execute([$id]);
        $poll = $pollStmt->fetch();
        if (!$poll) {
            http_response_code(404);
            apiError('errors.polls.not_found', apiLocalizedText('errors.polls.not_found', 'Poll not found', $user));
            return;
        }

        $optionStmt = $db->prepare("SELECT id FROM poll_options WHERE id = ? AND poll_id = ?");
        $optionStmt->execute([$optionId, $id]);
        if (!$optionStmt->fetch()) {
            http_response_code(400);
            apiError('errors.polls.invalid_option', apiLocalizedText('errors.polls.invalid_option', 'Invalid poll option', $user));
            return;
        }

        try {
            $insertStmt = $db->prepare("
                INSERT INTO poll_votes (poll_id, option_id, user_id)
                VALUES (?, ?, ?)
            ");
            $insertStmt->execute([$id, $optionId, $userId]);
        } catch (Exception $e) {
            http_response_code(400);
            apiError('errors.polls.vote_failed', apiLocalizedText('errors.polls.vote_failed', 'Failed to record vote', $user));
            return;
        }

        echo json_encode(['success' => true]);
    });

    SimpleRouter::post('/polls/create', function() {
        $user = RouteHelper::requireAuth();
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        header('Content-Type: application/json');

        $payload = json_decode(file_get_contents('php://input'), true);

        // Validate input
        $question = trim($payload['question'] ?? '');
        $options = $payload['options'] ?? [];

        if (empty($question)) {
            http_response_code(400);
            apiError('errors.polls.question_required', apiLocalizedText('errors.polls.question_required', 'Poll question is required', $user));
            return;
        }

        if (strlen($question) < 10 || strlen($question) > 500) {
            http_response_code(400);
            apiError('errors.polls.question_length_invalid', apiLocalizedText('errors.polls.question_length_invalid', 'Poll question must be between 10 and 500 characters', $user));
            return;
        }

        if (!is_array($options) || count($options) < 2 || count($options) > 10) {
            http_response_code(400);
            apiError('errors.polls.options_count_invalid', apiLocalizedText('errors.polls.options_count_invalid', 'Poll must include between 2 and 10 options', $user));
            return;
        }

        // Validate and clean options
        $cleanOptions = [];
        foreach ($options as $option) {
            $trimmed = trim($option);
            if (empty($trimmed)) {
                http_response_code(400);
                apiError('errors.polls.option_empty', apiLocalizedText('errors.polls.option_empty', 'Poll options cannot be empty', $user));
                return;
            }
            if (strlen($trimmed) > 200) {
                http_response_code(400);
                apiError('errors.polls.option_length_invalid', apiLocalizedText('errors.polls.option_length_invalid', 'Poll options must be 200 characters or fewer', $user));
                return;
            }
            $cleanOptions[] = $trimmed;
        }

        // Check for duplicate options
        if (count($cleanOptions) !== count(array_unique($cleanOptions))) {
            http_response_code(400);
            apiError('errors.polls.options_duplicate', apiLocalizedText('errors.polls.options_duplicate', 'Poll options must be unique', $user));
            return;
        }

        // Get poll creation cost
        $cost = UserCredit::getCreditCost('poll_creation', 15);

        // Deduct credits first (will fail if insufficient balance)
        $debitSuccess = UserCredit::debit(
            $userId,
            $cost,
            "Created poll: " . substr($question, 0, 50),
            null,
            UserCredit::TYPE_PAYMENT
        );

        if (!$debitSuccess) {
            http_response_code(400);
            apiError(
                'errors.polls.insufficient_credits',
                apiLocalizedText('errors.polls.insufficient_credits', 'Failed to deduct credits. You may have insufficient balance.', $user),
                null,
                ['cost' => $cost]
            );
            return;
        }

        try {
            $db = Database::getInstance()->getPdo();

            // Create poll
            $pollStmt = $db->prepare("
                INSERT INTO polls (question, is_active, created_by, created_at, updated_at)
                VALUES (?, TRUE, ?, NOW(), NOW())
                RETURNING id
            ");
            $pollStmt->execute([$question, $userId]);
            $pollId = $pollStmt->fetch()['id'];

            // Insert options
            $optionStmt = $db->prepare("
                INSERT INTO poll_options (poll_id, option_text, sort_order)
                VALUES (?, ?, ?)
            ");
            foreach ($cleanOptions as $index => $option) {
                $optionStmt->execute([$pollId, $option, $index]);
            }

            echo json_encode([
                'success' => true,
                'poll_id' => $pollId,
                'credits_spent' => $cost,
                'message_code' => 'ui.polls.create.created_success_spent',
                'message_params' => [
                    'spent' => $cost
                ]
            ]);
        } catch (Exception $e) {
            // Refund credits if poll creation failed
            UserCredit::credit(
                $userId,
                $cost,
                "Poll creation failed - refund",
                null,
                UserCredit::TYPE_REFUND
            );

            http_response_code(500);
            apiError('errors.polls.create_failed', apiLocalizedText('errors.polls.create_failed', 'Failed to create poll', $user));
        }
    });

    SimpleRouter::get('/shoutbox', function() {
        $auth = new Auth();
        $auth->requireAuth();

        header('Content-Type: application/json');
        $db = Database::getInstance()->getPdo();
        $limit = intval($_GET['limit'] ?? 20);
        $offset = intval($_GET['offset'] ?? 0);
        if ($limit <= 0) {
            $limit = 20;
        }
        if ($limit > 100) {
            $limit = 100;
        }
        if ($offset < 0) {
            $offset = 0;
        }
        $stmt = $db->prepare("
            SELECT s.id, s.message, s.created_at, u.username
            FROM shoutbox_messages s
            INNER JOIN users u ON s.user_id = u.id
            WHERE s.is_hidden = FALSE
            ORDER BY s.created_at DESC
            LIMIT ? OFFSET ?
        ");
        $stmt->execute([$limit, $offset]);
        $messages = $stmt->fetchAll();
        echo json_encode(['messages' => $messages]);
    });

    SimpleRouter::post('/shoutbox', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');
        $payload = json_decode(file_get_contents('php://input'), true);
        $message = trim($payload['message'] ?? '');

        if ($message === '') {
            http_response_code(400);
            apiError('errors.shoutbox.message_required', apiLocalizedText('errors.shoutbox.message_required', 'Message is required', $user));
            return;
        }

        if (mb_strlen($message) > 280) {
            http_response_code(400);
            apiError('errors.shoutbox.message_too_long', apiLocalizedText('errors.shoutbox.message_too_long', 'Message cannot exceed 280 characters', $user));
            return;
        }

        $db = Database::getInstance()->getPdo();
        $stmt = $db->prepare("
            INSERT INTO shoutbox_messages (user_id, message)
            VALUES (?, ?)
        ");
        $stmt->execute([$user['id'] ?? $user['user_id'], $message]);
        echo json_encode(['success' => true]);
    });

    SimpleRouter::get('/messages/recent', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();

        $userId = $user['user_id'] ?? $user['id'];
        $stmt = $db->prepare("
            SELECT id, 'netmail' as type, from_name, subject, date_written, NULL as echoarea, NULL as echoarea_color
            FROM netmail 
            WHERE user_id = ? 
            UNION ALL
            SELECT em.id, 'echomail' as type, em.from_name, em.subject, em.date_written, e.tag as echoarea, e.color as echoarea_color
            FROM echomail em
            JOIN echoareas e ON em.echoarea_id = e.id
            JOIN user_echoarea_subscriptions ues ON e.id = ues.echoarea_id AND ues.user_id = ?
            ORDER BY date_written DESC
            LIMIT 10
        ");
        $stmt->execute([$userId, $userId]);
        $messages = $stmt->fetchAll();

        echo json_encode(['messages' => $messages]);
    });

    // Chat API endpoints
    SimpleRouter::get('/chat/rooms', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('chat')) {
            http_response_code(403);
            apiError('errors.chat.feature_disabled', apiLocalizedText('errors.chat.feature_disabled', 'Chat is disabled', $user));
            return;
        }

        $db = Database::getInstance()->getPdo();
        $stmt = $db->prepare("
            SELECT id, name, description
            FROM chat_rooms
            WHERE is_active = TRUE
            ORDER BY name
        ");
        $stmt->execute();
        $rooms = array_map(function(array $r): array {
            $r['id'] = (int)$r['id'];
            return $r;
        }, $stmt->fetchAll());

        echo json_encode(['rooms' => $rooms]);
    });

    SimpleRouter::get('/chat/online', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('chat')) {
            http_response_code(403);
            apiError('errors.chat.feature_disabled', apiLocalizedText('errors.chat.feature_disabled', 'Chat is disabled', $user));
            return;
        }
        $auth = new Auth();

        $onlineUsers = $auth->getOnlineUsers(15);
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        $filtered = [];
        foreach ($onlineUsers as $onlineUser) {
            if ($userId !== null && (int)$onlineUser['user_id'] === (int)$userId) {
                continue;
            }
            $filtered[] = [
                'user_id'  => (int)$onlineUser['user_id'],
                'username' => $onlineUser['username'],
                'location' => $onlineUser['location'] ?? '',
                'is_bot'   => false,
            ];
        }

        // Active bots are always present regardless of session state
        $db = \BinktermPHP\Database::getInstance()->getPdo();
        $botStmt = $db->prepare("
            SELECT b.user_id, b.description, u.username
            FROM   ai_bots b
            JOIN   users u ON u.id = b.user_id
            WHERE  b.is_active = TRUE
        ");
        $botStmt->execute();
        $onlineUserIds = array_column($filtered, 'user_id');
        foreach ($botStmt->fetchAll(\PDO::FETCH_ASSOC) as $bot) {
            $botUserId = (int)$bot['user_id'];
            // Skip if already in list (shouldn't happen, but be safe)
            if (in_array($botUserId, $onlineUserIds, true)) {
                continue;
            }
            $filtered[] = [
                'user_id'     => $botUserId,
                'username'    => $bot['username'],
                'description' => $bot['description'] ?? '',
                'location'    => '',
                'is_bot'      => true,
            ];
        }

        echo json_encode(['users' => $filtered]);
    });

    SimpleRouter::get('/chat/messages', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('chat')) {
            http_response_code(403);
            apiError('errors.chat.feature_disabled', apiLocalizedText('errors.chat.feature_disabled', 'Chat is disabled', $user));
            return;
        }

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $roomId = isset($_GET['room_id']) ? (int)$_GET['room_id'] : null;
        $dmUserId = isset($_GET['dm_user_id']) ? (int)$_GET['dm_user_id'] : null;
        $beforeId = isset($_GET['before_id']) ? (int)$_GET['before_id'] : null;
        $limit = min((int)($_GET['limit'] ?? 50), 200);
        $queryLimit = $limit + 1;

        if (!$userId || ($roomId && $dmUserId) || (!$roomId && !$dmUserId)) {
            http_response_code(400);
            apiError('errors.chat.invalid_message_query', apiLocalizedText('errors.chat.invalid_message_query', 'Invalid chat message query', $user));
            return;
        }

        $db = Database::getInstance()->getPdo();

        if ($roomId) {
            $sql = "
                SELECT m.id, m.room_id, r.name as room_name, m.from_user_id, u.username as from_username,
                       m.body, m.created_at
                FROM chat_messages m
                JOIN chat_rooms r ON m.room_id = r.id
                JOIN users u ON m.from_user_id = u.id
                WHERE m.room_id = ? AND r.is_active = TRUE
            ";
            $params = [$roomId];
            if ($beforeId) {
                $sql .= " AND m.id < ?";
                $params[] = $beforeId;
            }
            $sql .= " ORDER BY m.id DESC LIMIT ?";
            $params[] = $queryLimit;
            $stmt = $db->prepare($sql);
            foreach ($params as $index => $value) {
                $stmt->bindValue($index + 1, $value, \PDO::PARAM_INT);
            }
            $stmt->execute();
            $rows = $stmt->fetchAll();
        } else {
            $sql = "
                SELECT m.id, m.from_user_id, u.username as from_username,
                       m.to_user_id, m.body, m.created_at
                FROM chat_messages m
                JOIN users u ON m.from_user_id = u.id
                WHERE m.room_id IS NULL
                  AND (
                    (m.from_user_id = ? AND m.to_user_id = ?)
                    OR (m.from_user_id = ? AND m.to_user_id = ?)
                  )
            ";
            $params = [$userId, $dmUserId, $dmUserId, $userId];
            if ($beforeId) {
                $sql .= " AND m.id < ?";
                $params[] = $beforeId;
            }
            $sql .= " ORDER BY m.id DESC LIMIT ?";
            $params[] = $queryLimit;
            $stmt = $db->prepare($sql);
            foreach ($params as $index => $value) {
                $stmt->bindValue($index + 1, $value, \PDO::PARAM_INT);
            }
            $stmt->execute();
            $rows = $stmt->fetchAll();
        }

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }
        $rows = array_reverse($rows);

        foreach ($rows as &$row) {
            $row['markup_html'] = \BinktermPHP\MarkdownRenderer::toHtml((string)($row['body'] ?? ''));
        }
        unset($row);

        if ($roomId && !$beforeId && !empty($_GET['entered'])) {
            // Clients pass entered=1 only on a real room switch or initial
            // load. Pagination (before_id) and background snapshot refreshes
            // (e.g. the terminal server re-fetching the active room) must not
            // log an enter event.
            $roomName = $rows[0]['room_name'] ?? null;
            ActivityTracker::track($userId, ActivityTracker::TYPE_CHAT_ROOM_ENTER, $roomId, $roomName);
        }

        echo json_encode(['messages' => $rows, 'has_more' => $hasMore]);
    });

    SimpleRouter::post('/chat/send', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('chat')) {
            http_response_code(403);
            apiError('errors.chat.feature_disabled', apiLocalizedText('errors.chat.feature_disabled', 'Chat is disabled', $user));
            return;
        }

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $input = json_decode(file_get_contents('php://input'), true);
        $roomId = isset($input['room_id']) ? (int)$input['room_id'] : null;
        $toUserId = isset($input['to_user_id']) ? (int)$input['to_user_id'] : null;
        $body = trim($input['body'] ?? '');

        if (!$userId || ($roomId && $toUserId) || (!$roomId && !$toUserId)) {
            http_response_code(400);
            apiError('errors.chat.invalid_send_target', apiLocalizedText('errors.chat.invalid_send_target', 'Invalid chat target', $user));
            return;
        }

        if ($body === '' || strlen($body) > 1000) {
            http_response_code(400);
            apiError('errors.chat.message_length_invalid', apiLocalizedText('errors.chat.message_length_invalid', 'Message must be between 1 and 1000 characters', $user));
            return;
        }

        if ($body === '/source') {
            $body = 'https://github.com/awehttam/binkterm-php';
        }
        if ($body === '/help') {
            $helpBody = 'Commands: /source - transmit the github page to chat; /kick <user> - remove user from room; /ban <user> - ban user from room';
            echo json_encode([
                'success' => true,
                'local_message' => [
                    'from_user_id' => null,
                    'from_username' => 'System',
                    'body' => $helpBody,
                    'created_at' => gmdate('Y-m-d H:i:s'),
                    'type' => 'local'
                ]
            ]);
            return;
        }

        if (preg_match('/^\\/(kick|ban)\\s+(\\S+)/i', $body, $matches)) {
            if (empty($user['is_admin'])) {
                echo json_encode([
                    'success' => true,
                    'local_message' => [
                        'from_user_id' => null,
                        'from_username' => 'System',
                        'body' => 'Admin access required for moderation commands.',
                        'created_at' => gmdate('Y-m-d H:i:s'),
                        'type' => 'local'
                    ]
                ]);
                return;
            }
            if (!$roomId) {
                echo json_encode([
                    'success' => true,
                    'local_message' => [
                        'from_user_id' => null,
                        'from_username' => 'System',
                        'body' => 'Moderation commands can only be used in rooms.',
                        'created_at' => gmdate('Y-m-d H:i:s'),
                        'type' => 'local'
                    ]
                ]);
                return;
            }

            $action = strtolower($matches[1]);
            $targetName = ltrim($matches[2], '@');

            $db = Database::getInstance()->getPdo();
            $roomStmt = $db->prepare("SELECT id FROM chat_rooms WHERE id = ? AND is_active = TRUE");
            $roomStmt->execute([$roomId]);
            if (!$roomStmt->fetch()) {
                echo json_encode([
                    'success' => true,
                    'local_message' => [
                        'from_user_id' => null,
                        'from_username' => 'System',
                        'body' => 'Chat room not found.',
                        'created_at' => gmdate('Y-m-d H:i:s'),
                        'type' => 'local'
                    ]
                ]);
                return;
            }

            $userStmt = $db->prepare("SELECT id, username FROM users WHERE LOWER(username) = LOWER(?) AND is_active = TRUE");
            $userStmt->execute([$targetName]);
            $targetUser = $userStmt->fetch();
            if (!$targetUser) {
                echo json_encode([
                    'success' => true,
                    'local_message' => [
                        'from_user_id' => null,
                        'from_username' => 'System',
                        'body' => "User '{$targetName}' not found.",
                        'created_at' => gmdate('Y-m-d H:i:s'),
                        'type' => 'local'
                    ]
                ]);
                return;
            }

            if ((int)$targetUser['id'] === (int)$userId) {
                echo json_encode([
                    'success' => true,
                    'local_message' => [
                        'from_user_id' => null,
                        'from_username' => 'System',
                        'body' => 'You cannot moderate yourself.',
                        'created_at' => gmdate('Y-m-d H:i:s'),
                        'type' => 'local'
                    ]
                ]);
                return;
            }

            // Use conditional SQL to avoid TIMESTAMPTZ type inference issues
            if ($action === 'kick') {
                // Kick = temporary 10 minute ban
                $stmt = $db->prepare("
                    INSERT INTO chat_room_bans (room_id, user_id, banned_by, reason, expires_at)
                    VALUES (?, ?, ?, ?, NOW() + INTERVAL '10 minutes')
                    ON CONFLICT (room_id, user_id)
                    DO UPDATE SET banned_by = EXCLUDED.banned_by,
                                  reason = EXCLUDED.reason,
                                  expires_at = EXCLUDED.expires_at,
                                  created_at = NOW()
                ");
                $stmt->execute([
                    $roomId,
                    (int)$targetUser['id'],
                    $user['user_id'] ?? $user['id'],
                    null
                ]);
            } else {
                // Ban = permanent (NULL expiry)
                $stmt = $db->prepare("
                    INSERT INTO chat_room_bans (room_id, user_id, banned_by, reason, expires_at)
                    VALUES (?, ?, ?, ?, NULL)
                    ON CONFLICT (room_id, user_id)
                    DO UPDATE SET banned_by = EXCLUDED.banned_by,
                                  reason = EXCLUDED.reason,
                                  expires_at = EXCLUDED.expires_at,
                                  created_at = NOW()
                ");
                $stmt->execute([
                    $roomId,
                    (int)$targetUser['id'],
                    $user['user_id'] ?? $user['id'],
                    null
                ]);
            }

            $actionLabel = $action === 'ban' ? 'banned' : 'kicked';
            echo json_encode([
                'success' => true,
                'local_message' => [
                    'from_user_id' => null,
                    'from_username' => 'System',
                    'body' => "{$targetUser['username']} has been {$actionLabel} from this room.",
                    'created_at' => gmdate('Y-m-d H:i:s'),
                    'type' => 'local'
                ]
            ]);
            return;
        }

        $db = Database::getInstance()->getPdo();

        if ($roomId) {
            getServerLogger()->debug('[CHAT SEND] user_id=' . $userId . ' room_id=' . $roomId);
            $roomStmt = $db->prepare("SELECT id FROM chat_rooms WHERE id = ? AND is_active = TRUE");
            $roomStmt->execute([$roomId]);
            if (!$roomStmt->fetch()) {
                http_response_code(404);
                apiError('errors.chat.room_not_found', apiLocalizedText('errors.chat.room_not_found', 'Chat room not found', $user));
                return;
            }

            $banStmt = $db->prepare("
                SELECT 1
                FROM chat_room_bans
                WHERE room_id = ? AND user_id = ? AND (expires_at IS NULL OR expires_at > NOW())
            ");
            $banStmt->execute([$roomId, $userId]);
            $banHit = $banStmt->fetchColumn();
            getServerLogger()->debug('[CHAT SEND] ban_hit=' . ($banHit ? '1' : '0'));
            if ($banHit) {
                http_response_code(403);
                apiError('errors.chat.user_banned', apiLocalizedText('errors.chat.user_banned', 'You are banned from this room', $user));
                return;
            }
        } else {
            $userStmt = $db->prepare("SELECT id FROM users WHERE id = ? AND is_active = TRUE");
            $userStmt->execute([$toUserId]);
            if (!$userStmt->fetch()) {
                http_response_code(404);
                apiError('errors.chat.recipient_not_found', apiLocalizedText('errors.chat.recipient_not_found', 'Recipient not found', $user));
                return;
            }
        }

        try {
            $chatService = new \BinktermPHP\Chat\ChatMessageService($db);
            $result = $chatService->sendMessage((int)$userId, $roomId, $toUserId, $body);
        } catch (\Throwable $e) {
            if ($e->getMessage() === 'Chat message insert blocked') {
                http_response_code(403);
                apiError('errors.chat.send_blocked', apiLocalizedText('errors.chat.send_blocked', 'Message could not be sent', $user));
                return;
            }
            getServerLogger()->error('[CHAT SEND] insert failed: ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.chat.send_blocked', apiLocalizedText('errors.chat.send_blocked', 'Message could not be sent', $user));
            return;
        }

        echo json_encode([
            'success'       => true,
            'message_id'    => (int)$result['id'],
            'created_at'    => $result['created_at'],
            'local_message' => [
                'id'            => (int)$result['id'],
                'type'          => $roomId ? 'room' : 'dm',
                'room_id'       => $roomId,
                'from_user_id'  => (int)$userId,
                'from_username' => $user['username'],
                'to_user_id'    => $toUserId,
                'body'          => $body,
                'markup_html'   => \BinktermPHP\MarkdownRenderer::toHtml($body),
                'created_at'    => $result['created_at'],
            ],
        ]);
    });

    SimpleRouter::post('/chat/moderate', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('chat')) {
            http_response_code(403);
            apiError('errors.chat.feature_disabled', apiLocalizedText('errors.chat.feature_disabled', 'Chat is disabled', $user));
            return;
        }

        if (empty($user['is_admin'])) {
            http_response_code(403);
            apiError('errors.chat.admin_required', apiLocalizedText('errors.chat.admin_required', 'Admin privileges are required', $user));
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $roomId = isset($input['room_id']) ? (int)$input['room_id'] : null;
        $targetUserId = isset($input['user_id']) ? (int)$input['user_id'] : null;
        $action = $input['action'] ?? '';

        if (!$roomId || !$targetUserId || !in_array($action, ['kick', 'ban'], true)) {
            http_response_code(400);
            apiError('errors.chat.invalid_moderation_request', apiLocalizedText('errors.chat.invalid_moderation_request', 'Invalid moderation request', $user));
            return;
        }

        $db = Database::getInstance()->getPdo();
        $roomStmt = $db->prepare("SELECT id FROM chat_rooms WHERE id = ?");
        $roomStmt->execute([$roomId]);
        if (!$roomStmt->fetch()) {
            http_response_code(404);
            apiError('errors.chat.room_not_found', apiLocalizedText('errors.chat.room_not_found', 'Chat room not found', $user));
            return;
        }

        $userStmt = $db->prepare("SELECT id FROM users WHERE id = ? AND is_active = TRUE");
        $userStmt->execute([$targetUserId]);
        if (!$userStmt->fetch()) {
            http_response_code(404);
            apiError('errors.chat.user_not_found', apiLocalizedText('errors.chat.user_not_found', 'User not found', $user));
            return;
        }

        // Use conditional SQL to avoid TIMESTAMPTZ type inference issues
        if ($action === 'kick') {
            // Kick = temporary 10 minute ban
            $stmt = $db->prepare("
                INSERT INTO chat_room_bans (room_id, user_id, banned_by, reason, expires_at)
                VALUES (?, ?, ?, ?, NOW() + INTERVAL '10 minutes')
                ON CONFLICT (room_id, user_id)
                DO UPDATE SET banned_by = EXCLUDED.banned_by,
                              reason = EXCLUDED.reason,
                              expires_at = EXCLUDED.expires_at,
                              created_at = NOW()
            ");
            $stmt->execute([
                $roomId,
                $targetUserId,
                $user['user_id'] ?? $user['id'],
                null
            ]);
        } else {
            // Ban = permanent (NULL expiry)
            $stmt = $db->prepare("
                INSERT INTO chat_room_bans (room_id, user_id, banned_by, reason, expires_at)
                VALUES (?, ?, ?, ?, NULL)
                ON CONFLICT (room_id, user_id)
                DO UPDATE SET banned_by = EXCLUDED.banned_by,
                              reason = EXCLUDED.reason,
                              expires_at = EXCLUDED.expires_at,
                              created_at = NOW()
            ");
            $stmt->execute([
                $roomId,
                $targetUserId,
                $user['user_id'] ?? $user['id'],
                null
            ]);
        }

        echo json_encode(['success' => true]);
    });

    SimpleRouter::get('/chat/poll', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('chat')) {
            http_response_code(403);
            apiError('errors.chat.feature_disabled', apiLocalizedText('errors.chat.feature_disabled', 'Chat is disabled', $user));
            return;
        }

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $lastId = (int)($_GET['since_id'] ?? 0);

        $db = Database::getInstance()->getPdo();
        $stmt = $db->prepare("
            SELECT m.id, m.room_id, r.name as room_name, m.from_user_id, u.username as from_username,
                   m.to_user_id, m.body, m.created_at
            FROM chat_messages m
            LEFT JOIN chat_rooms r ON m.room_id = r.id
            JOIN users u ON m.from_user_id = u.id
            WHERE m.id > ?
              AND m.from_user_id != ?
              AND (
                (m.room_id IS NOT NULL AND r.is_active = TRUE)
                OR m.to_user_id = ?
              )
            ORDER BY m.id ASC
            LIMIT 200
        ");
        $stmt->execute([$lastId, $userId, $userId]);
        $rows = $stmt->fetchAll();

        $messages = [];
        foreach ($rows as $row) {
            $messages[] = [
                'id' => (int)$row['id'],
                'type' => $row['room_id'] ? 'room' : 'dm',
                'room_id' => $row['room_id'] ? (int)$row['room_id'] : null,
                'room_name' => $row['room_name'],
                'from_user_id' => (int)$row['from_user_id'],
                'from_username' => $row['from_username'],
                'to_user_id' => $row['to_user_id'] ? (int)$row['to_user_id'] : null,
                'body' => $row['body'],
                'markup_html' => \BinktermPHP\MarkdownRenderer::toHtml((string)($row['body'] ?? '')),
                'created_at' => $row['created_at']
            ];
        }

        echo json_encode(['messages' => $messages]);
    });

    SimpleRouter::get('/chat/cursor', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('chat')) {
            http_response_code(403);
            apiError('errors.chat.feature_disabled', apiLocalizedText('errors.chat.feature_disabled', 'Chat is disabled', $user));
            return;
        }

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        if (!$userId) {
            http_response_code(400);
            apiError('errors.chat.invalid_message_query', apiLocalizedText('errors.chat.invalid_message_query', 'Invalid chat message query', $user));
            return;
        }

        $db = Database::getInstance()->getPdo();
        $stmt = $db->prepare("
            SELECT COALESCE(MAX(m.id), 0) AS max_id
            FROM chat_messages m
            LEFT JOIN chat_rooms r ON m.room_id = r.id
            WHERE m.from_user_id != ?
              AND (
                (m.room_id IS NOT NULL AND r.is_active = TRUE)
                OR m.to_user_id = ?
              )
        ");
        $stmt->execute([$userId, $userId]);
        $maxId = (int)($stmt->fetchColumn() ?: 0);

        echo json_encode(['max_id' => $maxId]);
    });

    /**
     * GET /api/stream
     *
     * Server-Sent Events back-channel. Authenticated users connect here and
     * receive real-time events (chat messages, future: notifications, etc.)
     * via Postgres LISTEN/NOTIFY on the 'binkstream' channel.
     *
     * On PHP's built-in development server (single-threaded) we skip the
     * blocking listen loop and just send a keepalive every few seconds so
     * the server stays available for other requests. The SharedWorker
     * reconnects automatically, giving reasonable dev behaviour.
     */
    /**
     * GET /api/stream
     *
     * Server-Sent Events back-channel. Each request is intentionally short-lived:
     *
     *  1. Read the client's Last-Event-ID / cursor.
     *  2. Query `sse_events` directly for any rows newer than that cursor and
     *     push them as SSE events.
     *  3. Send `event: reconnect` and close — the SharedWorker reconnects
     *     after a short pause so window expiry does not hammer the server.
     *
     * PHP is only blocked for the direct DB query plus the configured polling
     * window, and no admin-daemon round-trip is required for delivery.
     */
    SimpleRouter::get('/stream', function() {
        $user = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

        // Release the session lock immediately. index.php calls session_start()
        // for every request; holding it open for the duration of a long-polling
        // SSE connection blocks all subsequent requests from the same browser
        // (they all queue on session_start() waiting for the lock).
        session_write_close();

        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache, no-transform');
        header('X-Accel-Buffering: no'); // nginx: disable proxy buffering

        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        ob_implicit_flush(true);
        ignore_user_abort(true);

        // Prefer the standard Last-Event-ID header; fall back to the cursor
        // query param sent by the SharedWorker when it creates a new EventSource
        // instance (new instances always start with lastEventId="" so the header
        // is never sent — the worker captures the old id and passes it in the URL).
        $lastEventId = (int)($_SERVER['HTTP_LAST_EVENT_ID'] ?? $_GET['cursor'] ?? 0);
        $isDevServer = (php_sapi_name() === 'cli-server');
        $isAdmin     = !empty($user['is_admin']);

        $db = \BinktermPHP\Database::getInstance()->getPdo();
        $streamService = new \BinktermPHP\Realtime\StreamService($db);

        // Prime proxy/filter buffers so the first real SSE event is not held
        // waiting for Apache to accumulate a larger brigade.
        echo ':' . str_repeat(' ', 2048) . "\n\n";
        flush();

        // Tell the client how long to wait before reconnecting after a close.
        // On the built-in dev server (window=0) we close immediately, so use a
        // longer retry to reduce reconnect churn on the single-threaded server.
        // On production the long-lived window keeps the connection open so the
        // retry value is only used after an unexpected disconnect.
        echo "retry: 2500\n\n";

        // Only first-connect (cursor=0) should anchor to the current max id.
        // On reconnect, advancing lastEventId before catch-up delivery risks
        // skipping backlog if the connection dies mid-batch.
        $anchorId = $streamService->getAnchorCursor($lastEventId);
        echo "id: {$anchorId}\n";
        echo "event: connected\n";
        echo "data: " . json_encode($streamService->getConnectedPayload($user, $anchorId)) . "\n\n";

        /**
         * Fetch and emit sse_events with id > $fromId for this user.
         * Updates $lastEventId (passed by reference) to the highest id emitted.
         *
         * Targeting rules (enforced by columns on sse_events, not by JOINs):
         *   user_id IS NULL  → broadcast to all authenticated users
         *   user_id = X      → deliver only to user X
         *   admin_only = TRUE → deliver only to admins
         *
         * The payload is stored fat (all display fields included at insert time)
         * so new event types are delivered automatically without modifying this
         * query — just insert a row with the correct user_id/admin_only flags.
         */
        $deliverEvents = function(int $fromId) use ($streamService, $user, &$lastEventId): void {
            $emitted = 0;
            foreach ($streamService->fetchEventsSince($user, $fromId) as $event) {
                echo "id: " . $event['id'] . "\n";
                echo "event: " . $event['event'] . "\n";
                echo "data: " . $event['data'] . "\n\n";
                $lastEventId = (int)$event['id'];
                $emitted++;

                // Large catch-up bursts are where Apache most often coalesces
                // output. Flush progressively instead of waiting for the full
                // LIMIT 200 batch to finish.
                if (($emitted % 10) === 0) {
                    flush();
                }
            }

            if ($emitted > 0) {
                flush();
            }
        };

        // On reconnect, deliver any events missed since the client's last cursor.
        // On first connect ($lastEventId=0) skip delivery — the connected event
        // already anchored the cursor at the current max and loadMessages()
        // handles the initial message load.
        if ($lastEventId > 0) {
            $deliverEvents($lastEventId);
        }

        // ── Long-lived window loop ────────────────────────────────────────────
        //
        // Hold the PHP-FPM worker for SSE_WINDOW_SECONDS, polling
        // sse_events every 200 ms. Events are delivered as they arrive; the
        // connection stays open for the full window rather than closing after
        // the first batch. A keepalive comment is sent every 15 seconds so that
        // reverse proxies do not timeout the idle connection and so that client
        // disconnects are detected within ~15 seconds via connection_aborted().
        //
        // On the PHP built-in dev server (single-threaded) the window is 0 so
        // the loop body never runs and the worker is released immediately.
        //
        // Interim Apache mitigation: unless the sysop explicitly sets
        // SSE_WINDOW_SECONDS, default to a short 2-second window only when
        // the app is running behind Apache and BINKSTREAM_TRANSPORT_MODE=auto.
        // This preserves the SSE interface while reducing how long Apache can
        // buffer a single response before the connection closes.
        $windowSeconds     = $streamService->resolveWindowSeconds($isDevServer);
        $pollSleep         = 200000; // 200 ms
        $deadline          = microtime(true) + $windowSeconds;
        $lastHeartbeat     = microtime(true);
        $heartbeatInterval = 15; // seconds between keepalive comments

        while (microtime(true) < $deadline && !connection_aborted()) {
            $maxId = $streamService->getMaxSseId();
            if ($maxId > $lastEventId) {
                $deliverEvents($lastEventId);
                flush();
            }

            if (microtime(true) - $lastHeartbeat >= $heartbeatInterval) {
                echo ": keepalive\n\n";
                flush();
                $lastHeartbeat = microtime(true);
            }

            usleep($pollSleep);
        }

        // On the dev server the window is 0 so we close immediately. Don't send
        // the reconnect event — let the worker hit the error/CLOSED path, which
        // uses scheduleReconnect() and respects MIN_BACKOFF (1 s). Sending
        // reconnect here would trigger an immediate no-delay reconnect loop.
        if (!$isDevServer) {
            echo "event: reconnect\ndata: {}\n\n";
        }
    });

    SimpleRouter::post('/stream', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            apiError(
                'errors.realtime.invalid_payload',
                apiLocalizedText('errors.realtime.invalid_payload', 'Invalid realtime command payload', $user),
                400
            );
            return;
        }

        $command = strtolower(trim((string)($input['command'] ?? '')));
        $payload = $input['payload'] ?? [];
        if ($command === '' || !is_array($payload)) {
            apiError(
                'errors.realtime.invalid_payload',
                apiLocalizedText('errors.realtime.invalid_payload', 'Invalid realtime command payload', $user),
                400
            );
            return;
        }

        try {
            $db = Database::getInstance()->getPdo();
            $result = (new \BinktermPHP\Realtime\CommandDispatcher($db))->dispatch($user, $command, $payload);
            echo json_encode($result);
        } catch (\RuntimeException $e) {
            apiError(
                'errors.realtime.unknown_command',
                apiLocalizedText('errors.realtime.unknown_command', 'Unknown realtime command', $user),
                400
            );
        }
    });

    SimpleRouter::get('/echoareas/recent', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $isAdmin = !empty($user['is_admin']);
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $limit = min(50, max(1, (int)($_GET['limit'] ?? 8)));

        $db = Database::getInstance()->getPdo();
        $sysopFilter = $isAdmin ? "" : " AND COALESCE(is_sysop_only, FALSE) = FALSE";

        $stmt = $db->prepare("
            SELECT id, tag, domain, description, created_at
            FROM echoareas
            WHERE is_active = TRUE
              AND created_at >= NOW() - INTERVAL '30 days'
              {$sysopFilter}
            ORDER BY created_at DESC, tag ASC
            LIMIT :limit OFFSET :offset
        ");
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $areas = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['areas' => $areas]);
    });

    SimpleRouter::get('/echoareas', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $filter = $_GET['filter'] ?? 'active';
        $subscribedOnly = $_GET['subscribed_only'] ?? 'false';
        $isAdmin = !empty($user['is_admin']);
        // Handle both 'user_id' and 'id' field names for compatibility
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        $db = Database::getInstance()->getPdo();
        $messageHandler = new MessageHandler();
        $ignoreFilter = $messageHandler->buildEchomailIgnoreFilter($userId, 'em');
        $moderationFilter = $messageHandler->buildModerationVisibilityFilter($userId, 'em');

        // Query with cached last-post columns and one live subquery for user-visible message counts.
        // e.message_count is the raw area total; sidebar counts must match the message list filters.
        // last_posts (was: DISTINCT ON full scan + external sort) is replaced by e.last_post_* columns.
        $sql = "SELECT
                    e.id,
                    e.tag,
                    e.description,
                    e.moderator,
                    e.uplink_address,
                    e.posting_name_policy,
                    e.missing_chrs_charset,
                    e.color,
                    e.is_active,
                    e.created_at,
                    e.domain,
                    e.is_local,
                    e.is_sysop_only,
                    COALESCE(visible_counts.message_count, 0) as message_count,
                    COALESCE(visible_counts.unread_count, 0) as unread_count,
                    COALESCE(sub_counts.subscriber_count, 0) as subscriber_count,
                    e.last_post_subject as last_subject,
                    e.last_post_author  as last_author,
                    e.last_post_date    as last_date,
                    e.allow_media,
                    ues_my.is_active as subscribed
                FROM echoareas e";

        // Add subscription filtering if requested
        if ($subscribedOnly === 'true') {
            $sql .= " INNER JOIN user_echoarea_subscriptions ues ON e.id = ues.echoarea_id AND ues.user_id = ? AND ues.is_active = TRUE";
            $params = [$userId];
        } else {
            $params = [];
        }

        $sql .= " LEFT JOIN (
                    SELECT
                        em.echoarea_id,
                        COUNT(*) as message_count,
                        COUNT(*) FILTER (WHERE mrs.read_at IS NULL) as unread_count
                    FROM echomail em
                    LEFT JOIN message_read_status mrs ON (mrs.message_id = em.id AND mrs.message_type = 'echomail' AND mrs.user_id = ?)
                    WHERE (em.date_written IS NULL OR em.date_written <= (NOW() AT TIME ZONE 'UTC')){$ignoreFilter['sql']}{$moderationFilter['sql']}
                    GROUP BY em.echoarea_id
                ) visible_counts ON e.id = visible_counts.echoarea_id
                LEFT JOIN (
                    SELECT echoarea_id, COUNT(*) as subscriber_count
                    FROM user_echoarea_subscriptions
                    WHERE is_active = TRUE
                    GROUP BY echoarea_id
                ) sub_counts ON e.id = sub_counts.echoarea_id
                LEFT JOIN user_echoarea_subscriptions ues_my ON e.id = ues_my.echoarea_id AND ues_my.user_id = ? AND ues_my.is_active = TRUE";

        $params[] = $userId;
        foreach ($ignoreFilter['params'] as $param) {
            $params[] = $param;
        }
        foreach ($moderationFilter['params'] as $param) {
            $params[] = $param;
        }
        $params[] = $userId; // for ues_my subscription status JOIN

        if ($subscribedOnly === 'true') {
            // For subscribed only, we already have the JOIN, just need to add WHERE conditions
            $conditions = [];
            if (!$isAdmin) {
                $conditions[] = "COALESCE(e.is_sysop_only, FALSE) = FALSE";
            }
            if ($filter === 'active') {
                $conditions[] = "e.is_active = TRUE";
            } elseif ($filter === 'inactive') {
                $conditions[] = "e.is_active = FALSE";
            }
            if (!empty($conditions)) {
                $sql .= " WHERE " . implode(' AND ', $conditions);
            }
        } else {
            // Standard filtering
            $conditions = [];
            if (!$isAdmin) {
                $conditions[] = "COALESCE(e.is_sysop_only, FALSE) = FALSE";
            }
            if ($filter === 'active') {
                $conditions[] = "e.is_active = TRUE";
            } elseif ($filter === 'inactive') {
                $conditions[] = "e.is_active = FALSE";
            }
            if (!empty($conditions)) {
                $sql .= " WHERE " . implode(' AND ', $conditions);
            }
        }
        // 'all' filter shows everything

        // Order: Local first, then LovlyNet domain, then others, all sorted by tag
        $sql .= " ORDER BY
            CASE
                WHEN COALESCE(e.is_local, FALSE) = TRUE THEN 0
                WHEN LOWER(e.domain) = 'lovlynet' THEN 1
                ELSE 2
            END,
            e.tag";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $echoareas = $stmt->fetchAll();

        $binkpConfig = null;
        try {
            $binkpConfig = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();
        } catch (\Throwable $e) {
            $binkpConfig = null;
        }

        foreach ($echoareas as &$echoarea) {
            $echoPolicy = strtolower(trim((string)($echoarea['posting_name_policy'] ?? '')));
            if (in_array($echoPolicy, ['real_name', 'username'], true)) {
                $echoarea['effective_posting_name_policy'] = $echoPolicy;
            } else {
                $resolvedPolicy = 'real_name';
                $domain = trim((string)($echoarea['domain'] ?? ''));
                if ($domain !== '' && $binkpConfig !== null) {
                    try {
                        $resolvedPolicy = $binkpConfig->getPostingNamePolicyForDomain($domain);
                    } catch (\Throwable $e) {
                        $resolvedPolicy = 'real_name';
                    }
                }

                $echoarea['effective_posting_name_policy'] = in_array($resolvedPolicy, ['real_name', 'username'], true)
                    ? $resolvedPolicy
                    : 'real_name';
            }
        }
        unset($echoarea);

        $lovlyNetTags = [];
        foreach ($echoareas as $echoarea) {
            if (strcasecmp(trim((string)($echoarea['domain'] ?? '')), 'lovlynet') !== 0) {
                continue;
            }

            $tag = strtoupper(trim((string)($echoarea['tag'] ?? '')));
            if ($tag !== '') {
                $lovlyNetTags[] = $tag;
            }
        }
        $lovlyNetTags = array_values(array_unique($lovlyNetTags));
        $lovlyNetMetadataByTag = [];

        if ($lovlyNetTags !== []) {
            try {
                $lovlyNetClient = new \BinktermPHP\LovlyNetClient();
                if ($lovlyNetClient->isConfigured()) {
                    $lovlyNetAreas = $lovlyNetClient->getAreas();
                    if (!empty($lovlyNetAreas['success'])) {
                        foreach (($lovlyNetAreas['echoareas'] ?? []) as $remoteArea) {
                            $remoteTag = strtoupper(trim((string)($remoteArea['tag'] ?? '')));
                            if ($remoteTag === '' || !in_array($remoteTag, $lovlyNetTags, true)) {
                                continue;
                            }

                            $metadata = $remoteArea['metadata'] ?? [];
                            $lovlyNetMetadataByTag[$remoteTag] = is_array($metadata) ? $metadata : [];
                        }
                    }
                }
            } catch (\Throwable $e) {
                $lovlyNetMetadataByTag = [];
            }
        }

        foreach ($echoareas as &$echoarea) {
            $echoarea['lovlynet_metadata'] = [];
            $echoarea['lovlynet_setting_issues'] = [];
            $echoarea['lovlynet_has_setting_issues'] = false;

            if (strcasecmp(trim((string)($echoarea['domain'] ?? '')), 'lovlynet') !== 0) {
                continue;
            }

            $tag = strtoupper(trim((string)($echoarea['tag'] ?? '')));
            $metadata = $lovlyNetMetadataByTag[$tag] ?? [];
            $issues = [];

            if (array_key_exists('sysop_only', $metadata)) {
                $recommendedSysopOnly = filter_var($metadata['sysop_only'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                $actualSysopOnly = !empty($echoarea['is_sysop_only']);
                if ($recommendedSysopOnly !== null && $recommendedSysopOnly !== $actualSysopOnly) {
                    $issues[] = [
                        'setting' => 'sysop_only',
                        'recommended' => $recommendedSysopOnly,
                        'actual' => $actualSysopOnly,
                    ];
                }
            }

            $echoarea['lovlynet_metadata'] = $metadata;
            $echoarea['lovlynet_setting_issues'] = $issues;
            $echoarea['lovlynet_has_setting_issues'] = $issues !== [];
        }
        unset($echoarea);

        // Annotate each echoarea with the interest IDs it belongs to (when feature is enabled).
        if (\BinktermPHP\Config::env('ENABLE_INTERESTS', 'true') === 'true') {
            $im  = new \BinktermPHP\InterestManager();
            $map = $im->getEchoareaInterestMap();
            foreach ($echoareas as &$echoarea) {
                $echoarea['interest_ids'] = $map[(int)$echoarea['id']] ?? [];
            }
            unset($echoarea);
        }

        echo json_encode(['echoareas' => $echoareas]);
    });

    // Echoarea bulk mark-as-read endpoint - must come before parameterized routes
    SimpleRouter::post('/echoareas/mark-read', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $echoareaIds = $input['echoareaIds'] ?? [];

        if (empty($echoareaIds) || !is_array($echoareaIds)) {
            http_response_code(400);
            apiError('errors.echoareas.bulk_mark_read.invalid_input', apiLocalizedText('errors.echoareas.bulk_mark_read.invalid_input', 'A non-empty echo area ID list is required', $user));
            return;
        }

        $isAdmin = !empty($user['is_admin']);
        $userId = (int)($user['user_id'] ?? $user['id']);
        $intIds = array_values(array_unique(array_filter(array_map('intval', $echoareaIds), fn($id) => $id > 0)));

        if (empty($intIds)) {
            http_response_code(400);
            apiError('errors.echoareas.bulk_mark_read.invalid_input', apiLocalizedText('errors.echoareas.bulk_mark_read.invalid_input', 'A non-empty echo area ID list is required', $user));
            return;
        }

        $db = Database::getInstance()->getPdo();
        $messageHandler = new MessageHandler();
        $ignoreFilter = $messageHandler->buildEchomailIgnoreFilter($userId, 'em');
        $moderationFilter = $messageHandler->buildModerationVisibilityFilter($userId, 'em');
        $placeholders = implode(',', array_fill(0, count($intIds), '?'));
        $marked = 0;

        try {
            $db->beginTransaction();

            $stmt = $db->prepare("
                INSERT INTO message_read_status (user_id, message_id, message_type, read_at)
                SELECT ?, em.id, 'echomail', NOW()
                FROM echomail em
                JOIN echoareas ea ON ea.id = em.echoarea_id AND ea.is_active = TRUE
                LEFT JOIN message_read_status mrs ON (mrs.message_id = em.id AND mrs.message_type = 'echomail' AND mrs.user_id = ?)
                WHERE em.echoarea_id IN ($placeholders)
                  AND mrs.id IS NULL
                  AND (? = 'true' OR COALESCE(ea.is_sysop_only, FALSE) = FALSE)
                  AND (em.date_written IS NULL OR em.date_written <= (NOW() AT TIME ZONE 'UTC')){$ignoreFilter['sql']}{$moderationFilter['sql']}
            ");
            $params = array_merge(
                [$userId, $userId],
                $intIds,
                [$isAdmin ? 'true' : 'false'],
                $ignoreFilter['params'],
                $moderationFilter['params']
            );
            $stmt->execute($params);
            $marked = $stmt->rowCount();

            // Advance the dashboard badge watermark for each affected echoarea.
            $wmStmt = $db->prepare("
                WITH area_maxes AS (
                    SELECT echoarea_id, MAX(id) AS max_id
                    FROM echomail
                    WHERE echoarea_id IN ($placeholders)
                    GROUP BY echoarea_id
                )
                UPDATE user_echoarea_subscriptions ues
                SET last_read_id = am.max_id
                FROM area_maxes am
                WHERE ues.user_id = ?
                  AND ues.echoarea_id = am.echoarea_id
                  AND ues.is_active = TRUE
                  AND (ues.last_read_id IS NULL OR ues.last_read_id < am.max_id)
            ");
            $wmStmt->execute(array_merge($intIds, [$userId]));

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            getServerLogger()->error('[echoarea bulk read] Failed to persist read status: ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.echoareas.bulk_mark_read.failed', apiLocalizedText('errors.echoareas.bulk_mark_read.failed', 'Failed to mark echo areas as read', $user));
            return;
        }

        try {
            // Notify other tabs of the same user via BinkStream.
            // Notification delivery is best-effort and should not fail the read action.
            \BinktermPHP\Realtime\BinkStream::emit($db, 'message_read', [
                'echoarea_ids' => $intIds,
                'message_type' => 'echomail',
            ], $userId);
        } catch (\Throwable $e) {
            getServerLogger()->warning('[echoarea bulk read] SSE notification failed after read status persisted: ' . $e->getMessage());
        }

        echo json_encode([
            'success' => true,
            'message_code' => 'ui.echolist.bulk_mark_read_success',
            'message_params' => ['count' => count($intIds)],
            'marked' => $marked,
            'areas' => count($intIds)
        ]);
    });

    SimpleRouter::get('/echoareas/{id}', function($id) {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('errors.echoareas.admin_required', apiLocalizedText('errors.echoareas.admin_required', 'Admin privileges are required', $user));
            return;
        }

        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();
        $stmt = $db->prepare("SELECT * FROM echoareas WHERE id = ?");
        $stmt->execute([$id]);
        $echoarea = $stmt->fetch();

        if ($echoarea) {
            $echoarea['lovlynet_metadata'] = [];
            $echoarea['lovlynet_setting_issues'] = [];
            $echoarea['lovlynet_has_setting_issues'] = false;
            $echoarea['description_mismatch'] = false;

            if (strcasecmp(trim((string)($echoarea['domain'] ?? '')), 'lovlynet') === 0) {
                try {
                    $lovlyNetClient = new \BinktermPHP\LovlyNetClient();
                    if ($lovlyNetClient->isConfigured()) {
                        $lovlyNetAreas = $lovlyNetClient->getAreas();
                        if (!empty($lovlyNetAreas['success'])) {
                            foreach (($lovlyNetAreas['echoareas'] ?? []) as $remoteArea) {
                                if (strcasecmp(trim((string)($remoteArea['tag'] ?? '')), trim((string)($echoarea['tag'] ?? ''))) !== 0) {
                                    continue;
                                }

                                $metadata = $remoteArea['metadata'] ?? [];
                                $issues = [];
                                $recommendedSysopOnly = array_key_exists('sysop_only', $metadata)
                                    ? filter_var($metadata['sysop_only'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                                    : null;
                                $actualSysopOnly = !empty($echoarea['is_sysop_only']);

                                if ($recommendedSysopOnly !== null && $recommendedSysopOnly !== $actualSysopOnly) {
                                    $issues[] = [
                                        'setting' => 'sysop_only',
                                        'recommended' => $recommendedSysopOnly,
                                        'actual' => $actualSysopOnly,
                                    ];
                                }

                                $echoarea['lovlynet_metadata'] = is_array($metadata) ? $metadata : [];
                                $echoarea['lovlynet_setting_issues'] = $issues;
                                $echoarea['lovlynet_has_setting_issues'] = $issues !== [];

                                $remoteDescription = trim((string)($remoteArea['description'] ?? ''));
                                $localDescription = trim((string)($echoarea['description'] ?? ''));
                                $echoarea['description_mismatch'] = $remoteDescription !== '' && $remoteDescription !== $localDescription;
                                break;
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    // Leave LovlyNet sync metadata empty when the remote lookup fails.
                }
            }

            echo json_encode(['echoarea' => $echoarea]);
        } else {
            http_response_code(404);
            apiError('errors.echoareas.not_found', apiLocalizedText('errors.echoareas.not_found', 'Echo area not found', $user));
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::post('/echoareas', function() {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('errors.echoareas.admin_required', apiLocalizedText('errors.echoareas.admin_required', 'Admin privileges are required', $user));
            return;
        }

        header('Content-Type: application/json');

        try {
            $input = json_decode(file_get_contents('php://input'), true);

            $tag = strtoupper(trim($input['tag'] ?? ''));
            $description = trim($input['description'] ?? '');
            $moderator = trim($input['moderator'] ?? '') ?: null;
            $uplinkAddress = trim($input['uplink_address'] ?? '') ?: null;
            $color = $input['color'] ?? '#28a745';
            $isActive = !empty($input['is_active']);
            $isLocal = !empty($input['is_local']);
            $isSysopOnly = !empty($input['is_sysop_only']);
            $geminiPublic = !empty($input['gemini_public']);
            $domain = trim($input['domain'] ?? '');
            $postingNamePolicy = strtolower(trim((string)($input['posting_name_policy'] ?? '')));
            $artFormatHint = strtolower(trim((string)($input['art_format_hint'] ?? '')));
            $missingChrsCharsetInput = trim((string)($input['missing_chrs_charset'] ?? ''));
            if ($missingChrsCharsetInput === '' || strtolower($missingChrsCharsetInput) === 'inherit') {
                $missingChrsCharsetInput = '';
            }
            $missingChrsCharset = \BinktermPHP\MessageCharsetConverter::normalizeSupportedCharset($missingChrsCharsetInput);
            $allowMediaInput = $input['allow_media'] ?? 'inherit';
            $allowMedia = match((string)$allowMediaInput) {
                'allow', 'true' => 'true',
                'deny', 'false' => 'false',
                default => null,
            };

            if ($postingNamePolicy === '' || $postingNamePolicy === 'inherit') {
                $postingNamePolicy = null;
            } elseif (!in_array($postingNamePolicy, ['real_name', 'username'], true)) {
                throw new \Exception('Invalid posting name policy');
            }

            if ($artFormatHint === '' || $artFormatHint === 'auto' || $artFormatHint === 'inherit') {
                $artFormatHint = null;
            } elseif (!in_array($artFormatHint, ['ansi', 'amiga_ansi', 'petscii'], true)) {
                throw new \Exception('Invalid art format hint');
            }

            if ($missingChrsCharsetInput !== '' && $missingChrsCharset === null) {
                throw new \Exception('Invalid missing CHRS charset');
            }

            if (empty($tag) || empty($description)) {
                throw new \Exception('Tag and description are required');
            }

            if (!\BinktermPHP\EchoareaManager::isValidTag($tag)) {
                throw new \Exception('Invalid tag format. Use only letters, numbers, dots, underscores, hyphens, apostrophes, ampersands, exclamation marks, and percent signs');
            }

            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                throw new \Exception('Invalid color format');
            }

            if ($domain !== '' && !(new \BinktermPHP\NetworkManager())->exists($domain)) {
                throw new \Exception('Unknown network domain');
            }

            $db = Database::getInstance()->getPdo();

            $stmt = $db->prepare("
                INSERT INTO echoareas (tag, description, moderator, uplink_address, posting_name_policy, art_format_hint, missing_chrs_charset, color, is_active, is_local, is_sysop_only, domain, gemini_public, allow_media)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $result = $stmt->execute([$tag, $description, $moderator, $uplinkAddress, $postingNamePolicy, $artFormatHint, $missingChrsCharset, $color, $isActive ? 'true' : 'false', $isLocal ? 'true' : 'false', $isSysopOnly ? 'true' : 'false', $domain, $geminiPublic ? 'true' : 'false', $allowMedia]);

            if ($result) {
                echo json_encode([
                    'success' => true,
                    'id' => $db->lastInsertId(),
                    'message_code' => 'ui.echoareas.created_success'
                ]);
            } else {
                throw new \Exception('Failed to create echo area');
            }
        } catch (\Exception $e) {
            http_response_code(400);
            $message = $e->getMessage();
            if ($message === 'Invalid posting name policy') {
                apiError('errors.echoareas.invalid_posting_name_policy', apiLocalizedText('errors.echoareas.invalid_posting_name_policy', 'Invalid posting name policy', $user));
            } elseif ($message === 'Invalid art format hint') {
                apiError('errors.echoareas.invalid_art_format_hint', apiLocalizedText('errors.echoareas.invalid_art_format_hint', 'Invalid art format hint', $user));
            } elseif ($message === 'Invalid missing CHRS charset') {
                apiError('errors.echoareas.invalid_missing_chrs_charset', apiLocalizedText('errors.echoareas.invalid_missing_chrs_charset', 'Invalid missing CHRS charset', $user));
            } elseif ($message === 'Tag and description are required') {
                apiError('errors.echoareas.tag_description_required', apiLocalizedText('errors.echoareas.tag_description_required', 'Tag and description are required', $user));
            } elseif (str_starts_with($message, 'Invalid tag format')) {
                apiError('errors.echoareas.invalid_tag_format', apiLocalizedText('errors.echoareas.invalid_tag_format', 'Invalid tag format', $user));
            } elseif ($message === 'Invalid color format') {
                apiError('errors.echoareas.invalid_color_format', apiLocalizedText('errors.echoareas.invalid_color_format', 'Invalid color format', $user));
            } elseif ($message === 'Unknown network domain') {
                apiError('errors.echoareas.unknown_domain', apiLocalizedText('errors.echoareas.unknown_domain', 'Select a configured network domain', $user));
            } elseif ($e instanceof \PDOException && $e->getCode() === '23505') {
                apiError('errors.echoareas.tag_already_exists', apiLocalizedText('errors.echoareas.tag_already_exists', 'An echo area with that tag already exists', $user));
            } else {
                apiError('errors.echoareas.create_failed', apiLocalizedText('errors.echoareas.create_failed', 'Failed to create echo area', $user));
            }
        }
    });

    SimpleRouter::put('/echoareas/{id}', function($id) {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('errors.echoareas.admin_required', apiLocalizedText('errors.echoareas.admin_required', 'Admin privileges are required', $user));
            return;
        }

        header('Content-Type: application/json');

        try {
            $input = json_decode(file_get_contents('php://input'), true);

            $tag = strtoupper(trim($input['tag'] ?? ''));
            $description = trim($input['description'] ?? '');
            $moderator = trim($input['moderator'] ?? '') ?: null;
            $uplinkAddress = trim($input['uplink_address'] ?? '') ?: null;
            $color = $input['color'] ?? '#28a745';
            $isActive = !empty($input['is_active']);
            $isLocal = !empty($input['is_local']);
            $isSysopOnly = !empty($input['is_sysop_only']);
            $geminiPublic = !empty($input['gemini_public']);
            $domain = trim($input['domain'] ?? '');
            $postingNamePolicy = strtolower(trim((string)($input['posting_name_policy'] ?? '')));
            $artFormatHint = strtolower(trim((string)($input['art_format_hint'] ?? '')));
            $missingChrsCharsetInput = trim((string)($input['missing_chrs_charset'] ?? ''));
            if ($missingChrsCharsetInput === '' || strtolower($missingChrsCharsetInput) === 'inherit') {
                $missingChrsCharsetInput = '';
            }
            $missingChrsCharset = \BinktermPHP\MessageCharsetConverter::normalizeSupportedCharset($missingChrsCharsetInput);
            $allowMediaInput = $input['allow_media'] ?? 'inherit';
            $allowMedia = match((string)$allowMediaInput) {
                'allow', 'true' => 'true',
                'deny', 'false' => 'false',
                default => null,
            };

            if ($postingNamePolicy === '' || $postingNamePolicy === 'inherit') {
                $postingNamePolicy = null;
            } elseif (!in_array($postingNamePolicy, ['real_name', 'username'], true)) {
                throw new \Exception('Invalid posting name policy');
            }

            if ($artFormatHint === '' || $artFormatHint === 'auto' || $artFormatHint === 'inherit') {
                $artFormatHint = null;
            } elseif (!in_array($artFormatHint, ['ansi', 'amiga_ansi', 'petscii'], true)) {
                throw new \Exception('Invalid art format hint');
            }

            if ($missingChrsCharsetInput !== '' && $missingChrsCharset === null) {
                throw new \Exception('Invalid missing CHRS charset');
            }

            if (empty($tag) || empty($description)) {
                throw new \Exception('Tag and description are required');
            }

            if (!\BinktermPHP\EchoareaManager::isValidTag($tag)) {
                throw new \Exception('Invalid tag format. Use only letters, numbers, dots, underscores, hyphens, apostrophes, ampersands, exclamation marks, and percent signs');
            }

            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                throw new \Exception('Invalid color format');
            }

            if ($domain !== '' && !(new \BinktermPHP\NetworkManager())->exists($domain)) {
                throw new \Exception('Unknown network domain');
            }

            $db = Database::getInstance()->getPdo();

            $stmt = $db->prepare("
                UPDATE echoareas
                SET tag = ?, description = ?, moderator = ?, uplink_address = ?, posting_name_policy = ?, art_format_hint = ?, missing_chrs_charset = ?, color = ?, is_active = ?, is_local = ?, is_sysop_only = ?, domain = ?, gemini_public = ?, allow_media = ?
                WHERE id = ?
            ");

            $result = $stmt->execute([$tag, $description, $moderator, $uplinkAddress, $postingNamePolicy, $artFormatHint, $missingChrsCharset, $color, $isActive ? 'true' : 'false', $isLocal ? 'true' : 'false', $isSysopOnly ? 'true' : 'false', $domain, $geminiPublic ? 'true' : 'false', $allowMedia, $id]);

            if ($result && $stmt->rowCount() > 0) {
                echo json_encode([
                    'success' => true,
                    'message_code' => 'ui.echoareas.updated_success'
                ]);
            } else {
                throw new \Exception('Echo area not found or no changes made');
            }
        } catch (\Exception $e) {
            http_response_code(400);
            $message = $e->getMessage();
            if ($message === 'Invalid posting name policy') {
                apiError('errors.echoareas.invalid_posting_name_policy', apiLocalizedText('errors.echoareas.invalid_posting_name_policy', 'Invalid posting name policy', $user));
            } elseif ($message === 'Invalid art format hint') {
                apiError('errors.echoareas.invalid_art_format_hint', apiLocalizedText('errors.echoareas.invalid_art_format_hint', 'Invalid art format hint', $user));
            } elseif ($message === 'Invalid missing CHRS charset') {
                apiError('errors.echoareas.invalid_missing_chrs_charset', apiLocalizedText('errors.echoareas.invalid_missing_chrs_charset', 'Invalid missing CHRS charset', $user));
            } elseif ($message === 'Tag and description are required') {
                apiError('errors.echoareas.tag_description_required', apiLocalizedText('errors.echoareas.tag_description_required', 'Tag and description are required', $user));
            } elseif (str_starts_with($message, 'Invalid tag format')) {
                apiError('errors.echoareas.invalid_tag_format', apiLocalizedText('errors.echoareas.invalid_tag_format', 'Invalid tag format', $user));
            } elseif ($message === 'Invalid color format') {
                apiError('errors.echoareas.invalid_color_format', apiLocalizedText('errors.echoareas.invalid_color_format', 'Invalid color format', $user));
            } elseif ($message === 'Unknown network domain') {
                apiError('errors.echoareas.unknown_domain', apiLocalizedText('errors.echoareas.unknown_domain', 'Select a configured network domain', $user));
            } elseif ($message === 'Echo area not found or no changes made') {
                apiError('errors.echoareas.not_found_or_unchanged', apiLocalizedText('errors.echoareas.not_found_or_unchanged', 'Echo area not found or no changes made', $user));
            } elseif ($e instanceof \PDOException && $e->getCode() === '23505') {
                apiError('errors.echoareas.tag_already_exists', apiLocalizedText('errors.echoareas.tag_already_exists', 'An echo area with that tag already exists', $user));
            } else {
                apiError('errors.echoareas.update_failed', apiLocalizedText('errors.echoareas.update_failed', 'Failed to update echo area', $user));
            }
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::delete('/echoareas/{id}', function($id) {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('errors.echoareas.admin_required', apiLocalizedText('errors.echoareas.admin_required', 'Admin privileges are required', $user));
            return;
        }

        header('Content-Type: application/json');

        try {
            $db = Database::getInstance()->getPdo();
            $payload = json_decode(file_get_contents('php://input'), true);
            if (!is_array($payload)) {
                $payload = [];
            }

            $messageAction = isset($payload['message_action']) ? trim((string)$payload['message_action']) : '';
            $targetEchoareaId = isset($payload['target_echoarea_id']) ? (int)$payload['target_echoarea_id'] : 0;

            $db->beginTransaction();

            $echoareaStmt = $db->prepare("SELECT id FROM echoareas WHERE id = ?");
            $echoareaStmt->execute([$id]);
            if (!$echoareaStmt->fetch(\PDO::FETCH_ASSOC)) {
                throw new \Exception('Echo area not found');
            }

            $countStmt = $db->prepare("SELECT COUNT(*) FROM echomail WHERE echoarea_id = ?");
            $countStmt->execute([$id]);
            $messageCount = (int)$countStmt->fetchColumn();

            if ($messageCount > 0) {
                if ($messageAction === '') {
                    throw new \Exception('Delete action required');
                }

                if (!in_array($messageAction, ['delete_messages', 'move_messages'], true)) {
                    throw new \Exception('Invalid delete action');
                }

                if ($messageAction === 'move_messages') {
                    if ($targetEchoareaId <= 0) {
                        throw new \Exception('Move target required');
                    }

                    if ($targetEchoareaId === (int)$id) {
                        throw new \Exception('Move target invalid');
                    }

                    $targetStmt = $db->prepare("SELECT id FROM echoareas WHERE id = ?");
                    $targetStmt->execute([$targetEchoareaId]);
                    if (!$targetStmt->fetch(\PDO::FETCH_ASSOC)) {
                        throw new \Exception('Move target invalid');
                    }

                    $moveStmt = $db->prepare("UPDATE echomail SET echoarea_id = ? WHERE echoarea_id = ?");
                    $moveStmt->execute([$targetEchoareaId, $id]);

                    $targetCountStmt = $db->prepare("SELECT COUNT(*) FROM echomail WHERE echoarea_id = ?");
                    $targetCountStmt->execute([$targetEchoareaId]);
                    $updateCountStmt = $db->prepare("UPDATE echoareas SET message_count = ? WHERE id = ?");
                    $updateCountStmt->execute([(int)$targetCountStmt->fetchColumn(), $targetEchoareaId]);
                } else {
                    $messageIdsStmt = $db->prepare("SELECT id FROM echomail WHERE echoarea_id = ?");
                    $messageIdsStmt->execute([$id]);
                    $messageIds = array_map('intval', $messageIdsStmt->fetchAll(\PDO::FETCH_COLUMN));

                    if (!empty($messageIds)) {
                        $placeholders = implode(',', array_fill(0, count($messageIds), '?'));
                        $clearRepliesStmt = $db->prepare("UPDATE echomail SET reply_to_id = NULL WHERE reply_to_id IN ($placeholders)");
                        $clearRepliesStmt->execute($messageIds);
                    }

                    $deleteMessagesStmt = $db->prepare("DELETE FROM echomail WHERE echoarea_id = ?");
                    $deleteMessagesStmt->execute([$id]);
                }
            }

            $deleteEchoareaStmt = $db->prepare("DELETE FROM echoareas WHERE id = ?");
            $deleteEchoareaStmt->execute([$id]);

            if ($deleteEchoareaStmt->rowCount() < 1) {
                throw new \Exception('Echo area not found');
            }

            $db->commit();

            echo json_encode([
                'success' => true,
                'message_code' => 'ui.echoareas.deleted_success'
            ]);
        } catch (\Exception $e) {
            if (isset($db) && $db instanceof \PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            http_response_code(400);
            $message = $e->getMessage();
            if ($message === 'Delete action required') {
                apiError('errors.echoareas.delete_action_required', apiLocalizedText('errors.echoareas.delete_action_required', 'Choose what to do with remaining messages before deleting this echo area', $user));
            } elseif ($message === 'Invalid delete action') {
                apiError('errors.echoareas.delete_invalid_action', apiLocalizedText('errors.echoareas.delete_invalid_action', 'Invalid delete action selected', $user));
            } elseif ($message === 'Move target required') {
                apiError('errors.echoareas.delete_move_target_required', apiLocalizedText('errors.echoareas.delete_move_target_required', 'Select a target echo area to move the remaining messages', $user));
            } elseif ($message === 'Move target invalid') {
                apiError('errors.echoareas.delete_move_target_invalid', apiLocalizedText('errors.echoareas.delete_move_target_invalid', 'Selected target echo area is invalid', $user));
            } elseif ($message === 'Echo area not found') {
                apiError('errors.echoareas.not_found', apiLocalizedText('errors.echoareas.not_found', 'Echo area not found', $user));
            } else {
                apiError('errors.echoareas.delete_failed', apiLocalizedText('errors.echoareas.delete_failed', 'Failed to delete echo area', $user));
            }
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::get('/echoareas/stats', function() {
        $auth = new Auth();
        $auth->requireAuth();

        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();

        $activeCount = $db->query("SELECT COUNT(*) as count FROM echoareas WHERE is_active = TRUE")->fetch()['count'];
        $totalMessages = $db->query("SELECT SUM(message_count) as count FROM echoareas")->fetch()['count'] ?? 0;
        $todayMessages = $db->query("SELECT COUNT(*) as count FROM echomail WHERE date_received > date('now')")->fetch()['count'];

        echo json_encode([
            'active_count' => (int)$activeCount,
            'total_messages' => (int)$totalMessages,
            'today_messages' => (int)$todayMessages
        ]);
    });

    // File Areas API routes
    SimpleRouter::get('/fileareas', function() {
        $auth = new Auth();
        $user = $auth->getCurrentUser();

        header('Content-Type: application/json');

        $manager = new \BinktermPHP\FileAreaManager();
        $filter = $_GET['filter'] ?? 'active';
        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $isAdmin = !empty($user['is_admin']);
        $publicOnly = !$user;
        $fileareas = $manager->getFileAreas($filter, $userId, $isAdmin, $publicOnly);
        foreach ($fileareas as &$fa) {
            if (($fa['area_type'] ?? '') === 'iso') {
                $mp = $fa['iso_mount_point'] ?? '';
                $fa['iso_accessible'] = !empty($mp) && is_dir($mp) && is_readable($mp);
            }
        }
        unset($fa);

        $lovlyNetTags = [];
        foreach ($fileareas as $filearea) {
            if (strcasecmp(trim((string)($filearea['domain'] ?? '')), 'lovlynet') !== 0) {
                continue;
            }

            $tag = strtoupper(trim((string)($filearea['tag'] ?? '')));
            if ($tag !== '') {
                $lovlyNetTags[] = $tag;
            }
        }
        $lovlyNetTags = array_values(array_unique($lovlyNetTags));
        $lovlyNetMetadataByTag = [];

        if ($lovlyNetTags !== []) {
            try {
                $lovlyNetClient = new \BinktermPHP\LovlyNetClient();
                if ($lovlyNetClient->isConfigured()) {
                    $lovlyNetAreas = $lovlyNetClient->getAreas();
                    if (!empty($lovlyNetAreas['success'])) {
                        foreach (($lovlyNetAreas['fileareas'] ?? []) as $remoteArea) {
                            $remoteTag = strtoupper(trim((string)($remoteArea['tag'] ?? '')));
                            if ($remoteTag === '' || !in_array($remoteTag, $lovlyNetTags, true)) {
                                continue;
                            }

                            $metadata = $remoteArea['metadata'] ?? [];
                            $lovlyNetMetadataByTag[$remoteTag] = is_array($metadata) ? $metadata : [];
                        }
                    }
                }
            } catch (\Throwable $e) {
                $lovlyNetMetadataByTag = [];
            }
        }

        foreach ($fileareas as &$filearea) {
            $filearea['lovlynet_metadata'] = [];
            $filearea['lovlynet_setting_issues'] = [];
            $filearea['lovlynet_has_setting_issues'] = false;

            if (strcasecmp(trim((string)($filearea['domain'] ?? '')), 'lovlynet') !== 0) {
                continue;
            }

            $tag = strtoupper(trim((string)($filearea['tag'] ?? '')));
            $metadata = $lovlyNetMetadataByTag[$tag] ?? [];
            $issues = [];

            if (array_key_exists('readonly', $metadata)) {
                $recommendedReadonly = filter_var($metadata['readonly'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                $actualReadonly = ((int)($filearea['upload_permission'] ?? -1)) === \BinktermPHP\FileAreaManager::UPLOAD_READ_ONLY;
                if ($recommendedReadonly !== null && $recommendedReadonly !== $actualReadonly) {
                    $issues[] = [
                        'setting' => 'readonly',
                        'recommended' => $recommendedReadonly,
                        'actual' => $actualReadonly,
                    ];
                }
            }

            $filearea['lovlynet_metadata'] = $metadata;
            $filearea['lovlynet_setting_issues'] = $issues;
            $filearea['lovlynet_has_setting_issues'] = $issues !== [];
        }
        unset($filearea);

        $privateArea = $userId ? $manager->getPrivateFileArea((int)$userId) : null;
        $myUploadsSummary = $userId ? $manager->getUserUploadsSummary((int)$userId) : null;
        if ($privateArea) {
            $privateArea['_username'] = $user['username'] ?? '';
        }

        echo json_encode([
            'fileareas' => $fileareas,
            'private_area' => $privateArea,
            'my_uploads_summary' => $myUploadsSummary,
        ]);
    });

    SimpleRouter::get('/fileareas/{id}', function($id) {
        $user = RouteHelper::requireAdmin();

        header('Content-Type: application/json');

        $manager = new \BinktermPHP\FileAreaManager();
        $filearea = $manager->getFileAreaById((int)$id);

        if ($filearea) {
            if (($filearea['area_type'] ?? '') === 'iso') {
                $mp = $filearea['iso_mount_point'] ?? '';
                $filearea['iso_accessible'] = !empty($mp) && is_dir($mp) && is_readable($mp);
            }
            echo json_encode(['filearea' => $filearea]);
        } else {
            http_response_code(404);
            apiError('errors.fileareas.not_found', apiLocalizedText('errors.fileareas.not_found', 'File area not found', $user));
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::post('/fileareas', function() {
        $user = RouteHelper::requireAdmin();

        header('Content-Type: application/json');

        try {
            $data = json_decode(file_get_contents('php://input'), true);
            $manager = new \BinktermPHP\FileAreaManager();
            $id = $manager->createFileArea($data);

            echo json_encode([
                'success' => true,
                'id' => $id,
                'message_code' => 'ui.fileareas.created_success'
            ]);

        } catch (\Exception $e) {
            getServerLogger()->error('[FileArea create] ' . $e->getMessage());
            http_response_code(400);
            apiError('errors.fileareas.create_failed', apiLocalizedText('errors.fileareas.create_failed', 'Failed to create file area', $user));
        }
    });

    SimpleRouter::put('/fileareas/{id}', function($id) {
        $user = RouteHelper::requireAdmin();

        header('Content-Type: application/json');

        try {
            $data = json_decode(file_get_contents('php://input'), true);
            $manager = new \BinktermPHP\FileAreaManager();
            $manager->updateFileArea((int)$id, $data);

            echo json_encode([
                'success' => true,
                'message_code' => 'ui.fileareas.updated_success'
            ]);

        } catch (\Exception $e) {
            http_response_code(400);
            apiError('errors.fileareas.update_failed', apiLocalizedText('errors.fileareas.update_failed', 'Failed to update file area', $user));
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::delete('/fileareas/{id}', function($id) {
        $user = RouteHelper::requireAdmin();

        header('Content-Type: application/json');

        try {
            $manager = new \BinktermPHP\FileAreaManager();
            $manager->deleteFileArea((int)$id);

            echo json_encode([
                'success' => true,
                'message_code' => 'ui.fileareas.deleted_success'
            ]);

        } catch (\Exception $e) {
            http_response_code(400);
            apiError('errors.fileareas.delete_failed', apiLocalizedText('errors.fileareas.delete_failed', 'Failed to delete file area', $user));
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::get('/fileareas/stats', function() {
        $auth = new Auth();
        $user = $auth->getCurrentUser();

        header('Content-Type: application/json');

        $manager = new \BinktermPHP\FileAreaManager();
        $stats = $manager->getStats(!$user);

        echo json_encode($stats);
    });

    /**
     * GET /api/fileareas/{id}/preview-iso
     * Dry-run ISO scan returning directory entries with descriptions and status. Admin only.
     */
    SimpleRouter::get('/fileareas/{id}/preview-iso', function($id) {
        RouteHelper::requireAdmin();
        header('Content-Type: application/json');

        $flat          = !empty($_GET['flat']);
        $catalogueOnly = !empty($_GET['catalogue_only']);
        try {
            $manager = new \BinktermPHP\FileAreaManager();
            $preview = $manager->previewIsoImport((int)$id, $flat, $catalogueOnly);
            echo json_encode(['success' => true] + $preview);
        } catch (\Exception $e) {
            getServerLogger()->error('[IsoPreview] ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => $e->getMessage()]);
        }
    })->where(['id' => '[0-9]+']);

    /**
     * POST /api/fileareas/{id}/reindex-iso
     * Trigger a re-index of an ISO file area. Admin only.
     * Spawns import_iso.php as a background job via admin_daemon.
     */
    SimpleRouter::post('/fileareas/{id}/reindex-iso', function($id) {
        $user = RouteHelper::requireAdmin();
        header('Content-Type: application/json');

        try {
            $body          = json_decode(file_get_contents('php://input'), true) ?? [];
            $flat          = !empty($body['flat']);
            $catalogueOnly = !empty($body['catalogue_only']);
            $overrides = [];
            foreach ($body['overrides'] ?? [] as $item) {
                $path = $item['rel_path'] ?? '';
                if ($path === '') continue;
                $overrides[$path] = [
                    'description' => $item['description'] ?? '',
                    'skip'        => !empty($item['skip']),
                ];
            }
            $manager  = new \BinktermPHP\FileAreaManager();
            $counters = $manager->importIsoFiles((int)$id, true, null, $flat, $overrides, $catalogueOnly);
            echo json_encode(['success' => true, 'counters' => $counters]);
        } catch (\Exception $e) {
            getServerLogger()->error('[IsoReindex] ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.fileareas.reindex_failed', apiLocalizedText('errors.fileareas.reindex_failed', 'Failed to re-index ISO area', $user));
        }
    })->where(['id' => '[0-9]+']);

    /**
     * DELETE /api/fileareas/{id}/subfolder
     * Remove all files (and iso_subdir records) belonging to a subfolder path,
     * including any nested subfolders. Admin only.
     * Body: { subfolder: string }
     */
    SimpleRouter::delete('/fileareas/{id}/subfolder', function($id) {
        $user = RouteHelper::requireAdmin();
        header('Content-Type: application/json');

        $body     = json_decode(file_get_contents('php://input'), true) ?? [];
        $subfolder = trim($body['subfolder'] ?? '');

        if ($subfolder === '') {
            http_response_code(400);
            apiError('errors.files.area_id_required', 'Subfolder is required');
            return;
        }

        try {
            $manager = new \BinktermPHP\FileAreaManager();
            $deleted = $manager->deleteSubfolder((int)$id, $subfolder);
            echo json_encode(['success' => true, 'deleted' => $deleted]);
        } catch (\Exception $e) {
            getServerLogger()->error('[SubfolderDelete] ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.files.delete_failed', 'Failed to delete subfolder');
        }
    })->where(['id' => '[0-9]+']);

    // Files API routes
    SimpleRouter::get('/files', function() {
        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', 'File areas feature is disabled');
            return;
        }

        header('Content-Type: application/json');

        $areaId = $_GET['area_id'] ?? null;
        if (!$areaId) {
            http_response_code(400);
            apiError('errors.files.area_id_required', 'File area ID is required');
            return;
        }

        $manager = new \BinktermPHP\FileAreaManager();

        // Allow guest access for public areas; otherwise require auth
        $area = $manager->getFileAreaById((int)$areaId);
        $isPublicArea = !empty($area['is_public']) && empty($area['is_private']);

        if ($isPublicArea) {
            $auth = new Auth();
            $user = $auth->getCurrentUser(); // may be null
        } else {
            $user = RouteHelper::requireAuth();
        }

        $userId  = $user ? ($user['user_id'] ?? $user['id'] ?? null) : null;
        $isAdmin = !empty($user['is_admin']);

        // Check if user has access to this file area
        if (!$manager->canAccessFileArea((int)$areaId, $userId, $isAdmin)) {
            http_response_code(403);
            apiError('errors.files.access_denied', apiLocalizedText('errors.files.access_denied', 'Access denied to this file area', $user));
            return;
        }

        // Optional subfolder filter. Pass ?subfolder= (empty string) to list root,
        // or ?subfolder=incoming to list files in the 'incoming' subfolder.
        // When not provided at all, behaves as root view (null = root).
        $subfolderParam = isset($_GET['subfolder']) ? $_GET['subfolder'] : null;
        // Treat empty string as null (root)
        $subfolder = ($subfolderParam !== null && $subfolderParam !== '') ? $subfolderParam : null;

        $subfolders = $manager->getSubfolders((int)$areaId, $subfolder);
        $files = $manager->getFiles((int)$areaId, $subfolder);

        // When inside a subfolder, resolve its display label from the iso_subdir record.
        $subfolderLabel = null;
        if ($subfolder !== null) {
            $subfolderLabel = $manager->getSubfolderLabel((int)$areaId, $subfolder);
        }

        if ($userId) {
            $areaName = $area['tag'] ?? $area['name'] ?? null;
            ActivityTracker::track($userId, ActivityTracker::TYPE_FILEAREA_VIEW, (int)$areaId, $areaName);
        }

        echo json_encode([
            'files'           => $files,
            'subfolders'      => $subfolders,
            'subfolder'       => $subfolder,
            'subfolder_label' => $subfolderLabel,
        ]);
    });

    SimpleRouter::get('/files/recent', function() {
        $auth = new Auth();
        $user = $auth->getCurrentUser();

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $user));
            return;
        }

        header('Content-Type: application/json');

        $limit = min((int)($_GET['limit'] ?? 25), 50);
        $manager = new \BinktermPHP\FileAreaManager();
        $files = $manager->getRecentFiles($limit, !$user);

        echo json_encode(['files' => $files]);
    });

    SimpleRouter::get('/files/my-uploads', function() {
        $user = RouteHelper::requireAuth();

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $user));
            return;
        }

        header('Content-Type: application/json');

        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $manager = new \BinktermPHP\FileAreaManager();
        $files = $manager->listUserUploads($userId);
        $summary = $manager->getUserUploadsSummary($userId);

        echo json_encode([
            'files' => $files,
            'summary' => $summary,
        ]);
    });

    /**
     * GET /api/files/search?q=QUERY
     * Search filenames and short descriptions across all accessible file areas.
     * Requires authentication. Returns up to 100 results ordered by area tag and filename.
     */
    SimpleRouter::get('/files/search', function() {
        $auth = new Auth();
        $user = $auth->getCurrentUser();

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $user));
            return;
        }

        header('Content-Type: application/json');

        $q = trim($_GET['q'] ?? '');
        if (mb_strlen($q) < 2) {
            echo json_encode(['results' => []]);
            return;
        }

        $db      = \BinktermPHP\Database::getInstance()->getPdo();
        $userId  = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $isAdmin = !empty($user['is_admin']);
        $isGuest = !$user;

        // Build accessible-area conditions:
        // - Area must be active
        // - Exclude private areas that do not belong to this user
        // - Admins can see all active non-private areas plus their own private area
        $areaConditions = "fa.is_active = TRUE AND (fa.is_private = FALSE OR fa.is_private IS NULL";
        if ($userId > 0) {
            $privateTag = 'PRIVATE_USER_' . $userId;
            $areaConditions .= " OR fa.tag = " . $db->quote($privateTag);
        }
        $areaConditions .= ")";
        if ($isGuest) {
            $areaConditions .= " AND fa.is_public = TRUE";
        }

        $sql = "
            SELECT
                f.id,
                f.filename,
                f.short_description,
                f.filesize,
                f.created_at,
                f.file_area_id AS area_id,
                fa.tag         AS area_tag,
                f.subfolder,
                f.source_type,
                f.url,
                f.virus_scanned,
                f.virus_scan_result,
                f.virus_signature
            FROM files f
            JOIN file_areas fa ON fa.id = f.file_area_id
            WHERE {$areaConditions}
              AND f.status = 'approved'
              AND f.source_type <> 'iso_subdir'
              AND (
                    f.filename          ILIKE '%' || :q1 || '%'
                 OR f.short_description ILIKE '%' || :q2 || '%'
              )
            ORDER BY fa.tag ASC, f.filename ASC
            LIMIT 100
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute([':q1' => $q, ':q2' => $q]);
        $results = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        // Cast numeric fields
        foreach ($results as &$row) {
            $row['id']       = (int)$row['id'];
            $row['area_id']  = (int)$row['area_id'];
            $row['filesize'] = (int)$row['filesize'];
        }
        unset($row);

        echo json_encode(['results' => $results]);
    });

    SimpleRouter::get('/files/{id}', function($id) {
        $auth = new Auth();
        $user = $auth->getCurrentUser();

        $manager = new \BinktermPHP\FileAreaManager();
        $viaPublicArea = false;

        // Allow guests on public areas
        if (!$user) {
            $checkFile = $manager->getFileById((int)$id);
            if ($checkFile) {
                $checkArea = $manager->getFileAreaById($checkFile['file_area_id']);
                if (!empty($checkArea['is_public']) && empty($checkArea['is_private'])) {
                    $viaPublicArea = true;
                }
            }
            if (!$viaPublicArea) {
                RouteHelper::requireAuth();
                return;
            }
        }

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $user));
            return;
        }

        header('Content-Type: application/json');

        $file = $manager->getFileById((int)$id);

        if (!$file) {
            http_response_code(404);
            apiError('errors.files.not_found', apiLocalizedText('errors.files.not_found', 'File not found', $user));
            return;
        }

        $userId = $user ? (int)($user['user_id'] ?? $user['id'] ?? 0) : null;
        $isAdmin = !empty($user['is_admin']);
        $isOwnPendingUpload = $userId
            && ($file['source_type'] ?? '') === 'user_upload'
            && in_array(($file['status'] ?? ''), ['pending', 'rejected'], true)
            && (int)($file['owner_id'] ?? 0) === (int)$userId;

        if (($file['status'] ?? '') !== 'approved' && !$isOwnPendingUpload && !$isAdmin) {
            http_response_code(404);
            apiError('errors.files.not_found', apiLocalizedText('errors.files.not_found', 'File not found', $user));
            return;
        }

        if (($file['status'] ?? '') === 'approved' && !$viaPublicArea) {
            if (!$manager->canAccessFileArea((int)$file['file_area_id'], $userId, $isAdmin)) {
                http_response_code(403);
                apiError('errors.files.access_denied', apiLocalizedText('errors.files.access_denied', 'Access denied to this file area', $user));
                return;
            }
        }

        if (($file['status'] ?? '') === 'approved') {
            $fileRows = [$file];
            ReactionManager::attachSafely($fileRows, ReactionManager::TARGET_FILE, $userId);
            $file = $fileRows[0];
        }

        echo json_encode(['file' => $file]);
    })->where(['id' => '[0-9]+']);

    /**
     * POST /api/files/{id}/rehatch
     * Re-hatch a file by running file_hatch.php via the admin daemon. Admin only.
     */
    SimpleRouter::post('/files/{id}/rehatch', function($id) {
        $user = RouteHelper::requireAdmin();
        header('Content-Type: application/json');

        $manager = new \BinktermPHP\FileAreaManager();
        $file    = $manager->getFileById((int)$id);

        if (!$file) {
            http_response_code(404);
            apiError('errors.files.not_found', apiLocalizedText('errors.files.not_found', 'File not found', $user));
            return;
        }

        if (!empty($file['is_local'])) {
            http_response_code(400);
            apiError('errors.files.rehatch_local', apiLocalizedText('errors.files.rehatch_local', 'Cannot rehatch a file in a local-only area', $user));
            return;
        }

        if (!empty($file['is_private'])) {
            http_response_code(400);
            apiError('errors.files.rehatch_private', apiLocalizedText('errors.files.rehatch_private', 'Cannot rehatch a file in a private area', $user));
            return;
        }

        try {
            $daemon = new \BinktermPHP\Admin\AdminDaemonClient();
            $result = $daemon->rehatchFile((int)$id);

            if (!($result['ok'] ?? false)) {
                $detail = $result['result']['output'] ?? ($result['error'] ?? 'unknown error');
                http_response_code(500);
                apiError('errors.files.rehatch_failed', apiLocalizedText('errors.files.rehatch_failed', 'Rehatch failed', $user), 500, ['detail' => $detail]);
                return;
            }

            echo json_encode(['success' => true, 'result' => $result['result'] ?? []]);
        } catch (\Throwable $e) {
            getServerLogger()->error('[Rehatch] ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.files.rehatch_failed', apiLocalizedText('errors.files.rehatch_failed', 'Rehatch failed', $user));
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::get('/files/{id}/download', function($id) {
        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            echo 'File areas feature is disabled';
            return;
        }

        $manager = new \BinktermPHP\FileAreaManager();
        $file    = $manager->getFileById((int)$id);

        if (!$file) {
            http_response_code(404);
            echo 'File not found';
            return;
        }

        // Allow guest access for public areas; otherwise require auth
        $fileArea    = $manager->getFileAreaById($file['file_area_id']);
        $isPublicArea = !empty($fileArea['is_public']) && empty($fileArea['is_private']);

        if ($isPublicArea) {
            $auth = new Auth();
            $user = $auth->getCurrentUser(); // may be null
        } else {
            $user = RouteHelper::requireAuth();
            if (!$user) return; // requireAuth already responded
        }

        $userId  = $user ? ($user['user_id'] ?? $user['id'] ?? null) : null;
        $isAdmin = !empty($user['is_admin']);

        $isOwnUnapprovedUpload = $userId
            && ($file['source_type'] ?? '') === 'user_upload'
            && ($file['status'] ?? '') !== 'approved'
            && ((int)($file['owner_id'] ?? 0) === (int)$userId || $isAdmin);

        if (($file['status'] ?? '') !== 'approved' && !$isOwnUnapprovedUpload) {
            http_response_code(404);
            echo 'File not found';
            return;
        }

        // Check if user has access to this file's area
        $hasAccess = $isOwnUnapprovedUpload
            ? true
            : $manager->canAccessFileArea($file['file_area_id'], $userId, $isAdmin);

        // Senders of netmail attachments can always download what they sent, even though
        // the file lives in the recipient's private area.
        if (!$hasAccess && $file['source_type'] === 'netmail_attachment' && $file['message_id'] !== null) {
            $db = \BinktermPHP\Database::getInstance()->getPdo();
            $nmStmt = $db->prepare("SELECT user_id FROM netmail WHERE id = ? LIMIT 1");
            $nmStmt->execute([$file['message_id']]);
            $nm = $nmStmt->fetch();
            if ($nm && (int)$nm['user_id'] === (int)$userId) {
                $hasAccess = true;
            }
        }

        if (!$hasAccess) {
            http_response_code(403);
            echo apiLocalizedText('errors.files.access_denied', 'Access denied to this file area', $user);
            return;
        }

        // URL-type links redirect to the external URL instead of streaming a file
        if (($file['source_type'] ?? '') === 'url') {
            $externalUrl = $file['url'] ?? '';
            if ($externalUrl === '') {
                http_response_code(404);
                echo apiLocalizedText('errors.files.not_found', 'File not found', $user);
                return;
            }
            header('Location: ' . $externalUrl, true, 302);
            return;
        }

        // Resolve path at request time (ISO-backed areas reconstruct from mount point)
        $storagePath = $manager->resolveFilePath($file);
        if (!file_exists($storagePath)) {
            if (($file['source_type'] ?? '') === 'iso_import') {
                http_response_code(503);
                echo apiLocalizedText('errors.files.iso_not_mounted', 'File area is not mounted', $user);
            } else {
                http_response_code(404);
                echo apiLocalizedText('errors.files.not_found', 'File not found', $user);
            }
            return;
        }

        // Set headers for file download
        // Properly encode filename for Content-Disposition header (RFC 6266 & RFC 5987)
        $filename        = basename($file['filename']);
        $encodedFilename = rawurlencode($filename);

        // Credits only apply to authenticated users
        if ($userId && ($file['status'] ?? '') === 'approved') {
            $downloadCost   = UserCredit::isEnabled() ? UserCredit::getCreditCost('file_download', 0) : 0;
            $downloadReward = UserCredit::isEnabled() ? UserCredit::getRewardAmount('file_download', 0) : 0;

            if ($downloadCost > 0) {
                $debitSuccess = UserCredit::debit(
                    (int)$userId,
                    $downloadCost,
                    "Downloaded file: {$filename}",
                    null,
                    UserCredit::TYPE_PAYMENT
                );
                if (!$debitSuccess) {
                    http_response_code(402);
                    echo apiLocalizedText('errors.files.download.insufficient_credits', 'Insufficient credits to download this file', $user);
                    return;
                }
            }

            if ($downloadReward > 0) {
                $creditSuccess = UserCredit::credit(
                    (int)$userId,
                    $downloadReward,
                    "Download reward: {$filename}",
                    null,
                    UserCredit::TYPE_SYSTEM_REWARD
                );
                if (!$creditSuccess) {
                    getServerLogger()->error("Failed to award file download credits for user {$userId} and file {$id}");
                }
            }

            ActivityTracker::track($userId, ActivityTracker::TYPE_FILE_DOWNLOAD, (int)$id, $filename);
        }

        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . addslashes($filename) . '"; filename*=UTF-8\'\'' . $encodedFilename);
        header('Content-Length: ' . filesize($storagePath));
        header('Cache-Control: no-cache, must-revalidate');
        header('Pragma: public');

        // Output file
        readfile($storagePath);
        exit;
    })->where(['id' => '[0-9]+']);

    /**
     * GET /api/files/{id}/preview
     * Serve a file inline for in-browser preview (images, video, audio, text).
     * No download credits are charged — this is view-only. For unknown types the
     * file is served as an attachment (triggers a download in the browser).
     */
    SimpleRouter::get('/files/{id}/preview', function($id) {
        // Allow unauthenticated access for valid active file shares or public areas
        $shareArea     = trim($_GET['share_area'] ?? '');
        $shareFilename = trim($_GET['share_filename'] ?? '');
        $viaShare      = false;

        $auth = new Auth();
        $user = $auth->getCurrentUser();

        $manager = new \BinktermPHP\FileAreaManager();

        if (!$user && $shareArea !== '' && $shareFilename !== '') {
            // Verify the share is active and matches the requested file
            $shareResult = $manager->getSharedFile($shareArea, $shareFilename, null);
            if ($shareResult['success'] && (int)($shareResult['file']['id'] ?? 0) === (int)$id) {
                $viaShare = true;
            }
        }

        // Check if the file belongs to a public area (allows unauthenticated preview)
        $viaPublicArea = false;
        if (!$user && !$viaShare) {
            $previewFile = $manager->getFileById((int)$id);
            if ($previewFile) {
                $previewArea = $manager->getFileAreaById($previewFile['file_area_id']);
                if (!empty($previewArea['is_public']) && empty($previewArea['is_private'])) {
                    $viaPublicArea = true;
                }
            }
        }

        if (!$user && !$viaShare && !$viaPublicArea) {
            RouteHelper::requireAuth(); // triggers 401/redirect
            return;
        }

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            echo apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $user);
            return;
        }
        $file = $manager->getFileById((int)$id);

        if (!$file || $file['status'] !== 'approved') {
            http_response_code(404);
            echo apiLocalizedText('errors.files.not_found', 'File not found', $user);
            return;
        }

        // Shared-file access and public-area access bypass per-area access controls
        if ($viaShare || $viaPublicArea) {
            $hasAccess = true;
        } else {
            $userId  = $user['user_id'] ?? $user['id'] ?? null;
            $isAdmin = !empty($user['is_admin']);

            $hasAccess = $manager->canAccessFileArea($file['file_area_id'], $userId, $isAdmin);

            // Allow senders of netmail attachments to preview what they sent
            if (!$hasAccess && $file['source_type'] === 'netmail_attachment' && $file['message_id'] !== null) {
                $db = \BinktermPHP\Database::getInstance()->getPdo();
                $nmStmt = $db->prepare("SELECT user_id FROM netmail WHERE id = ? LIMIT 1");
                $nmStmt->execute([$file['message_id']]);
                $nm = $nmStmt->fetch();
                if ($nm && (int)$nm['user_id'] === (int)$userId) {
                    $hasAccess = true;
                }
            }
        }

        if (!$hasAccess) {
            http_response_code(403);
            echo apiLocalizedText('errors.files.access_denied', 'Access denied to this file area', $user);
            return;
        }

        // Resolve path at request time (ISO-backed areas reconstruct from mount point)
        $storagePath = $manager->resolveFilePath($file);
        if (!file_exists($storagePath)) {
            if (($file['source_type'] ?? '') === 'iso_import') {
                http_response_code(503);
                echo apiLocalizedText('errors.files.iso_not_mounted', 'File area is not mounted', $user);
            } else {
                http_response_code(404);
                echo apiLocalizedText('errors.files.not_found', 'File not found', $user);
            }
            return;
        }

        $filename = basename($file['filename']);
        $ext      = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        // For ZIP files, attempt to extract and serve FILE_ID.DIZ
        if ($ext === 'zip') {
            $zip = new ZipArchive();
            if ($zip->open($storagePath) === true) {
                // Determine search prefix: if no files exist at the true root
                // (e.g. GitHub-style archives with a single top-level directory),
                // look one level deep inside that directory instead.
                $hasRootFiles = false;
                $topDirs      = [];
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $n = $zip->getNameIndex($i);
                    if (str_ends_with($n, '/')) {
                        continue; // directory entry
                    }
                    $parts = explode('/', $n);
                    if (count($parts) === 1) {
                        $hasRootFiles = true;
                        break;
                    }
                    $topDirs[$parts[0]] = true;
                }

                $prefix = '';
                if (!$hasRootFiles && count($topDirs) === 1) {
                    $prefix = array_key_first($topDirs) . '/';
                }

                $dizContent = null;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entryName  = $zip->getNameIndex($i);
                    $entryLower = strtolower($entryName);
                    if ($entryLower === strtolower($prefix) . 'file_id.diz') {
                        $dizContent = $zip->getFromIndex($i);
                        break;
                    }
                }
                $zip->close();

                if ($dizContent !== false && $dizContent !== null) {
                    if (!mb_check_encoding($dizContent, 'UTF-8')) {
                        $converted = @iconv('CP437', 'UTF-8//IGNORE', $dizContent);
                        if ($converted !== false && strlen($converted) > 0) {
                            $dizContent = $converted;
                        }
                    }
                    header('Content-Type: text/plain; charset=utf-8');
                    header('Content-Disposition: inline; filename="FILE_ID.DIZ"');
                    header('X-Content-Type-Options: nosniff');
                    header('Cache-Control: private, max-age=3600');
                    echo $dizContent;
                    exit;
                }
            }
            // Fall through to octet-stream download if no FILE_ID.DIZ found
        }

        $imageMimes = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
            'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml',
            'bmp' => 'image/bmp', 'ico'  => 'image/x-icon', 'tiff' => 'image/tiff',
            'tif' => 'image/tiff', 'avif' => 'image/avif',
        ];
        $videoMimes = [
            'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime',
            'ogv' => 'video/ogg', 'm4v'  => 'video/mp4',
        ];
        $audioMimes = [
            'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg',
            'flac' => 'audio/flac', 'aac' => 'audio/aac', 'm4a' => 'audio/mp4',
            'opus' => 'audio/ogg',
        ];
        $binaryInlineMimes = [
            'torrent' => 'application/x-bittorrent',
        ];
        $textExts = [
            'txt', 'log', 'nfo', 'diz', 'asc', 'cfg', 'ini', 'conf', 'lsm',
            'json', 'xml', 'bat', 'sh', 'readme', 'ans', 'bbs',
        ];
        $htmlExts = ['htm', 'html'];

        $safeFilename    = addslashes($filename);
        $encodedFilename = rawurlencode($filename);
        $fileSize        = filesize($storagePath);

        if (isset($imageMimes[$ext])) {
            header('Content-Type: ' . $imageMimes[$ext]);
            header('Content-Disposition: inline; filename="' . $safeFilename . '"; filename*=UTF-8\'\'' . $encodedFilename);
            header('Content-Length: ' . $fileSize);
            header('Cache-Control: private, max-age=3600');
            header('X-Content-Type-Options: nosniff');
            readfile($storagePath);
            exit;
        }

        if (isset($videoMimes[$ext]) || isset($audioMimes[$ext])) {
            $mimeType = $videoMimes[$ext] ?? $audioMimes[$ext];
            // Support HTTP range requests so browsers can seek in video/audio
            header('Accept-Ranges: bytes');
            $rangeHeader = $_SERVER['HTTP_RANGE'] ?? null;
            if ($rangeHeader && preg_match('/bytes=(\d+)-(\d*)/', $rangeHeader, $m)) {
                $start  = (int)$m[1];
                $end    = $m[2] !== '' ? (int)$m[2] : $fileSize - 1;
                $length = $end - $start + 1;
                http_response_code(206);
                header('Content-Type: ' . $mimeType);
                header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
                header('Content-Length: ' . $length);
                header('Content-Disposition: inline; filename="' . $safeFilename . '"');
                header('Cache-Control: private, max-age=3600');
                $fp = fopen($storagePath, 'rb');
                fseek($fp, $start);
                $remaining = $length;
                while ($remaining > 0 && !feof($fp)) {
                    $chunk = fread($fp, min(65536, $remaining));
                    if ($chunk === false) break;
                    echo $chunk;
                    $remaining -= strlen($chunk);
                }
                fclose($fp);
            } else {
                header('Content-Type: ' . $mimeType);
                header('Content-Disposition: inline; filename="' . $safeFilename . '"; filename*=UTF-8\'\'' . $encodedFilename);
                header('Content-Length: ' . $fileSize);
                header('Cache-Control: private, max-age=3600');
                readfile($storagePath);
            }
            exit;
        }

        if (isset($binaryInlineMimes[$ext])) {
            // Torrent previews need the exact on-disk bytes for bencode parsing
            // and info-hash generation. Never run them through text heuristics
            // or charset conversion.
            header('Content-Type: ' . $binaryInlineMimes[$ext]);
            header('Content-Disposition: inline; filename="' . $safeFilename . '"; filename*=UTF-8\'\'' . $encodedFilename);
            header('Content-Length: ' . $fileSize);
            header('Cache-Control: private, max-age=3600');
            header('X-Content-Type-Options: nosniff');
            readfile($storagePath);
            exit;
        }

        if ($ext === 'rip') {
            $content = (string)file_get_contents($storagePath);
            header('Content-Type: text/plain; charset=utf-8');
            header('Content-Disposition: inline; filename="' . $safeFilename . '"; filename*=UTF-8\'\'' . $encodedFilename);
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, max-age=3600');
            echo $content;
            exit;
        }

        if ($ext === 'md') {
            $markdown = (string)file_get_contents($storagePath);
            $html     = \BinktermPHP\MarkdownRenderer::toHtml($markdown);
            header('Content-Type: text/html; charset=utf-8');
            header('Content-Disposition: inline; filename="' . $safeFilename . '"; filename*=UTF-8\'\'' . $encodedFilename);
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, max-age=3600');
            echo $html;
            exit;
        }

        if (in_array($ext, $htmlExts, true)) {
            $content = (string)file_get_contents($storagePath);
            header('Content-Type: text/html; charset=utf-8');
            header('Content-Disposition: inline; filename="' . $safeFilename . '"; filename*=UTF-8\'\'' . $encodedFilename);
            header('Content-Security-Policy: default-src \'none\'; img-src data: blob: http: https:; style-src \'unsafe-inline\'; font-src data: http: https:; media-src data: blob: http: https:; frame-ancestors \'self\'; base-uri \'none\'; form-action \'none\'');
            header('Referrer-Policy: no-referrer');
            header('Cross-Origin-Resource-Policy: same-origin');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, max-age=3600');
            echo $content;
            exit;
        }

        if (in_array($ext, $textExts)) {
            $content = (string)file_get_contents($storagePath);
            $charset = 'utf-8';
            // Attempt CP437 → UTF-8 conversion for NFO/DIZ/ANSI/BBS files
            if (in_array($ext, ['nfo', 'diz', 'ans', 'bbs'])) {
                $converted = @iconv('CP437', 'UTF-8//IGNORE', $content);
                if ($converted !== false && strlen($converted) > 0) {
                    $content = $converted;
                }
            }
            header('Content-Type: text/plain; charset=' . $charset);
            header('Content-Disposition: inline; filename="' . $safeFilename . '"; filename*=UTF-8\'\'' . $encodedFilename);
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, max-age=3600');
            echo $content;
            exit;
        }

        // Unknown extension — heuristically detect if the file is plain text.
        // Sample the first 4 KB: reject if null bytes are present, accept if
        // ≥ 90% of bytes are printable (ASCII, common control chars, or high bytes).
        $looksLikeText = false;
        if ($fileSize > 0 && $fileSize <= 10 * 1024 * 1024) { // only probe files ≤ 10 MB
            $fp = fopen($storagePath, 'rb');
            if ($fp) {
                $sample = (string)fread($fp, 4096);
                fclose($fp);
                if ($sample !== '' && !str_contains($sample, "\x00")) {
                    $len = strlen($sample);
                    $printable = 0;
                    for ($i = 0; $i < $len; $i++) {
                        $b = ord($sample[$i]);
                        if (($b >= 0x20 && $b <= 0x7E) || $b === 0x09 || $b === 0x0A || $b === 0x0D || $b >= 0x80) {
                            $printable++;
                        }
                    }
                    $looksLikeText = ($printable / $len) >= 0.90;
                }
            }
        }

        if ($looksLikeText) {
            header('Content-Type: text/plain; charset=utf-8');
            header('Content-Disposition: inline; filename="' . $safeFilename . '"; filename*=UTF-8\'\'' . $encodedFilename);
            header('X-Content-Type-Options: nosniff');
            header('X-Binkterm-Heuristic: text');
            header('Cache-Control: private, max-age=3600');

            // If the sample is valid UTF-8, stream the file directly — no memory spike.
            // Otherwise attempt CP437 → UTF-8 conversion, capped at 1 MB (legacy text
            // files are small; anything larger is served raw and the browser will cope).
            if (mb_check_encoding($sample, 'UTF-8')) {
                header('Content-Length: ' . $fileSize);
                readfile($storagePath);
            } else {
                $raw = $fileSize <= 1024 * 1024
                    ? (string)file_get_contents($storagePath)
                    : $sample; // sample already in memory; serve partial rather than OOM
                $converted = @iconv('CP437', 'UTF-8//IGNORE', $raw);
                echo ($converted !== false && strlen($converted) > 0) ? $converted : $raw;
            }
            exit;
        }

        // Unknown type — serve as attachment
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $safeFilename . '"; filename*=UTF-8\'\'' . $encodedFilename);
        header('Content-Length: ' . $fileSize);
        header('Cache-Control: no-cache, must-revalidate');
        readfile($storagePath);
        exit;
    })->where(['id' => '[0-9]+']);

    /**
     * GET /api/files/{id}/prgs
     * Return all PRG files found in a .prg, .zip, or .d64 file as base64-encoded JSON.
     * Used by the file preview modal to render PETSCII art.
     *
     * The 2-byte PRG load address header is stripped before base64 encoding.
     *
     * Response: {"prgs":[{"name":"...","load_address":int,"data_b64":"..."},...], "disk_name":"..."}
     * (disk_name only present for .d64 files)
     */
    SimpleRouter::get('/files/{id}/prgs', function($id) {
        // Allow unauthenticated access for valid active file shares
        $shareArea     = trim($_GET['share_area'] ?? '');
        $shareFilename = trim($_GET['share_filename'] ?? '');
        $viaShare      = false;

        $auth = new Auth();
        $user = $auth->getCurrentUser();

        $manager = new \BinktermPHP\FileAreaManager();

        if (!$user && $shareArea !== '' && $shareFilename !== '') {
            $shareResult = $manager->getSharedFile($shareArea, $shareFilename, null);
            if ($shareResult['success'] && (int)($shareResult['file']['id'] ?? 0) === (int)$id) {
                $viaShare = true;
            }
        }

        if (!$user && !$viaShare) {
            RouteHelper::requireAuth();
            return;
        }

        header('Content-Type: application/json');

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            echo json_encode(['error' => 'Feature disabled']);
            return;
        }

        $file = $manager->getFileById((int)$id);

        if (!$file || $file['status'] !== 'approved') {
            http_response_code(404);
            echo json_encode(['error' => 'File not found']);
            return;
        }

        if (!$viaShare) {
            $userId  = $user['user_id'] ?? $user['id'] ?? null;
            $isAdmin = !empty($user['is_admin']);

            if (!$manager->canAccessFileArea($file['file_area_id'], $userId, $isAdmin)) {
                http_response_code(403);
                echo json_encode(['error' => 'Access denied']);
                return;
            }
        }

        $storagePath = $manager->resolveFilePath($file);
        if (!file_exists($storagePath)) {
            http_response_code(404);
            echo json_encode(['error' => 'File not found on disk']);
            return;
        }

        $filename = basename($file['filename']);
        $ext      = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if ($ext === 'prg') {
            $bytes = file_get_contents($storagePath);
            if ($bytes === false || strlen($bytes) < 3) {
                http_response_code(422);
                echo json_encode(['error' => 'File too short to be a valid PRG']);
                return;
            }
            $loadAddress = ord($bytes[0]) | (ord($bytes[1]) << 8);
            echo json_encode(['prgs' => [[
                'name'         => $filename,
                'load_address' => $loadAddress,
                'data_b64'     => base64_encode(substr($bytes, 2)),
            ]]]);
            return;
        }

        if ($ext === 'zip') {
            $zip = new ZipArchive();
            if ($zip->open($storagePath) !== true) {
                http_response_code(422);
                echo json_encode(['error' => 'Cannot open ZIP']);
                return;
            }

            $prgs = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if (strtolower(pathinfo($entryName, PATHINFO_EXTENSION)) !== 'prg') {
                    continue;
                }
                $data = $zip->getFromIndex($i);
                if ($data === false || strlen($data) < 3) {
                    continue;
                }
                $loadAddress = ord($data[0]) | (ord($data[1]) << 8);
                $prgs[] = [
                    'name'         => basename($entryName),
                    'load_address' => $loadAddress,
                    'data_b64'     => base64_encode(substr($data, 2)),
                ];
            }
            $zip->close();

            if (empty($prgs)) {
                http_response_code(404);
                echo json_encode(['error' => 'No PRG files found in ZIP']);
                return;
            }

            echo json_encode(['prgs' => $prgs]);
            return;
        }

        if ($ext === 'd64') {
            $bytes = file_get_contents($storagePath);
            if ($bytes === false) {
                http_response_code(422);
                echo json_encode(['error' => 'Cannot read D64 file']);
                return;
            }
            $parser = new \BinktermPHP\D64Parser($bytes);
            $prgs = $parser->extractPrgs();
            if (empty($prgs)) {
                http_response_code(404);
                echo json_encode(['error' => 'No PRG files found in D64 image']);
                return;
            }
            echo json_encode(['prgs' => $prgs, 'disk_name' => $parser->diskName()]);
            return;
        }

        if ($ext === 'seq') {
            $seqBytes = file_get_contents($storagePath);
            if ($seqBytes === false) {
                http_response_code(422);
                echo json_encode(['error' => 'Cannot read SEQ file']);
                return;
            }
            // Strip trailing CR/LF — many SEQ files end with $0D which CHROUT would
            // render as an unwanted blank line before the program halts.
            $seqBytes = rtrim($seqBytes, "\x0D\x0A");
            // Build a 6502 machine-code wrapper that streams the SEQ bytes through
            // the C64 CHROUT kernal routine ($FFD2), then halts.
            // Load address: $2000; data appended starting at $2036 (54-byte stub).
            $loadAddr   = 0x2000;
            $dataOffset = 0x36;   // 54 bytes of stub
            $dataLen    = strlen($seqBytes);
            $lenLo      = $dataLen & 0xFF;
            $lenHi      = ($dataLen >> 8) & 0xFF;
            $dataLo     = ($loadAddr + $dataOffset) & 0xFF;        // $36
            $dataHi     = (($loadAddr + $dataOffset) >> 8) & 0xFF; // $20
            $loopCheck  = $loadAddr + 0x15;  // offset 21: ORA $FE check
            $doneAddr   = $loadAddr + 0x33;  // offset 51: JMP * (halt)
            $stub = pack('C*',
                // Clear screen
                0xA9, 0x93, 0x20, 0xD2, 0xFF,            // LDA #$93; JSR $FFD2   (+5 = $05)
                // Set up 16-bit data pointer in $FB/$FC
                0xA9, $dataLo, 0x85, 0xFB,               // LDA #lo; STA $FB      (+4 = $09)
                0xA9, $dataHi, 0x85, 0xFC,               // LDA #hi; STA $FC      (+4 = $0D)
                // Set up 16-bit counter in $FD/$FE
                0xA9, $lenLo,  0x85, 0xFD,               // LDA #lo; STA $FD      (+4 = $11)
                0xA9, $lenHi,  0x85, 0xFE,               // LDA #hi; STA $FE      (+4 = $15) <- loopCheck
                // loop_check: if counter == 0 branch to done
                0xA5, 0xFD, 0x05, 0xFE, 0xF0, 0x18,     // LDA $FD; ORA $FE; BEQ +24  (+6 = $1B)
                // Read byte via ($FB),Y (Y=0) and output
                0xA0, 0x00, 0xB1, 0xFB, 0x20, 0xD2, 0xFF, // LDY#0; LDA ($FB),Y; JSR $FFD2 (+7 = $22)
                // Increment pointer
                0xE6, 0xFB, 0xD0, 0x02, 0xE6, 0xFC,     // INC $FB; BNE +2; INC $FC    (+6 = $28)
                // Decrement 16-bit counter
                0xA5, 0xFD, 0xD0, 0x02, 0xC6, 0xFE,     // LDA $FD; BNE +2; DEC $FE    (+6 = $2E)
                0xC6, 0xFD,                               // DEC $FD                     (+2 = $30)
                // Jump back to loop_check
                0x4C, $loopCheck & 0xFF, ($loopCheck >> 8) & 0xFF, // JMP loopCheck      (+3 = $33) <- doneAddr
                // Halt (JMP *)
                0x4C, $doneAddr & 0xFF,  ($doneAddr >> 8) & 0xFF   // JMP $2033          (+3 = $36) <- data
            );
            echo json_encode(['prgs' => [[
                'name'         => $filename,
                'load_address' => $loadAddr,
                'data_b64'     => base64_encode($stub . $seqBytes),
            ]]]);
            return;
        }

        http_response_code(404);
        echo json_encode(['error' => 'Not a PRG, ZIP, D64, or SEQ file']);
    })->where(['id' => '[0-9]+']);


    /**
     * GET /api/files/{id}/zip-contents
     * List non-directory entries inside a .zip file.
     * Response: {"entries":[{"path":"...","name":"...","size":int},...]}
     */
    SimpleRouter::get('/files/{id}/zip-contents', function($id) {
        $shareArea     = trim($_GET['share_area'] ?? '');
        $shareFilename = trim($_GET['share_filename'] ?? '');
        $viaShare      = false;

        $auth = new Auth();
        $user = $auth->getCurrentUser();

        $manager = new \BinktermPHP\FileAreaManager();

        if (!$user && $shareArea !== '' && $shareFilename !== '') {
            $shareResult = $manager->getSharedFile($shareArea, $shareFilename, null);
            if ($shareResult['success'] && (int)($shareResult['file']['id'] ?? 0) === (int)$id) {
                $viaShare = true;
            }
        }

        // Allow guests on public areas
        $viaPublicArea = false;
        if (!$user && !$viaShare) {
            $checkFile = $manager->getFileById((int)$id);
            if ($checkFile) {
                $checkArea = $manager->getFileAreaById($checkFile['file_area_id']);
                if (!empty($checkArea['is_public']) && empty($checkArea['is_private'])) {
                    $viaPublicArea = true;
                }
            }
        }

        if (!$user && !$viaShare && !$viaPublicArea) {
            RouteHelper::requireAuth();
            return;
        }

        header('Content-Type: application/json');

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            echo json_encode(['error' => 'Feature disabled']);
            return;
        }

        $file = $manager->getFileById((int)$id);
        if (!$file || $file['status'] !== 'approved') {
            http_response_code(404);
            echo json_encode(['error' => 'File not found']);
            return;
        }

        if (!$viaShare) {
            $userId  = $user['user_id'] ?? $user['id'] ?? null;
            $isAdmin = !empty($user['is_admin']);
            if (!$manager->canAccessFileArea($file['file_area_id'], $userId, $isAdmin)) {
                http_response_code(403);
                echo json_encode(['error' => 'Access denied']);
                return;
            }
        }

        $storagePath = $manager->resolveFilePath($file);
        if (!file_exists($storagePath)) {
            http_response_code(404);
            echo json_encode(['error' => 'File not found on disk']);
            return;
        }

        $ext = strtolower(pathinfo($file['filename'], PATHINFO_EXTENSION));
        if ($ext !== 'zip') {
            echo json_encode(['entries' => [], 'total' => 0]);
            return;
        }

        $result = \BinktermPHP\ArchiveReader::listContents($storagePath, 'zip');
        echo json_encode(['entries' => $result['entries'], 'total' => $result['total']]);
    })->where(['id' => '[0-9]+']);

    /**
     * GET /api/files/{id}/zip-entry?path=subdir/file.txt
     * Serve a single entry from inside a .zip file for inline preview.
     * Applies the same content-type / encoding logic as /preview for known types.
     * Unknown types are served as attachment (download).
     */
    SimpleRouter::get('/files/{id}/zip-entry', function($id) {
        $shareArea     = trim($_GET['share_area'] ?? '');
        $shareFilename = trim($_GET['share_filename'] ?? '');
        $viaShare      = false;

        $auth = new Auth();
        $user = $auth->getCurrentUser();

        $manager = new \BinktermPHP\FileAreaManager();

        if (!$user && $shareArea !== '' && $shareFilename !== '') {
            $shareResult = $manager->getSharedFile($shareArea, $shareFilename, null);
            if ($shareResult['success'] && (int)($shareResult['file']['id'] ?? 0) === (int)$id) {
                $viaShare = true;
            }
        }

        // Allow guests on public areas
        $viaPublicArea = false;
        if (!$user && !$viaShare) {
            $checkFile = $manager->getFileById((int)$id);
            if ($checkFile) {
                $checkArea = $manager->getFileAreaById($checkFile['file_area_id']);
                if (!empty($checkArea['is_public']) && empty($checkArea['is_private'])) {
                    $viaPublicArea = true;
                }
            }
        }

        if (!$user && !$viaShare && !$viaPublicArea) {
            RouteHelper::requireAuth();
            return;
        }

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            echo 'Feature disabled';
            return;
        }

        $file = $manager->getFileById((int)$id);
        if (!$file || $file['status'] !== 'approved') {
            http_response_code(404);
            echo 'File not found';
            return;
        }

        if (!$viaShare && !$viaPublicArea) {
            $userId  = $user['user_id'] ?? $user['id'] ?? null;
            $isAdmin = !empty($user['is_admin']);
            if (!$manager->canAccessFileArea($file['file_area_id'], $userId, $isAdmin)) {
                http_response_code(403);
                echo 'Access denied';
                return;
            }
        }

        $storagePath = $manager->resolveFilePath($file);
        if (!file_exists($storagePath)) {
            http_response_code(404);
            echo 'File not found on disk';
            return;
        }

        $zipExt = strtolower(pathinfo($file['filename'], PATHINFO_EXTENSION));
        if ($zipExt !== 'zip') {
            http_response_code(400);
            echo 'Not a ZIP file';
            return;
        }

        $entryPath = $_GET['path'] ?? '';
        // Basic safety: reject empty paths or anything with directory traversal
        if ($entryPath === '' || str_contains($entryPath, '..')) {
            http_response_code(400);
            echo 'Invalid path';
            return;
        }

        // Normalize path separators (some ZIPs use backslashes)
        $entryPath = str_replace('\\', '/', $entryPath);

        try {
            $content = \BinktermPHP\ArchiveReader::extractEntry($storagePath, $entryPath, 'zip');
        } catch (\BinktermPHP\ArchiveLegacyCompressionException $e) {
            http_response_code(415);
            header('Content-Type: application/json');
            echo json_encode([
                'error'       => 'legacy_compression',
                'comp_method' => $e->compMethod,
                'message'     => 'Entry uses an unsupported legacy compression method and cannot be extracted.',
            ]);
            return;
        }

        if ($content === false) {
            http_response_code(404);
            echo 'Entry not found';
            return;
        }

        \BinktermPHP\ArchiveReader::serveContent($content, basename($entryPath));
    })->where(['id' => '[0-9]+']);

    /**
     * GET /api/files/{id}/archive-contents
     * List entries in any supported archive format, detected by magic bytes.
     * Response: {"type":"zip","label":"ZIP","entries":[...],"total":int}
     */
    SimpleRouter::get('/files/{id}/archive-contents', function($id) {
        $shareArea     = trim($_GET['share_area'] ?? '');
        $shareFilename = trim($_GET['share_filename'] ?? '');
        $viaShare      = false;

        $auth = new Auth();
        $user = $auth->getCurrentUser();

        $manager = new \BinktermPHP\FileAreaManager();

        if (!$user && $shareArea !== '' && $shareFilename !== '') {
            $shareResult = $manager->getSharedFile($shareArea, $shareFilename, null);
            if ($shareResult['success'] && (int)($shareResult['file']['id'] ?? 0) === (int)$id) {
                $viaShare = true;
            }
        }

        $viaPublicArea = false;
        if (!$user && !$viaShare) {
            $checkFile = $manager->getFileById((int)$id);
            if ($checkFile) {
                $checkArea = $manager->getFileAreaById($checkFile['file_area_id']);
                if (!empty($checkArea['is_public']) && empty($checkArea['is_private'])) {
                    $viaPublicArea = true;
                }
            }
        }

        if (!$user && !$viaShare && !$viaPublicArea) {
            RouteHelper::requireAuth();
            return;
        }

        header('Content-Type: application/json');

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            echo json_encode(['error' => 'Feature disabled']);
            return;
        }

        $file = $manager->getFileById((int)$id);
        if (!$file || $file['status'] !== 'approved') {
            http_response_code(404);
            echo json_encode(['error' => 'File not found']);
            return;
        }

        if (!$viaShare && !$viaPublicArea) {
            $userId  = $user['user_id'] ?? $user['id'] ?? null;
            $isAdmin = !empty($user['is_admin']);
            if (!$manager->canAccessFileArea($file['file_area_id'], $userId, $isAdmin)) {
                http_response_code(403);
                echo json_encode(['error' => 'Access denied']);
                return;
            }
        }

        $storagePath = $manager->resolveFilePath($file);
        if (!file_exists($storagePath)) {
            http_response_code(404);
            echo json_encode(['error' => 'File not found on disk']);
            return;
        }

        $type = \BinktermPHP\ArchiveReader::detectType($storagePath);
        if ($type === null) {
            http_response_code(415);
            echo json_encode(['error' => 'not_an_archive']);
            return;
        }

        // Non-ZIP listing requires shelling out to 7z which can be slow on large files.
        // Enforce a configurable size cap; ZIP is exempt because it reads only the index.
        if ($type !== 'zip') {
            $maxBytes = (int)\BinktermPHP\Config::env('ARCHIVE_LIST_MAX_SIZE', '20971520');
            if ($maxBytes > 0 && filesize($storagePath) > $maxBytes) {
                http_response_code(413);
                echo json_encode([
                    'error'    => 'file_too_large',
                    'max_size' => $maxBytes,
                    'type'     => $type,
                    'label'    => \BinktermPHP\ArchiveReader::typeLabel($type),
                ]);
                return;
            }
        }

        $result = \BinktermPHP\ArchiveReader::listContents($storagePath, $type);

        if (!empty($result['tool_unavailable'])) {
            http_response_code(503);
            echo json_encode(['error' => 'tool_unavailable', 'type' => $type, 'label' => \BinktermPHP\ArchiveReader::typeLabel($type)]);
            return;
        }

        echo json_encode([
            'type'    => $type,
            'label'   => \BinktermPHP\ArchiveReader::typeLabel($type),
            'entries' => $result['entries'],
            'total'   => $result['total'],
        ]);
    })->where(['id' => '[0-9]+']);

    /**
     * GET /api/files/{id}/archive-entry?path=subdir/file.txt
     * Serve a single entry from any supported archive, detected by magic bytes.
     */
    SimpleRouter::get('/files/{id}/archive-entry', function($id) {
        $shareArea     = trim($_GET['share_area'] ?? '');
        $shareFilename = trim($_GET['share_filename'] ?? '');
        $viaShare      = false;

        $auth = new Auth();
        $user = $auth->getCurrentUser();

        $manager = new \BinktermPHP\FileAreaManager();

        if (!$user && $shareArea !== '' && $shareFilename !== '') {
            $shareResult = $manager->getSharedFile($shareArea, $shareFilename, null);
            if ($shareResult['success'] && (int)($shareResult['file']['id'] ?? 0) === (int)$id) {
                $viaShare = true;
            }
        }

        $viaPublicArea = false;
        if (!$user && !$viaShare) {
            $checkFile = $manager->getFileById((int)$id);
            if ($checkFile) {
                $checkArea = $manager->getFileAreaById($checkFile['file_area_id']);
                if (!empty($checkArea['is_public']) && empty($checkArea['is_private'])) {
                    $viaPublicArea = true;
                }
            }
        }

        if (!$user && !$viaShare && !$viaPublicArea) {
            RouteHelper::requireAuth();
            return;
        }

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            echo 'Feature disabled';
            return;
        }

        $file = $manager->getFileById((int)$id);
        if (!$file || $file['status'] !== 'approved') {
            http_response_code(404);
            echo 'File not found';
            return;
        }

        if (!$viaShare && !$viaPublicArea) {
            $userId  = $user['user_id'] ?? $user['id'] ?? null;
            $isAdmin = !empty($user['is_admin']);
            if (!$manager->canAccessFileArea($file['file_area_id'], $userId, $isAdmin)) {
                http_response_code(403);
                echo 'Access denied';
                return;
            }
        }

        $storagePath = $manager->resolveFilePath($file);
        if (!file_exists($storagePath)) {
            http_response_code(404);
            echo 'File not found on disk';
            return;
        }

        $entryPath = $_GET['path'] ?? '';
        $isAbsPath = str_starts_with($entryPath, '/') || str_starts_with($entryPath, '\\')
            || (bool) preg_match('/^[A-Za-z]:[\/\\\\]/', $entryPath);
        if ($entryPath === '' || str_contains($entryPath, '..') || $isAbsPath) {
            http_response_code(400);
            echo 'Invalid path';
            return;
        }
        $entryPath = str_replace('\\', '/', $entryPath);

        $type = \BinktermPHP\ArchiveReader::detectType($storagePath);
        if ($type === null) {
            http_response_code(415);
            echo 'Not a recognised archive';
            return;
        }

        try {
            $content = \BinktermPHP\ArchiveReader::extractEntry($storagePath, $entryPath, $type);
        } catch (\BinktermPHP\ArchiveLegacyCompressionException $e) {
            http_response_code(415);
            header('Content-Type: application/json');
            echo json_encode([
                'error'       => 'legacy_compression',
                'comp_method' => $e->compMethod,
                'message'     => 'Entry uses an unsupported legacy compression method and cannot be extracted.',
            ]);
            return;
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'tool_unavailable') {
                http_response_code(503);
                header('Content-Type: application/json');
                echo json_encode(['error' => 'tool_unavailable']);
                return;
            }
            throw $e;
        }

        if ($content === false) {
            http_response_code(404);
            echo 'Entry not found';
            return;
        }

        \BinktermPHP\ArchiveReader::serveContent($content, basename($entryPath));
    })->where(['id' => '[0-9]+']);

    /**
     * POST /api/files/{id}/share
     * Create a share link for a file (auth required). Returns existing share if one exists.
     */
    SimpleRouter::post('/files/{id}/share', function($id) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $user));
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $expiresHours = isset($input['expires_hours']) && $input['expires_hours'] !== ''
            ? (int)$input['expires_hours']
            : null;

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $manager = new \BinktermPHP\FileAreaManager();
        $freqAccessible = isset($input['freq_accessible']) ? (bool)$input['freq_accessible'] : true;
        $result = $manager->createFileShare((int)$id, (int)$userId, $expiresHours, $freqAccessible);
        $result = apiLocalizeErrorPayload($result, $user);

        if (!$result['success']) {
            http_response_code(400);
        }
        echo json_encode($result);
    })->where(['id' => '[0-9]+']);

    /**
     * GET /api/files/shared/check/{fileId}
     * Check if the current user has an active share for a file (auth required).
     * Returns the share URL (area/filename format) if found.
     */
    SimpleRouter::get('/files/shared/check/{fileId}', function($fileId) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $user));
            return;
        }

        $userId  = $user['user_id'] ?? $user['id'] ?? null;
        $isAdmin = !empty($user['is_admin']);
        $manager = new \BinktermPHP\FileAreaManager();
        $share   = $manager->getExistingFileShare((int)$fileId);

        if ($share) {
            // Need the file's area tag and filename to build the URL
            $file = $manager->getFileById((int)$fileId);
            $shareUrl = $file
                ? \BinktermPHP\Config::getSiteUrl()
                    . '/shared/file/'
                    . rawurlencode($file['area_tag'])
                    . '/'
                    . rawurlencode($file['filename'])
                : null;

            echo json_encode([
                'success'    => true,
                'share_id'   => (int)$share['id'],
                'share_url'  => $shareUrl,
                'access_count' => (int)($share['access_count'] ?? 0),
                'last_accessed_at' => $share['last_accessed_at'] ?? null,
                'can_revoke' => $isAdmin || (int)$share['shared_by_user_id'] === (int)$userId,
            ]);
        } else {
            echo json_encode([
                'success' => true,
                'exists' => false
            ]);
        }
    })->where(['fileId' => '[0-9]+']);

    /**
     * GET /api/files/shared/{area}/{filename}
     * Get shared file info by area tag and filename (no auth required).
     */
    SimpleRouter::get('/files/shared/{area}/{filename}', function($area, $filename) {
        header('Content-Type: application/json');
        $auth = new \BinktermPHP\Auth();
        $currentUser = $auth->getCurrentUser();

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $currentUser));
            return;
        }

        $requestingUserId = $currentUser ? ($currentUser['user_id'] ?? $currentUser['id'] ?? null) : null;

        $manager = new \BinktermPHP\FileAreaManager();
        $result  = $manager->getSharedFile($area, $filename, $requestingUserId, false);
        $result = apiLocalizeErrorPayload($result, $user);

        if (!$result['success']) {
            http_response_code(404);
        }
        echo json_encode($result);
    })->where(['area' => '[A-Za-z0-9@._-]+', 'filename' => '[A-Za-z0-9._-]+']);

    /**
     * DELETE /api/files/shares/{shareId}
     * Revoke a file share (auth required, owner or admin).
     */
    SimpleRouter::delete('/files/shares/{shareId}', function($shareId) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $user));
            return;
        }

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $isAdmin = !empty($user['is_admin']);

        $manager = new \BinktermPHP\FileAreaManager();
        $revoked = $manager->revokeFileShare((int)$shareId, (int)$userId, $isAdmin);

        if (!$revoked) {
            http_response_code(404);
            apiError('errors.files.share_not_found_or_forbidden', apiLocalizedText('errors.files.share_not_found_or_forbidden', 'Share link not found or not permitted', $user));
            return;
        }
        echo json_encode([
            'success' => true,
            'message_code' => 'ui.files.share_revoked'
        ]);
    })->where(['shareId' => '[0-9]+']);

    SimpleRouter::post('/files/upload', function() {
        $user = RouteHelper::requireAuth();

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $user));
            return;
        }

        header('Content-Type: application/json');

        $ownerId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $uploadCostCharged = false;
        $uploadCost = 0;

        try {
            if (!isset($_FILES['file'])) {
                throw new \Exception('No file uploaded');
            }

            $fileAreaId = (int)($_POST['file_area_id'] ?? 0);
            $shortDescription = trim($_POST['short_description'] ?? '');
            $longDescription = trim($_POST['long_description'] ?? '');

            if (!$fileAreaId) {
                throw new \Exception('File area ID is required');
            }

            if (empty($shortDescription)) {
                throw new \Exception('Short description is required');
            }

            // Check upload permissions for this file area
            $manager = new \BinktermPHP\FileAreaManager();
            $fileArea = $manager->getFileAreaById($fileAreaId);

            if (!$fileArea) {
                throw new \Exception('File area not found');
            }

            $uploadPermission = $fileArea['upload_permission'] ?? \BinktermPHP\FileAreaManager::UPLOAD_USERS_ALLOWED;
            $isAdmin = ($user['is_admin'] ?? false) === true || ($user['is_admin'] ?? 0) === 1;

            if (!$manager->canAccessFileArea($fileAreaId, $ownerId, $isAdmin)) {
                throw new \Exception('Access denied to this file area');
            }

            // Check upload permission
            if ($uploadPermission === \BinktermPHP\FileAreaManager::UPLOAD_READ_ONLY) {
                throw new \Exception('This file area is read-only. Uploads are not permitted.');
            } elseif ($uploadPermission === \BinktermPHP\FileAreaManager::UPLOAD_ADMIN_ONLY && !$isAdmin) {
                throw new \Exception('Only administrators can upload files to this area.');
            }

            // Get user's FidoNet address or username
            $uploadedBy = $user['username'] ?? 'Unknown';
            $ownerId = (int)($user['user_id'] ?? $user['id'] ?? 0);
            $uploadCost = UserCredit::isEnabled() ? UserCredit::getCreditCost('file_upload', 0) : 0;
            $uploadReward = UserCredit::isEnabled() ? UserCredit::getRewardAmount('file_upload', 0) : 0;
            $isOwnPrivateArea = !empty($fileArea['is_private']) && (string)($fileArea['tag'] ?? '') === ('PRIVATE_USER_' . $ownerId);
            $initialStatus = ($isAdmin || $isOwnPrivateArea) ? 'approved' : 'pending';

            if ($uploadCost > 0) {
                $uploadCostCharged = UserCredit::debit(
                    $ownerId,
                    $uploadCost,
                    "Uploaded file cost: " . ($_FILES['file']['name'] ?? 'unknown'),
                    null,
                    UserCredit::TYPE_PAYMENT
                );
                if (!$uploadCostCharged) {
                    throw new \Exception('Insufficient credits for file upload');
                }
            }

            $fileId = $manager->uploadFile(
                $fileAreaId,
                $_FILES['file'],
                $shortDescription,
                $longDescription,
                $uploadedBy,
                $ownerId,
                $initialStatus
            );

            if ($uploadReward > 0 && $initialStatus === 'approved') {
                $creditSuccess = UserCredit::credit(
                    $ownerId,
                    $uploadReward,
                    "Upload reward: " . ($_FILES['file']['name'] ?? 'unknown'),
                    null,
                    UserCredit::TYPE_SYSTEM_REWARD
                );
                if (!$creditSuccess) {
                    getServerLogger()->error("Failed to award file upload credits for user {$ownerId} and file {$fileId}");
                }
            }

            ActivityTracker::track($ownerId, ActivityTracker::TYPE_FILE_UPLOAD, (int)$fileId, $_FILES['file']['name'] ?? null, ['file_area_id' => $fileAreaId]);

            echo json_encode([
                'success' => true,
                'file_id' => $fileId,
                'status' => $initialStatus,
                'approval_required' => $initialStatus === 'pending',
                'message_code' => $initialStatus === 'pending'
                    ? 'ui.files.upload_pending_approval'
                    : 'ui.api.files.uploaded'
            ]);

        } catch (\Exception $e) {
            if ($uploadCostCharged && $uploadCost > 0) {
                UserCredit::credit(
                    $ownerId,
                    $uploadCost,
                    'Refund: File upload failed',
                    null,
                    UserCredit::TYPE_REFUND
                );
            }

            http_response_code(400);
            $message = $e->getMessage();
            if ($message === 'No file uploaded') {
                apiError('errors.files.upload.no_file', apiLocalizedText('errors.files.upload.no_file', 'No file uploaded', $user));
            } elseif ($message === 'File area ID is required') {
                apiError('errors.files.upload.area_id_required', apiLocalizedText('errors.files.upload.area_id_required', 'File area ID is required', $user));
            } elseif ($message === 'Short description is required') {
                apiError('errors.files.upload.short_description_required', apiLocalizedText('errors.files.upload.short_description_required', 'Short description is required', $user));
            } elseif ($message === 'File area not found') {
                apiError('errors.files.upload.area_not_found', apiLocalizedText('errors.files.upload.area_not_found', 'File area not found', $user));
            } elseif ($message === 'This file area is read-only. Uploads are not permitted.') {
                apiError('errors.files.upload.read_only', apiLocalizedText('errors.files.upload.read_only', 'This file area is read-only', $user));
            } elseif ($message === 'Only administrators can upload files to this area.') {
                apiError('errors.files.upload.admin_only', apiLocalizedText('errors.files.upload.admin_only', 'Only administrators can upload files to this area', $user));
            } elseif ($message === 'Access denied to this file area') {
                apiError('errors.files.access_denied', apiLocalizedText('errors.files.access_denied', 'Access denied to this file area', $user), 403);
            } elseif ($message === 'Insufficient credits for file upload') {
                apiError('errors.files.upload.insufficient_credits', apiLocalizedText('errors.files.upload.insufficient_credits', 'Insufficient credits to upload this file', $user), 402);
            } elseif ($message === 'File rejected: virus detected.') {
                \BinktermPHP\Admin\AdminDaemonClient::log('WARNING', 'Infected file upload rejected', [
                    'username'  => $user['username'] ?? 'unknown',
                    'filename'  => $_FILES['file']['name'] ?? 'unknown',
                    'file_area' => $_POST['file_area_id'] ?? 'unknown',
                ]);
                http_response_code(422);
                apiError('errors.files.upload.virus_detected', apiLocalizedText('errors.files.upload.virus_detected', 'File rejected: virus detected', $user));
            } else {
                getServerLogger()->error("File upload error: " . $message);
                apiError('errors.files.upload.failed', apiLocalizedText('errors.files.upload.failed', 'Failed to upload file', $user));
            }
        }
    });

    /**
     * POST /api/files/add-link
     * Add an external URL link to a file area.
     */
    SimpleRouter::post('/files/add-link', function() {
        $user = RouteHelper::requireAuth();

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $user));
            return;
        }

        header('Content-Type: application/json');

        $ownerId          = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $uploadCostCharged = false;
        $uploadCost       = 0;

        try {
            $body             = json_decode(file_get_contents('php://input'), true) ?? [];
            $fileAreaId       = (int)($body['file_area_id'] ?? 0);
            $url              = trim($body['url'] ?? '');
            $fileName         = trim($body['file_name'] ?? '');
            $shortDescription = trim($body['short_description'] ?? '');
            $longDescription  = trim($body['long_description'] ?? '');

            if (!$fileAreaId) {
                throw new \Exception('File area ID is required');
            }

            if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
                throw new \Exception('A valid URL is required');
            }

            if (empty($shortDescription)) {
                throw new \Exception('Short description is required');
            }

            $manager    = new \BinktermPHP\FileAreaManager();
            $fileArea   = $manager->getFileAreaById($fileAreaId);

            if (!$fileArea) {
                throw new \Exception('File area not found');
            }

            $uploadPermission = $fileArea['upload_permission'] ?? \BinktermPHP\FileAreaManager::UPLOAD_USERS_ALLOWED;
            $isAdmin          = ($user['is_admin'] ?? false) === true || ($user['is_admin'] ?? 0) === 1;

            if (!$manager->canAccessFileArea($fileAreaId, $ownerId, $isAdmin)) {
                throw new \Exception('Access denied to this file area');
            }

            if ($uploadPermission === \BinktermPHP\FileAreaManager::UPLOAD_READ_ONLY) {
                throw new \Exception('This file area is read-only. Uploads are not permitted.');
            } elseif ($uploadPermission === \BinktermPHP\FileAreaManager::UPLOAD_ADMIN_ONLY && !$isAdmin) {
                throw new \Exception('Only administrators can upload files to this area.');
            }

            $uploadedBy    = $user['username'] ?? 'Unknown';
            $uploadCost    = UserCredit::isEnabled() ? UserCredit::getCreditCost('file_upload', 0) : 0;
            $uploadReward  = UserCredit::isEnabled() ? UserCredit::getRewardAmount('file_upload', 0) : 0;
            $isOwnPrivateArea = !empty($fileArea['is_private']) && (string)($fileArea['tag'] ?? '') === ('PRIVATE_USER_' . $ownerId);
            $initialStatus = ($isAdmin || $isOwnPrivateArea) ? 'approved' : 'pending';

            if ($uploadCost > 0) {
                $uploadCostCharged = UserCredit::debit(
                    $ownerId,
                    $uploadCost,
                    'Added link: ' . $url,
                    null,
                    UserCredit::TYPE_PAYMENT
                );
                if (!$uploadCostCharged) {
                    throw new \Exception('Insufficient credits for file upload');
                }
            }

            $fileId = $manager->addUrlLink(
                $fileAreaId,
                $url,
                $shortDescription,
                $longDescription,
                $uploadedBy,
                $ownerId,
                $initialStatus,
                $fileName
            );

            if ($uploadReward > 0 && $initialStatus === 'approved') {
                $creditSuccess = UserCredit::credit(
                    $ownerId,
                    $uploadReward,
                    'Link reward: ' . $url,
                    null,
                    UserCredit::TYPE_SYSTEM_REWARD
                );
                if (!$creditSuccess) {
                    getServerLogger()->error("Failed to award link upload credits for user {$ownerId} and file {$fileId}");
                }
            }

            ActivityTracker::track($ownerId, ActivityTracker::TYPE_FILE_UPLOAD, (int)$fileId, $url, ['file_area_id' => $fileAreaId]);

            echo json_encode([
                'success'          => true,
                'file_id'          => $fileId,
                'status'           => $initialStatus,
                'approval_required' => $initialStatus === 'pending',
                'message_code'     => $initialStatus === 'pending'
                    ? 'ui.files.upload_pending_approval'
                    : 'ui.files.link_added',
            ]);

        } catch (\Exception $e) {
            if ($uploadCostCharged && $uploadCost > 0) {
                UserCredit::credit(
                    $ownerId,
                    $uploadCost,
                    'Refund: Link add failed',
                    null,
                    UserCredit::TYPE_REFUND
                );
            }

            http_response_code(400);
            $message = $e->getMessage();
            if ($message === 'File area ID is required') {
                apiError('errors.files.upload.area_id_required', apiLocalizedText('errors.files.upload.area_id_required', 'File area ID is required', $user));
            } elseif ($message === 'A valid URL is required') {
                apiError('errors.files.link.invalid_url', apiLocalizedText('errors.files.link.invalid_url', 'A valid URL is required', $user));
            } elseif ($message === 'Short description is required') {
                apiError('errors.files.upload.short_description_required', apiLocalizedText('errors.files.upload.short_description_required', 'Short description is required', $user));
            } elseif ($message === 'File area not found') {
                apiError('errors.files.upload.area_not_found', apiLocalizedText('errors.files.upload.area_not_found', 'File area not found', $user));
            } elseif ($message === 'This file area is read-only. Uploads are not permitted.') {
                apiError('errors.files.upload.read_only', apiLocalizedText('errors.files.upload.read_only', 'This file area is read-only', $user));
            } elseif ($message === 'Only administrators can upload files to this area.') {
                apiError('errors.files.upload.admin_only', apiLocalizedText('errors.files.upload.admin_only', 'Only administrators can upload files to this area', $user));
            } elseif ($message === 'Access denied to this file area') {
                apiError('errors.files.access_denied', apiLocalizedText('errors.files.access_denied', 'Access denied to this file area', $user), 403);
            } elseif ($message === 'Insufficient credits for file upload') {
                apiError('errors.files.upload.insufficient_credits', apiLocalizedText('errors.files.upload.insufficient_credits', 'Insufficient credits to upload this file', $user), 402);
            } else {
                getServerLogger()->error("Add link error: " . $message);
                apiError('errors.files.link.add_failed', apiLocalizedText('errors.files.link.add_failed', 'Failed to add link', $user));
            }
        }
    });

    /**
     * POST /api/files/fetch-url-meta
     * Fetch title and description metadata for a URL (server-side to avoid CORS).
     * Returns short_description (page title) and long_description (og:description).
     */
    SimpleRouter::post('/files/fetch-url-meta', function() {
        $user = RouteHelper::requireAuth();

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $user));
            return;
        }

        header('Content-Type: application/json');

        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        $url  = trim($body['url'] ?? '');

        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            http_response_code(400);
            apiError('errors.files.link.invalid_url', apiLocalizedText('errors.files.link.invalid_url', 'A valid URL is required', $user));
            return;
        }

        $shortDescription = '';
        $longDescription  = '';
        $ogImageUrl       = '';

        // YouTube blocks HTML scrapers from datacenter IPs; use their oEmbed API instead.
        $parsedHost = strtolower(parse_url($url, PHP_URL_HOST) ?? '');
        $isYoutube  = in_array($parsedHost, ['www.youtube.com', 'youtube.com', 'youtu.be', 'm.youtube.com'], true);

        if ($isYoutube) {
            $oembedUrl = 'https://www.youtube.com/oembed?url=' . urlencode($url) . '&format=json';
            $ctx = stream_context_create([
                'http' => [
                    'timeout'    => 8,
                    'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                    'method'     => 'GET',
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $json = @file_get_contents($oembedUrl, false, $ctx);
            if ($json !== false && $json !== '') {
                $data = json_decode($json, true) ?? [];
                $shortDescription = mb_substr(trim($data['title'] ?? ''), 0, 255);
                $thumbUrl = $data['thumbnail_url'] ?? '';
                if ($thumbUrl !== '' && filter_var($thumbUrl, FILTER_VALIDATE_URL)) {
                    $ogImageUrl = $thumbUrl;
                }
            }
        } else {
            // Generic HTML scrape for non-YouTube URLs
            $ctx = stream_context_create([
                'http' => [
                    'timeout'         => 8,
                    'follow_location' => true,
                    'max_redirects'   => 5,
                    'user_agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                    'method'          => 'GET',
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);

            $html = @file_get_contents($url, false, $ctx);

            if ($html !== false && $html !== '') {
                $doc = new \DOMDocument();
                @$doc->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));

                $titles = $doc->getElementsByTagName('title');
                if ($titles->length > 0) {
                    $shortDescription = trim($titles->item(0)->textContent);
                }

                $metas = $doc->getElementsByTagName('meta');
                foreach ($metas as $meta) {
                    $prop    = strtolower((string)$meta->getAttribute('property'));
                    $name    = strtolower((string)$meta->getAttribute('name'));
                    $content = trim((string)$meta->getAttribute('content'));

                    if ($content === '') {
                        continue;
                    }

                    if ($prop === 'og:description' || $name === 'og:description') {
                        $longDescription = $content;
                    } elseif ($name === 'description' && $longDescription === '') {
                        $longDescription = $content;
                    } elseif (($prop === 'og:image' || $name === 'og:image') && $ogImageUrl === '') {
                        if (filter_var($content, FILTER_VALIDATE_URL)) {
                            $ogImageUrl = $content;
                        }
                    }
                }

                $shortDescription = mb_substr($shortDescription, 0, 255);
                $longDescription  = mb_substr($longDescription, 0, 2000);
            }
        }

        echo json_encode([
            'success'           => true,
            'short_description' => $shortDescription,
            'long_description'  => $longDescription,
            'og_image_url'      => $ogImageUrl,
        ]);
    });

    SimpleRouter::delete('/files/{id}/delete', function($id) {
        $user = RouteHelper::requireAuth();

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $user));
            return;
        }

        header('Content-Type: application/json');

        try {
            $userId = $user['user_id'] ?? $user['id'] ?? 0;
            $isAdmin = !empty($user['is_admin']);

            $manager = new \BinktermPHP\FileAreaManager();

            $fileToDelete = $manager->getFileById((int)$id);
            $sourceType = $fileToDelete['source_type'] ?? '';
            if ($fileToDelete && in_array($sourceType, ['iso_import', 'iso_subdir']) && !$isAdmin) {
                http_response_code(403);
                apiError('errors.files.iso_readonly', apiLocalizedText('errors.files.iso_readonly', 'ISO-backed files cannot be deleted', $user));
                return;
            }

            $manager->deleteFile((int)$id, $userId, $isAdmin);

            echo json_encode([
                'success' => true,
                'message_code' => 'ui.api.files.deleted'
            ]);

        } catch (\Exception $e) {
            http_response_code(403);
            apiError('errors.files.delete_failed', apiLocalizedText('errors.files.delete_failed', 'Failed to delete file', $user));
        }
    })->where(['id' => '[0-9]+']);

    /**
     * PUT /api/files/{id}/rename
     * Edit a file's name and/or description (auth required, owner or admin).
     * filename is optional — omit or send unchanged to skip rename.
     * short_description and long_description are optional; if short_description
     * is present it will be updated (and is required to be non-empty).
     */
    SimpleRouter::put('/files/{id}/rename', function($id) {
        $user = RouteHelper::requireAuth();

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $user));
            return;
        }

        header('Content-Type: application/json');

        $body         = json_decode(file_get_contents('php://input'), true) ?? [];
        $newFilename   = isset($body['filename']) ? trim($body['filename']) : null;
        $shortDesc     = isset($body['short_description']) ? trim($body['short_description']) : null;
        $longDesc      = isset($body['long_description'])  ? (trim($body['long_description']) ?: null) : null;
        $targetAreaId  = isset($body['file_area_id']) ? (int)$body['file_area_id'] : null;
        $newUrl        = array_key_exists('url', $body) ? trim($body['url']) : null;

        // Validate: filename must not be blank if provided
        if ($newFilename !== null && $newFilename === '') {
            http_response_code(400);
            apiError('errors.files.rename_filename_required', apiLocalizedText('errors.files.rename_filename_required', 'New filename is required', $user));
            return;
        }

        // Validate: short_description must not be blank if provided
        if ($shortDesc !== null && $shortDesc === '') {
            http_response_code(400);
            apiError('errors.files.short_description_required', apiLocalizedText('errors.files.short_description_required', 'Short description is required', $user));
            return;
        }

        // Validate: only admins may move files
        $isAdmin = !empty($user['is_admin']);
        if ($targetAreaId !== null && !$isAdmin) {
            http_response_code(403);
            apiError('errors.files.move_forbidden', apiLocalizedText('errors.files.move_forbidden', 'Only administrators can move files between areas', $user));
            return;
        }

        try {
            $userId   = $user['user_id'] ?? $user['id'] ?? 0;
            $manager  = new \BinktermPHP\FileAreaManager();

            // ISO-backed files: block rename and move; allow description edits only
            $fileToEdit = $manager->getFileById((int)$id);
            if ($fileToEdit && ($fileToEdit['source_type'] ?? '') === 'iso_import') {
                if ($newFilename !== null || $targetAreaId !== null) {
                    http_response_code(403);
                    apiError('errors.files.iso_readonly', apiLocalizedText('errors.files.iso_readonly', 'ISO-backed files cannot be renamed or moved', $user));
                    return;
                }
            }

            $response = ['success' => true];

            if ($newFilename !== null) {
                $manager->renameFile((int)$id, $newFilename, $userId, $isAdmin);
                $response['filename'] = basename($newFilename);
            }

            if ($shortDesc !== null) {
                $manager->updateFileDescription((int)$id, $shortDesc, $longDesc, $userId, $isAdmin);
                $response['short_description'] = $shortDesc;
                $response['long_description']  = $longDesc;
            }

            if ($targetAreaId !== null) {
                $manager->moveFile((int)$id, $targetAreaId, $isAdmin);
                $response['file_area_id'] = $targetAreaId;
            }

            if ($newUrl !== null && $isAdmin) {
                $manager->updateFileUrl((int)$id, $newUrl, $isAdmin);
                $response['url'] = $newUrl;
            }

            echo json_encode($response);

        } catch (\Exception $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'permission')) {
                http_response_code(403);
                apiError('errors.files.edit_forbidden', apiLocalizedText('errors.files.edit_forbidden', 'You do not have permission to edit this file', $user));
            } elseif (str_contains($msg, 'already exists in the target')) {
                http_response_code(409);
                apiError('errors.files.move_conflict', apiLocalizedText('errors.files.move_conflict', 'A file with that name already exists in the target area', $user));
            } elseif (str_contains($msg, 'already exists')) {
                http_response_code(409);
                apiError('errors.files.rename_conflict', apiLocalizedText('errors.files.rename_conflict', 'A file with that name already exists in this area', $user));
            } else {
                http_response_code(400);
                apiError('errors.files.edit_failed', apiLocalizedText('errors.files.edit_failed', 'Failed to update file', $user));
            }
        }
    })->where(['id' => '[0-9]+']);

    /**
     * POST /api/files/{id}/scan
     * Trigger an on-demand ClamAV virus scan for a file. Admin only.
     */
    SimpleRouter::post('/files/{id}/scan', function($id) {
        $user = RouteHelper::requireAuth();

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            apiError('errors.files.feature_disabled', apiLocalizedText('errors.files.feature_disabled', 'File areas feature is disabled', $user));
            return;
        }

        if (empty($user['is_admin'])) {
            http_response_code(403);
            apiError('errors.files.scan_forbidden', apiLocalizedText('errors.files.scan_forbidden', 'Admin access required to scan files', $user));
            return;
        }

        if (\BinktermPHP\Config::env('VIRUS_SCAN_DISABLED', 'false') === 'true') {
            http_response_code(403);
            apiError('errors.files.scan_disabled', apiLocalizedText('errors.files.scan_disabled', 'Virus scanning is disabled', $user));
            return;
        }

        header('Content-Type: application/json');

        try {
            $client = new \BinktermPHP\Admin\AdminDaemonClient();
            $result = $client->scanFile((int)$id);
            $client->close();

            echo json_encode([
                'success'   => true,
                'result'    => $result['result'] ?? null,
                'signature' => $result['signature'] ?? null,
                'scanned'   => $result['scanned'] ?? false,
            ]);
        } catch (\Exception $e) {
            getServerLogger()->error('[FileScan] Exception: ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.files.scan_failed', apiLocalizedText('errors.files.scan_failed', 'Virus scan failed', $user));
        }
    })->where(['id' => '[0-9]+']);

    /**
     * PUT /api/files/{id}/scan-status
     * Manually override the virus scan status for a file. Admin only.
     * Body: { status: 'not_scanned'|'clean'|'infected', signature?: string }
     */
    SimpleRouter::put('/files/{id}/scan-status', function($id) {
        $user = RouteHelper::requireAuth();

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404);
            return;
        }

        if (empty($user['is_admin'])) {
            http_response_code(403);
            apiError('errors.files.scan_forbidden', apiLocalizedText('errors.files.scan_forbidden', 'Admin access required', $user));
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $status = $input['status'] ?? '';
        $allowed = ['not_scanned', 'clean', 'infected'];
        if (!in_array($status, $allowed, true)) {
            http_response_code(400);
            apiError('errors.files.invalid_scan_status', apiLocalizedText('errors.files.invalid_scan_status', 'Invalid scan status', $user));
            return;
        }

        $db = \BinktermPHP\Database::getInstance()->getPdo();

        // Verify file exists
        $stmt = $db->prepare("SELECT id FROM files WHERE id = ?");
        $stmt->execute([(int)$id]);
        if (!$stmt->fetch()) {
            http_response_code(404);
            apiError('errors.files.not_found', apiLocalizedText('errors.files.not_found', 'File not found', $user));
            return;
        }

        if ($status === 'not_scanned') {
            $stmt = $db->prepare("
                UPDATE files SET virus_scanned = FALSE, virus_scan_result = NULL,
                                 virus_signature = NULL, virus_scanned_at = NULL
                WHERE id = ?
            ");
            $stmt->execute([(int)$id]);
        } else {
            $signature = ($status === 'infected') ? (trim($input['signature'] ?? '') ?: null) : null;
            $stmt = $db->prepare("
                UPDATE files SET virus_scanned = TRUE, virus_scan_result = ?,
                                 virus_signature = ?, virus_scanned_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$status, $signature, (int)$id]);
        }

        \BinktermPHP\Admin\AdminDaemonClient::log('INFO', "Admin manually set scan status for file {$id} to {$status}", [
            'user_id' => $user['user_id'],
            'file_id' => (int)$id,
            'status'  => $status,
        ]);

        header('Content-Type: application/json');
        echo json_encode(['success' => true]);
    })->where(['id' => '[0-9]+']);

    // -----------------------------------------------------------------------
    // File comments API
    // -----------------------------------------------------------------------

    /**
     * GET /api/files/{id}/comments
     * Fetch threaded echomail comments for a file.
     */
    SimpleRouter::get('/files/{id}/comments', function($id) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404); return;
        }

        $db = \BinktermPHP\Database::getInstance()->getPdo();

        // Load file and its linked comment echo area
        $stmt = $db->prepare("
            SELECT f.id, f.filename, f.file_hash, f.file_area_id,
                   fa.tag AS area_tag, fa.domain AS area_domain, fa.comment_echoarea_id,
                   e.tag AS echo_tag, e.domain AS echo_domain
            FROM files f
            JOIN file_areas fa ON f.file_area_id = fa.id
            LEFT JOIN echoareas e ON e.id = fa.comment_echoarea_id
            WHERE f.id = ?
        ");
        $stmt->execute([(int)$id]);
        $file = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$file) {
            http_response_code(404);
            apiError('errors.files.not_found', 'File not found');
            return;
        }

        if (empty($file['comment_echoarea_id'])) {
            echo json_encode(['enabled' => false, 'comments' => [], 'total' => 0]);
            return;
        }

        $echoareaId    = (int)$file['comment_echoarea_id'];
        $filename      = $file['filename'];
        $areaTag       = $file['area_tag'];
        $areaDomain    = $file['area_domain'] ?? '';
        $qualifiedTag  = $areaDomain !== '' ? "{$areaTag}@{$areaDomain}" : $areaTag;
        // Match both new format (AREANAME@domain FILENAME) and legacy format (AREANAME FILENAME)
        $kludgePattern        = '%' . "\x01" . 'FILEREF: ' . $qualifiedTag . ' ' . $filename . '%';
        $kludgePatternLegacy  = '%' . "\x01" . 'FILEREF: ' . $areaTag . ' ' . $filename . '%';

        // Find thread root(s) by FILEREF kludge or subject, then fetch entire thread
        // via recursive reply_to_id traversal so replies without the kludge are included.
        $stmt = $db->prepare("
            WITH RECURSIVE thread AS (
                -- Anchor: thread roots matched by kludge or subject (case-insensitive).
                -- Kludge match is not restricted to reply_to_id IS NULL because FTN
                -- reply-matching on the receiving server may set reply_to_id even on
                -- messages that were originally posted as thread roots.
                SELECT em.id, em.from_name, em.subject, em.message_text,
                       em.date_written, em.reply_to_id
                FROM echomail em
                WHERE em.echoarea_id = ?
                  AND (
                      em.kludge_lines LIKE ?
                      OR em.kludge_lines LIKE ?
                      OR (em.reply_to_id IS NULL AND LOWER(em.subject) = LOWER(?))
                  )
                UNION ALL
                -- Recursive: any reply whose parent is already in the thread
                SELECT em.id, em.from_name, em.subject, em.message_text,
                       em.date_written, em.reply_to_id
                FROM echomail em
                JOIN thread t ON em.reply_to_id = t.id
                WHERE em.echoarea_id = ?
            )
            SELECT DISTINCT * FROM thread ORDER BY date_written ASC
        ");
        $stmt->execute([$echoareaId, $kludgePattern, $kludgePatternLegacy, $filename, $echoareaId]);
        $messages = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $trimCommentBody = static function (?string $body): string {
            $text = str_replace(["\r\n", "\r"], "\n", (string)$body);
            $lines = explode("\n", $text);
            $lastSeparator = -1;

            foreach ($lines as $index => $line) {
                if (str_starts_with(trim($line), '---')) {
                    $lastSeparator = $index;
                }
            }

            if ($lastSeparator >= 0) {
                return implode("\n", array_slice($lines, 0, $lastSeparator));
            }

            return $text;
        };

        /**
         * Recursively build threaded comment tree up to 3 levels (0-indexed).
         * Replies beyond level 2 are rendered flat at level 2 on the frontend.
         */
        $buildTree = null;
        $buildTree = function(array $msgs, ?int $parentId, int $depth) use (&$buildTree, $trimCommentBody): array {
            $children = [];
            foreach ($msgs as $msg) {
                $msgParent = $msg['reply_to_id'] !== null ? (int)$msg['reply_to_id'] : null;
                if ($msgParent === $parentId) {
                    $childDepth = min($depth, 2);
                    $children[] = [
                        'id'           => (int)$msg['id'],
                        'from_name'    => $msg['from_name'],
                        'date_written' => $msg['date_written'],
                        'body'         => $trimCommentBody($msg['message_text']),
                        'level'        => $childDepth,
                        'children'     => $depth < 2 ? $buildTree($msgs, (int)$msg['id'], $depth + 1) : [],
                    ];
                }
            }
            return $children;
        };

        // Identify thread roots: no reply_to_id, or parent not in result set
        $msgIds = array_map('intval', array_column($messages, 'id'));
        $tree   = [];
        foreach ($messages as $root) {
            $parentId = $root['reply_to_id'] !== null ? (int)$root['reply_to_id'] : null;
            if ($parentId === null || !in_array($parentId, $msgIds, true)) {
                $tree[] = [
                    'id'           => (int)$root['id'],
                    'from_name'    => $root['from_name'],
                    'date_written' => $root['date_written'],
                    'body'         => $trimCommentBody($root['message_text']),
                    'level'        => 0,
                    'children'     => $buildTree($messages, (int)$root['id'], 1),
                ];
            }
        }

        $total = count($messages);

        // Lazily sync comment_count so the badge in the file listing stays accurate
        // even for comments received via FTN (which bypass the normal post path).
        if ((int)($file['comment_count'] ?? 0) !== $total) {
            $db->prepare("UPDATE files SET comment_count = ? WHERE id = ?")
               ->execute([$total, (int)$id]);
        }

        echo json_encode([
            'enabled'  => true,
            'total'    => $total,
            'comments' => $tree,
        ]);
    })->where(['id' => '[0-9]+']);

    /**
     * POST /api/files/{id}/comments
     * Post a comment on a file (creates thread root if none exists).
     */
    SimpleRouter::post('/files/{id}/comments', function($id) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
            http_response_code(404); return;
        }

        $input     = json_decode(file_get_contents('php://input'), true) ?? [];
        $body      = trim($input['body'] ?? '');
        $replyToId = isset($input['reply_to_id']) ? (int)$input['reply_to_id'] : null;

        if ($body === '') {
            http_response_code(400);
            apiError('errors.files.comment_body_required', 'Comment body is required');
            return;
        }

        $db = \BinktermPHP\Database::getInstance()->getPdo();

        // Load file and its linked comment echo area
        $stmt = $db->prepare("
            SELECT f.id, f.filename, f.file_hash, f.file_area_id,
                   fa.tag AS area_tag, fa.domain AS area_domain, fa.comment_echoarea_id,
                   e.tag AS echo_tag, e.domain AS echo_domain, e.is_sysop_only
            FROM files f
            JOIN file_areas fa ON f.file_area_id = fa.id
            LEFT JOIN echoareas e ON e.id = fa.comment_echoarea_id
            WHERE f.id = ?
        ");
        $stmt->execute([(int)$id]);
        $file = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$file) {
            http_response_code(404);
            apiError('errors.files.not_found', 'File not found');
            return;
        }

        if (empty($file['comment_echoarea_id'])) {
            http_response_code(403);
            apiError('errors.files.comments_not_enabled', 'Comments are not enabled for this file area');
            return;
        }

        // Respect area's sysop-only restriction
        if (!empty($file['is_sysop_only']) && empty($user['is_admin'])) {
            http_response_code(403);
            apiError('errors.files.comments_forbidden', 'You do not have permission to comment here');
            return;
        }

        $echoareaId  = (int)$file['comment_echoarea_id'];
        $echoTag     = $file['echo_tag'];
        $echoDomain  = $file['echo_domain'] ?? '';
        $filename    = $file['filename'];
        $areaTag     = $file['area_tag'];
        $areaDomain  = $file['area_domain'] ?? '';
        $qualifiedTag = $areaDomain !== '' ? "{$areaTag}@{$areaDomain}" : $areaTag;
        $fileHash    = $file['file_hash'] ?? '';
        $userId      = (int)($user['user_id'] ?? $user['id']);

        // Find existing thread root (by FILEREF kludge or subject, no parent).
        // Match both new qualified format (AREANAME@domain FILENAME) and legacy format.
        $kludgePattern       = '%' . "\x01" . 'FILEREF: ' . $qualifiedTag . ' ' . $filename . '%';
        $kludgePatternLegacy = '%' . "\x01" . 'FILEREF: ' . $areaTag . ' ' . $filename . '%';
        $stmt = $db->prepare("
            SELECT id FROM echomail
            WHERE echoarea_id = ?
              AND (kludge_lines LIKE ? OR kludge_lines LIKE ? OR subject = ?)
              AND reply_to_id IS NULL
            ORDER BY id ASC LIMIT 1
        ");
        $stmt->execute([$echoareaId, $kludgePattern, $kludgePatternLegacy, $filename]);
        $existingRoot = $stmt->fetch(\PDO::FETCH_ASSOC);
        $threadRootId = $existingRoot ? (int)$existingRoot['id'] : null;

        $handler = new MessageHandler();

        if ($replyToId !== null) {
            // Replying to a specific message — verify it belongs to this echoarea
            $stmt = $db->prepare("SELECT id FROM echomail WHERE id = ? AND echoarea_id = ?");
            $stmt->execute([$replyToId, $echoareaId]);
            if (!$stmt->fetch()) {
                http_response_code(400);
                apiError('errors.files.invalid_reply_target', 'Invalid reply target');
                return;
            }
            $result = $handler->postEchomail($userId, $echoTag, $echoDomain, 'All', $filename, $body, $replyToId, null, true);
        } else {
            // Top-level comment — always posted with no parent so "Leave a Comment"
            // always starts a new thread root, never forced into a reply chain.
            // The first top-level comment gets the FILEREF kludge prepended into
            // kludge_lines before the INSERT so it is included in the outbound spool.
            $prependKludges = '';
            if ($threadRootId === null) {
                $prependKludges = "\x01FILEREF: {$qualifiedTag} {$filename} {$fileHash}\r\n";
            }
            $result = $handler->postEchomail($userId, $echoTag, $echoDomain, 'All', $filename, $body, null, null, true, null, $prependKludges);
        }

        if (!$result) {
            http_response_code(500);
            apiError('errors.files.comment_post_failed', 'Failed to post comment');
            return;
        }

        // Increment cached comment count
        $db->prepare("UPDATE files SET comment_count = comment_count + 1 WHERE id = ?")
           ->execute([(int)$id]);

        echo json_encode(['success' => true]);
    })->where(['id' => '[0-9]+']);

    /**
     * POST /api/fileareas/{id}/comment-area
     * Admin: link, create, or unlink a comment echo area for a file area.
     * Body: { action: 'link', echoarea_id: 123 }
     *    OR { action: 'create', tag: 'MY-TAG', description: 'Optional' }
     *    OR { action: 'unlink' }
     */
    SimpleRouter::post('/fileareas/{id}/comment-area', function($id) {
        $user = RouteHelper::requireAdmin();
        header('Content-Type: application/json');

        $db     = \BinktermPHP\Database::getInstance()->getPdo();
        $input  = json_decode(file_get_contents('php://input'), true) ?? [];
        $action = $input['action'] ?? '';

        // Load file area
        $stmt = $db->prepare("SELECT id, tag, domain FROM file_areas WHERE id = ?");
        $stmt->execute([(int)$id]);
        $fileArea = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$fileArea) {
            http_response_code(404);
            apiError('errors.fileareas.not_found', apiLocalizedText('errors.fileareas.not_found', 'File area not found', $user));
            return;
        }

        $echoareaId = null;

        if ($action === 'unlink') {
            $echoareaId = null;

        } elseif ($action === 'link') {
            $echoareaId = (int)($input['echoarea_id'] ?? 0);
            if ($echoareaId <= 0) {
                http_response_code(400);
                apiError('errors.fileareas.comment_area_failed', 'echoarea_id is required');
                return;
            }
            $stmt = $db->prepare("SELECT id FROM echoareas WHERE id = ?");
            $stmt->execute([$echoareaId]);
            if (!$stmt->fetch()) {
                http_response_code(404);
                apiError('errors.fileareas.comment_area_failed', 'Echo area not found');
                return;
            }

        } elseif ($action === 'create') {
            $tag         = \BinktermPHP\EchoareaManager::normalizeTag((string)($input['tag'] ?? ''));
            $description = trim($input['description'] ?? '');

            if ($tag === '') {
                http_response_code(400);
                apiError('errors.fileareas.comment_area_failed', 'Tag is required');
                return;
            }

            if (!\BinktermPHP\EchoareaManager::isValidTag($tag)) {
                http_response_code(400);
                apiError('errors.fileareas.comment_area_failed', 'Invalid tag format');
                return;
            }

            if ($description === '') {
                $description = 'File comments for ' . $fileArea['tag'];
            }

            // LVLY_FILECHAT always gets lovlynet domain; other new areas are local
            $fileAreaDomain = strtolower(trim($fileArea['domain'] ?? ''));
            $isLovlynet     = ($fileAreaDomain === 'lovlynet' && $tag === 'LVLY_FILECHAT');
            $domain         = $isLovlynet ? 'lovlynet' : '';
            $isLocal        = !$isLovlynet;

            // Re-use existing area if tag already exists
            $stmt = $db->prepare("SELECT id FROM echoareas WHERE UPPER(tag) = ?");
            $stmt->execute([$tag]);
            $existing = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($existing) {
                $echoareaId = (int)$existing['id'];
            } else {
                $stmt = $db->prepare("
                    INSERT INTO echoareas (tag, description, color, is_active, is_local, is_sysop_only, domain, gemini_public)
                    VALUES (?, ?, '#28a745', TRUE, ?, FALSE, ?, FALSE)
                ");
                $stmt->execute([$tag, $description, $isLocal ? 'true' : 'false', $domain]);
                $echoareaId = (int)$db->lastInsertId();
            }

        } else {
            http_response_code(400);
            apiError('errors.fileareas.comment_area_failed', 'Invalid action');
            return;
        }

        // Persist the link
        $stmt = $db->prepare("UPDATE file_areas SET comment_echoarea_id = ? WHERE id = ?");
        $stmt->execute([$echoareaId, (int)$id]);

        // Backfill comment_count for all files in this area so badges appear
        // immediately without requiring each file to be viewed individually.
        if ($echoareaId !== null) {
            $areaTag      = $fileArea['tag'];
            $areaDomain   = $fileArea['domain'] ?? '';
            $qualifiedTag = $areaDomain !== '' ? "{$areaTag}@{$areaDomain}" : $areaTag;

            $filesStmt = $db->prepare("SELECT id, filename FROM files WHERE file_area_id = ?");
            $filesStmt->execute([(int)$id]);
            $areaFiles = $filesStmt->fetchAll(\PDO::FETCH_ASSOC);

            $countStmt = $db->prepare("
                SELECT COUNT(*) FROM echomail
                WHERE echoarea_id = ?
                  AND (kludge_lines LIKE ? OR kludge_lines LIKE ?)
            ");
            $updateStmt = $db->prepare("UPDATE files SET comment_count = ? WHERE id = ?");

            foreach ($areaFiles as $af) {
                $pat1 = '%' . "\x01" . 'FILEREF: ' . $qualifiedTag . ' ' . $af['filename'] . '%';
                $pat2 = '%' . "\x01" . 'FILEREF: ' . $areaTag . ' ' . $af['filename'] . '%';
                $countStmt->execute([$echoareaId, $pat1, $pat2]);
                $cnt = (int)$countStmt->fetchColumn();
                if ($cnt > 0) {
                    $updateStmt->execute([$cnt, $af['id']]);
                }
            }
        }

        echo json_encode(['success' => true, 'echoarea_id' => $echoareaId]);
    })->where(['id' => '[0-9]+']);

    /**
     * GET /api/echoareas/simple-list
     * Lightweight list of all echoareas for admin comboboxes (id, tag, description, domain).
     */
    SimpleRouter::get('/echoareas/simple-list', function() {
        RouteHelper::requireAdmin();
        header('Content-Type: application/json');

        $db   = \BinktermPHP\Database::getInstance()->getPdo();
        $stmt = $db->query("SELECT id, tag, description, domain FROM echoareas ORDER BY tag ASC");
        echo json_encode(['echoareas' => $stmt->fetchAll(\PDO::FETCH_ASSOC)]);
    });

    // Message API routes
    SimpleRouter::get('/messages/netmail', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $handler = new MessageHandler();
        $page = intval($_GET['page'] ?? 1);
        $filter = $_GET['filter'] ?? 'all';
        $threaded = isset($_GET['threaded']) && $_GET['threaded'] === 'true';
        $validSorts = ['date_desc', 'date_asc', 'subject', 'author'];
        $sort = in_array($_GET['sort'] ?? '', $validSorts, true) ? $_GET['sort'] : 'date_desc';
        $result = $handler->getNetmail($user['user_id'], $page, null, $filter, $threaded, $sort);
        $result = apiLocalizeErrorPayload($result, $user);
        echo json_encode($result);
    });

    // Statistics endpoints - must come before parameterized routes
    SimpleRouter::get('/messages/netmail/stats', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        // Get system's FidoNet address
        try {
            $binkpConfig = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();
            $systemAddress = $binkpConfig->getSystemAddress();
        } catch (\Exception $e) {
            $systemAddress = null;
        }

        // Total messages for user (received + sent)
        if ($systemAddress) {
            $totalStmt = $db->prepare("SELECT COUNT(*) as count FROM netmail WHERE user_id = ? OR from_address = ?");
            $totalStmt->execute([$userId, $systemAddress]);
        } else {
            $totalStmt = $db->prepare("SELECT COUNT(*) as count FROM netmail WHERE user_id = ?");
            $totalStmt->execute([$userId]);
        }
        $total = $totalStmt->fetch()['count'];

        // Unread messages (using message_read_status table)
        try {
            $binkpConfig = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();
            $myAddresses = $binkpConfig->getMyAddresses();
            $myAddresses[] = $binkpConfig->getSystemAddress();
        } catch (\Exception $e) {
            $myAddresses = [];
        }

        // A message is "mine to read" if it was routed to me by recipient user_id
        // (findTargetUser() can match by fidonet_address even when to_name is a nickname
        // that doesn't equal my username/real_name) OR by the legacy name+address match.
        //
        // user_id does NOT always mean "recipient": sendNetmail()/sendLocalSysopMessage() set
        // user_id to the SENDER for locally-delivered mail (same-system user-to-user, or a
        // message to the sysop), and that row's is_sent stays FALSE forever since there's
        // nothing to spool. So exclude rows where the querying user is identifiable as the
        // SENDER (from_name matches them AND from_address is one of our own addresses, i.e.
        // the row originated on this system) to avoid counting a user's own locally-sent
        // netmail as unread in their own account.
        if (!empty($myAddresses)) {
            $addressPlaceholders = implode(',', array_fill(0, count($myAddresses), '?'));
            $unreadStmt = $db->prepare("
                SELECT COUNT(*) as count
                FROM netmail n
                LEFT JOIN message_read_status mrs ON (mrs.message_id = n.id AND mrs.message_type = 'netmail' AND mrs.user_id = ?)
                WHERE mrs.read_at IS NULL
                  AND (
                        (n.user_id = ? AND NOT ((LOWER(n.from_name) = LOWER(?) OR LOWER(n.from_name) = LOWER(?)) AND n.from_address IN ($addressPlaceholders)))
                        OR ((LOWER(n.to_name) = LOWER(?) OR LOWER(n.to_name) = LOWER(?)) AND n.to_address IN ($addressPlaceholders))
                      )
                  AND NOT (n.user_id = ? AND n.deleted_by_sender = TRUE)
                  AND NOT ((LOWER(n.to_name) = LOWER(?) OR LOWER(n.to_name) = LOWER(?)) AND n.deleted_by_recipient = TRUE)
            ");
            $params = [$userId, $userId, $user['username'], $user['real_name']];
            $params = array_merge($params, $myAddresses);
            $params[] = $user['username'];
            $params[] = $user['real_name'];
            $params = array_merge($params, $myAddresses);
            $params[] = $userId;
            $params[] = $user['username'];
            $params[] = $user['real_name'];
            $unreadStmt->execute($params);
        } else {
            $unreadStmt = $db->prepare("
                SELECT COUNT(*) as count
                FROM netmail n
                LEFT JOIN message_read_status mrs ON (mrs.message_id = n.id AND mrs.message_type = 'netmail' AND mrs.user_id = ?)
                WHERE (
                        (n.user_id = ? AND NOT (LOWER(n.from_name) = LOWER(?) OR LOWER(n.from_name) = LOWER(?)))
                        OR (LOWER(n.to_name) = LOWER(?) OR LOWER(n.to_name) = LOWER(?))
                      )
                  AND mrs.read_at IS NULL
                  AND NOT (n.user_id = ? AND n.deleted_by_sender = TRUE)
                  AND NOT ((LOWER(n.to_name) = LOWER(?) OR LOWER(n.to_name) = LOWER(?)) AND n.deleted_by_recipient = TRUE)
            ");
            $unreadStmt->execute([$userId, $userId, $user['username'], $user['real_name'], $user['username'], $user['real_name'], $userId, $user['username'], $user['real_name']]);
        }
        $unread = $unreadStmt->fetch()['count'];

        // Sent messages
        if ($systemAddress) {
            $sentStmt = $db->prepare("SELECT COUNT(*) as count FROM netmail WHERE from_address = ?");
            $sentStmt->execute([$systemAddress]);
            $sent = $sentStmt->fetch()['count'];
        } else {
            $sent = 0;
        }

        // Saved messages — exclude soft-deleted rows
        $savedStmt = $db->prepare("
            SELECT COUNT(*) as count
            FROM saved_messages sav
            JOIN netmail n ON n.id = sav.message_id
            WHERE sav.user_id = ? AND sav.message_type = 'netmail'
              AND NOT ((n.user_id = ? AND n.deleted_by_sender = TRUE) OR
                       ((LOWER(n.to_name) = LOWER(?) OR LOWER(n.to_name) = LOWER(?)) AND n.deleted_by_recipient = TRUE))
        ");
        $savedStmt->execute([$userId, $userId, $user['username'], $user['real_name']]);
        $saved = $savedStmt->fetch()['count'];

        echo json_encode([
            'total' => $total,
            'unread' => $unread,
            'sent' => $sent,
            'saved' => $saved,
        ]);
    });

    // Netmail bulk read endpoint - must come before parameterized routes
    SimpleRouter::post('/messages/netmail/read', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $messageIds = $input['messageIds'] ?? [];

        if (empty($messageIds) || !is_array($messageIds)) {
            http_response_code(400);
            apiError('errors.messages.netmail.bulk_read.invalid_input', apiLocalizedText('errors.messages.netmail.bulk_read.invalid_input', 'A non-empty message ID list is required', $user));
            return;
        }

        $userId = (int)$user['user_id'];
        $db = Database::getInstance()->getPdo();
        $marked = 0;

        try {
            $db->beginTransaction();
            $stmt = $db->prepare("
                INSERT INTO message_read_status (user_id, message_id, message_type, read_at)
                VALUES (?, ?, 'netmail', NOW())
                ON CONFLICT (user_id, message_id, message_type) DO UPDATE SET
                    read_at = EXCLUDED.read_at
            ");

            foreach ($messageIds as $id) {
                $stmt->execute([$userId, (int)$id]);
                $marked++;
            }

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            getServerLogger()->error('[netmail bulk read] Failed to persist read status: ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.messages.netmail.bulk_read.failed', apiLocalizedText('errors.messages.netmail.bulk_read.failed', 'Failed to mark messages as read', $user));
            return;
        }

        try {
            \BinktermPHP\Realtime\BinkStream::emit($db, 'message_read', [
                'message_ids' => array_map('intval', $messageIds),
                'message_type' => 'netmail',
            ], $userId);
        } catch (\Throwable $e) {
            getServerLogger()->warning('[netmail bulk read] SSE notification failed after read status persisted: ' . $e->getMessage());
        }

        echo json_encode([
            'success' => true,
            'marked' => $marked,
            'total' => count($messageIds)
        ]);
    });

    SimpleRouter::get('/messages/netmail/{id}', function($id) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $handler = new MessageHandler();
        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $message = $handler->getMessage($id, 'netmail', $userId);

        if ($message) {
            ActivityTracker::track($userId, ActivityTracker::TYPE_NETMAIL_READ, (int)$id);

            // Parse REPLYTO kludge from message text and add to response
            $replyToData = parseReplyToKludge($message['message_text']);
            if ($replyToData) {
                $message['replyto_address'] = $replyToData['address'];
                $message['replyto_name'] = $replyToData['name'];
            }

            // Also check kludge_lines for REPLYTO
            if (isset($message['kludge_lines'])) {
                $replyToDataKludge = parseReplyToKludge($message['kludge_lines']);
                if ($replyToDataKludge) {
                    $message['replyto_address'] = $replyToDataKludge['address'];
                    $message['replyto_name'] = $replyToDataKludge['name'];
                }
            }

            // Include file attachments if file areas feature is enabled
            if (\BinktermPHP\FileAreaManager::isFeatureEnabled()) {
                try {
                    $fileAreaManager = new \BinktermPHP\FileAreaManager();
                    $attachments = $fileAreaManager->getMessageAttachments($id, 'netmail', $userId ? (int)$userId : null);
                    $message['attachments'] = $attachments;
                } catch (\Exception $e) {
                    $message['attachments'] = [];
                }
            } else {
                $message['attachments'] = [];
            }

            $message['can_edit'] = ((int)($message['user_id'] ?? 0) === (int)$userId);
            echo json_encode($message);
        } else {
            http_response_code(404);
            apiError('errors.messages.netmail.not_found', apiLocalizedText('errors.messages.netmail.not_found', 'Message not found', $user));
        }
    });

    SimpleRouter::get('/messages/netmail/{id}/conversation', function($id) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $handler = new MessageHandler();
        $result = $handler->getNetmailConversation((int)$id, (int)($user['user_id'] ?? $user['id']));

        if (empty($result['messages'])) {
            http_response_code(404);
            apiError('errors.messages.netmail.not_found', apiLocalizedText('errors.messages.netmail.not_found', 'Message not found', $user));
            return;
        }

        echo json_encode($result);
    })->where(['id' => '[0-9]+']);

    SimpleRouter::delete('/messages/netmail/{id}', function($id) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $handler = new MessageHandler();
        $result = $handler->deleteNetmail($id, $user['user_id']);

        if ($result) {
            echo json_encode([
                'success' => true,
                'message_code' => 'ui.netmail.message_deleted_success'
            ]);
        } else {
            http_response_code(404);
            apiError('errors.messages.netmail.delete_failed', apiLocalizedText('errors.messages.netmail.delete_failed', 'Failed to delete message', $user));
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::get('/messages/netmail/{id}/download', function($id) {
        $user = RouteHelper::requireAuth();

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $handler = new MessageHandler();
        $message = $handler->getMessage($id, 'netmail', $userId);

        if (!$message) {
            http_response_code(404);
            echo apiLocalizedText('errors.messages.netmail.not_found', 'Message not found', $user);
            return;
        }

        $subject = $message['subject'] ?? 'message';
        $filename = sanitizeFilenameForWindows((string)$subject) . '.txt';

        $fromName = $message['from_name'] ?? 'Unknown';
        $fromAddress = $message['from_address'] ?? '';
        $fromLine = $fromAddress ? "$fromName <$fromAddress>" : $fromName;

        $toName = $message['to_name'] ?? 'Unknown';
        $toAddress = $message['to_address'] ?? '';
        $toLine = $toAddress ? "$toName <$toAddress>" : $toName;

        $headerLines = [
            'From: ' . $fromLine,
            'To: ' . $toLine,
            'Subject: ' . ($message['subject'] ?? '(No Subject)'),
            'Date: ' . ($message['date_written'] ?? '')
        ];

        $headerText = implode("\r\n", $headerLines) . "\r\n\r\n";
        $bodyText = (string)($message['message_text'] ?? '');
        $bodyText = str_replace(["\r\n", "\r"], "\n", $bodyText);
        $bodyText = str_replace("\n", "\r\n", $bodyText);
        $content = $headerText . $bodyText;

        $charset = 'utf-8';
        $encodedFilename = rawurlencode($filename);

        header('Content-Type: text/plain; charset=' . $charset);
        header('Content-Disposition: attachment; filename="' . addslashes($filename) . '"; filename*=UTF-8\'\'' . $encodedFilename);
        header('Content-Length: ' . strlen($content));
        header('Cache-Control: no-cache, must-revalidate');
        header('Pragma: public');

        echo $content;
        exit;
    })->where(['id' => '[0-9]+']);

    // Netmail message meta edit endpoint (sender or receiver only)
    SimpleRouter::post('/messages/netmail/{id}/edit', function($id) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $db = Database::getInstance()->getPdo();

        // Verify the message exists and belongs to the current user
        $stmt = $db->prepare('SELECT user_id, raw_message_bytes FROM netmail WHERE id = ?');
        $stmt->execute([(int)$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$row) {
            http_response_code(404);
            apiError('errors.messages.netmail.not_found', apiLocalizedText('errors.messages.netmail.not_found', 'Message not found', $user));
            return;
        }

        if ((int)$row['user_id'] !== (int)$userId && empty($user['is_admin'])) {
            http_response_code(403);
            apiError('errors.messages.netmail.edit.forbidden', apiLocalizedText('errors.messages.netmail.edit.forbidden', 'You do not have permission to edit this message', $user));
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true) ?? [];

        $validArtFormats = ['', 'ansi', 'amiga_ansi', 'petscii', 'plain'];
        $artFormat = isset($input['art_format']) ? strtolower(trim((string)$input['art_format'])) : null;
        $charset   = isset($input['message_charset']) ? strtoupper(trim((string)$input['message_charset'])) : null;

        if ($artFormat !== null && !in_array($artFormat, $validArtFormats, true)) {
            http_response_code(400);
            apiError('errors.messages.echomail.edit.invalid_art_format', apiLocalizedText('errors.messages.echomail.edit.invalid_art_format', 'Invalid art format', $user));
            return;
        }

        $normalizedMessageCharset = \BinktermPHP\MessageCharsetConverter::normalizeDecodableCharset($charset);
        if ($charset !== null && $charset !== '' && $normalizedMessageCharset === null) {
            http_response_code(400);
            apiError('errors.messages.echomail.edit.invalid_message_charset', apiLocalizedText('errors.messages.echomail.edit.invalid_message_charset', 'Invalid message charset', $user));
            return;
        }

        $setClauses = [];
        $params     = [];

        if ($artFormat !== null) {
            $setClauses[] = 'art_format = ?';
            $params[]     = $artFormat === '' ? null : $artFormat;
        }
        if ($charset !== null) {
            $setClauses[] = 'message_charset = ?';
            $params[]     = $charset === '' ? null : $normalizedMessageCharset;
            if ($charset !== '') {
                $redecodedText = \BinktermPHP\MessageCharsetConverter::decodeStoredMessageBytes($row['raw_message_bytes'] ?? null, $charset);
                if ($redecodedText !== null) {
                    $setClauses[] = 'message_text = ?';
                    $params[]     = $redecodedText;
                }
            }
        }

        if (empty($setClauses)) {
            http_response_code(400);
            apiError('errors.messages.echomail.edit.nothing_to_update', apiLocalizedText('errors.messages.echomail.edit.nothing_to_update', 'No fields to update', $user));
            return;
        }

        $params[] = (int)$id;
        $stmt = $db->prepare('UPDATE netmail SET ' . implode(', ', $setClauses) . ' WHERE id = ?');
        $stmt->execute($params);

        echo json_encode(['success' => true]);
    })->where(['id' => '[0-9]+']);

    SimpleRouter::post('/messages/netmail/bulk-delete', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $messageIds = $input['message_ids'] ?? [];

        if (empty($messageIds) || !is_array($messageIds)) {
            http_response_code(400);
            apiError('errors.messages.netmail.bulk_delete.invalid_input', apiLocalizedText('errors.messages.netmail.bulk_delete.invalid_input', 'A non-empty message ID list is required', $user));
            return;
        }

        $handler = new MessageHandler();
        $deleted = 0;

        foreach ($messageIds as $id) {
            if ($handler->deleteNetmail($id, $user['user_id'])) {
                $deleted++;
            }
        }

        echo json_encode([
            'success' => true,
            'message_code' => 'ui.netmail.bulk_delete.success',
            'message_params' => ['count' => $deleted],
            'deleted' => $deleted,
            'total' => count($messageIds)
        ]);
    });

    SimpleRouter::get('/messages/echomail', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        // Handle both 'user_id' and 'id' field names for compatibility
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        $handler = new MessageHandler();
        $page = intval($_GET['page'] ?? 1);
        $filter = $_GET['filter'] ?? 'all';
        $threaded = isset($_GET['threaded']) && $_GET['threaded'] === 'true';
        $allowedSorts = ['date_desc', 'date_asc', 'subject', 'author'];
        $sort = in_array($_GET['sort'] ?? '', $allowedSorts) ? $_GET['sort'] : 'date_desc';

        // Get messages from subscribed echoareas only
        $result = $handler->getEchomailFromSubscribedAreas($userId, $page, null, $filter, $threaded, $sort);
        if (!empty($result['messages']) && is_array($result['messages'])) {
            ReactionManager::attachSafely($result['messages'], ReactionManager::TARGET_ECHOMAIL, (int)$userId);
        }
        $result = apiLocalizeErrorPayload($result, $user);
        echo json_encode($result);
    });

    // Echomail bulk read endpoint - must come before parameterized routes
    SimpleRouter::post('/messages/echomail/read', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $messageIds = $input['messageIds'] ?? [];

        if (empty($messageIds) || !is_array($messageIds)) {
            http_response_code(400);
            apiError('errors.messages.echomail.bulk_read.invalid_input', apiLocalizedText('errors.messages.echomail.bulk_read.invalid_input', 'A non-empty message ID list is required', $user));
            return;
        }

        $userId = (int)$user['user_id'];
        $db = Database::getInstance()->getPdo();
        $marked = 0;

        try {
            $db->beginTransaction();
            $stmt = $db->prepare("
                INSERT INTO message_read_status (user_id, message_id, message_type, read_at)
                VALUES (?, ?, 'echomail', NOW())
                ON CONFLICT (user_id, message_id, message_type) DO UPDATE SET
                    read_at = EXCLUDED.read_at
            ");

            foreach ($messageIds as $id) {
                $stmt->execute([$userId, (int)$id]);
                $marked++;
            }

            // Advance last_read_id watermarks — find the highest message ID per
            // echoarea in this batch and move the watermark forward if needed.
            $intIds = array_map('intval', $messageIds);
            $placeholders = implode(',', array_fill(0, count($intIds), '?'));
            $wmStmt = $db->prepare("
                WITH area_maxes AS (
                    SELECT echoarea_id, MAX(id) AS max_id
                    FROM echomail
                    WHERE id IN ($placeholders)
                    GROUP BY echoarea_id
                )
                UPDATE user_echoarea_subscriptions ues
                SET last_read_id = am.max_id
                FROM area_maxes am
                WHERE ues.user_id = ?
                  AND ues.echoarea_id = am.echoarea_id
                  AND ues.is_active = TRUE
                  AND (ues.last_read_id IS NULL OR ues.last_read_id < am.max_id)
            ");
            $wmStmt->execute(array_merge($intIds, [$userId]));

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            getServerLogger()->error('[echomail bulk read] Failed to persist read status: ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.messages.echomail.bulk_read.failed', apiLocalizedText('errors.messages.echomail.bulk_read.failed', 'Failed to mark messages as read', $user));
            return;
        }

        try {
            // Notify other tabs of the same user via BinkStream.
            // Notification delivery is best-effort and should not fail the read action.
            \BinktermPHP\Realtime\BinkStream::emit($db, 'message_read', [
                'message_ids' => array_map('intval', $messageIds),
                'message_type' => 'echomail',
            ], $userId);
        } catch (\Throwable $e) {
            getServerLogger()->warning('[echomail bulk read] SSE notification failed after read status persisted: ' . $e->getMessage());
        }

        echo json_encode([
            'success' => true,
            'message_code' => 'ui.echomail.bulk_mark_read_success',
            'message_params' => ['count' => $marked],
            'marked' => $marked,
            'total' => count($messageIds)
        ]);
    });

    // Echomail bulk delete endpoint - must come before parameterized routes
    SimpleRouter::post('/messages/echomail/delete', function() {
        $user = RouteHelper::requireAuth();

        if (empty($user['is_admin'])) {
            http_response_code(403);
            apiError('errors.messages.echomail.bulk_delete.admin_required', apiLocalizedText('errors.messages.echomail.bulk_delete.admin_required', 'Admin privileges are required', $user));
            return;
        }

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $messageIds = $input['messageIds'] ?? [];

        if (empty($messageIds) || !is_array($messageIds)) {
            http_response_code(400);
            apiError('errors.messages.echomail.bulk_delete.invalid_input', apiLocalizedText('errors.messages.echomail.bulk_delete.invalid_input', 'A non-empty message ID list is required', $user));
            return;
        }

        $db = Database::getInstance()->getPdo();
        $deleted = 0;

        $placeholders = implode(',', array_fill(0, count($messageIds), '?'));

        // Capture affected echoareas before deletion so we can recalculate counts
        $echoareaStmt = $db->prepare("SELECT DISTINCT echoarea_id FROM echomail WHERE id IN ($placeholders)");
        $echoareaStmt->execute(array_values($messageIds));
        $affectedEchoareaIds = $echoareaStmt->fetchAll(\PDO::FETCH_COLUMN);

        $db->prepare("UPDATE echomail SET reply_to_id = NULL WHERE reply_to_id IN ($placeholders)")
           ->execute(array_values($messageIds));

        foreach ($messageIds as $id) {
            $stmt = $db->prepare("DELETE FROM echomail WHERE id = ?");
            if ($stmt->execute([$id])) {
                $deleted++;
            }
        }

        // Recalculate message_count from actual row count for each affected echoarea
        foreach ($affectedEchoareaIds as $echoareaId) {
            $db->prepare("
                UPDATE echoareas
                SET message_count = (SELECT COUNT(*) FROM echomail WHERE echoarea_id = ?)
                WHERE id = ?
            ")->execute([$echoareaId, $echoareaId]);
        }

        echo json_encode([
            'success' => true,
            'message_code' => 'ui.echomail.bulk_delete.success',
            'message_params' => ['count' => $deleted],
            'deleted' => $deleted,
            'total' => count($messageIds)
        ]);
    });

    SimpleRouter::post('/messages/echomail/ignore-rules', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $senderName = trim((string)($input['sender_name'] ?? ''));
        $senderAddress = trim((string)($input['sender_address'] ?? ''));
        $subjectContains = trim((string)($input['subject_contains'] ?? ''));
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

        if ($senderName === '') {
            http_response_code(400);
            apiError(
                'errors.messages.echomail.ignore.invalid_input',
                apiLocalizedText('errors.messages.echomail.ignore.invalid_input', 'Sender name is required', $user)
            );
            return;
        }

        if (mb_strlen($senderName) > 255 || mb_strlen($subjectContains) > 255) {
            http_response_code(400);
            apiError(
                'errors.messages.echomail.ignore.invalid_input',
                apiLocalizedText('errors.messages.echomail.ignore.invalid_input', 'Sender name is required', $user)
            );
            return;
        }

        $handler = new MessageHandler();
        $saved = $handler->createEchomailIgnoreRule($userId, $senderName, $senderAddress, $subjectContains);

        if (!$saved) {
            http_response_code(500);
            apiError(
                'errors.messages.echomail.ignore.save_failed',
                apiLocalizedText('errors.messages.echomail.ignore.save_failed', 'Failed to save ignore rule', $user)
            );
            return;
        }

        echo json_encode([
            'success' => true,
            'message_code' => 'ui.echomail.ignore.saved',
            'message_params' => [
                'sender' => $senderName
            ]
        ]);
    });

    SimpleRouter::get('/user/echomail-ignore-rules', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $handler = new MessageHandler();
        $rules = $handler->getEchomailIgnoreRules($userId);

        echo json_encode([
            'success' => true,
            'rules' => $rules
        ]);
    });

    SimpleRouter::delete('/user/echomail-ignore-rules/{id}', function($id) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $ruleId = (int)$id;

        if ($ruleId <= 0) {
            http_response_code(400);
            apiError(
                'errors.messages.echomail.ignore.invalid_rule',
                apiLocalizedText('errors.messages.echomail.ignore.invalid_rule', 'Ignore rule not found', $user)
            );
            return;
        }

        $handler = new MessageHandler();
        $deleted = $handler->deleteEchomailIgnoreRule($userId, $ruleId);

        if (!$deleted) {
            http_response_code(404);
            apiError(
                'errors.messages.echomail.ignore.invalid_rule',
                apiLocalizedText('errors.messages.echomail.ignore.invalid_rule', 'Ignore rule not found', $user)
            );
            return;
        }

        echo json_encode([
            'success' => true,
            'message_code' => 'ui.echomail.ignore.removed'
        ]);
    })->where(['id' => '[0-9]+']);

    // Echomail statistics endpoints - must come before parameterized routes
    SimpleRouter::get('/messages/echomail/stats', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $handler = new MessageHandler();

        echo json_encode($handler->getEchomailStats($userId));
    });

    SimpleRouter::get('/messages/echomail/stats/{echoarea}', function($echoarea) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        // URL decode the echoarea parameter to handle dots and special characters
        $echoarea = urldecode($echoarea);
        $foo=explode("@", $echoarea);
        $echoarea=$foo[0];
        $domain=$foo[1] ?? '';
        $db = Database::getInstance()->getPdo();
        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $isAdmin = !empty($user['is_admin']);
        $handler = new MessageHandler();

        if (!$isAdmin && $userId) {
            $subscriptionManager = new \BinktermPHP\EchoareaSubscriptionManager();
            if (empty($domain)) {
                $echoareaStmt = $db->prepare("SELECT id FROM echoareas WHERE tag = ? AND (domain IS NULL OR domain = '') AND is_active = TRUE");
                $echoareaStmt->execute([$echoarea]);
            } else {
                $echoareaStmt = $db->prepare("SELECT id FROM echoareas WHERE tag = ? AND domain = ? AND is_active = TRUE");
                $echoareaStmt->execute([$echoarea, $domain]);
            }
            $echoareaRow = $echoareaStmt->fetch();

            if (!$echoareaRow || !$subscriptionManager->isUserSubscribed($userId, $echoareaRow['id'])) {
                http_response_code(403);
                apiError('errors.messages.echomail.stats.subscription_required', apiLocalizedText('errors.messages.echomail.stats.subscription_required', 'Subscription required for this echo area', $user));
                return;
            }
        }

        $stats = $handler->getEchomailStats($userId, $echoarea, $domain);
        $stats['echoarea'] = $echoarea;
        unset($stats['areas']);

        echo json_encode($stats);
    })->where(['echoarea' => \BinktermPHP\EchoareaManager::ROUTE_ECHOAREA_PATTERN]);

    $prepareEchomailAdBodyForSave = static function(array $message): string {
        $body = '';

        $rawBytesB64 = (string)($message['message_bytes_b64'] ?? '');
        if ($rawBytesB64 !== '') {
            $decodedBytes = base64_decode($rawBytesB64, true);
            if ($decodedBytes !== false && $decodedBytes !== '') {
                $charset = \BinktermPHP\Binkp\Config\BinkpConfig::normalizeCharset((string)($message['message_charset'] ?? 'UTF-8'));
                $converted = @iconv($charset, 'UTF-8//IGNORE', $decodedBytes);
                if ($converted !== false && $converted !== '') {
                    $body = $converted;
                }
            }
        }

        if ($body === '') {
            $body = (string)($message['message_text'] ?? '');
        }

        $body = \BinktermPHP\Advertising::stripSauce($body);
        $bodyLines = preg_split('/\r\n|\r|\n/', $body) ?: [];
        $trimmedBodyLines = [];
        foreach ($bodyLines as $line) {
            if (preg_match('/^\s*---\s+/', $line) === 1) {
                break;
            }
            $trimmedBodyLines[] = $line;
        }

        return rtrim(implode("\n", $trimmedBodyLines));
    };

    $isEchomailAnsiAdCapable = static function(array $message, string $body): bool {
        if ($body === '') {
            return false;
        }

        $normalizedArtFormat = strtolower(trim((string)($message['art_format'] ?? '')));
        $detectedArtFormat = strtolower((string)(\BinktermPHP\ArtFormatDetector::detectArtFormat($body, (string)($message['message_charset'] ?? '')) ?? ''));
        $hasAnsiSequences = preg_match('/\x1b\[[0-9;?]*[A-Za-z]/', $body) === 1;
        $hasPipeCodes = preg_match('/\|[0-9A-Fa-f]{2}/', $body) === 1;
        $lines = preg_split('/\r?\n/', $body) ?: [];
        $nonEmptyLines = count(array_filter($lines, static fn(string $line): bool => trim($line) !== ''));
        $maxLineLength = 0;
        $leadingSpaceArtLines = 0;
        foreach ($lines as $line) {
            $maxLineLength = max($maxLineLength, strlen($line));
            if (preg_match('/^\s{5,}\S/', $line) === 1) {
                $leadingSpaceArtLines++;
            }
        }
        $hasLeadingSpaceArt = $nonEmptyLines >= 4 && $leadingSpaceArtLines >= 3 && $leadingSpaceArtLines >= ($nonEmptyLines * 0.5) && $maxLineLength >= 30;

        return in_array($normalizedArtFormat, ['ansi', 'amiga_ansi'], true)
            || in_array($detectedArtFormat, ['ansi', 'amiga_ansi'], true)
            || $hasAnsiSequences
            || ($hasPipeCodes && $nonEmptyLines >= 4 && $maxLineLength >= 30)
            || $hasLeadingSpaceArt;
    };

    $buildEchomailAdSaveMetadata = static function(array $message, int $messageId): array {
        $echoareaTag = trim((string)($message['echoarea'] ?? ''));
        $domain = trim((string)($message['domain'] ?? ''));
        $subject = trim((string)($message['subject'] ?? ''));
        $title = $subject !== '' ? $subject : ('Echomail Ad #' . $messageId);

        $descriptionParts = [];
        if ($echoareaTag !== '') {
            $descriptionParts[] = $echoareaTag . ($domain !== '' ? '@' . $domain : '');
        }
        if (!empty($message['from_name'])) {
            $descriptionParts[] = 'from ' . trim((string)$message['from_name']);
        }
        if (!empty($message['date_written'])) {
            $descriptionParts[] = 'saved from echomail dated ' . trim((string)$message['date_written']);
        }

        $tags = ['echomail'];
        if ($echoareaTag !== '') {
            $tags[] = $echoareaTag;
        }
        if ($domain !== '') {
            $tags[] = $domain;
        }

        return [
            'title' => $title,
            'description' => implode(' ', $descriptionParts),
            'tags' => implode(', ', $tags)
        ];
    };

    $normalizeNullableBoolean = function($value): ?bool {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (bool)$value;
        }

        $normalized = strtolower(trim((string)$value));
        if (in_array($normalized, ['1', 't', 'true', 'y', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'f', 'false', 'n', 'no', 'off'], true)) {
            return false;
        }

        return (bool)$value;
    };

    $resolveEchomailMediaPermission = function(array $message) use ($normalizeNullableBoolean): array {
        $areaAllowMedia = $normalizeNullableBoolean($message['area_allow_media'] ?? null);
        unset($message['area_allow_media']);

        if (!\BinktermPHP\AppearanceConfig::isMediaPlayerEnabled()) {
            $message['allow_media'] = false;
            return $message;
        }

        if ($areaAllowMedia !== null) {
            $message['allow_media'] = $areaAllowMedia;
            return $message;
        }

        try {
            $binkpConfig = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();
            $message['allow_media'] = $binkpConfig->isMediaAllowedForDomain((string)($message['domain'] ?? ''));
        } catch (\Exception $e) {
            $message['allow_media'] = true;
        }

        return $message;
    };

    // Route for getting specific echomail message by ID only (when echoarea not known)
    SimpleRouter::get('/messages/echomail/message/{id}', function($id) use ($resolveEchomailMediaPermission) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        // Handle both 'user_id' and 'id' field names for compatibility
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        $handler = new MessageHandler();
        $message = $handler->getMessage($id, 'echomail', $userId);

        if ($message) {
            $message = $resolveEchomailMediaPermission($message);

            // Parse REPLYTO kludge from message text and add to response
            $replyToData = parseReplyToKludge($message['message_text']);
            if ($replyToData) {
                $message['replyto_address'] = $replyToData['address'];
                $message['replyto_name'] = $replyToData['name'];
            }

            // Also check kludge_lines for REPLYTO
            if (isset($message['kludge_lines'])) {
                $replyToDataKludge = parseReplyToKludge($message['kludge_lines']);
                if ($replyToDataKludge) {
                    $message['replyto_address'] = $replyToDataKludge['address'];
                    $message['replyto_name'] = $replyToDataKludge['name'];
                }
            }

            $singleRows = [$message];
            ReactionManager::attachSafely($singleRows, ReactionManager::TARGET_ECHOMAIL, (int)$userId);
            $message = $singleRows[0];

            echo json_encode($message);
        } else {
            http_response_code(404);
            apiError('', apiLocalizedText('', ''));
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::get('/messages/echomail/message/{id}/conversation', function($id) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $handler = new MessageHandler();
        $result = $handler->getEchomailConversation((int)$id, $userId ? (int)$userId : null);

        if (empty($result['messages'])) {
            http_response_code(404);
            apiError('errors.messages.echomail.not_found', apiLocalizedText('errors.messages.echomail.not_found', 'Message not found', $user));
            return;
        }

        echo json_encode($result);
    })->where(['id' => '[0-9]+']);

    SimpleRouter::post('/messages/echomail/{id}/save-ad', function($id) use ($prepareEchomailAdBodyForSave, $isEchomailAnsiAdCapable, $buildEchomailAdSaveMetadata) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        if (empty($user['is_admin'])) {
            http_response_code(403);
            apiError('errors.messages.echomail.save_ad.admin_required', apiLocalizedText('errors.messages.echomail.save_ad.admin_required', 'Admin privileges are required', $user));
            return;
        }

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $handler = new MessageHandler();
        $message = $handler->getMessage((int)$id, 'echomail', $userId);

        if (!$message) {
            http_response_code(404);
            apiError('errors.messages.echomail.not_found', apiLocalizedText('errors.messages.echomail.not_found', 'Message not found', $user));
            return;
        }

        $body = $prepareEchomailAdBodyForSave($message);
        if ($body === '') {
            http_response_code(400);
            apiError('errors.messages.echomail.save_ad.not_ansi', apiLocalizedText('errors.messages.echomail.save_ad.not_ansi', 'Only ANSI echomail messages can be saved to the ad library', $user));
            return;
        }

        if (!$isEchomailAnsiAdCapable($message, $body)) {
            http_response_code(400);
            apiError('errors.messages.echomail.save_ad.not_ansi', apiLocalizedText('errors.messages.echomail.save_ad.not_ansi', 'Only ANSI echomail messages can be saved to the ad library', $user));
            return;
        }

        try {
            $ads = new \BinktermPHP\Advertising();
            $metadata = $buildEchomailAdSaveMetadata($message, (int)$id);
            $ad = $ads->createAd([
                'title' => $metadata['title'],
                'description' => $metadata['description'],
                'content' => $body,
                'source_type' => 'echoarea_saved',
                'is_active' => false,
                'show_on_dashboard' => false,
                'allow_auto_post' => false,
                'dashboard_weight' => 1,
                'dashboard_priority' => 0,
                'tags' => $metadata['tags']
            ], (int)$userId);

            echo json_encode([
                'success' => true,
                'ad' => $ad,
                'message_code' => 'ui.echomail.save_to_ad_library_saved'
            ]);
        } catch (\InvalidArgumentException $e) {
            http_response_code(400);
            apiError('errors.admin.ads.invalid_payload', $e->getMessage(), 400);
        } catch (\Throwable $e) {
            http_response_code(500);
            apiError('errors.messages.echomail.save_ad.failed', apiLocalizedText('errors.messages.echomail.save_ad.failed', 'Failed to save message to ad library', $user));
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::get('/messages/echomail/{id}/download', function($id) {
        $user = RouteHelper::requireAuth();

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $handler = new MessageHandler();
        $message = $handler->getMessage($id, 'echomail', $userId);

        if (!$message) {
            http_response_code(404);
            echo apiLocalizedText('errors.messages.echomail.not_found', 'Message not found', $user);
            return;
        }

        $subject = $message['subject'] ?? 'message';
        $filename = sanitizeFilenameForWindows((string)$subject) . '.txt';
        $area = $message['echoarea'] ?? '';
        $domain = $message['domain'] ?? '';
        $areaLabel = $area !== '' ? $area . ($domain !== '' ? '@' . $domain : '') : '';

        $fromName = $message['from_name'] ?? 'Unknown';
        $fromAddress = $message['from_address'] ?? '';
        $fromLine = $fromAddress ? "$fromName <$fromAddress>" : $fromName;

        $headerLines = [
            'From: ' . $fromLine,
            'To: ' . ($message['to_name'] ?? 'All'),
            'Subject: ' . ($message['subject'] ?? '(No Subject)'),
            'Date: ' . ($message['date_written'] ?? ''),
            'Area: ' . $areaLabel
        ];

        $headerText = implode("\r\n", $headerLines) . "\r\n\r\n";
        $bodyText = (string)($message['message_text'] ?? '');
        $bodyText = str_replace(["\r\n", "\r"], "\n", $bodyText);
        $bodyText = str_replace("\n", "\r\n", $bodyText);
        $content = $headerText . $bodyText;

        $charset = 'utf-8';

        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'CP437//TRANSLIT//IGNORE', $content);
            if ($converted !== false) {
                $content = $converted;
                $charset = 'cp437';
            }
        }

        $safeFilename = str_replace(['"', "\r", "\n"], '_', $filename);
        header('Content-Type: text/plain; charset=' . $charset);
        header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
        header('X-Content-Type-Options: nosniff');
        echo $content;
    })->where(['id' => '[0-9]+']);

    // Echomail message meta edit endpoint (admin only)
    SimpleRouter::post('/messages/echomail/{id}/edit', function($id) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        if (empty($user['is_admin'])) {
            http_response_code(403);
            apiError('errors.messages.echomail.edit.admin_required', apiLocalizedText('errors.messages.echomail.edit.admin_required', 'Admin access required', $user));
            return;
        }

        $db = Database::getInstance()->getPdo();
        $input = json_decode(file_get_contents('php://input'), true) ?? [];

        $validArtFormats = ['', 'ansi', 'amiga_ansi', 'petscii', 'plain'];
        $artFormat = isset($input['art_format']) ? strtolower(trim((string)$input['art_format'])) : null;
        $charset   = isset($input['message_charset']) ? strtoupper(trim((string)$input['message_charset'])) : null;

        if ($artFormat !== null && !in_array($artFormat, $validArtFormats, true)) {
            http_response_code(400);
            apiError('errors.messages.echomail.edit.invalid_art_format', apiLocalizedText('errors.messages.echomail.edit.invalid_art_format', 'Invalid art format', $user));
            return;
        }

        $normalizedMessageCharset = \BinktermPHP\MessageCharsetConverter::normalizeDecodableCharset($charset);
        if ($charset !== null && $charset !== '' && $normalizedMessageCharset === null) {
            http_response_code(400);
            apiError('errors.messages.echomail.edit.invalid_message_charset', apiLocalizedText('errors.messages.echomail.edit.invalid_message_charset', 'Invalid message charset', $user));
            return;
        }

        $messageMetaStmt = $db->prepare('SELECT raw_message_bytes FROM echomail WHERE id = ?');
        $messageMetaStmt->execute([(int)$id]);
        $messageMeta = $messageMetaStmt->fetch(\PDO::FETCH_ASSOC);
        if (!$messageMeta) {
            http_response_code(404);
            apiError('errors.messages.echomail.not_found', apiLocalizedText('errors.messages.echomail.not_found', 'Message not found', $user));
            return;
        }

        // Build update
        $setClauses = [];
        $params     = [];

        if ($artFormat !== null) {
            $setClauses[] = 'art_format = ?';
            $params[]     = $artFormat === '' ? null : $artFormat;
        }
        if ($charset !== null) {
            $setClauses[] = 'message_charset = ?';
            $params[]     = $charset === '' ? null : $normalizedMessageCharset;
            if ($charset !== '') {
                $redecodedText = \BinktermPHP\MessageCharsetConverter::decodeStoredMessageBytes($messageMeta['raw_message_bytes'] ?? null, $charset);
                if ($redecodedText !== null) {
                    $setClauses[] = 'message_text = ?';
                    $params[]     = $redecodedText;
                }
            }
        }

        if (empty($setClauses)) {
            http_response_code(400);
            apiError('errors.messages.echomail.edit.nothing_to_update', apiLocalizedText('errors.messages.echomail.edit.nothing_to_update', 'No fields to update', $user));
            return;
        }

        $params[] = (int)$id;
        $stmt = $db->prepare('UPDATE echomail SET ' . implode(', ', $setClauses) . ' WHERE id = ?');
        $stmt->execute($params);

        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            apiError('errors.messages.echomail.not_found', apiLocalizedText('errors.messages.echomail.not_found', 'Message not found', $user));
            return;
        }

        echo json_encode(['success' => true]);
    })->where(['id' => '[0-9]+']);

    SimpleRouter::get('/messages/echomail/{echoarea}', function($echoarea) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        // Handle both 'user_id' and 'id' field names for compatibility
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        // URL decode the echoarea parameter to handle dots and special characters
        $echoarea = urldecode($echoarea);

        $foo=explode("@", $echoarea);
        $echoarea=$foo[0];
        $domain=$foo[1] ?? '';

        $handler = new MessageHandler();
        $page = intval($_GET['page'] ?? 1);
        $filter = $_GET['filter'] ?? 'all';
        $threaded = isset($_GET['threaded']) && $_GET['threaded'] === 'true';
        $allowedSorts = ['date_desc', 'date_asc', 'subject', 'author'];
        $sort = in_array($_GET['sort'] ?? '', $allowedSorts) ? $_GET['sort'] : 'date_desc';
        $result = $handler->getEchomail($echoarea, $domain, $page, null, $userId, $filter, $threaded, false, $sort);
        if (!empty($result['messages']) && is_array($result['messages'])) {
            ReactionManager::attachSafely($result['messages'], ReactionManager::TARGET_ECHOMAIL, (int)$userId);
        }
        $result = apiLocalizeErrorPayload($result, $user);

        ActivityTracker::track($userId, ActivityTracker::TYPE_ECHOMAIL_AREA_VIEW, null, $echoarea);

        echo json_encode($result);
    })->where(['echoarea' => \BinktermPHP\EchoareaManager::ROUTE_ECHOAREA_PATTERN]);

    SimpleRouter::get('/messages/echomail/{echoarea}/{id}', function($echoarea, $id) use ($resolveEchomailMediaPermission) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        // URL decode the echoarea parameter to handle dots and special characters
        $echoarea = urldecode($echoarea);
        $foo=explode("@", $echoarea);
        $echoarea=$foo[0];
        $domain=$foo[1] ?? '';

        // Handle both 'user_id' and 'id' field names for compatibility
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        $handler = new MessageHandler();
        $message = $handler->getMessage($id, 'echomail', $userId);

        if ($message) {
            $messageTag = (string)($message['echoarea'] ?? '');
            $messageDomain = (string)($message['domain'] ?? '');
            $requestedTag = (string)$echoarea;
            $requestedDomain = (string)$domain;

            $tagMatches = strcasecmp($messageTag, $requestedTag) === 0;
            $domainMatches = strcasecmp($messageDomain, $requestedDomain) === 0;

            if (!$tagMatches || !$domainMatches) {
                http_response_code(404);
                apiError('errors.messages.echomail.not_found', apiLocalizedText('errors.messages.echomail.not_found', 'Message not found', $user));
                return;
            }

            $message = $resolveEchomailMediaPermission($message);

            // Parse REPLYTO kludge from message text and add to response
            $replyToData = parseReplyToKludge($message['message_text']);
            if ($replyToData) {
                $message['replyto_address'] = $replyToData['address'];
                $message['replyto_name'] = $replyToData['name'];
            }

            // Also check kludge_lines for REPLYTO
            if (isset($message['kludge_lines'])) {
                $replyToDataKludge = parseReplyToKludge($message['kludge_lines']);
                if ($replyToDataKludge) {
                    $message['replyto_address'] = $replyToDataKludge['address'];
                    $message['replyto_name'] = $replyToDataKludge['name'];
                }
            }

            $singleRows = [$message];
            ReactionManager::attachSafely($singleRows, ReactionManager::TARGET_ECHOMAIL, (int)$userId);
            $message = $singleRows[0];

            echo json_encode($message);
        } else {
            http_response_code(404);
            apiError('errors.messages.echomail.not_found', apiLocalizedText('errors.messages.echomail.not_found', 'Message not found', $user));
        }
    })->where(['echoarea' => \BinktermPHP\EchoareaManager::ROUTE_ECHOAREA_PATTERN, 'id' => '[0-9]+']);

    // ------------------------------------------------------------------
    // Reactions (see docs/proposals/Reactions_Proposal.md)
    // ------------------------------------------------------------------

    /**
     * Toggle the current user's reaction on an echomail message or file.
     */
    SimpleRouter::post('/reactions/{targetType}/{id}/{key}', function($targetType, $id, $key) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        try {
            $result = (new ReactionManager())->toggle($user, $targetType, (int)$id, $key);
            echo json_encode(['success' => true, 'active' => $result['active'], 'reactions' => $result['reactions']]);
        } catch (ReactionException $e) {
            http_response_code($e->getStatus());
            apiError($e->getErrorCode(), apiLocalizedText($e->getErrorCode(), $e->getMessage(), $user));
        } catch (\Throwable $e) {
            getServerLogger()->error('Reaction toggle failed: ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.reactions.toggle_failed', apiLocalizedText('errors.reactions.toggle_failed', 'Failed to update reaction', $user));
        }
    })->where(['targetType' => '(echomail|file)', 'id' => '[0-9]+', 'key' => '[a-z][a-z0-9_]{0,31}']);

    /**
     * Get reaction summaries for an echomail message or file.
     */
    SimpleRouter::get('/reactions/{targetType}/{id}', function($targetType, $id) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

        try {
            $summary = (new ReactionManager())->getSummaries($targetType, [(int)$id], $userId);
            echo json_encode(['success' => true, 'reactions' => $summary[(int)$id] ?? []]);
        } catch (\Throwable $e) {
            getServerLogger()->error('Reaction summary failed: ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.reactions.load_failed', apiLocalizedText('errors.reactions.load_failed', 'Failed to load reactions', $user));
        }
    })->where(['targetType' => '(echomail|file)', 'id' => '[0-9]+']);

    /**
     * Upload a file for attachment to an outbound netmail.
     * Returns a token used to reference the file when sending.
     */
    SimpleRouter::post('/netmail/attachment/upload', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (empty($_FILES['file'])) {
            getServerLogger()->warning('[netmail/attachment/upload] No file in $_FILES');
            http_response_code(400);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        $file = $_FILES['file'];

        if ($file['error'] !== UPLOAD_ERR_OK) {
            getServerLogger()->warning('[netmail/attachment/upload] PHP upload error code: ' . $file['error']);
            http_response_code(400);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        $maxBytes = (int)\BinktermPHP\Config::env('NETMAIL_ATTACHMENT_MAX_SIZE', 10 * 1024 * 1024);
        if ($file['size'] > $maxBytes) {
            getServerLogger()->warning('[netmail/attachment/upload] File too large: ' . $file['size'] . ' bytes (max ' . $maxBytes . ')');
            http_response_code(400);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        // Sanitise filename: keep only safe characters
        $originalName = basename($file['name']);
        $safeName = preg_replace('/[^a-zA-Z0-9._\-]/', '_', $originalName);
        if ($safeName === '' || $safeName === '.') {
            $safeName = 'attachment';
        }

        $token = bin2hex(random_bytes(16));
        $destDir = __DIR__ . '/../data/netmail_attachments';
        if (!is_dir($destDir)) {
            if (!mkdir($destDir, 0777, true)) {
                getServerLogger()->error('[netmail/attachment/upload] Failed to create directory: ' . $destDir);
                http_response_code(500);
                apiError('', apiLocalizedText('', ''));
                return;
            }
        }
        $destPath = $destDir . '/' . $token . '_' . $safeName;

        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            getServerLogger()->error('[netmail/attachment/upload] move_uploaded_file failed: tmp=' . $file['tmp_name'] . ' dest=' . $destPath . ' dir_writable=' . (is_writable($destDir) ? 'yes' : 'no'));
            http_response_code(500);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        echo json_encode([
            'token'             => $token,
            'original_filename' => $safeName,
            'size'              => $file['size'],
        ]);
    });

    SimpleRouter::post('/messages/send', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $type = $input['type'] ?? '';
        // Support both new markup_type and legacy send_markdown for backwards compatibility
        $markupType = $input['markup_type'] ?? (empty($input['send_markdown']) ? null : 'markdown');

        // Validate and sanitise the user-supplied charset. Only allow known safe values.
        $allowedCharsets = ['UTF-8', 'CP437', 'CP850', 'CP852', 'CP866', 'ISO-8859-1', 'ISO-8859-2', 'ISO-8859-5', 'WINDOWS-1250', 'WINDOWS-1251', 'WINDOWS-1252', 'KOI8-R', 'KOI8-U'];
        $requestedCharset = strtoupper(trim((string)($input['charset'] ?? '')));
        $charset = in_array($requestedCharset, $allowedCharsets, true) ? $requestedCharset : null;

        // Enforce 16 KB FidoNet message body limit.
        // Check against the UTF-8 byte length of the input; single-byte charset
        // output will always be ≤ this (iconv drops unmappable characters).
        $messageText = (string)($input['message_text'] ?? '');
        if (strlen($messageText) > 16384) {
            apiError('errors.messages.body_too_large',
                apiLocalizedText('errors.messages.body_too_large', 'Message body exceeds the 16 KB FidoNet limit', $user),
                400);
        }

        $handler = new MessageHandler();

        try {
            $pgpMode = isset($input['pgp_mode']) ? strtolower(trim((string)$input['pgp_mode'])) : null;
            if (!in_array($pgpMode, [null, '', 'encrypt', 'sign'], true)) {
                $pgpMode = null;
            }
            if ($pgpMode !== null) {
                if (!\BinktermPHP\BbsConfig::isFeatureEnabled('pgp')) {
                    apiError('errors.pgp.disabled', apiLocalizedText('errors.pgp.disabled', 'PGP is disabled on this system.', $user), 403);
                    return;
                }
                if (!\BinktermPHP\BbsConfig::isFeatureEnabled('pgp_managed_keys')) {
                    apiError('errors.pgp.managed_disabled', apiLocalizedText('errors.pgp.managed_disabled', 'Managed PGP key generation is disabled on this system.', $user), 403);
                    return;
                }
            }

            if ($type === 'netmail') {

                if(trim($input['to_address'])==""){
                    $binkpConfig = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();
                    $input['to_address'] = $binkpConfig->getSystemAddress();
                }

                // Resolve attachment token if provided
                $attachment = null;
                $attachmentToken = $input['attachment_token'] ?? '';
                if (!empty($attachmentToken) && preg_match('/^[0-9a-f]{32}$/', $attachmentToken)) {
                    $attachDir = __DIR__ . '/../data/netmail_attachments';
                    $matches = glob($attachDir . '/' . $attachmentToken . '_*');
                    if (!empty($matches)) {
                        $attachPath = $matches[0];
                        $attachFilename = substr(basename($attachPath), 33); // strip token + underscore
                        $attachment = ['file_path' => $attachPath, 'filename' => $attachFilename];
                    }
                }

                $crashmailFlag = !empty($input['crashmail']);
                $isFreq = !empty($input['is_freq']);
                $result = $handler->sendNetmail(
                    $user['user_id'],
                    $input['to_address'],
                    $input['to_name'],
                    $input['subject'],
                    $input['message_text'],
                    null, // fromName
                    $input['reply_to_id'] ?? null,
                    $crashmailFlag,
                    $input['tagline'] ?? null,
                    $attachment,
                    $markupType,
                    $isFreq,
                    $charset,
                    $pgpMode
                );
            } elseif ($type === 'echomail') {
                $foo = explode("@", (string)($input['echoarea'] ?? ''), 2);
                $echoarea = trim((string)($foo[0] ?? ''));
                $domain = trim((string)($foo[1] ?? ''));
                if ($domain === 'null' || $domain === 'undefined') {
                    $domain = '';
                }

                $result = $handler->postEchomail(
                    $user['user_id'],
                    $echoarea,
                    $domain,
                    $input['to_name'],
                    $input['subject'],
                    $input['message_text'],
                    $input['reply_to_id'],
                    $input['tagline'] ?? null,
                    false,
                    $markupType,
                    '',
                    null,
                    $charset,
                    $pgpMode
                );

                // Handle cross-posting to additional areas
                $crossPostAreas = $input['cross_post_areas'] ?? [];
                $crossPostCount = 0;
                if ($result && is_array($crossPostAreas) && !empty($crossPostAreas) && empty($input['reply_to_id'])) {
                    $bbsConfig = \BinktermPHP\BbsConfig::getConfig();
                    $maxCrossPost = (int)($bbsConfig['max_cross_post_areas'] ?? 5);
                    $crossPostAreas = array_slice($crossPostAreas, 0, $maxCrossPost);

                    foreach ($crossPostAreas as $areaTag) {
                        $parts = explode("@", (string)$areaTag, 2);
                        $xEchoarea = trim((string)($parts[0] ?? ''));
                        $xDomain = trim((string)($parts[1] ?? ''));
                        if ($xDomain === 'null' || $xDomain === 'undefined') {
                            $xDomain = '';
                        }
                        if ($xEchoarea === '') {
                            continue;
                        }
                        // Skip if same as primary area
                        if ($xEchoarea === $echoarea && $xDomain === $domain) {
                            continue;
                        }
                        try {
                            $handler->postEchomail(
                                $user['user_id'],
                                $xEchoarea,
                                $xDomain,
                                $input['to_name'],
                                $input['subject'],
                                $input['message_text'],
                                null,
                                $input['tagline'] ?? null,
                                true,
                                $markupType,
                                '',
                                null,
                                $charset,
                                $pgpMode
                            );
                            $crossPostCount++;
                        } catch (\Exception $e) {
                            getServerLogger()->error("[CROSSPOST] Failed to cross-post to {$areaTag}: " . $e->getMessage());
                        }
                    }
                }
            } else {
                http_response_code(400);
                apiError('errors.messages.send.invalid_type', apiLocalizedText('errors.messages.send.invalid_type', 'Invalid message type', $user));
                return;
            }

            if ($result) {
                $totalAreas = 1 + ($crossPostCount ?? 0);
                if ($type === 'netmail') {
                    ActivityTracker::track($user['user_id'], ActivityTracker::TYPE_NETMAIL_SEND, null, $input['to_address'] ?? null);
                } elseif ($type === 'echomail') {
                    ActivityTracker::track($user['user_id'], ActivityTracker::TYPE_ECHOMAIL_SEND, null, $echoarea ?? null);
                }

                // Clean up any draft for this message on successful send
                $draftId = isset($input['draft_id']) ? (int)$input['draft_id'] : 0;
                if ($draftId > 0) {
                    $handler->deleteDraft($user['user_id'], $draftId);
                } else {
                    $handler->deleteMatchingDraft(
                        $user['user_id'],
                        $type,
                        $echoarea ?? null,
                        $input['to_address'] ?? null,
                        $input['subject'] ?? null
                    );
                }

                $isPending = ($result === 'pending');
                echo json_encode([
                    'success' => true,
                    'message_code' => $isPending ? 'ui.api.messages.pending_moderation' : 'ui.api.messages.sent',
                    'pending_moderation' => $isPending,
                    'areas_posted' => $totalAreas
                ]);

                if (function_exists('session_write_close')) {
                    session_write_close();
                }
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }

                $handler->flushImmediateOutboundPolls();
            } else {
                http_response_code(500);
                apiError('errors.messages.send.failed', apiLocalizedText('errors.messages.send.failed', 'Failed to send message', $user));
            }
        } catch (Exception $e) {
            getServerLogger()->error('[SEND] Exception: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            http_response_code(500);
            apiError('errors.messages.send.exception', apiLocalizedText('errors.messages.send.exception', 'Failed to send message', $user));
        }
    });

    // Markdown support lookup for compose UI
    SimpleRouter::get('/messages/markdown-support', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $address = $_GET['address'] ?? null;
        $domain  = $_GET['domain']  ?? null;
        $area    = $_GET['area']    ?? null;  // full tag@domain string for echomail
        $allowed = false;
        $postingNamePolicy = 'real_name';
        $isLocalAddress = false;

        try {
            $binkpConfig = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();

            // Local-only echo areas always allow markdown
            if (!empty($area)) {
                $atPos = strpos($area, '@');
                $tag       = $atPos !== false ? substr($area, 0, $atPos) : $area;
                $areaDomain = $atPos !== false ? substr($area, $atPos + 1) : '';

                $db = \BinktermPHP\Database::getInstance()->getPdo();
                if ($areaDomain === '') {
                    // Area has no domain (local area with NULL/empty domain)
                    $stmt = $db->prepare("SELECT is_local, posting_name_policy FROM echoareas WHERE UPPER(tag) = UPPER(?) AND (domain IS NULL OR domain = '')");
                    $stmt->execute([$tag]);
                } else {
                    $stmt = $db->prepare("SELECT is_local, posting_name_policy FROM echoareas WHERE UPPER(tag) = UPPER(?) AND LOWER(domain) = LOWER(?)");
                    $stmt->execute([$tag, $areaDomain]);
                }
                $row = $stmt->fetch(\PDO::FETCH_ASSOC);
                $echoPolicy = strtolower(trim((string)($row['posting_name_policy'] ?? '')));
                if (in_array($echoPolicy, ['real_name', 'username'], true)) {
                    $postingNamePolicy = $echoPolicy;
                } elseif ($areaDomain !== '') {
                    $postingNamePolicy = $binkpConfig->getPostingNamePolicyForDomain((string)$areaDomain);
                }

                if ($row && $row['is_local']) {
                    echo json_encode([
                        'allowed' => true,
                        'posting_name_policy' => $postingNamePolicy
                    ]);
                    return;
                }
            }

            if (!empty($domain)) {
                $allowed = $binkpConfig->isMarkdownAllowedForDomain((string)$domain);
                $postingNamePolicy = $binkpConfig->getPostingNamePolicyForDomain((string)$domain);
            } elseif (!empty($address)) {
                $allowed = $binkpConfig->isMarkdownAllowedForDestination((string)$address);
                $postingNamePolicy = $binkpConfig->getPostingNamePolicyForDestination((string)$address);
                $isLocalAddress = $binkpConfig->isMyAddress(trim((string)$address));

                // Determine the default charset for this destination so the compose
                // form can update its charset selector without a separate API call.
                if ($isLocalAddress) {
                    $defaultCharsetForDest = 'UTF-8';
                } else {
                    $defaultCharsetForDest = \BinktermPHP\BbsConfig::getOutgoingCharset();
                    $networkCharset = $binkpConfig->getDefaultCharsetForDestination((string)$address);
                    if ($networkCharset !== null) {
                        $defaultCharsetForDest = strtoupper($networkCharset);
                    }
                }
            }
        } catch (\Exception $e) {
            $allowed = false;
            $postingNamePolicy = 'real_name';
        }

        echo json_encode([
            'allowed'            => $allowed,
            'posting_name_policy' => $postingNamePolicy,
            'is_local_address'   => $isLocalAddress,
            'default_charset'    => $defaultCharsetForDest ?? null,
        ]);
    });

    // Markdown preview render for compose UI
    SimpleRouter::post('/messages/markdown-preview', function() {
        RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $text = trim($input['text'] ?? '');

        if ($text === '') {
            echo json_encode(['html' => '']);
            return;
        }

        $html = \BinktermPHP\MarkdownRenderer::toHtml($text);
        echo json_encode(['html' => $html]);
    });

    // Fetch Open Graph / meta preview for a URL (used by the WYSIWYG unfurl prompt)
    SimpleRouter::get('/url-preview', function() {
        RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $url = trim($_GET['url'] ?? '');

        if ($url === '' || !preg_match('/^https?:\/\//i', $url)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error_code' => 'errors.url_preview.invalid_url', 'error' => 'Invalid URL.']);
            return;
        }

        // SSRF guard: block private/loopback ranges
        $host = parse_url($url, PHP_URL_HOST);
        if ($host === false || $host === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error_code' => 'errors.url_preview.invalid_url', 'error' => 'Invalid URL.']);
            return;
        }
        $ip = @gethostbyname($host);
        if ($ip !== false) {
            $long = ip2long($ip);
            $privateRanges = [
                [ip2long('10.0.0.0'),     ip2long('10.255.255.255')],
                [ip2long('172.16.0.0'),   ip2long('172.31.255.255')],
                [ip2long('192.168.0.0'),  ip2long('192.168.255.255')],
                [ip2long('127.0.0.0'),    ip2long('127.255.255.255')],
                [ip2long('169.254.0.0'),  ip2long('169.254.255.255')],
            ];
            foreach ($privateRanges as [$start, $end]) {
                if ($long >= $start && $long <= $end) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error_code' => 'errors.url_preview.fetch_failed', 'error' => 'URL not allowed.']);
                    return;
                }
            }
        }

        // oEmbed dispatch for platforms that block HTML scraping
        $normalizedHost = strtolower(preg_replace('/^www\./i', '', $host));
        $facebookToken = trim((string)(\BinktermPHP\AppearanceConfig::getMediaPlayerConfig()['api_keys']['facebook'] ?? ''));

        $oembedEndpoint = null;
        if ($normalizedHost === 'facebook.com' && $facebookToken !== '') {
            $type = preg_match('#/videos?/#i', $url) ? 'video' : 'post';
            $oembedEndpoint = 'https://www.facebook.com/plugins/' . $type . '/oembed.json/?url=' . rawurlencode($url) . '&access_token=' . rawurlencode($facebookToken);
        } elseif ($normalizedHost === 'instagram.com' && $facebookToken !== '') {
            $oembedEndpoint = 'https://graph.facebook.com/v18.0/instagram_oembed?url=' . rawurlencode($url) . '&access_token=' . rawurlencode($facebookToken);
        }

        if ($oembedEndpoint !== null) {
            $oCh = curl_init();
            curl_setopt_array($oCh, [
                CURLOPT_URL            => $oembedEndpoint,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; BinktermBot/1.0; +https://lovelybits.org/binktermphp)',
                CURLOPT_HTTPHEADER     => ['Accept: application/json'],
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $oembedRaw = curl_exec($oCh);
            $oembedErrno = curl_errno($oCh);
            curl_close($oCh);

            if ($oembedErrno === CURLE_OK && $oembedRaw !== false) {
                $oembed = json_decode($oembedRaw, true);
                if (is_array($oembed)) {
                    $oTitle = mb_substr(htmlspecialchars_decode(strip_tags((string)($oembed['title'] ?? '')), ENT_QUOTES), 0, 200);
                    $oDesc  = mb_substr(htmlspecialchars_decode(strip_tags((string)($oembed['author_name'] ?? '')), ENT_QUOTES), 0, 400);
                    $oImage = (string)($oembed['thumbnail_url'] ?? '');
                    if (!preg_match('/^https?:\/\//i', $oImage)) {
                        $oImage = '';
                    }
                    if ($oTitle !== '' || $oImage !== '') {
                        echo json_encode([
                            'success'     => true,
                            'title'       => $oTitle,
                            'description' => $oDesc,
                            'image'       => $oImage,
                            'url'         => $url,
                        ]);
                        return;
                    }
                }
            }
            // oEmbed failed or returned no useful data; fall through to HTML scraping
        }

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; BinktermBot/1.0; +https://lovelybits.org/binktermphp)',
            CURLOPT_HTTPHEADER     => ['Accept: text/html,application/xhtml+xml'],
            CURLOPT_ENCODING       => 'gzip, deflate',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_MAXFILESIZE    => 2 * 1024 * 1024, // 2 MB cap on download
        ]);
        $html = curl_exec($ch);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($errno !== CURLE_OK || $html === false || $html === '') {
            echo json_encode(['success' => false, 'error_code' => 'errors.url_preview.fetch_failed', 'error' => 'Could not fetch that URL.']);
            return;
        }

        // Parse meta tags with libxml suppressing errors on real-world HTML
        libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $doc->loadHTML(mb_convert_encoding(substr($html, 0, 500000), 'HTML-ENTITIES', 'UTF-8'));
        libxml_clear_errors();

        $title       = '';
        $description = '';
        $image       = '';

        // Prefer Open Graph, fall back to standard meta/title
        $metas = $doc->getElementsByTagName('meta');
        foreach ($metas as $meta) {
            $prop    = strtolower($meta->getAttribute('property'));
            $name    = strtolower($meta->getAttribute('name'));
            $content = trim($meta->getAttribute('content'));
            if ($prop === 'og:title'       && $title       === '') { $title       = $content; }
            if ($prop === 'og:description' && $description === '') { $description = $content; }
            if ($prop === 'og:image'       && $image       === '') { $image       = $content; }
            if ($name  === 'description'   && $description === '') { $description = $content; }
            if ($name  === 'twitter:title'       && $title === '') { $title       = $content; }
            if ($name  === 'twitter:description' && $description === '') { $description = $content; }
            if ($name  === 'twitter:image'       && $image === '') { $image       = $content; }
        }
        if ($title === '') {
            $titles = $doc->getElementsByTagName('title');
            if ($titles->length > 0) {
                $title = trim($titles->item(0)->textContent);
            }
        }

        // Sanitize: strip tags, truncate
        $title       = htmlspecialchars_decode(strip_tags($title),       ENT_QUOTES);
        $description = htmlspecialchars_decode(strip_tags($description), ENT_QUOTES);
        $title       = mb_substr($title,       0, 200);
        $description = mb_substr($description, 0, 400);

        // Only pass through http(s) image URLs to avoid data: or javascript: schemes
        if ($image !== '' && !preg_match('/^https?:\/\//i', $image)) {
            $image = '';
        }

        echo json_encode([
            'success'     => true,
            'title'       => $title,
            'description' => $description,
            'image'       => $image,
            'url'         => $url,
        ]);
    });

    // Save message draft
    SimpleRouter::post('/messages/draft', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) {
            http_response_code(400);
            apiError('errors.messages.drafts.invalid_input', apiLocalizedText('errors.messages.drafts.invalid_input', 'Invalid draft payload', $user));
            return;
        }

        $handler = new MessageHandler();

        // Handle both 'user_id' and 'id' field names for compatibility
        $userId = $user['user_id'] ?? $user['id'] ?? null;
        if (!$userId) {
            http_response_code(500);
            apiError('errors.messages.drafts.user_id_missing', apiLocalizedText('errors.messages.drafts.user_id_missing', 'Unable to resolve user session', $user));
            return;
        }

        try {
            $result = $handler->saveDraft($userId, $input);

            if ($result['success']) {
                if (!isset($result['message_code'])) {
                    $result['message_code'] = 'ui.compose.draft.saved_success';
                }
                echo json_encode($result);
            } else {
                http_response_code(500);
                apiError('errors.messages.drafts.save_failed', apiLocalizedText('errors.messages.drafts.save_failed', 'Failed to save draft', $user));
            }
        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.messages.drafts.save_failed', apiLocalizedText('errors.messages.drafts.save_failed', 'Failed to save draft', $user));
        }
    });

    // Get user's drafts
    SimpleRouter::get('/messages/drafts', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $type = $_GET['type'] ?? null; // Optional filter by type

        $handler = new MessageHandler();

        // Handle both 'user_id' and 'id' field names for compatibility
        $userId = $user['user_id'] ?? $user['id'] ?? null;
        if (!$userId) {
            http_response_code(500);
            apiError('errors.messages.drafts.user_id_missing', apiLocalizedText('errors.messages.drafts.user_id_missing', 'Unable to resolve user session', $user));
            return;
        }

        try {
            $drafts = $handler->getUserDrafts($userId, $type);
            echo json_encode(['success' => true, 'drafts' => $drafts]);
        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.messages.drafts.list_failed', apiLocalizedText('errors.messages.drafts.list_failed', 'Failed to load drafts', $user));
        }
    });

    // Get specific draft
    SimpleRouter::get('/messages/drafts/{id}', function($id) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $handler = new MessageHandler();

        // Handle both 'user_id' and 'id' field names for compatibility
        $userId = $user['user_id'] ?? $user['id'] ?? null;
        if (!$userId) {
            http_response_code(500);
            apiError('errors.messages.drafts.user_id_missing', apiLocalizedText('errors.messages.drafts.user_id_missing', 'Unable to resolve user session', $user));
            return;
        }

        try {
            $draft = $handler->getDraft($userId, $id);
            if ($draft) {
                echo json_encode(['success' => true, 'draft' => $draft]);
            } else {
                http_response_code(404);
                apiError('errors.messages.drafts.not_found', apiLocalizedText('errors.messages.drafts.not_found', 'Draft not found', $user));
            }
        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.messages.drafts.get_failed', apiLocalizedText('errors.messages.drafts.get_failed', 'Failed to load draft', $user));
        }
    });

    // Delete draft
    SimpleRouter::delete('/messages/drafts/{id}', function($id) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $handler = new MessageHandler();

        // Handle both 'user_id' and 'id' field names for compatibility
        $userId = $user['user_id'] ?? $user['id'] ?? null;
        if (!$userId) {
            http_response_code(500);
            apiError('errors.messages.drafts.user_id_missing', apiLocalizedText('errors.messages.drafts.user_id_missing', 'Unable to resolve user session', $user));
            return;
        }

        try {
            $result = $handler->deleteDraft($userId, $id);
            $result = apiLocalizeErrorPayload($result, $user);
            if (!empty($result['success']) && !isset($result['message_code'])) {
                $result['message_code'] = 'ui.drafts.deleted_success';
            }
            echo json_encode($result);
        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.messages.drafts.delete_failed', apiLocalizedText('errors.messages.drafts.delete_failed', 'Failed to delete draft', $user));
        }
    });

    // Bulk delete drafts
    SimpleRouter::post('/messages/drafts/bulk-delete', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $draftIds = $input['message_ids'] ?? [];

        if (empty($draftIds) || !is_array($draftIds)) {
            http_response_code(400);
            apiError('errors.messages.drafts.bulk_delete.invalid_input', apiLocalizedText('errors.messages.drafts.bulk_delete.invalid_input', 'A non-empty draft ID list is required', $user));
            return;
        }

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        if (!$userId) {
            http_response_code(500);
            apiError('errors.messages.drafts.user_id_missing', apiLocalizedText('errors.messages.drafts.user_id_missing', 'Unable to resolve user session', $user));
            return;
        }

        try {
            $handler = new MessageHandler();
            $result = $handler->bulkDeleteDrafts($userId, $draftIds);
            echo json_encode([
                'success' => true,
                'message_code' => 'ui.drafts.bulk_delete.success',
                'message_params' => ['count' => $result['deleted']],
                'deleted' => $result['deleted'],
                'total' => $result['total'],
            ]);
        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.messages.drafts.delete_failed', apiLocalizedText('errors.messages.drafts.delete_failed', 'Failed to delete draft', $user));
        }
    });

    // -----------------------------------------------------------------------
    // Message Templates (premium feature — requires valid license)
    // -----------------------------------------------------------------------

    /**
     * GET /api/messages/templates[?type=netmail|echomail]
     * List templates for the current user, optionally filtered by type.
     */
    SimpleRouter::get('/messages/templates', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\License::isValid()) {
            http_response_code(403);
            apiError('errors.messages.templates.not_licensed', apiLocalizedText('errors.messages.templates.not_licensed', 'Message templates require a registered license', $user));
            return;
        }

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $type   = $_GET['type'] ?? null;

        $db   = \BinktermPHP\Database::getInstance()->getPdo();
        $sql  = "SELECT id, name, type, subject, created_at FROM message_templates WHERE user_id = ?";
        $args = [$userId];

        if ($type && in_array($type, ['netmail', 'echomail'], true)) {
            $sql  .= " AND (type = ? OR type = 'both')";
            $args[] = $type;
        }

        $sql .= " ORDER BY name ASC";
        $stmt = $db->prepare($sql);
        $stmt->execute($args);
        echo json_encode(['templates' => $stmt->fetchAll(\PDO::FETCH_ASSOC)]);
    });

    /**
     * GET /api/messages/templates/{id}
     * Fetch a single template (full body) for the current user.
     */
    SimpleRouter::get('/messages/templates/{id}', function($id) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\License::isValid()) {
            http_response_code(403);
            apiError('errors.messages.templates.not_licensed', apiLocalizedText('errors.messages.templates.not_licensed', 'Message templates require a registered license', $user));
            return;
        }

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $db     = \BinktermPHP\Database::getInstance()->getPdo();
        $stmt   = $db->prepare("SELECT * FROM message_templates WHERE id = ? AND user_id = ?");
        $stmt->execute([(int)$id, $userId]);
        $template = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$template) {
            http_response_code(404);
            apiError('errors.messages.templates.not_found', apiLocalizedText('errors.messages.templates.not_found', 'Template not found', $user));
            return;
        }

        echo json_encode(['template' => $template]);
    })->where(['id' => '[0-9]+']);

    /**
     * POST /api/messages/templates
     * Create or update a template. Pass id to update an existing one.
     * Body: { name, type, subject, body, id? }
     */
    SimpleRouter::post('/messages/templates', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\License::isValid()) {
            http_response_code(403);
            apiError('errors.messages.templates.not_licensed', apiLocalizedText('errors.messages.templates.not_licensed', 'Message templates require a registered license', $user));
            return;
        }

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $input  = json_decode(file_get_contents('php://input'), true) ?? [];

        $name    = trim((string)($input['name'] ?? ''));
        $type    = $input['type'] ?? 'both';
        $subject = trim((string)($input['subject'] ?? ''));
        $body    = trim((string)($input['body'] ?? ''));
        $editId  = isset($input['id']) ? (int)$input['id'] : null;

        if ($name === '') {
            http_response_code(400);
            apiError('errors.messages.templates.name_required', apiLocalizedText('errors.messages.templates.name_required', 'Template name is required', $user));
            return;
        }
        if (!in_array($type, ['netmail', 'echomail', 'both'], true)) {
            $type = 'both';
        }
        if (mb_strlen($name) > 100) {
            http_response_code(400);
            apiError('errors.messages.templates.name_too_long', apiLocalizedText('errors.messages.templates.name_too_long', 'Template name must be 100 characters or less', $user));
            return;
        }

        $db = \BinktermPHP\Database::getInstance()->getPdo();

        if ($editId) {
            // Update — verify ownership
            $check = $db->prepare("SELECT id FROM message_templates WHERE id = ? AND user_id = ?");
            $check->execute([$editId, $userId]);
            if (!$check->fetch()) {
                http_response_code(404);
                apiError('errors.messages.templates.not_found', apiLocalizedText('errors.messages.templates.not_found', 'Template not found', $user));
                return;
            }
            $stmt = $db->prepare("UPDATE message_templates SET name = ?, type = ?, subject = ?, body = ?, updated_at = NOW() WHERE id = ? AND user_id = ?");
            $stmt->execute([$name, $type, $subject, $body, $editId, $userId]);
            echo json_encode(['success' => true, 'id' => $editId, 'message_code' => 'ui.compose.templates.saved']);
        } else {
            $stmt = $db->prepare("INSERT INTO message_templates (user_id, name, type, subject, body) VALUES (?, ?, ?, ?, ?) RETURNING id");
            $stmt->execute([$userId, $name, $type, $subject, $body]);
            $newId = $stmt->fetchColumn();
            echo json_encode(['success' => true, 'id' => $newId, 'message_code' => 'ui.compose.templates.saved']);
        }
    });

    /**
     * DELETE /api/messages/templates/{id}
     */
    SimpleRouter::delete('/messages/templates/{id}', function($id) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\License::isValid()) {
            http_response_code(403);
            apiError('errors.messages.templates.not_licensed', apiLocalizedText('errors.messages.templates.not_licensed', 'Message templates require a registered license', $user));
            return;
        }

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $db     = \BinktermPHP\Database::getInstance()->getPdo();
        $stmt   = $db->prepare("DELETE FROM message_templates WHERE id = ? AND user_id = ?");
        $stmt->execute([(int)$id, $userId]);

        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            apiError('errors.messages.templates.not_found', apiLocalizedText('errors.messages.templates.not_found', 'Template not found', $user));
            return;
        }

        echo json_encode(['success' => true, 'message_code' => 'ui.compose.templates.deleted']);
    })->where(['id' => '[0-9]+']);

    SimpleRouter::get('/messages/search', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        try {

        $query = $_GET['q'] ?? '';
        $type = $_GET['type'] ?? null;
        $echoarea = $_GET['echoarea'] ?? null;

        // URL decode the echoarea parameter if provided
        if ($echoarea) {
            $echoarea = urldecode($echoarea);
        }

        // Comma-separated list of network domains (or '__local__') to scope an
        // echomail search to when no specific echoarea is given
        $networks = [];
        if (!empty($_GET['network'])) {
            $networks = array_filter(array_map(
                fn($n) => trim(urldecode($n)),
                explode(',', $_GET['network'])
            ), fn($n) => $n !== '');
        }

        // Comma-separated list of interest IDs to scope an echomail search to
        // when no specific echoarea is given
        $interestIds = [];
        if (!empty($_GET['interests'])) {
            $interestIds = array_filter(array_map(
                fn($n) => (int)trim($n),
                explode(',', $_GET['interests'])
            ), fn($n) => $n > 0);
        }

        // Collect field-specific search params
        $searchParams = [];
        if (!empty($_GET['from_name'])) {
            $searchParams['from_name'] = $_GET['from_name'];
        }
        if (!empty($_GET['subject'])) {
            $searchParams['subject'] = $_GET['subject'];
        }
        if (!empty($_GET['body'])) {
            $searchParams['body'] = $_GET['body'];
        }
        if (!empty($_GET['message_id'])) {
            $searchParams['message_id'] = $_GET['message_id'];
        }
        // Date range params — validate YYYY-MM-DD format
        foreach (['date_from', 'date_to'] as $dateKey) {
            if (!empty($_GET[$dateKey])) {
                $val = $_GET[$dateKey];
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
                    $searchParams[$dateKey] = $val;
                }
            }
        }

        $hasTextParams = !empty($searchParams['from_name']) || !empty($searchParams['subject']) || !empty($searchParams['body']) || !empty($searchParams['message_id']);
        $hasDateParams = !empty($searchParams['date_from']) || !empty($searchParams['date_to']);
        $hasAdvancedParams = $hasTextParams || $hasDateParams;

        // Validate: need a general query of 2+ chars, or at least one valid text/date field
        if ($hasTextParams) {
            foreach (['from_name', 'subject', 'body', 'message_id'] as $textKey) {
                if (isset($searchParams[$textKey]) && strlen($searchParams[$textKey]) < 2) {
                    http_response_code(400);
                    apiError('errors.messages.search.query_too_short', apiLocalizedText('errors.messages.search.query_too_short', 'Search query must be at least 2 characters', $user));
                    return;
                }
            }
        } elseif (!$hasDateParams && strlen($query) < 2) {
            http_response_code(400);
            apiError('errors.messages.search.query_too_short', apiLocalizedText('errors.messages.search.query_too_short', 'Search query must be at least 2 characters', $user));
            return;
        }

        $handler = new MessageHandler();

        // Handle both 'user_id' and 'id' field names for compatibility
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        $messages = $handler->searchMessages($query, $type, $echoarea, $userId, $searchParams, $networks, $interestIds);

        // For echomail searches, derive per-echo-area counts from already-fetched results
        // and compute filter counts by PK lookup — avoids re-running the expensive search query.
        $echoareaCounts = [];
        $filterCounts = [];
        if ($type === 'echomail' || $type === null) {
            $countMap = [];
            foreach ($messages as $msg) {
                $tag = $msg['echoarea'] ?? '';
                $domain = $msg['echoarea_domain'] ?? '';
                $key = "{$tag}@{$domain}";
                if (!isset($countMap[$key])) {
                    $countMap[$key] = ['tag' => $tag, 'domain' => $domain, 'message_count' => 0];
                }
                $countMap[$key]['message_count']++;
            }
            $echoareaCounts = array_values($countMap);

            $messageIds = array_column($messages, 'id');
            $filterCounts = $handler->getSearchFilterCountsByIds($messageIds, $userId);
        }

        $json = json_encode([
            'messages' => $messages,
            'echoarea_counts' => $echoareaCounts,
            'filter_counts' => $filterCounts
        ], JSON_INVALID_UTF8_SUBSTITUTE);

        if ($json === false) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to encode results: ' . json_last_error_msg()]);
            return;
        }

        echo $json;

        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['error' => $e->getMessage(), 'trace' => $e->getFile() . ':' . $e->getLine()]);
        }
    });

    // Mark message as read
    SimpleRouter::post('/messages/{type}/{id}/read', function($type, $id) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        // Handle both 'user_id' and 'id' field names for compatibility
        $userId = $user['user_id'] ?? $user['id'] ?? null;
        if (!$userId) {
            http_response_code(500);
            apiError('errors.messages.read.user_id_missing', apiLocalizedText('errors.messages.read.user_id_missing', 'Unable to resolve user session', $user));
            return;
        }

        if (!in_array($type, ['echomail', 'netmail'])) {
            http_response_code(400);
            apiError('errors.messages.read.invalid_type', apiLocalizedText('errors.messages.read.invalid_type', 'Invalid message type', $user));
            return;
        }

        try {
            $db = Database::getInstance()->getPdo();

            // Insert or update read status
            $stmt = $db->prepare("
                INSERT INTO message_read_status (user_id, message_id, message_type, read_at)
                VALUES (?, ?, ?, NOW())
                ON CONFLICT (user_id, message_id, message_type) DO UPDATE SET
                    read_at = EXCLUDED.read_at
            ");

            $result = $stmt->execute([$userId, (int)$id, $type]);
        } catch (\Throwable $e) {
            getServerLogger()->error('[message read] Failed to persist read status for user ' . (int)$userId . ', type ' . $type . ', id ' . (int)$id . ': ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.messages.read.mark_failed', apiLocalizedText('errors.messages.read.mark_failed', 'Failed to mark message as read', $user));
            return;
        }

        if (!$result) {
            http_response_code(500);
            apiError('errors.messages.read.mark_failed', apiLocalizedText('errors.messages.read.mark_failed', 'Failed to mark message as read', $user));
            return;
        }

        try {
            // Notify other tabs of the same user via BinkStream.
            // Notification delivery is best-effort and should not fail the read action.
            \BinktermPHP\Realtime\BinkStream::emit($db, 'message_read', [
                'message_ids' => [(int)$id],
                'message_type' => $type,
            ], (int)$userId);
        } catch (\Throwable $e) {
            getServerLogger()->warning('[message read] SSE notification failed after read status persisted for user ' . (int)$userId . ', type ' . $type . ', id ' . (int)$id . ': ' . $e->getMessage());
        }

        echo json_encode(['success' => true]);
    });

    // Save message for later viewing
    SimpleRouter::post('/messages/{type}/{id}/save', function($type, $id) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        // Handle both 'user_id' and 'id' field names for compatibility
        $userId = $user['user_id'] ?? $user['id'] ?? null;
        if (!$userId) {
            http_response_code(500);
            apiError('errors.messages.save.user_id_missing', apiLocalizedText('errors.messages.save.user_id_missing', 'Unable to resolve user session', $user));
            return;
        }

        if (!in_array($type, ['echomail', 'netmail'])) {
            http_response_code(400);
            apiError('errors.messages.save.invalid_type', apiLocalizedText('errors.messages.save.invalid_type', 'Invalid message type', $user));
            return;
        }

        try {
            $db = Database::getInstance()->getPdo();

            // Insert saved message (ignore if already exists)
            $stmt = $db->prepare("
                INSERT INTO saved_messages (user_id, message_id, message_type, saved_at)
                VALUES (?, ?, ?, NOW())
                ON CONFLICT (user_id, message_id, message_type) DO NOTHING
            ");

            $result = $stmt->execute([$userId, (int)$id, $type]);

            if ($result) {
                echo json_encode([
                    'success' => true,
                    'message_code' => 'ui.api.messages.saved'
                ]);
            } else {
                http_response_code(500);
                apiError('errors.messages.save.failed', apiLocalizedText('errors.messages.save.failed', 'Failed to save message', $user));
            }

        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.messages.save.failed', apiLocalizedText('errors.messages.save.failed', 'Failed to save message', $user));
        }
    });

    // Unsave message
    SimpleRouter::delete('/messages/{type}/{id}/save', function($type, $id) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        // Handle both 'user_id' and 'id' field names for compatibility
        $userId = $user['user_id'] ?? $user['id'] ?? null;
        if (!$userId) {
            http_response_code(500);
            apiError('errors.messages.unsave.user_id_missing', apiLocalizedText('errors.messages.unsave.user_id_missing', 'Unable to resolve user session', $user));
            return;
        }

        if (!in_array($type, ['echomail', 'netmail'])) {
            http_response_code(400);
            apiError('errors.messages.unsave.invalid_type', apiLocalizedText('errors.messages.unsave.invalid_type', 'Invalid message type', $user));
            return;
        }

        try {
            $db = Database::getInstance()->getPdo();

            // Delete saved message
            $stmt = $db->prepare("
                DELETE FROM saved_messages 
                WHERE user_id = ? AND message_id = ? AND message_type = ?
            ");

            $result = $stmt->execute([$userId, (int)$id, $type]);

            if ($result && $stmt->rowCount() > 0) {
                echo json_encode([
                    'success' => true,
                    'message_code' => 'ui.api.messages.unsaved'
                ]);
            } else {
                echo json_encode([
                    'success' => false,
                    'error_code' => 'errors.messages.unsave.not_saved',
                    'error' => apiLocalizedText('errors.messages.unsave.not_saved', 'Message was not saved or already removed', $user)
                ]);
            }

        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.messages.unsave.failed', apiLocalizedText('errors.messages.unsave.failed', 'Failed to unsave message', $user));
        }
    });

    // Simple test endpoint
    SimpleRouter::get('/test', function() {
        header('Content-Type: application/json');
        echo json_encode(['test' => 'success', 'timestamp' => date('Y-m-d H:i:s')]);
    });

    // User profile API endpoints
    SimpleRouter::get('/user/profile', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        echo json_encode([
            'success' => true,
            'profile' => [
                'email' => (string)($user['email'] ?? ''),
                'location' => (string)($user['location'] ?? ''),
                'about_me' => (string)($user['about_me'] ?? ''),
            ]
        ]);
    });

    SimpleRouter::get('/user/public-profile/{id}', function($id) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();
        $stmt = $db->prepare('
            SELECT id, username, real_name, location, about_me
            FROM users
            WHERE id = ? AND is_active = TRUE
            LIMIT 1
        ');
        $stmt->execute([(int)$id]);
        $targetUser = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$targetUser) {
            apiError(
                'errors.user.stats.user_not_found',
                apiLocalizedText('errors.user.stats.user_not_found', 'User not found', $user),
                404
            );
            return;
        }

        $ansiAvatar = null;
        try {
            $stored = (new \BinktermPHP\Avatar\AnsiAvatarStore($db))->find((int)$targetUser['id']);
            if ($stored !== null) {
                $ansiAvatar = $stored->toBase64();
            }
        } catch (\Throwable $e) {
            $ansiAvatar = null;
        }

        echo json_encode([
            'success' => true,
            'profile' => [
                'user_id' => (int)$targetUser['id'],
                'username' => (string)($targetUser['username'] ?? ''),
                'real_name' => (string)($targetUser['real_name'] ?? ''),
                'location' => (string)($targetUser['location'] ?? ''),
                'about_me' => (string)($targetUser['about_me'] ?? ''),
                'ansi_avatar' => $ansiAvatar,
            ],
        ]);
    })->where(['id' => '[0-9]+']);

    SimpleRouter::post('/user/change-password', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        try {
            $input = json_decode(file_get_contents('php://input'), true) ?? [];

            $currentPassword = (string)($input['old_password'] ?? '');
            $newPassword = (string)($input['new_password'] ?? '');

            if ($currentPassword === '' || $newPassword === '') {
                apiError('errors.settings.invalid_input', apiLocalizedText('errors.settings.invalid_input', 'Invalid input', $user), 400);
                return;
            }

            if (!password_verify($currentPassword, (string)($user['password_hash'] ?? ''))) {
                apiError('errors.user.profile.current_password_incorrect', apiLocalizedText('errors.user.profile.current_password_incorrect', 'Current password is incorrect', $user), 400);
                return;
            }

            if (strlen($newPassword) < 6) {
                apiError('errors.user.profile.new_password_too_short', apiLocalizedText('errors.user.profile.new_password_too_short', 'New password must be at least 6 characters long', $user), 400);
                return;
            }

            $db = Database::getInstance()->getPdo();
            $newPasswordHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $stmt = $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
            $stmt->execute([$newPasswordHash, $user['user_id']]);

            echo json_encode([
                'success' => true,
                'message_code' => 'ui.profile.updated_successfully'
            ]);
        } catch (\Exception $e) {
            http_response_code(500);
            apiError('errors.user.profile.update_failed', apiLocalizedText('errors.user.profile.update_failed', 'Failed to update profile', $user), 500);
        }
    });

    SimpleRouter::post('/user/profile', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        try {
            $jsonInput = json_decode(file_get_contents('php://input'), true);
            $input = is_array($jsonInput) ? $jsonInput : $_POST;

            $db = Database::getInstance()->getPdo();

            // Validate input
            $realName = trim($input['real_name'] ?? '');
            $email = trim($input['email'] ?? '');
            $location = trim($input['location'] ?? '');
            $aboutMe = trim($input['about_me'] ?? '');
            $currentPassword = $input['current_password'] ?? '';
            $newPassword = $input['new_password'] ?? '';

            $stmt = $db->prepare('SELECT email FROM users WHERE id = ?');
            $stmt->execute([$user['user_id']]);
            $oldEmail = trim((string)$stmt->fetchColumn());
            $emailChanged = strcasecmp($oldEmail, $email) !== 0;
            if ($emailChanged && !password_verify((string)$currentPassword, $user['password_hash'])) {
                throw new \Exception('Current password is required to change email');
            }

            // Update profile information (users cannot change their name)
            $stmt = $db->prepare("UPDATE users SET email = ?, location = ?, about_me = ? WHERE id = ?");
            $stmt->execute([$email, $location ?: null, $aboutMe ?: null, $user['user_id']]);

            if ($emailChanged) {
                (new \BinktermPHP\Security\TerminalSignIn())->handleEmailChanged(
                    (int)$user['user_id'], $oldEmail, $email, apiTerminalSignInLocale($user)
                );
            }

            // Handle password change if provided
            if (!empty($currentPassword) && !empty($newPassword)) {
                // Verify current password
                if (!password_verify($currentPassword, $user['password_hash'])) {
                    throw new \Exception('Current password is incorrect');
                }

                if (strlen($newPassword) < 6) {
                    throw new \Exception('New password must be at least 6 characters long');
                }

                $newPasswordHash = password_hash($newPassword, PASSWORD_DEFAULT);
                $stmt = $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
                $stmt->execute([$newPasswordHash, $user['user_id']]);
            }

            echo json_encode([
                'success' => true,
                'real_name' => $realName,
                'message_code' => 'ui.profile.updated_successfully'
            ]);
        } catch (\Exception $e) {
            http_response_code(400);
            $message = $e->getMessage();
            if ($message === 'Current password is required to change email') {
                apiError('errors.user.profile.password_required_for_email', apiLocalizedText('errors.user.profile.password_required_for_email', 'Enter your current password to change your email address', $user));
            } elseif ($message === 'Current password is incorrect') {
                apiError('errors.user.profile.current_password_incorrect', apiLocalizedText('errors.user.profile.current_password_incorrect', 'Current password is incorrect', $user));
            } elseif ($message === 'New password must be at least 6 characters long') {
                apiError('errors.user.profile.new_password_too_short', apiLocalizedText('errors.user.profile.new_password_too_short', 'New password must be at least 6 characters long', $user));
            } else {
                apiError('errors.user.profile.update_failed', apiLocalizedText('errors.user.profile.update_failed', 'Failed to update profile', $user));
            }
        }
    });

    SimpleRouter::get('/user/stats', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();

        // Count netmail composed by this user. Matches from_name (username or real_name) and
        // from_address (local system addresses) so that pending/unspooled messages are included.
        try {
            $binkpConfig = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();
            $myAddresses = array_unique(array_merge(
                $binkpConfig->getMyAddresses(),
                [$binkpConfig->getSystemAddress()]
            ));
        } catch (\Exception $e) {
            $myAddresses = [];
        }

        if (!empty($myAddresses)) {
            $addrPlaceholders = implode(',', array_fill(0, count($myAddresses), '?'));
            $netmailParams = [$user['username'], $user['real_name']];
            $netmailParams = array_merge($netmailParams, $myAddresses);
            $netmailStmt = $db->prepare("SELECT COUNT(*) as count FROM netmail WHERE (LOWER(from_name) = LOWER(?) OR LOWER(from_name) = LOWER(?)) AND from_address IN ($addrPlaceholders)");
            $netmailStmt->execute($netmailParams);
        } else {
            $netmailStmt = $db->prepare("SELECT COUNT(*) as count FROM netmail WHERE (LOWER(from_name) = LOWER(?) OR LOWER(from_name) = LOWER(?))");
            $netmailStmt->execute([$user['username'], $user['real_name']]);
        }
        $netmailCount = $netmailStmt->fetch()['count'];

        $echomailStmt = $db->prepare("SELECT COUNT(*) as count FROM echomail WHERE user_id = ?");
        $echomailStmt->execute([$user['user_id']]);
        $echomailCount = $echomailStmt->fetch()['count'];

        // File transfer counts from activity log (type 6 = download, 7 = upload)
        $fileStmt = $db->prepare("
            SELECT activity_type_id, COUNT(*) AS count
            FROM user_activity_log
            WHERE user_id = ? AND activity_type_id IN (6, 7)
            GROUP BY activity_type_id
        ");
        $fileStmt->execute([$user['user_id']]);
        $fileCounts = [6 => 0, 7 => 0];
        foreach ($fileStmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $fileCounts[(int)$row['activity_type_id']] = (int)$row['count'];
        }

        echo json_encode([
            'netmail_count'    => (int)$netmailCount,
            'echomail_count'   => (int)$echomailCount,
            'files_downloaded' => $fileCounts[6],
            'files_uploaded'   => $fileCounts[7],
        ]);
    });

    SimpleRouter::get('/user/stats/{userId}', function($userId) {
        $user = RouteHelper::requireAuth();

        // Only admins can view other users' stats
        if (empty($user['is_admin'])) {
            http_response_code(403);
            header('Content-Type: application/json');
            apiError('errors.user.stats.admin_required', apiLocalizedText('errors.user.stats.admin_required', 'Admin privileges are required', $user));
            return;
        }

        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();

        // Verify target user exists and is active
        $userStmt = $db->prepare("SELECT id, username, real_name FROM users WHERE id = ? AND is_active = TRUE");
        $userStmt->execute([$userId]);
        $targetUser = $userStmt->fetch();
        if (!$targetUser) {
            http_response_code(404);
            apiError('errors.user.stats.user_not_found', apiLocalizedText('errors.user.stats.user_not_found', 'User not found', $user));
            return;
        }

        // Count netmail composed by this user. Matches from_name (username or real_name) and
        // from_address (local system addresses) so that pending/unspooled messages are included.
        try {
            $binkpConfig = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();
            $myAddresses = array_unique(array_merge(
                $binkpConfig->getMyAddresses(),
                [$binkpConfig->getSystemAddress()]
            ));
        } catch (\Exception $e) {
            $myAddresses = [];
        }

        if (!empty($myAddresses)) {
            $addrPlaceholders = implode(',', array_fill(0, count($myAddresses), '?'));
            $netmailParams = [$targetUser['username'], $targetUser['real_name']];
            $netmailParams = array_merge($netmailParams, $myAddresses);
            $netmailStmt = $db->prepare("SELECT COUNT(*) as count FROM netmail WHERE (LOWER(from_name) = LOWER(?) OR LOWER(from_name) = LOWER(?)) AND from_address IN ($addrPlaceholders)");
            $netmailStmt->execute($netmailParams);
        } else {
            $netmailStmt = $db->prepare("SELECT COUNT(*) as count FROM netmail WHERE (LOWER(from_name) = LOWER(?) OR LOWER(from_name) = LOWER(?))");
            $netmailStmt->execute([$targetUser['username'], $targetUser['real_name']]);
        }
        $netmailCount = $netmailStmt->fetch()['count'];

        $echomailStmt = $db->prepare("SELECT COUNT(*) as count FROM echomail WHERE user_id = ?");
        $echomailStmt->execute([$userId]);
        $echomailCount = $echomailStmt->fetch()['count'];

        // File transfer counts from activity log (type 6 = download, 7 = upload)
        $fileStmt = $db->prepare("
            SELECT activity_type_id, COUNT(*) AS count
            FROM user_activity_log
            WHERE user_id = ? AND activity_type_id IN (6, 7)
            GROUP BY activity_type_id
        ");
        $fileStmt->execute([$userId]);
        $fileCounts = [6 => 0, 7 => 0];
        foreach ($fileStmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $fileCounts[(int)$row['activity_type_id']] = (int)$row['count'];
        }

        echo json_encode([
            'netmail_count'    => (int)$netmailCount,
            'echomail_count'   => (int)$echomailCount,
            'files_downloaded' => $fileCounts[6],
            'files_uploaded'   => $fileCounts[7],
        ]);
    });

    SimpleRouter::get('/user/transactions/{userId}', function($userId) {
        $user = RouteHelper::requireAuth();

        // Only admins can view transaction history
        if (empty($user['is_admin'])) {
            http_response_code(403);
            header('Content-Type: application/json');
            apiError('errors.user.transactions.admin_required', apiLocalizedText('errors.user.transactions.admin_required', 'Admin privileges are required', $user));
            return;
        }

        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();

        // Verify target user exists and is active
        $userStmt = $db->prepare("SELECT id FROM users WHERE id = ? AND is_active = TRUE");
        $userStmt->execute([$userId]);
        if (!$userStmt->fetch()) {
            http_response_code(404);
            apiError('errors.user.transactions.user_not_found', apiLocalizedText('errors.user.transactions.user_not_found', 'User not found', $user));
            return;
        }

        // Get pagination parameters
        $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
        $limit = isset($_GET['limit']) ? max(1, min(50, (int)$_GET['limit'])) : 10;

        try {
            $stmt = $db->prepare('
                SELECT id, user_id, other_party_id, amount, balance_after, description, transaction_type, created_at
                FROM user_transactions
                WHERE user_id = ?
                ORDER BY created_at DESC
                LIMIT ? OFFSET ?
            ');
            $stmt->bindValue(1, $userId, PDO::PARAM_INT);
            $stmt->bindValue(2, $limit, PDO::PARAM_INT);
            $stmt->bindValue(3, $offset, PDO::PARAM_INT);
            $stmt->execute();

            $transactions = $stmt->fetchAll();

            echo json_encode([
                'success' => true,
                'transactions' => $transactions,
                'offset' => $offset,
                'limit' => $limit
            ]);
        } catch (\Exception $e) {
            http_response_code(500);
            apiError('errors.user.transactions.list_failed', apiLocalizedText('errors.user.transactions.list_failed', 'Failed to load transactions', $user));
        }
    });

    SimpleRouter::get('/user/activity/{userId}', function($userId) {
        $user = RouteHelper::requireAuth();

        // Only admins can view the activity log
        if (empty($user['is_admin'])) {
            http_response_code(403);
            header('Content-Type: application/json');
            apiError('errors.user.activity.admin_required', apiLocalizedText('errors.user.activity.admin_required', 'Admin privileges are required', $user));
            return;
        }

        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();

        // Verify target user exists and is active
        $userStmt = $db->prepare("SELECT id FROM users WHERE id = ? AND is_active = TRUE");
        $userStmt->execute([$userId]);
        if (!$userStmt->fetch()) {
            http_response_code(404);
            apiError('errors.user.activity.user_not_found', apiLocalizedText('errors.user.activity.user_not_found', 'User not found', $user));
            return;
        }

        $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
        $limit  = isset($_GET['limit'])  ? max(1, min(100, (int)$_GET['limit'])) : 25;

        try {
            $stmt = $db->prepare('
                SELECT
                    ual.id,
                    ual.created_at,
                    ac.name  AS category,
                    at.label AS activity,
                    ual.object_name,
                    ual.meta
                FROM user_activity_log ual
                JOIN activity_types      at ON at.id = ual.activity_type_id
                JOIN activity_categories ac ON ac.id = at.category_id
                WHERE ual.user_id = ?
                ORDER BY ual.created_at DESC
                LIMIT ? OFFSET ?
            ');
            $stmt->bindValue(1, $userId, PDO::PARAM_INT);
            $stmt->bindValue(2, $limit,  PDO::PARAM_INT);
            $stmt->bindValue(3, $offset, PDO::PARAM_INT);
            $stmt->execute();

            $rows = $stmt->fetchAll();

            // Decode meta JSON so it arrives as an object, not a string
            foreach ($rows as &$row) {
                if (isset($row['meta']) && $row['meta'] !== null) {
                    $row['meta'] = json_decode($row['meta'], true);
                }
            }
            unset($row);

            echo json_encode([
                'success'  => true,
                'activity' => $rows,
                'offset'   => $offset,
                'limit'    => $limit,
            ]);
        } catch (\Exception $e) {
            http_response_code(500);
            apiError('errors.user.activity.list_failed', apiLocalizedText('errors.user.activity.list_failed', 'Failed to load activity log', $user));
        }
    });

    SimpleRouter::post('/credits/send', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!UserCredit::isEnabled()) {
            http_response_code(400);
            apiError('errors.credits.feature_disabled', apiLocalizedText('errors.credits.feature_disabled', 'Credits feature is disabled', $user));
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $recipientId = isset($input['recipient_id']) ? (int)$input['recipient_id'] : 0;
        $amount = isset($input['amount']) ? (int)$input['amount'] : 0;
        $message = isset($input['message']) ? trim($input['message']) : '';

        $senderId = (int)($user['user_id'] ?? $user['id']);

        // Validate amount
        if ($amount < 1 || $amount > 200) {
            http_response_code(400);
            apiError('errors.credits.send.invalid_amount', apiLocalizedText('errors.credits.send.invalid_amount', 'Amount must be between 1 and 200', $user));
            return;
        }

        // Can't send to yourself
        if ($senderId === $recipientId) {
            http_response_code(400);
            apiError('errors.credits.send.self_transfer_forbidden', apiLocalizedText('errors.credits.send.self_transfer_forbidden', 'You cannot send credits to yourself', $user));
            return;
        }

        $db = Database::getInstance()->getPdo();

        try {
            // Verify recipient exists and is active
            $recipientStmt = $db->prepare('SELECT id, username FROM users WHERE id = ? AND is_active = TRUE');
            $recipientStmt->execute([$recipientId]);
            $recipient = $recipientStmt->fetch();

            if (!$recipient) {
                http_response_code(404);
                apiError('errors.credits.send.recipient_not_found', apiLocalizedText('errors.credits.send.recipient_not_found', 'Recipient not found', $user));
                return;
            }

            // Check sender has enough credits
            $senderBalance = UserCredit::getBalance($senderId);
            if ($senderBalance < $amount) {
                http_response_code(400);
                apiError('errors.credits.send.insufficient_balance', apiLocalizedText('errors.credits.send.insufficient_balance', 'Insufficient balance', $user));
                return;
            }

            // Get configured transfer fee percentage
            $creditsConfig = \BinktermPHP\BbsConfig::getConfig()['credits'] ?? [];
            $feePercent = isset($creditsConfig['transfer_fee_percent']) ? (float)$creditsConfig['transfer_fee_percent'] : 0.05;
            $feePercent = max(0, min(1, $feePercent)); // Clamp between 0 and 1

            // Calculate fee and distribution
            $fee = (int)ceil($amount * $feePercent);
            $amountToRecipient = $amount - $fee;

            // Get all sysops (admins)
            $sysopStmt = $db->prepare('SELECT id, username FROM users WHERE is_admin = TRUE AND is_active = TRUE');
            $sysopStmt->execute();
            $sysops = $sysopStmt->fetchAll();

            if (empty($sysops)) {
                // No sysops, give full amount to recipient (shouldn't happen but handle gracefully)
                $amountToRecipient = $amount;
                $fee = 0;
            }

            // Debit sender (UserCredit methods handle their own transactions)
            $messageText = $message ? " - {$message}" : '';
            $debitSuccess = UserCredit::debit(
                $senderId,
                $amount,
                "Sent to {$recipient['username']}{$messageText}",
                $recipientId,
                UserCredit::TYPE_PAYMENT
            );

            if (!$debitSuccess) {
                http_response_code(500);
                apiError('errors.credits.send.debit_failed', apiLocalizedText('errors.credits.send.debit_failed', 'Failed to debit sender account', $user));
                return;
            }

            // Credit recipient
            $senderUsername = $user['username'];
            $creditSuccess = UserCredit::credit(
                $recipientId,
                $amountToRecipient,
                "Received from {$senderUsername}{$messageText}",
                $senderId,
                UserCredit::TYPE_PAYMENT
            );

            if (!$creditSuccess) {
                // Try to refund sender
                UserCredit::credit(
                    $senderId,
                    $amount,
                    "Refund: Failed transfer to {$recipient['username']}",
                    $recipientId,
                    UserCredit::TYPE_REFUND
                );
                http_response_code(500);
                apiError('errors.credits.send.credit_failed', apiLocalizedText('errors.credits.send.credit_failed', 'Failed to credit recipient account', $user));
                return;
            }

            // Distribute fee to sysops
            if ($fee > 0 && !empty($sysops)) {
                $feePerSysop = (int)floor($fee / count($sysops));
                $remainder = $fee - ($feePerSysop * count($sysops));

                foreach ($sysops as $index => $sysop) {
                    $sysopFee = $feePerSysop;
                    // Give remainder to first sysop
                    if ($index === 0) {
                        $sysopFee += $remainder;
                    }

                    if ($sysopFee > 0) {
                        UserCredit::credit(
                            (int)$sysop['id'],
                            $sysopFee,
                            "Transaction fee from {$senderUsername} → {$recipient['username']}",
                            $senderId,
                            UserCredit::TYPE_SYSTEM_REWARD
                        );
                    }
                }
            }

            echo json_encode([
                'success' => true,
                'fee' => $fee,
                'amount_received' => $amountToRecipient,
                'message_code' => 'ui.user_profile.send_credits_success',
                'message_params' => [
                    'symbol' => UserCredit::getCurrencySymbol(),
                    'amount' => $amount,
                    'username' => $recipient['username'],
                    'fee' => $fee,
                    'received' => $amountToRecipient
                ]
            ]);

        } catch (\Exception $e) {
            http_response_code(500);
            apiError('errors.credits.send.failed', apiLocalizedText('errors.credits.send.failed', 'Credit transfer failed', $user));
        }
    });

    SimpleRouter::get('/user/credits', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $balance = UserCredit::getBalance($user['user_id']);

        echo json_encode([
            'id' => $user['user_id'],
            'username' => $user['username'],
            'credit_balance' => (int)$balance
        ]);
    });

    SimpleRouter::get('/user/sessions', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();

        $stmt = $db->prepare("
            SELECT session_id as id, ip_address, created_at, expires_at,
                   CASE WHEN session_id = ? THEN 1 ELSE 0 END as is_current
            FROM user_sessions 
            WHERE user_id = ? AND expires_at > NOW()
            ORDER BY created_at DESC
        ");

        $currentSessionId = $_COOKIE['binktermphp_session'] ?? '';
        $stmt->execute([$currentSessionId, $user['user_id']]);
        $sessions = $stmt->fetchAll();

        echo json_encode(['sessions' => $sessions]);
    });

    SimpleRouter::delete('/user/sessions/{sessionId}', function($sessionId) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();

        // Only allow users to revoke their own sessions
        $stmt = $db->prepare("DELETE FROM user_sessions WHERE session_id = ? AND user_id = ?");
        $result = $stmt->execute([$sessionId, $user['user_id']]);

        if ($result) {
            echo json_encode([
                'success' => true,
                'message_code' => 'ui.settings.sessions.revoked_success'
            ]);
        } else {
            http_response_code(404);
            apiError('errors.user.sessions.revoke_failed', apiLocalizedText('errors.user.sessions.revoke_failed', 'Failed to revoke session', $user));
        }
    });

    SimpleRouter::delete('/user/sessions/all', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();

        // Delete all sessions for this user
        $stmt = $db->prepare("DELETE FROM user_sessions WHERE user_id = ?");
        $result = $stmt->execute([$user['user_id']]);

        if ($result) {
            // Clear the current session cookie
            setcookie('binktermphp_session', '', time() - 3600, '/');
            echo json_encode([
                'success' => true,
                'message_code' => 'ui.settings.sessions.logged_out_all_success'
            ]);
        } else {
            http_response_code(500);
            apiError('errors.user.sessions.revoke_all_failed', apiLocalizedText('errors.user.sessions.revoke_all_failed', 'Failed to revoke sessions', $user));
        }
    });

    // Get echolist filter preference
    // Get echolist filter preferences
    SimpleRouter::get('/user/echolist-preference', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();
        $stmt = $db->prepare("
            SELECT echolist_subscribed_only, echolist_unread_only
            FROM user_settings
            WHERE user_id = ?
        ");
        $stmt->execute([$user['user_id']]);
        $pref = $stmt->fetch();

        echo json_encode([
            'subscribed_only' => $pref ? (bool)$pref['echolist_subscribed_only'] : false,
            'unread_only'     => $pref ? (bool)$pref['echolist_unread_only']     : false,
        ]);
    });

    // Set echolist filter preferences
    SimpleRouter::post('/user/echolist-preference', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $subscribedOnly = !empty($input['subscribed_only']);
        $unreadOnly     = !empty($input['unread_only']);

        $db = Database::getInstance()->getPdo();

        $stmt = $db->prepare("
            INSERT INTO user_settings (user_id, echolist_subscribed_only, echolist_unread_only)
            VALUES (?, ?, ?)
            ON CONFLICT (user_id)
            DO UPDATE SET
                echolist_subscribed_only = EXCLUDED.echolist_subscribed_only,
                echolist_unread_only     = EXCLUDED.echolist_unread_only
        ");
        $stmt->execute([
            $user['user_id'],
            $subscribedOnly ? 'true' : 'false',
            $unreadOnly     ? 'true' : 'false',
        ]);

        echo json_encode(['success' => true]);
    });

    SimpleRouter::get('/whosonline', function() {
        $auth = new Auth();
        $user = $auth->requireAuth();

        header('Content-Type: application/json');

        $onlineUsers = $auth->getOnlineSessions(15);
        $onlineUserCount = $auth->getOnlineUserCount(15);
        $isAdmin = !empty($user['is_admin']);

        $responseUsers = array_map(function($onlineUser) use ($isAdmin) {
            $entry = [
                'user_id' => (int)$onlineUser['user_id'],
                'username' => $onlineUser['username'],
                'location' => $onlineUser['location'] ?? ''
            ];
            if ($isAdmin) {
                $entry['activity'] = $onlineUser['activity'] ?? '';
                $entry['service'] = $onlineUser['service'] ?? 'web';
                $entry['last_activity_ts'] = $onlineUser['last_activity'] ? (int)strtotime($onlineUser['last_activity']) : null;
            }
            return $entry;
        }, $onlineUsers);

        echo json_encode([
            'users' => $responseUsers,
            'online_user_count' => $onlineUserCount,
            'online_minutes' => 15
        ]);
    });

    SimpleRouter::post('/user/activity', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $activity = $input['activity'] ?? '';
        $sessionId = $_COOKIE['binktermphp_session'] ?? null;

        if (!$sessionId) {
            http_response_code(400);
            apiError('errors.user.activity.session_missing', apiLocalizedText('errors.user.activity.session_missing', 'Active session is required', $user));
            return;
        }
        $auth = new Auth();

        $auth->updateSessionActivity($sessionId, (string)$activity, \BinktermPHP\Auth::resolveClientIp());
        echo json_encode(['success' => true]);
    });

    SimpleRouter::get('/system/status', function() {
        $auth = new Auth();
        $auth->requireAuth();

        header('Content-Type: application/json');

        $db = Database::getInstance()->getPdo();

        // Get last poll time (we'll need to add this to a system_status table or use binkp logs)
        // For now, return some basic info
        $messagesTodayStmt = $db->query("SELECT COUNT(*) as count FROM echomail WHERE date_received > date('now')");
        $messagesToday = $messagesTodayStmt->fetch()['count'];

        echo json_encode([
            'last_poll' => null, // TODO: implement proper last poll tracking
            'messages_today' => (int)$messagesToday
        ]);
    });

    // Binkp API routes
    SimpleRouter::get('/binkp/status', function() {
        // Clean output buffer to prevent any warnings/output from corrupting JSON
        ob_start();

        $user = RouteHelper::requireAuth();

        // Check if user is admin
        if (!$user['is_admin']) {
            ob_clean();
            http_response_code(403);
            header('Content-Type: application/json');
            apiError('errors.binkp.admin_required', apiLocalizedText('errors.binkp.admin_required', 'Admin access required'), 403);
            return;
        }

        try {
            $controller = new \BinktermPHP\Binkp\Web\BinkpController();
            $status = $controller->getStatus();

            // Clean any unwanted output
            ob_clean();

            header('Content-Type: application/json');
            echo json_encode($status);
        } catch (\Exception $e) {
            ob_clean();
            http_response_code(500);
            header('Content-Type: application/json');
            apiError('', apiLocalizedText('', ''));
        }
    });

    SimpleRouter::post('/binkp/poll', function() {
        ob_start();

        $user = requireBinkpAdmin();

        try {
            $input = json_decode(file_get_contents('php://input'), true);
            $address = $input['address'] ?? '';

            $client = new \BinktermPHP\Admin\AdminDaemonClient();
            if (empty($address)) {
                $result = $client->binkPoll('all');
            } else {
                $result = $client->binkPoll($address);
            }

            ob_clean();
            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'message_code' => 'ui.api.binkp.poll_triggered',
                'result' => $result
            ]);
        } catch (\Exception $e) {
            ob_clean();
            http_response_code(500);
            header('Content-Type: application/json');
            apiError('errors.binkp.poll_failed', apiLocalizedText('errors.binkp.poll_failed', 'Failed to poll BinkP uplink'), 500);
        }
    });

    SimpleRouter::post('/binkp/poll-all', function() {
        ob_start();

        $user = requireBinkpAdmin();

        try {
            $client = new \BinktermPHP\Admin\AdminDaemonClient();
            $result = $client->binkPoll('all');

            ob_clean();
            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'message_code' => 'ui.api.binkp.poll_all_triggered',
                'result' => $result
            ]);
        } catch (\Exception $e) {
            ob_clean();
            http_response_code(500);
            header('Content-Type: application/json');
            apiError('errors.binkp.poll_all_failed', apiLocalizedText('errors.binkp.poll_all_failed', 'Failed to poll all BinkP uplinks'), 500);
        }
    });

    SimpleRouter::post('/binkp/process-packets', function() {
        ob_start();

        $user = requireBinkpAdmin();

        try {
            $client = new \BinktermPHP\Admin\AdminDaemonClient();
            $result = $client->processPackets();

            ob_clean();
            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'message_code' => 'ui.api.binkp.process_packets_started',
                'result' => $result
            ]);
        } catch (\Exception $e) {
            ob_clean();
            http_response_code(500);
            header('Content-Type: application/json');
            apiError('errors.binkp.process_packets_failed', apiLocalizedText('errors.binkp.process_packets_failed', 'Failed to process packets'), 500);
        }
    });

    SimpleRouter::get('/binkp/uplinks', function() {
        ob_start();

        $user = requireBinkpAdmin();

        try {
            $controller = new \BinktermPHP\Binkp\Web\BinkpController();
            $uplinks = $controller->getUplinks();

            ob_clean();
            header('Content-Type: application/json');
            echo json_encode($uplinks);
        } catch (\Exception $e) {
            ob_clean();
            http_response_code(500);
            header('Content-Type: application/json');
            apiError('', apiLocalizedText('', ''));
        }
    });

    SimpleRouter::post('/messages/{type}/{id}/forward-email', function($type, $id) {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $toEmail = trim((string)($user['email'] ?? ''));
        if (!$userId || $toEmail === '') {
            http_response_code(400);
            apiError('errors.messages.forward_email.email_required', apiLocalizedText('errors.messages.forward_email.email_required', 'An email address is required', $user), 400);
            return;
        }

        if (!in_array($type, ['echomail', 'netmail'], true)) {
            http_response_code(400);
            apiError('errors.messages.forward_email.invalid_type', apiLocalizedText('errors.messages.forward_email.invalid_type', 'Invalid message type', $user), 400);
            return;
        }

        $handler = new MessageHandler();
        $message = $handler->getMessage((int)$id, $type, $userId);
        if (!$message) {
            http_response_code(404);
            $errorKey = $type === 'echomail' ? 'errors.messages.echomail.not_found' : 'errors.messages.netmail.not_found';
            apiError($errorKey, apiLocalizedText($errorKey, 'Message not found', $user), 404);
            return;
        }

        try {
            $systemName = 'BinktermPHP System';
            try {
                $binkpConfig = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();
                $systemName = $binkpConfig->getSystemName();
            } catch (\Throwable $e) {
            }

            $area = '';
            if ($type === 'echomail') {
                $echoarea = trim((string)($message['echoarea'] ?? ''));
                $domain = trim((string)($message['domain'] ?? ''));
                $area = $echoarea !== '' ? $echoarea . ($domain !== '' ? '@' . $domain : '') : '';
            }

            $mail = new \BinktermPHP\Mail();
            if (!$mail->isEnabled()) {
                http_response_code(503);
                apiError('errors.messages.forward_email.mail_disabled', apiLocalizedText('errors.messages.forward_email.mail_disabled', 'Email sending is not configured', $user), 503);
                return;
            }

            $sent = $mail->sendMessageForward(
                $toEmail,
                $type,
                [
                    'subject' => (string)($message['subject'] ?? ''),
                    'from_name' => (string)($message['from_name'] ?? ''),
                    'from_address' => (string)($message['from_address'] ?? ''),
                    'to_name' => (string)($message['to_name'] ?? ''),
                    'to_address' => (string)($message['to_address'] ?? ''),
                    'area' => $area,
                    'date' => (string)($message['date_written'] ?? $message['date_received'] ?? ''),
                ],
                (string)($message['message_text'] ?? ''),
                $systemName
            );

            if (!$sent) {
                http_response_code(500);
                apiError('errors.messages.forward_email.failed', apiLocalizedText('errors.messages.forward_email.failed', 'Failed to forward message by email', $user), 500);
                return;
            }

            echo json_encode([
                'success' => true,
                'message_code' => 'ui.common.forwarded_to_email'
            ]);
        } catch (\Throwable $e) {
            http_response_code(500);
            apiError('errors.messages.forward_email.failed', apiLocalizedText('errors.messages.forward_email.failed', 'Failed to forward message by email', $user), 500);
        }
    });

    SimpleRouter::get('/binkp/uplink-status', function() {
        ob_start();

        requireBinkpAdmin();
        header('Content-Type: application/json');

        $address = trim((string)($_GET['address'] ?? ''));
        if ($address === '') {
            ob_clean();
            apiError('errors.binkp.uplink.address_required', apiLocalizedText('errors.binkp.uplink.address_required', 'Uplink address is required'), 400);
            return;
        }

        try {
            $controller = new \BinktermPHP\Binkp\Web\BinkpController();
            $result = $controller->testUplinkAuthentication($address);

            ob_clean();
            echo json_encode($result);
        } catch (\Exception $e) {
            ob_clean();
            http_response_code(500);
            apiError('errors.binkp.status_failed', apiLocalizedText('errors.binkp.status_failed', 'Failed to load BinkP status'), 500);
        }
    });

    SimpleRouter::post('/binkp/uplinks', function() {
        $user = requireBinkpAdmin();

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        echo json_encode($controller->addUplink($input));
    });

    SimpleRouter::put('/binkp/uplinks/{address}', function($address) {
        $user = requireBinkpAdmin();

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        echo json_encode($controller->updateUplink($address, $input));
    });

    SimpleRouter::delete('/binkp/uplinks/{address}', function($address) {
        $user = requireBinkpAdmin();

        header('Content-Type: application/json');

        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        echo json_encode($controller->removeUplink($address));
    });

    SimpleRouter::get('/binkp/files/inbound', function() {
        ob_start();

        $auth = new Auth();
        $auth->requireAuth();

        try {
            $controller = new \BinktermPHP\Binkp\Web\BinkpController();
            $files = $controller->getInboundFiles();

            ob_clean();
            header('Content-Type: application/json');
            echo json_encode($files);
        } catch (\Exception $e) {
            ob_clean();
            http_response_code(500);
            header('Content-Type: application/json');
            apiError('', apiLocalizedText('', ''));
        }
    });

    SimpleRouter::get('/binkp/files/outbound', function() {
        ob_start();

        $auth = new Auth();
        $auth->requireAuth();

        try {
            $controller = new \BinktermPHP\Binkp\Web\BinkpController();
            $files = $controller->getOutboundFiles();

            ob_clean();
            header('Content-Type: application/json');
            echo json_encode($files);
        } catch (\Exception $e) {
            ob_clean();
            http_response_code(500);
            header('Content-Type: application/json');
            apiError('', apiLocalizedText('', ''));
        }
    });

    SimpleRouter::post('/binkp/process/inbound', function() {
        ob_start();

        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        try {
            $client = new \BinktermPHP\Admin\AdminDaemonClient();
            $result = $client->processPackets();

            ob_clean();
            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'message_code' => 'ui.binkp.inbound_processing_completed',
                'result' => $result
            ]);
        } catch (\Exception $e) {
            ob_clean();
            http_response_code(500);
            header('Content-Type: application/json');
            apiError('errors.binkp.process_packets_failed', apiLocalizedText('errors.binkp.process_packets_failed', 'Failed to process packets'), 500);
        }
    });

    SimpleRouter::post('/binkp/process/outbound', function() {
        ob_start();

        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        try {
            $client = new \BinktermPHP\Admin\AdminDaemonClient();
            $result = $client->binkPoll('all');

            ob_clean();
            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'message_code' => 'ui.binkp.outbound_processing_completed',
                'result' => $result
            ]);
        } catch (\Exception $e) {
            ob_clean();
            http_response_code(500);
            header('Content-Type: application/json');
            apiError('errors.binkp.process_outbound_failed', apiLocalizedText('errors.binkp.process_outbound_failed', 'Failed to process outbound queue'), 500);
        }
    });

    SimpleRouter::get('/binkp/kept-packets/inspect', function() {
        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        if (!\BinktermPHP\License::isValid()) {
            apiError('errors.binkp.kept_packets.license_required', apiLocalizedText('errors.binkp.kept_packets.license_required', 'Viewing packet files requires registration', $user), 403);
            return;
        }

        header('Content-Type: application/json');

        $type     = $_GET['type']     ?? 'inbound';
        $date     = $_GET['date']     ?? '';
        $filename = $_GET['filename'] ?? '';

        if (!in_array($type, ['inbound', 'outbound'], true) || empty($filename)) {
            apiError('errors.binkp.kept_packets.invalid_type', 'Invalid parameters', 400);
            return;
        }

        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        echo json_encode($controller->inspectPacket($type, $date, $filename));
    });

    SimpleRouter::get('/binkp/kept-packets/download', function() {
        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        if (!\BinktermPHP\License::isValid()) {
            apiError('errors.binkp.kept_packets.license_required', apiLocalizedText('errors.binkp.kept_packets.license_required', 'Viewing packet files requires registration', $user), 403);
            return;
        }

        $type     = $_GET['type'] ?? 'inbound';
        $date     = $_GET['date'] ?? '';
        $filename = $_GET['filename'] ?? '';

        if (!in_array($type, ['inbound', 'outbound'], true) || empty($filename)) {
            apiError('errors.binkp.kept_packets.invalid_type', 'Invalid parameters', 400);
            return;
        }

        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        $filepath = $controller->getKeptPacketDownloadPath($type, $date, $filename);
        if ($filepath === null) {
            apiError('errors.binkp.kept_packets.inspect_failed', 'File not found', 404);
            return;
        }

        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . filesize($filepath));
        header('Content-Disposition: attachment; filename="' . basename($filepath) . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($filepath);
    });

    SimpleRouter::get('/binkp/queue/inspect', function() {
        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        if (!\BinktermPHP\License::isValid()) {
            header('Content-Type: application/json');
            apiError('errors.binkp.kept_packets.license_required', apiLocalizedText('errors.binkp.kept_packets.license_required', 'Viewing packets requires a registered license', $user), 403);
            return;
        }

        header('Content-Type: application/json');

        $type     = $_GET['type']     ?? 'inbound';
        $filename = $_GET['filename'] ?? '';

        if (!in_array($type, ['inbound', 'outbound'], true) || empty($filename)) {
            apiError('errors.binkp.kept_packets.invalid_type', 'Invalid parameters', 400);
            return;
        }

        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        echo json_encode($controller->inspectQueuePacket($type, $filename));
    });

    SimpleRouter::get('/binkp/queue/download', function() {
        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        if (!\BinktermPHP\License::isValid()) {
            header('Content-Type: application/json');
            apiError('errors.binkp.kept_packets.license_required', apiLocalizedText('errors.binkp.kept_packets.license_required', 'Viewing packets requires a registered license', $user), 403);
            return;
        }

        $type     = $_GET['type']     ?? 'inbound';
        $filename = $_GET['filename'] ?? '';

        if (!in_array($type, ['inbound', 'outbound'], true) || empty($filename)) {
            header('Content-Type: application/json');
            apiError('errors.binkp.kept_packets.invalid_type', 'Invalid parameters', 400);
            return;
        }

        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        $filepath = $controller->resolveQueuePacketPath($type, $filename);
        if ($filepath === null) {
            header('Content-Type: application/json');
            apiError('errors.binkp.queue.inspect_failed', 'File not found', 404);
            return;
        }

        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . filesize($filepath));
        header('Content-Disposition: attachment; filename="' . basename($filepath) . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($filepath);
    });

    SimpleRouter::get('/binkp/hub-outbound', function() {
        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        header('Content-Type: application/json');

        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        echo json_encode($controller->getHubOutboundQueue());
    });

    SimpleRouter::delete('/binkp/hub-outbound', function() {
        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $ids = is_array($input['ids'] ?? null) ? $input['ids'] : [];
        if (empty($ids)) {
            apiError('errors.binkp.hub_outbound.invalid_id', 'Invalid parameters', 400);
            return;
        }

        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        echo json_encode($controller->deleteHubOutboundRows($ids));
    });

    SimpleRouter::get('/binkp/hub-outbound/inspect', function() {
        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        header('Content-Type: application/json');

        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            apiError('errors.binkp.hub_outbound.invalid_id', 'Invalid parameters', 400);
            return;
        }

        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        echo json_encode($controller->inspectHubOutboundPacket($id));
    });

    SimpleRouter::get('/binkp/hub-outbound/download', function() {
        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        if (!\BinktermPHP\License::isValid()) {
            header('Content-Type: application/json');
            apiError('errors.binkp.kept_packets.license_required', apiLocalizedText('errors.binkp.kept_packets.license_required', 'Viewing packets requires a registered license', $user), 403);
            return;
        }

        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            header('Content-Type: application/json');
            apiError('errors.binkp.hub_outbound.invalid_id', 'Invalid parameters', 400);
            return;
        }

        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        $packet = $controller->getHubOutboundPacketBytes($id);
        if ($packet === null) {
            header('Content-Type: application/json');
            apiError('errors.binkp.queue.inspect_failed', 'Packet not found', 404);
            return;
        }

        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . strlen($packet['bytes']));
        header('Content-Disposition: attachment; filename="' . $packet['filename'] . '"');
        header('X-Content-Type-Options: nosniff');
        echo $packet['bytes'];
    });

    SimpleRouter::get('/binkp/kept-packets/bundle/list', function() {
        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        if (!\BinktermPHP\License::isValid()) {
            apiError('errors.binkp.kept_packets.license_required', apiLocalizedText('errors.binkp.kept_packets.license_required', 'Viewing packet files requires registration', $user), 403);
            return;
        }

        header('Content-Type: application/json');

        $type     = $_GET['type']     ?? 'inbound';
        $date     = $_GET['date']     ?? '';
        $filename = $_GET['filename'] ?? '';

        if (!in_array($type, ['inbound', 'outbound'], true) || empty($filename)) {
            apiError('errors.binkp.kept_packets.invalid_type', 'Invalid parameters', 400);
            return;
        }

        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        echo json_encode($controller->listBundleContents($type, $date, $filename));
    });

    SimpleRouter::get('/binkp/kept-packets/bundle/inspect', function() {
        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        if (!\BinktermPHP\License::isValid()) {
            apiError('errors.binkp.kept_packets.license_required', apiLocalizedText('errors.binkp.kept_packets.license_required', 'Viewing packet files requires registration', $user), 403);
            return;
        }

        header('Content-Type: application/json');

        $type     = $_GET['type']     ?? 'inbound';
        $date     = $_GET['date']     ?? '';
        $bundle   = $_GET['bundle']   ?? '';
        $pkt      = $_GET['pkt']      ?? '';

        if (!in_array($type, ['inbound', 'outbound'], true) || empty($bundle) || empty($pkt)) {
            apiError('errors.binkp.kept_packets.invalid_type', 'Invalid parameters', 400);
            return;
        }

        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        echo json_encode($controller->inspectBundlePacket($type, $date, $bundle, $pkt));
    });

    SimpleRouter::get('/binkp/kept-packets/bundle/download', function() {
        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        if (!\BinktermPHP\License::isValid()) {
            apiError('errors.binkp.kept_packets.license_required', apiLocalizedText('errors.binkp.kept_packets.license_required', 'Viewing packet files requires registration', $user), 403);
            return;
        }

        $type     = $_GET['type']     ?? 'inbound';
        $date     = $_GET['date']     ?? '';
        $filename = $_GET['filename'] ?? '';

        if (!in_array($type, ['inbound', 'outbound'], true) || empty($filename)) {
            apiError('errors.binkp.kept_packets.invalid_type', 'Invalid parameters', 400);
            return;
        }

        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        $filepath = $controller->getKeptBundleDownloadPath($type, $date, $filename);
        if ($filepath === null) {
            apiError('errors.binkp.kept_packets.inspect_failed', 'File not found', 404);
            return;
        }

        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . filesize($filepath));
        header('Content-Disposition: attachment; filename="' . basename($filepath) . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($filepath);
    });

    SimpleRouter::get('/binkp/kept-packets', function() {
        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        if (!\BinktermPHP\License::isValid()) {
            apiError('errors.binkp.kept_packets.license_required', apiLocalizedText('errors.binkp.kept_packets.license_required', 'Viewing packet files requires registration', $user), 403);
            return;
        }

        header('Content-Type: application/json');

        $type = $_GET['type'] ?? 'inbound';
        if (!in_array($type, ['inbound', 'outbound'], true)) {
            apiError('errors.binkp.kept_packets.invalid_type', 'type must be inbound or outbound', 400);
            return;
        }

        $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
        $limit  = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
        $date   = isset($_GET['date']) && $_GET['date'] !== '' ? (string)$_GET['date'] : null;

        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        echo json_encode($controller->getKeptPackets($type, $offset, $limit, $date));
    });

    SimpleRouter::get('/binkp/logs', function() {
        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        header('Content-Type: application/json');

        $lines = intval($_GET['lines'] ?? 100);
        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        echo json_encode($controller->getLogs($lines));
    });

    SimpleRouter::get('/binkp/logs/search', function() {
        $user = RouteHelper::requireAuth();
        requireBinkpAdmin($user);

        header('Content-Type: application/json');

        $q = trim($_GET['q'] ?? '');
        if (strlen($q) < 2) {
            apiError('errors.binkp.logs.search_query_too_short', 'Query must be at least 2 characters', 400);
            return;
        }

        $controller = new \BinktermPHP\Binkp\Web\BinkpController();
        $result = $controller->searchLogs($q);
        $encoded = json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false) {
            apiError('errors.binkp.logs.search_failed', 'Failed to encode search results', 500);
            return;
        }
        echo $encoded;
    });

    // Test endpoint to verify delete endpoint is accessible
    SimpleRouter::get('/messages/echomail/delete-test', function() {
        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'message_code' => 'ui.api.debug.delete_endpoint_accessible'
        ]);
    });

    // Message sharing API endpoints
    SimpleRouter::post('/messages/echomail/{id}/share', function($id) {
        header('Content-Type: application/json');

        $user = RouteHelper::requireAuth();
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        $input = json_decode(file_get_contents('php://input'), true);

        // Properly handle boolean conversion for is_public
        $isPublic = false;
        if (isset($input['public'])) {
            $isPublic = filter_var($input['public'], FILTER_VALIDATE_BOOLEAN);
        }

        // Properly handle expires_hours
        $expiresHours = null;
        if (isset($input['expires_hours']) && $input['expires_hours'] !== '' && $input['expires_hours'] !== null) {
            $expiresHours = intval($input['expires_hours']);
            if ($expiresHours <= 0) {
                $expiresHours = null; // Treat 0 or negative as no expiration
            }
        }

        $aiOgSummary = isset($input['ai_og_summary']) ? (string)$input['ai_og_summary'] : null;

        try {
            $handler = new MessageHandler();
            $result = $handler->createMessageShare($id, 'echomail', $userId, $isPublic, $expiresHours, $aiOgSummary);

            if ($result['success']) {
                echo json_encode($result);
            } else {
                http_response_code(400);
                $result = apiLocalizeErrorPayload($result, $user);
                echo json_encode($result);
            }
        } catch (Exception $e) {
            apiError('errors.messages.share_create_failed', apiLocalizedText('errors.messages.share_create_failed', 'Failed to create share link'), 500);
        }
    });

    SimpleRouter::get('/messages/echomail/{id}/shares', function($id) {
        header('Content-Type: application/json');

        $user = RouteHelper::requireAuth();
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        try {
            $handler = new MessageHandler();
            $result = $handler->getMessageShares($id, 'echomail', $userId);
            $result = apiLocalizeErrorPayload($result, $user);
            echo json_encode($result);
        } catch (Exception $e) {
            apiError('errors.messages.share_lookup_failed', apiLocalizedText('errors.messages.share_lookup_failed', 'Failed to load share links'), 500);
        }
    });

    SimpleRouter::delete('/messages/echomail/{id}/share', function($id) {
        header('Content-Type: application/json');

        $user = RouteHelper::requireAuth();
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        try {
            $handler = new MessageHandler();
            $result = $handler->revokeShare($id, 'echomail', $userId);

            if ($result['success']) {
                echo json_encode($result);
            } else {
                http_response_code(404);
                $result = apiLocalizeErrorPayload($result, $user);
                echo json_encode($result);
            }
        } catch (Exception $e) {
            apiError('errors.messages.share_revoke_failed', apiLocalizedText('errors.messages.share_revoke_failed', 'Failed to revoke share link'), 500);
        }
    });

    SimpleRouter::post('/messages/echomail/{id}/share/friendly-url', function($id) {
        header('Content-Type: application/json');

        $user   = RouteHelper::requireAuth();
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        try {
            $handler = new MessageHandler();
            $result  = $handler->generateSlugForExistingShare((int)$id, 'echomail', $userId);

            if ($result['success']) {
                echo json_encode($result);
            } else {
                http_response_code(404);
                $result = apiLocalizeErrorPayload($result, $user);
                echo json_encode($result);
            }
        } catch (Exception $e) {
            apiError('errors.messages.shared.slug_generation_failed', apiLocalizedText('errors.messages.shared.slug_generation_failed', 'Cannot generate share slug for this message'), 500);
        }
    });

    SimpleRouter::post('/messages/echomail/{id}/share/image', function($id) {
        header('Content-Type: application/json');

        $user   = RouteHelper::requireAuth();
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        if (empty($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            $code = $_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE;
            apiError('errors.messages.share.image_upload_failed', apiLocalizedText('errors.messages.share.image_upload_failed', 'Failed to upload preview image'), 400);
            return;
        }

        try {
            $handler = new MessageHandler();
            $result  = $handler->uploadShareOgImage((int)$id, 'echomail', $userId, $_FILES['image']);

            if ($result['success']) {
                echo json_encode($result);
            } else {
                http_response_code(400);
                $result = apiLocalizeErrorPayload($result, $user);
                echo json_encode($result);
            }
        } catch (Exception $e) {
            apiError('errors.messages.share.image_upload_failed', apiLocalizedText('errors.messages.share.image_upload_failed', 'Failed to upload preview image'), 500);
        }
    });

    SimpleRouter::delete('/messages/echomail/{id}/share/image', function($id) {
        header('Content-Type: application/json');

        $user   = RouteHelper::requireAuth();
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        try {
            $handler = new MessageHandler();
            $result  = $handler->deleteShareOgImage((int)$id, 'echomail', $userId);

            if ($result['success']) {
                echo json_encode($result);
            } else {
                http_response_code(404);
                $result = apiLocalizeErrorPayload($result, $user);
                echo json_encode($result);
            }
        } catch (Exception $e) {
            apiError('errors.messages.share.image_remove_failed', apiLocalizedText('errors.messages.share.image_remove_failed', 'Failed to remove preview image'), 500);
        }
    });

    SimpleRouter::post('/messages/echomail/{id}/share-summary', function($id) {
        header('Content-Type: application/json');

        $user   = RouteHelper::requireAuth();
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        $bbsConfig = \BinktermPHP\BbsConfig::getConfig();
        if (empty($bbsConfig['ai_assistant']['share_summary_enabled'])) {
            http_response_code(403);
            apiError('errors.admin.ai_settings.share_summary_disabled', apiLocalizedText('errors.admin.ai_settings.share_summary_disabled', 'AI share summaries are not enabled'));
            return;
        }

        try {
            $handler = new MessageHandler();
            $message = $handler->getMessage((int)$id, 'echomail', $userId);

            if (!$message) {
                http_response_code(404);
                apiError('errors.messages.not_found', apiLocalizedText('errors.messages.not_found', 'Message not found'));
                return;
            }

            $localeResolver = new \BinktermPHP\I18n\LocaleResolver(new \BinktermPHP\I18n\Translator());
            $locale = $localeResolver->resolveLocale(null, $user);

            $summary = \BinktermPHP\AI\ShareSummaryGenerator::generate($message, $locale);

            echo json_encode(['success' => true, 'summary' => $summary]);
        } catch (\Throwable $e) {
            getServerLogger()->error('Share summary generation failed: ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.admin.ai_settings.share_summary_failed', apiLocalizedText('errors.admin.ai_settings.share_summary_failed', 'Failed to generate summary'));
        }
    });

    SimpleRouter::get('/messages/shared/{area}/{slug}', function($area, $slug) {
        header('Content-Type: application/json');

        $auth   = new Auth();
        $user   = $auth->getCurrentUser();
        $userId = $user ? ($user['user_id'] ?? $user['id'] ?? null) : null;

        try {
            $handler = new MessageHandler();
            $result  = $handler->getSharedMessageBySlug($area, $slug, $userId, false);

            if ($result['success']) {
                echo json_encode($result);
            } else {
                $result = apiLocalizeErrorPayload($result, $user);
                $statusCode = (($result['error_code'] ?? '') === 'errors.messages.shared.login_required') ? 401 : 404;
                http_response_code($statusCode);
                echo json_encode($result);
            }
        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.messages.shared.lookup_failed', apiLocalizedText('errors.messages.shared.lookup_failed', 'Failed to load shared message'), 500);
        }
    })->where(['area' => '[A-Za-z0-9@._-]+', 'slug' => '[A-Za-z0-9_-]+']);

    SimpleRouter::get('/messages/shared/{shareKey}', function($shareKey) {
        header('Content-Type: application/json');

        // Get current user if logged in, but don't require auth
        $auth = new Auth();
        $user = $auth->getCurrentUser();
        $userId = $user ? ($user['user_id'] ?? $user['id'] ?? null) : null;

        try {
            $handler = new MessageHandler();
            $result = $handler->getSharedMessage($shareKey, $userId, false);

            if ($result['success']) {
                echo json_encode($result);
            } else {
                $result = apiLocalizeErrorPayload($result, $user);
                $statusCode = (($result['error_code'] ?? '') === 'errors.messages.shared.login_required') ? 401 : 404;
                http_response_code($statusCode);
                echo json_encode($result);
            }
        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.messages.shared.lookup_failed', apiLocalizedText('errors.messages.shared.lookup_failed', 'Failed to load shared message'), 500);
        }
    });

    SimpleRouter::get('/user/shares', function() {
        header('Content-Type: application/json');

        $user = RouteHelper::requireAuth();
        $userId = $user['user_id'] ?? $user['id'] ?? null;

        try {
            $handler = new MessageHandler();
            $shares = $handler->getUserShares($userId);
            echo json_encode(['success' => true, 'shares' => $shares]);
        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.messages.shared.user_shares_failed', apiLocalizedText('errors.messages.shared.user_shares_failed', 'Failed to load user shares'), 500);
        }
    });

    SimpleRouter::get('/taglines', function() {
        $user = RouteHelper::requireAuth();

        header('Content-Type: application/json');

        try {
            $path = __DIR__ . '/../config/taglines.txt';
            $raw = file_exists($path) ? file_get_contents($path) : '';
            if ($raw === false) {
                $raw = '';
            }
            $lines = preg_split('/\r\n|\r|\n/', (string)$raw) ?: [];
            $taglines = [];
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }
                $taglines[] = $trimmed;
            }
            echo json_encode(['success' => true, 'taglines' => $taglines]);
        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.taglines.load_failed', apiLocalizedText('errors.taglines.load_failed', 'Failed to load taglines'), 500);
        }
    });

    // Client-side i18n catalog endpoint (supports lazy namespace loading)
    SimpleRouter::get('/i18n/catalog', function() {
        header('Content-Type: application/json');

        $translator = new Translator();
        $resolver = new LocaleResolver($translator);
        $auth = new Auth();
        $currentUser = $auth->getCurrentUser();

        $requestedLocale = isset($_GET['locale']) ? (string)$_GET['locale'] : null;
        $resolvedLocale = $resolver->resolveLocale($requestedLocale, $currentUser);

        $nsRaw = trim((string)($_GET['ns'] ?? 'common'));
        $namespaces = preg_split('/\s*,\s*/', $nsRaw) ?: ['common'];
        $namespaces = array_values(array_filter(array_map('trim', $namespaces), static function ($ns) {
            return $ns !== '';
        }));
        if (empty($namespaces)) {
            $namespaces = ['common'];
        }

        $catalogs = [];
        foreach ($namespaces as $namespace) {
            $catalogs[$namespace] = $translator->getCatalog($resolvedLocale, $namespace);
        }

        $resolver->persistLocale($resolvedLocale);

        echo json_encode([
            'success' => true,
            'locale' => $resolvedLocale,
            'default_locale' => $translator->getDefaultLocale(),
            'catalogs' => $catalogs
        ]);
    });

    // User settings API endpoints
    SimpleRouter::get('/pgp/key/{userId}', function($userId) {
        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('pgp')) {
            apiError('errors.pgp.disabled', apiLocalizedText('errors.pgp.disabled', 'PGP is disabled on this system.'), 404);
        }

        header('Content-Type: application/json');

        try {
            $service = new PgpKeyService();
            $keys = $service->getPublicKeysForUser((int)$userId);

            echo json_encode([
                'success' => true,
                'preferred_key' => $keys[0] ?? null,
                'keys' => $keys
            ]);
        } catch (Exception $e) {
            apiError('errors.pgp.load_failed', apiLocalizedText('errors.pgp.load_failed', 'Failed to load PGP keys'), 500);
        }
    });

    SimpleRouter::get('/pgp/lookup', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('pgp')) {
            apiError('errors.pgp.disabled', apiLocalizedText('errors.pgp.disabled', 'PGP is disabled on this system.', $user), 403);
        }

        $search = trim((string)($_GET['search'] ?? ''));
        $address = trim((string)($_GET['address'] ?? ''));
        $op = strtolower(trim((string)($_GET['op'] ?? 'index')));
        $mode = strtolower(trim((string)($_GET['mode'] ?? 'compose')));

        try {
            $service = new \BinktermPHP\PgpLookupService();
            $isLocalAddress = $service->isLocalAddress($address);
            $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

            if ($op === 'get') {
                $key = ($mode === 'verify')
                    ? $service->findPublicKeyForVerification($search, $address, $userId)
                    : $service->findPublicKeyForDestination($search, $address, $userId);
                echo json_encode([
                    'success' => true,
                    'is_local_address' => $isLocalAddress,
                    'key' => $key,
                ]);
                return;
            }

            echo json_encode([
                'success' => true,
                'is_local_address' => $isLocalAddress,
                'keys' => $service->searchPublicKeysForDestination($search, $address, $userId),
            ]);
        } catch (Exception $e) {
            apiError('errors.pgp.load_failed', apiLocalizedText('errors.pgp.load_failed', 'Failed to load PGP keys', $user), 500);
        }
    });

    SimpleRouter::get('/user/pgp/keys', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('pgp')) {
            apiError('errors.pgp.disabled', apiLocalizedText('errors.pgp.disabled', 'PGP is disabled on this system.', $user), 403);
        }

        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

        try {
            $service = new PgpKeyService();
            echo json_encode([
                'success' => true,
                'keys' => $service->listKeysForUser($userId)
            ]);
        } catch (Exception $e) {
            apiError('errors.pgp.load_failed', apiLocalizedText('errors.pgp.load_failed', 'Failed to load PGP keys', $user), 500);
        }
    });

    SimpleRouter::post('/user/pgp/keys', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('pgp')) {
            apiError('errors.pgp.disabled', apiLocalizedText('errors.pgp.disabled', 'PGP is disabled on this system.', $user), 403);
        }

        $body = json_decode(file_get_contents('php://input'), true);
        $armoredPublicKey = trim((string)($body['armored_public_key'] ?? ''));
        $label = isset($body['label']) ? (string)$body['label'] : null;
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

        if ($armoredPublicKey === '') {
            apiError('errors.pgp.public_key_required', apiLocalizedText('errors.pgp.public_key_required', 'A public key is required', $user), 400);
        }

        try {
            $service = new PgpKeyService();
            $key = $service->uploadPublicKey($userId, $armoredPublicKey, $label);
            ActivityTracker::track($userId, ActivityTracker::TYPE_PGP_KEY_UPLOAD, null, $key['fingerprint'] ?? null);
            echo json_encode([
                'success' => true,
                'message_code' => 'ui.settings.pgp.upload_success',
                'key' => $key
            ]);
        } catch (InvalidArgumentException $e) {
            apiError('errors.pgp.invalid_key', apiLocalizedText('errors.pgp.invalid_key', 'Invalid PGP public key', $user), 400);
        } catch (Exception $e) {
            apiError('errors.pgp.save_failed', apiLocalizedText('errors.pgp.save_failed', 'Failed to save PGP key', $user), 500);
        }
    });

    SimpleRouter::post('/user/pgp/keys/managed', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('pgp')) {
            apiError('errors.pgp.disabled', apiLocalizedText('errors.pgp.disabled', 'PGP is disabled on this system.', $user), 403);
        }
        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('pgp_managed_keys')) {
            apiError('errors.pgp.managed_disabled', apiLocalizedText('errors.pgp.managed_disabled', 'Managed PGP key generation is disabled on this system.', $user), 403);
        }

        $body = json_decode(file_get_contents('php://input'), true);
        $armoredPublicKey = trim((string)($body['armored_public_key'] ?? ''));
        $encryptedPrivateKey = trim((string)($body['encrypted_private_key'] ?? ''));
        $label = isset($body['label']) ? (string)$body['label'] : null;
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

        if ($armoredPublicKey === '' || $encryptedPrivateKey === '') {
            apiError('errors.pgp.invalid_keypair', apiLocalizedText('errors.pgp.invalid_keypair', 'A public and private key are required', $user), 400);
        }

        try {
            $service = new PgpKeyService();
            $key = $service->storeManagedKeyPair($userId, $armoredPublicKey, $encryptedPrivateKey, $label);
            ActivityTracker::track($userId, ActivityTracker::TYPE_PGP_KEY_GENERATE, null, $key['fingerprint'] ?? null);
            echo json_encode([
                'success' => true,
                'message_code' => 'ui.settings.pgp.generate_success',
                'key' => $key
            ]);
        } catch (InvalidArgumentException $e) {
            apiError('errors.pgp.invalid_keypair', apiLocalizedText('errors.pgp.invalid_keypair', 'Invalid PGP keypair', $user), 400);
        } catch (Exception $e) {
            apiError('errors.pgp.save_failed', apiLocalizedText('errors.pgp.save_failed', 'Failed to save PGP key', $user), 500);
        }
    });

    SimpleRouter::post('/user/pgp/keys/{fingerprint}/primary', function($fingerprint) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('pgp')) {
            apiError('errors.pgp.disabled', apiLocalizedText('errors.pgp.disabled', 'PGP is disabled on this system.', $user), 403);
        }

        try {
            $service = new PgpKeyService();
            $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
            $changed = $service->setPrimaryKey($userId, (string)$fingerprint);
            if (!$changed) {
                apiError('errors.pgp.key_not_found', apiLocalizedText('errors.pgp.key_not_found', 'PGP key not found', $user), 404);
            }

            ActivityTracker::track($userId, ActivityTracker::TYPE_PGP_KEY_PRIMARY, null, $fingerprint);
            echo json_encode([
                'success' => true,
                'message_code' => 'ui.settings.pgp.primary_updated'
            ]);
        } catch (Exception $e) {
            apiError('errors.pgp.save_failed', apiLocalizedText('errors.pgp.save_failed', 'Failed to save PGP key', $user), 500);
        }
    });

    SimpleRouter::delete('/user/pgp/keys/{fingerprint}', function($fingerprint) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('pgp')) {
            apiError('errors.pgp.disabled', apiLocalizedText('errors.pgp.disabled', 'PGP is disabled on this system.', $user), 403);
        }

        try {
            $service = new PgpKeyService();
            $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
            $deleted = $service->deleteKey($userId, (string)$fingerprint);
            if (!$deleted) {
                apiError('errors.pgp.key_not_found', apiLocalizedText('errors.pgp.key_not_found', 'PGP key not found', $user), 404);
            }

            ActivityTracker::track($userId, ActivityTracker::TYPE_PGP_KEY_DELETE, null, $fingerprint);
            echo json_encode([
                'success' => true,
                'message_code' => 'ui.settings.pgp.delete_success'
            ]);
        } catch (Exception $e) {
            apiError('errors.pgp.delete_failed', apiLocalizedText('errors.pgp.delete_failed', 'Failed to delete PGP key', $user), 500);
        }
    });

    SimpleRouter::get('/user/pgp/private-key/{fingerprint}', function($fingerprint) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('pgp')) {
            apiError('errors.pgp.disabled', apiLocalizedText('errors.pgp.disabled', 'PGP is disabled on this system.', $user), 403);
        }
        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('pgp_managed_keys')) {
            apiError('errors.pgp.managed_disabled', apiLocalizedText('errors.pgp.managed_disabled', 'Managed PGP key generation is disabled on this system.', $user), 403);
        }

        try {
            $service = new PgpKeyService();
            $row = $service->getEncryptedPrivateKey((int)($user['user_id'] ?? $user['id'] ?? 0), (string)$fingerprint);
            if (!$row) {
                apiError('errors.pgp.private_key_not_found', apiLocalizedText('errors.pgp.private_key_not_found', 'Private key not found', $user), 404);
            }

            echo json_encode([
                'success' => true,
                'fingerprint' => $row['fingerprint'],
                'encrypted_private_key' => $row['encrypted_private_key']
            ]);
        } catch (Exception $e) {
            apiError('errors.pgp.load_failed', apiLocalizedText('errors.pgp.load_failed', 'Failed to load PGP keys', $user), 500);
        }
    });

    SimpleRouter::get('/user/settings', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;

        try {
            $handler = new MessageHandler();
            $settings = $handler->getUserSettings($userId);

            $translator = new Translator();
            $resolver = new LocaleResolver($translator);
            $settings['locale'] = $resolver->resolveLocale((string)($settings['locale'] ?? ''), $settings);
            $resolver->persistLocale($settings['locale']);

            // Append shell preference from UserMeta
            if ($userId) {
                $meta = new \BinktermPHP\UserMeta();
                $settings['shell'] = $meta->getValue((int)$userId, 'shell') ?? '';
                $settings['chat_notification_sound'] = $meta->getValue((int)$userId, 'chat_notification_sound') ?? 'notify3';
                $settings['echomail_notification_sound'] = $meta->getValue((int)$userId, 'echomail_notification_sound') ?? 'disabled';
                $settings['netmail_notification_sound'] = $meta->getValue((int)$userId, 'netmail_notification_sound') ?? 'notify1';
                $settings['file_notification_sound'] = $meta->getValue((int)$userId, 'file_notification_sound') ?? 'disabled';
                $settings['compose_advanced_open'] = $meta->getValue((int)$userId, 'compose_advanced_open') === 'true';
                $rawWrap = $meta->getValue((int)$userId, 'compose_hard_wrap');
                $settings['compose_hard_wrap'] = $rawWrap !== null ? (int)$rawWrap : 72;
                $settings['media_render_mode'] = $meta->getValue((int)$userId, 'media_render_mode') ?? 'click';
            }

            $settings['effective_date_display_style'] = MessageHandler::resolveDateDisplayStyle($userId, $settings);
            $settings['effective_echomail_date_field'] = MessageHandler::resolveEchomailDateField($userId, $settings);

            $settings['license_valid'] = \BinktermPHP\License::isValid();

            echo json_encode(['success' => true, 'settings' => $settings]);
        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.settings.load_failed', apiLocalizedText('errors.settings.load_failed', 'Failed to load user settings'), 500);
        }
    });

    SimpleRouter::post('/user/settings', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $input = json_decode(file_get_contents('php://input'), true);

        if (!$input || !isset($input['settings'])) {
            apiError('errors.settings.invalid_input', apiLocalizedText('errors.settings.invalid_input', 'Invalid input'), 400);
            return;
        }

        try {
            $settings = $input['settings'];
            $metaSettingsUpdated = false;

            if (isset($settings['locale'])) {
                $translator = new Translator();
                $resolver = new LocaleResolver($translator);
                $settings['locale'] = $resolver->resolveLocale((string)$settings['locale']);
                $resolver->persistLocale($settings['locale']);
            }

            $validNotificationSounds = ['disabled', 'notify1', 'notify2', 'notify3', 'notify4', 'notify5'];

            // Handle shell preference separately (stored in UserMeta, not user_settings table)
            if ($userId) {
                $meta = new \BinktermPHP\UserMeta();

                if (isset($settings['shell']) && !\BinktermPHP\AppearanceConfig::isShellLocked()) {
                    $shellVal = (string)$settings['shell'];
                    if (in_array($shellVal, ['web', 'bbs-menu'], true)) {
                        $meta->setValue((int)$userId, 'shell', $shellVal);
                        $metaSettingsUpdated = true;
                    }
                }

                $notificationSoundMetaKeys = [
                    'chat_notification_sound',
                    'echomail_notification_sound',
                    'netmail_notification_sound',
                    'file_notification_sound'
                ];

                foreach ($notificationSoundMetaKeys as $key) {
                    if (!isset($settings[$key])) {
                        continue;
                    }

                    $soundVal = (string)$settings[$key];
                    if (!in_array($soundVal, $validNotificationSounds, true)) {
                        if ($key === 'chat_notification_sound') {
                            $soundVal = 'notify3';
                        } elseif ($key === 'netmail_notification_sound') {
                            $soundVal = 'notify1';
                        } else {
                            $soundVal = 'disabled';
                        }
                    }

                    $meta->setValue((int)$userId, $key, $soundVal);
                    $metaSettingsUpdated = true;
                }

                if (isset($settings['compose_advanced_open'])) {
                    $meta->setValue((int)$userId, 'compose_advanced_open', $settings['compose_advanced_open'] ? 'true' : 'false');
                    $metaSettingsUpdated = true;
                }

                if (isset($settings['compose_hard_wrap'])) {
                    $wrapVal = (int)$settings['compose_hard_wrap'];
                    if (!in_array($wrapVal, [0, 39, 72, 79], true)) {
                        $wrapVal = 72;
                    }
                    $meta->setValue((int)$userId, 'compose_hard_wrap', (string)$wrapVal);
                    $metaSettingsUpdated = true;
                }

                if (isset($settings['media_render_mode'])) {
                    $modeVal = (string)$settings['media_render_mode'];
                    if (!in_array($modeVal, ['click', 'auto'], true)) {
                        $modeVal = 'auto';
                    }
                    $meta->setValue((int)$userId, 'media_render_mode', $modeVal);
                    $metaSettingsUpdated = true;
                }
            }

            unset(
                $settings['shell'],
                $settings['chat_notification_sound'],
                $settings['echomail_notification_sound'],
                $settings['netmail_notification_sound'],
                $settings['file_notification_sound'],
                $settings['compose_advanced_open'],
                $settings['compose_hard_wrap'],
                $settings['media_render_mode']
            );

            $handler = new MessageHandler();
            $result = empty($settings) ? $metaSettingsUpdated : $handler->updateUserSettings($userId, $settings);

            if ($result) {
                echo json_encode([
                    'success' => true,
                    'message_code' => 'ui.settings.saved_successfully'
                ]);
            } else {
                apiError('errors.settings.update_failed', apiLocalizedText('errors.settings.update_failed', 'Failed to update settings'), 400);
            }
        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.settings.update_failed', apiLocalizedText('errors.settings.update_failed', 'Failed to update settings'), 500);
        }
    });

    // Reset echomail onboarding flag so the user is sent through the guide again
    SimpleRouter::post('/user/reset-onboarding', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

        try {
            $meta = new \BinktermPHP\UserMeta();
            $meta->setValue($userId, 'interests_onboarded', null);
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.settings.update_failed', apiLocalizedText('errors.settings.update_failed', 'Failed to reset onboarding'), 500);
        }
    });

    // MCP client help docs (rendered markdown, auth required)
    SimpleRouter::get('/docs/mcp-client-help/claude', function() {
        RouteHelper::requireAuth();
        header('Content-Type: application/json');
        $mdPath = __DIR__ . '/../docs/MCPClientHelp.md';
        if (!file_exists($mdPath)) {
            http_response_code(404);
            echo json_encode(['error' => 'Help file not found']);
            return;
        }
        $markdown = file_get_contents($mdPath);
        $html     = \BinktermPHP\MarkdownRenderer::toHtml($markdown);
        echo json_encode(['success' => true, 'html' => $html]);
    });

    // MCP Server key management (requires MCP_SERVER_URL env + registered license)
    SimpleRouter::get('/user/mcp-key', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        header('Content-Type: application/json');

        if (!\BinktermPHP\Config::env('MCP_SERVER_URL', '')) {
            apiError('errors.mcp.not_enabled', apiLocalizedText('errors.mcp.not_enabled', 'MCP services are not enabled on this system'), 403);
            return;
        }

        if (!\BinktermPHP\License::isValid()) {
            apiError('errors.mcp.license_required', apiLocalizedText('errors.mcp.license_required', 'A registered license is required for the MCP server feature'), 403);
            return;
        }

        $meta = new \BinktermPHP\UserMeta();
        $key  = $meta->getValue($userId, 'mcp_serverkey');

        if ($key === null) {
            echo json_encode(['success' => true, 'has_key' => false]);
        } else {
            // Return only a preview — first 8 chars + asterisks
            $preview = substr($key, 0, 8) . str_repeat('*', 24);
            echo json_encode(['success' => true, 'has_key' => true, 'key_preview' => $preview]);
        }
    });

    SimpleRouter::post('/user/mcp-key/generate', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        header('Content-Type: application/json');

        if (!\BinktermPHP\Config::env('MCP_SERVER_URL', '')) {
            apiError('errors.mcp.not_enabled', apiLocalizedText('errors.mcp.not_enabled', 'MCP services are not enabled on this system'), 403);
            return;
        }

        if (!\BinktermPHP\License::isValid()) {
            apiError('errors.mcp.license_required', apiLocalizedText('errors.mcp.license_required', 'A registered license is required for the MCP server feature'), 403);
            return;
        }

        try {
            $key  = bin2hex(random_bytes(32));
            $meta = new \BinktermPHP\UserMeta();
            $meta->setValue($userId, 'mcp_serverkey', $key);
            // Return the full key only at generation time
            echo json_encode(['success' => true, 'key' => $key]);
        } catch (Exception $e) {
            apiError('errors.mcp.generate_failed', apiLocalizedText('errors.mcp.generate_failed', 'Failed to generate MCP key'), 500);
        }
    });

    SimpleRouter::delete('/user/mcp-key', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        header('Content-Type: application/json');

        if (!\BinktermPHP\Config::env('MCP_SERVER_URL', '')) {
            apiError('errors.mcp.not_enabled', apiLocalizedText('errors.mcp.not_enabled', 'MCP services are not enabled on this system'), 403);
            return;
        }

        if (!\BinktermPHP\License::isValid()) {
            apiError('errors.mcp.license_required', apiLocalizedText('errors.mcp.license_required', 'A registered license is required for the MCP server feature'), 403);
            return;
        }

        try {
            $meta = new \BinktermPHP\UserMeta();
            $meta->setValue($userId, 'mcp_serverkey', null);
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            apiError('errors.mcp.revoke_failed', apiLocalizedText('errors.mcp.revoke_failed', 'Failed to revoke MCP key'), 500);
        }
    });

    // -------------------------------------------------------------------------
    // PacketBBS TOTP enrollment
    // -------------------------------------------------------------------------

    /**
     * GET /api/user/packetbbs-totp/status
     *
     * Response: { "success": true, "enabled": bool, "enrolled": bool }
     * "enrolled" means an authenticator secret exists, possibly for another use.
     */
    SimpleRouter::get('/user/packetbbs-totp/status', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        header('Content-Type: application/json');

        $authenticator = new \BinktermPHP\Security\AccountAuthenticator();
        echo json_encode([
            'success'  => true,
            'enabled'  => $authenticator->isEnabled($userId, \BinktermPHP\Security\AccountAuthenticator::USE_PACKETBBS),
            'enrolled' => $authenticator->getSecret($userId) !== null,
        ]);
    });

    /**
     * POST /api/user/packetbbs-totp/setup
     *
     * Generate a new pending authenticator secret. It replaces the shared secret
     * only once a code from it is confirmed.
     *
     * Request body: { "current_password": "..." }
     */
    SimpleRouter::post('/user/packetbbs-totp/setup', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $input = apiJsonBody();
        if (!apiRequireCurrentPassword($user, $input)) {
            return;
        }
        apiStartAuthenticatorSetup($user, 'PacketBBS');
    });

    /**
     * POST /api/user/packetbbs-totp/verify-enrollment
     *
     * Turn PacketBBS login on with a code from the pending secret, or from the
     * existing one (which additionally needs current_password).
     *
     * Request body: { "code": "123456", "current_password": "..." }
     */
    SimpleRouter::post('/user/packetbbs-totp/verify-enrollment', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        header('Content-Type: application/json');

        $input = apiJsonBody();
        $authenticator = new \BinktermPHP\Security\AccountAuthenticator();
        if (!$authenticator->hasPendingSetup($userId) && !apiRequireCurrentPassword($user, $input)) {
            return;
        }

        $code = trim((string)($input['code'] ?? ''));
        if (!$authenticator->confirm($userId, $code, \BinktermPHP\Security\AccountAuthenticator::USE_PACKETBBS)) {
            apiError('errors.packetbbs_totp.invalid_code', apiLocalizedText('errors.packetbbs_totp.invalid_code', 'Invalid code. Check your authenticator app and try again.', $user), 400);
            return;
        }
        echo json_encode(['success' => true]);
    });

    /**
     * POST /api/user/packetbbs-totp/disable
     *
     * Turn PacketBBS login off. The secret is kept while the terminal uses it.
     *
     * Request body: { "current_password": "..." }
     */
    SimpleRouter::post('/user/packetbbs-totp/disable', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        header('Content-Type: application/json');

        $input = apiJsonBody();
        if (!apiRequireCurrentPassword($user, $input)) {
            return;
        }
        (new \BinktermPHP\Security\AccountAuthenticator())
            ->disable($userId, \BinktermPHP\Security\AccountAuthenticator::USE_PACKETBBS);
        echo json_encode(['success' => true]);
    });

    /**
     * GET /api/user/terminal-signin/status
     */
    SimpleRouter::get('/user/terminal-signin/status', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        header('Content-Type: application/json');

        echo json_encode([
            'success' => true,
            'status'  => (new \BinktermPHP\Security\TerminalSignIn())->getStatus($userId),
        ]);
    });

    /**
     * POST /api/user/terminal-signin/{action}
     *
     * email-start:   { current_password } -> { challenge }
     * email-confirm: { challenge, code }
     * email-disable: { current_password }
     * totp-setup:    { current_password } -> { secret, uri, qr_code }
     * totp-enable:   { current_password, code }
     * totp-disable:  { current_password }
     * block:         { current_password, blocked }
     */
    SimpleRouter::post('/user/terminal-signin/{action}', function($action) {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        header('Content-Type: application/json');

        $input  = apiJsonBody();
        $signIn = new \BinktermPHP\Security\TerminalSignIn();
        $locale = apiTerminalSignInLocale($user);

        $fail = function (string $key, string $fallback) use ($user): void {
            apiError($key, apiLocalizedText($key, $fallback, $user), 400);
        };

        if (!\BinktermPHP\Security\TerminalSignIn::isFeatureEnabled()) {
            $fail('errors.terminal_signin.unavailable', 'Terminal code sign-in is not available');
            return;
        }
        // Confirming an emailed code is the second step of email-start, which
        // already checked the password.
        if ($action !== 'email-confirm' && !apiRequireCurrentPassword($user, $input)) {
            return;
        }

        $code = trim((string)($input['code'] ?? ''));
        switch ($action) {
            case 'email-start':
                $challenge = $signIn->startEmailVerification($userId, Auth::resolveClientIp(), $locale);
                if ($challenge === null) {
                    $fail('errors.terminal_signin.send_failed', 'Could not send a code. Check your email address, or try again later.');
                    return;
                }
                echo json_encode(['success' => true, 'challenge' => $challenge]);
                return;
            case 'email-confirm':
                if (!$signIn->confirmEmail($userId, (string)($input['challenge'] ?? ''), $code, $locale)) {
                    $fail('errors.terminal_signin.invalid_code', 'Invalid or expired code');
                    return;
                }
                break;
            case 'email-disable':
                $signIn->disableEmail($userId, $locale);
                break;
            case 'totp-setup':
                apiStartAuthenticatorSetup($user, 'Terminal');
                return;
            case 'totp-enable':
                if (!$signIn->enableTotp($userId, $code, $locale)) {
                    $fail('errors.terminal_signin.invalid_code', 'Invalid or expired code');
                    return;
                }
                break;
            case 'totp-disable':
                $signIn->disableTotp($userId, $locale);
                break;
            case 'block':
                if (!$signIn->setBlock($userId, !empty($input['blocked']), $locale)) {
                    $fail('errors.terminal_signin.no_method', 'Turn on a code sign-in method first');
                    return;
                }
                break;
            default:
                apiError('errors.terminal_signin.unavailable', apiLocalizedText('errors.terminal_signin.unavailable', 'Terminal code sign-in is not available', $user), 404);
                return;
        }

        echo json_encode(['success' => true, 'status' => $signIn->getStatus($userId)]);
    })->where(['action' => '[a-z-]+']);

    // AI assistant endpoint (echomail + netmail readers)
    SimpleRouter::post('/messages/ai-assist', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        header('Content-Type: application/json');

        $bbsConfig = \BinktermPHP\BbsConfig::getConfig();
        if (empty($bbsConfig['ai_assistant']['enabled'])) {
            apiError(
                'errors.ai_assistant.disabled',
                apiLocalizedText('errors.ai_assistant.disabled', 'AI assistant is not enabled on this system', $user),
                403
            );
            return;
        }

        $aiConfigured = \BinktermPHP\Config::env('OPENAI_API_KEY', '') !== ''
            || \BinktermPHP\Config::env('ANTHROPIC_API_KEY', '') !== ''
            || \BinktermPHP\Config::env('OLLAMA_API_BASE', '') !== '';
        if (!$aiConfigured) {
            apiError(
                'errors.ai_assistant.not_configured',
                apiLocalizedText('errors.ai_assistant.not_configured', 'AI assistant is not configured', $user),
                503
            );
            return;
        }

        $payload     = json_decode(file_get_contents('php://input'), true) ?? [];
        $userPrompt  = trim((string)($payload['prompt'] ?? ''));
        $messageId   = isset($payload['message_id']) ? (int)$payload['message_id'] : null;
        $messageType = in_array($payload['message_type'] ?? '', ['echomail', 'netmail'], true)
            ? (string)$payload['message_type']
            : 'echomail';

        if ($userPrompt === '') {
            http_response_code(400);
            apiError('errors.ai_assistant.prompt_too_long', apiLocalizedText('errors.ai_assistant.prompt_too_long', 'Prompt exceeds the 500 character limit', $user));
            return;
        }

        if (mb_strlen($userPrompt) > 500) {
            http_response_code(400);
            apiError('errors.ai_assistant.prompt_too_long', apiLocalizedText('errors.ai_assistant.prompt_too_long', 'Prompt exceeds the 500 character limit', $user));
            return;
        }

        try {
            $result = \BinktermPHP\AI\MessageAiAssistant::execute(
                $userPrompt,
                $messageId,
                $messageType,
                $userId
            );
            echo json_encode(['success' => true] + $result);
        } catch (\BinktermPHP\AI\InsufficientCreditsException $e) {
            http_response_code(402);
            apiError(
                'errors.ai_assistant.insufficient_credits',
                apiLocalizedText('errors.ai_assistant.insufficient_credits', 'Insufficient credits for AI assistant', $user),
                402
            );
        } catch (\Throwable $e) {
            getServerLogger()->error('AI assistant error: ' . $e->getMessage());
            http_response_code(500);
            apiError(
                'errors.ai_assistant.failed',
                apiLocalizedText('errors.ai_assistant.failed', 'AI request failed. Please try again.', $user),
                500
            );
        }
    });

    // Terminal settings API endpoints
    SimpleRouter::get('/user/terminal-settings', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;

        $meta = new \BinktermPHP\UserMeta();
        $settings = [
            'terminal_charset'    => $meta->getValue((int)$userId, 'terminal_charset'),
            'terminal_ansi_color' => $meta->getValue((int)$userId, 'terminal_ansi_color'),
            'term_shell_mode'     => $meta->getValue((int)$userId, 'term_shell_mode'),
        ];
        echo json_encode(['success' => true, 'settings' => $settings]);
    });

    SimpleRouter::post('/user/terminal-settings', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $body     = json_decode(file_get_contents('php://input'), true) ?? [];
        $settings = $body['settings'] ?? $body; // accept both wrapped and flat
        $allowedShellModes = array_merge(['auto'], \BinktermPHP\BbsConfig::getAllowedTerminalShells());
        $allowed  = ['terminal_charset' => ['utf8','cp437','ascii'], 'terminal_ansi_color' => ['yes','no'], 'term_shell_mode' => $allowedShellModes];
        $meta     = new \BinktermPHP\UserMeta();
        foreach ($allowed as $key => $validValues) {
            if (isset($settings[$key])) {
                if (!in_array($settings[$key], $validValues, true)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => "Invalid value for $key"]);
                    return;
                }
                $meta->setValue((int)$userId, $key, $settings[$key]);
            }
        }
        echo json_encode(['success' => true]);
    });

    // Terminal mail state API endpoints
    SimpleRouter::get('/user/terminal-mail-state', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $meta = new \BinktermPHP\UserMeta();

        $settings = [
            'terminal_netmail_page' => $meta->getValue((int)$userId, 'terminal_netmail_page'),
            'terminal_netmail_selected_message_id' => $meta->getValue((int)$userId, 'terminal_netmail_selected_message_id'),
            'terminal_netmail_folder' => $meta->getValue((int)$userId, 'terminal_netmail_folder'),
            'terminal_netmail_sort' => $meta->getValue((int)$userId, 'terminal_netmail_sort'),
            'terminal_echomail_areas_page' => $meta->getValue((int)$userId, 'terminal_echomail_areas_page'),
            'terminal_echomail_positions' => $meta->getValue((int)$userId, 'terminal_echomail_positions'),
            'terminal_echomail_sort' => $meta->getValue((int)$userId, 'terminal_echomail_sort'),
            'terminal_chat_target' => $meta->getValue((int)$userId, 'terminal_chat_target'),
        ];

        echo json_encode(['success' => true, 'settings' => $settings]);
    });

    SimpleRouter::post('/user/terminal-mail-state', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        $settings = $body['settings'] ?? $body; // accept both wrapped and flat
        $meta = new \BinktermPHP\UserMeta();

        $intKeys = [
            'terminal_netmail_page',
            'terminal_netmail_selected_message_id',
            'terminal_echomail_areas_page',
        ];

        foreach ($intKeys as $key) {
            if (!array_key_exists($key, $settings)) {
                continue;
            }

            $value = $settings[$key];
            if ($value === null || $value === '') {
                $meta->setValue((int)$userId, $key, null);
                continue;
            }

            if (!is_numeric($value) || (int)$value < 1) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => "Invalid value for $key"]);
                return;
            }

            $meta->setValue((int)$userId, $key, (string)((int)$value));
        }

        if (array_key_exists('terminal_echomail_positions', $settings)) {
            $positions = $settings['terminal_echomail_positions'];
            if (is_string($positions)) {
                $decoded = json_decode($positions, true);
                if (!is_array($decoded)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'Invalid value for terminal_echomail_positions']);
                    return;
                }
                $positions = $decoded;
            }

            if (!is_array($positions)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid value for terminal_echomail_positions']);
                return;
            }

            $clean = [];
            foreach ($positions as $area => $entry) {
                if (!is_string($area) || trim($area) === '' || strlen($area) > 128 || !is_array($entry)) {
                    continue;
                }
                $page = (int)($entry['page'] ?? 1);
                if ($page < 1) {
                    $page = 1;
                }
                $selected = $entry['selected_message_id'] ?? null;
                if ($selected !== null) {
                    if (!is_numeric($selected) || (int)$selected < 1) {
                        $selected = null;
                    } else {
                        $selected = (int)$selected;
                    }
                }
                $clean[$area] = [
                    'page' => $page,
                    'selected_message_id' => $selected,
                ];
            }

            $encoded = json_encode($clean);
            if ($encoded === false || strlen($encoded) > 64000) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid value for terminal_echomail_positions']);
                return;
            }
            $meta->setValue((int)$userId, 'terminal_echomail_positions', $encoded);
        }

        if (array_key_exists('terminal_echomail_sort', $settings)) {
            $sort = $settings['terminal_echomail_sort'];
            if ($sort === null || $sort === '') {
                $meta->setValue((int)$userId, 'terminal_echomail_sort', null);
            } elseif (in_array($sort, ['date_desc', 'date_asc', 'subject', 'author'], true)) {
                $meta->setValue((int)$userId, 'terminal_echomail_sort', $sort);
            } else {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid value for terminal_echomail_sort']);
                return;
            }
        }

        if (array_key_exists('terminal_netmail_folder', $settings)) {
            $folder = $settings['terminal_netmail_folder'];
            if ($folder === null || $folder === '') {
                $meta->setValue((int)$userId, 'terminal_netmail_folder', null);
            } elseif (in_array($folder, ['inbox', 'sent'], true)) {
                $meta->setValue((int)$userId, 'terminal_netmail_folder', $folder);
            } else {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid value for terminal_netmail_folder']);
                return;
            }
        }

        if (array_key_exists('terminal_netmail_sort', $settings)) {
            $sort = $settings['terminal_netmail_sort'];
            if ($sort === null || $sort === '') {
                $meta->setValue((int)$userId, 'terminal_netmail_sort', null);
            } elseif (in_array($sort, ['date_desc', 'date_asc', 'subject', 'author'], true)) {
                $meta->setValue((int)$userId, 'terminal_netmail_sort', $sort);
            } else {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid value for terminal_netmail_sort']);
                return;
            }
        }

        if (array_key_exists('terminal_chat_target', $settings)) {
            $target = $settings['terminal_chat_target'];
            if ($target === null || $target === '') {
                $meta->setValue((int)$userId, 'terminal_chat_target', null);
            } elseif (is_string($target)) {
                $decoded = json_decode($target, true);
                if (!is_array($decoded)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'Invalid value for terminal_chat_target']);
                    return;
                }
                $target = $decoded;
            }

            if ($target !== null && $target !== '') {
                if (!is_array($target)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'Invalid value for terminal_chat_target']);
                    return;
                }

                $type = (string)($target['type'] ?? '');
                $id = (int)($target['id'] ?? 0);
                $label = trim((string)($target['label'] ?? ''));
                if (($type !== 'room' && $type !== 'dm') || $id < 1 || $label === '' || strlen($label) > 255) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'Invalid value for terminal_chat_target']);
                    return;
                }

                $encoded = json_encode([
                    'type' => $type,
                    'id' => $id,
                    'label' => $label,
                ]);
                if ($encoded === false) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'Invalid value for terminal_chat_target']);
                    return;
                }

                $meta->setValue((int)$userId, 'terminal_chat_target', $encoded);
            }
        }

        echo json_encode(['success' => true]);
    });

    // Web mail state API endpoints (web-specific page positions, separate from telnet)
    SimpleRouter::get('/user/web-mail-state', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $meta = new \BinktermPHP\UserMeta();

        $settings = [
            'web_netmail_page'        => $meta->getValue((int)$userId, 'web_netmail_page'),
            'web_echomail_positions'  => $meta->getValue((int)$userId, 'web_echomail_positions'),
        ];

        echo json_encode(['success' => true, 'settings' => $settings]);
    });

    SimpleRouter::post('/user/web-mail-state', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;
        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        $settings = $body['settings'] ?? $body;
        $meta = new \BinktermPHP\UserMeta();

        // web_netmail_page — positive integer
        if (array_key_exists('web_netmail_page', $settings)) {
            $value = $settings['web_netmail_page'];
            if ($value === null || $value === '') {
                $meta->setValue((int)$userId, 'web_netmail_page', null);
            } elseif (!is_numeric($value) || (int)$value < 1) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid value for web_netmail_page']);
                return;
            } else {
                $meta->setValue((int)$userId, 'web_netmail_page', (string)((int)$value));
            }
        }

        // web_echomail_positions — JSON object mapping area tag to {page: N}
        if (array_key_exists('web_echomail_positions', $settings)) {
            $positions = $settings['web_echomail_positions'];
            if (is_string($positions)) {
                $decoded = json_decode($positions, true);
                if (!is_array($decoded)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'Invalid value for web_echomail_positions']);
                    return;
                }
                $positions = $decoded;
            }

            if (!is_array($positions)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid value for web_echomail_positions']);
                return;
            }

            $clean = [];
            foreach ($positions as $area => $page) {
                if (!is_string($area) || trim($area) === '' || strlen($area) > 128) {
                    continue;
                }
                $pageInt = (int)$page;
                if ($pageInt < 1) {
                    $pageInt = 1;
                }
                $clean[$area] = $pageInt;
            }

            $encoded = json_encode($clean);
            if ($encoded === false || strlen($encoded) > 64000) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid value for web_echomail_positions']);
                return;
            }
            $meta->setValue((int)$userId, 'web_echomail_positions', $encoded);
        }

        echo json_encode(['success' => true]);
    });

    // Admin API endpoints for user management
    SimpleRouter::get('/admin/pending-users', function() {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        header('Content-Type: application/json');

        try {
            $handler = new MessageHandler();
            $users = $handler->getPendingUsers();
            echo json_encode(['success' => true, 'users' => $users]);
        } catch (Exception $e) {
            http_response_code(500);
            apiError('', apiLocalizedText('', ''));
        }
    });

    SimpleRouter::get('/admin/pending-users/history', function() {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('errors.auth.forbidden', apiLocalizedText('errors.auth.forbidden', 'Forbidden'), 403);
            return;
        }

        header('Content-Type: application/json');

        $search = trim((string)($_GET['search'] ?? ''));
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;

        try {
            $handler = new MessageHandler();
            $users = $handler->getApprovedRegistrationHistory($search, $limit);
            echo json_encode(['success' => true, 'users' => $users]);
        } catch (Exception $e) {
            http_response_code(500);
            apiError(
                'errors.admin.users.registration_history_load_failed',
                apiLocalizedText('errors.admin.users.registration_history_load_failed', 'Failed to load registration history'),
                500
            );
        }
    });

    SimpleRouter::get('/admin/pending-users/{id}', function($id) {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        header('Content-Type: application/json');

        try {
            $db = Database::getInstance()->getPdo();
            $stmt = $db->prepare("
                SELECT p.*, u.username as referrer_username, u.real_name as referrer_real_name,
                       reviewer.username as reviewed_by_username,
                       cu.username as created_user_username, cu.real_name as created_user_real_name
                FROM pending_users p
                LEFT JOIN users u ON p.referrer_id = u.id
                LEFT JOIN users reviewer ON p.reviewed_by = reviewer.id
                LEFT JOIN users cu ON p.created_user_id = cu.id
                WHERE p.id = ?
            ");
            $stmt->execute([$id]);
            $pendingUser = $stmt->fetch();

            if (!$pendingUser) {
                http_response_code(404);
                apiError('', apiLocalizedText('', ''));
                return;
            }

            echo json_encode(['success' => true, 'user' => $pendingUser]);
        } catch (Exception $e) {
            http_response_code(500);
            apiError('', apiLocalizedText('', ''));
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::post('/admin/pending-users/{id}/approve', function($id) {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        header('Content-Type: application/json');

        $notes = $_POST['notes'] ?? '';

        try {
            $handler = new MessageHandler();
            $newUserId = $handler->approveUserRegistration($id, $user['user_id'], $notes);
            echo json_encode([
                'success' => true,
                'new_user_id' => $newUserId,
                'message_code' => 'ui.admin_users.user_approved_success'
            ]);
        } catch (Exception $e) {
            http_response_code(400);
            apiError('', apiLocalizedText('', ''));
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::post('/admin/pending-users/{id}/reject', function($id) {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        header('Content-Type: application/json');

        $notes = $_POST['notes'] ?? '';

        try {
            $handler = new MessageHandler();
            $handler->rejectUserRegistration($id, $user['user_id'], $notes);
            echo json_encode([
                'success' => true,
                'message_code' => 'ui.admin_users.user_rejected_success'
            ]);
        } catch (Exception $e) {
            http_response_code(400);
            apiError('', apiLocalizedText('', ''));
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::get('/admin/users', function() {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        header('Content-Type: application/json');

        try {
            // Get pagination parameters
            $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
            $limit = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : 25;
            $search = isset($_GET['search']) ? $_GET['search'] : '';

            $adminController = new AdminController();
            $result = $adminController->getAllUsers($page, $limit, $search);
            echo json_encode(['success' => true, 'users' => $result['users'], 'pagination' => $result['pagination']]);
        } catch (Exception $e) {
            http_response_code(500);
            apiError('', apiLocalizedText('', ''));
        }
    });

    // Get single user for editing
    SimpleRouter::get('/admin/users/{id}', function($id) {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        header('Content-Type: application/json');

        try {
            $db = Database::getInstance()->getPdo();
            $stmt = $db->prepare("SELECT id, username, real_name, email, credit_balance, is_active, is_admin, manage_hub_point, is_system, echomail_moderation_forced, can_post_netecho_unmoderated, created_at, last_login FROM users WHERE id = ?");
            $stmt->execute([$id]);
            $userData = $stmt->fetch();

            if (!$userData) {
                http_response_code(404);
                apiError('', apiLocalizedText('', ''));
                return;
            }

            echo json_encode(['success' => true, 'user' => $userData]);
        } catch (Exception $e) {
            http_response_code(500);
            apiError('', apiLocalizedText('', ''));
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::post('/admin/users/{id}/credits', function($id) {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        header('Content-Type: application/json');

        try {
            $db = Database::getInstance()->getPdo();
            $stmt = $db->prepare("SELECT id FROM users WHERE id = ?");
            $stmt->execute([$id]);
            if (!$stmt->fetch()) {
                http_response_code(404);
                apiError('errors.admin.users.not_found', apiLocalizedText('errors.admin.users.not_found', 'User not found', $user));
                return;
            }

            if (!UserCredit::isEnabled()) {
                http_response_code(400);
                apiError('errors.admin.users.credits_disabled', apiLocalizedText('errors.admin.users.credits_disabled', 'The credits system is disabled', $user));
                return;
            }

            $amount = isset($_POST['amount']) ? (int)$_POST['amount'] : 0;
            $note = trim((string)($_POST['note'] ?? ''));

            if ($amount <= 0) {
                http_response_code(400);
                apiError('errors.admin.users.invalid_credit_amount', apiLocalizedText('errors.admin.users.invalid_credit_amount', 'Credit amount must be a positive integer', $user));
                return;
            }

            if ($note === '') {
                http_response_code(400);
                apiError('errors.admin.users.credit_note_required', apiLocalizedText('errors.admin.users.credit_note_required', 'A note is required for manual credit grants', $user));
                return;
            }

            $adminUserId = (int)($user['user_id'] ?? $user['id'] ?? 0);
            $granted = UserCredit::credit(
                (int)$id,
                $amount,
                'Admin credit grant: ' . $note,
                $adminUserId,
                UserCredit::TYPE_ADMIN_ADJUSTMENT
            );

            if (!$granted) {
                http_response_code(500);
                apiError('errors.admin.users.credit_grant_failed', apiLocalizedText('errors.admin.users.credit_grant_failed', 'Failed to grant credits', $user));
                return;
            }

            echo json_encode([
                'success' => true,
                'balance' => UserCredit::getBalance((int)$id),
                'message_code' => 'ui.admin.users.credit_grant_success'
            ]);
        } catch (Exception $e) {
            http_response_code(500);
            apiError('errors.admin.users.credit_grant_failed', apiLocalizedText('errors.admin.users.credit_grant_failed', 'Failed to grant credits', $user));
        }
    })->where(['id' => '[0-9]+']);

    // Update user
    SimpleRouter::post('/admin/users/{id}', function($id) {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        header('Content-Type: application/json');

        try {
            $db = Database::getInstance()->getPdo();

            // Get the user to update
            $checkStmt = $db->prepare("SELECT id, real_name FROM users WHERE id = ?");
            $checkStmt->execute([$id]);
            $existingUser = $checkStmt->fetch(\PDO::FETCH_ASSOC);
            if (!$existingUser) {
                http_response_code(404);
                apiError('', apiLocalizedText('', ''));
                return;
            }

            $realName = $_POST['real_name'] ?? '';
            $email = $_POST['email'] ?? '';
            $isActive = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1;
            $isAdmin = isset($_POST['is_admin']) ? (int)$_POST['is_admin'] : 0;
            $manageHubPoint = isset($_POST['manage_hub_point']) ? (int)$_POST['manage_hub_point'] : 0;
            $isSystem = isset($_POST['is_system']) ? (int)$_POST['is_system'] : 0;
            $echomailModerationForced = isset($_POST['echomail_moderation_forced']) ? (int)$_POST['echomail_moderation_forced'] : 0;
            $canPostNetechoUnmoderated = isset($_POST['can_post_netecho_unmoderated']) ? (int)$_POST['can_post_netecho_unmoderated'] : 0;
            $password = $_POST['password'] ?? '';

            if (empty($realName)) {
                http_response_code(400);
                apiError('', apiLocalizedText('', ''));
                return;
            }

            // Reject reserved names, but only when the real name is actually being changed
            // so existing accounts with reserved names (e.g. sysop) remain editable.
            if (strcasecmp(trim($realName), trim((string)$existingUser['real_name'])) !== 0
                && \BinktermPHP\UserRestrictions::isRestrictedRealName($realName)) {
                http_response_code(400);
                apiError('errors.register.restricted_name', apiLocalizedText('errors.register.restricted_name', 'This username or real name is not allowed'), 400);
                return;
            }

            // Build update query
            $updateFields = [
                'real_name = ?',
                'email = ?',
                'is_active = ?',
                'is_admin = ?',
                'manage_hub_point = ?',
                'is_system = ?',
                'echomail_moderation_forced = ?',
                'can_post_netecho_unmoderated = ?'
            ];
            $updateParams = [$realName, $email ?: null, $isActive, $isAdmin, $manageHubPoint, $isSystem, $echomailModerationForced ? 'true' : 'false', $canPostNetechoUnmoderated ? 'true' : 'false'];

            // Add password if provided
            if ($password) {
                if (strlen($password) < 8) {
                    http_response_code(400);
                    apiError('', apiLocalizedText('', ''));
                    return;
                }
                $updateFields[] = 'password_hash = ?';
                $updateParams[] = password_hash($password, PASSWORD_DEFAULT);
            }

            $updateParams[] = $id; // WHERE clause parameter

            $updateStmt = $db->prepare("
                UPDATE users 
                SET " . implode(', ', $updateFields) . "
                WHERE id = ?
            ");

            $updateStmt->execute($updateParams);

            (new \BinktermPHP\Security\TerminalSignIn())->handleEmailChanged(
                (int)$id, (string)($existingUser['email'] ?? ''), (string)$email,
                apiTerminalSignInLocale(['user_id' => (int)$id])
            );

            echo json_encode([
                'success' => true,
                'message_code' => 'ui.admin_users.user_updated_success'
            ]);

        } catch (Exception $e) {
            http_response_code(500);
            apiError('', apiLocalizedText('', ''));
        }
    })->where(['id' => '[0-9]+']);

    // Toggle user status
    SimpleRouter::post('/admin/users/{id}/toggle-status', function($id) {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        header('Content-Type: application/json');

        try {
            $db = Database::getInstance()->getPdo();

            $isActive = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1;

            $updateStmt = $db->prepare("UPDATE users SET is_active = ? WHERE id = ?");
            $updateStmt->execute([$isActive, $id]);

            if ($updateStmt->rowCount() === 0) {
                http_response_code(404);
                apiError('', apiLocalizedText('', ''));
                return;
            }

            echo json_encode([
                'success' => true,
                'message_code' => 'ui.admin_users.user_toggled_success',
                'message_params' => [
                    'action' => $isActive ? 'enable' : 'disable'
                ]
            ]);

        } catch (Exception $e) {
            http_response_code(500);
            apiError('', apiLocalizedText('', ''));
        }
    })->where(['id' => '[0-9]+']);

    // Create new user
    SimpleRouter::post('/admin/users/create', function() {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        header('Content-Type: application/json');

        try {
            $username = $_POST['username'] ?? '';
            $realName = $_POST['real_name'] ?? '';
            $email = $_POST['email'] ?? '';
            $password = $_POST['password'] ?? '';
            $isActive = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1;
            $isAdmin = isset($_POST['is_admin']) ? (int)$_POST['is_admin'] : 0;
            $isSystem = isset($_POST['is_system']) ? (int)$_POST['is_system'] : 0;

            // Validate required fields
            if (empty($username) || empty($realName) || empty($password)) {
                http_response_code(400);
                apiError('', apiLocalizedText('', ''));
                return;
            }

            // Normalize and validate username format
            $username = \BinktermPHP\Config::normalizeUsername($username);
            $usernameFormatKey = \BinktermPHP\Config::allowSpacesInUsernames()
                ? 'errors.register.invalid_username_format_spaces'
                : 'errors.register.invalid_username_format';
            if (!preg_match(\BinktermPHP\Config::getUsernameRegex(), $username)) {
                http_response_code(400);
                apiError($usernameFormatKey, apiLocalizedText($usernameFormatKey, 'Invalid username format'));
                return;
            }

            if (\BinktermPHP\UserRestrictions::isRestrictedUsername($username)
                || \BinktermPHP\UserRestrictions::isRestrictedRealName($realName)) {
                http_response_code(400);
                apiError('', apiLocalizedText('', ''));
                return;
            }

            // Validate password length
            if (strlen($password) < 8) {
                http_response_code(400);
                apiError('', apiLocalizedText('', ''));
                return;
            }

            $db = Database::getInstance()->getPdo();

            // Check if username already exists
            $checkStmt = $db->prepare("SELECT 1 FROM users WHERE username = ?");
            $checkStmt->execute([$username]);

            if ($checkStmt->fetch()) {
                http_response_code(409);
                apiError('', apiLocalizedText('', ''));
                return;
            }

            // Hash password
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);

            // Create user
            $insertStmt = $db->prepare("
                INSERT INTO users (username, password_hash, real_name, email, is_active, is_admin, is_system, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ");

            $insertStmt->execute([
                $username,
                $passwordHash,
                $realName,
                $email ?: null,
                $isActive,
                $isAdmin,
                $isSystem
            ]);

            $newUserId = $db->lastInsertId();

            // Create default user settings
            $settingsStmt = $db->prepare("
                INSERT INTO user_settings (user_id, messages_per_page) 
                VALUES (?, 25)
            ");
            $settingsStmt->execute([$newUserId]);

            echo json_encode([
                'success' => true,
                'user_id' => $newUserId,
                'message_code' => 'ui.admin_users.user_created_success'
            ]);

        } catch (Exception $e) {
            http_response_code(500);
            apiError('', apiLocalizedText('', ''));
        }
    });

    // Cleanup old registrations
    SimpleRouter::post('/admin/users/cleanup', function() {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        header('Content-Type: application/json');

        try {
            $handler = new MessageHandler();
            $result = $handler->performFullCleanup();
            echo json_encode([
                'success' => true,
                'result' => $result,
                'message_code' => 'ui.admin_users.cleanup_success',
                'message_params' => [
                    'rejected' => $result['old_rejected_removed'] ?? 0,
                    'total' => $result['total_cleaned'] ?? 0
                ]
            ]);
        } catch (Exception $e) {
            http_response_code(500);
            apiError('', apiLocalizedText('', ''));
        }
    });

    // Send account reminder to user
    SimpleRouter::post('/admin/users/{userId}/send-reminder', function($userId) {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        header('Content-Type: application/json');

        try {
            // Get user info to get username
            $adminController = new AdminController();
            $targetUser = $adminController->getUser($userId);

            if (!$targetUser) {
                http_response_code(404);
                apiError('', apiLocalizedText('', ''));
                return;
            }

            $handler = new MessageHandler();

            // Check if user can receive reminder
            if (!$handler->canSendReminder($targetUser['username'])) {
                http_response_code(400);
                apiError('', apiLocalizedText('', ''));
                return;
            }

            // Send reminder
            $result = $handler->sendAccountReminder($targetUser['username']);

            if ($result['success']) {
                echo json_encode([
                    'success' => true,
                    'message_code' => 'ui.api.reminder.sent',
                    'email_sent' => $result['email_sent'] ?? false
                ]);
            } else {
                http_response_code(400);
                apiError('', apiLocalizedText('', ''));
            }

        } catch (Exception $e) {
            getServerLogger()->error("Admin reminder error: " . $e->getMessage());
            http_response_code(500);
            apiError('', apiLocalizedText('', ''));
        }
    });

    // Get users who need reminders
    SimpleRouter::get('/admin/users/need-reminders', function() {
        $user = RouteHelper::requireAuth();

        if (!$user['is_admin']) {
            http_response_code(403);
            apiError('', apiLocalizedText('', ''));
            return;
        }

        header('Content-Type: application/json');

        try {
            $adminController = new AdminController();
            $usersNeedingReminder = $adminController->getUsersNeedingReminder();

            echo json_encode(['success' => true, 'users' => $usersNeedingReminder]);
        } catch (Exception $e) {
            http_response_code(500);
            apiError('', apiLocalizedText('', ''));
        }
    });

    // Debug endpoint to test auth
    SimpleRouter::get('/admin/debug', function() {
        header('Content-Type: application/json');

        try {
            $auth = new Auth();
            $user = $auth->getCurrentUser();

            $response = [
                'user' => $user,
                'is_admin' => $user ? (bool)$user['is_admin'] : false,
                'cookie_present' => isset($_COOKIE['binktermphp_session']),
                'cookie_value' => $_COOKIE['binktermphp_session'] ?? null
            ];

            echo json_encode($response);
        } catch (Exception $e) {
            apiError('', apiLocalizedText('', ''));
        }
    });

    // Address Book API routes
    SimpleRouter::group(['prefix' => '/address-book'], function() {

        // Legacy autocomplete/search endpoint used by older compose JS bundles.
        SimpleRouter::get('/search/{query}', function($query) {
            $auth = new Auth();
            $user = $auth->requireAuth();

            header('Content-Type: application/json');

            try {
                $userId = $user['user_id'] ?? $user['id'] ?? null;
                $addressBook = new AddressBookController();
                $entries = $addressBook->searchEntries($userId, (string)$query);

                echo json_encode(['success' => true, 'entries' => $entries]);
            } catch (Exception $e) {
                apiError(
                    'errors.address_book.list_failed',
                    apiLocalizedText('errors.address_book.list_failed', 'Failed to load address book entries', $user, [], 'errors')
                );
                return;
            }
        })->where(['query' => '.+']);

        // Get user's address book entries
        SimpleRouter::get('/', function() {
            $auth = new Auth();
            $user = $auth->requireAuth();

            header('Content-Type: application/json');

            try {
                $search = $_GET['search'] ?? '';
                $userId = $user['user_id'] ?? $user['id'] ?? null;
                $addressBook = new AddressBookController();
                $entries = $addressBook->getUserEntries($userId, $search);

                echo json_encode(['success' => true, 'entries' => $entries]);
            } catch (Exception $e) {
                apiError(
                    'errors.address_book.list_failed',
                    apiLocalizedText('errors.address_book.list_failed', 'Failed to load address book entries', $user, [], 'errors')
                );
                return;
            }
        });

        // Get specific address book entry
        SimpleRouter::get('/{id}', function($id) {
            $auth = new Auth();
            $user = $auth->requireAuth();

            header('Content-Type: application/json');

            try {
                $userId = $user['user_id'] ?? $user['id'] ?? null;
                $addressBook = new AddressBookController();
                $entry = $addressBook->getEntry($id, $userId);

                if ($entry) {
                    echo json_encode(['success' => true, 'entry' => $entry]);
                } else {
                    apiError(
                        'errors.address_book.not_found',
                        apiLocalizedText('errors.address_book.not_found', 'Entry not found', $user, [], 'errors'),
                        404
                    );
                    return;
                }
            } catch (Exception $e) {
                apiError(
                    'errors.address_book.get_failed',
                    apiLocalizedText('errors.address_book.get_failed', 'Failed to load address book entry', $user, [], 'errors')
                );
                return;
            }
        })->where(['id' => '[0-9]+']);

        // Create new address book entry
        SimpleRouter::post('/', function() {
            $auth = new Auth();
            $user = $auth->requireAuth();

            header('Content-Type: application/json');

            try {
                $data = json_decode(file_get_contents('php://input'), true);

                // Debug logging
                //error_log("[ADDRESS_BOOK] Creating entry for user: " . print_r($user, true));
                //error_log("[ADDRESS_BOOK] Entry data: " . print_r($data, true));

                $userId = $user['user_id'] ?? $user['id'] ?? null;
                if (!$user || !$userId) {
                    apiError(
                        'errors.address_book.user_not_found',
                        apiLocalizedText('errors.address_book.user_not_found', 'User ID not found in authentication data', $user, [], 'errors'),
                        400
                    );
                    return;
                }

                $addressBook = new AddressBookController();
                $entryId = $addressBook->createEntry($userId, $data);

                echo json_encode([
                    'success' => true,
                    'entry_id' => $entryId,
                    'message_code' => 'ui.compose.address_book.entry_added'
                ]);
            } catch (\BinktermPHP\AddressBookException $e) {
                $errorCode = $e->getErrorCode();
                apiError(
                    $errorCode,
                    apiLocalizedText($errorCode, $e->getMessage(), $user, [], 'errors'),
                    $e->getHttpStatus()
                );
                return;
            } catch (Exception $e) {
                apiError(
                    'errors.address_book.create_failed',
                    apiLocalizedText('errors.address_book.create_failed', 'Failed to create address book entry', $user, [], 'errors'),
                    400
                );
                return;
            }
        });

        // Update address book entry
        SimpleRouter::put('/{id}', function($id) {
            $auth = new Auth();
            $user = $auth->requireAuth();

            header('Content-Type: application/json');

            try {
                $data = json_decode(file_get_contents('php://input'), true);
                $userId = $user['user_id'] ?? $user['id'] ?? null;
                $addressBook = new AddressBookController();
                $success = $addressBook->updateEntry($id, $userId, $data);

                if ($success) {
                    echo json_encode([
                        'success' => true,
                        'message_code' => 'ui.address_book.entry_updated'
                    ]);
                } else {
                    apiError(
                        'errors.address_book.update_failed',
                        apiLocalizedText('errors.address_book.update_failed', 'Failed to update address book entry', $user, [], 'errors'),
                        400
                    );
                    return;
                }
            } catch (\BinktermPHP\AddressBookException $e) {
                $errorCode = $e->getErrorCode();
                apiError(
                    $errorCode,
                    apiLocalizedText($errorCode, $e->getMessage(), $user, [], 'errors'),
                    $e->getHttpStatus()
                );
                return;
            } catch (Exception $e) {
                apiError(
                    'errors.address_book.update_failed',
                    apiLocalizedText('errors.address_book.update_failed', 'Failed to update address book entry', $user, [], 'errors'),
                    400
                );
                return;
            }
        })->where(['id' => '[0-9]+']);

        // Delete address book entry
        SimpleRouter::delete('/{id}', function($id) {
            $auth = new Auth();
            $user = $auth->requireAuth();

            header('Content-Type: application/json');

            try {
                $userId = $user['user_id'] ?? $user['id'] ?? null;
                $addressBook = new AddressBookController();
                $success = $addressBook->deleteEntry($id, $userId);

                if ($success) {
                    echo json_encode([
                        'success' => true,
                        'message_code' => 'ui.address_book.entry_deleted'
                    ]);
                } else {
                    apiError(
                        'errors.address_book.not_found',
                        apiLocalizedText('errors.address_book.not_found', 'Entry not found', $user, [], 'errors'),
                        404
                    );
                    return;
                }
            } catch (Exception $e) {
                apiError(
                    'errors.address_book.delete_failed',
                    apiLocalizedText('errors.address_book.delete_failed', 'Failed to delete address book entry', $user, [], 'errors')
                );
                return;
            }
        })->where(['id' => '[0-9]+']);

        // Search address book for autocomplete
        SimpleRouter::get('/search/{query}', function($query) {
            $auth = new Auth();
            $user = $auth->requireAuth();

            header('Content-Type: application/json');

            try {
                $limit = isset($_GET['limit']) ? min(20, (int)$_GET['limit']) : 10;
                $userId = $user['user_id'] ?? $user['id'] ?? null;
                $addressBook = new AddressBookController();
                $entries = $addressBook->searchEntries($userId, urldecode($query), $limit);

                echo json_encode(['success' => true, 'entries' => $entries]);
            } catch (Exception $e) {
                apiError(
                    'errors.address_book.search_failed',
                    apiLocalizedText('errors.address_book.search_failed', 'Failed to search address book entries', $user, [], 'errors')
                );
                return;
            }
        });

        // Get address book statistics
        SimpleRouter::get('/stats', function() {
            $auth = new Auth();
            $user = $auth->requireAuth();

            header('Content-Type: application/json');

            try {
                $userId = $user['user_id'] ?? $user['id'] ?? null;
                $addressBook = new AddressBookController();
                $stats = $addressBook->getUserStats($userId);

                echo json_encode(['success' => true, 'stats' => $stats]);
            } catch (Exception $e) {
                apiError(
                    'errors.address_book.stats_failed',
                    apiLocalizedText('errors.address_book.stats_failed', 'Failed to load address book statistics', $user, [], 'errors')
                );
                return;
            }
        });

        /**
         * POST /api/address-book/import-from-keyserver
         * Import a local PGP key into the address book.
         * If the user already has an entry matching the key owner's username with no PGP key set,
         * the PGP key is linked automatically. Otherwise, returns the key data so the caller
         * can present a creation form.
         *
         * Body: { fingerprint: string }
         * Response (auto-updated): { success: true, action: "updated", entry_id: int, entry_name: string }
         * Response (needs create): { success: true, action: "needs_create", key_data: { ... } }
         */
        SimpleRouter::post('/import-from-keyserver', function() {
            $auth = new Auth();
            $user = $auth->requireAuth();

            header('Content-Type: application/json');

            if (!\BinktermPHP\BbsConfig::isFeatureEnabled('pgp')) {
                apiError('errors.pgp.disabled', apiLocalizedText('errors.pgp.disabled', 'PGP is disabled on this system.', $user, [], 'errors'), 404);
                return;
            }

            try {
                $data = json_decode(file_get_contents('php://input'), true);
                $fingerprint = strtoupper(trim((string)($data['fingerprint'] ?? '')));
                $sourceAddress = trim((string)($data['source_address'] ?? ''));
                // Username supplied by the caller from the keyserver result row; used as a
                // fallback when the key fetch (especially remote op=get) returns username=null.
                $suppliedUsername = trim((string)($data['username'] ?? ''));

                if ($fingerprint === '') {
                    apiError(
                        'errors.pgp.key_not_found',
                        apiLocalizedText('errors.pgp.key_not_found', 'PGP key not found.', $user, [], 'errors'),
                        400
                    );
                    return;
                }

                // Try local key store first; fall back to remote fetch when source_address is provided.
                $keyService = new PgpKeyService();
                $key = $keyService->findPublicKey($fingerprint);

                if (!$key && $sourceAddress !== '') {
                    $lookupService = new \BinktermPHP\PgpLookupService();
                    $key = $lookupService->findPublicKeyForDestination($fingerprint, $sourceAddress);
                }

                if (!$key) {
                    apiError(
                        'errors.pgp.key_not_found',
                        apiLocalizedText('errors.pgp.key_not_found', 'PGP key not found.', $user, [], 'errors'),
                        404
                    );
                    return;
                }

                $userId = $user['user_id'] ?? $user['id'] ?? null;
                $db = Database::getInstance()->getPdo();

                // Remote op=get responses return username=null; fall back to the value
                // the caller sent from the keyserver index result.
                $keyUsername = trim((string)($key['username'] ?? ''));
                if ($keyUsername === '') {
                    $keyUsername = $suppliedUsername;
                }

                // Check for an existing address book entry matching the key owner's username.
                $matchEntry = null;
                if ($keyUsername !== '') {
                    $stmt = $db->prepare("
                        SELECT ab.id, ab.name, ab.messaging_user_id, ab.node_address, ab.pgp_contact_key_id
                        FROM address_book ab
                        WHERE ab.user_id = ? AND LOWER(ab.messaging_user_id) = LOWER(?)
                        LIMIT 1
                    ");
                    $stmt->execute([$userId, $keyUsername]);
                    $matchEntry = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
                }

                if ($matchEntry) {
                    if (!empty($matchEntry['pgp_contact_key_id'])) {
                        apiError(
                            'errors.address_book.pgp_key_already_set',
                            apiLocalizedText('errors.address_book.pgp_key_already_set', 'This address book entry already has a PGP key set', $user, [], 'errors'),
                            409
                        );
                        return;
                    }

                    // Update the existing entry with the PGP key.
                    $addressBook = new AddressBookController();
                    $entryData = [
                        'name' => $matchEntry['name'],
                        'messaging_user_id' => $matchEntry['messaging_user_id'],
                        'node_address' => $matchEntry['node_address'],
                        'pgp_public_key' => $key['armored_public_key'] ?? '',
                    ];
                    $addressBook->updateEntry((int)$matchEntry['id'], $userId, $entryData);

                    echo json_encode([
                        'success' => true,
                        'action' => 'updated',
                        'entry_id' => (int)$matchEntry['id'],
                        'entry_name' => (string)$matchEntry['name'],
                    ]);
                    return;
                }

                // Determine a suggested node address from source_address when it is in FTN format.
                $suggestedNodeAddress = '';
                if ($sourceAddress !== '' && preg_match('/^\d+:\d+\/\d+/', $sourceAddress)) {
                    $suggestedNodeAddress = $sourceAddress;
                }

                // No matching entry — return key data so the caller can show a creation form.
                echo json_encode([
                    'success' => true,
                    'action' => 'needs_create',
                    'key_data' => [
                        'fingerprint' => $key['fingerprint'] ?? '',
                        'armored_public_key' => $key['armored_public_key'] ?? '',
                        'username' => $key['username'] ?? '',
                        'real_name' => $key['real_name'] ?? '',
                        'user_id_string' => $key['user_id_string'] ?? '',
                        'key_algorithm' => $key['key_algorithm'] ?? '',
                        'suggested_node_address' => $suggestedNodeAddress,
                    ],
                ]);
            } catch (\BinktermPHP\AddressBookException $e) {
                $errorCode = $e->getErrorCode();
                apiError(
                    $errorCode,
                    apiLocalizedText($errorCode, $e->getMessage(), $user, [], 'errors'),
                    $e->getHttpStatus()
                );
                return;
            } catch (Exception $e) {
                apiError(
                    'errors.address_book.update_failed',
                    apiLocalizedText('errors.address_book.update_failed', 'Failed to update address book entry', $user, [], 'errors'),
                    500
                );
                return;
            }
        });
    });

    /**
     * GET /api/nodelist/node?address=...
     * Look up a single nodelist entry by exact FTN address.
     */
    SimpleRouter::get('/nodelist/node', function() {
        RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $address = trim((string)($_GET['address'] ?? ''));
        if ($address === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'address required']);
            return;
        }

        $nodelistManager = new \BinktermPHP\Nodelist\NodelistManager();
        $node = $nodelistManager->findNode($address);

        // If point address not found, fall back to the parent node
        if (!$node && strpos($address, '.') !== false) {
            $parentAddress = preg_replace('/\.\d+$/', '', $address);
            $node = $nodelistManager->findNode($parentAddress);
        }

        if (!$node) {
            echo json_encode(['success' => true, 'node' => null]);
            return;
        }

        echo json_encode([
            'success' => true,
            'node' => [
                'address'     => $node['full_address'],
                'system_name' => $node['system_name'] ?? '',
                'location'    => $node['location']    ?? '',
                'domain'      => $node['domain']      ?? '',
            ],
        ]);
    });

    /**
     * GET /api/nodelist/search?q=...
     * Search nodelist nodes by system name, sysop name, or location.
     * Returns up to 10 matches for autocomplete use.
     */
    SimpleRouter::get('/nodelist/search', function() {
        RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $q = trim((string)($_GET['q'] ?? ''));
        if (strlen($q) < 2) {
            echo json_encode(['success' => true, 'nodes' => []]);
            return;
        }

        $nodelistManager = new \BinktermPHP\Nodelist\NodelistManager();
        $results = $nodelistManager->searchNodes(['search_term' => $q]);

        $nodes = [];
        foreach (array_slice($results, 0, 10) as $node) {
            $nodes[] = [
                'address'     => $node['full_address'],
                'system_name' => $node['system_name'] ?? '',
                'sysop_name'  => $node['sysop_name']  ?? '',
                'location'    => $node['location']     ?? '',
                'domain'      => $node['domain']       ?? '',
            ];
        }

        echo json_encode(['success' => true, 'nodes' => $nodes]);
    });
});



// User subscription API routes
SimpleRouter::group(['prefix' => '/api/subscriptions'], function() {

    // User subscription management
    SimpleRouter::get('/user', function() {
        $controller = new BinktermPHP\SubscriptionController();
        $controller->handleUserSubscriptions();
    });

    SimpleRouter::post('/user', function() {
        $controller = new BinktermPHP\SubscriptionController();
        $controller->handleUserSubscriptions();
    });

    // Admin subscription management
    SimpleRouter::get('/admin', function() {
        $controller = new BinktermPHP\SubscriptionController();
        $controller->handleAdminSubscriptions();
    });

    SimpleRouter::post('/admin', function() {
        $controller = new BinktermPHP\SubscriptionController();
        $controller->handleAdminSubscriptions();
    });
});

/**
 * Referral System API Endpoints
 */
SimpleRouter::group(['prefix' => '/api/referrals'], function() {

    /**
     * Get current user's referral statistics
     * Returns referral code, URL, list of referred users, and total earnings
     */
    SimpleRouter::get('/my-stats', function() {
        header('Content-Type: application/json');

        $user = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

        try {
            $db = Database::getInstance()->getPdo();

            // Get user's referral code
            $stmt = $db->prepare("SELECT referral_code FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user || !$user['referral_code']) {
                http_response_code(404);
                apiError('errors.referrals.code_not_found', apiLocalizedText('errors.referrals.code_not_found', 'Referral code not found'));
                return;
            }

            // Get list of referred users
            $stmt = $db->prepare("
                SELECT username, real_name, created_at
                FROM users
                WHERE referred_by = ?
                ORDER BY created_at DESC
            ");
            $stmt->execute([$userId]);
            $referrals = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Get total credits earned from referrals
            $stmt = $db->prepare("
                SELECT COALESCE(SUM(amount), 0) as total_earned
                FROM user_transactions
                WHERE user_id = ? AND transaction_type = ?
            ");
            $stmt->execute([$userId, UserCredit::TYPE_REFERRAL_BONUS]);
            $earnings = $stmt->fetch(PDO::FETCH_ASSOC);

            // Get referral bonus amount for display
            $creditsConfig = UserCredit::getCreditsConfig();
            $referralBonus = $creditsConfig['referral_bonus'] ?? 25;

            echo json_encode([
                'referral_code' => $user['referral_code'],
                'referral_url' => Config::getSiteUrl() . '/register?ref=' . rawurlencode($user['referral_code']),
                'referrals' => $referrals,
                'total_count' => count($referrals),
                'total_earned' => (int)$earnings['total_earned'],
                'referral_bonus' => $referralBonus
            ]);

        } catch (Exception $e) {
            getServerLogger()->error("Referral stats error: " . $e->getMessage());
            http_response_code(500);
            apiError('errors.referrals.stats_failed', apiLocalizedText('errors.referrals.stats_failed', 'Failed to load referral statistics'));
        }
    });

    /**
     * Admin endpoint: Get system-wide referral statistics
     * Requires admin authentication
     */
    SimpleRouter::get('/admin/stats', function() {
        header('Content-Type: application/json');

        $user = RouteHelper::requireAdmin();

        try {
            $db = Database::getInstance()->getPdo();

            // Total referrals
            $stmt = $db->query("SELECT COUNT(*) as count FROM users WHERE referred_by IS NOT NULL");
            $totalReferrals = $stmt->fetch(PDO::FETCH_ASSOC)['count'];

            // Top referrers
            $stmt = $db->query("
                SELECT u.username, u.real_name, COUNT(r.id) as referral_count
                FROM users u
                INNER JOIN users r ON r.referred_by = u.id
                GROUP BY u.id, u.username, u.real_name
                ORDER BY referral_count DESC
                LIMIT 10
            ");
            $topReferrers = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Recent referrals
            $stmt = $db->query("
                SELECT u.username, u.created_at, r.username as referrer
                FROM users u
                INNER JOIN users r ON u.referred_by = r.id
                ORDER BY u.created_at DESC
                LIMIT 10
            ");
            $recentReferrals = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Total credits awarded
            $stmt = $db->query("
                SELECT COALESCE(SUM(amount), 0) as total_awarded
                FROM user_transactions
                WHERE transaction_type = '" . UserCredit::TYPE_REFERRAL_BONUS . "'
            ");
            $totalCreditsAwarded = $stmt->fetch(PDO::FETCH_ASSOC)['total_awarded'];

            echo json_encode([
                'total_referrals' => (int)$totalReferrals,
                'top_referrers' => $topReferrers,
                'recent_referrals' => $recentReferrals,
                'total_credits_awarded' => (int)$totalCreditsAwarded
            ]);

        } catch (Exception $e) {
            getServerLogger()->error("Admin referral stats error: " . $e->getMessage());
            http_response_code(500);
            apiError('errors.referrals.admin_stats_failed', apiLocalizedText('errors.referrals.admin_stats_failed', 'Failed to load admin referral statistics', $user));
        }
    });
});

// ── FREQ Log API ─────────────────────────────────────────────────────────────

SimpleRouter::get('/admin/api/freq-log', function() {
    $user = RouteHelper::requireAdmin();
    header('Content-Type: application/json');

    $db = \BinktermPHP\Database::getInstance()->getPdo();

    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 50;
    $offset  = ($page - 1) * $perPage;

    $where  = '1=1';
    $params = [];

    if (!empty($_GET['node'])) {
        $where .= ' AND requesting_node ILIKE ?';
        $params[] = '%' . $_GET['node'] . '%';
    }
    if (!empty($_GET['filename'])) {
        $where .= ' AND filename ILIKE ?';
        $params[] = '%' . $_GET['filename'] . '%';
    }
    if (isset($_GET['served']) && $_GET['served'] !== '') {
        $where .= ' AND served = ?';
        $params[] = $_GET['served'] === '1' ? 'true' : 'false';
    }
    if (!empty($_GET['source'])) {
        $where .= ' AND source = ?';
        $params[] = $_GET['source'];
    }

    $countStmt = $db->prepare("SELECT COUNT(*) FROM freq_log WHERE {$where}");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $stmt = $db->prepare(
        "SELECT id, requested_at, requesting_node, filename, served, deny_reason, file_size, source
         FROM freq_log
         WHERE {$where}
         ORDER BY requested_at DESC
         LIMIT {$perPage} OFFSET {$offset}"
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'entries' => $rows,
        'total'   => $total,
        'page'    => $page,
        'per_page'=> $perPage,
    ]);
});


// ---------------------------------------------------------------------------
// QWK Offline Mail routes
// GET  /api/qwk/download  — build and stream a QWK packet to the browser
// POST /api/qwk/upload    — accept an uploaded REP packet and import replies
// GET  /api/qwk/status    — return download state (conferences, msg counts)
// ---------------------------------------------------------------------------
SimpleRouter::group(['prefix' => '/api/qwk'], function() {

    /**
     * GET /api/qwk/download
     *
     * Builds a QWK packet for the authenticated user and streams it as a
     * binary ZIP download.  No JSON is returned — the response body IS the
     * ZIP file.
     */
    SimpleRouter::match([\Pecee\Http\Request::REQUEST_TYPE_GET, \Pecee\Http\Request::REQUEST_TYPE_HEAD], '/download', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id']);

        try {
            $controller = new \BinktermPHP\Qwk\QwkHttpController();
            $metadata = $controller->getDownloadMetadata($userId);

            $filename = (string)$metadata['filename'];
            $safeFilename = str_replace(['\\', '"', "\r", "\n"], ['_', '_', '', ''], $filename);
            $encodedFilename = rawurlencode($filename);

            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $safeFilename . '"; filename*=UTF-8\'\'' . $encodedFilename);
            header('X-QWK-BBS-ID: ' . $metadata['bbs_id']);
            header('X-QWK-Reply-Filename: ' . $metadata['reply_filename']);
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('Pragma: no-cache');

            if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
                exit;
            }

            $download = $controller->buildDownloadPacket($userId);
            header('Content-Length: ' . $download['filesize']);

            readfile($download['path']);
            @unlink($download['path']);
            exit;
        } catch (\DomainException $e) {
            http_response_code(403);
            echo htmlspecialchars($e->getMessage());
        } catch (\Exception $e) {
            getServerLogger()->error('[QWK] buildPacket failed for user ' . $userId . ': ' . $e->getMessage());
            http_response_code(500);
            echo 'Failed to build QWK packet: ' . htmlspecialchars($e->getMessage());
        }
    });

    /**
     * POST /api/qwk/upload
     *
     * Accepts a multipart upload of a REP packet (field name: "rep").
     * Returns JSON: {success, imported, skipped, errors}.
     */
    SimpleRouter::post('/upload', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id']);

        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('qwk')) {
            http_response_code(403);
            apiError('errors.qwk.disabled', 'QWK offline mail is not enabled on this system.');
            return;
        }

        try {
            $controller = new \BinktermPHP\Qwk\QwkHttpController();
            $file = $controller->getUploadedRepFromRequest();
            echo json_encode($controller->processUploadedRep($file, $userId));
        } catch (\InvalidArgumentException $e) {
            http_response_code(400);
            $message = $e->getMessage();
            if (str_starts_with($message, 'No REP file received')) {
                apiError('errors.qwk.no_file', $message);
            } elseif (str_starts_with($message, 'File upload error code')) {
                apiError('errors.qwk.upload_error', $message);
            } elseif (str_starts_with($message, 'Please upload')) {
                apiError('errors.qwk.invalid_extension', $message);
            } else {
                apiError('errors.qwk.upload_error', $message);
            }
        } catch (\DomainException $e) {
            http_response_code(403);
            apiError('errors.qwk.disabled', $e->getMessage());
        } catch (\Exception $e) {
            getServerLogger()->error('[QWK] processRepPacket failed for user ' . $userId . ': ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.qwk.processing_failed', 'Failed to process REP packet: ' . $e->getMessage());
        }
    });

    /**
     * GET /api/qwk/status
     *
     * Returns the user's current QWK state: subscribed conferences and how
     * many new messages are waiting since the last download.
     */
    SimpleRouter::get('/status', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id']);

        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('qwk')) {
            http_response_code(403);
            apiError('errors.qwk.disabled', 'QWK offline mail is not enabled on this system.');
            return;
        }

        try {
            $db = \BinktermPHP\Database::getInstance()->getPdo();
            $messageHandler = new \BinktermPHP\MessageHandler();

            // Use custom QWK area selections when active flag is set, otherwise all subscribed.
            $meta          = new \BinktermPHP\UserMeta();
            $customActive  = $meta->getValue($userId, 'qwk_custom_areas_active') === 'true';

            if ($customActive) {
                $selStmt = $db->prepare("
                    SELECT e.id, e.tag, e.domain, e.description, e.is_active
                    FROM qwk_area_selections s
                    JOIN echoareas e ON e.id = s.echoarea_id
                    WHERE s.user_id = ? AND e.is_active = TRUE
                    ORDER BY e.tag
                ");
                $selStmt->execute([$userId]);
                $areas = $selStmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $subMgr = new \BinktermPHP\EchoareaSubscriptionManager();
                $areas  = $subMgr->getUserSubscribedEchoareas($userId);
            }

            // Retrieve last-seen IDs for all subscribed areas.
            $stateStmt = $db->prepare("
                SELECT echoarea_id, is_netmail, last_msg_id, updated_at
                FROM qwk_conference_state
                WHERE user_id = ?
            ");
            $stateStmt->execute([$userId]);
            $stateRows = $stateStmt->fetchAll(PDO::FETCH_ASSOC);

            $stateByArea   = [];
            $netmailLastId = 0;
            foreach ($stateRows as $row) {
                if ($row['is_netmail']) {
                    $netmailLastId = (int)$row['last_msg_id'];
                } else {
                    $stateByArea[(int)$row['echoarea_id']] = (int)$row['last_msg_id'];
                }
            }

            // Count new netmail.
            try {
                $binkpConfig   = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();
                $myAddresses   = $binkpConfig->getMyAddresses();
                $myAddresses[] = $binkpConfig->getSystemAddress();
                $userRow       = $db->prepare("SELECT username, real_name FROM users WHERE id = ?");
                $userRow->execute([$userId]);
                $userData = $userRow->fetch(PDO::FETCH_ASSOC);

                $addrPlaceholders = implode(',', array_fill(0, count($myAddresses), '?'));
                $nmStmt = $db->prepare("
                    SELECT COUNT(*) AS cnt FROM netmail
                    WHERE id > ?
                      AND (LOWER(to_name) = LOWER(?) OR LOWER(to_name) = LOWER(?))
                      AND to_address IN ({$addrPlaceholders})
                      AND deleted_by_recipient IS NOT TRUE
                ");
                $nmParams = [$netmailLastId, $userData['username'] ?? '', $userData['real_name'] ?? ''];
                $nmParams = array_merge($nmParams, $myAddresses);
                $nmStmt->execute($nmParams);
                $newNetmail = (int)$nmStmt->fetch(PDO::FETCH_ASSOC)['cnt'];
            } catch (\Exception $e) {
                $newNetmail = 0;
            }

            // Count new echomail per area.
            $conferences = [
                [
                    'number'      => 0,
                    'name'        => 'Personal Mail',
                    'is_netmail'  => true,
                    'new_messages'=> $newNetmail,
                ]
            ];

            $conferenceNumbers = (new \BinktermPHP\Qwk\QwkConferenceNumberManager())
                ->getOrCreateConferenceNumbers($areas);

            usort($areas, function(array $a, array $b) use ($conferenceNumbers) {
                return ($conferenceNumbers[(int)$a['id']] ?? PHP_INT_MAX)
                    <=> ($conferenceNumbers[(int)$b['id']] ?? PHP_INT_MAX);
            });

            foreach ($areas as $area) {
                $lastId  = $stateByArea[(int)$area['id']] ?? 0;
                $ignoreFilter = $messageHandler->buildEchomailIgnoreFilter($userId, 'em');
                $emStmt  = $db->prepare("
                    SELECT COUNT(*) AS cnt
                    FROM echomail em
                    WHERE em.echoarea_id = ?
                      AND em.id > ?
                      {$ignoreFilter['sql']}
                ");
                $emParams = [(int)$area['id'], $lastId];
                if (!empty($ignoreFilter['params'])) {
                    $emParams = array_merge($emParams, $ignoreFilter['params']);
                }
                $emStmt->execute($emParams);
                $newCount = (int)$emStmt->fetch(PDO::FETCH_ASSOC)['cnt'];

                $conferences[] = [
                    'number'       => $conferenceNumbers[(int)$area['id']],
                    'name'         => strtoupper($area['tag']) . (!empty($area['domain']) ? '@' . strtoupper($area['domain']) : ''),
                    'is_netmail'   => false,
                    'new_messages' => $newCount,
                ];
            }

            $totalNew = array_sum(array_column($conferences, 'new_messages'));

            // Last download timestamp.
            $lastDlStmt = $db->prepare("SELECT downloaded_at FROM qwk_download_log WHERE user_id = ? ORDER BY downloaded_at DESC LIMIT 1");
            $lastDlStmt->execute([$userId]);
            $lastDl = $lastDlStmt->fetchColumn();

            $meta    = new \BinktermPHP\UserMeta();
            $format  = $meta->getValue($userId, 'qwk_format') ?? 'qwk';
            $limit   = (int)($meta->getValue($userId, 'qwk_limit') ?? 2500);
            $hardCap = \BinktermPHP\Qwk\QwkBuilder::MAX_MESSAGES_HARD_CAP;

            $hasCustomSelection = $customActive;

            echo json_encode([
                'total_new_messages'   => $totalNew,
                'last_download'        => $lastDl ?: null,
                'conferences'          => $conferences,
                'format'               => $format,
                'limit'                => $limit,
                'hard_cap'             => $hardCap,
                'is_dev'               => \BinktermPHP\Config::env('IS_DEV') === 'true',
                'has_custom_selection' => $hasCustomSelection,
            ]);
        } catch (\Exception $e) {
            getServerLogger()->error('[QWK] status failed for user ' . $userId . ': ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.qwk.status_failed', 'Failed to retrieve QWK status: ' . $e->getMessage());
        }
    });

    /**
     * POST /api/qwk/format
     *
     * Saves the user's preferred packet format ('qwk' or 'qwke') to UserMeta.
     * Body: {"format": "qwk"} or {"format": "qwke"}
     */
    SimpleRouter::post('/format', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id']);

        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('qwk')) {
            http_response_code(403);
            apiError('errors.qwk.disabled', 'QWK offline mail is not enabled on this system.');
            return;
        }

        $input  = json_decode(file_get_contents('php://input'), true);
        $format = $input['format'] ?? '';
        if (!in_array($format, ['qwk', 'qwke'], true)) {
            http_response_code(400);
            apiError('errors.qwk.invalid_format', 'Format must be "qwk" or "qwke".');
            return;
        }

        $meta = new \BinktermPHP\UserMeta();
        $meta->setValue($userId, 'qwk_format', $format);
        echo json_encode(['success' => true, 'format' => $format]);
    });

    /**
     * POST /api/qwk/reset
     *
     * Dev-only: purge all QWK state for the current user so packets can be
     * re-downloaded from scratch.  Returns 403 unless IS_DEV=true in .env.
     */
    SimpleRouter::post('/reset', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id']);

        header('Content-Type: application/json');

        if (\BinktermPHP\Config::env('IS_DEV') !== 'true') {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Not available outside dev mode.']);
            return;
        }

        try {
            $db = \BinktermPHP\Database::getInstance()->getPdo();

            $db->prepare("DELETE FROM qwk_conference_state  WHERE user_id = ?")->execute([$userId]);
            $db->prepare("DELETE FROM qwk_download_log      WHERE user_id = ?")->execute([$userId]);
            $db->prepare("DELETE FROM qwk_message_index     WHERE user_id = ?")->execute([$userId]);
            $db->prepare("DELETE FROM qwk_imported_hashes   WHERE user_id = ?")->execute([$userId]);

            echo json_encode(['success' => true]);
        } catch (\Exception $e) {
            getServerLogger()->error('[QWK] reset failed for user ' . $userId . ': ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    });

    /**
     * GET /api/qwk/area-selections
     *
     * Returns the current QWK area selection for this user plus the full list
     * of subscribed areas so the UI can render the picker.
     *
     * Response:
     *   {
     *     has_custom: bool,           // true when user has an explicit selection
     *     selections: [{id, tag, domain, description}],  // currently selected (empty = all subscribed)
     *     subscribed: [{id, tag, domain, description}],  // user's echo subscriptions
     *   }
     */
    SimpleRouter::get('/area-selections', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id']);
        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('qwk')) {
            http_response_code(403);
            apiError('errors.qwk.disabled', 'QWK offline mail is not enabled on this system.');
            return;
        }

        $db = \BinktermPHP\Database::getInstance()->getPdo();

        $meta        = new \BinktermPHP\UserMeta();
        $customActive = $meta->getValue($userId, 'qwk_custom_areas_active') === 'true';

        // Current selections.
        $selStmt = $db->prepare("
            SELECT e.id, e.tag, e.domain, e.description
            FROM qwk_area_selections s
            JOIN echoareas e ON e.id = s.echoarea_id
            WHERE s.user_id = ?
            ORDER BY e.tag
        ");
        $selStmt->execute([$userId]);
        $selections = $selStmt->fetchAll(PDO::FETCH_ASSOC);

        // Subscribed areas.
        $subMgr     = new \BinktermPHP\EchoareaSubscriptionManager();
        $subscribed = array_map(function($a) {
            return [
                'id'          => (int)$a['id'],
                'tag'         => $a['tag'],
                'domain'      => $a['domain'] ?? '',
                'description' => $a['description'] ?? '',
            ];
        }, $subMgr->getUserSubscribedEchoareas($userId));

        echo json_encode([
            'has_custom'  => $customActive,
            'selections'  => $customActive ? $selections : [],
            'subscribed'  => $subscribed,
        ]);
    });

    /**
     * POST /api/qwk/area-selections
     *
     * Saves the user's QWK area selection.
     *
     * Body: {"echoarea_ids": [1, 5, 12]}
     *   — Replaces the user's selection with the given list.
     *   — An empty array clears custom selection (reverts to all subscribed).
     */
    SimpleRouter::post('/area-selections', function() {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id']);
        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('qwk')) {
            http_response_code(403);
            apiError('errors.qwk.disabled', 'QWK offline mail is not enabled on this system.');
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input) || !array_key_exists('echoarea_ids', $input)) {
            http_response_code(400);
            apiError('errors.qwk.invalid_input', 'echoarea_ids array is required.');
            return;
        }

        // reset:true clears custom mode and reverts to all-subscribed behaviour.
        $reset = !empty($input['reset']);
        $ids   = array_values(array_unique(array_filter(array_map('intval', (array)$input['echoarea_ids']))));

        $db = \BinktermPHP\Database::getInstance()->getPdo();

        // Validate that each id refers to a real, active, accessible area.
        if (!empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $isAdmin = !empty($user['is_admin']);
            $sysopClause = $isAdmin ? '' : 'AND e.is_sysop_only = FALSE';
            $validStmt = $db->prepare("
                SELECT id FROM echoareas e
                WHERE id IN ({$placeholders}) AND e.is_active = TRUE {$sysopClause}
            ");
            $validStmt->execute($ids);
            $ids = array_map('intval', $validStmt->fetchAll(PDO::FETCH_COLUMN));
        }

        $meta = new \BinktermPHP\UserMeta();

        $db->beginTransaction();
        try {
            $db->prepare("DELETE FROM qwk_area_selections WHERE user_id = ?")->execute([$userId]);
            if ($reset) {
                // Revert to default (all subscribed) — clear the flag and leave rows empty.
                $meta->setValue($userId, 'qwk_custom_areas_active', 'false');
            } else {
                // Activate custom mode and save the selected ids (may be empty = personal mail only).
                $meta->setValue($userId, 'qwk_custom_areas_active', 'true');
                if (!empty($ids)) {
                    $insertStmt = $db->prepare(
                        "INSERT INTO qwk_area_selections (user_id, echoarea_id) VALUES (?, ?)"
                    );
                    foreach ($ids as $id) {
                        $insertStmt->execute([$userId, $id]);
                    }
                }
            }
            $db->commit();
        } catch (\Exception $e) {
            $db->rollBack();
            getServerLogger()->error('[QWK] area-selections save failed: ' . $e->getMessage());
            http_response_code(500);
            apiError('errors.qwk.save_failed', 'Failed to save area selections.');
            return;
        }

        echo json_encode(['success' => true, 'count' => $reset ? null : count($ids)]);
    });

    /**
     * GET /api/qwk/area-search?q=<term>
     *
     * Search echo areas by tag or description.  Used by the area picker to let
     * users add areas that are not in their subscription list.
     * Returns up to 20 results.
     */
    SimpleRouter::get('/area-search', function() {
        $user   = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('qwk')) {
            http_response_code(403);
            apiError('errors.qwk.disabled', 'QWK offline mail is not enabled on this system.');
            return;
        }

        $q = trim((string)($_GET['q'] ?? ''));
        if (strlen($q) < 2) {
            echo json_encode(['areas' => []]);
            return;
        }

        $isAdmin = !empty($user['is_admin']);
        $sysopClause = $isAdmin ? '' : 'AND is_sysop_only = FALSE';
        $db = \BinktermPHP\Database::getInstance()->getPdo();
        $stmt = $db->prepare("
            SELECT id, tag, domain, description
            FROM echoareas
            WHERE is_active = TRUE {$sysopClause}
              AND (tag ILIKE ? OR description ILIKE ?)
            ORDER BY tag
            LIMIT 20
        ");
        $like = '%' . $q . '%';
        $stmt->execute([$like, $like]);
        $areas = array_map(function($a) {
            return [
                'id'          => (int)$a['id'],
                'tag'         => $a['tag'],
                'domain'      => $a['domain'] ?? '',
                'description' => $a['description'] ?? '',
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));

        echo json_encode(['areas' => $areas]);
    });


});

// ---------------------------------------------------------------------------
// Interests — user-facing
// GET  /api/interests                 — active interests with subscription status
// POST /api/interests/{id}/subscribe
// POST /api/interests/{id}/unsubscribe
// ---------------------------------------------------------------------------
SimpleRouter::group(['prefix' => '/api/interests'], function() {

    /**
     * GET /api/interests
     * Returns all active interests. When authenticated, each interest includes
     * a `subscribed` boolean for the current user.
     */
    SimpleRouter::get('/', function() {
        header('Content-Type: application/json');
        if (\BinktermPHP\Config::env('ENABLE_INTERESTS', 'true') !== 'true') {
            http_response_code(404);
            echo json_encode(['error' => 'Not found']);
            return;
        }

        $user   = RouteHelper::getUser();
        $userId = $user ? (int)($user['user_id'] ?? $user['id']) : null;

        $manager  = new \BinktermPHP\InterestManager();
        $interests = $manager->getInterests(true);

        $subscribedIds = $userId ? array_flip($manager->getUserSubscribedInterestIds($userId)) : [];

        foreach ($interests as &$i) {
            $i['subscribed'] = isset($subscribedIds[$i['id']]);
        }
        unset($i);

        echo json_encode(['interests' => $interests]);
    });

    /**
     * POST /api/interests/{id}/subscribe
     */
    SimpleRouter::post('/{id}/subscribe', function($id) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');
        if (\BinktermPHP\Config::env('ENABLE_INTERESTS', 'true') !== 'true') {
            http_response_code(404);
            echo json_encode(['error' => 'Not found']);
            return;
        }

        $userId  = (int)($user['user_id'] ?? $user['id']);
        $manager = new \BinktermPHP\InterestManager();

        $interest = $manager->getInterest((int)$id);
        if (!$interest) {
            http_response_code(404);
            apiError('errors.interests.not_found', 'Interest not found.');
            return;
        }

        $body        = json_decode(file_get_contents('php://input'), true) ?: [];
        $echoareaIds = isset($body['echoarea_ids']) && is_array($body['echoarea_ids'])
            ? array_map('intval', $body['echoarea_ids'])
            : null;

        if ($echoareaIds !== null) {
            $manager->subscribeUserToSelectedEchoareas($userId, (int)$id, $echoareaIds);
        } else {
            $manager->subscribeUser($userId, (int)$id);
        }
        echo json_encode(['success' => true, 'subscribed' => true]);
    })->where(['id' => '[0-9]+']);

    /**
     * POST /api/interests/{id}/unsubscribe
     */
    SimpleRouter::post('/{id}/unsubscribe', function($id) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');
        if (\BinktermPHP\Config::env('ENABLE_INTERESTS', 'true') !== 'true') {
            http_response_code(404);
            echo json_encode(['error' => 'Not found']);
            return;
        }

        $userId  = (int)($user['user_id'] ?? $user['id']);
        $manager = new \BinktermPHP\InterestManager();

        $interest = $manager->getInterest((int)$id);
        if (!$interest) {
            http_response_code(404);
            apiError('errors.interests.not_found', 'Interest not found.');
            return;
        }

        $body        = json_decode(file_get_contents('php://input'), true) ?: [];
        $echoareaIds = isset($body['echoarea_ids']) && is_array($body['echoarea_ids'])
            ? array_map('intval', $body['echoarea_ids'])
            : null;

        if ($echoareaIds !== null) {
            $manager->unsubscribeUserFromSelectedEchoareas($userId, (int)$id, $echoareaIds);
        } else {
            $manager->unsubscribeUser($userId, (int)$id);
        }
        $stillSubscribed = $manager->isUserSubscribed($userId, (int)$id);
        echo json_encode(['success' => true, 'subscribed' => $stillSubscribed]);
    })->where(['id' => '[0-9]+']);

    /**
     * POST /api/interests/{id}/manage-areas
     * Replace the user's subscribed echo area set within an interest.
     * Body: { wanted_echoarea_ids: int[] }
     * Passing an empty array fully unsubscribes from the interest.
     */
    SimpleRouter::post('/{id}/manage-areas', function($id) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');
        if (\BinktermPHP\Config::env('ENABLE_INTERESTS', 'true') !== 'true') {
            http_response_code(404);
            echo json_encode(['error' => 'Not found']);
            return;
        }

        $userId  = (int)($user['user_id'] ?? $user['id']);
        $manager = new \BinktermPHP\InterestManager();

        $interest = $manager->getInterest((int)$id);
        if (!$interest) {
            http_response_code(404);
            apiError('errors.interests.not_found', 'Interest not found.');
            return;
        }

        $body            = json_decode(file_get_contents('php://input'), true) ?: [];
        $wantedIds       = isset($body['wanted_echoarea_ids']) && is_array($body['wanted_echoarea_ids'])
            ? array_map('intval', $body['wanted_echoarea_ids'])
            : [];

        $manager->manageUserEchoareas($userId, (int)$id, $wantedIds);
        $stillSubscribed = $manager->isUserSubscribed($userId, (int)$id);
        echo json_encode(['success' => true, 'subscribed' => $stillSubscribed]);
    })->where(['id' => '[0-9]+']);

    /**
     * GET /api/interests/{id}/echoareas
     * Returns the echo areas belonging to an interest (tag, domain, description).
     * Public (no auth required) — respects feature flag.
     * If authenticated, each area includes a `subscribed` boolean.
     */
    SimpleRouter::get('/{id}/echoareas', function($id) {
        header('Content-Type: application/json');
        if (\BinktermPHP\Config::env('ENABLE_INTERESTS', 'true') !== 'true') {
            http_response_code(404);
            echo json_encode(['error' => 'Not found']);
            return;
        }

        $manager = new \BinktermPHP\InterestManager();
        $interest = $manager->getInterest((int)$id);
        if (!$interest) {
            http_response_code(404);
            apiError('errors.interests.not_found', 'Interest not found.');
            return;
        }

        $user   = \BinktermPHP\RouteHelper::getUser();
        $userId = $user ? (int)$user['user_id'] : null;

        $db = \BinktermPHP\Database::getInstance()->getPdo();
        $stmt = $db->prepare("
            SELECT e.id AS echoarea_id, e.tag, e.domain, e.description,
                   COUNT(em.id) AS message_count
                   " . ($userId ? ", (ues.is_active IS TRUE) AS subscribed" : "") . "
            FROM echoareas e
            INNER JOIN interest_echoareas ie ON ie.echoarea_id = e.id
            LEFT JOIN echomail em ON em.echoarea_id = e.id
            " . ($userId ? "LEFT JOIN user_echoarea_subscriptions ues ON ues.echoarea_id = e.id AND ues.user_id = ?" : "") . "
            WHERE ie.interest_id = ?
            GROUP BY e.id, e.tag, e.domain, e.description" .
            ($userId ? ", ues.is_active" : "") . "
            ORDER BY message_count DESC, e.tag ASC
        ");
        $params = $userId ? [$userId, (int)$id] : [(int)$id];
        $stmt->execute($params);
        $echoareas = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($echoareas as &$row) {
            $row['echoarea_id']   = (int)$row['echoarea_id'];
            $row['message_count'] = (int)$row['message_count'];
            if ($userId) {
                $row['subscribed'] = (bool)$row['subscribed'];
            }
        }
        unset($row);

        echo json_encode(['echoareas' => $echoareas]);
    })->where(['id' => '[0-9]+']);

    /**
     * GET /api/interests/{id}/stats
     * Returns message counts scoped to an interest's echo areas (same shape as echomail stats).
     */
    SimpleRouter::get('/{id}/stats', function($id) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (\BinktermPHP\Config::env('ENABLE_INTERESTS', 'true') !== 'true') {
            http_response_code(404);
            return;
        }

        $userId  = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $isAdmin = !empty($user['is_admin']);
        $manager = new \BinktermPHP\InterestManager();
        $interest = $manager->getInterest((int)$id);
        if (!$interest || !$interest['is_active']) {
            http_response_code(404);
            apiError('errors.interests.not_found', 'Interest not found.');
            return;
        }

        $echoareaIds = $manager->getUserSubscribedInterestEchoareaIds((int)$id, $userId);
        if (empty($echoareaIds)) {
            echo json_encode([
                'total'  => 0, 'recent' => 0, 'unread' => 0,
                'areas'  => 0,
                'filter_counts' => ['all' => 0, 'unread' => 0, 'read' => 0, 'tome' => 0, 'saved' => 0, 'drafts' => 0],
            ]);
            return;
        }

        $db          = \BinktermPHP\Database::getInstance()->getPdo();
        $ph          = implode(',', array_fill(0, count($echoareaIds), '?'));
        $sysopClause = $isAdmin ? '' : ' AND ea.is_sysop_only = FALSE';

        $totalStmt = $db->prepare("
            SELECT COUNT(*) AS total,
                   COUNT(CASE WHEN em.date_received > NOW() - INTERVAL '1 day' THEN 1 END) AS recent
            FROM echomail em
            JOIN echoareas ea ON em.echoarea_id = ea.id
            WHERE ea.id IN ($ph) AND ea.is_active = TRUE{$sysopClause}
        ");
        $totalStmt->execute($echoareaIds);
        $totals = $totalStmt->fetch(\PDO::FETCH_ASSOC);
        $total  = (int)$totals['total'];
        $recent = (int)$totals['recent'];

        $userInfo    = null;
        $unreadCount = 0;
        $readCount   = 0;
        $toMeCount   = 0;
        $savedCount  = 0;

        if ($userId) {
            $uStmt = $db->prepare("SELECT username, real_name FROM users WHERE id = ?");
            $uStmt->execute([$userId]);
            $userInfo = $uStmt->fetch(\PDO::FETCH_ASSOC);

            $unreadStmt = $db->prepare("
                SELECT COUNT(*) AS count FROM echomail em
                JOIN echoareas ea ON em.echoarea_id = ea.id
                LEFT JOIN message_read_status mrs ON (mrs.message_id = em.id AND mrs.message_type = 'echomail' AND mrs.user_id = ?)
                WHERE ea.id IN ($ph) AND ea.is_active = TRUE{$sysopClause} AND mrs.read_at IS NULL
            ");
            $unreadStmt->execute(array_merge([$userId], $echoareaIds));
            $unreadCount = (int)$unreadStmt->fetch(\PDO::FETCH_ASSOC)['count'];

            $readStmt = $db->prepare("
                SELECT COUNT(*) AS count FROM echomail em
                JOIN echoareas ea ON em.echoarea_id = ea.id
                LEFT JOIN message_read_status mrs ON (mrs.message_id = em.id AND mrs.message_type = 'echomail' AND mrs.user_id = ?)
                WHERE ea.id IN ($ph) AND ea.is_active = TRUE{$sysopClause} AND mrs.read_at IS NOT NULL
            ");
            $readStmt->execute(array_merge([$userId], $echoareaIds));
            $readCount = (int)$readStmt->fetch(\PDO::FETCH_ASSOC)['count'];

            if ($userInfo) {
                $toMeStmt = $db->prepare("
                    SELECT COUNT(*) AS count FROM echomail em
                    JOIN echoareas ea ON em.echoarea_id = ea.id
                    WHERE ea.id IN ($ph) AND ea.is_active = TRUE{$sysopClause}
                      AND (LOWER(em.to_name) = LOWER(?) OR LOWER(em.to_name) = LOWER(?))
                ");
                $toMeStmt->execute(array_merge($echoareaIds, [$userInfo['username'], $userInfo['real_name']]));
                $toMeCount = (int)$toMeStmt->fetch(\PDO::FETCH_ASSOC)['count'];
            }

            $savedStmt = $db->prepare("
                SELECT COUNT(*) AS count FROM echomail em
                JOIN echoareas ea ON em.echoarea_id = ea.id
                LEFT JOIN saved_messages sav ON (sav.message_id = em.id AND sav.message_type = 'echomail' AND sav.user_id = ?)
                WHERE ea.id IN ($ph) AND ea.is_active = TRUE{$sysopClause} AND sav.id IS NOT NULL
            ");
            $savedStmt->execute(array_merge([$userId], $echoareaIds));
            $savedCount = (int)$savedStmt->fetch(\PDO::FETCH_ASSOC)['count'];
        }

        $draftsCount = 0;
        if ($userId) {
            $draftsStmt = $db->prepare("SELECT COUNT(*) AS count FROM drafts WHERE user_id = ? AND type = 'echomail'");
            $draftsStmt->execute([$userId]);
            $draftsCount = (int)$draftsStmt->fetch(\PDO::FETCH_ASSOC)['count'];
        }

        echo json_encode([
            'total'  => $total,
            'recent' => $recent,
            'unread' => $unreadCount,
            'areas'  => count($echoareaIds),
            'filter_counts' => [
                'all'    => $total,
                'unread' => $unreadCount,
                'read'   => $readCount,
                'tome'   => $toMeCount,
                'saved'  => $savedCount,
                'drafts' => $draftsCount,
            ],
        ]);
    })->where(['id' => '[0-9]+']);

    /**
     * GET /api/interests/{id}/messages
     * Returns paginated echomail from all echo areas belonging to this interest.
     */
    SimpleRouter::get('/{id}/messages', function($id) {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        if (!\BinktermPHP\Config::env('ENABLE_INTERESTS', 'true') === 'true') {
            http_response_code(404);
            apiError('errors.interests.feature_disabled', 'Interests feature is not enabled.');
            return;
        }

        $userId  = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $manager = new \BinktermPHP\InterestManager();
        $interest = $manager->getInterest((int)$id);
        if (!$interest || !$interest['is_active']) {
            http_response_code(404);
            apiError('errors.interests.not_found', 'Interest not found.');
            return;
        }

        $handler      = new \BinktermPHP\MessageHandler();
        $page         = max(1, (int)($_GET['page'] ?? 1));
        $allowedSorts = ['date_desc', 'date_asc', 'subject', 'author'];
        $sort         = in_array($_GET['sort'] ?? '', $allowedSorts) ? $_GET['sort'] : 'date_desc';
        $filter       = $_GET['filter'] ?? 'all';

        $result = $handler->getEchomailFromInterest($userId, (int)$id, $page, null, $filter, $sort);
        echo json_encode($result);
    })->where(['id' => '[0-9]+']);

});

/**
 * Self-serve Point Management. See docs/proposals/HubPointManagementAugust2026.md.
 * Every endpoint requires the manage_hub_point grant (or admin) via
 * RouteHelper::requireHubPointAccess(), and scopes to hub_nodes rows owned
 * (user_id) by the requesting user.
 */
SimpleRouter::group(['prefix' => '/api/point-management'], function() {

    /**
     * GET /api/point-management
     * Returns an array of the current user's hub_nodes rows (self-registered
     * or sysop-assigned alike) - empty array if they have none. Each point is
     * annotated with network_name (resolved from its boss_address) for display.
     */
    SimpleRouter::get('/', function() {
        $user = RouteHelper::requireHubPointAccess();
        header('Content-Type: application/json');

        $userId  = (int)($user['user_id'] ?? $user['id']);
        $manager = new \BinktermPHP\Hub\HubNodeManager();

        $networkNamesByAddress = [];
        foreach ($manager->getConfiguredAkasWithNetworkNames() as $network) {
            $networkNamesByAddress[$network['address']] = $network['network_name'];
        }

        $points = array_map(function ($point) use ($networkNamesByAddress) {
            $point['network_name'] = $networkNamesByAddress[$point['boss_address'] ?? ''] ?? null;
            return $point;
        }, $manager->getByUserId($userId));

        echo json_encode(['success' => true, 'points' => $points]);
    });

    /**
     * GET /api/point-management/networks
     * Boss AKAs the current user may still self-register a point under -
     * excludes any network where they have already reached the configurable
     * HUB_POINT_MAX_PER_USER_PER_NETWORK self-service limit (or all networks
     * if self-service is disabled entirely, limit <= 0).
     */
    SimpleRouter::get('/networks', function() {
        $user = RouteHelper::requireHubPointAccess();
        header('Content-Type: application/json');

        $userId = (int)($user['user_id'] ?? $user['id']);
        $limit  = (int)\BinktermPHP\Config::env('HUB_POINT_MAX_PER_USER_PER_NETWORK', '1');

        if ($limit <= 0) {
            echo json_encode(['success' => true, 'networks' => []]);
            return;
        }

        $manager = new \BinktermPHP\Hub\HubNodeManager();

        $pointCountsByBoss = [];
        foreach ($manager->getByUserId($userId) as $point) {
            if (($point['node_type'] ?? null) === \BinktermPHP\Hub\HubNodeManager::TYPE_POINT) {
                $boss = (string)($point['boss_address'] ?? '');
                $pointCountsByBoss[$boss] = ($pointCountsByBoss[$boss] ?? 0) + 1;
            }
        }

        $networks = array_values(array_filter(
            $manager->getConfiguredAkasWithNetworkNames(),
            fn($network) => ($pointCountsByBoss[$network['address']] ?? 0) < $limit
        ));

        echo json_encode(['success' => true, 'networks' => $networks]);
    });

    /**
     * POST /api/point-management
     * Body: { boss_address, name? }
     * Self-provisions a new point under the given boss AKA, subject to the
     * configurable HUB_POINT_MAX_PER_USER_PER_NETWORK self-service limit.
     */
    SimpleRouter::post('/', function() {
        $user = RouteHelper::requireHubPointAccess();
        header('Content-Type: application/json');

        $userId      = (int)($user['user_id'] ?? $user['id']);
        $payload     = json_decode(file_get_contents('php://input'), true) ?: [];
        $bossAddress = trim((string)($payload['boss_address'] ?? ''));

        if ($bossAddress === '') {
            apiError('errors.point_management.boss_address_required', apiLocalizedText('errors.point_management.boss_address_required', 'A network must be selected.', $user), 400);
            return;
        }

        $db      = \BinktermPHP\Database::getInstance()->getPdo();
        $manager = new \BinktermPHP\Hub\HubNodeManager($db);

        if (!in_array($bossAddress, $manager->getConfiguredAkas(), true)) {
            apiError('errors.point_management.invalid_network', apiLocalizedText('errors.point_management.invalid_network', 'That network is not available for point creation.', $user), 400);
            return;
        }

        $limit = (int)\BinktermPHP\Config::env('HUB_POINT_MAX_PER_USER_PER_NETWORK', '1');
        if ($limit <= 0) {
            apiError('errors.point_management.self_service_disabled', apiLocalizedText('errors.point_management.self_service_disabled', 'Self-service point creation is disabled.', $user), 403);
            return;
        }

        try {
            $db->beginTransaction();

            $existingCount = $manager->countUserPointsForBossAddressForUpdate($userId, $bossAddress);
            if ($existingCount >= $limit) {
                $db->rollBack();
                apiError('errors.point_management.limit_reached', apiLocalizedText('errors.point_management.limit_reached', 'You have reached the maximum number of self-service points for this network.', $user), 409);
                return;
            }

            $pointNumber = $manager->suggestNextPointNumber($bossAddress);
            // 8 chars, uppercase hex -- some binkp/mailer software has trouble with
            // long or mixed-case passwords, so keep generated point credentials short.
            // No packet_password is generated -- Areafix/FileFix share one password.
            $sessionPassword = strtoupper(bin2hex(random_bytes(4)));
            $areafixPassword = strtoupper(bin2hex(random_bytes(4)));

            $point = $manager->create([
                'node_type' => \BinktermPHP\Hub\HubNodeManager::TYPE_POINT,
                'boss_address' => $bossAddress,
                'point_number' => $pointNumber,
                'name' => trim((string)($payload['name'] ?? '')) ?: null,
                'sysop_name' => $user['real_name'] ?? $user['username'] ?? null,
                'session_password' => $sessionPassword,
                'areafix_password' => $areafixPassword,
                'filefix_password' => $areafixPassword,
                'user_id' => $userId,
            ]);

            $db->commit();

            \BinktermPHP\SysopNotificationService::sendNoticeToSysop(
                'New self-service point registered',
                "User {$user['username']} registered a new point address {$point['node_address']} under network {$bossAddress}.",
                'System',
                false
            );

            echo json_encode(['success' => true, 'point' => $point, 'message_code' => 'ui.point_management.created']);
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            apiError('errors.point_management.create_failed', $e->getMessage(), 400);
        }
    });

    /**
     * PUT /api/point-management/{id}
     * Updates the self-serve editable field subset of one of the user's own points.
     */
    SimpleRouter::put('/{id}', function($id) {
        $user = RouteHelper::requireHubPointAccess();
        header('Content-Type: application/json');

        $userId  = (int)($user['user_id'] ?? $user['id']);
        $payload = json_decode(file_get_contents('php://input'), true) ?: [];
        $manager = new \BinktermPHP\Hub\HubNodeManager();

        try {
            $point = $manager->updateSelfServeFields((int)$id, $userId, is_array($payload) ? $payload : []);
            echo json_encode(['success' => true, 'point' => $point, 'message_code' => 'ui.point_management.saved']);
        } catch (\InvalidArgumentException $e) {
            apiError('errors.point_management.not_found', apiLocalizedText('errors.point_management.not_found', 'Point not found.', $user), 404);
        } catch (Throwable $e) {
            apiError('errors.point_management.save_failed', $e->getMessage(), 400);
        }
    })->where(['id' => '[0-9]+']);

    /**
     * DELETE /api/point-management/{id}
     * Deletes one of the user's own point registrations.
     */
    SimpleRouter::delete('/{id}', function($id) {
        $user = RouteHelper::requireHubPointAccess();
        header('Content-Type: application/json');

        $userId  = (int)($user['user_id'] ?? $user['id']);
        $manager = new \BinktermPHP\Hub\HubNodeManager();

        try {
            $manager->deleteOwnedByUser((int)$id, $userId);
            echo json_encode(['success' => true, 'message_code' => 'ui.point_management.deleted']);
        } catch (\InvalidArgumentException $e) {
            apiError('errors.point_management.not_found', apiLocalizedText('errors.point_management.not_found', 'Point not found.', $user), 404);
        } catch (Throwable $e) {
            apiError('errors.point_management.delete_failed', $e->getMessage(), 400);
        }
    })->where(['id' => '[0-9]+']);

    /**
     * GET /api/point-management/{id}/areas
     * Eligible echoareas for one of the user's own points, with subscription status.
     */
    SimpleRouter::get('/{id}/areas', function($id) {
        $user = RouteHelper::requireHubPointAccess();
        header('Content-Type: application/json');

        $userId  = (int)($user['user_id'] ?? $user['id']);
        $manager = new \BinktermPHP\Hub\HubNodeManager();
        $point   = $manager->getById((int)$id);

        if (!$point || (int)($point['user_id'] ?? 0) !== $userId) {
            apiError('errors.point_management.not_found', apiLocalizedText('errors.point_management.not_found', 'Point not found.', $user), 404);
            return;
        }

        $domain = $manager->resolveDomain($point);
        $subscribedIds = array_flip($manager->getSubscribedEchoareaIds((int)$id));
        $areas = array_map(function (array $area) use ($subscribedIds) {
            $area['subscribed'] = isset($subscribedIds[$area['id']]);
            return $area;
        }, $manager->getEligibleEchoareasForDomain($domain));

        echo json_encode(['success' => true, 'areas' => $areas]);
    })->where(['id' => '[0-9]+']);

    /**
     * PUT /api/point-management/{id}/areas
     * Body: { echoarea_ids: int[] }
     * Requested IDs are intersected against eligible areas before saving, so a
     * self-serve request can never subscribe to a sysop-only/local/inactive area.
     */
    SimpleRouter::put('/{id}/areas', function($id) {
        $user = RouteHelper::requireHubPointAccess();
        header('Content-Type: application/json');

        $userId  = (int)($user['user_id'] ?? $user['id']);
        $manager = new \BinktermPHP\Hub\HubNodeManager();
        $point   = $manager->getById((int)$id);

        if (!$point || (int)($point['user_id'] ?? 0) !== $userId) {
            apiError('errors.point_management.not_found', apiLocalizedText('errors.point_management.not_found', 'Point not found.', $user), 404);
            return;
        }

        $payload = json_decode(file_get_contents('php://input'), true) ?: [];
        $requestedIds = is_array($payload) && isset($payload['echoarea_ids']) && is_array($payload['echoarea_ids'])
            ? array_map('intval', $payload['echoarea_ids'])
            : [];

        $domain = $manager->resolveDomain($point);
        $eligibleIds = array_column($manager->getEligibleEchoareasForDomain($domain), 'id');
        $filteredIds = array_values(array_intersect($requestedIds, $eligibleIds));

        try {
            $manager->bulkSetAreaSubscriptions((int)$id, $filteredIds);

            $subscribedIds = array_flip($manager->getSubscribedEchoareaIds((int)$id));
            $areas = array_map(function (array $area) use ($subscribedIds) {
                $area['subscribed'] = isset($subscribedIds[$area['id']]);
                return $area;
            }, $manager->getEligibleEchoareasForDomain($domain));

            echo json_encode(['success' => true, 'areas' => $areas, 'message_code' => 'ui.point_management.areas_saved']);
        } catch (Throwable $e) {
            apiError('errors.point_management.areas_save_failed', $e->getMessage(), 400);
        }
    })->where(['id' => '[0-9]+']);

    /**
     * GET /api/point-management/{id}/fileareas
     * Mirrors GET /{id}/areas for file areas.
     */
    SimpleRouter::get('/{id}/fileareas', function($id) {
        $user = RouteHelper::requireHubPointAccess();
        header('Content-Type: application/json');

        $userId  = (int)($user['user_id'] ?? $user['id']);
        $manager = new \BinktermPHP\Hub\HubNodeManager();
        $point   = $manager->getById((int)$id);

        if (!$point || (int)($point['user_id'] ?? 0) !== $userId) {
            apiError('errors.point_management.not_found', apiLocalizedText('errors.point_management.not_found', 'Point not found.', $user), 404);
            return;
        }

        $domain = $manager->resolveDomain($point);
        $subscribedIds = array_flip($manager->getSubscribedFileareaIds((int)$id));
        $areas = array_map(function (array $area) use ($subscribedIds) {
            $area['subscribed'] = isset($subscribedIds[$area['id']]);
            return $area;
        }, $manager->getEligibleFileareasForDomain($domain));

        echo json_encode(['success' => true, 'fileareas' => $areas]);
    })->where(['id' => '[0-9]+']);

    /**
     * PUT /api/point-management/{id}/fileareas
     * Mirrors PUT /{id}/areas for file areas.
     */
    SimpleRouter::put('/{id}/fileareas', function($id) {
        $user = RouteHelper::requireHubPointAccess();
        header('Content-Type: application/json');

        $userId  = (int)($user['user_id'] ?? $user['id']);
        $manager = new \BinktermPHP\Hub\HubNodeManager();
        $point   = $manager->getById((int)$id);

        if (!$point || (int)($point['user_id'] ?? 0) !== $userId) {
            apiError('errors.point_management.not_found', apiLocalizedText('errors.point_management.not_found', 'Point not found.', $user), 404);
            return;
        }

        $payload = json_decode(file_get_contents('php://input'), true) ?: [];
        $requestedIds = is_array($payload) && isset($payload['file_area_ids']) && is_array($payload['file_area_ids'])
            ? array_map('intval', $payload['file_area_ids'])
            : [];

        $domain = $manager->resolveDomain($point);
        $eligibleIds = array_column($manager->getEligibleFileareasForDomain($domain), 'id');
        $filteredIds = array_values(array_intersect($requestedIds, $eligibleIds));

        try {
            $manager->bulkSetFileAreaSubscriptions((int)$id, $filteredIds);

            $subscribedIds = array_flip($manager->getSubscribedFileareaIds((int)$id));
            $areas = array_map(function (array $area) use ($subscribedIds) {
                $area['subscribed'] = isset($subscribedIds[$area['id']]);
                return $area;
            }, $manager->getEligibleFileareasForDomain($domain));

            echo json_encode(['success' => true, 'fileareas' => $areas, 'message_code' => 'ui.point_management.fileareas_saved']);
        } catch (Throwable $e) {
            apiError('errors.point_management.fileareas_save_failed', $e->getMessage(), 400);
        }
    })->where(['id' => '[0-9]+']);

});

// Advertisement tracking
SimpleRouter::group(['prefix' => '/api'], function() {

    SimpleRouter::post('/ads/{id}/impression', function(string $id) {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

        header('Content-Type: application/json');

        try {
            $ads = new \BinktermPHP\Advertising();
            $ads->recordImpression((int)$id, $userId);
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to record impression']);
        }
    })->where(['id' => '[0-9]+']);

    SimpleRouter::post('/ads/{id}/click', function(string $id) {
        $user   = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

        header('Content-Type: application/json');

        try {
            $ads = new \BinktermPHP\Advertising();
            $ad  = $ads->getAdById((int)$id);
            if (!$ad) {
                http_response_code(404);
                echo json_encode(['error' => 'Advertisement not found']);
                return;
            }
            $ads->recordClick((int)$id, $userId);
            echo json_encode(['success' => true, 'click_url' => $ad['click_url']]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to record click']);
        }
    })->where(['id' => '[0-9]+']);

    // -----------------------------------------------------------------
    // Markdown post image upload
    // POST /api/markdown-images  (multipart, field: image)
    // Returns { success, url, filename }
    // -----------------------------------------------------------------
    SimpleRouter::get('/markdown-images', function() {
        $user     = RouteHelper::requireAuth();
        $userId   = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $username = (string)($user['username'] ?? '');
        header('Content-Type: application/json');

        try {
            $manager = new \BinktermPHP\FileAreaManager();
            $images  = $manager->listMarkdownImages($userId);

            $result = array_map(function(array $img) use ($username): array {
                $urlSlug = $img['url_slug'] ?? null;
                $imgUser = $img['username'] ?? $username;
                $url = $urlSlug
                    ? \BinktermPHP\Config::getSiteUrl() . '/echomail-images/' . rawurlencode($imgUser) . '/' . rawurlencode($urlSlug)
                    : \BinktermPHP\Config::getSiteUrl() . '/echomail-images/' . $img['file_hash'];
                return [
                    'filename'   => $img['filename'],
                    'url'        => $url,
                    'created_at' => $img['created_at'],
                ];
            }, $images);

            echo json_encode(['success' => true, 'images' => $result]);
        } catch (\Exception $e) {
            http_response_code(500);
            apiError('errors.settings.load_failed', apiLocalizedText('errors.settings.load_failed', 'Failed to load images'), 500);
        }
    });

    // Tracker/MIDI media proxy for the retro audio player. The policy decides
    // the URL (http/https on 80/443, allowed extensions), the exact public addresses the
    // fetch may use (A and AAAA, all checked, curl pinned to them on every hop) and the
    // response headers (always an opaque download; the remote Content-Type is never used).
    SimpleRouter::get('/media/raw', function() {
        $policy = new \BinktermPHP\Security\MediaProxyPolicy();
        $url = trim($_GET['url'] ?? '');

        $sendNotFound = function(): void {
            http_response_code(404);
            header('Content-Type: text/plain; charset=UTF-8');
            header('X-Content-Type-Options: nosniff');
            echo 'Media not found';
        };

        $pin = $policy->pinFor($url);
        if ($pin === null || !function_exists('curl_init')) {
            $sendNotFound();
            return;
        }

        $currentUrl = $url;
        $maxBytes = \BinktermPHP\Security\MediaProxyPolicy::MAX_BYTES;
        $body = false;
        $status = 0;

        for ($redirects = 0; $redirects <= 3; $redirects++) {
            $ch = curl_init($currentUrl);
            $options = [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_USERAGENT      => 'BinktermPHP-MediaProxy/1.0',
                CURLOPT_HTTPHEADER     => ['Accept: audio/*,application/octet-stream,*/*'],
                CURLOPT_ENCODING       => 'gzip, deflate',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_MAXFILESIZE    => \BinktermPHP\Security\MediaProxyPolicy::MAX_BYTES,
                // Connect only to the addresses the policy checked for this hop.
                CURLOPT_RESOLVE        => \BinktermPHP\Security\MediaProxyPolicy::curlResolve($pin),
                CURLOPT_PORT           => $pin['port'],
                // Never through a proxy (an inherited http_proxy/HTTPS_PROXY/ALL_PROXY would resolve the name itself).
                CURLOPT_PROXY          => '',
                CURLOPT_NOPROXY        => '*',
                // Collect headers and body ourselves so the byte cap holds even without a Content-Length.
                CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers): int {
                    $headers .= $line;
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION  => function ($ch, string $chunk) use (&$body, $maxBytes): int {
                    $body .= $chunk;
                    return strlen($body) > $maxBytes ? -1 : strlen($chunk);
                },
            ];
            if (defined('CURLOPT_PROTOCOLS')) {
                $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            }
            curl_setopt_array($ch, $options);

            $headers = '';
            $body = '';
            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $primaryIp = (string)curl_getinfo($ch, CURLINFO_PRIMARY_IP);
            curl_close($ch);

            // Belt and braces: the connection must have gone to a checked address.
            if ($raw === false || !\BinktermPHP\Security\MediaProxyPolicy::isPinnedAddress($pin, $primaryIp)) {
                $sendNotFound();
                return;
            }

            if (in_array($status, [301, 302, 303, 307, 308], true) && preg_match('/^Location:\s*(.+)$/mi', $headers, $m)) {
                $nextUrl = \BinktermPHP\Security\MediaProxyPolicy::resolveReference($currentUrl, trim($m[1]));
                $pin = $nextUrl === '' ? null : $policy->pinFor($nextUrl);
                if ($pin === null) {
                    $sendNotFound();
                    return;
                }
                $currentUrl = $nextUrl;
                continue;
            }
            break;
        }

        if ($status < 200 || $status >= 300 || $body === false || strlen($body) > \BinktermPHP\Security\MediaProxyPolicy::MAX_BYTES) {
            $sendNotFound();
            return;
        }

        $filename = sanitizeFilenameForWindows(basename(parse_url($currentUrl, PHP_URL_PATH) ?: 'audio'), 'audio');
        foreach (\BinktermPHP\Security\MediaProxyPolicy::responseHeaders($filename, strlen($body)) as $h) {
            header($h);
        }
        echo $body;
    });

    SimpleRouter::get('/media/embed', function() {
        header('Content-Type: application/json');

        $url = trim($_GET['url'] ?? '');
        if (!$url || !filter_var($url, FILTER_VALIDATE_URL)) {
            echo json_encode(['type' => 'unknown', 'provider' => null, 'embed_html' => '']);
            return;
        }

        $scheme = strtolower(parse_url($url, PHP_URL_SCHEME) ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            echo json_encode(['type' => 'unknown', 'provider' => null, 'embed_html' => '']);
            return;
        }

        try {
            $mpConfig      = \BinktermPHP\AppearanceConfig::getMediaPlayerConfig();
            $globalEnabled = !isset($mpConfig['enabled']) || !empty($mpConfig['enabled']);

            if (!$globalEnabled) {
                echo json_encode(['type' => 'unknown', 'provider' => null, 'embed_html' => '']);
                return;
            }

            $enabledProviders = $mpConfig['providers'] ?? [];
            $allProviders = \BinktermPHP\Media\MediaLinkResolver::defaultProviders();
            $providers = array_values(array_filter($allProviders, function ($p) use ($enabledProviders) {
                $name = $p->getName();
                return !isset($enabledProviders[$name]) || !empty($enabledProviders[$name]);
            }));

            $resolver = new \BinktermPHP\Media\MediaLinkResolver($providers);
            $result   = $resolver->resolve($url);

            echo json_encode($result ?? ['type' => 'unknown', 'provider' => null, 'embed_html' => '']);
        } catch (\Exception $e) {
            getServerLogger()->error('media/embed resolve error: ' . $e->getMessage());
            echo json_encode(['type' => 'unknown', 'provider' => null, 'embed_html' => '']);
        }
    });

    SimpleRouter::post('/markdown-images', function() {
        $user     = RouteHelper::requireAuth();
        $userId   = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $username = (string)($user['username'] ?? '');
        header('Content-Type: application/json');

        $uploadError = $_FILES['image']['error'] ?? -1;
        if ($uploadError !== UPLOAD_ERR_OK) {
            apiError('errors.markdown_images.upload_failed', apiLocalizedText('errors.markdown_images.upload_failed', 'Upload failed'), 400);
            return;
        }

        $allowedMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $mimeType     = mime_content_type($_FILES['image']['tmp_name']);
        if (!in_array($mimeType, $allowedMimes, true)) {
            apiError('errors.markdown_images.invalid_type', apiLocalizedText('errors.markdown_images.invalid_type', 'Unsupported image type'), 400);
            return;
        }

        $maxBytes = (int)\BinktermPHP\Config::env('MARKDOWN_IMAGE_MAX_BYTES', (string)(5 * 1024 * 1024));
        if ($_FILES['image']['size'] > $maxBytes) {
            apiError('errors.markdown_images.too_large', apiLocalizedText('errors.markdown_images.too_large', 'Image exceeds maximum size'), 400);
            return;
        }

        try {
            $manager  = new \BinktermPHP\FileAreaManager();
            $origName = basename($_FILES['image']['name']);
            $result   = $manager->storeMarkdownImage($userId, $_FILES['image']['tmp_name'], $origName);

            $url = \BinktermPHP\Config::getSiteUrl()
                . '/echomail-images/'
                . rawurlencode($username)
                . '/'
                . rawurlencode($result['url_slug']);

            echo json_encode([
                'success'  => true,
                'url'      => $url,
                'filename' => $origName,
            ]);
        } catch (\Exception $e) {
            http_response_code(500);
            apiError('errors.markdown_images.upload_failed', apiLocalizedText('errors.markdown_images.upload_failed', 'Failed to store image'), 500);
        }
    });

    // ---- MeshCore user contact management ----

    /**
     * Guard: the MeshCore subsystem is gated behind the `meshcore` BBS feature.
     * Emits a 404 apiError and returns false when the feature is disabled.
     */
    $requireMeshcoreFeature = function(): bool {
        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('meshcore')) {
            apiError('errors.meshcore.disabled', apiLocalizedText('errors.meshcore.disabled', 'MeshCore is disabled on this system.'), 404);
            return false;
        }
        return true;
    };

    SimpleRouter::get('/user/meshcore/bridges', function() use ($requireMeshcoreFeature) {
        if (!$requireMeshcoreFeature()) { return; }
        $auth = new Auth();
        $auth->requireAuth();
        header('Content-Type: application/json');
        $db   = \BinktermPHP\Database::getInstance()->getPdo();
        $stmt = $db->query(
            "SELECT id, node_id, handle
             FROM packet_bbs_nodes
             WHERE interface_type = 'meshcore'
             ORDER BY handle NULLS LAST, node_id"
        );
        echo json_encode(['bridges' => $stmt->fetchAll(\PDO::FETCH_ASSOC)]);
    });

    SimpleRouter::get('/user/meshcore/contacts', function() use ($requireMeshcoreFeature) {
        if (!$requireMeshcoreFeature()) { return; }
        $auth   = new Auth();
        $user   = $auth->requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        header('Content-Type: application/json');
        $db   = \BinktermPHP\Database::getInstance()->getPdo();
        $stmt = $db->prepare(
            "SELECT c.id, c.pub_key_full, c.pub_key_prefix, c.name, c.adv_type,
                    c.bridge_node_id, c.last_seen_at, c.created_at,
                    n.node_id AS bridge_node_str, n.handle AS bridge_handle
             FROM meshcore_contacts c
             LEFT JOIN packet_bbs_nodes n ON n.id = c.bridge_node_id
             WHERE c.user_id = ?
             ORDER BY c.created_at DESC"
        );
        $stmt->execute([$userId]);
        echo json_encode(['success' => true, 'contacts' => $stmt->fetchAll(\PDO::FETCH_ASSOC)]);
    });

    SimpleRouter::post('/user/meshcore/contacts', function() use ($requireMeshcoreFeature) {
        if (!$requireMeshcoreFeature()) { return; }
        $auth   = new Auth();
        $user   = $auth->requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        header('Content-Type: application/json');
        $input  = json_decode(file_get_contents('php://input'), true) ?? [];
        $rawKey = strtolower(trim((string)($input['node_id'] ?? '')));
        $name   = trim((string)($input['name'] ?? ''));

        if (preg_match('/^[0-9a-f]{64}$/', $rawKey)) {
            $prefix  = substr($rawKey, 0, 12);
            $fullKey = $rawKey;
        } elseif (preg_match('/^[0-9a-f]{12}$/', $rawKey)) {
            $prefix  = $rawKey;
            $fullKey = null;
        } else {
            http_response_code(400);
            apiError('errors.meshcore.invalid_node_id', 'Node ID must be 12 or 64 lowercase hex characters.');
            return;
        }

        $bridgeId = !empty($input['bridge_id']) ? (int)$input['bridge_id'] : null;

        $db = \BinktermPHP\Database::getInstance()->getPdo();

        // Validate bridge if provided
        if ($bridgeId !== null) {
            $bCheck = $db->prepare('SELECT id FROM packet_bbs_nodes WHERE id = ?');
            $bCheck->execute([$bridgeId]);
            if (!$bCheck->fetch()) {
                $bridgeId = null;
            }
        }

        try {
            $stmt = $db->prepare(
                'INSERT INTO meshcore_contacts (pub_key_prefix, pub_key_full, name, user_id, bridge_node_id)
                 VALUES (?, ?, ?, ?, ?) RETURNING id'
            );
            $stmt->execute([$prefix, $fullKey, $name !== '' ? $name : null, $userId, $bridgeId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($fullKey !== null && $bridgeId !== null) {
                $cmdStmt = $db->prepare(
                    'INSERT INTO meshcore_device_commands (bridge_node_id, command_type, payload)
                     VALUES (?, ?, ?)'
                );
                $cmdStmt->execute([
                    $bridgeId,
                    'add_contact',
                    json_encode([
                        'pub_key_full' => $fullKey,
                        'name'         => $name !== '' ? $name : null,
                        'adv_type'     => 1,
                    ]),
                ]);
            }

            echo json_encode(['success' => true, 'id' => (int)$row['id']]);
        } catch (\Exception $e) {
            http_response_code(409);
            apiError('errors.meshcore.contact_exists', 'A contact with this node ID already exists.');
        }
    });

    SimpleRouter::put('/user/meshcore/contacts/{id}', function($id) use ($requireMeshcoreFeature) {
        if (!$requireMeshcoreFeature()) { return; }
        $auth   = new Auth();
        $user   = $auth->requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        header('Content-Type: application/json');
        $input    = json_decode(file_get_contents('php://input'), true) ?? [];
        $name     = trim((string)($input['name'] ?? ''));
        $bridgeId = array_key_exists('bridge_id', $input)
            ? (!empty($input['bridge_id']) ? (int)$input['bridge_id'] : null)
            : false; // false = not provided, don't change
        $db = \BinktermPHP\Database::getInstance()->getPdo();

        $check = $db->prepare(
            'SELECT id, pub_key_full, bridge_node_id FROM meshcore_contacts WHERE id = ? AND user_id = ?'
        );
        $check->execute([(int)$id, $userId]);
        $existing = $check->fetch(\PDO::FETCH_ASSOC);
        if (!$existing) {
            http_response_code(404);
            apiError('errors.meshcore.not_found', 'Contact not found.');
            return;
        }

        if ($bridgeId !== false) {
            // Validate bridge if provided
            if ($bridgeId !== null) {
                $bCheck = $db->prepare('SELECT id FROM packet_bbs_nodes WHERE id = ?');
                $bCheck->execute([$bridgeId]);
                if (!$bCheck->fetch()) {
                    $bridgeId = null;
                }
            }
            $stmt = $db->prepare(
                'UPDATE meshcore_contacts
                 SET name = ?, bridge_node_id = ?, updated_at = NOW()
                 WHERE id = ? AND user_id = ?'
            );
            $stmt->execute([$name !== '' ? $name : null, $bridgeId, (int)$id, $userId]);

            // Queue add_contact if bridge changed to a valid bridge and we have a full key
            $prevBridge = $existing['bridge_node_id'] !== null ? (int)$existing['bridge_node_id'] : null;
            if ($bridgeId !== null && $bridgeId !== $prevBridge && $existing['pub_key_full'] !== null) {
                $cmdStmt = $db->prepare(
                    'INSERT INTO meshcore_device_commands (bridge_node_id, command_type, payload)
                     VALUES (?, ?, ?)'
                );
                $cmdStmt->execute([
                    $bridgeId,
                    'add_contact',
                    json_encode([
                        'pub_key_full' => $existing['pub_key_full'],
                        'name'         => $name !== '' ? $name : null,
                        'adv_type'     => 1,
                    ]),
                ]);
            }
        } else {
            $stmt = $db->prepare(
                'UPDATE meshcore_contacts SET name = ?, updated_at = NOW() WHERE id = ? AND user_id = ?'
            );
            $stmt->execute([$name !== '' ? $name : null, (int)$id, $userId]);
        }

        echo json_encode(['success' => true]);
    });

    SimpleRouter::delete('/user/meshcore/contacts/{id}', function($id) use ($requireMeshcoreFeature) {
        if (!$requireMeshcoreFeature()) { return; }
        $auth   = new Auth();
        $user   = $auth->requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        header('Content-Type: application/json');
        $db = \BinktermPHP\Database::getInstance()->getPdo();

        $contact = $db->prepare(
            'SELECT bridge_node_id, pub_key_full FROM meshcore_contacts WHERE id = ? AND user_id = ?'
        );
        $contact->execute([(int)$id, $userId]);
        $row = $contact->fetch(\PDO::FETCH_ASSOC);

        $stmt = $db->prepare('DELETE FROM meshcore_contacts WHERE id = ? AND user_id = ?');
        $stmt->execute([(int)$id, $userId]);
        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            apiError('errors.meshcore.not_found', 'Contact not found.');
            return;
        }

        if ($row && $row['bridge_node_id'] !== null && $row['pub_key_full'] !== null) {
            $cmd = $db->prepare(
                'INSERT INTO meshcore_device_commands (bridge_node_id, command_type, payload)
                 VALUES (?, ?, ?)'
            );
            $cmd->execute([
                (int)$row['bridge_node_id'],
                'remove_contact',
                json_encode(['pub_key_full' => $row['pub_key_full']]),
            ]);
        }

        echo json_encode(['success' => true]);
    });

    // ---- end MeshCore user contact management ----

    // ---- Terminal menu key config (read-only, used by the term server) ----

    SimpleRouter::get('/config/term-menu-keys', function() {
        RouteHelper::requireAuth();
        header('Content-Type: application/json');
        echo json_encode([
            'success'        => true,
            'term_menu_keys' => \BinktermPHP\AppearanceConfig::getTermMenuKeys(),
        ]);
    });

    SimpleRouter::get('/config/terminal-idle', function() {
        RouteHelper::requireAuth();
        header('Content-Type: application/json');
        echo json_encode([
            'success'            => true,
            'warn_seconds'       => \BinktermPHP\BbsConfig::getTerminalIdleWarnSeconds(),
            'disconnect_seconds' => \BinktermPHP\BbsConfig::getTerminalIdleDisconnectSeconds(),
        ]);
    });

    // Combined session-init endpoint — replaces four separate startup calls made by the
    // terminal server (user settings, terminal settings, idle timeouts, menu keys).
    SimpleRouter::get('/config/session-init', function() {
        $user = RouteHelper::requireAuth();
        header('Content-Type: application/json');

        $userId = $user['user_id'] ?? $user['id'] ?? null;

        $handler    = new MessageHandler();
        $settings   = $handler->getUserSettings($userId);
        $translator = new Translator();
        $resolver   = new LocaleResolver($translator);
        $settings['locale'] = $resolver->resolveLocale((string)($settings['locale'] ?? ''), $settings);
        $resolver->persistLocale($settings['locale']);

        $meta = new \BinktermPHP\UserMeta();

        echo json_encode([
            'success' => true,
            'user' => [
                'timezone'    => $settings['timezone']    ?? 'UTC',
                'date_format' => $settings['date_format'] ?? 'Y-m-d H:i:s',
                'locale'      => $settings['locale']      ?? 'en',
            ],
            'terminal' => [
                'terminal_charset'    => $meta->getValue((int)$userId, 'terminal_charset'),
                'terminal_ansi_color' => $meta->getValue((int)$userId, 'terminal_ansi_color'),
                'term_shell_mode'     => $meta->getValue((int)$userId, 'term_shell_mode'),
            ],
            'idle' => [
                'warn_seconds'       => \BinktermPHP\BbsConfig::getTerminalIdleWarnSeconds(),
                'disconnect_seconds' => \BinktermPHP\BbsConfig::getTerminalIdleDisconnectSeconds(),
            ],
            'term_menu_keys' => \BinktermPHP\AppearanceConfig::getTermMenuKeys(),
        ]);
    });

    // ---- end terminal menu key config ----

    // -------------------------------------------------------------------------
    // Public PacketBBS / MeshCore node endpoints (no auth required)
    // -------------------------------------------------------------------------

    /**
     * GET /api/meshcore/nodes
     *
     * Returns all registered PacketBBS nodes (public, no auth required).
     * Used by the dashboard card.
     */
    SimpleRouter::get('/meshcore/nodes', function() use ($requireMeshcoreFeature) {
        if (!$requireMeshcoreFeature()) { return; }
        header('Content-Type: application/json');
        $service = new \BinktermPHP\PacketBbs\PacketBbsNodeService();
        echo json_encode(['nodes' => $service->getPublicNodes()]);
    });

    /**
     * GET /api/meshcore/node/{id}
     *
     * Returns public detail for a single registered PacketBBS node.
     */
    SimpleRouter::get('/meshcore/node/{id}', function($id) use ($requireMeshcoreFeature) {
        if (!$requireMeshcoreFeature()) { return; }
        header('Content-Type: application/json');
        $service = new \BinktermPHP\PacketBbs\PacketBbsNodeService();
        $node = $service->getNodeById((int)$id);
        if (!$node) {
            http_response_code(404);
            echo json_encode(['error' => 'Node not found']);
            return;
        }
        echo json_encode($node);
    })->where(['id' => '[0-9]+']);

    /**
     * Outbound FREQ web requests — lets any logged-in user queue a file
     * request against a remote FTN node (via .req or M_GET), backed by the
     * existing freq_getfile.php / FreqRequestTracker / FreqResponseRouter
     * pipeline. See docs/proposals/OutboundFreqImplementation.md.
     */

    SimpleRouter::post('/freq/requests', function() {
        header('Content-Type: application/json');

        $user = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id']);

        if (!\BinktermPHP\Freq\FreqWebAccess::isEnabledFor(!empty($user['is_admin']))) {
            http_response_code(404);
            apiError('errors.freq.feature_disabled', apiLocalizedText('errors.freq.feature_disabled', 'File requests are disabled', $user));
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $node = trim((string)($input['node'] ?? ''));
        $filename = trim((string)($input['filename'] ?? ''));
        $mode = ($input['mode'] ?? 'req') === 'mget' ? 'mget' : 'req';
        $password = isset($input['password']) && $input['password'] !== '' ? (string)$input['password'] : null;

        if ($node === '') {
            http_response_code(422);
            apiError('errors.freq.node_required', apiLocalizedText('errors.freq.node_required', 'A node address is required', $user));
            return;
        }
        if ($filename === '') {
            http_response_code(422);
            apiError('errors.freq.filename_required', apiLocalizedText('errors.freq.filename_required', 'A filename or magic name is required', $user));
            return;
        }
        // Reject characters that would let the filename break out of its single
        // line in the generated .req file (FTS-0008) — a CR/LF would let the
        // requester inject extra .req lines (e.g. an "!password" line or
        // additional filename requests) into the session sent to the remote.
        if (preg_match('/[\r\n]/', $filename)) {
            http_response_code(422);
            apiError('errors.freq.filename_invalid', apiLocalizedText('errors.freq.filename_invalid', 'Filename contains invalid characters', $user));
            return;
        }

        // Accept either an FTN address (zone:net/node, @domain stripped) or a
        // plain internet hostname/IP (optionally "host:port") for nodes with
        // no nodelist/binkp_zone entry — mirrors scripts/freq_getfile.php,
        // which auto-detects which kind of address it was given.
        if (\BinktermPHP\Freq\FreqAddress::isFtnAddress($node)) {
            $address = str_contains($node, '@') ? explode('@', $node, 2)[0] : $node;
        } else {
            [$hostPart] = \BinktermPHP\Freq\FreqAddress::splitHostPort($node);
            if ($hostPart === '') {
                http_response_code(422);
                apiError('errors.freq.invalid_address', apiLocalizedText('errors.freq.invalid_address', 'Invalid FTN address or hostname', $user));
                return;
            }
            $address = $node;
        }

        $db = Database::getInstance()->getPdo();
        $tracker = new \BinktermPHP\Freq\FreqRequestTracker($db);

        $maxConcurrent = (int)Config::env('FREQ_MAX_CONCURRENT_PER_USER', 2);
        if ($tracker->countPendingForUser($userId) >= $maxConcurrent) {
            http_response_code(429);
            apiError('errors.freq.concurrency_limit', apiLocalizedText('errors.freq.concurrency_limit', 'You already have the maximum number of file requests in progress', $user, ['max' => $maxConcurrent]));
            return;
        }

        $requestId = $tracker->recordRequest($address, [$filename], $userId, $mode);

        ActivityTracker::track($userId, ActivityTracker::TYPE_FREQ_REQUEST, $requestId, $address, ['filename' => $filename, 'mode' => $mode]);

        try {
            $client = new \BinktermPHP\Admin\AdminDaemonClient();
            $client->freqRequest($address, [$filename], $mode, $requestId, (string)$user['username'], $password);
        } catch (\Exception $e) {
            // The row is already recorded as pending; the scheduler's retry
            // loop will pick it up on its next pass even if the immediate
            // spawn failed (e.g. admin daemon briefly unavailable).
        }

        $row = $tracker->find($requestId);
        echo json_encode([
            'success' => true,
            'request' => $row,
        ]);
    });

    SimpleRouter::get('/freq/requests', function() {
        header('Content-Type: application/json');

        $user = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id']);
        $isAdmin = !empty($user['is_admin']);

        if (!\BinktermPHP\Freq\FreqWebAccess::isEnabledFor($isAdmin)) {
            http_response_code(404);
            apiError('errors.freq.feature_disabled', apiLocalizedText('errors.freq.feature_disabled', 'File requests are disabled', $user));
            return;
        }

        $db = Database::getInstance()->getPdo();

        if ($isAdmin && !empty($_GET['all'])) {
            $stmt = $db->query("
                SELECT fr.*, u.username
                FROM freq_requests_outbound fr
                LEFT JOIN users u ON u.id = fr.user_id
                ORDER BY fr.created_at DESC LIMIT 200
            ");
        } else {
            $stmt = $db->prepare("SELECT * FROM freq_requests_outbound WHERE user_id = ? ORDER BY created_at DESC LIMIT 200");
            $stmt->execute([$userId]);
        }

        echo json_encode([
            'requests' => $stmt->fetchAll(\PDO::FETCH_ASSOC),
        ]);
    });

    SimpleRouter::get('/freq/requests/{id}', function($id) {
        header('Content-Type: application/json');

        $user = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id']);
        $isAdmin = !empty($user['is_admin']);

        if (!\BinktermPHP\Freq\FreqWebAccess::isEnabledFor($isAdmin)) {
            http_response_code(404);
            apiError('errors.freq.feature_disabled', apiLocalizedText('errors.freq.feature_disabled', 'File requests are disabled', $user));
            return;
        }

        $db = Database::getInstance()->getPdo();
        $tracker = new \BinktermPHP\Freq\FreqRequestTracker($db);
        $row = $tracker->find((int)$id);

        if (!$row || (!$isAdmin && (int)$row['user_id'] !== $userId)) {
            http_response_code(404);
            apiError('errors.freq.not_found', apiLocalizedText('errors.freq.not_found', 'File request not found', $user));
            return;
        }

        echo json_encode(['request' => $row]);
    })->where(['id' => '[0-9]+']);

    SimpleRouter::delete('/freq/requests/{id}', function($id) {
        header('Content-Type: application/json');

        $user = RouteHelper::requireAuth();
        $userId = (int)($user['user_id'] ?? $user['id']);
        $isAdmin = !empty($user['is_admin']);

        if (!\BinktermPHP\Freq\FreqWebAccess::isEnabledFor($isAdmin)) {
            http_response_code(404);
            apiError('errors.freq.feature_disabled', apiLocalizedText('errors.freq.feature_disabled', 'File requests are disabled', $user));
            return;
        }

        $db = Database::getInstance()->getPdo();
        $tracker = new \BinktermPHP\Freq\FreqRequestTracker($db);
        $row = $tracker->find((int)$id);

        if (!$row || (!$isAdmin && (int)$row['user_id'] !== $userId)) {
            http_response_code(404);
            apiError('errors.freq.not_found', apiLocalizedText('errors.freq.not_found', 'File request not found', $user));
            return;
        }

        // Deleting the tracking row does not touch the routed response file
        // (if any) — that stays in the user's private file area, managed
        // through Files like any other file.
        $tracker->delete((int)$id);

        echo json_encode(['success' => true]);
    })->where(['id' => '[0-9]+']);

    /**
     * GET /api/meshcore/node/{id}/qr.svg
     *
     * Returns an SVG QR code encoding the MeshCore contact-add deep-link for the node.
     */
    SimpleRouter::get('/meshcore/node/{id}/qr.svg', function($id) {
        if (!\BinktermPHP\BbsConfig::isFeatureEnabled('meshcore')) {
            http_response_code(404);
            echo 'Not found';
            return;
        }
        $service = new \BinktermPHP\PacketBbs\PacketBbsNodeService();
        $node = $service->getNodeById((int)$id);
        if (!$node) {
            http_response_code(404);
            echo 'Not found';
            return;
        }
        header('Content-Type: image/svg+xml');
        header('Cache-Control: public, max-age=3600');
        $handle = $node['handle'] ?? $node['node_id'];
        $publicKey = $node['public_key'] ?? $node['node_id'];
        echo $service->getQrCodeSvg((string)$handle, (string)$publicKey);
    })->where(['id' => '[0-9]+']);

    // Owner-scoped ANSI avatar routes. Loaded here so they inherit /api
    // and the router group that is active while this closure runs.
    require __DIR__ . '/avatar-routes.php';

});
