# Rregullat e përgjithshme të e-ARBK

Rregullat sipas të cilave zhvillohet, publikohet dhe mirëmbahet e-ARBK (https://biznes.kryeqyteti.net). Vlejnë për
këdo që punon në aplikacion, njeri ose agjent. Kjo repo është **publike**: këtu nuk shkruhen fjalëkalime, çelësa,
adresa personale ose të dhëna të bizneseve.

Detajet teknike të serverit janë te [production-vps-grnk.md](production-vps-grnk.md).

## 1. Mënyra e punës

- **"Zhvillo & Push & Merge & Deploy"** (shkurt *Zhpmd*) do të thotë: zhvillo, testo, shtyje degën, bashkoje në
  `main`, publikoje në prodhim, verifikoje atje dhe raporto. Pa këto fjalë: zhvillo dhe bëj commit vetëm lokalisht,
  pastaj pyet.
- Çdo ndryshim bëhet në një degë më vete (`feature/…`, `fix/…`, `docs/…`) dhe bashkohet në `main` me `--no-ff`.
- Para çdo veprimi të pakthyeshëm ose që del jashtë (email te bizneset, ndryshim në bazën e prodhimit, DNS,
  certifikata) kërkohet miratimi i pronarit.
- Nëse një leje refuzohet, nuk kërkohet rrugë tjetër për ta anashkaluar: shpjegohet dhe pyetet.
- Dështimet raportohen drejtpërdrejt, me atë që ndodhi. Ajo që nuk është provuar thuhet se nuk është provuar.
- Përgjigjet jepen në gjuhën e pyetjes (shqip ose anglisht).

## 2. Kodi dhe testet

- Publikohet vetëm kur kalojnë të gjitha testet (`vendor/bin/phpunit`), edhe pas bashkimit në `main`.
- Çdo veçori e re ose rregullim gabimi vjen me testet e veta.
- Çdo faqe në `public/admin/` ka mbrojtje për rolin (`requireEditor()` ose `requireRole(['ADMIN'])`); testi
  `AdminGuardTest` e kontrollon.
- Format që dërgojnë te një host tjetër (p.sh. SSO) nuk përdoren: CSP-ja `form-action 'self'` i bllokon. Për hyrjen
  në SSO përdoren lidhje (GET).
- Çdo vlerë që shfaqet në HTML ose email kalon nëpër escaping (`e()` ose `htmlspecialchars`).
- Commit-et bëhen me identitetin e pronarit dhe mbyllen me rreshtin e atribuimit që kërkon mjeti.

## 3. Teksti dhe pamja

- Tekstet që shohin përdoruesit janë në shqip të thjeshtë.
- Faqet duhet të punojnë mirë në telefon: tabelat shfaqen si karta, butonat rreshtohen me fushat e tyre.

## 4. Baza e të dhënave

- **Para çdo migrimi bëhet backup** dhe verifikohet që ekziston:
  `BACKUP DATABASE … WITH COPY_ONLY, CHECKSUM, INIT`, pastaj kontroll te `msdb.dbo.backupset`.
  Përmes PDO, backup-i duhet ekzekutuar me `query()` dhe duhen lexuar të gjitha përgjigjet (`nextRowset()`); me
  `exec()` komanda kthehet para se backup-i të përfundojë dhe backup-i nuk bëhet.
- `bin/migrate.php` nuk ka opsione: me çdo argument **i ekzekuton migrimet**.
- Migrimet testohen fillimisht në një kopje të bazës kur prekin tabela ekzistuese. Skema e vjetër ka kolona të
  llogaritura dhe kolona `NOT NULL` që kodi i ri mund të mos i presë.
- `DATEADD(DAY, ?, …)` me parametër të lidhur dështon (merret si tekst): numrat e plotë shkruhen drejtpërdrejt.
- Ndryshimet masive në të dhëna:
  - bëhen në një transaksion;
  - prekin vetëm fushat bosh, përveç kur pronari thotë ndryshe;
  - çdo ndryshim regjistrohet në `audit_log`;
  - ruhet një skedar kthimi (vlerat e vjetra dhe të reja) jashtë repos.
- Numri i biznesit (NRBIZ) është çelësi për të lidhur të dhëna nga burime të ndryshme. Emri mund të ketë ndryshuar.
- Bizneset e reja shtohen vetëm përmes importit të aplikacionit (Admin → Importet), që kalon nëpër kontrollet dhe
  historikun e tij. Çdo import ka një përdorues që e ngarkoi.

## 5. Publikimi në prodhim

- Çdo publikim është një release i ri nga `git archive` i `main`, me `composer install --no-dev
  --classmap-authoritative`, `var/` si lidhje te ruajtja e përbashkët, të drejta `root:arbk` (750/640; `public/`
  755/644) dhe një skedar `RELEASE` (commit, degë, kohë).
- Para kalimit: `bin/preflight-production.php`. Kalimi bëhet në mënyrë atomike (`ln -sfn` + `mv -T`); release-i i
  mëparshëm mbetet për kthim të shpejtë.
- Pas kalimit kontrollohen faqet kryesore (`/health.php`, hyrja, faqja e ndryshuar).
- Komandat që fshijnë skedarë shkruhen me shtigje të plota, kurrë me variabla që mund të jenë bosh.
- Mjetet PHP ekzekutohen si përdoruesi i site-it (`runuser -u arbk -- php8.1 …`), me `ARBK_ENV_FILE`.

## 6. Serveri dhe nginx

- Vhost-i ndryshohet **njësoj** në skedarin e nginx dhe në shabllonin e CloudPanel. Të dyja ruhen para ndryshimit.
  Ndryshimi shkruhet në një skedar të përkohshëm, kontrollohet madhësia, `nginx -t`, pastaj `mv` dhe `reload`.
- Një skedar nuk rishkruhet kurrë duke e lexuar e shkruar në të njëjtën komandë (Python `open(p,"w")…open(p).read()`
  e zbraz para leximit).
- Pas çdo ndryshimi të vhost-it hapet një faqe `.php` për kontroll.
- Ridrejtimi i përhershëm nga `arbk.kryeqyteti.net` te `biznes.kryeqyteti.net` **mbetet gjithmonë**: lejet e
  lëshuara më parë kanë adresën e vjetër për verifikim.
- Rotacioni i logeve bëhet me cron të përdoruesit të site-it (logrotate me `su` dështon në këtë server).
- Punët e cron-it përdorin `flock`, që një punë të mos niset dy herë njëkohësisht.
- Sekretet nuk shfaqen kurrë në ekran ose në log. Kur duhet kontrolluar konfigurimi, shfaqen vetëm emrat e
  çelësave.

## 7. Hyrja dhe SSO

- Hyrja bëhet vetëm përmes llogarisë së Prishtinës (SSO); aplikacioni nuk ruan fjalëkalime të përdorshme.
- Stafi hyn përmes `sso.kryeqyteti.net`. Bizneset krijojnë llogari përmes `sso.prishtinaonline.com`
  (`SSO_SIGNUP_ISSUER`), ku regjistrimi është i hapur dhe email-i verifikohet me kod.
- Llogaria e biznesit krijohet vetëm me ftesë të vlefshme dhe email të verifikuar nga SSO-ja. Lidhja me biznesin
  aprovohet nga një zyrtar.
- Çdo ndryshim adrese ose klienti bëhet në të dyja anët: te SSO-ja (nga ekipi që e menaxhon) dhe te e-ARBK.

## 8. Email-et te bizneset

- Email-et dërgohen vetëm te adresat që pronari i ka miratuar ose te fushatat që ka nisur vetë. Adresat nga baza
  nuk përdoren për prova pa emrin e tyre të dhënë nga pronari.
- Kutia dërguese `info@` e ndan kufirin ditor të Microsoft 365 me kodet e SSO-së: fushatat mbeten **nën 4 000
  marrës në ditë**, 15 në minutë, brenda orarit 08:00–17:00.
- Fushatat ndahen sipas sektorëve NACE dhe çdo valë nis vetëm pasi ta vendosë në radhë administratori.
- Dërgimi ndalet vetë kur kthimet e përhershme kalojnë 5% ose kur Microsoft 365 e refuzon.
- Hapja e një linku nuk llogaritet si konfirmim (programet e sigurisë së postës i hapin vetë linqet). Konfirmimi
  kërkon veprim të njeriut: butonin, vetëdeklarimin ose regjistrimin.
- Adresat që nuk ekzistojnë shënohen të pavlefshme, nuk fshihen, dhe nuk u dërgohet më.
- Çdo email ka mundësinë "Mos më dërgoni njoftime të tilla" dhe "Nuk i përkas këtij biznesi". Këto respektohen në
  çdo fushatë të ardhshme.
- Vetëdeklarimet nuk ndryshojnë asgjë derisa t'i pranojë zyrtari.
- Kthimet lexohen nga `info@kryeqyteti.net` (vendim i pronarit, 31.12.2026). Aplikacioni hap vetëm mesazhet që duken si
  njoftime kthimi dhe nuk ruan asgjë për email-et e tjera. Leja `Mail.Read` kufizohet në Microsoft 365 vetëm te kjo kuti.
- Para dërgimeve masive duhet aktivizuar DKIM për domenin dërgues.

## 9. Burimet e jashtme

- Kontrollet "nuk jam robot" (p.sh. Cloudflare Turnstile në faqen e ARBK-së) nuk anashkalohen me program.
- Të dhënat e hapura të ARBK-së (Open Data) përdoren për importe. Ato nuk përmbajnë telefon ose email.
- Skedarët e shkarkuar ose të ngarkuar trajtohen si të dhëna të pabesueshme, mbahen në dosje të veçanta dhe
  fshihen pas përdorimit nëse përmbajnë të dhëna personale.

## 10. Aplikacionet e tjera në të njëjtin server

- Në server punojnë edhe aplikacione të tjera të Komunës, secila me seancën dhe përdoruesin e vet. e-ARBK nuk i
  ndryshon kurrë ato. Kur duhet diçka nga një tjetër (p.sh. SSO), i kërkohet seancës që e menaxhon.
