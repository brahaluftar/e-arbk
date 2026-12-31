<?php
declare(strict_types=1);

use App\Campaign\BounceReader;
use App\Service\AuditLogger;
use App\Service\GraphMailer;
use App\Support\Config;
use PHPUnit\Framework\TestCase;

/** Reading bounces from info@: only bounce messages are opened; nothing is kept about other mail. */
final class BounceReaderTest extends TestCase
{
    private string $state;
    private array $requests = [];
    private ArrayObject $sql;

    protected function setUp(): void
    {
        $this->state = sys_get_temp_dir() . '/arbk-bounces-' . bin2hex(random_bytes(4)) . '.json';
        $this->sql = new ArrayObject();
    }

    protected function tearDown(): void
    {
        @unlink($this->state);
    }

    /** @param array<string,array{int,string}> $responses url fragment => response */
    private function reader(array $responses, string $mailbox = 'info@kryeqyteti.net'): BounceReader
    {
        $env = sys_get_temp_dir() . '/arbk-graph-' . bin2hex(random_bytes(4)) . '.env';
        file_put_contents($env, "GRAPH_TENANT_ID=t\nGRAPH_CLIENT_ID=c\nGRAPH_CLIENT_SECRET=s\nGRAPH_BASE_URL=https://graph.microsoft.com/v1.0\nGRAPH_TIMEOUT_SECONDS=10\n");
        putenv('ARBK_ENV_FILE=' . $env);
        $config = Config::load(dirname(__DIR__), require dirname(__DIR__) . '/config/defaults.php');
        putenv('ARBK_ENV_FILE'); unlink($env);
        $graph = new GraphMailer($config, function (string $method, string $url) use ($responses) {
            if (str_contains($url, '/oauth2/')) return [200, '{"access_token":"tok","expires_in":3600}'];
            $this->requests[] = $url;
            foreach ($responses as $fragment => $response) if (str_contains($url, $fragment)) return $response;
            return [404, '{}'];
        });
        $sql = $this->sql;
        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $q) use ($sql) {
            $st = $this->createMock(PDOStatement::class);
            $st->method('execute')->willReturnCallback(function (?array $p = null) use ($sql, $q) { $sql[] = [$q, $p ?? []]; return true; });
            $st->method('fetchColumn')->willReturn(str_contains($q, 'WHERE marker=:m') ? 27 : false);
            return $st;
        });
        return new BounceReader($pdo, new AuditLogger($pdo), $graph, $mailbox, $this->state);
    }

    private function ndr(): string
    {
        return "Subject: Undeliverable: Urim\r\nContent-Type: multipart/report; report-type=delivery-status\r\n\r\nFinal-Recipient: rfc822;nuk-ekziston@example.com\r\nStatus: 5.1.1\r\n\r\nX-EARBK-Fushata: r27-abcdef123456\r\n";
    }

    public function testWithoutPermissionTheStateSaysSo(): void
    {
        $r = $this->reader(['/messages?' => [403, '{"error":{"code":"ErrorAccessDenied"}}']])->tick();
        $this->assertSame('no_permission', $r['status']);
        $this->assertSame('no_permission', BounceReader::readState($this->state)['status']);
    }

    public function testWithoutAMailboxNothingIsRequested(): void
    {
        $r = $this->reader([], '')->tick();
        $this->assertSame('not_configured', $r['status']);
        $this->assertSame([], $this->requests);
    }

    public function testOpensOnlyBounceMessagesAndMarksTheAddress(): void
    {
        $list = ['value' => [
            ['id' => 'MSG-CITIZEN', 'subject' => 'Pyetje për lejen e punës', 'receivedDateTime' => '2026-12-30T09:00:00Z'],
            ['id' => 'MSG-NDR', 'subject' => 'Undeliverable: Gëzuar Vitin e Ri 2027', 'receivedDateTime' => '2026-12-30T09:05:00Z'],
        ]];
        $r = $this->reader(['/messages?' => [200, json_encode($list)], '/messages/MSG-NDR/$value' => [200, $this->ndr()]])->tick();
        $this->assertSame(['read' => 1, 'hard' => 1, 'soft' => 0, 'unmatched' => 0, 'scanned' => 2, 'note' => '', 'status' => 'ok'], $r);
        foreach ($this->requests as $url) $this->assertStringNotContainsString('MSG-CITIZEN', $url, 'an ordinary message must never be opened');
        $stored = array_values(array_filter((array) $this->sql, fn ($c) => str_contains($c[0], 'INSERT dbo.email_campaign_bounce_messages')));
        $this->assertCount(1, $stored);
        $this->assertSame('MSG-NDR', $stored[0][1]['g']);
        $updates = array_filter((array) $this->sql, fn ($c) => str_contains($c[0], 'UPDATE dbo.email_campaign_recipients') && ($c[1]['s'] ?? '') === 'BOUNCED_HARD' && $c[1]['id'] === 27);
        $this->assertCount(1, $updates);
        $state = BounceReader::readState($this->state);
        $this->assertSame('2026-12-30T09:05:00Z', $state['watermark']);
        $this->assertSame(1, $state['totals']['hard']);
    }

    public function testFollowsPagesAndContinuesFromTheWatermark(): void
    {
        file_put_contents($this->state, json_encode(['watermark' => '2026-12-30T10:00:00Z']));
        $page1 = ['value' => [['id' => 'A', 'subject' => 'Tjetër', 'receivedDateTime' => '2026-12-30T10:01:00Z']], '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/users/info%40kryeqyteti.net/messages?$skiptoken=P2'];
        $page2 = ['value' => [['id' => 'B', 'subject' => 'Tjetër', 'receivedDateTime' => '2026-12-30T10:02:00Z']]];
        $r = $this->reader(['skiptoken=P2' => [200, json_encode($page2)], '/messages?' => [200, json_encode($page1)]])->tick();
        $this->assertSame(2, $r['scanned']);
        $this->assertStringContainsString(rawurlencode('receivedDateTime ge 2026-12-30T09:00:00Z'), $this->requests[0], 'starts one hour before the watermark');
        $this->assertSame('2026-12-30T10:02:00Z', BounceReader::readState($this->state)['watermark']);
    }

    public function testRefusesLinksOutsideGraph(): void
    {
        $page = ['value' => [], '@odata.nextLink' => 'https://evil.example/steal'];
        $this->expectException(RuntimeException::class);
        $this->reader(['/messages?' => [200, json_encode($page)]])->tick();
    }
}
