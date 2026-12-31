<?php
$n=static fn($v):string=>number_format((int)$v,0,',','.');
$act=static fn(string $op,string $label,string $class='',array $extra=[]):string=>'<form method="post" action="'.e(app_url('/admin/campaign/action.php')).'" class="inline">'.csrf_field().'<input type="hidden" name="op" value="'.e($op).'">'.implode('',array_map(static fn($k,$v)=>'<input type="hidden" name="'.e($k).'" value="'.e($v).'">',array_keys($extra),$extra)).'<button'.($class?' class="'.e($class).'"':'').'>'.e($label).'</button></form>';
$running=$campaign['status_code']==='RUNNING';
?>
<div class="page-head"><div><h1><?=e($campaign['name'])?></h1>
  <p><?=badge('campaign',$campaign['status_code'])?> · Dërguesi <strong><?=e($sender)?></strong> · Sot <?=$sendDay?'është ditë dërgimi':'<strong>nuk</strong> është ditë dërgimi'?>, ora <?=(int)$campaign['window_start_hour']?>:00–<?=(int)$campaign['window_end_hour']?>:00</p></div>
  <div class="actions"><?=$running?$act('pause','Ndal dërgimin','btn--secondary'):$act('start','Nis dërgimin')?></div>
</div>
<?php if($campaign['paused_reason']):?><div class="flash flash--error" role="alert"><?=e($campaign['paused_reason'])?></div><?php endif;?>
<?php $bs=(string)($bounceState['status']??'');$lastRun=isset($bounceState['last_run'])?datetime_sq(str_replace(['T','Z'],[' ',''],(string)$bounceState['last_run'])):'';?>
<?php if($bounceMailbox===''):?><div class="notice">Leximi i kthimeve nuk është aktivizuar (mungon kutia CAMPAIGN_BOUNCE_MAILBOX). Adresat që nuk ekzistojnë nuk do të shënohen automatikisht.</div>
<?php elseif($bs==='no_permission'):?><div class="notice notice--danger">Leximi i kthimeve nga <strong><?=e($bounceMailbox)?></strong> pret lejen <strong>Mail.Read</strong> në Microsoft 365 (provuar <?=e($lastRun)?>). Sapo të jepet leja, fillon vetë brenda 10 minutash.</div>
<?php elseif($bs==='error'):?><div class="notice notice--danger">Leximi i kthimeve nga <?=e($bounceMailbox)?> dështoi herën e fundit (<?=e($lastRun)?>): <?=e($bounceState['note']??'')?>. Provohet sërish çdo 10 minuta.</div>
<?php elseif($bs==='ok'):?><p class="help">Leximi i kthimeve nga <strong><?=e($bounceMailbox)?></strong> është aktiv · kontrolli i fundit <?=e($lastRun)?> · gjetur gjithsej: <?=(int)($bounceState['totals']['hard']??0)?> të përhershme, <?=(int)($bounceState['totals']['soft']??0)?> të përkohshme, <?=(int)($bounceState['totals']['unmatched']??0)?> pa lidhje me fushatën.</p>
<?php else:?><p class="help">Leximi i kthimeve nga <?=e($bounceMailbox)?> nis në kontrollin e ardhshëm (çdo 10 minuta).</p><?php endif;?>

<section class="kpis" aria-label="Treguesit e fushatës">
  <div class="kpi"><strong><?=$n($totals['total']??0)?></strong><span>Adresa në fushatë</span></div>
  <div class="kpi"><strong><?=$n($totals['sent_today']??0)?> / <?=$n($campaign['daily_limit'])?></strong><span>Dërguar sot / kufiri</span></div>
  <div class="kpi"><strong><?=$n($totals['sent']??0)?></strong><span>Dërguar gjithsej · në radhë <?=$n($totals['queued']??0)?></span></div>
  <div class="kpi kpi--success"><strong><?=$n($totals['confirmed']??0)?></strong><span>Konfirmuar nga njeriu · hapur <?=$n($totals['opened']??0)?></span></div>
  <div class="kpi kpi--danger"><strong><?=$n($totals['bounced_hard']??0)?></strong><span>Nuk ekzistojnë · përkohësisht <?=$n($totals['bounced_soft']??0)?> · dështuar <?=$n($totals['failed']??0)?></span></div>
  <a class="kpi" href="<?=e(app_url('/admin/campaign/declarations.php'))?>"><strong><?=$n($pendingDeclarations)?></strong><span>Vetëdeklarime në shqyrtim · gjithsej <?=$n($totals['declared']??0)?></span></a>
  <div class="kpi"><strong><?=$n($totals['registered']??0)?></strong><span>Llogari të reja · çregjistruar <?=$n($totals['unsubscribed']??0)?> · "nuk i përkas" <?=$n($totals['not_mine']??0)?></span></div>
</section>

<section class="card stack">
  <div class="card-head"><h2>Marrësit</h2><p>Një rresht për çdo adresë unike të bizneseve aktive. Përsëriteni pas importeve: shtohen vetëm adresat e reja. Adresat që nuk ekzistojnë ose janë çregjistruar nuk shtohen.</p></div>
  <div class="actions"><?=$act('prepare','Përgatit / përditëso marrësit','btn--secondary')?><?=$act('retry','Riprovo kthimet e përkohshme','btn--secondary')?><a class="btn btn--secondary" href="<?=e(app_url('/admin/campaign/export.php'))?>">Shkarko adresat që nuk ekzistojnë (Excel)</a></div>
</section>

<section class="card stack">
  <div class="card-head"><h2>Piloti</h2><p>Adresa të zgjedhura rastësisht nga ato pa dërguar, plus adresa të brendshme për kontroll. Piloti dërgohet para sektorëve.</p></div>
  <form method="post" action="<?=e(app_url('/admin/campaign/action.php'))?>" class="form-grid"><?=csrf_field()?><input type="hidden" name="op" value="pilot">
    <label class="field">Adresa rastësore<input name="random" inputmode="numeric" value="280"></label>
    <label class="field span-all">Adresa të brendshme (një për rresht, deri në 50)<textarea name="internal" rows="3" placeholder="emri@kryeqyteti.net"></textarea></label>
    <div class="actions"><button>Vendos pilotin në radhë</button></div>
  </form>
</section>

<section class="card stack">
  <div class="card-head"><h2>Sektorët NACE</h2><p>Vendosni në radhë sektorët për ditën. Dërgohen sipas radhës, deri në <?=$n($campaign['daily_limit'])?> në ditë; ajo që mbetet vazhdon ditën tjetër të dërgimit.</p></div>
  <div class="table-scroll"><table class="table">
    <thead><tr><th>Sektori</th><th class="num">Adresa</th><th class="num">Pa dërguar</th><th class="num">Në radhë</th><th class="num">Dërguar</th><th class="num">Nuk ekzistojnë</th><th class="num">Konfirmuar</th><th></th></tr></thead>
    <tbody><?php foreach($sectors as $s):?>
      <tr>
        <td><span class="cell-title"><?=e($s['sector'])?></span></td>
        <td data-label="Adresa" class="num"><?=$n($s['total'])?></td>
        <td data-label="Pa dërguar" class="num"><?=$n($s['new_count'])?></td>
        <td data-label="Në radhë" class="num"><?=$n($s['queued'])?></td>
        <td data-label="Dërguar" class="num"><?=$n($s['sent'])?></td>
        <td data-label="Nuk ekzistojnë" class="num"><?=$n($s['bounced'])?></td>
        <td data-label="Konfirmuar" class="num"><?=$n($s['confirmed'])?></td>
        <td class="actions"><?=(int)$s['new_count']>0?$act('queue','Vendos në radhë','',['sector'=>$s['sector']]):''?><?=(int)$s['queued']>0?$act('unqueue','Hiq nga radha','btn--secondary',['sector'=>$s['sector']]):''?></td>
      </tr>
    <?php endforeach;?><?php if($sectors===[]):?><tr><td colspan="8">Ende nuk ka marrës. Klikoni "Përgatit / përditëso marrësit".</td></tr><?php endif;?></tbody>
  </table></div>
</section>

<details class="card disclosure"><summary>Cilësimet e dërgimit</summary>
  <form method="post" action="<?=e(app_url('/admin/campaign/action.php'))?>" class="form-grid"><?=csrf_field()?><input type="hidden" name="op" value="settings">
    <label class="field">Kufiri ditor<small>deri në 4 000</small><input name="daily_limit" inputmode="numeric" value="<?=e($campaign['daily_limit'])?>"></label>
    <label class="field">Ritmi<small>email në minutë, deri në 30</small><input name="per_minute" inputmode="numeric" value="<?=e($campaign['per_minute'])?>"></label>
    <label class="field">Ora e fillimit<input name="window_start_hour" inputmode="numeric" value="<?=e($campaign['window_start_hour'])?>"></label>
    <label class="field">Ora e mbarimit<input name="window_end_hour" inputmode="numeric" value="<?=e($campaign['window_end_hour'])?>"></label>
    <label class="field span-all">Datat e dërgimit<small>VVVV-MM-DD, të ndara me presje</small><input name="send_dates" value="<?=e($campaign['send_dates'])?>"></label>
    <label class="field">Çdo ditë pune duke filluar nga<small>VVVV-MM-DD, bosh = asnjë</small><input name="send_weekdays_from" value="<?=e($campaign['send_weekdays_from'])?>"></label>
    <div class="actions"><button>Ruaj cilësimet</button></div>
  </form>
</details>
