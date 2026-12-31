<?php
declare(strict_types=1);
$app=require dirname(__DIR__,3).'/bootstrap.php';$user=$app['auth']->requireRole(['ADMIN']);
$audit=new App\Service\AuditLogger($app['pdo']);
$service=new App\Campaign\CampaignService($app['pdo'],$audit);
$campaign=$service->newYear((int)$user['id']);$cid=(int)$campaign['id'];
$now=new DateTimeImmutable('now');
$totals=$service->totals($cid,App\Campaign\CampaignSchedule::startOfTodayUtc($now));
$sectors=$service->sectors($cid);
$pendingDeclarations=(new App\Campaign\DeclarationReview($app['pdo'],$audit))->countPending();
$sender=$app['config']->string('CAMPAIGN_SENDER_MAILBOX')?:$app['config']->string('GRAPH_SENDER_MAILBOX');
$bounceMailbox=$app['config']->string('CAMPAIGN_BOUNCE_MAILBOX');
$bounceState=App\Campaign\BounceReader::readState(dirname(__DIR__,3).'/var/campaign-bounces.json');
$sendDay=App\Campaign\CampaignSchedule::isSendDay($campaign,$now->setTimezone(new DateTimeZone(App\Campaign\CampaignSchedule::TIMEZONE)));
render('admin/campaign/index','Fushata e urimit',compact('campaign','totals','sectors','pendingDeclarations','sender','bounceMailbox','bounceState','sendDay'));
