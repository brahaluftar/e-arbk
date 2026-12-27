<?php
declare(strict_types=1);

use App\Security\BusinessRegistrationService;
use App\Service\AuditLogger;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Business self-registration through the Prishtina SSO (no local password). */
final class BusinessRegistrationSsoTest extends TestCase
{
    private const TOKEN = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ';

    /** @return array{0: BusinessRegistrationService, 1: ArrayObject} */
    private function service(bool $inviteValid = true, bool $emailTaken = false): array
    {
        $calls = new ArrayObject();
        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('commit')->willReturn(true);
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($calls, $inviteValid, $emailTaken) {
            $st = $this->createMock(PDOStatement::class);
            $st->method('execute')->willReturnCallback(function (?array $p = null) use ($calls, $sql) { $calls[] = [$sql, $p ?? []]; return true; });
            $st->method('fetch')->willReturn(str_contains($sql, 'business_registration_invites') && $inviteValid ? ['id' => 5, 'email' => 'info@biznes.test'] : false);
            $st->method('fetchColumn')->willReturn(str_contains($sql, 'SELECT 1 FROM dbo.app_users') ? ($emailTaken ? 1 : false) : 42);
            return $st;
        });
        return [new BusinessRegistrationService($pdo, new AuditLogger($pdo)), $calls];
    }

    public function testCreatesBusinessAccountForTheSsoEmailAndConsumesTheInvite(): void
    {
        [$service, $calls] = $this->service();
        $this->assertSame(42, $service->registerSso(self::TOKEN, ' Arber@Example.test ', 'Arbër Krasniqi'));
        $insert = array_values(array_filter((array) $calls, fn ($c) => str_contains($c[0], 'INSERT dbo.app_users')))[0];
        $this->assertStringContainsString("'BUSINESS'", $insert[0]);
        $this->assertSame('Arber@Example.test', $insert[1]['email']);
        $this->assertSame('ARBER@EXAMPLE.TEST', $insert[1]['normalized']);
        $this->assertSame('Arbër Krasniqi', $insert[1]['name']);
        $this->assertTrue(password_get_info($insert[1]['password'])['algo'] !== null, 'stores an unusable hash, never a known password');
        $consumed = array_filter((array) $calls, fn ($c) => str_contains($c[0], 'SET consumed_at') && $c[1] === ['user' => 42, 'id' => 5]);
        $this->assertCount(1, $consumed);
    }

    public function testRejectsAnEmailThatAlreadyHasAnAccount(): void
    {
        [$service] = $this->service(true, true);
        $this->expectException(DomainException::class);
        $service->registerSso(self::TOKEN, 'info@biznes.test', 'X');
    }

    public function testRejectsAnExpiredOrUsedInvite(): void
    {
        [$service] = $this->service(false);
        $this->expectExceptionMessage('ka skaduar');
        $service->registerSso(self::TOKEN, 'info@biznes.test', 'X');
    }

    public function testRejectsAMalformedTokenBeforeTouchingTheDatabase(): void
    {
        [$service, $calls] = $this->service();
        try { $service->registerSso('short', 'info@biznes.test', 'X'); $this->fail('expected exception'); }
        catch (DomainException) {}
        $this->assertCount(0, $calls);
    }

    public function testFallsBackToTheEmailWhenTheSsoGivesNoName(): void
    {
        [$service, $calls] = $this->service();
        $service->registerSso(self::TOKEN, 'info@biznes.test', '  ');
        $insert = array_values(array_filter((array) $calls, fn ($c) => str_contains($c[0], 'INSERT dbo.app_users')))[0];
        $this->assertSame('info@biznes.test', $insert[1]['name']);
    }

    #[RunInSeparateProcess]
    public function testSignupLoginsUseThePublicIssuerAndOthersTheStaffIssuer(): void
    {
        $file = sys_get_temp_dir() . '/arbk-sso-signup-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($file, "<?php return ['SSO_MODE'=>'only','SSO_CLIENT_ID'=>'arbk','SSO_CLIENT_SECRET'=>'x','SSO_CACHE_DIR'=>sys_get_temp_dir(),'SSO_ISSUER'=>'https://sso.kryeqyteti.net','SSO_SIGNUP_ISSUER'=>'https://sso.prishtinaonline.com','SSO_REDIRECT_URI'=>'https://biznes.kryeqyteti.net/auth/sso-callback.php','SSO_POST_LOGOUT'=>'https://biznes.kryeqyteti.net/'];");
        putenv('SSO_BRIDGE_CONFIG=' . $file);
        require_once dirname(__DIR__) . '/lib/sso/SsoClient.php';
        require_once dirname(__DIR__) . '/lib/sso/SsoBridge.php';
        $_SESSION = ['_sso_signup' => ['state-from-signup' => time()]];
        $this->assertSame('https://sso.prishtinaonline.com', SsoBridge::signupClient()->issuer());
        $this->assertSame('https://sso.kryeqyteti.net', SsoBridge::client()->issuer());
        $this->assertSame('https://sso.prishtinaonline.com', SsoBridge::callbackClient('state-from-signup')->issuer());
        $this->assertSame('https://sso.kryeqyteti.net', SsoBridge::callbackClient('some-other-state')->issuer());
        $this->assertFalse(SsoBridge::isSignupState(''));
        unlink($file);
    }

    #[RunInSeparateProcess]
    public function testWithoutASignupIssuerTheStaffIssuerIsUsed(): void
    {
        $file = sys_get_temp_dir() . '/arbk-sso-signup-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($file, "<?php return ['SSO_MODE'=>'only','SSO_CLIENT_ID'=>'arbk','SSO_CLIENT_SECRET'=>'x','SSO_CACHE_DIR'=>sys_get_temp_dir(),'SSO_ISSUER'=>'https://sso.kryeqyteti.net','SSO_REDIRECT_URI'=>'https://biznes.kryeqyteti.net/auth/sso-callback.php'];");
        putenv('SSO_BRIDGE_CONFIG=' . $file);
        require_once dirname(__DIR__) . '/lib/sso/SsoClient.php';
        require_once dirname(__DIR__) . '/lib/sso/SsoBridge.php';
        $this->assertSame('https://sso.kryeqyteti.net', SsoBridge::signupClient()->issuer());
        unlink($file);
    }
}
