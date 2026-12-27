<?php
declare(strict_types=1);

namespace App\Campaign;

use App\Service\AuditLogger;
use DomainException;
use PDO;
use Throwable;

/** Officials approve or reject self-declarations; approval writes the filled-in fields to the business. */
final class DeclarationReview
{
    /** declaration field => ARBK_LIST column */
    private const FIELDS = ['address' => 'ADRESA', 'phone_number' => 'NUMRI_TELEFONIT', 'email' => 'EMAIL', 'contact_person' => 'MENAXHERI'];

    public function __construct(private PDO $pdo, private AuditLogger $audit) {}

    /** @return list<array<string,mixed>> pending declarations with the business's current values */
    public function pending(int $limit = 200): array
    {
        return $this->pdo->query("SELECT TOP (" . max(1, min(500, $limit)) . ") d.*, a.Emri business_name, LTRIM(RTRIM(a.NRBIZ)) nrbiz, a.ADRESA cur_address, a.NUMRI_TELEFONIT cur_phone, a.EMAIL cur_email, a.MENAXHERI cur_person, r.email recipient_email
            FROM dbo.business_self_declarations d JOIN dbo.ARBK_LIST a ON a.REGULATION_ID=d.business_id LEFT JOIN dbo.email_campaign_recipients r ON r.id=d.recipient_id
            WHERE d.status_code='PENDING' ORDER BY d.submitted_at")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countPending(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM dbo.business_self_declarations WHERE status_code='PENDING'")->fetchColumn();
    }

    public function review(int $id, bool $approve, int $actorId, string $note): void
    {
        $note = mb_substr(trim($note), 0, 500);
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare("SELECT * FROM dbo.business_self_declarations WITH(UPDLOCK,HOLDLOCK) WHERE id=:id AND status_code='PENDING'");
            $st->execute(['id' => $id]); $d = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
            if (!$d) throw new DomainException('Vetëdeklarimi nuk u gjet ose është shqyrtuar.');
            $changes = [];
            if ($approve) {
                $bid = (int) $d['business_id'];
                $cur = $this->pdo->prepare('SELECT ADRESA,NUMRI_TELEFONIT,EMAIL,MENAXHERI FROM dbo.ARBK_LIST WITH(UPDLOCK,ROWLOCK) WHERE REGULATION_ID=:id');
                $cur->execute(['id' => $bid]); $row = $cur->fetch(PDO::FETCH_ASSOC) ?: []; $cur->closeCursor();
                $set = []; $params = ['id' => $bid]; $prev = [];
                foreach (self::FIELDS as $field => $column) {
                    $value = $d[$field];
                    if ($value === null || $value === '' || (string) $value === (string) ($row[$column] ?? '')) continue;
                    $set[] = "[$column]=:$column"; $params[$column] = $value; $prev[$column] = $row[$column] ?? null; $changes[$column] = $value;
                }
                if ($set !== []) {
                    $this->pdo->prepare('UPDATE dbo.ARBK_LIST SET ' . implode(',', $set) . ' WHERE REGULATION_ID=:id')->execute($params);
                    $this->audit->record($actorId, 'BUSINESS_SELF_DECLARATION_APPLIED', 'BUSINESS', (string) $bid, $prev, $changes, ['declaration_id' => $id]);
                }
            }
            $this->pdo->prepare('UPDATE dbo.business_self_declarations SET status_code=:s,reviewed_by_user_id=:a,reviewed_at=SYSUTCDATETIME(),review_note=:n WHERE id=:id')
                ->execute(['s' => $approve ? 'APPROVED' : 'REJECTED', 'a' => $actorId, 'n' => $note === '' ? null : $note, 'id' => $id]);
            $this->audit->record($actorId, $approve ? 'BUSINESS_SELF_DECLARATION_APPROVED' : 'BUSINESS_SELF_DECLARATION_REJECTED', 'BUSINESS_SELF_DECLARATION', (string) $id, null, ['changed' => array_keys($changes), 'note' => $note]);
            $this->pdo->commit();
        } catch (Throwable $e) { if ($this->pdo->inTransaction()) $this->pdo->rollBack(); throw $e; }
    }
}
