<?php
declare(strict_types=1);

namespace App\Campaign;

use App\Service\AuditLogger;
use DomainException;
use PDO;
use Throwable;

/** Campaign administration: recipients, queues by NACE sector, pilot, state and numbers. */
final class CampaignService
{
    public const NEW_YEAR = 'NEWYEAR2027';
    public const INTERNAL_SECTOR = 'Kontroll i brendshëm';

    public function __construct(private PDO $pdo, private AuditLogger $audit) {}

    /** The New Year 2027 campaign; created paused on first use, with the owner's dates. */
    public function newYear(int $actorId): array
    {
        $row = $this->find(self::NEW_YEAR);
        if ($row !== null) return $row;
        $st = $this->pdo->prepare("INSERT dbo.email_campaigns(code,name,subject,daily_limit,per_minute,send_dates,send_weekdays_from,created_by_user_id) VALUES(:code,:name,:subject,4000,15,:dates,:from,:actor)");
        $st->execute(['code' => self::NEW_YEAR, 'name' => 'Urimi për Vitin e Ri 2027', 'subject' => 'Gëzuar Vitin e Ri 2027, urime nga Komuna e Prishtinës',
            'dates' => '2026-12-30, 2027-01-05, 2027-01-06', 'from' => '2027-01-08', 'actor' => $actorId]);
        $row = $this->find(self::NEW_YEAR);
        $this->audit->record($actorId, 'CAMPAIGN_CREATED', 'EMAIL_CAMPAIGN', (string) $row['id'], null, ['code' => self::NEW_YEAR]);
        return $row;
    }

    public function find(string $code): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM dbo.email_campaigns WHERE code=:code');
        $st->execute(['code' => $code]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        return $row ?: null;
    }

    /**
     * Adds every active business e-mail not yet in the campaign (one row per address; the sector of its first business),
     * skipping addresses known to be invalid or unsubscribed. Safe to run again after imports.
     * @return array{added:int,links:int}
     */
    public function prepareRecipients(int $campaignId, int $actorId): array
    {
        $sql = <<<'SQL'
SET NOCOUNT ON;
DECLARE @added int, @links int;
WITH src AS (
  SELECT LOWER(LTRIM(RTRIM(a.EMAIL))) em, LTRIM(RTRIM(a.EMAIL)) email_raw, a.REGULATION_ID,
         ISNULL(NULLIF(LTRIM(RTRIM(a.SEKTORI)),''),N'(pa sektor)') sek
  FROM dbo.ARBK_LIST a
  WHERE a.Statusi=N'Regjistruar' AND a.EMAIL LIKE '%_@_%._%' AND a.EMAIL NOT LIKE '% %' AND LEN(LTRIM(RTRIM(a.EMAIL)))<=254
), one AS (
  SELECT em, MIN(email_raw) email_raw, MIN(sek) sek FROM src GROUP BY em
)
INSERT dbo.email_campaign_recipients(campaign_id,email,normalized_email,sector)
SELECT :cid, o.email_raw, UPPER(o.em), o.sek FROM one o
WHERE NOT EXISTS(SELECT 1 FROM dbo.email_campaign_recipients r WHERE r.campaign_id=:cid2 AND r.normalized_email=UPPER(o.em))
  AND NOT EXISTS(SELECT 1 FROM dbo.email_address_status s WHERE s.normalized_email=UPPER(o.em) AND s.status_code IN ('INVALID','UNSUBSCRIBED','NOT_OWNER'));
SET @added=@@ROWCOUNT;
INSERT dbo.email_campaign_recipient_businesses(recipient_id,business_id)
SELECT DISTINCT r.id, a.REGULATION_ID
FROM dbo.email_campaign_recipients r
JOIN dbo.ARBK_LIST a ON UPPER(LTRIM(RTRIM(a.EMAIL)))=r.normalized_email AND a.Statusi=N'Regjistruar'
WHERE r.campaign_id=:cid3
  AND NOT EXISTS(SELECT 1 FROM dbo.email_campaign_recipient_businesses x WHERE x.recipient_id=r.id AND x.business_id=a.REGULATION_ID);
SET @links=@@ROWCOUNT;
SELECT @added added, @links links;
SQL;
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare($sql);
            $st->execute(['cid' => $campaignId, 'cid2' => $campaignId, 'cid3' => $campaignId]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['added' => 0, 'links' => 0];
            $st->closeCursor();
            $result = ['added' => (int) $r['added'], 'links' => (int) $r['links']];
            $this->audit->record($actorId, 'CAMPAIGN_RECIPIENTS_PREPARED', 'EMAIL_CAMPAIGN', (string) $campaignId, null, $result);
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) { if ($this->pdo->inTransaction()) $this->pdo->rollBack(); throw $e; }
    }

    /** Puts every not-yet-sent address of one NACE sector in the sending queue. */
    public function queueSector(int $campaignId, string $sector, int $actorId): int
    {
        $st = $this->pdo->prepare("UPDATE dbo.email_campaign_recipients SET status_code='QUEUED',queued_at=SYSUTCDATETIME(),queued_by_user_id=:actor WHERE campaign_id=:cid AND sector=:sector AND status_code='NEW'");
        $st->execute(['actor' => $actorId, 'cid' => $campaignId, 'sector' => $sector]);
        $n = $st->rowCount();
        $this->audit->record($actorId, 'CAMPAIGN_SECTOR_QUEUED', 'EMAIL_CAMPAIGN', (string) $campaignId, null, ['sector' => $sector, 'queued' => $n]);
        return $n;
    }

    /** Takes a sector (or what is left of it) out of the queue again. */
    public function unqueueSector(int $campaignId, string $sector, int $actorId): int
    {
        $st = $this->pdo->prepare("UPDATE dbo.email_campaign_recipients SET status_code='NEW',queued_at=NULL,queued_by_user_id=NULL WHERE campaign_id=:cid AND sector=:sector AND status_code='QUEUED' AND token_hash IS NULL");
        $st->execute(['cid' => $campaignId, 'sector' => $sector]);
        $n = $st->rowCount();
        $this->audit->record($actorId, 'CAMPAIGN_SECTOR_UNQUEUED', 'EMAIL_CAMPAIGN', (string) $campaignId, null, ['sector' => $sector, 'unqueued' => $n]);
        return $n;
    }

    /**
     * Pilot: $random addresses chosen at random among those not yet sent, plus internal test addresses (no business).
     * @param list<string> $internal @return array{random:int,internal:int}
     */
    public function queuePilot(int $campaignId, int $random, array $internal, int $actorId): array
    {
        $random = max(0, min(1000, $random));
        $clean = [];
        foreach ($internal as $e) { $e = trim($e); if ($e === '') continue; if (filter_var($e, FILTER_VALIDATE_EMAIL) === false) throw new DomainException("Email-i i brendshëm nuk është valid: $e"); $clean[mb_strtoupper($e, 'UTF-8')] = $e; }
        if (count($clean) > 50) throw new DomainException('Pilotit mund t’i shtohen deri në 50 adresa të brendshme.');
        $this->pdo->beginTransaction();
        try {
            $n = 0;
            if ($random > 0) {
                $st = $this->pdo->prepare("UPDATE r SET status_code='QUEUED',is_pilot=1,queued_at=SYSUTCDATETIME(),queued_by_user_id=:actor FROM dbo.email_campaign_recipients r JOIN (SELECT TOP (" . $random . ") id FROM dbo.email_campaign_recipients WHERE campaign_id=:cid AND status_code='NEW' AND sector<>:internal ORDER BY NEWID()) p ON p.id=r.id");
                $st->execute(['actor' => $actorId, 'cid' => $campaignId, 'internal' => self::INTERNAL_SECTOR]);
                $n = $st->rowCount();
            }
            $added = 0;
            foreach ($clean as $normalized => $email) {
                $st = $this->pdo->prepare("MERGE dbo.email_campaign_recipients WITH(HOLDLOCK) t USING (SELECT :cid cid,:norm norm) s ON t.campaign_id=s.cid AND t.normalized_email=s.norm
                    WHEN MATCHED AND t.status_code='NEW' THEN UPDATE SET status_code='QUEUED',is_pilot=1,queued_at=SYSUTCDATETIME(),queued_by_user_id=:actor
                    WHEN NOT MATCHED THEN INSERT(campaign_id,email,normalized_email,sector,is_pilot,status_code,queued_at,queued_by_user_id) VALUES(:cid2,:email,:norm2,:internal,1,'QUEUED',SYSUTCDATETIME(),:actor2);");
                $st->execute(['cid' => $campaignId, 'norm' => $normalized, 'actor' => $actorId, 'cid2' => $campaignId, 'email' => $email, 'norm2' => $normalized, 'internal' => self::INTERNAL_SECTOR, 'actor2' => $actorId]);
                $added += $st->rowCount();
            }
            $this->audit->record($actorId, 'CAMPAIGN_PILOT_QUEUED', 'EMAIL_CAMPAIGN', (string) $campaignId, null, ['random' => $n, 'internal' => array_values($clean)]);
            $this->pdo->commit();
            return ['random' => $n, 'internal' => $added];
        } catch (Throwable $e) { if ($this->pdo->inTransaction()) $this->pdo->rollBack(); throw $e; }
    }

    /** Soft bounces get one more try. */
    public function retrySoftBounces(int $campaignId, int $actorId): int
    {
        $st = $this->pdo->prepare("UPDATE dbo.email_campaign_recipients SET status_code='QUEUED',queued_at=SYSUTCDATETIME(),queued_by_user_id=:actor,token_hash=NULL,marker=NULL WHERE campaign_id=:cid AND status_code='BOUNCED_SOFT' AND attempts<2");
        $st->execute(['actor' => $actorId, 'cid' => $campaignId]);
        $n = $st->rowCount();
        $this->audit->record($actorId, 'CAMPAIGN_SOFT_BOUNCES_RETRIED', 'EMAIL_CAMPAIGN', (string) $campaignId, null, ['queued' => $n]);
        return $n;
    }

    public function setStatus(int $campaignId, string $status, int $actorId): void
    {
        if (!in_array($status, ['RUNNING', 'PAUSED', 'DONE'], true)) throw new DomainException('Statusi nuk është valid.');
        $st = $this->pdo->prepare('UPDATE dbo.email_campaigns SET status_code=:s,paused_reason=NULL WHERE id=:id');
        $st->execute(['s' => $status, 'id' => $campaignId]);
        $this->audit->record($actorId, 'CAMPAIGN_STATUS_CHANGED', 'EMAIL_CAMPAIGN', (string) $campaignId, null, ['status' => $status]);
    }

    /** @param array<string,mixed> $input */
    public function updateSettings(int $campaignId, array $input, int $actorId): void
    {
        $daily = (int) ($input['daily_limit'] ?? 0); $minute = (int) ($input['per_minute'] ?? 0);
        $start = (int) ($input['window_start_hour'] ?? 8); $end = (int) ($input['window_end_hour'] ?? 17);
        if ($daily < 1 || $daily > 4000) throw new DomainException('Kufiri ditor duhet të jetë nga 1 deri në 4 000.');
        if ($minute < 1 || $minute > 30) throw new DomainException('Ritmi duhet të jetë nga 1 deri në 30 në minutë.');
        if ($start < 0 || $end > 24 || $start >= $end) throw new DomainException('Orari i dërgimit nuk është valid.');
        $dates = implode(', ', CampaignSchedule::dates((string) ($input['send_dates'] ?? '')));
        $from = trim((string) ($input['send_weekdays_from'] ?? ''));
        if ($from !== '' && CampaignSchedule::dates($from) === []) throw new DomainException('Data "nga" nuk është valide (VVVV-MM-DD).');
        $st = $this->pdo->prepare('UPDATE dbo.email_campaigns SET daily_limit=:d,per_minute=:m,window_start_hour=:s,window_end_hour=:e,send_dates=:dates,send_weekdays_from=:from WHERE id=:id');
        $st->execute(['d' => $daily, 'm' => $minute, 's' => $start, 'e' => $end, 'dates' => $dates === '' ? null : $dates, 'from' => $from === '' ? null : $from, 'id' => $campaignId]);
        $this->audit->record($actorId, 'CAMPAIGN_SETTINGS_CHANGED', 'EMAIL_CAMPAIGN', (string) $campaignId, null, compact('daily', 'minute', 'start', 'end', 'dates', 'from'));
    }

    /** @return array<string,int> */
    public function totals(int $campaignId, string $todayUtc): array
    {
        $st = $this->pdo->prepare("SELECT COUNT(*) total,
            SUM(CASE WHEN status_code='NEW' THEN 1 ELSE 0 END) new_count, SUM(CASE WHEN status_code='QUEUED' THEN 1 ELSE 0 END) queued,
            SUM(CASE WHEN sent_at IS NOT NULL THEN 1 ELSE 0 END) sent, SUM(CASE WHEN sent_at>=:today THEN 1 ELSE 0 END) sent_today,
            SUM(CASE WHEN status_code='FAILED' THEN 1 ELSE 0 END) failed, SUM(CASE WHEN status_code='BOUNCED_HARD' THEN 1 ELSE 0 END) bounced_hard,
            SUM(CASE WHEN status_code='BOUNCED_SOFT' THEN 1 ELSE 0 END) bounced_soft, SUM(CASE WHEN opened_at IS NOT NULL THEN 1 ELSE 0 END) opened,
            SUM(CASE WHEN confirmed_at IS NOT NULL THEN 1 ELSE 0 END) confirmed, SUM(CASE WHEN declared_at IS NOT NULL THEN 1 ELSE 0 END) declared,
            SUM(CASE WHEN registered_at IS NOT NULL THEN 1 ELSE 0 END) registered, SUM(CASE WHEN unsubscribed_at IS NOT NULL THEN 1 ELSE 0 END) unsubscribed,
            SUM(CASE WHEN not_mine_at IS NOT NULL THEN 1 ELSE 0 END) not_mine
            FROM dbo.email_campaign_recipients WHERE campaign_id=:cid");
        $st->execute(['today' => $todayUtc, 'cid' => $campaignId]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $st->closeCursor();
        return array_map('intval', $r);
    }

    /** @return list<array<string,mixed>> */
    public function sectors(int $campaignId): array
    {
        $st = $this->pdo->prepare("SELECT sector, COUNT(*) total, SUM(CASE WHEN status_code='NEW' THEN 1 ELSE 0 END) new_count,
            SUM(CASE WHEN status_code='QUEUED' THEN 1 ELSE 0 END) queued, SUM(CASE WHEN sent_at IS NOT NULL THEN 1 ELSE 0 END) sent,
            SUM(CASE WHEN status_code='BOUNCED_HARD' THEN 1 ELSE 0 END) bounced, SUM(CASE WHEN confirmed_at IS NOT NULL THEN 1 ELSE 0 END) confirmed
            FROM dbo.email_campaign_recipients WHERE campaign_id=:cid GROUP BY sector ORDER BY sector");
        $st->execute(['cid' => $campaignId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
