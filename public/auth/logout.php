<?php
declare(strict_types=1);
$app=require dirname(__DIR__,2).'/bootstrap.php';
if($_SERVER['REQUEST_METHOD']!=='POST'||!$app['csrf']->verify($_POST['_csrf']??null)){http_response_code(400);exit('Invalid request.');}
$ssoToken=(string)($_SESSION['_sso']['id_token']??'');$app['auth']->logout();
$ssoLogout=SsoBridge::logoutUrl($ssoToken);
if($ssoLogout===null) redirect('/auth/login.php');
// Logout of every app through the SSO. A page instead of a redirect: the form's CSP (form-action 'self') does not allow a redirect to another site.
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="sq"><head><meta charset="utf-8"><meta http-equiv="refresh" content="0;url='.e($ssoLogout).'"><title>Dalja</title></head><body><p><a href="'.e($ssoLogout).'">Vazhdo te dalja nga të gjitha aplikacionet</a></p></body></html>';
