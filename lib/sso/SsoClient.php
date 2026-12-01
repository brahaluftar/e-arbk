<?php

declare(strict_types=1);

/*
 * Prishtina SSO client — one file, PHP 8.1+, needs only curl, openssl and json.
 * Copy this file into the app (keep the version line) and see client/README.md.
 *
 *   $sso = new PrishtinaSso\Client([...settings...]);
 *   header('Location: ' . $sso->loginUrl('/where/to/return'));             // login
 *   $result = $sso->handleCallback($_GET);                                    // on the redirect_uri page
 *   header('Location: ' . $sso->logoutUrl($result['id_token']));              // logout everywhere
 *   $ended = $sso->verifyLogoutToken($_POST['logout_token']);                 // back-channel logout endpoint
 *
 * Version: 1.1.0 (2026-11-30) — adds verifyProvisioningToken() for user management from the SSO admin
 */

namespace PrishtinaSso;

final class SsoException extends \RuntimeException
{
    /** @param string $reason machine-readable: state, login_required, interaction_required, token, id_token, config, network, denied */
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}

final class Client
{
    public const VERSION = '1.1.0';
    private const SESSION_KEY = '_prishtina_sso_pending';
    private const LEEWAY = 120;

    private array $cfg;

    /**
     * Settings:
     *  issuer                   https://sso.kryeqyteti.net (or issuers: ['app.host' => 'https://sso…'] chosen by HTTP_HOST)
     *  client_id, client_secret
     *  redirect_uri             e.g. https://harta.kryeqyteti.net/sso_callback.php (or redirect_uris by host)
     *  post_logout_redirect_uri e.g. https://harta.kryeqyteti.net/            (or by host)
     *  cache_dir                writable folder for discovery/JWKS cache and ended sessions (outside the web root)
     *  acr_values               'mfa' to require the e-mail code (e-Aplikimet), else omit
     *  allow_http               only for local tests
     *  timeout                  HTTP seconds (default 8)
     */
    public function __construct(array $settings)
    {
        foreach (['client_id', 'client_secret', 'cache_dir'] as $k) {
            if (empty($settings[$k])) {
                throw new SsoException('config', "SSO setting {$k} is missing");
            }
        }
        $this->cfg = $settings + ['timeout' => 8, 'allow_http' => false, 'acr_values' => null];
    }

    public function issuer(): string
    {
        return $this->byHost('issuer', 'issuers');
    }

    /** Starts a login: remember state/nonce/PKCE in the PHP session and return the URL to redirect to. */
    public function loginUrl(string $returnTo = '/', array $options = []): string
    {
        $this->requireSession();
        $state = $this->random(24);
        $verifier = $this->random(48);
        $nonce = $this->random(24);
        $pending = is_array($_SESSION[self::SESSION_KEY] ?? null) ? $_SESSION[self::SESSION_KEY] : [];
        $pending = array_slice($pending, -4, null, true); // a few parallel tabs, not unbounded
        $pending[$state] = ['verifier' => $verifier, 'nonce' => $nonce, 'return_to' => $this->safeReturn($returnTo), 'at' => time(),
            'max_age' => $options['max_age'] ?? null, 'acr' => $options['acr_values'] ?? $this->cfg['acr_values']];
        $_SESSION[self::SESSION_KEY] = $pending;
        $params = [
            'response_type' => 'code',
            'client_id' => $this->cfg['client_id'],
            'redirect_uri' => $this->redirectUri(),
            'scope' => 'openid email profile',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $this->b64(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ];
        foreach (['prompt', 'max_age', 'login_hint'] as $k) {
            if (isset($options[$k]) && $options[$k] !== '') {
                $params[$k] = (string) $options[$k];
            }
        }
        $acr = $options['acr_values'] ?? $this->cfg['acr_values'];
        if ($acr) {
            $params['acr_values'] = $acr;
        }
        return $this->discovery()['authorization_endpoint'] . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Completes the login on the redirect_uri page. Returns
     * ['claims' => [...], 'id_token' => '...', 'return_to' => '/…', 'sid' => '…'].
     * Throws SsoException (reason login_required / interaction_required when prompt=none could not sign in silently).
     */
    public function handleCallback(array $query): array
    {
        $this->requireSession();
        $state = (string) ($query['state'] ?? '');
        $pending = $_SESSION[self::SESSION_KEY][$state] ?? null;
        unset($_SESSION[self::SESSION_KEY][$state]);
        if (!is_array($pending) || time() - (int) $pending['at'] > 900) {
            throw new SsoException('state', 'The login took too long or was started in another browser. Please try again.');
        }
        if (isset($query['iss']) && $query['iss'] !== $this->issuer()) {
            throw new SsoException('state', 'Unexpected issuer in the response.');
        }
        if (isset($query['error'])) {
            $error = (string) $query['error'];
            throw new SsoException(in_array($error, ['login_required', 'interaction_required'], true) ? $error : 'denied', 'SSO: ' . $error);
        }
        $code = (string) ($query['code'] ?? '');
        if ($code === '') {
            throw new SsoException('state', 'The response has no code.');
        }
        $token = $this->post($this->discovery()['token_endpoint'], [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
            'code_verifier' => $pending['verifier'],
        ]);
        $idToken = (string) ($token['id_token'] ?? '');
        $claims = $this->verifyJwt($idToken);
        $now = time();
        $ok = ($claims['iss'] ?? '') === $this->issuer()
            && ($claims['aud'] ?? '') === $this->cfg['client_id']
            && (int) ($claims['exp'] ?? 0) > $now - self::LEEWAY
            && (int) ($claims['iat'] ?? 0) < $now + self::LEEWAY
            && hash_equals((string) $pending['nonce'], (string) ($claims['nonce'] ?? ''))
            && is_string($claims['sub'] ?? null) && $claims['sub'] !== '';
        if (!$ok) {
            throw new SsoException('id_token', 'The ID token failed validation.');
        }
        if ($pending['acr'] === 'mfa' && (($claims['acr'] ?? '') !== 'mfa' || !in_array('otp', (array) ($claims['amr'] ?? []), true))) {
            throw new SsoException('id_token', 'The login did not include the e-mail code.');
        }
        if ($pending['max_age'] !== null && $now - (int) ($claims['auth_time'] ?? 0) > (int) $pending['max_age'] + self::LEEWAY) {
            throw new SsoException('id_token', 'The login is older than requested.');
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        return ['claims' => $claims, 'id_token' => $idToken, 'return_to' => (string) $pending['return_to'], 'sid' => (string) ($claims['sid'] ?? '')];
    }

    /** RP-initiated logout (ends the SSO session and every app's session). Navigate to it with GET. */
    public function logoutUrl(?string $idTokenHint = null, ?string $state = null): string
    {
        $params = ['client_id' => $this->cfg['client_id'], 'post_logout_redirect_uri' => $this->byHost('post_logout_redirect_uri', 'post_logout_redirect_uris')];
        if ($idTokenHint) {
            $params['id_token_hint'] = $idTokenHint;
        }
        if ($state) {
            $params['state'] = $state;
        }
        return $this->discovery()['end_session_endpoint'] . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Back-channel logout: validates the logout_token POSTed by the SSO and records the ended session.
     * Returns ['sid' => …, 'sub' => …] or null when the token is not valid (answer HTTP 400 then).
     */
    public function verifyLogoutToken(string $jwt): ?array
    {
        try {
            $c = $this->verifyJwt($jwt);
        } catch (SsoException) {
            return null;
        }
        $now = time();
        $valid = ($c['iss'] ?? '') === $this->issuer() && ($c['aud'] ?? '') === $this->cfg['client_id']
            && (int) ($c['iat'] ?? 0) > $now - 300 && (int) ($c['iat'] ?? 0) < $now + self::LEEWAY
            && isset($c['events']['http://schemas.openid.net/event/backchannel-logout']) && !isset($c['nonce'])
            && is_string($c['sid'] ?? null) && $c['sid'] !== '' && is_string($c['jti'] ?? null);
        if (!$valid || !$this->rememberJti((string) $c['jti'])) {
            return null;
        }
        $this->markEnded((string) $c['sid']);
        return ['sid' => (string) $c['sid'], 'sub' => (string) ($c['sub'] ?? '')];
    }

    /**
     * User management from the SSO admin: validates a provisioning token (RS256 from the SSO, for this client,
     * at most 60 seconds old, single use). Returns ['op' => …, 'data' => [...], 'actor' => e-mail] or null.
     */
    public function verifyProvisioningToken(string $jwt): ?array
    {
        try {
            $c = $this->verifyJwt($jwt);
        } catch (SsoException) {
            return null;
        }
        $now = time();
        $valid = ($c['iss'] ?? '') === $this->issuer() && ($c['aud'] ?? '') === $this->cfg['client_id']
            && ($c['typ'] ?? '') === 'provision' && (int) ($c['exp'] ?? 0) > $now && (int) ($c['iat'] ?? 0) > $now - 120
            && is_string($c['op'] ?? null) && is_array($c['data'] ?? null) && is_string($c['jti'] ?? null);
        if (!$valid || !$this->rememberJti('p:' . $c['jti'])) {
            return null;
        }
        return ['op' => (string) $c['op'], 'data' => $c['data'], 'actor' => (string) ($c['actor'] ?? '')];
    }

    /** True when the SSO told us (back-channel) that this sid has ended: log the local session out. */
    public function sessionEnded(string $sid): bool
    {
        return $sid !== '' && is_file($this->dir('ended') . '/' . hash('sha256', $sid));
    }

    // ---- internals ----

    private function markEnded(string $sid): void
    {
        $dir = $this->dir('ended');
        @touch($dir . '/' . hash('sha256', $sid));
        if (random_int(1, 50) === 1) { // occasional clean-up of entries older than 31 days
            foreach (glob($dir . '/*') ?: [] as $f) {
                if (filemtime($f) < time() - 31 * 86400) {
                    @unlink($f);
                }
            }
        }
    }

    private function rememberJti(string $jti): bool
    {
        $f = $this->dir('jti') . '/' . hash('sha256', $jti);
        if (is_file($f)) {
            return false;
        }
        @touch($f);
        foreach (random_int(1, 50) === 1 ? (glob(dirname($f) . '/*') ?: []) : [] as $old) {
            if (filemtime($old) < time() - 86400) {
                @unlink($old);
            }
        }
        return true;
    }

    private function discovery(): array
    {
        $issuer = $this->issuer();
        $doc = $this->cached('discovery-' . hash('sha256', $issuer), 3600, fn () => $this->get($issuer . '/.well-known/openid-configuration'));
        if (($doc['issuer'] ?? '') !== $issuer) {
            throw new SsoException('config', 'The SSO discovery document has a different issuer.');
        }
        return $doc;
    }

    private function verifyJwt(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new SsoException('id_token', 'Malformed token.');
        }
        $header = json_decode((string) $this->unb64($parts[0]), true);
        $claims = json_decode((string) $this->unb64($parts[1]), true);
        $sig = $this->unb64($parts[2]);
        if (!is_array($header) || !is_array($claims) || $sig === null || ($header['alg'] ?? '') !== 'RS256') {
            throw new SsoException('id_token', 'Unsupported token.');
        }
        $kid = (string) ($header['kid'] ?? '');
        $key = $this->key($kid, false) ?? $this->key($kid, true);
        if ($key === null || openssl_verify($parts[0] . '.' . $parts[1], $sig, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new SsoException('id_token', 'Token signature is not valid.');
        }
        return $claims;
    }

    private function key(string $kid, bool $refresh): ?\OpenSSLAsymmetricKey
    {
        $name = 'jwks-' . hash('sha256', $this->issuer());
        if ($refresh) {
            // unknown kid: fetch again, but at most every 5 minutes
            $marker = $this->dir('cache') . '/' . $name . '.refreshed';
            if (is_file($marker) && filemtime($marker) > time() - 300) {
                return null;
            }
            @touch($marker);
            @unlink($this->dir('cache') . '/' . $name . '.json');
        }
        $jwks = $this->cached($name, 3600, fn () => $this->get($this->discovery()['jwks_uri']));
        foreach ((array) ($jwks['keys'] ?? []) as $jwk) {
            if (($jwk['kid'] ?? '') === $kid && ($jwk['kty'] ?? '') === 'RSA') {
                $key = openssl_pkey_get_public($this->pem((string) $jwk['n'], (string) $jwk['e']));
                return $key === false ? null : $key;
            }
        }
        return null;
    }

    /** RSA public key PEM (SubjectPublicKeyInfo) from JWK n/e. */
    private function pem(string $n, string $e): string
    {
        $int = function (string $b): string {
            $b = ltrim($b, "\x00");
            if ($b === '' || ord($b[0]) > 0x7f) {
                $b = "\x00" . $b;
            }
            return "\x02" . $this->derLen(strlen($b)) . $b;
        };
        $rsa = $int((string) $this->unb64($n)) . $int((string) $this->unb64($e));
        $rsa = "\x30" . $this->derLen(strlen($rsa)) . $rsa;
        $bits = "\x03" . $this->derLen(strlen($rsa) + 1) . "\x00" . $rsa;
        $alg = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $spki = "\x30" . $this->derLen(strlen($alg . $bits)) . $alg . $bits;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private function derLen(int $len): string
    {
        if ($len < 0x80) {
            return chr($len);
        }
        $bytes = ltrim(pack('N', $len), "\x00");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private function cached(string $name, int $ttl, callable $fetch): array
    {
        $file = $this->dir('cache') . '/' . $name . '.json';
        if (is_file($file) && filemtime($file) > time() - $ttl) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data)) {
                return $data;
            }
        }
        $data = $fetch();
        $tmp = $file . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, json_encode($data));
        rename($tmp, $file);
        return $data;
    }

    private function get(string $url): array
    {
        return $this->http($url, null);
    }

    private function post(string $url, array $fields): array
    {
        return $this->http($url, $fields);
    }

    private function http(string $url, ?array $fields): array
    {
        if (!str_starts_with($url, 'https://') && !$this->cfg['allow_http']) {
            throw new SsoException('config', 'The SSO must be reached over https.');
        }
        $ch = curl_init($url);
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => (int) $this->cfg['timeout'], CURLOPT_CONNECTTIMEOUT => 4,
                 CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_FOLLOWLOCATION => false];
        if ($fields !== null) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($fields);
            $opts[CURLOPT_HTTPHEADER][] = 'Authorization: Basic ' . base64_encode(rawurlencode($this->cfg['client_id']) . ':' . rawurlencode($this->cfg['client_secret']));
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($raw === false) {
            throw new SsoException('network', 'The SSO did not answer.');
        }
        $data = json_decode((string) $raw, true);
        if ($status !== 200 || !is_array($data)) {
            throw new SsoException('token', 'The SSO refused the request (' . $status . ' ' . (is_array($data) ? (string) ($data['error'] ?? '') : '') . ').');
        }
        return $data;
    }

    private function byHost(string $single, string $map): string
    {
        if (!empty($this->cfg[$map]) && is_array($this->cfg[$map])) {
            $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
            $value = $this->cfg[$map][$host] ?? reset($this->cfg[$map]);
        } else {
            $value = $this->cfg[$single] ?? '';
        }
        if (!is_string($value) || $value === '') {
            throw new SsoException('config', "SSO setting {$single} is missing");
        }
        return $single === 'issuer' ? rtrim($value, '/') : $value;
    }

    private function redirectUri(): string
    {
        return $this->byHost('redirect_uri', 'redirect_uris');
    }

    private function safeReturn(string $to): string
    {
        return (str_starts_with($to, '/') && !str_starts_with($to, '//') && !str_contains($to, '\\')) ? $to : '/';
    }

    private function dir(string $sub): string
    {
        $dir = rtrim((string) $this->cfg['cache_dir'], '/') . '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new SsoException('config', 'SSO cache_dir is not writable.');
        }
        return $dir;
    }

    private function requireSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
            throw new SsoException('config', 'Start the PHP session before using the SSO client.');
        }
        if (!isset($_SESSION)) {
            $_SESSION = [];
        }
    }

    private function random(int $bytes): string
    {
        return $this->b64(random_bytes($bytes));
    }

    private function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function unb64(string $data): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]*$/', $data)) {
            return null;
        }
        $d = base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4), true);
        return $d === false ? null : $d;
    }
}
