<?php
declare(strict_types=1);
$app=require dirname(__DIR__,3).'/bootstrap.php';$user=$app['auth']->requireEditor();
$review=new App\Campaign\DeclarationReview($app['pdo'],new App\Service\AuditLogger($app['pdo']));
if($_SERVER['REQUEST_METHOD']==='POST'){
    require_post();
    try{$review->review((int)($_POST['id']??0),($_POST['decision']??'')==='approve',(int)$user['id'],(string)($_POST['note']??''));flash('success',($_POST['decision']??'')==='approve'?'Vetëdeklarimi u pranua dhe të dhënat u përditësuan.':'Vetëdeklarimi u refuzua.');}
    catch(DomainException $e){flash('error',$e->getMessage());}catch(Throwable $e){error_log($e->__toString());flash('error','Veprimi nuk u krye.');}
    redirect('/admin/campaign/declarations.php');
}
$items=$review->pending();
render('admin/campaign/declarations','Vetëdeklarimet',compact('items'));
