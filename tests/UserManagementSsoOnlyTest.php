<?php
declare(strict_types=1);

use App\Service\AuditLogger;
use App\Service\UserManagementService;
use App\Support\Config;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Passwords live only in the SSO: with SSO_MODE 'only' the users page never sets a password. */
final class UserManagementSsoOnlyTest extends TestCase
{
    private function ssoOnly(): void
    {
        $file = sys_get_temp_dir() . '/arbk-sso-only-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($file, "<?php return ['SSO_MODE' => 'only'];");
        putenv('SSO_BRIDGE_CONFIG=' . $file);
        require_once dirname(__DIR__) . '/lib/sso/SsoClient.php';
        require_once dirname(__DIR__) . '/lib/sso/SsoBridge.php';
    }

    private function admin(): array
    {
        return ['id'=>1,'email'=>'admin@example.test','normalized_email'=>'ADMIN@EXAMPLE.TEST','full_name'=>'Admin','role_code'=>'ADMIN','is_active'=>1,'version'=>'0x0000000000000001'];
    }

    /** @return array{0: UserManagementService, 1: ArrayObject} */
    private function recording(array $accounts): array
    {
        $calls = new ArrayObject();
        $pdo = $this->createMock(PDO::class);
        $list = $this->createMock(PDOStatement::class);
        $list->method('fetchAll')->willReturn($accounts);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('query')->willReturn($list);
        $pdo->method('commit')->willReturn(true);
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($calls) {
            $st = $this->createMock(PDOStatement::class);
            $st->method('execute')->willReturnCallback(function (?array $params = null) use ($calls, $sql) { $calls[] = [$sql, $params ?? []]; return true; });
            $st->method('fetchColumn')->willReturn(7);
            return $st;
        });
        $service = new UserManagementService($pdo, new AuditLogger($pdo), Config::load(sys_get_temp_dir().'/arbk-no-env-'.bin2hex(random_bytes(8)), ['APP_KEY'=>'test-key']));
        return [$service, $calls];
    }

    #[RunInSeparateProcess]
    public function testNewUserWithoutPasswordGetsAnUnusableHash(): void
    {
        $this->ssoOnly();
        [$service, $calls] = $this->recording([$this->admin()]);
        $id = $service->save(['id'=>'0','full_name'=>'Zyrtar I Ri','email'=>'zyrtar@example.test','role_code'=>'OFFICIAL','is_active'=>'1'], 1);
        self::assertSame(7, $id);
        [$sql, $params] = $calls[0];
        self::assertStringContainsString('INSERT dbo.app_users', $sql);
        self::assertStringStartsWith('$', (string) $params['password']);
        self::assertFalse(password_verify('', (string) $params['password']));
    }

    #[RunInSeparateProcess]
    public function testPostedPasswordIsIgnoredOnEdit(): void
    {
        $this->ssoOnly();
        $official = ['id'=>2,'email'=>'z@example.test','normalized_email'=>'Z@EXAMPLE.TEST','full_name'=>'Z','role_code'=>'OFFICIAL','is_active'=>1,'version'=>'0x0000000000000002'];
        [$service, $calls] = $this->recording([$this->admin(), $official]);
        $service->save(['id'=>'2','full_name'=>'Z','email'=>'z@example.test','role_code'=>'OFFICIAL','is_active'=>'1','version'=>'0x0000000000000002',
            'password'=>'Nje-fjalekalim-i-ri-1','password_confirmation'=>'Nje-fjalekalim-i-ri-1'], 1);
        [$sql, $params] = $calls[0];
        self::assertStringContainsString('UPDATE dbo.app_users', $sql);
        self::assertStringNotContainsString('password_hash', $sql);
        self::assertArrayNotHasKey('password', $params);
    }
}
