<?php
declare(strict_types=1);

use App\Campaign\BounceParser;
use App\Campaign\CampaignMail;
use App\Campaign\CampaignSchedule;
use App\Service\GraphMailer;
use App\Support\Config;
use PHPUnit\Framework\TestCase;

final class CampaignTest extends TestCase
{
    private function campaign(array $over = []): array
    {
        return $over + ['status_code' => 'RUNNING', 'daily_limit' => 4000, 'per_minute' => 15, 'window_start_hour' => 8, 'window_end_hour' => 17,
            'send_dates' => '2026-12-30, 2027-01-05, 2027-01-06', 'send_weekdays_from' => '2027-01-08'];
    }

    private function at(string $local): DateTimeImmutable
    {
        return new DateTimeImmutable($local, new DateTimeZone(CampaignSchedule::TIMEZONE));
    }

    public function testSendsOnTheOwnersDatesInsideTheWindowAtTheMinuteRate(): void
    {
        $this->assertSame(15, CampaignSchedule::allowance($this->campaign(), $this->at('2026-12-30 10:00'), 0));
        $this->assertSame(15, CampaignSchedule::allowance($this->campaign(), $this->at('2027-01-05 08:00'), 0));
        $this->assertSame(15, CampaignSchedule::allowance($this->campaign(), $this->at('2027-01-08 16:59'), 0), 'weekday from 8 January');
    }

    public function testDoesNotSendOutsideTheDatesOrWindowOrWhenPaused(): void
    {
        $this->assertSame(0, CampaignSchedule::allowance($this->campaign(), $this->at('2027-01-07 10:00'), 0), '7 January is not a send day');
        $this->assertSame(0, CampaignSchedule::allowance($this->campaign(), $this->at('2027-01-09 10:00'), 0), 'Saturday');
        $this->assertSame(0, CampaignSchedule::allowance($this->campaign(), $this->at('2026-12-30 07:59'), 0));
        $this->assertSame(0, CampaignSchedule::allowance($this->campaign(), $this->at('2026-12-30 17:00'), 0));
        $this->assertSame(0, CampaignSchedule::allowance($this->campaign(['status_code' => 'PAUSED']), $this->at('2026-12-30 10:00'), 0));
    }

    public function testNeverExceedsTheDailyLimit(): void
    {
        $this->assertSame(5, CampaignSchedule::allowance($this->campaign(), $this->at('2026-12-30 10:00'), 3995));
        $this->assertSame(0, CampaignSchedule::allowance($this->campaign(), $this->at('2026-12-30 10:00'), 4000));
        $this->assertSame(0, CampaignSchedule::allowance($this->campaign(), $this->at('2026-12-30 10:00'), 4100));
    }

    public function testWithoutDatesEveryDayIsASendDay(): void
    {
        $this->assertTrue(CampaignSchedule::isSendDay($this->campaign(['send_dates' => null, 'send_weekdays_from' => null]), $this->at('2027-01-09 10:00')));
    }

    public function testDateListIgnoresInvalidEntries(): void
    {
        $this->assertSame(['2026-12-30', '2027-01-05'], CampaignSchedule::dates('2026-12-30, 2027-02-30;2027-01-05 nesër 2026-12-30'));
    }

    public function testStartOfTodayIsLocalMidnightInUtc(): void
    {
        $this->assertSame('2026-12-29 23:00:00', CampaignSchedule::startOfTodayUtc($this->at('2026-12-30 10:00')));
    }

    public function testStopsWhenPermanentBouncesExceedTheLimit(): void
    {
        $this->assertFalse(CampaignSchedule::tooManyBounces(99, 50, 5.0), 'too few e-mails to judge');
        $this->assertFalse(CampaignSchedule::tooManyBounces(1000, 50, 5.0));
        $this->assertTrue(CampaignSchedule::tooManyBounces(1000, 51, 5.0));
    }

    private function exchangeNdr(string $status, string $diag): string
    {
        return "From: Microsoft Outlook <postmaster@kryeqyteti.net>\r\nTo: <info@kryeqyteti.net>\r\nSubject: Undeliverable: Gëzuar Vitin e Ri 2027\r\n"
            . "Content-Type: multipart/report; report-type=delivery-status; boundary=\"b1\"\r\n\r\n--b1\r\nContent-Type: text/plain\r\n\r\nDelivery has failed to these recipients.\r\n"
            . "--b1\r\nContent-Type: message/delivery-status\r\n\r\nReporting-MTA: dns;AM0PR.eurprd.prod.outlook.com\r\n\r\nFinal-Recipient: rfc822;Info@Biznes-I-Mbyllur.com\r\nAction: failed\r\nStatus: $status\r\nDiagnostic-Code: smtp;$diag\r\n"
            . "--b1\r\nContent-Type: text/rfc822-headers\r\n\r\nFrom: Komuna e Prishtinës <info@kryeqyteti.net>\r\nX-EARBK-Fushata: r123-0a1b2c3d4e5f\r\nSubject: Gëzuar Vitin e Ri 2027\r\n--b1--\r\n";
    }

    public function testReadsAPermanentBounceFromExchange(): void
    {
        $b = BounceParser::parse($this->exchangeNdr('5.1.10', '550 5.1.10 RESOLVER.ADR.RecipientNotFound; Recipient not found'));
        $this->assertSame(['marker' => 'r123-0a1b2c3d4e5f', 'email' => 'info@biznes-i-mbyllur.com', 'kind' => 'HARD', 'code' => '5.1.10'], $b);
    }

    public function testReadsATemporaryBounce(): void
    {
        $b = BounceParser::parse($this->exchangeNdr('4.2.2', '452 4.2.2 Mailbox full'));
        $this->assertSame('SOFT', $b['kind']);
        $this->assertSame('4.2.2', $b['code']);
    }

    public function testFindsTheCodeInTheTextWhenThereIsNoStatusLine(): void
    {
        $mime = "Subject: Mail delivery failed: returning message to sender\r\n\r\nThis message was created automatically.\r\n  nobody@example.com\r\n    host mx.example.com: 550 5.1.1 <nobody@example.com>: Recipient address rejected\r\n";
        $b = BounceParser::parse($mime);
        $this->assertSame('HARD', $b['kind']);
        $this->assertNull($b['marker']);
    }

    public function testIgnoresOrdinaryMailAndDeliveredNotices(): void
    {
        $this->assertNull(BounceParser::parse("Subject: Pyetje për faturën\r\n\r\nPërshëndetje, kam një pyetje 550 5.1.1 në tekst."));
        $this->assertNull(BounceParser::parse($this->exchangeNdr('2.0.0', '250 OK')));
    }

    private function mail(): CampaignMail
    {
        return new CampaignMail(dirname(__DIR__) . '/templates/email/urimi-2027.php', 'https://biznes.kryeqyteti.net');
    }

    public function testEmailNamesTheBusinessAndCarriesThePersonalLink(): void
    {
        $token = str_repeat('a', 43);
        $html = $this->mail()->render([['name' => 'ALT SH.P.K.', 'nrbiz' => '810082149']], $token);
        $this->assertStringContainsString('<b>ALT SH.P.K.</b>', $html);
        $this->assertStringContainsString('Nr. i biznesit 810082149', $html);
        $this->assertStringContainsString('https://biznes.kryeqyteti.net/urim.php?t=' . $token, $html);
        $this->assertStringContainsString('urim.php?t=' . $token . '&amp;a=unsubscribe', $html);
        $this->assertStringContainsString('src="cid:stema"', $html);
        $this->assertStringContainsString('Drejtoria e Zhvillimit Ekonomik dhe Inovacionit', $html);
        $this->assertStringNotContainsString('{{', $html);
        $this->assertStringNotContainsString('Tregtia Arbëri', $html, 'the design sample is not in the real e-mail');
    }

    public function testEmailEscapesBusinessNamesAndGreetsSeveralBusinesses(): void
    {
        $html = $this->mail()->render([['name' => '<script>x</script> & Co', 'nrbiz' => '1'], ['name' => 'B', 'nrbiz' => '2']], str_repeat('b', 43));
        $this->assertStringNotContainsString('<script>x', $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt; &amp; Co', $html);
        $this->assertStringContainsString('<b>bizneseve tuaja</b>', $html);
    }

    public function testTokensAreUrlSafeAndOnlyTheirHashIsKept(): void
    {
        $t = CampaignMail::newToken();
        $this->assertTrue(CampaignMail::isToken($t['token']));
        $this->assertSame(hash('sha256', $t['token']), $t['hash']);
        $this->assertFalse(CampaignMail::isToken('short'));
    }

    public function testGraphCampaignMessageHasTheMarkerHeaderAndTheInlineCrest(): void
    {
        $file = sys_get_temp_dir() . '/arbk-graph-' . bin2hex(random_bytes(4)) . '.env';
        file_put_contents($file, "GRAPH_TENANT_ID=t\nGRAPH_CLIENT_ID=c\nGRAPH_CLIENT_SECRET=s\nGRAPH_BASE_URL=https://graph.microsoft.com/v1.0\nGRAPH_TIMEOUT_SECONDS=10\n");
        putenv('ARBK_ENV_FILE=' . $file);
        $config = Config::load(dirname(__DIR__), require dirname(__DIR__) . '/config/defaults.php');
        $calls = [];
        $mailer = new GraphMailer($config, function (string $method, string $url, array $headers, string $body) use (&$calls) {
            $calls[] = [$method, $url, $body];
            return str_contains($url, '/oauth2/') ? [200, '{"access_token":"tok","expires_in":3600}'] : [202, ''];
        });
        $mailer->sendMessage('info@kryeqyteti.net', 'biz@example.com', 'Urim', '<p>x</p>', ['X-EARBK-Fushata' => 'r1-abc'], [['name' => 'stema.png', 'contentType' => 'image/png', 'contentId' => 'stema', 'bytes' => 'PNG']]);
        putenv('ARBK_ENV_FILE'); unlink($file);
        [$method, $url, $body] = $calls[1];
        $this->assertSame('https://graph.microsoft.com/v1.0/users/info%40kryeqyteti.net/sendMail', $url);
        $payload = json_decode($body, true);
        $this->assertSame([['name' => 'X-EARBK-Fushata', 'value' => 'r1-abc']], $payload['message']['internetMessageHeaders']);
        $this->assertTrue($payload['message']['attachments'][0]['isInline']);
        $this->assertSame('stema', $payload['message']['attachments'][0]['contentId']);
        $this->assertSame(base64_encode('PNG'), $payload['message']['attachments'][0]['contentBytes']);
        $this->assertFalse($payload['saveToSentItems']);
        $this->expectException(RuntimeException::class);
        $mailer->sendMessage('info@kryeqyteti.net', 'biz@example.com', 'Urim', '<p>x</p>', ['Reply-To' => 'x@example.com']);
    }
}
