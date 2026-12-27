<?php $row=static function(string $label,$current,$proposed):string{$changed=$proposed!==null&&$proposed!==''&&(string)$proposed!==(string)$current;return '<tr><th>'.e($label).'</th><td>'.e($current??'—').'</td><td>'.($proposed===null||$proposed===''?'<span class="cell-sub">pa ndryshim</span>':($changed?'<strong>'.e($proposed).'</strong>':e($proposed))).'</td></tr>';};?>
<div class="page-head"><div><h1>Vetëdeklarimet</h1><p>Ndryshimet e propozuara nga bizneset përmes linkut të urimit. Me "Prano" ruhen vetëm fushat e plotësuara.</p></div><div class="actions"><a class="btn btn--secondary" href="<?=e(app_url('/admin/campaign/index.php'))?>">Fushata</a></div></div>
<?php if($items===[]):?><section class="card empty">Nuk ka vetëdeklarime në shqyrtim.</section><?php endif;?>
<?php foreach($items as $d):?>
<section class="card stack">
  <div class="card-head"><h2><?=e($d['business_name'])?></h2><p>Nr. i biznesit <?=e($d['nrbiz'])?> · dërguar <?=e(datetime_sq($d['submitted_at']))?><?php if($d['recipient_email']):?> nga <?=e($d['recipient_email'])?><?php endif;?></p></div>
  <div class="table-scroll"><table class="table">
    <thead><tr><th>Fusha</th><th>Tani</th><th>E propozuar</th></tr></thead>
    <tbody><?=$row('Adresa',$d['cur_address'],$d['address'])?><?=$row('Telefoni',$d['cur_phone'],$d['phone_number'])?><?=$row('Email',$d['cur_email'],$d['email'])?><?=$row('Personi kontaktues',$d['cur_person'],$d['contact_person'])?>
      <tr><th>Numri i lokaleve</th><td>—</td><td><?=e($d['units_count']??'—')?></td></tr>
      <?php if($d['note']):?><tr><th>Shënim</th><td colspan="2"><?=e($d['note'])?></td></tr><?php endif;?></tbody>
  </table></div>
  <form method="post" class="form-grid"><?=csrf_field()?><input type="hidden" name="id" value="<?=e($d['id'])?>">
    <label class="field span-all">Shënim i zyrtarit (opsional)<input name="note" maxlength="500"></label>
    <div class="actions"><button name="decision" value="approve">Prano</button><button name="decision" value="reject" class="btn--secondary">Refuzo</button></div>
  </form>
</section>
<?php endforeach;?>
