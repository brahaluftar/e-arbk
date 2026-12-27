<?php
declare(strict_types=1);

namespace App\Campaign;

use App\Service\AuditLogger;
use DomainException;
use PDO;
use Throwable;

/**
 * The page behind the campaign link. Opening the link is only recorded (mail scanners open links too); the address is
 * "confirmed" by a person's action: the confirm button, a self-declaration or a registration.
 */
final class CampaignLanding
{
    public function __construct(private PDO $pdo, private AuditLogger $audit) {}

    /** @return array<string,mixed>|null recipient + campaign, when the link is valid and not expired */
    public function find(string $token): ?array
    {
        if (!CampaignMail::isToken($token)) return null;
        $st = $this->pdo->prepare("SELECT r.*, c.code campaign_code, c.created_by_user_id campaign_owner, c.link_days
            FROM dbo.email_campaign_recipients r JOIN dbo.email_campaigns c ON c.id=r.campaign_id
            WHERE r.token_hash=CONVERT(binary(32),:h,2) AND r.sent_at IS NOT NULL AND r.sent_at>DATEADD(day,-c.link_days,SYSUTCDATETIME())");
        $st->execute(['h' => hash('sha256', $token)]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        return $r ?: null;
    }

    /** @return list<array<string,mixed>> the businesses this address covers, with their current contact data */
    public function businesses(int $recipientId): array
    {
        $st = $this->pdo->prepare('SELECT a.REGULATION_ID id, a.Emri name, LTRIM(RTRIM(a.NRBIZ)) nrbiz, a.ADRESA address, a.NUMRI_TELEFONIT phone, a.EMAIL email, a.MENAXHERI manager, a.NACE_CODE_REG nace, a.NACEPERSHKRIMI nace_text
            FROM dbo.email_campaign_recipient_businesses b JOIN dbo.ARBK_LIST a ON a.REGULATION_ID=b.business_id WHERE b.recipient_id=:id ORDER BY a.Emri');
        $st->execute(['id' => $recipientId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function opened(int $recipientId): void
    {
        $this->pdo->prepare('UPDATE dbo.email_campaign_recipients SET opened_at=COALESCE(opened_at,SYSUTCDATETIME()) WHERE id=:id')->execute(['id' => $recipientId]);
    }

    /** A person confirmed the address (button, declaration or registration). */
    public function confirm(int $recipientId, string $how): void
    {
        $st = $this->pdo->prepare("UPDATE dbo.email_campaign_recipients SET confirmed_at=SYSUTCDATETIME(),opened_at=COALESCE(opened_at,SYSUTCDATETIME()),
            status_code=CASE WHEN status_code IN ('BOUNCED_SOFT','BOUNCED_HARD') THEN 'SENT' ELSE status_code END OUTPUT inserted.normalized_email WHERE id=:id AND confirmed_at IS NULL");
        $st->execute(['id' => $recipientId]);
        $email = $st->fetchColumn();
        $st->closeCursor();
        if ($email === false) return;
        $this->addressStatus((string) $email, 'VERIFIED');
        $this->audit->record(null, 'CAMPAIGN_EMAIL_CONFIRMED', 'EMAIL_CAMPAIGN_RECIPIENT', (string) $recipientId, null, ['how' => $how]);
    }

    public function unsubscribe(int $recipientId): void { $this->flag($recipientId, 'unsubscribed_at', 'UNSUBSCRIBED', 'CAMPAIGN_UNSUBSCRIBED'); }

    public function notMine(int $recipientId): void { $this->flag($recipientId, 'not_mine_at', 'NOT_OWNER', 'CAMPAIGN_NOT_OWNER'); }

    /**
     * Self-declaration for one business of this address; applied only after an official approves it.
     * @param array<string,mixed> $in
     */
    public function declare(array $recipient, int $businessId, array $in, string $ipHash): int
    {
        $own = array_column($this->businesses((int) $recipient['id']), 'id');
        if (!in_array((string) $businessId, array_map('strval', $own), true)) throw new DomainException('Biznesi nuk i përket këtij linku.');
        $text = static function (string $k, int $max) use ($in): ?string { $v = trim(preg_replace('/\s+/u', ' ', (string) ($in[$k] ?? ''))); if (mb_strlen($v) > $max) throw new DomainException('Një nga fushat është shumë e gjatë.'); return $v === '' ? null : $v; };
        $address = $text('address', 300); $phone = $text('phone', 50); $email = $text('email', 254); $person = $text('contact_person', 200); $note = $text('note', 1000);
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) throw new DomainException('Email-i nuk është valid.');
        if ($phone !== null && preg_match('/\A[+0-9 ()\/.-]{6,50}\z/', $phone) !== 1) throw new DomainException('Numri i telefonit nuk është valid.');
        $unitsRaw = trim((string) ($in['units_count'] ?? ''));
        $units = $unitsRaw === '' ? null : filter_var($unitsRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000]]);
        if ($units === false) throw new DomainException('Numri i lokaleve duhet të jetë numër nga 0 deri në 1000.');
        if (empty($in['accurate'])) throw new DomainException('Konfirmoni që të dhënat janë të sakta.');
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('INSERT dbo.business_self_declarations(business_id,recipient_id,address,phone_number,email,contact_person,units_count,note,ip_hash) OUTPUT inserted.id VALUES(:b,:r,:a,:p,:e,:c,:u,:n,CONVERT(binary(32),:ip,2))');
            $st->execute(['b' => $businessId, 'r' => $recipient['id'], 'a' => $address, 'p' => $phone, 'e' => $email, 'c' => $person, 'u' => $units, 'n' => $note, 'ip' => $ipHash]);
            $id = (int) $st->fetchColumn(); $st->closeCursor();
            $this->pdo->prepare('UPDATE dbo.email_campaign_recipients SET declared_at=COALESCE(declared_at,SYSUTCDATETIME()) WHERE id=:id')->execute(['id' => $recipient['id']]);
            $this->audit->record(null, 'BUSINESS_SELF_DECLARED', 'BUSINESS', (string) $businessId, null, ['declaration_id' => $id, 'recipient_id' => (int) $recipient['id']]);
            $this->pdo->commit();
        } catch (Throwable $e) { if ($this->pdo->inTransaction()) $this->pdo->rollBack(); throw $e; }
        $this->confirm((int) $recipient['id'], 'declaration');
        return $id;
    }

    /** After a login/registration that started from the campaign link: confirm, and ask for the link to its businesses. */
    public function afterLogin(int $userId, int $recipientId, bool $created): void
    {
        if ($created) $this->pdo->prepare('UPDATE dbo.email_campaign_recipients SET registered_at=COALESCE(registered_at,SYSUTCDATETIME()) WHERE id=:id')->execute(['id' => $recipientId]);
        $this->confirm($recipientId, $created ? 'registration' : 'login');
        $st = $this->pdo->prepare("INSERT dbo.business_access_requests(user_id,business_id,status_code)
            SELECT :u, b.business_id, 'PENDING' FROM dbo.email_campaign_recipient_businesses b
            WHERE b.recipient_id=:r AND NOT EXISTS(SELECT 1 FROM dbo.business_access_requests x WHERE x.user_id=:u2 AND x.business_id=b.business_id AND x.status_code IN ('PENDING','APPROVED'))
              AND NOT EXISTS(SELECT 1 FROM dbo.business_user_links l WHERE l.user_id=:u3 AND l.business_id=b.business_id AND l.ended_at IS NULL)");
        $st->execute(['u' => $userId, 'r' => $recipientId, 'u2' => $userId, 'u3' => $userId]);
        if ($st->rowCount() > 0) $this->audit->record($userId, 'BUSINESS_ACCESS_REQUESTED', 'EMAIL_CAMPAIGN_RECIPIENT', (string) $recipientId, null, ['requests' => $st->rowCount(), 'via' => 'campaign link']);
    }

    private function flag(int $recipientId, string $column, string $addressStatus, string $action): void
    {
        $st = $this->pdo->prepare("UPDATE dbo.email_campaign_recipients SET $column=COALESCE($column,SYSUTCDATETIME()) OUTPUT inserted.normalized_email WHERE id=:id");
        $st->execute(['id' => $recipientId]);
        $email = $st->fetchColumn(); $st->closeCursor();
        if ($email === false) return;
        $this->addressStatus((string) $email, $addressStatus);
        $this->audit->record(null, $action, 'EMAIL_CAMPAIGN_RECIPIENT', (string) $recipientId, null, null);
    }

    private function addressStatus(string $normalizedEmail, string $status): void
    {
        $col = match ($status) { 'VERIFIED' => 'verified_at', 'UNSUBSCRIBED' => 'unsubscribed_at', default => null };
        $set = 'status_code=:s,updated_at=SYSUTCDATETIME()' . ($col ? ",$col=SYSUTCDATETIME()" : '');
        $insCols = 'normalized_email,status_code' . ($col ? ",$col" : '');
        $insVals = ':e2,:s2' . ($col ? ',SYSUTCDATETIME()' : '');
        $this->pdo->prepare("MERGE dbo.email_address_status WITH(HOLDLOCK) t USING (SELECT :e e) s ON t.normalized_email=s.e
            WHEN MATCHED THEN UPDATE SET $set WHEN NOT MATCHED THEN INSERT($insCols) VALUES($insVals);")
            ->execute(['e' => $normalizedEmail, 's' => $status, 'e2' => $normalizedEmail, 's2' => $status]);
    }
}
