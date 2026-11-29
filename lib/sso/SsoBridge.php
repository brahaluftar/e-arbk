<?php

declare(strict_types=1);

/*
 * Small helper around SsoClient.php for apps without a framework. Copy next to SsoClient.php.
 * The app defines SSO_BRIDGE_CONFIG (path of its private settings file, returning an array) before using it.
 * Settings: SSO_MODE off|dual|only, SSO_ISSUER | SSO_ISSUERS (by host), SSO_CLIENT_ID, SSO_CLIENT_SECRET,
 * SSO_REDIRECT_URI | SSO_REDIRECT_URIS, SSO_POST_LOGOUT | SSO_POST_LOGOUTS, SSO_CACHE_DIR, SSO_ACR ('mfa' or empty).
 *
 * Version: 1.0.0 (2026-11-29)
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
        return new PrishtinaSso\Client($cfg);
    }

    /** URL that starts the SSO login and comes back to $returnTo (a local path). */
    public static function loginUrl(string $returnTo = '/', array $options = []): string
    {
        return self::client()->loginUrl($returnTo, $options);
    }

    /** After the app has started its own session for the user: remember the SSO session for logout and back-channel. */
    public static function remember(array $result): void
    {
        $_SESSION['_sso'] = ['sid' => (string) $result['sid'], 'id_token' => (string) $result['id_token'], 'sub' => (string) ($result['claims']['sub'] ?? '')];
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
            return self::client()->logoutUrl($idToken);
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
        $ok = self::client()->verifyLogoutToken((string) ($_POST['logout_token'] ?? '')) !== null;
        http_response_code($ok ? 200 : 400);
        exit;
    }

    /** Plain-Albanian text for a failed SSO login. */
    public static function errorText(string $reason): string
    {
        return match ($reason) {
            'no_account' => 'Llogaria juaj e Prishtinës nuk është e lidhur me këtë aplikacion. Kërkojini administratorit qasje.',
            'inactive' => 'Llogaria juaj në këtë aplikacion nuk është aktive. Kontaktoni administratorin.',
            'state' => 'Hyrja zgjati shumë ose u hap në një dritare tjetër. Provoni përsëri.',
            default => 'Hyrja me llogarinë e Prishtinës nuk u krye. Provoni përsëri ose hyni me fjalëkalimin e aplikacionit.',
        };
    }
}
