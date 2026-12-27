<?php
declare(strict_types=1);

namespace App\Campaign;

use App\Service\AuditLogger;
use App\Service\GraphMailer;
use DateTimeImmutable;
use PDO;
use Throwable;

/** Sends the queued campaign e-mails of this minute, within the campaign's limits (run every minute from cron). */
final class CampaignSender
{
    public function __construct(private PDO $pdo, private AuditLogger $audit, private GraphMailer $mailer, private CampaignMail $mail,
        private string $senderMailbox, private string $crestFile) {}

    /** @return array{campaign:string,sent:int,failed:int,note:string} for each running campaign */
    public function tick(?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now');
        $out = [];
        foreach ($this->pdo->query("SELECT * FROM dbo.email_campaigns WHERE status_code='RUNNING'")->fetchAll(PDO::FETCH_ASSOC) as $campaign) {
            $out[] = $this->tickCampaign($campaign, $now);
        }
        return $out;
    }

    private function tickCampaign(array $campaign, DateTimeImmutable $now): array
    {
        $cid = (int) $campaign['id'];
        $result = ['campaign' => (string) $campaign['code'], 'sent' => 0, 'failed' => 0, 'note' => ''];
        $c = $this->pdo->prepare("SELECT SUM(CASE WHEN sent_at IS NOT NULL THEN 1 ELSE 0 END) sent, SUM(CASE WHEN status_code='BOUNCED_HARD' THEN 1 ELSE 0 END) hard,
            SUM(CASE WHEN sent_at>=:today THEN 1 ELSE 0 END) today FROM dbo.email_campaign_recipients WHERE campaign_id=:cid");
        $c->execute(['today' => CampaignSchedule::startOfTodayUtc($now), 'cid' => $cid]);
        $counts = $c->fetch(PDO::FETCH_ASSOC) ?: [];
        $c->closeCursor();
        if (CampaignSchedule::tooManyBounces((int) ($counts['sent'] ?? 0), (int) ($counts['hard'] ?? 0), (float) $campaign['bounce_stop_percent'])) {
            $this->pause($cid, sprintf('Ndalur automatikisht: kthimet e përhershme kaluan %s%% (%d nga %d).', rtrim(rtrim((string) $campaign['bounce_stop_percent'], '0'), '.'), (int) $counts['hard'], (int) $counts['sent']));
            return ['note' => 'paused: bounces'] + $result;
        }
        $allowance = CampaignSchedule::allowance($campaign, $now, (int) ($counts['today'] ?? 0));
        if ($allowance === 0) return ['note' => 'outside window, not a send day, or daily limit reached'] + $result;

        $q = $this->pdo->prepare("SELECT TOP (" . $allowance . ") id,email FROM dbo.email_campaign_recipients WHERE campaign_id=:cid AND status_code='QUEUED' ORDER BY is_pilot DESC,queued_at,id");
        $q->execute(['cid' => $cid]);
        $batch = $q->fetchAll(PDO::FETCH_ASSOC);
        if ($batch === []) return ['note' => 'queue empty'] + $result;
        $crest = is_file($this->crestFile) ? [['name' => 'stema.png', 'contentType' => 'image/png', 'contentId' => 'stema', 'bytes' => (string) file_get_contents($this->crestFile)]] : [];

        foreach ($batch as $r) {
            $rid = (int) $r['id'];
            $t = CampaignMail::newToken();
            $marker = 'r' . $rid . '-' . bin2hex(random_bytes(6));
            $this->pdo->prepare("UPDATE dbo.email_campaign_recipients SET token_hash=CONVERT(binary(32),:h,2),marker=:m,attempts=attempts+1 WHERE id=:id")->execute(['h' => $t['hash'], 'm' => $marker, 'id' => $rid]);
            try {
                $html = $this->mail->render($this->businesses($rid), $t['token']);
                $this->mailer->sendMessage($this->senderMailbox, (string) $r['email'], (string) $campaign['subject'], $html, [BounceParser::MARKER_HEADER => $marker], $crest);
                $this->pdo->prepare("UPDATE dbo.email_campaign_recipients SET status_code='SENT',sent_at=SYSUTCDATETIME(),failure_message=NULL WHERE id=:id")->execute(['id' => $rid]);
                $result['sent']++;
            } catch (Throwable $e) {
                $msg = mb_substr($e->getMessage(), 0, 600);
                $this->pdo->prepare("UPDATE dbo.email_campaign_recipients SET failure_message=:f,status_code=CASE WHEN attempts>=3 THEN 'FAILED' ELSE 'QUEUED' END,token_hash=NULL,marker=NULL WHERE id=:id")->execute(['f' => $msg, 'id' => $rid]);
                $result['failed']++;
                if (str_contains($msg, 'HTTP 429') || str_contains($msg, 'HTTP 403') || str_contains($msg, 'ErrorExceededMessageLimit') || str_contains($msg, 'SendAsDenied')) {
                    $this->pause($cid, 'Ndalur automatikisht: Microsoft 365 refuzoi dërgimin (' . $msg . ').');
                    $result['note'] = 'paused: mail service refused';
                    break;
                }
            }
        }
        return $result;
    }

    /** @return list<array{name:string,nrbiz:string}> */
    private function businesses(int $recipientId): array
    {
        $st = $this->pdo->prepare('SELECT a.Emri name, LTRIM(RTRIM(a.NRBIZ)) nrbiz FROM dbo.email_campaign_recipient_businesses b JOIN dbo.ARBK_LIST a ON a.REGULATION_ID=b.business_id WHERE b.recipient_id=:id ORDER BY a.Emri');
        $st->execute(['id' => $recipientId]);
        return array_map(static fn ($b) => ['name' => (string) $b['name'], 'nrbiz' => (string) $b['nrbiz']], array_slice($st->fetchAll(PDO::FETCH_ASSOC), 0, 10));
    }

    private function pause(int $campaignId, string $reason): void
    {
        $this->pdo->prepare("UPDATE dbo.email_campaigns SET status_code='PAUSED',paused_reason=:r WHERE id=:id AND status_code='RUNNING'")->execute(['r' => mb_substr($reason, 0, 400), 'id' => $campaignId]);
        $this->audit->record(null, 'CAMPAIGN_AUTO_PAUSED', 'EMAIL_CAMPAIGN', (string) $campaignId, null, ['reason' => $reason]);
    }
}
