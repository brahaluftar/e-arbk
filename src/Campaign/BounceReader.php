<?php
declare(strict_types=1);

namespace App\Campaign;

use App\Service\AuditLogger;
use App\Service\GraphMailer;
use PDO;

/**
 * Reads non-delivery reports from the bounce mailbox (CAMPAIGN_BOUNCE_MAILBOX; needs Graph Mail.Read for that mailbox)
 * and marks the campaign recipient. Each Graph message is handled once; other messages are only recorded as ignored.
 */
final class BounceReader
{
    private const SUBJECT = '/\A(Undeliverable|Undelivered|Delivery Status Notification|Delivery has failed|Mail delivery failed|Returned mail|Failure Notice|Nuk u dorëzua|Unzustellbar|Non remis)/i';

    public function __construct(private PDO $pdo, private AuditLogger $audit, private GraphMailer $graph, private string $mailbox) {}

    /** @return array{read:int,hard:int,soft:int,unmatched:int,note:string} */
    public function tick(int $max = 100): array
    {
        $out = ['read' => 0, 'hard' => 0, 'soft' => 0, 'unmatched' => 0, 'note' => ''];
        if (filter_var($this->mailbox, FILTER_VALIDATE_EMAIL) === false) return ['note' => 'CAMPAIGN_BOUNCE_MAILBOX is not set'] + $out;
        $since = gmdate('Y-m-d\TH:i:s\Z', time() - 14 * 86400);
        $path = '/users/' . rawurlencode($this->mailbox) . '/mailFolders/inbox/messages?$select=id,subject&$top=' . max(1, min(100, $max))
            . '&$orderby=receivedDateTime%20desc&$filter=' . rawurlencode("receivedDateTime ge $since");
        [$status, $body] = $this->graph->get($path);
        if ($status === 403) return ['note' => 'no permission to read the bounce mailbox (Graph Mail.Read)'] + $out;
        if ($status < 200 || $status >= 300) return ['note' => "Graph list failed (HTTP $status)"] + $out;
        $seen = $this->pdo->prepare('SELECT 1 FROM dbo.email_campaign_bounce_messages WHERE graph_message_id=:id');
        foreach ((array) (json_decode($body, true)['value'] ?? []) as $m) {
            $id = (string) ($m['id'] ?? '');
            if ($id === '' || strlen($id) > 300) continue;
            $seen->execute(['id' => $id]); $done = $seen->fetchColumn() !== false; $seen->closeCursor();
            if ($done) continue;
            if (preg_match(self::SUBJECT, (string) ($m['subject'] ?? '')) !== 1) { $this->record($id, null, 'IGNORED'); continue; }
            [$s, $mime] = $this->graph->get('/users/' . rawurlencode($this->mailbox) . '/messages/' . rawurlencode($id) . '/$value');
            if ($s < 200 || $s >= 300) continue; // try again next time
            $out['read']++;
            $b = BounceParser::parse($mime);
            if ($b === null) { $this->record($id, null, 'NOT_BOUNCE'); continue; }
            $rid = $this->match($b);
            if ($rid === null) { $out['unmatched']++; $this->record($id, null, 'UNMATCHED'); continue; }
            $this->apply($rid, $b);
            $out[$b['kind'] === 'HARD' ? 'hard' : 'soft']++;
            $this->record($id, $rid, $b['kind']);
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
