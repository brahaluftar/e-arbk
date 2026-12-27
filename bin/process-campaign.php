<?php
declare(strict_types=1);
// Sends this minute's queued campaign e-mails (cron, every minute, with flock). Nothing is sent unless an
// administrator started the campaign and put addresses in the queue.
if(PHP_SAPI!=='cli')exit("CLI only.\n");
$app=require dirname(__DIR__).'/bootstrap.php';
$root=dirname(__DIR__);$config=$app['config'];
$sender=$config->string('CAMPAIGN_SENDER_MAILBOX')?:$config->string('GRAPH_SENDER_MAILBOX');
$service=new App\Campaign\CampaignSender($app['pdo'],new App\Service\AuditLogger($app['pdo']),new App\Service\GraphMailer($config),
    new App\Campaign\CampaignMail($root.'/templates/email/urimi-2027.php',$config->string('APP_URL')),$sender,$root.'/public/logo_prishtina.png');
foreach($service->tick() as $r){if($r['sent']||$r['failed']||str_starts_with($r['note'],'paused'))echo gmdate('Y-m-d H:i:s')." {$r['campaign']}: sent {$r['sent']}, failed {$r['failed']} {$r['note']}\n";}
