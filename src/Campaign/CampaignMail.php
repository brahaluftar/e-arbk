<?php
declare(strict_types=1);

namespace App\Campaign;

use RuntimeException;

/** Builds the campaign e-mail (HTML) for one address and the businesses it covers. */
final class CampaignMail
{
    public function __construct(private string $templateFile, private string $appUrl) {}

    /** @param list<array{name:string,nrbiz:string}> $businesses */
    public function render(array $businesses, string $token): string
    {
        if (!is_file($this->templateFile)) throw new RuntimeException('Campaign e-mail template is missing.');
        $greetingName = count($businesses) === 1 ? $businesses[0]['name'] : (count($businesses) > 1 ? 'bizneseve tuaja' : 'biznesit tuaj');
        $link = $this->link($token);
        $notMineLink = $link . '&a=notmine';
        $unsubscribeLink = $link . '&a=unsubscribe';
        $render = static function (string $__file, array $__vars): void { extract($__vars, EXTR_SKIP); require $__file; };
        ob_start();
        try { $render($this->templateFile, compact('greetingName', 'businesses', 'link', 'notMineLink', 'unsubscribeLink')); }
        catch (\Throwable $e) { ob_end_clean(); throw $e; }
        return (string) ob_get_clean();
    }

    public function link(string $token): string
    {
        return rtrim($this->appUrl, '/') . '/urim.php?t=' . rawurlencode($token);
    }

    /** A new link token: 43 URL-safe characters; only its SHA-256 is stored. @return array{token:string,hash:string} */
    public static function newToken(): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        return ['token' => $token, 'hash' => hash('sha256', $token)];
    }

    public static function isToken(string $token): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{43}\z/', $token) === 1;
    }
}
