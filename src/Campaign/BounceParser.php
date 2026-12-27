<?php
declare(strict_types=1);

namespace App\Campaign;

/** Reads a non-delivery report (raw MIME) and says which address bounced, how, and which campaign e-mail it was. */
final class BounceParser
{
    public const MARKER_HEADER = 'X-EARBK-Fushata';

    /** @return array{marker:?string,email:?string,kind:string,code:string}|null null when the message is not a bounce */
    public static function parse(string $mime): ?array
    {
        $text = str_replace("\r\n", "\n", $mime);
        $isReport = preg_match('#multipart/report|message/delivery-status#i', $text) === 1
            || preg_match('#^Subject:\s*(Undeliverable|Undelivered|Delivery Status Notification|Delivery has failed|Mail delivery failed|Returned mail|Failure Notice|Nuk u dorëzua|Unzustellbar)#mi', $text) === 1;
        if (!$isReport) return null;

        $code = null;
        if (preg_match('/^Status:\s*([245])\.(\d{1,3})\.(\d{1,3})/mi', $text, $m) === 1) {
            $code = "$m[1].$m[2].$m[3]";
        } elseif (preg_match('/\b(?:55\d|45\d)[ -]+(?:#)?([45])\.(\d{1,3})\.(\d{1,3})\b/', $text, $m) === 1 || preg_match('/#([45])\.(\d{1,3})\.(\d{1,3})\b/', $text, $m) === 1) {
            $code = "$m[1].$m[2].$m[3]";
        }
        if ($code === null || $code[0] === '2') return null; // delivered/relayed notices are not bounces

        $email = null;
        foreach (['Final-Recipient', 'Original-Recipient'] as $field) {
            if (preg_match('/^' . $field . ':\s*rfc822;\s*<?([^\s<>;]+@[^\s<>;]+)>?/mi', $text, $m) === 1) { $email = strtolower(trim($m[1])); break; }
        }
        $marker = preg_match('/^' . preg_quote(self::MARKER_HEADER, '/') . ':\s*([A-Za-z0-9-]{8,40})\s*$/mi', $text, $m) === 1 ? $m[1] : null;

        return ['marker' => $marker, 'email' => $email, 'kind' => $code[0] === '5' ? 'HARD' : 'SOFT', 'code' => $code];
    }
}
