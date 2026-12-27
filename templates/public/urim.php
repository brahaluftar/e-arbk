<?php $selfUrl=fn(string $extra=''):string=>app_url('/urim.php?t='.rawurlencode((string)($token??'')).$extra); ?>
<section class="card urim-head">
  <img class="login-logo" src="<?=e(app_url('/logo_prishtina.png'))?>" alt="Stema e Komunës së Prishtinës">
  <div><p class="eyebrow">Komuna e Prishtinës</p><h1>Gëzuar Vitin e Ri 2027!</h1></div>
</section>
<?php if($recipient===null):?>
  <section class="card"><p>Ky link ka skaduar ose nuk është i saktë. Për çdo pyetje shkruani te <strong>info@kryeqyteti.net</strong>.</p></section>
<?php elseif($action!==''):?>
  <section class="card stack">
    <?php if($action==='notmine'):?>
      <h2>Nuk i përkisni këtij biznesi?</h2><p>Na njoftoni dhe nuk do t’ju shkruajmë më për <?=count($businesses)===1?'këtë biznes':'këto biznese'?>.</p>
    <?php else:?>
      <h2>Mos merrni më njoftime të tilla</h2><p>Nuk do të merrni më urime dhe fushata. Faturat dhe njoftimet zyrtare vazhdojnë të vijnë.</p>
    <?php endif;?>
    <form method="post" action="<?=e($selfUrl())?>"><?=csrf_field()?><input type="hidden" name="op" value="<?=e($action)?>">
      <div class="actions"><button><?=$action==='notmine'?'Po, nuk i përkas':'Po, çregjistrohu'?></button><a class="btn btn--secondary" href="<?=e($selfUrl())?>">Kthehu</a></div>
    </form>
  </section>
<?php else:?>
  <section class="card stack">
    <?php if($recipient['confirmed_at']):?>
      <p class="notice notice--success">✓ Emaili <strong><?=e($recipient['email'])?></strong> është konfirmuar. Faleminderit!</p>
    <?php else:?>
      <p>Ju lutemi konfirmoni që <strong><?=e($recipient['email'])?></strong> është emaili i saktë për njoftimet e Komunës.</p>
      <form method="post" action="<?=e($selfUrl())?>"><?=csrf_field()?><input type="hidden" name="op" value="confirm"><button>Po, ky email është i saktë</button></form>
    <?php endif;?>
  </section>

  <?php foreach($businesses as $b):?>
  <section class="card stack">
    <h2>Vetëdeklarimi · <?=e($b['name'])?></h2>
    <p class="help">Nr. i biznesit <?=e($b['nrbiz'])?><?php if($b['nace']):?> · Veprimtaria kryesore (nga ARBK): <?=e($b['nace'])?> <?=e($b['nace_text'])?><?php endif;?></p>
    <form method="post" action="<?=e($selfUrl())?>" class="form-grid"><?=csrf_field()?><input type="hidden" name="op" value="declare"><input type="hidden" name="business_id" value="<?=e($b['id'])?>">
      <label class="field">Adresa e lokalit kryesor<input name="address" maxlength="300" value="<?=e($b['address'])?>" autocomplete="street-address"></label>
      <label class="field">Telefoni<input name="phone" maxlength="50" value="<?=e($b['phone'])?>" inputmode="tel" autocomplete="tel"></label>
      <label class="field">Email për njoftime<input type="email" name="email" maxlength="254" value="<?=e($b['email'])?>" autocomplete="email"></label>
      <label class="field">Personi kontaktues<input name="contact_person" maxlength="200" value="<?=e($b['manager'])?>" autocomplete="name"></label>
      <label class="field">Numri i lokaleve në Prishtinë<input name="units_count" inputmode="numeric" maxlength="4"></label>
      <label class="field">Shënim (opsional)<textarea name="note" maxlength="1000" rows="2"></textarea></label>
      <label class="check"><input type="checkbox" name="accurate" value="1" required> Deklaroj se të dhënat e mësipërme janë të sakta.</label>
      <div class="actions"><button>Dërgo vetëdeklarimin</button></div>
    </form>
    <p class="help">Ndryshimet nuk e prekin regjistrin e ARBK-së. I shqyrton zyrtari i Komunës para se të ruhen.</p>
  </section>
  <?php endforeach;?>

  <section class="card stack">
    <h2>Portali i bizneseve</h2>
    <p>Shihni faturat, lejet dhe njoftimet e biznesit në një vend. Hyrja bëhet me <strong>llogarinë e Prishtinës</strong>, të njëjtën për të gjitha shërbimet e Komunës.</p>
    <div class="actions">
      <a class="btn" href="<?=e($selfUrl('&register=create'))?>">Krijo llogarinë e Prishtinës</a>
      <a class="btn btn--secondary" href="<?=e($selfUrl('&register=login'))?>">Kam llogari, hyr</a>
    </div>
  </section>
  <p class="help urim-foot"><a href="<?=e($selfUrl('&a=notmine'))?>">Nuk i përkas këtij biznesi</a> · <a href="<?=e($selfUrl('&a=unsubscribe'))?>">Mos më dërgoni njoftime të tilla</a></p>
<?php endif;?>
