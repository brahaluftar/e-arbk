<?php
declare(strict_types=1);

namespace App\Security;

use App\Service\AuditLogger;
use DomainException;
use PDO;
use Throwable;

final class BusinessRegistrationService
{
    /** Invitation lifetime; the emailed action link uses the same number of days. */
    public const INVITE_DAYS = 7;

    public function __construct(private PDO $pdo,private AuditLogger $audit) {}

    /** @return array{id:int,token:string,email:string} */
    public function invite(string $email,int $actorId,int $ttlHours=self::INVITE_DAYS*24): array
    {
        $email=trim($email);if(filter_var($email,FILTER_VALIDATE_EMAIL)===false)throw new DomainException('Emaili nuk është valid.');
        $token=rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');$hash=hash('sha256',$token);
        $statement=$this->pdo->prepare('INSERT dbo.business_registration_invites(email,normalized_email,token_hash,expires_at,created_by_user_id) OUTPUT inserted.id VALUES(:email,:normalized,CONVERT(binary(32),:hash,2),DATEADD(hour,CONVERT(int,:hours),SYSUTCDATETIME()),:actor)');
        $statement->execute(['email'=>$email,'normalized'=>mb_strtoupper($email,'UTF-8'),'hash'=>$hash,'hours'=>max(1,min(720,$ttlHours)),'actor'=>$actorId]);
        $inviteId=(int)$statement->fetchColumn();
        $statement->closeCursor();
        $this->audit->record($actorId,'BUSINESS_REGISTRATION_INVITED','BUSINESS_REGISTRATION_INVITE',(string)$inviteId,null,['email'=>$email]);
        return ['id'=>$inviteId,'token'=>$token,'email'=>$email];
    }

    /** @return array{email:string}|null */
    public function inspect(string $token,bool $markOpened=true): ?array
    {
        if(preg_match('/\A[A-Za-z0-9_-]{43}\z/',$token)!==1)return null;
        $statement=$this->pdo->prepare('SELECT id,email FROM dbo.business_registration_invites WHERE token_hash=CONVERT(binary(32),:hash,2) AND consumed_at IS NULL AND expires_at>SYSUTCDATETIME()');$statement->execute(['hash'=>hash('sha256',$token)]);$row=$statement->fetch();
        if(!is_array($row))return null;
        if($markOpened)$this->pdo->prepare('UPDATE dbo.business_registration_invites SET opened_at=COALESCE(opened_at,SYSUTCDATETIME()) WHERE id=:id')->execute(['id'=>$row['id']]);
        return ['email'=>(string)$row['email']];
    }

    /**
     * Registration through the Prishtina SSO (SSO_MODE only): the person proved the invitation link and an e-mail the
     * SSO verified. Creates the BUSINESS account for the SSO e-mail with no usable local password and consumes the
     * invitation. The business is linked afterwards from the portal (NRBIZ request, approved by an official).
     */
    public function registerSso(string $token,string $email,string $name): int
    {
        $email=trim($email);if(filter_var($email,FILTER_VALIDATE_EMAIL)===false||mb_strlen($email)>254)throw new DomainException('Llogaria e Prishtinës nuk ka email valid.');
        $name=trim($name);if($name===''||mb_strlen($name)>200)$name=mb_substr($email,0,200);
        if(preg_match('/\A[A-Za-z0-9_-]{43}\z/',$token)!==1)throw new DomainException('Linku i regjistrimit nuk është valid.');
        $normalized=mb_strtoupper($email,'UTF-8');
        $this->pdo->beginTransaction();
        try{
            $statement=$this->pdo->prepare('SELECT id,email FROM dbo.business_registration_invites WITH(UPDLOCK,HOLDLOCK) WHERE token_hash=CONVERT(binary(32),:hash,2) AND consumed_at IS NULL AND expires_at>SYSUTCDATETIME()');$statement->execute(['hash'=>hash('sha256',$token)]);$invite=$statement->fetch();if(!is_array($invite))throw new DomainException('Linku i regjistrimit ka skaduar ose është përdorur.');
            $duplicate=$this->pdo->prepare('SELECT 1 FROM dbo.app_users WHERE normalized_email=:email');$duplicate->execute(['email'=>$normalized]);if($duplicate->fetchColumn()!==false)throw new DomainException('Ekziston tashmë një llogari me këtë email. Hyni me llogarinë e Prishtinës.');
            $insert=$this->pdo->prepare("INSERT dbo.app_users(email,normalized_email,password_hash,full_name,role_code,is_active) OUTPUT inserted.id VALUES(:email,:normalized,:password,:name,'BUSINESS',1)");
            $insert->execute(['email'=>$email,'normalized'=>$normalized,'password'=>password_hash(bin2hex(random_bytes(32)),PASSWORD_DEFAULT),'name'=>$name]);$userId=(int)$insert->fetchColumn();
            $this->pdo->prepare('UPDATE dbo.business_registration_invites SET consumed_at=SYSUTCDATETIME(),consumed_by_user_id=:user WHERE id=:id')->execute(['user'=>$userId,'id'=>$invite['id']]);
            $this->audit->record($userId,'BUSINESS_USER_REGISTERED','APP_USER',(string)$userId,null,['email'=>$email,'invited_email'=>$invite['email'],'via'=>'SSO']);
            $this->pdo->commit();return $userId;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function register(string $token,string $name,string $password,string $confirmation,string $registrationNumber): int
    {
        $name=trim($name);if($name===''||mb_strlen($name)>200)throw new DomainException('Emri është i detyrueshëm.');
        $registrationNumber=trim($registrationNumber);if($registrationNumber===''||mb_strlen($registrationNumber)>50)throw new DomainException('Numri unik i biznesit (NRBIZ) është i detyrueshëm.');
        if(mb_strlen($password)<12||strlen($password)>72||!hash_equals($password,$confirmation))throw new DomainException('Fjalëkalimi duhet të ketë 12–72 karaktere dhe konfirmimi duhet të përputhet.');
        if(preg_match('/\A[A-Za-z0-9_-]{43}\z/',$token)!==1)throw new DomainException('Linku i regjistrimit nuk është valid.');
        $this->pdo->beginTransaction();
        try{
            $statement=$this->pdo->prepare('SELECT id,email,normalized_email FROM dbo.business_registration_invites WITH(UPDLOCK,HOLDLOCK) WHERE token_hash=CONVERT(binary(32),:hash,2) AND consumed_at IS NULL AND expires_at>SYSUTCDATETIME()');$statement->execute(['hash'=>hash('sha256',$token)]);$invite=$statement->fetch();if(!is_array($invite))throw new DomainException('Linku i regjistrimit ka skaduar ose është përdorur.');
            $duplicate=$this->pdo->prepare('SELECT 1 FROM dbo.app_users WHERE normalized_email=:email');$duplicate->execute(['email'=>$invite['normalized_email']]);if($duplicate->fetchColumn()!==false)throw new DomainException('Ekziston një llogari me këtë email. Përdorni reset password.');
            $insert=$this->pdo->prepare("INSERT dbo.app_users(email,normalized_email,password_hash,full_name,role_code,is_active) OUTPUT inserted.id VALUES(:email,:normalized,:password,:name,'BUSINESS',1)");
            $insert->execute(['email'=>$invite['email'],'normalized'=>$invite['normalized_email'],'password'=>password_hash($password,PASSWORD_DEFAULT),'name'=>$name]);$userId=(int)$insert->fetchColumn();
            $businessStatement=$this->pdo->prepare('SELECT REGULATION_ID,Emri FROM dbo.ARBK_LIST WITH(UPDLOCK,HOLDLOCK) WHERE LTRIM(RTRIM(NRBIZ))=:nrbiz');$businessStatement->execute(['nrbiz'=>$registrationNumber]);$business=$businessStatement->fetch();
            if(!is_array($business))throw new DomainException('Nuk u gjet biznes me këtë NRBIZ.');
            $request=$this->pdo->prepare("INSERT dbo.business_access_requests(user_id,business_id,status_code) OUTPUT inserted.id VALUES(:user,:business,'PENDING')");$request->execute(['user'=>$userId,'business'=>$business['REGULATION_ID']]);$requestId=(int)$request->fetchColumn();
            $this->pdo->prepare('UPDATE dbo.business_registration_invites SET consumed_at=SYSUTCDATETIME(),consumed_by_user_id=:user WHERE id=:id')->execute(['user'=>$userId,'id'=>$invite['id']]);
            $this->audit->record($userId,'BUSINESS_USER_REGISTERED','APP_USER',(string)$userId,null,['email'=>$invite['email']]);
            $this->audit->record($userId,'BUSINESS_ACCESS_REQUESTED','BUSINESS_ACCESS_REQUEST',(string)$requestId,null,['business_id'=>(int)$business['REGULATION_ID'],'business_name'=>$business['Emri'],'nrbiz'=>$registrationNumber]);
            $this->pdo->commit();return $userId;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
}
