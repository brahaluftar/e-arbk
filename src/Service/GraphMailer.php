<?php
declare(strict_types=1);

namespace App\Service;

use App\Support\Config;
use Closure;
use RuntimeException;

/** Sends HTML email through Microsoft Graph with an app-only (client credentials) token. */
final class GraphMailer
{
    private ?string $accessToken = null;
    private int $tokenExpiresAt = 0;

    /** @param Closure(string,string,array<string,string>,string,int):array{int,string}|null $transport */
    public function __construct(private Config $config, private ?Closure $transport = null) {}

    public function sendPasswordReset(string $email, string $name, string $resetUrl): void
    {
        $greeting = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeUrl = htmlspecialchars($resetUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $this->sendHtml($email, 'Rivendosja e fjalëkalimit - Tarifat e bizneseve',
            '<p>Përshëndetje ' . $greeting . ',</p><p>Kërkuat të rivendosni fjalëkalimin. Përdorni lidhjen më poshtë brenda afatit të vlefshmërisë:</p><p><a href="' . $safeUrl . '">Rivendos fjalëkalimin</a></p><p>Nëse nuk e keni kërkuar këtë, mund ta shpërfillni këtë mesazh.</p>');
    }

    public function sendHtml(string $email, string $subject, string $html): void
    {
        $sender = $this->config->string('GRAPH_SENDER_MAILBOX');
        $baseUrl = rtrim($this->config->string('GRAPH_BASE_URL'), '/');
        if (filter_var($sender, FILTER_VALIDATE_EMAIL) === false || filter_var($email, FILTER_VALIDATE_EMAIL) === false) throw new RuntimeException('Microsoft Graph mail configuration or recipient is invalid.');
        if (parse_url($baseUrl, PHP_URL_SCHEME) !== 'https' || strtolower((string) parse_url($baseUrl, PHP_URL_HOST)) !== 'graph.microsoft.com') throw new RuntimeException('Microsoft Graph mail configuration is invalid.');
        $token = $this->token();
        $payload = ['message' => ['subject' => $subject, 'body' => ['contentType' => 'HTML', 'content' => $html], 'toRecipients' => [['emailAddress' => ['address' => $email]]]], 'saveToSentItems' => false];
        [$status] = $this->request('POST', $baseUrl . '/users/' . rawurlencode($sender) . '/sendMail', ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'], json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $this->timeout());
        if ($status < 200 || $status >= 300) throw new RuntimeException('Microsoft Graph sendMail failed (HTTP ' . $status . ').');
    }

    /**
     * Campaign e-mail: from a chosen mailbox, with custom X- headers and inline images (cid:<contentId>).
     * @param array<string,string> $headers @param list<array{name:string,contentType:string,contentId:string,bytes:string}> $inline
     */
    public function sendMessage(string $from, string $to, string $subject, string $html, array $headers = [], array $inline = []): void
    {
        $baseUrl = $this->baseUrl();
        if (filter_var($from, FILTER_VALIDATE_EMAIL) === false || filter_var($to, FILTER_VALIDATE_EMAIL) === false) throw new RuntimeException('Sender or recipient is invalid.');
        $message = ['subject' => $subject, 'body' => ['contentType' => 'HTML', 'content' => $html], 'toRecipients' => [['emailAddress' => ['address' => $to]]]];
        foreach ($headers as $name => $value) {
            if (preg_match('/\AX-[A-Za-z0-9-]{1,60}\z/', $name) !== 1) throw new RuntimeException('Only X- headers can be added.');
            $message['internetMessageHeaders'][] = ['name' => $name, 'value' => $value];
        }
        foreach ($inline as $file) {
            $message['attachments'][] = ['@odata.type' => '#microsoft.graph.fileAttachment', 'name' => $file['name'], 'contentType' => $file['contentType'], 'contentId' => $file['contentId'], 'isInline' => true, 'contentBytes' => base64_encode($file['bytes'])];
        }
        [$status, $body] = $this->request('POST', $baseUrl . '/users/' . rawurlencode($from) . '/sendMail', ['Authorization' => 'Bearer ' . $this->token(), 'Content-Type' => 'application/json'],
            json_encode(['message' => $message, 'saveToSentItems' => false], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $this->timeout());
        if ($status < 200 || $status >= 300) {
            $error = json_decode($body, true);
            throw new RuntimeException('Microsoft Graph sendMail failed (HTTP ' . $status . (is_array($error) && isset($error['error']['code']) ? ', ' . $error['error']['code'] : '') . ').');
        }
    }

    /** GET on Microsoft Graph (path after the version, e.g. "/users/x/messages"); returns [status, body]. @return array{int,string} */
    public function get(string $path): array
    {
        if (str_starts_with($path, 'https://')) {
            // @odata.nextLink pages: only on the Graph host
            if (strtolower((string) parse_url($path, PHP_URL_HOST)) !== 'graph.microsoft.com') throw new RuntimeException('Graph link is not on graph.microsoft.com.');
            $url = $path;
        } elseif (str_starts_with($path, '/')) {
            $url = $this->baseUrl() . $path;
        } else {
            throw new RuntimeException('Graph path must start with /.');
        }
        return $this->request('GET', $url, ['Authorization' => 'Bearer ' . $this->token()], '', $this->timeout());
    }

    private function baseUrl(): string
    {
        $baseUrl = rtrim($this->config->string('GRAPH_BASE_URL'), '/');
        if (parse_url($baseUrl, PHP_URL_SCHEME) !== 'https' || strtolower((string) parse_url($baseUrl, PHP_URL_HOST)) !== 'graph.microsoft.com') throw new RuntimeException('Microsoft Graph mail configuration is invalid.');
        return $baseUrl;
    }

    /** Client-credentials token, reused for the rest of the request (bulk invitations send many emails). */
    private function token(): string
    {
        if ($this->accessToken !== null && time() < $this->tokenExpiresAt) return $this->accessToken;
        $tenant = $this->config->string('GRAPH_TENANT_ID');
        $client = $this->config->string('GRAPH_CLIENT_ID');
        $secret = $this->config->string('GRAPH_CLIENT_SECRET');
        if ($tenant === '' || $client === '' || $secret === '') throw new RuntimeException('Microsoft Graph mail configuration is incomplete.');
        [$status, $body] = $this->request('POST', 'https://login.microsoftonline.com/' . rawurlencode($tenant) . '/oauth2/v2.0/token', ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['client_id' => $client, 'client_secret' => $secret, 'scope' => 'https://graph.microsoft.com/.default', 'grant_type' => 'client_credentials']), $this->timeout());
        if ($status < 200 || $status >= 300) throw new RuntimeException('Microsoft identity token request failed (HTTP ' . $status . ').');
        $data = json_decode($body, true);
        $token = is_array($data) && is_string($data['access_token'] ?? null) ? $data['access_token'] : '';
        if ($token === '') throw new RuntimeException('Microsoft identity response did not contain an access token.');
        $this->accessToken = $token;
        $this->tokenExpiresAt = time() + max(60, (int) (is_array($data) ? ($data['expires_in'] ?? 300) : 300)) - 60;
        return $token;
    }

    private function timeout(): int { return max(1, min(60, $this->config->int('GRAPH_TIMEOUT_SECONDS'))); }

    /** @param array<string,string> $headers @return array{int,string} */
    private function request(string $method, string $url, array $headers, string $body, int $timeout): array
    {
        if ($this->transport !== null) return ($this->transport)($method, $url, $headers, $body, $timeout);
        $headerLines = [];
        foreach ($headers as $name => $value) $headerLines[] = $name . ': ' . $value;
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headerLines),
            'content' => $body,
            'timeout' => $timeout,
            'ignore_errors' => true,
            'follow_location' => 0,
        ]]);
        $response = @file_get_contents($url, false, $context);
        $responseHeaders = $http_response_header ?? [];
        $status = 0;
        if (isset($responseHeaders[0]) && preg_match('/\s([0-9]{3})\s/', $responseHeaders[0], $match) === 1) $status = (int) $match[1];
        if ($response === false && $status === 0) throw new RuntimeException('Microsoft Graph request could not be completed.');
        return [$status, $response === false ? '' : $response];
    }
}
