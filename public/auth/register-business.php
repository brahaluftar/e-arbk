<?php
declare(strict_types=1);
$app=require dirname(__DIR__,2).'/bootstrap.php';
if($app['auth']->user()!==null)redirect(App\Security\Auth::landingPath($app['auth']->user()));
$token=trim((string)($_REQUEST['token']??''));$service=new App\Security\BusinessRegistrationService($app['pdo'],new App\Service\AuditLogger($app['pdo']));$invite=$service->inspect($token);
if($invite===null){http_response_code(410);render('auth/register-business','Regjistrimi',['invite'=>null,'token'=>'','sso'=>SsoBridge::only()]);return;}
if(SsoBridge::only()){
    // Passwords live only in the SSO: the account is created (or an existing one used) on the public SSO host,
    // then auth/sso-callback.php creates the local BUSINESS account for the invitation kept in the session.
    // Links (GET), not forms: the CSP form-action 'self' blocks a form whose answer redirects to the SSO host.
    $start=(string)($_GET['start']??'');
    if(in_array($start,['create','login'],true)){
        $_SESSION['registration_invite']=$token;
        $options=['login_hint'=>$invite['email']];if($start==='create')$options['prompt']='create';
        try{header('Location: '.SsoBridge::signupLoginUrl('/portal/index.php',$options),true,302);exit;}
        catch(Throwable $e){error_log('arbk sso signup: '.$e->getMessage());flash('error','Shërbimi i llogarisë së Prishtinës nuk u arrit. Provoni përsëri pas pak.');}
    }
    render('auth/register-business','Regjistrimi',['invite'=>$invite,'token'=>$token,'sso'=>true]);return;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!$app['csrf']->verify($_POST['_csrf']??null)){http_response_code(400);exit('Invalid request.');}
    try{$service->register($token,(string)($_POST['full_name']??''),(string)($_POST['password']??''),(string)($_POST['password_confirmation']??''),(string)($_POST['registration_number']??''));flash('success','Llogaria u krijua dhe kërkesa për lidhjen me biznesin u dërgua për aprovim. Tani mund të hyni.');redirect('/auth/login.php');}
    catch(DomainException $e){flash('error',$e->getMessage());}
}
render('auth/register-business','Regjistrimi',['invite'=>$invite,'token'=>$token,'sso'=>false]);
