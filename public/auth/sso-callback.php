<?php
declare(strict_types=1);
$app = require dirname(__DIR__, 2) . '/bootstrap.php';
try {
    $r = SsoBridge::client()->handleCallback($_GET);
} catch (PrishtinaSso\SsoException $e) {
    error_log('arbk sso: ' . $e->reason . ' ' . $e->getMessage());
    flash('error', SsoBridge::errorText($e->reason));
    redirect('/auth/login.php');
}
$c = $r['claims'];
// The import link gives the local account; otherwise the active account with the same e-mail.
$id = isset($c['app_user_id']) && ctype_digit((string) $c['app_user_id']) ? (int) $c['app_user_id'] : 0;
if ($id === 0) {
    $st = $app['pdo']->prepare('SELECT id FROM dbo.app_users WHERE normalized_email = :e AND is_active = 1');
    $st->execute(['e' => mb_strtoupper(trim((string) ($c['email'] ?? '')), 'UTF-8')]);
    $id = (int) ($st->fetchColumn() ?: 0);
}
if ($id === 0 || !$app['auth']->loginUserId($id)) {
    flash('error', SsoBridge::errorText($id === 0 ? 'no_account' : 'inactive'));
    redirect('/auth/login.php');
}
SsoBridge::remember($r);
$user = $app['auth']->user();
redirect($r['return_to'] !== '/' ? $r['return_to'] : App\Security\Auth::landingPath($user ?? ['role_code' => 'BUSINESS']));
