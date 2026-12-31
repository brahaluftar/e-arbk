<?php
declare(strict_types=1);

namespace App\Campaign;

use App\Service\AuditLogger;
use App\Service\GraphMailer;
use PDO;

/**
 * Reads non-delivery reports from the bounce mailbox (CAMPAIGN_BOUNCE_MAILBOX, e.g. info@; needs Graph Mail.Read for it)
 * and marks the campaign recipient. It reads every message received since the last run (a watermark kept in a state
 * file), page by page, but opens only messages whose subject looks like a bounce; nothing is stored about other mail.
 * The state file also tells the admin page whether reading works.
 */
final class BounceReader
{
    private const SUBJECT = '/\A(Undeliverable|Undelivered|Delivery Status Notification|Delivery has failed|Mail delivery failed|Returned mail|Failure Notice|Nuk u dorëzua|Unzustellbar|Non remis|Mail System Error|Message not delivered)/i';
    private const MAX_PAGES = 20;     // 100 messages each
    private const OVERLAP = 3600;     // re-read the last hour; handled bounces are skipped by id
    private const FIRST_LOOKBACK = 14 * 86400;

    public function __construct(private PDO $pdo, private AuditLogger $audit, private GraphMailer $graph, private string $mailbox, private string $stateFile = '') {}

    /** @return array{read:int,hard:int,soft:int,unmatched:int,scanned:int,note:string,status:string} */
    public function tick(): array
    {
        $out = ['read' => 0, 'hard' => 0, 'soft' => 0, 'unmatched' => 0, 'scanned' => 0, 'note' => '', 'status' => 'ok'];
        if (filter_var($this->mailbox, FILTER_VALIDATE_EMAIL) === false) return $this->finish(['status' => 'not_configured', 'note' => 'CAMPAIGN_BOUNCE_MAILBOX is not set'] + $out, null);
        $state = self::readState($this->stateFile);
        $since = isset($state['watermark']) && strtotime((string) $state['watermark']) !== false ? strtotime((string) $state['watermark']) - self::OVERLAP : time() - self::FIRST_LOOKBACK;
        $watermark = $state['watermark'] ?? null;
        $next = '/users/' . rawurlencode($this->mailbox) . '/messages?$select=id,subject,receivedDateTime&$top=100&$orderby=receivedDateTime%20asc&$filter='
            . rawurlencode('receivedDateTime ge ' . gmdate('Y-m-d\TH:i:s\Z', $since));
        $seen = $this->pdo->prepare('SELECT 1 FROM dbo.email_campaign_bounce_messages WHERE graph_message_id=:id');
        for ($page = 0; $next !== null && $page < self::MAX_PAGES; $page++) {
            [$status, $body] = $this->graph->get($next);
            if ($status === 401 || $status === 403) return $this->finish(['status' => 'no_permission', 'note' => "no permission to read $this->mailbox (Graph Mail.Read), HTTP $status"] + $out, $watermark);
            if ($status < 200 || $status >= 300) return $this->finish(['status' => 'error', 'note' => "Graph list failed (HTTP $status)"] + $out, $watermark);
            $data = json_decode($body, true);
            foreach ((array) ($data['value'] ?? []) as $m) {
                $out['scanned']++;
                $received = (string) ($m['receivedDateTime'] ?? '');
                if ($received !== '' && ($watermark === null || strcmp($received, (string) $watermark) > 0)) $watermark = $received;
                $id = (string) ($m['id'] ?? '');
                if ($id === '' || strlen($id) > 300 || preg_match(self::SUBJECT, (string) ($m['subject'] ?? '')) !== 1) continue; // not a bounce: not opened, not stored
                $seen->execute(['id' => $id]); $done = $seen->fetchColumn() !== false; $seen->closeCursor();
                if ($done) continue;
                [$s, $mime] = $this->graph->get('/users/' . rawurlencode($this->mailbox) . '/messages/' . rawurlencode($id) . '/$value');
                if ($s < 200 || $s >= 300) continue; // tried again next run (inside the overlap)
                $out['read']++;
                $b = BounceParser::parse($mime);
                if ($b === null) { $this->record($id, null, 'NOT_BOUNCE'); continue; }
                $rid = $this->match($b);
                if ($rid === null) { $out['unmatched']++; $this->record($id, null, 'UNMATCHED'); continue; }
                $this->apply($rid, $b);
                $out[$b['kind'] === 'HARD' ? 'hard' : 'soft']++;
                $this->record($id, $rid, $b['kind']);
            }
            $link = $data['@odata.nextLink'] ?? null;
            $next = is_string($link) && $link !== '' ? $link : null;
        }
        if ($next !== null) $out['note'] = 'more messages remain; continuing next run';
        return $this->finish($out, $watermark);
    }

    /** @return array<string,mixed> what the last run left (for the admin page) */
    public static function readState(string $file): array
    {
        if ($file === '' || !is_file($file)) return [];
        $data = json_decode((string) @file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    private function finish(array $out, ?string $watermark): array
    {
        if ($this->stateFile !== '') {
            $state = self::readState($this->stateFile);
            $state = ['last_run' => gmdate('Y-m-d\TH:i:s\Z'), 'status' => $out['status'], 'note' => $out['note'], 'mailbox' => $this->mailbox,
                'watermark' => $watermark ?? ($state['watermark'] ?? null),
                'last_ok' => $out['status'] === 'ok' ? gmdate('Y-m-d\TH:i:s\Z') : ($state['last_ok'] ?? null),
                'totals' => ['hard' => (int) ($state['totals']['hard'] ?? 0) + $out['hard'], 'soft' => (int) ($state['totals']['soft'] ?? 0) + $out['soft'], 'unmatched' => (int) ($state['totals']['unmatched'] ?? 0) + $out['unmatched']]];
            $tmp = $this->stateFile . '.tmp';
            if (@file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) !== false) @rename($tmp, $this->stateFile);
        }
        return $out;
    }

    /** @param array{marker:?string,email:?string,kind:string,code:string} $b */
    private function match(array $b): ?int
    {
        if ($b['marker'] !== null) {
            $st = $this->pdo->prepare('SELECT id FROM dbo.email_campaign_recipients WHERE marker=:m');
            $st->execute(['m' => $b['marker']]); $id = $st->fetchColumn(); $st->closeCursor();
            if ($id !== false) return (int) $id;
        }
        if ($b['email'] !== null) {
            $st = $this->pdo->prepare("SELECT TOP 1 id FROM dbo.email_campaign_recipients WHERE normalized_email=:e AND sent_at IS NOT NULL ORDER BY sent_at DESC");
            $st->execute(['e' => mb_strtoupper($b['email'], 'UTF-8')]); $id = $st->fetchColumn(); $st->closeCursor();
            if ($id !== false) return (int) $id;
        }
        return null;
    }

    /** @param array{marker:?string,email:?string,kind:string,code:string} $b */
    private function apply(int $rid, array $b): void
    {
        $status = $b['kind'] === 'HARD' ? 'BOUNCED_HARD' : 'BOUNCED_SOFT';
        $this->pdo->prepare("UPDATE dbo.email_campaign_recipients SET status_code=:s,bounced_at=SYSUTCDATETIME(),bounce_code=:c WHERE id=:id AND confirmed_at IS NULL")->execute(['s' => $status, 'c' => $b['code'], 'id' => $rid]);
        if ($b['kind'] === 'HARD') {
            $this->pdo->prepare("MERGE dbo.email_address_status WITH(HOLDLOCK) t USING (SELECT normalized_email FROM dbo.email_campaign_recipients WHERE id=:id AND confirmed_at IS NULL) s ON t.normalized_email=s.normalized_email
                WHEN MATCHED AND t.status_code<>'VERIFIED' THEN UPDATE SET status_code='INVALID',invalid_at=SYSUTCDATETIME(),invalid_reason=:r,updated_at=SYSUTCDATETIME()
                WHEN NOT MATCHED THEN INSERT(normalized_email,status_code,invalid_at,invalid_reason) VALUES(s.normalized_email,'INVALID',SYSUTCDATETIME(),:r2);")
                ->execute(['id' => $rid, 'r' => 'Kthim i përhershëm ' . $b['code'], 'r2' => 'Kthim i përhershëm ' . $b['code']]);
        }
    }

    private function record(string $graphId, ?int $rid, string $result): void
    {
        $this->pdo->prepare('INSERT dbo.email_campaign_bounce_messages(graph_message_id,recipient_id,result_code) VALUES(:g,:r,:c)')->execute(['g' => $graphId, 'r' => $rid, 'c' => $result]);
    }
}
