<?php
/** Email: New Year 2027 greeting (campaign NEWYEAR2027). Variables: $greetingName, $businesses (list of name/nrbiz),
 *  $link, $notMineLink, $unsubscribeLink. The crest is an inline attachment (cid:stema). */
$h=static fn($v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
?><!doctype html>
<html lang="sq" xmlns="http://www.w3.org/1999/xhtml">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="x-apple-disable-message-reformatting">
<title>Gëzuar Vitin e Ri 2027</title>
<style>
  body{margin:0;padding:0;background:#eef2f6}
  a{color:#0d4778}
  @media (max-width:620px){
    .container{width:100% !important}
    .px{padding-left:20px !important;padding-right:20px !important}
    .h-year{font-size:24px !important}
    .btn a{display:block !important}
  }
  @media (prefers-color-scheme:dark){
    .bg{background:#0f1a25 !important}
  }
</style>
</head>
<body style="margin:0;padding:0;background:#eef2f6;">
<!-- Teksti paraprak (shfaqet në listën e email-eve) -->
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">Urime për ju dhe biznesin tuaj. Dy minuta që të jemi gjithmonë në kontakt.&#8199;&#847;&#8199;&#847;&#8199;&#847;&#8199;&#847;&#8199;&#847;&#8199;&#847;&#8199;&#847;</div>

<table role="presentation" class="bg" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#eef2f6;">
<tr><td align="center" style="padding:24px 12px;">

  <table role="presentation" class="container" width="600" cellpadding="0" cellspacing="0" border="0" style="width:600px;max-width:600px;background:#ffffff;border-radius:8px;overflow:hidden;">

    <!-- Koka -->
    <tr><td class="px" style="background:#0d4778;padding:24px 30px;">
      <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
        <td valign="middle" style="padding-right:16px;"><img src="cid:stema" width="44" alt="Stema e Komunës së Prishtinës" style="display:block;width:44px;height:auto;border:0;"></td>
        <td valign="middle" style="font-family:Arial,Helvetica,sans-serif;color:#ffffff;">
          <div style="font-size:12px;letter-spacing:1px;text-transform:uppercase;opacity:.85;">Komuna e Prishtinës</div>
          <div class="h-year" style="font-family:Georgia,'Times New Roman',serif;font-size:28px;font-weight:bold;line-height:1.15;">Gëzuar Vitin e Ri <span style="color:#f5b942;">2027</span></div>
        </td>
      </tr></table>
    </td></tr>
    <!-- Shirit -->
    <tr><td style="height:6px;line-height:6px;font-size:0;background:#f5b942;">&nbsp;</td></tr>

    <!-- Trupi -->
    <tr><td class="px" style="padding:28px 30px 8px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#142536;">
      <p style="margin:0 0 14px;">Të nderuar përfaqësues të <b><?=$h($greetingName)?></b>,</p>
      <p style="margin:0 0 14px;">Në emër të Komunës së Prishtinës ju urojmë një vit 2027 të mbarë, me shëndet dhe suksese për ju, stafin dhe biznesin tuaj. Faleminderit që jeni pjesë e jetës ekonomike të kryeqytetit.</p>
      <p style="margin:0 0 18px;">Në vitin e ri duam t’ju njoftojmë më shpejt për faturat, lejet dhe afatet. Ju lutemi konfirmoni që ky email është i saktë dhe kontrolloni të dhënat e biznesit tuaj. Zgjat më pak se dy minuta.</p>
    </td></tr>

    <!-- Biznesi/bizneset -->
    <tr><td class="px" style="padding:0 30px 20px;">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#edf5fb;border-radius:6px;">
        <tr><td style="padding:12px 14px;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.5;color:#30475d;">
          <?php foreach($businesses as $i=>$b):?><?=$i>0?'<br>':''?><b style="color:#082e51;"><?=$h($b['name'])?></b> · Nr. i biznesit <?=$h($b['nrbiz'])?><?php endforeach;?>
        </td></tr>
      </table>
    </td></tr>

    <!-- Butoni -->
    <tr><td class="px btn" align="left" style="padding:0 30px 22px;">
      <!--[if mso]><v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" href="<?=$h($link)?>" style="height:46px;v-text-anchor:middle;width:330px;" arcsize="12%" fillcolor="#0d4778" stroke="f"><center style="color:#ffffff;font-family:Arial,sans-serif;font-size:15px;font-weight:bold;">Konfirmo emailin dhe të dhënat</center></v:roundrect><![endif]-->
      <!--[if !mso]><!--><a href="<?=$h($link)?>" style="display:inline-block;background:#0d4778;color:#ffffff;font-family:Arial,Helvetica,sans-serif;font-size:15px;font-weight:bold;text-decoration:none;padding:14px 24px;border-radius:6px;text-align:center;">Konfirmo emailin dhe të dhënat</a><!--<![endif]-->
    </td></tr>

    <tr><td class="px" style="padding:0 30px 24px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#142536;">
      <p style="margin:0 0 18px;">Me të njëjtin link mund të krijoni edhe llogarinë tuaj në <b>portalin e bizneseve</b>, ku i gjeni faturat dhe lejet në një vend. Hyrja bëhet me llogarinë e Prishtinës.</p>
      <p style="margin:0;color:#30475d;">Gëzuar!<br>
        <b style="color:#082e51;">Drejtoria e Zhvillimit Ekonomik dhe Inovacionit</b><br>
        Komuna e Prishtinës</p>
    </td></tr>

    <!-- Fundi -->
    <tr><td class="px" style="background:#f3f6f9;padding:18px 30px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.55;color:#566a7e;">
      <p style="margin:0 0 8px;">Këtë email e merrni sepse kjo adresë është e regjistruar për biznesin tuaj në Agjencinë e Regjistrimit të Bizneseve (ARBK).</p>
      <p style="margin:0 0 8px;">Linku të çon vetëm te <b>biznes.kryeqyteti.net</b>. Komuna nuk ju kërkon kurrë fjalëkalim ose pagesë me email.</p>
      <p style="margin:0;"><a href="<?=$h($notMineLink)?>" style="color:#0d4778;">Nuk i përkas këtij biznesi</a> &nbsp;·&nbsp; <a href="<?=$h($unsubscribeLink)?>" style="color:#0d4778;">Mos më dërgoni njoftime të tilla</a></p>
    </td></tr>

  </table>

  <table role="presentation" class="container" width="600" cellpadding="0" cellspacing="0" border="0" style="width:600px;max-width:600px;">
    <tr><td style="padding:14px 10px;font-family:Arial,Helvetica,sans-serif;font-size:11px;color:#7a8ea1;text-align:center;">
      Komuna e Prishtinës · Drejtoria e Zhvillimit Ekonomik dhe Inovacionit · info@kryeqyteti.net
    </td></tr>
  </table>

</td></tr>
</table>
</body>
</html>
