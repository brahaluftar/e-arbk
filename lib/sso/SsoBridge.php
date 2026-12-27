<?php

declare(strict_types=1);

/*
 * Small helper around SsoClient.php for apps without a framework. Copy next to SsoClient.php.
 * The app defines SSO_BRIDGE_CONFIG (path of its private settings file, returning an array) before using it.
 * Settings: SSO_MODE off|dual|only, SSO_ISSUER | SSO_ISSUERS (by host), SSO_CLIENT_ID, SSO_CLIENT_SECRET,
 * SSO_REDIRECT_URI | SSO_REDIRECT_URIS, SSO_POST_LOGOUT | SSO_POST_LOGOUTS, SSO_CACHE_DIR, SSO_ACR ('mfa' or empty).
 *
 * Version: 1.1.0 (2026-11-30) — adds provision()
 * Version: 1.2.0-arbk (2026-12-27) — adds signupClient()/signupLoginUrl() (SSO_SIGNUP_ISSUER) for business self-registration
 */

final class SsoBridge
{
    private static ?array $settings = null;

    public static function settings(): array
    {
        if (self::$settings === null) {
            $file = defined('SSO_BRIDGE_CONFIG') ? (string) constant('SSO_BRIDGE_CONFIG') : '';
            $file = getenv('SSO_BRIDGE_CONFIG') ?: $file;
            $s = ($file !== '' && is_readable($file)) ? (require $file) : [];
            $s = is_array($s) ? $s : [];
            $s['SSO_MODE'] = in_array($s['SSO_MODE'] ?? 'off', ['off', 'dual', 'only'], true) ? ($s['SSO_MODE'] ?? 'off') : 'off';
            self::$settings = $s;
        }
        return self::$settings;
    }

    public static function mode(): string
    {
        return self::settings()['SSO_MODE'];
    }

    public static function on(): bool
    {
        return self::mode() !== 'off';
    }

    public static function only(): bool
    {
        return self::mode() === 'only';
    }

    public static function client(): PrishtinaSso\Client
    {
        return new PrishtinaSso\Client(self::clientConfig());
    }

    /** The client configuration from the settings file. */
    private static function clientConfig(): array
    {
        $s = self::settings();
        $cfg = ['client_id' => (string) ($s['SSO_CLIENT_ID'] ?? ''), 'client_secret' => (string) ($s['SSO_CLIENT_SECRET'] ?? ''),
            'cache_dir' => (string) ($s['SSO_CACHE_DIR'] ?? ''), 'allow_http' => !empty($s['SSO_ALLOW_HTTP']),
            'acr_values' => !empty($s['SSO_ACR']) ? (string) $s['SSO_ACR'] : null];
        foreach (['issuer' => 'SSO_ISSUER', 'issuers' => 'SSO_ISSUERS', 'redirect_uri' => 'SSO_REDIRECT_URI', 'redirect_uris' => 'SSO_REDIRECT_URIS',
                  'post_logout_redirect_uri' => 'SSO_POST_LOGOUT', 'post_logout_redirect_uris' => 'SSO_POST_LOGOUTS'] as $k => $key) {
            if (isset($s[$key])) {
                $cfg[$k] = $s[$key];
            }
        }
        return $cfg;
    }

    /**
     * Client on the public SSO host where people (businesses) may create their own account: SSO_SIGNUP_ISSUER
     * (e.g. https://sso.prishtinaonline.com). Same client id, secret and redirect URI. Without the setting: client().
     */
    public static function signupClient(): PrishtinaSso\Client
    {
        $s = self::settings();
        $issuer = trim((string) ($s['SSO_SIGNUP_ISSUER'] ?? ''));
        if ($issuer === '') {
            return self::client();
        }
        $cfg = self::clientConfig();
        unset($cfg['issuers']);
        $cfg['issuer'] = $issuer;
        return new PrishtinaSso\Client($cfg);
    }

    /** URL that starts the SSO login and comes back to $returnTo (a local path). */
    public static function loginUrl(string $returnTo = '/', array $options = []): string
    {
        return self::client()->loginUrl($returnTo, $options);
    }

    /** Login (or, with ['prompt' => 'create'], sign-up) on the public SSO host; the callback then uses the same issuer. */
    public static function signupLoginUrl(string $returnTo = '/', array $options = []): string
    {
        $url = self::signupClient()->loginUrl($returnTo, $options);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $states = is_array($_SESSION['_sso_signup'] ?? null) ? $_SESSION['_sso_signup'] : [];
        $states[(string) ($query['state'] ?? '')] = time();
        $_SESSION['_sso_signup'] = array_slice($states, -5, null, true);
        return $url;
    }

    /** True when the callback with this state belongs to a login started with signupLoginUrl(). */
    public static function isSignupState(string $state): bool
    {
        return $state !== '' && isset($_SESSION['_sso_signup'][$state]);
    }

    /** The client that must complete the callback for this state. */
    public static function callbackClient(string $state): PrishtinaSso\Client
    {
        return self::isSignupState($state) ? self::signupClient() : self::client();
    }

    /** After the app has started its own session for the user: remember the SSO session for logout and back-channel. */
    public static function remember(array $result, bool $signup = false): void
    {
        $_SESSION['_sso'] = ['sid' => (string) $result['sid'], 'id_token' => (string) $result['id_token'], 'sub' => (string) ($result['claims']['sub'] ?? ''), 'signup' => $signup];
    }

    /** True when the SSO reported (back-channel) that the SSO session behind this local session has ended. */
    public static function sessionEnded(): bool
    {
        $sid = (string) ($_SESSION['_sso']['sid'] ?? '');
        if ($sid === '' || !self::on()) {
            return false;
        }
        try {
            return self::client()->sessionEnded($sid);
        } catch (Throwable $e) {
            error_log('sso bridge: ' . $e->getMessage());
            return false;
        }
    }

    /** Where to go after the local logout: the SSO logout (ends every app) when this was an SSO login, else null. */
    public static function logoutUrl(?string $idToken): ?string
    {
        if ($idToken === null || $idToken === '' || !self::on()) {
            return null;
        }
        try {
            return (!empty($_SESSION['_sso']['signup']) ? self::signupClient() : self::client())->logoutUrl($idToken);
        } catch (Throwable $e) {
            error_log('sso bridge logout: ' . $e->getMessage());
            return null;
        }
    }

    /** POST endpoint for back-channel logout (no session, no CSRF). */
    public static function backchannel(): never
    {
        header('Cache-Control: no-store');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !self::on()) {
            http_response_code(405);
            exit;
        }
        $token = (string) ($_POST['logout_token'] ?? '');
        $ok = self::client()->verifyLogoutToken($token) !== null;
        if (!$ok && trim((string) (self::settings()['SSO_SIGNUP_ISSUER'] ?? '')) !== '') {
            $ok = self::signupClient()->verifyLogoutToken($token) !== null; // sessions started on the public host
        }
        http_response_code($ok ? 200 : 400);
        exit;
    }

    /**
     * Endpoint for user management from the SSO admin (POST token=…; no session, no CSRF). The app's handler gets
     * (op, data, actor) and returns an array; it may throw RuntimeException with a message for the administrator.
     */
    public static function provision(callable $handler): never
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $answer = static function (int $status, array $body): never {
            http_response_code($status);
            echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        };
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !self::on()) {
            $answer(405, ['ok' => false, 'error' => 'method']);
        }
        $request = self::client()->verifyProvisioningToken((string) ($_POST['token'] ?? ''));
        if ($request === null) {
            $answer(401, ['ok' => false, 'error' => 'token']);
        }
        try {
            $answer(200, ['ok' => true] + (array) $handler($request['op'], $request['data'], $request['actor']));
        } catch (RuntimeException $e) {
            $answer(400, ['ok' => false, 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            error_log('sso provision: ' . $e->getMessage());
            $answer(500, ['ok' => false, 'error' => 'Gabim në aplikacion.']);
        }
    }

    /** A random, unusable password hash for local accounts that only log in through the SSO. */
    public static function unusablePasswordHash(): string
    {
        return password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
    }

    /** Plain-Albanian text for a failed SSO login. */
    public static function errorText(string $reason): string
    {
        return match ($reason) {
            'no_account' => 'Llogaria juaj e Prishtinës nuk është e lidhur me këtë aplikacion. Kërkojini administratorit qasje.',
            'loop' => 'Hyrja me llogarinë e Prishtinës nuk u krye: shërbimi SSO na ktheu disa herë pa ju futur. Hyni me fjalëkalim, ose provoni përsëri më vonë.',
            'inactive' => 'Llogaria juaj në këtë aplikacion nuk është aktive. Kontaktoni administratorin.',
            'state' => 'Hyrja zgjati shumë ose u hap në një dritare tjetër. Provoni përsëri.',
            default => 'Hyrja me llogarinë e Prishtinës nuk u krye. Provoni përsëri ose hyni me fjalëkalimin e aplikacionit.',
        };
    }
}
