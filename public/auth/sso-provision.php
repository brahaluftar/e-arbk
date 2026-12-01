<?php
declare(strict_types=1);
// User management from the SSO administration (server to server, signed by the SSO; no CSRF).
// Staff roles only (OFFICIAL, READ_ONLY, ADMIN), one per account as on the Users page; business accounts are not changed here.
$app = require dirname(__DIR__, 2) . '/bootstrap.php';
$pdo = $app['pdo'];
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$audit = new App\Service\AuditLogger($pdo);
$roles = App\Service\UserManagementService::ROLES;

$q = static function (string $sql, array $p = []) use ($pdo): PDOStatement {
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st;
};
$find = static function (array $d) use ($q): ?array {
    $id = (int) ($d['local_id'] ?? 0);
    $row = $id > 0 ? $q('SELECT id, email, full_name, role_code, is_active FROM dbo.app_users WHERE id = :id', ['id' => $id])->fetch(PDO::FETCH_ASSOC) : false;
    if ($row === false && ($e = trim((string) ($d['email'] ?? ''))) !== '') {
        $row = $q('SELECT id, email, full_name, role_code, is_active FROM dbo.app_users WHERE normalized_email = :e', ['e' => mb_strtoupper($e, 'UTF-8')])->fetch(PDO::FETCH_ASSOC);
    }
    return $row === false ? null : $row;
};
$admins = static fn (): int => (int) $q("SELECT COUNT(*) FROM dbo.app_users WHERE role_code = 'ADMIN' AND is_active = 1")->fetchColumn();
$actorId = static function (string $actor) use ($q): ?int {
    $id = $actor === '' ? false : $q('SELECT id FROM dbo.app_users WHERE normalized_email = :e', ['e' => mb_strtoupper(trim($actor), 'UTF-8')])->fetchColumn();
    return $id === false ? null : (int) $id;
};

SsoBridge::provision(static function (string $op, array $d, string $actor) use ($q, $find, $admins, $actorId, $audit, $roles): array {
    switch ($op) {
        case 'catalog':
            return ['roles' => array_map(static fn ($c, $n) => ['code' => $c, 'name' => $n, 'scope' => null], array_keys($roles), $roles),
                'scopes' => [], 'single' => true, 'role_optional' => false, 'can_deactivate' => true];
        case 'get':
            $u = $find($d);
            return ['user' => $u === null ? null : ['local_id' => (string) $u['id'], 'username' => (string) $u['email'], 'email' => (string) $u['email'],
                'name' => (string) $u['full_name'], 'active' => (int) $u['is_active'] === 1,
                'roles' => [['role' => (string) $u['role_code'], 'name' => $roles[$u['role_code']] ?? ($u['role_code'] === 'BUSINESS' ? 'Biznes' : (string) $u['role_code']), 'scope' => '', 'fixed' => true]]]];
        case 'upsert':
            $email = mb_strtolower(trim((string) ($d['email'] ?? '')), 'UTF-8');
            $role = (string) ($d['role'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Emaili nuk është i vlefshëm.');
            }
            if ($role !== '' && !array_key_exists($role, $roles)) {
                throw new RuntimeException('Roli nuk është valid.');
            }
            $u = $find($d);
            if ($u === null) {
                if ($role === '') {
                    throw new RuntimeException('Zgjidhni rolin për llogarinë e re.');
                }
                $id = (int) $q('INSERT dbo.app_users(email,normalized_email,full_name,role_code,is_active,password_hash) OUTPUT inserted.id VALUES(:email,:n,:name,:role,1,:h)',
                    ['email' => $email, 'n' => mb_strtoupper($email, 'UTF-8'), 'name' => mb_substr(trim((string) ($d['name'] ?? '')) ?: $email, 0, 200), 'role' => $role, 'h' => SsoBridge::unusablePasswordHash()])->fetchColumn();
                $audit->record($actorId($actor), 'USER_CREATED', 'APP_USER', (string) $id, null, ['role' => $role, 'active' => true], ['via' => 'sso-admin', 'by' => $actor]);
            } else {
                $id = (int) $u['id'];
                if ($u['role_code'] === 'BUSINESS' && $role !== '') {
                    throw new RuntimeException('Kjo është llogari biznesi; rolet e stafit jepen me llogari të veçantë.');
                }
                $newRole = $role !== '' ? $role : (string) $u['role_code'];
                if ($u['role_code'] === 'ADMIN' && $newRole !== 'ADMIN' && $admins() <= 1) {
                    throw new RuntimeException('Duhet të mbetet të paktën një administrator në e-ARBK.');
                }
                $q('UPDATE dbo.app_users SET role_code = :r, is_active = 1, auth_version = auth_version + 1 WHERE id = :id', ['r' => $newRole, 'id' => $id]);
                $audit->record($actorId($actor), 'USER_UPDATED', 'APP_USER', (string) $id, ['role' => $u['role_code'], 'active' => (bool) $u['is_active']],
                    ['role' => $newRole, 'active' => true], ['via' => 'sso-admin', 'by' => $actor]);
            }
            return ['user' => ['local_id' => (string) $id, 'username' => $email]];
        case 'deactivate':
            $u = $find(['local_id' => $d['local_id'] ?? 0]);
            if ($u === null) {
                throw new RuntimeException('Përdoruesi nuk u gjet.');
            }
            if ($u['role_code'] === 'ADMIN' && $admins() <= 1) {
                throw new RuntimeException('Duhet të mbetet të paktën një administrator në e-ARBK.');
            }
            $q('UPDATE dbo.app_users SET is_active = 0, auth_version = auth_version + 1 WHERE id = :id', ['id' => (int) $u['id']]);
            $audit->record($actorId($actor), 'USER_UPDATED', 'APP_USER', (string) $u['id'], ['active' => (bool) $u['is_active']], ['active' => false], ['via' => 'sso-admin', 'by' => $actor]);
            return ['changed' => 1];
    }
    throw new RuntimeException('Veprim i panjohur.');
});
