<?php
declare(strict_types=1);
// Addresses that do not exist (permanent bounce), with the businesses' phone numbers, for follow-up by phone.
$app=require dirname(__DIR__,3).'/bootstrap.php';$user=$app['auth']->requireRole(['ADMIN']);
$campaign=(new App\Campaign\CampaignService($app['pdo'],new App\Service\AuditLogger($app['pdo'])))->newYear((int)$user['id']);
$st=$app['pdo']->prepare("SELECT r.email,r.bounce_code,r.bounced_at,r.sector,a.Emri business,LTRIM(RTRIM(a.NRBIZ)) nrbiz,a.NUMRI_TELEFONIT phone,a.ADRESA address
    FROM dbo.email_campaign_recipients r JOIN dbo.email_campaign_recipient_businesses b ON b.recipient_id=r.id JOIN dbo.ARBK_LIST a ON a.REGULATION_ID=b.business_id
    WHERE r.campaign_id=:cid AND r.status_code='BOUNCED_HARD' ORDER BY r.sector,a.Emri");
$st->execute(['cid'=>$campaign['id']]);
$columns=['business'=>'Biznesi','nrbiz'=>'Nr. i biznesit','phone'=>'Telefoni','address'=>'Adresa','email'=>'Email-i që nuk ekziston','bounce_code'=>'Kodi','bounced_at'=>'Data e kthimit (UTC)','sector'=>'Sektori'];
$temporary=tempnam(sys_get_temp_dir(),'arbk_bounces_');if($temporary===false){http_response_code(500);exit('Export failed.');}
try{
    session_write_close();(new App\Export\XlsxWriter())->write($temporary,$columns,$st->fetchAll(PDO::FETCH_ASSOC),'Pa email valid');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header('Content-Disposition: attachment; filename="email-qe-nuk-ekzistojne_'.date('Y-m-d').'.xlsx"');header('Content-Length: '.filesize($temporary));header('Cache-Control: private, no-store');readfile($temporary);
}finally{if(is_file($temporary))unlink($temporary);}
