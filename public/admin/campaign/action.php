<?php
declare(strict_types=1);
$app=require dirname(__DIR__,3).'/bootstrap.php';$user=$app['auth']->requireRole(['ADMIN']);require_post();
$service=new App\Campaign\CampaignService($app['pdo'],new App\Service\AuditLogger($app['pdo']));
$campaign=$service->newYear((int)$user['id']);$cid=(int)$campaign['id'];$actor=(int)$user['id'];
$n=static fn(int $v):string=>number_format($v,0,',','.');
try{
    switch((string)($_POST['op']??'')){
        case 'prepare': $r=$service->prepareRecipients($cid,$actor);flash('success','Marrës të rinj: '.$n($r['added']).' · lidhje me biznese: '.$n($r['links']).'.');break;
        case 'start': $service->setStatus($cid,'RUNNING',$actor);flash('success','Dërgimi u nis. Shkon vetëm te adresat në radhë, brenda orarit dhe kufirit ditor.');break;
        case 'pause': $service->setStatus($cid,'PAUSED',$actor);flash('success','Dërgimi u ndal.');break;
        case 'settings': $service->updateSettings($cid,$_POST,$actor);flash('success','Cilësimet u ruajtën.');break;
        case 'pilot': $r=$service->queuePilot($cid,(int)($_POST['random']??0),preg_split('/[\s,;]+/',(string)($_POST['internal']??''))?:[],$actor);flash('success','Piloti në radhë: '.$n($r['random']).' adresa rastësore dhe '.$n($r['internal']).' të brendshme.');break;
        case 'queue': $k=$service->queueSector($cid,(string)($_POST['sector']??''),$actor);flash('success','Në radhë: '.$n($k).' adresa.');break;
        case 'unqueue': $k=$service->unqueueSector($cid,(string)($_POST['sector']??''),$actor);flash('success','U hoqën nga radha: '.$n($k).' adresa.');break;
        case 'retry': $k=$service->retrySoftBounces($cid,$actor);flash('success','Riprovë për '.$n($k).' kthime të përkohshme.');break;
        default: flash('error','Veprimi nuk njihet.');
    }
}catch(DomainException $e){flash('error',$e->getMessage());}
catch(Throwable $e){error_log($e->__toString());flash('error','Veprimi nuk u krye.');}
redirect('/admin/campaign/index.php');
