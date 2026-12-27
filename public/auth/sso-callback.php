<?php
declare(strict_types=1);
$app = require dirname(__DIR__, 2) . '/bootstrap.php';
$state = (string) ($_GET['state'] ?? '');
$signup = SsoBridge::isSignupState($state); // started from the business registration page (public SSO host)
try {
    $r = SsoBridge::callbackClient($state)->handleCallback($_GET);
} catch (PrishtinaSso\SsoException $e) {
    error_log('arbk sso: ' . $e->reason . ' ' . $e->getMessage());
    flash('error', SsoBridge::errorText($e->reason));
    redirect('/auth/login.php');
}
unset($_SESSION['_sso_signup'][$state]);
$c = $r['claims'];
// The import link gives the local account; otherwise the active account with the same e-mail.
$id = isset($c['app_user_id']) && ctype_digit((string) $c['app_user_id']) ? (int) $c['app_user_id'] : 0;
if ($id === 0) {
    $st = $app['pdo']->prepare('SELECT id FROM dbo.app_users WHERE normalized_email = :e AND is_active = 1');
    $st->execute(['e' => mb_strtoupper(trim((string) ($c['email'] ?? '')), 'UTF-8')]);
    $id = (int) ($st->fetchColumn() ?: 0);
}
// No account yet, but the person came through a business invitation: create the BUSINESS account now.
$invite = (string) ($_SESSION['registration_invite'] ?? '');
$created = false;
if ($id === 0 && $invite !== '') {
    if (($c['email_verified'] ?? false) !== true) {
        flash('error', 'Emaili i llogarisë suaj të Prishtinës nuk është verifikuar ende. Verifikojeni dhe provoni përsëri.');
        redirect('/auth/register-business.php?token=' . rawurlencode($invite));
    }
    try {
        $id = (new App\Security\BusinessRegistrationService($app['pdo'], new App\Service\AuditLogger($app['pdo'])))
            ->registerSso($invite, (string) ($c['email'] ?? ''), (string) ($c['name'] ?? ''));
        unset($_SESSION['registration_invite']);
        $created = true;
        if (empty($_SESSION['campaign_recipient'])) flash('success', 'Llogaria u krijua. Shkruani numrin unik të biznesit (NRBIZ) për ta lidhur llogarinë me biznesin tuaj.');
    } catch (DomainException $e) {
        unset($_SESSION['registration_invite']);
        flash('error', $e->getMessage());
        redirect('/auth/login.php');
    }
} elseif ($id !== 0 && $invite !== '') {
    unset($_SESSION['registration_invite']); // already has an account: the invitation is not needed
}
if ($id === 0 || !$app['auth']->loginUserId($id)) {
    flash('error', SsoBridge::errorText($id === 0 ? 'no_account' : 'inactive'));
    redirect('/auth/login.php');
}
SsoBridge::remember($r, $signup);
// Came from the campaign link: confirm the address and ask for the link to its businesses (approved by an official).
$campaignRecipient = (int) ($_SESSION['campaign_recipient'] ?? 0);
unset($_SESSION['campaign_recipient']);
if ($campaignRecipient > 0) {
    try {
        (new App\Campaign\CampaignLanding($app['pdo'], new App\Service\AuditLogger($app['pdo'])))->afterLogin($id, $campaignRecipient, $created);
        if ($created) flash('success', 'Llogaria u krijua dhe kërkesa për lidhjen me biznesin tuaj u dërgua për aprovim.');
    } catch (Throwable $e) {
        error_log('arbk campaign after login: ' . $e->getMessage());
    }
}
$user = $app['auth']->user();
redirect($r['return_to'] !== '/' ? $r['return_to'] : App\Security\Auth::landingPath($user ?? ['role_code' => 'BUSINESS']));
