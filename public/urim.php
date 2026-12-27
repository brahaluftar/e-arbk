<?php
declare(strict_types=1);
// The page behind the New Year campaign link: confirm the e-mail, self-declare, register through the SSO, opt out.
$app=require dirname(__DIR__).'/bootstrap.php';
$token=(string)($_GET['t']??$_POST['t']??'');
$landing=new App\Campaign\CampaignLanding($app['pdo'],new App\Service\AuditLogger($app['pdo']));
$recipient=$landing->find($token);
if($recipient===null){http_response_code(410);render('public/urim','Urimi 2027',['recipient'=>null]);return;}
$rid=(int)$recipient['id'];$self='/urim.php?t='.rawurlencode($token);
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!$app['csrf']->verify($_POST['_csrf']??null)){http_response_code(400);exit('Invalid request.');}
    $op=(string)($_POST['op']??'');
    try{
        if($op==='confirm'){$landing->confirm($rid,'button');flash('success','Faleminderit! Emaili juaj u konfirmua.');}
        elseif($op==='declare'){$landing->declare($recipient,(int)($_POST['business_id']??0),$_POST,hash('sha256',(string)($_SERVER['REMOTE_ADDR']??'')));flash('success','Faleminderit! Vetëdeklarimi u dërgua. Zyrtari i Komunës e shqyrton para se të ruhet.');}
        elseif($op==='notmine'){$landing->notMine($rid);flash('success','Faleminderit për njoftimin. Nuk do t’ju shkruajmë më për këtë biznes.');}
        elseif($op==='unsubscribe'){$landing->unsubscribe($rid);flash('success','U çregjistruat nga njoftimet e tilla. Faturat dhe njoftimet zyrtare vazhdojnë të vijnë.');}
    }catch(DomainException $e){flash('error',$e->getMessage());}
    catch(Throwable $e){error_log($e->__toString());flash('error','Veprimi nuk u krye. Provoni përsëri pas pak.');}
    redirect($self);
}
$landing->opened($rid);
$register=(string)($_GET['register']??'');
if(in_array($register,['create','login'],true)&&SsoBridge::only()){
    // A link (GET): the CSP form-action 'self' blocks forms that redirect to the SSO host.
    try{
        $invite=(new App\Security\BusinessRegistrationService($app['pdo'],new App\Service\AuditLogger($app['pdo'])))->invite((string)$recipient['email'],(int)$recipient['campaign_owner'],7*24);
        $_SESSION['registration_invite']=$invite['token'];$_SESSION['campaign_recipient']=$rid;
        $options=['login_hint'=>(string)$recipient['email']];if($register==='create')$options['prompt']='create';
        header('Location: '.SsoBridge::signupLoginUrl('/portal/index.php',$options),true,302);exit;
    }catch(Throwable $e){error_log('arbk campaign register: '.$e->getMessage());flash('error','Shërbimi i llogarisë së Prishtinës nuk u arrit. Provoni përsëri pas pak.');redirect($self);}
}
$action=(string)($_GET['a']??'');
$businesses=$landing->businesses($rid);
render('public/urim','Urimi 2027',['recipient'=>$recipient,'businesses'=>$businesses,'token'=>$token,'action'=>in_array($action,['notmine','unsubscribe'],true)?$action:'']);
