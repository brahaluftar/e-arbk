<?php
declare(strict_types=1);
// Reads bounce messages from CAMPAIGN_BOUNCE_MAILBOX and marks the campaign addresses (cron, every 10 minutes).
if(PHP_SAPI!=='cli')exit("CLI only.\n");
$app=require dirname(__DIR__).'/bootstrap.php';
$r=(new App\Campaign\BounceReader($app['pdo'],new App\Service\AuditLogger($app['pdo']),new App\Service\GraphMailer($app['config']),$app['config']->string('CAMPAIGN_BOUNCE_MAILBOX')))->tick();
if($r['read']||$r['unmatched']||($r['note']!==''&&($argv[1]??'')==='-v'))echo gmdate('Y-m-d H:i:s')." bounces read {$r['read']}: hard {$r['hard']}, soft {$r['soft']}, unmatched {$r['unmatched']} {$r['note']}\n";
