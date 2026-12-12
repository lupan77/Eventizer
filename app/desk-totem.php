<?php
declare(strict_types=1);
defined('AMV') || exit;

// Totem self check-in: fotocamera sempre attiva, nome a schermo, stampa etichetta su richiesta.
// Accesso al totem: lo stesso del Desk (amministratori, Organizer, utenti assegnati al Desk o PIN di postazione).
// Impostazioni del totem: solo amministratori e Organizer dell'evento, con il proprio account.

const TOTEM_PRINT_SECONDS=15;
const TOTEM_DEFAULT_REPRINT_PIN='123';
const TOTEM_PIN_MAX_FAILS=5;
const TOTEM_PIN_LOCK_SECONDS=120;
// 'simulation' mostra l'etichetta a schermo; in futuro 'network' la invierà alla stampante di rete.
const TOTEM_PRINTER_MODE='simulation';
// Modalità di funzionamento del totem.
const TOTEM_MODES=['normal'=>'Normale: check-in e stampa','checkin_only'=>'Solo check-in, senza stampa',
 'agenda'=>'Solo agenda (check-in chiusi)','pause'=>'In pausa'];
const TOTEM_SPEEDS=['slow'=>'Lenta','normal'=>'Normale','fast'=>'Veloce'];
// Durata della sessione staff aperta dal totem con il PIN.
const TOTEM_STAFF_SECONDS=300;

function totemSettingsPath(int $eventId): string {
 return STORAGE.'/totem/event-'.$eventId.'.json';
}

function totemSettings(int $eventId): array {
 $defaults=['wifi_ssid'=>'','wifi_password'=>'','wifi_security'=>'WPA','wifi_hidden'=>false,
  'reprint_pin_hash'=>'','show_gamification'=>true,'show_sponsors'=>true,'language'=>'it',
  'welcome_title_it'=>'','welcome_text_it'=>'','welcome_title_en'=>'','welcome_text_en'=>'',
  'mode'=>'normal','show_agenda'=>true,'print_seconds'=>TOTEM_PRINT_SECONDS,'sponsor_speed'=>'normal'];
 $path=totemSettingsPath($eventId);
 $stored=is_file($path)?json_decode((string)file_get_contents($path),true):null;
 return is_array($stored)?array_intersect_key($stored,$defaults)+$defaults:$defaults;
}

function saveTotemSettings(int $eventId,array $settings): void {
 $dir=dirname(totemSettingsPath($eventId));
 if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Cannot create totem settings dir.');
 $tmp=$dir.'/.event-'.$eventId.'.'.bin2hex(random_bytes(4));
 if(file_put_contents($tmp,json_encode($settings,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),LOCK_EX)===false||
  !chmod($tmp,0600)||!rename($tmp,totemSettingsPath($eventId)))
  throw new RuntimeException('Cannot write totem settings.');
}

function totemPinMatches(array $settings,string $pin): bool {
 return $settings['reprint_pin_hash']===''?hash_equals(TOTEM_DEFAULT_REPRINT_PIN,$pin):password_verify($pin,$settings['reprint_pin_hash']);
}

// Impostazioni di funzionamento: le stesse dalla pagina Impostazioni e dal pannello staff del totem.
function totemOperationalInput(): array {
 $mode=field('mode',20);
 if(!isset(TOTEM_MODES[$mode]))throw new DomainException('Scegli la modalità del totem.');
 $seconds=filter_var(field('print_seconds',3),FILTER_VALIDATE_INT,['options'=>['min_range'=>5,'max_range'=>60]]);
 if($seconds===false)throw new DomainException('Il tempo per premere Stampa deve essere tra 5 e 60 secondi.');
 $speed=field('sponsor_speed',10);
 if(!isset(TOTEM_SPEEDS[$speed]))throw new DomainException('Scegli la velocità del banner sponsor.');
 return ['mode'=>$mode,'print_seconds'=>$seconds,'sponsor_speed'=>$speed,'show_agenda'=>($_POST['show_agenda']??null)==='1'];
}

function totemOperationalState(array $s): array {
 return ['mode'=>$s['mode'],'print_seconds'=>(int)$s['print_seconds'],'sponsor_speed'=>$s['sponsor_speed'],'show_agenda'=>(bool)$s['show_agenda']];
}

// Controllo del PIN staff con blocco dopo troppi errori (ristampa e pannello staff).
function totemCheckPin(int $id): void {
 $lock=$_SESSION['totem_pin'][$id]??['fails'=>0,'until'=>0];
 if($lock['until']>time())totemFail(429,'pin_locked','Troppi tentativi. Riprova tra due minuti.');
 if(!totemPinMatches(totemSettings($id),field('pin',12))){
  $fails=$lock['fails']+1;
  $_SESSION['totem_pin'][$id]=['fails'=>$fails>=TOTEM_PIN_MAX_FAILS?0:$fails,
   'until'=>$fails>=TOTEM_PIN_MAX_FAILS?time()+TOTEM_PIN_LOCK_SECONDS:0];
  audit('totem pin errato',$id);
  totemFail(403,'bad_pin','PIN non valido.');
 }
 unset($_SESSION['totem_pin'][$id]);
}

// Sessioni dell'agenda (Sessionize) ridotte a ciò che serve al totem: orario, titolo, sala.
function totemAgenda(array $event): array {
 $data=!empty($event['agenda'])?json_decode((string)$event['agenda'],true):null;
 if(!is_array($data))return [];
 $rooms=[];
 foreach(sessionizeList($data['rooms']??null) as $room)
  if(isset($room['id'],$room['name']))$rooms[$room['id']]=(string)$room['name'];
 $sessions=[];
 foreach(sessionizeList($data['sessions']??null) as $session){
  $start=agendaTime($session['startsAt']??null);
  if(!$start)continue;
  $end=agendaTime($session['endsAt']??null)??$start->modify('+30 minutes');
  $sessions[]=['start'=>$start->format(DATE_ATOM),'end'=>$end->format(DATE_ATOM),
   'time'=>$start->format('H:i'),'title'=>mb_substr((string)($session['title']??''),0,120),
   'room'=>$rooms[$session['roomId']??'']??''];
 }
 usort($sessions,fn($a,$b)=>strcmp($a['start'],$b['start']));
 return array_slice($sessions,0,300);
}

function totemSampleLabel(array $event): array {
 return ['event'=>$event['title'],'name'=>'Etichetta di prova','job'=>'Test stampante',
  'company'=>date('d/m/Y H:i'),'category'=>'Prova','qr'=>bin2hex(random_bytes(16))];
}

function totemWifiPayload(array $s): string {
 if($s['wifi_ssid']==='')return '';
 $esc=fn(string $v)=>preg_replace('/([\\\\;,:"])/','\\\\$1',$v);
 return 'WIFI:T:'.($s['wifi_security']==='nopass'?'nopass':$s['wifi_security']).';S:'.$esc($s['wifi_ssid']).';'.
  ($s['wifi_security']==='nopass'?'':'P:'.$esc($s['wifi_password']).';').($s['wifi_hidden']?'H:true;':'').';';
}

function deskTotem(array $event,bool $isPost): void {
 $id=(int)$event['id'];
 if($isPost)totemScan($id);
 $settings=totemSettings($id);
 $sponsors=[];
 if($settings['show_sponsors']&&publicEventVisible($event))
  foreach(rows('SELECT id,name FROM sponsors WHERE event_id=? AND active AND logo IS NOT NULL ORDER BY lower(name),id',[$id]) as $s)
   $sponsors[]=['name'=>$s['name'],'logo'=>url('event-sponsor-logo',['e'=>$id,'s'=>$s['id']])];
 $cover=publicEventVisible($event)&&eventHasCover($event)?url('cover',['e'=>$id]):'';
 $config=[
  'scan'=>url('desk-totem',['e'=>$id]),'print'=>url('desk-totem-print',['e'=>$id]),'csrf'=>csrfToken(),
  'staff'=>url('desk-totem-admin',['e'=>$id]),
  'seconds'=>(int)$settings['print_seconds'],'mode'=>TOTEM_PRINTER_MODE,'language'=>$settings['language'],
  'totemMode'=>$settings['mode'],'speed'=>$settings['sponsor_speed'],
  'agenda'=>$settings['show_agenda']||$settings['mode']==='agenda'?totemAgenda($event):[],
  'wifi'=>$settings['wifi_ssid']===''?null:['ssid'=>$settings['wifi_ssid'],
   'password'=>$settings['wifi_security']==='nopass'?'':$settings['wifi_password'],'payload'=>totemWifiPayload($settings)],
  'sponsors'=>$sponsors,
  'welcome'=>['it'=>['title'=>$settings['welcome_title_it'],'text'=>$settings['welcome_text_it']],
   'en'=>['title'=>$settings['welcome_title_en'],'text'=>$settings['welcome_text_en']]],
 ];
 $when=formatEventTime($event['start_at'],$event['end_at']);
 $place=trim(implode(' · ',array_filter([$event['venue']??'',$event['locality']??''])));
 $body='<div id=totem data-config="'.h(json_encode($config,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)).'">'.
  '<header class=totem-head>'.
   ($cover?'<img class=totem-cover src="'.h($cover).'" alt="">':'').
   '<div class=totem-brand>'.siteMark().'<div><strong class=totem-event>'.h($event['title']).'</strong>'.
   '<span class=totem-when>'.h($when).($place!==''?' · '.h($place):'').'</span></div></div>'.
   '<div class=totem-tools>'.
    ($config['wifi']?'<button type=button id=totem-wifi-open class=totem-tool><span aria-hidden=true>📶</span> <span data-i18n=wifi>Wi-Fi</span></button>':'').
    '<button type=button id=totem-lang class=totem-tool aria-label="Lingua / Language">EN</button>'.
    '<button type=button id=totem-staff-open class="totem-tool totem-tool-staff" aria-label="Staff">⚙</button>'.
   '</div>'.
  '</header>'.
  '<section class="totem-screen totem-pause" data-screen=pause hidden>'.
   '<div class=totem-pause-icon aria-hidden=true>⏸</div><h1 data-i18n=pauseTitle>Totem in pausa</h1>'.
   '<p data-i18n=pauseHint>Il check-in automatico riprenderà a breve. Nel frattempo rivolgiti al desk.</p>'.
  '</section>'.
  '<section class="totem-screen totem-agenda-screen" data-screen=agenda hidden>'.
   '<h1 data-i18n=agendaScreenTitle>Agenda</h1>'.
   '<p class=totem-hint data-i18n=agendaScreenHint>Il check-in al totem è chiuso. Per informazioni rivolgiti al desk.</p>'.
   '<div id=totem-agenda-full class="totem-agenda totem-agenda-full"></div>'.
  '</section>'.
  '<section class="totem-screen totem-staff" data-screen=staff hidden>'.
   '<h1 data-i18n=staffTitle>Pannello staff</h1>'.
   '<p class=totem-staff-label data-i18n=staffMode>Modalità</p>'.
   '<div class=totem-segment id=totem-staff-mode>'.
    '<button type=button data-mode=normal data-i18n=modeNormal>Normale</button>'.
    '<button type=button data-mode=checkin_only data-i18n=modeCheckin>Solo check-in</button>'.
    '<button type=button data-mode=agenda data-i18n=modeAgenda>Solo agenda</button>'.
    '<button type=button data-mode=pause data-i18n=modePause>Pausa</button>'.
   '</div>'.
   '<p class=totem-staff-label data-i18n=staffSeconds>Tempo per premere Stampa</p>'.
   '<div class=totem-stepper><button type=button id=totem-staff-less aria-label="−5">−</button>'.
    '<output id=totem-staff-seconds></output><button type=button id=totem-staff-more aria-label="+5">+</button></div>'.
   '<p class=totem-staff-label data-i18n=staffSpeed>Velocità banner sponsor</p>'.
   '<div class=totem-segment id=totem-staff-speed>'.
    '<button type=button data-speed=slow data-i18n=speedSlow>Lenta</button>'.
    '<button type=button data-speed=normal data-i18n=speedNormal>Normale</button>'.
    '<button type=button data-speed=fast data-i18n=speedFast>Veloce</button>'.
   '</div>'.
   '<div class=totem-segment id=totem-staff-agenda>'.
    '<button type=button data-agenda=1 data-i18n=agendaOn>Agenda visibile</button>'.
    '<button type=button data-agenda=0 data-i18n=agendaOff>Agenda nascosta</button>'.
   '</div>'.
   '<p id=totem-staff-status class=totem-staff-status role=status></p>'.
   '<div class=totem-staff-actions>'.
    '<button type=button id=totem-staff-test class=totem-print data-i18n=testPrint>Stampa di prova</button>'.
    '<button type=button id=totem-staff-close class=totem-cancel data-i18n=staffClose>Chiudi e riavvia il totem</button>'.
   '</div>'.
  '</section>'.
  '<section class="totem-screen totem-idle" data-screen=idle>'.
   '<h1 data-i18n=welcome>Benvenuto!</h1><p class=totem-hint data-i18n=hint>Mostra il QR del tuo biglietto alla fotocamera</p>'.
   '<div class=totem-camera><video id=totem-video playsinline muted autoplay></video><div class=totem-frame aria-hidden=true></div></div>'.
   '<p class=totem-info data-welcome-text hidden></p>'.
   '<div id=totem-agenda class=totem-agenda hidden></div>'.
   '<p class=totem-status id=totem-camera-status role=status></p>'.
   '<p class=totem-tip data-i18n=tip>Suggerimento: alza la luminosità del telefono</p>'.
  '</section>'.
  '<section class="totem-screen" data-screen=busy hidden><div class=totem-spinner aria-hidden=true></div><p data-i18n=checking>Verifica in corso…</p></section>'.
  '<section class="totem-screen totem-result" data-screen=result hidden>'.
   '<p class=totem-welcome data-i18n=hello>Ciao</p><h1 id=totem-name></h1><p id=totem-detail></p>'.
   '<p id=totem-message class=totem-message></p><p id=totem-points class=totem-points hidden></p>'.
   '<p class="totem-info totem-info-small" data-welcome-text hidden></p>'.
   '<button type=button id=totem-print class=totem-print><span data-i18n=print>Stampa etichetta</span><span class=totem-countdown id=totem-countdown></span></button>'.
   '<button type=button id=totem-reprint class=totem-cancel data-i18n=reprint>Ristampa (staff)</button>'.
   '<button type=button id=totem-cancel class=totem-cancel data-i18n=skip>Non stampare</button>'.
  '</section>'.
  '<section class="totem-screen totem-pin" data-screen=pin hidden>'.
   '<h1 data-i18n=pinTitle>PIN staff</h1><p data-i18n=pinHint>Inserisci il PIN per ristampare l’etichetta</p>'.
   '<output id=totem-pin-value class=totem-pin-value aria-live=polite></output><p id=totem-pin-error class=totem-pin-error role=alert></p>'.
   '<div class=totem-keypad>'.implode('',array_map(fn($k)=>'<button type=button data-key="'.$k.'">'.$k.'</button>',[1,2,3,4,5,6,7,8,9])).
    '<button type=button data-key=clear aria-label="Cancella">⌫</button><button type=button data-key=0>0</button>'.
    '<button type=button data-key=ok class=totem-key-ok>OK</button></div>'.
   '<button type=button id=totem-pin-cancel class=totem-cancel data-i18n=cancel>Annulla</button>'.
  '</section>'.
  '<section class="totem-screen totem-printing" data-screen=printing hidden>'.
   '<h1 id=totem-print-title></h1><p id=totem-print-note></p><div id=totem-label class=totem-label></div>'.
  '</section>'.
  '<section class="totem-screen totem-error" data-screen=error hidden><h1>Ops!</h1><p id=totem-error></p></section>'.
  '<section class="totem-screen totem-wifi" data-screen=wifi hidden>'.
   '<h1 data-i18n=wifiTitle>Connettiti al Wi-Fi</h1><p data-i18n=wifiHint>Inquadra il QR con la fotocamera del telefono</p>'.
   '<div id=totem-wifi-qr class=totem-wifi-qr></div>'.
   '<dl class=totem-wifi-data><dt data-i18n=network>Rete</dt><dd id=totem-wifi-ssid></dd>'.
   '<dt data-i18n=password>Password</dt><dd id=totem-wifi-password></dd></dl>'.
   '<button type=button id=totem-wifi-close class=totem-cancel data-i18n=close>Chiudi</button>'.
  '</section>'.
  ($sponsors?'<footer class=totem-sponsors><span data-i18n=thanks>Grazie ai nostri sponsor</span><div id=totem-sponsor-strip class=totem-sponsor-strip></div></footer>':'').
  '</div>';
 echo '<!doctype html><html lang=it><head><meta charset=utf-8>'.
  '<meta name=viewport content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=no">'.
  '<meta name=robots content="noindex,nofollow"><title>Totem · '.h($event['title']).'</title>'.
  '<link rel=stylesheet href="'.h(asset('totem.css?v=13')).'">'.
  '<script defer src="'.h(asset('jsqr.js')).'"></script><script defer src="'.h(asset('qrcode.js')).'"></script>'.
  '<script defer src="'.h(asset('totem.js?v=9')).'"></script></head><body>'.$body.'</body></html>';
}

// Pannello staff sul totem: si apre con il PIN di ristampa e resta aperto per pochi minuti.
// Permette solo le impostazioni di funzionamento e la stampa di prova (non Wi-Fi, PIN o testi).
function deskTotemAdmin(array $event): never {
 $id=(int)$event['id'];
 $action=field('action',12);
 if($action==='login'){
  totemCheckPin($id);
  $_SESSION['totem_staff'][$id]=time()+TOTEM_STAFF_SECONDS;
  audit('totem pannello staff',$id);
  totemJson(200,['ok'=>true,'state'=>totemOperationalState(totemSettings($id))]);
 }
 if(($_SESSION['totem_staff'][$id]??0)<time()){
  unset($_SESSION['totem_staff'][$id]);
  totemFail(401,'staff_expired','Sessione staff scaduta: inserisci di nuovo il PIN.');
 }
 $_SESSION['totem_staff'][$id]=time()+TOTEM_STAFF_SECONDS;
 if($action==='logout'){
  unset($_SESSION['totem_staff'][$id]);
  totemJson(200,['ok'=>true]);
 }
 if($action==='save'){
  try{$operational=totemOperationalInput();}
  catch(DomainException $ex){totemFail(422,'bad_request',$ex->getMessage());}
  $settings=$operational+totemSettings($id);
  saveTotemSettings($id,$settings);
  audit('totem impostazioni dal totem',$id);
  totemJson(200,['ok'=>true,'state'=>totemOperationalState($settings)]);
 }
 if($action==='test_print'){
  $label=totemSampleLabel($event);
  audit('totem stampa di prova',$id);
  totemJson(200,['ok'=>true,'mode'=>TOTEM_PRINTER_MODE,'sent'=>totemSendToPrinter($event,$label),'label'=>$label]);
 }
 totemFail(400,'bad_request','Richiesta non valida.');
}

function totemJson(int $status,array $data): never {
 http_response_code($status);
 header('Content-Type: application/json; charset=utf-8');
 echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
 exit;
}

function totemFail(int $status,string $code,string $message): never {
 totemJson($status,['ok'=>false,'code'=>$code,'error'=>$message]);
}

function totemPoints(int $eventId,int $personId): ?array {
 $settings=gamificationSettings($eventId);
 if(!$settings||!flag($settings['enabled']))return null;
 $row=one("SELECT coalesce(sum(points),0) AS total,coalesce(sum(points) FILTER(WHERE kind='checkin'),0) AS checkin
  FROM gamification_points WHERE event_id=? AND person_id=?",[$eventId,$personId]);
 return ['total'=>(int)$row['total'],'checkin'=>(int)$row['checkin']];
}

function totemScan(int $id): never {
 $totemMode=totemSettings($id)['mode'];
 if($totemMode==='pause')totemFail(423,'paused','Il totem è in pausa. Rivolgiti al desk.');
 if($totemMode==='agenda')totemFail(423,'checkin_closed','Il check-in dal totem è chiuso. Rivolgiti al desk.');
 $code=badgeCode(field('code',100));
 if(!$code)totemFail(400,'not_qr','Questo non è un QR di un biglietto Eventizer.');
 try{
  $scan=atomic(function()use($id,$code){
   lockOpenDesk($id);
   $person=one('SELECT p.id,'.eventPersonKey().' AS person_key FROM people p
    LEFT JOIN portal_accounts a ON a.id=p.portal_account_id WHERE p.event_id=? AND p.badge=? AND p.eligible',[$id,$code]);
   if(!$person)return null;
   $outcome=recordDeskQueuedScan($id,['person'=>$person['id'],'hash'=>hash('sha256',$code)]);
   if($outcome==='invalid')return null;
   if($outcome==='recorded')audit('totem-checkin',$id); // distingue i check-in del totem nel cruscotto dal vivo
   $badge=one('SELECT id,first_name,last_name,company,job,badge_kind,badge_pdf,printed,delivered FROM ('.deskBadgePeople().')
    badge_people WHERE person_key=?',[$id,$person['person_key']]);
   return $badge?[$badge,$outcome]:null;
  });
 }catch(DomainException $ex){
  totemFail(409,'desk_closed',$ex->getMessage());
 }
 if(!$scan)totemFail(404,'invalid_ticket','Biglietto non valido per questo evento. Rivolgiti al desk.');
 [$badge,$outcome]=$scan;
 $alreadyPrinted=$badge['printed']!==null||$badge['delivered']!==null;
 $settings=totemSettings($id);
 totemJson(200,[
  'ok'=>true,
  'canPrint'=>$settings['mode']==='normal',
  'person'=>(int)$badge['id'],
  'name'=>trim($badge['first_name'].' '.$badge['last_name']),
  'detail'=>trim(implode(' · ',array_filter([$badge['job'],$badge['company']]))),
  'checkin'=>$outcome,
  'printed'=>$alreadyPrinted,
  'points'=>$settings['show_gamification']?totemPoints($id,(int)$badge['id']):null,
 ]);
}

function deskTotemPrint(array $event): never {
 $id=(int)$event['id'];
 $person=filter_var(field('person',20),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 $code=badgeCode(field('code',100));
 if(!$person||!$code)totemFail(400,'bad_request','Richiesta di stampa non valida.');
 if(totemSettings($id)['mode']!=='normal')
  totemFail(409,'print_disabled','La stampa dal totem non è attiva. Ritira l’etichetta al desk.');
 $reprint=field('reprint',1)==='1';
 if($reprint)totemCheckPin($id);
 $user=(int)(me()['id']??0);
 try{
  $badge=atomic(function()use($id,$person,$code,$user,$reprint){
   lockOpenDesk($id);
   $row=one('SELECT id,badge,first_name,last_name,company,job,badge_kind,printed,delivered FROM people
    WHERE event_id=? AND id=? AND checked_in IS NOT NULL FOR UPDATE',[$id,$person]);
   if(!$row||!hash_equals($row['badge'],$code))return null;
   if(($row['printed']!==null||$row['delivered']!==null)&&!$reprint)return 'printed';
   query('UPDATE people SET badge_pdf=coalesce(badge_pdf,clock_timestamp()),printed=coalesce(printed,clock_timestamp()),
    print_owner=coalesce(print_owner,?) WHERE id=?',[$user?:null,$row['id']]);
   audit($reprint?'totem ristampa':'totem stampa',$id);
   return $row;
  });
 }catch(DomainException $ex){
  totemFail(409,'desk_closed',$ex->getMessage());
 }
 if($badge===null)totemFail(404,'print_unavailable','Etichetta non disponibile. Rivolgiti al desk.');
 if($badge==='printed')totemFail(409,'already_printed','Etichetta già stampata. Rivolgiti al desk per una copia.');
 $label=[
  'event'=>$event['title'],
  'name'=>trim($badge['first_name'].' '.$badge['last_name']),
  'job'=>$badge['job'],
  'company'=>$badge['company'],
  'category'=>registrationBadgeLabel($badge['badge_kind']),
  'qr'=>$badge['badge'],
 ];
 totemJson(200,['ok'=>true,'mode'=>TOTEM_PRINTER_MODE,'sent'=>totemSendToPrinter($event,$label),'label'=>$label]);
}

// Punto unico per l'invio alla stampante. In simulazione non stampa nulla:
// l'etichetta viene mostrata a schermo dal totem.
function totemSendToPrinter(array $event,array $label): bool {
 if(TOTEM_PRINTER_MODE==='simulation')return false;
 throw new DomainException('Stampante di rete non ancora configurata.');
}

function deskTotemSettings(array $event,bool $isPost): void {
 $id=(int)$event['id'];
 $user=me();
 if(!$user||!canManageEvent($user,$id))
  error(403,'Le impostazioni del totem sono riservate ad amministratori e Organizer dell’evento, con il proprio account.');
 $settings=totemSettings($id);
 if($isPost&&field('test_print',1)==='1'){
  audit('totem stampa di prova',$id);
  $sent=totemSendToPrinter($event,totemSampleLabel($event));
  flash($sent?'Etichetta di prova inviata alla stampante.':
   'Stampa di prova in simulazione: nessuna stampante collegata. Per vedere l’etichetta usa «Stampa di prova» nel pannello staff del totem (⚙).');
  amvRedirect('desk-totem-settings',['e'=>$id]);
 }
 if($isPost){
  $operational=totemOperationalInput();
  $ssid=field('wifi_ssid',32);
  $security=field('wifi_security',8);
  if(!in_array($security,['WPA','WEP','nopass'],true))throw new DomainException('Scegli il tipo di protezione del Wi-Fi.');
  $password=field('wifi_password',63);
  if($ssid!==''&&$security!=='nopass'&&$password==='')throw new DomainException('Inserisci la password del Wi-Fi o scegli «Rete aperta».');
  $pin=field('reprint_pin',12);
  if($pin!==''&&!preg_match('/\A[0-9]{3,8}\z/',$pin))throw new DomainException('Il PIN di ristampa deve avere da 3 a 8 cifre.');
  $language=field('language',2);
  $welcome=[];
  foreach(['it','en'] as $l){
   $welcome['welcome_title_'.$l]=field('welcome_title_'.$l,120);
   $welcome['welcome_text_'.$l]=preg_replace('/\s+/u',' ',field('welcome_text_'.$l,600));
   if(mb_strlen($welcome['welcome_title_'.$l])>40||mb_strlen($welcome['welcome_text_'.$l])>200)
    throw new DomainException('Il titolo di benvenuto può avere al massimo 40 caratteri e il messaggio 200.');
  }
  $settings=[
   'wifi_ssid'=>$ssid,'wifi_password'=>$security==='nopass'?'':$password,'wifi_security'=>$security,
   'wifi_hidden'=>($_POST['wifi_hidden']??null)==='1',
   'reprint_pin_hash'=>$pin!==''?password_hash($pin,PASSWORD_DEFAULT):$settings['reprint_pin_hash'],
   'show_gamification'=>($_POST['show_gamification']??null)==='1',
   'show_sponsors'=>($_POST['show_sponsors']??null)==='1',
   'language'=>$language==='en'?'en':'it',
  ]+$welcome+$operational;
  saveTotemSettings($id,$settings);
  audit('totem impostazioni',$id);
  flash('Impostazioni del totem salvate.');
  amvRedirect('desk-totem-settings',['e'=>$id]);
 }
 $gamification=gamificationSettings($id);
 $gamificationOn=$gamification&&flag($gamification['enabled']);
 $select=function(string $name,array $options,string $value): string {
  $html='<select name="'.h($name).'">';
  foreach($options as $k=>$label)$html.='<option value="'.h($k).'"'.($k===$value?' selected':'').'>'.h($label).'</option>';
  return $html.'</select>';
 };
 $wifi=totemWifiPayload($settings);
 $body=heading('Impostazioni totem',$event['title']).
  '<div class=toolbar>'.a('desk-totem','Apri il totem',['e'=>$id],'button').'</div>'.
  post('desk-totem-settings',['e'=>$id]).
  '<section class=surface><h2>Funzionamento</h2>'.
   '<label>Modalità'.$select('mode',TOTEM_MODES,$settings['mode']).'</label>'.
   '<p>«Solo check-in» registra l’arrivo ma non stampa: utile se la stampante è guasta o senza etichette. «Solo agenda» è per quando i check-in sono chiusi: il totem mostra l’agenda a tutto schermo e non accetta QR. «In pausa» ferma il totem e invita a rivolgersi al desk.</p>'.
   in('Secondi per premere «Stampa etichetta» (da 5 a 60)','print_seconds',(string)$settings['print_seconds'],'number',true,'min=5 max=60 step=1').
   '<label>Velocità del banner sponsor'.$select('sponsor_speed',TOTEM_SPEEDS,$settings['sponsor_speed']).'</label>'.
   check('Mostra l’agenda (sessione in corso e successive) nella schermata di attesa','show_agenda',$settings['show_agenda']).
   '<p>'.(totemAgenda($event)?'L’agenda dell’evento contiene '.count(totemAgenda($event)).' sessioni.':
    '<strong>L’evento non ha ancora un’agenda:</strong> il riquadro comparirà quando l’agenda sarà importata da Sessionize.').'</p>'.
   '<p>Queste impostazioni si possono cambiare anche dal totem: pulsante ⚙ in alto e PIN di ristampa. Dal totem non si possono cambiare Wi-Fi, PIN e testi.</p>'.
  '</section>'.
  '<section class=surface><h2>Wi-Fi per i partecipanti</h2>'.
   '<p>Sul totem compare il pulsante «Wi-Fi» con il QR per collegarsi. Lascia vuoto il nome della rete per nasconderlo.</p>'.
   in('Nome della rete (SSID)','wifi_ssid',$settings['wifi_ssid'],'text',false,'maxlength=32 autocomplete=off').
   '<label>Protezione'.$select('wifi_security',['WPA'=>'WPA/WPA2/WPA3','WEP'=>'WEP','nopass'=>'Rete aperta'],$settings['wifi_security']).'</label>'.
   in('Password del Wi-Fi','wifi_password',$settings['wifi_password'],'text',false,'maxlength=63 autocomplete=off').
   check('Rete nascosta','wifi_hidden',$settings['wifi_hidden']).
   ($wifi!==''?'<div class=totem-settings-qr><span class=qr data-qr="'.h($wifi).'"></span><p>Anteprima del QR mostrato sul totem.</p></div>':'').
  '</section>'.
  '<section class=surface><h2>Ristampa controllata</h2>'.
   '<p>Chi ha già stampato l’etichetta può averne una copia solo con il PIN dello staff. '.
   ($settings['reprint_pin_hash']===''?'<strong>PIN attuale: quello predefinito (123).</strong> Cambialo prima dell’evento.':'Il PIN è stato personalizzato.').'</p>'.
   in('Nuovo PIN di ristampa (da 3 a 8 cifre, vuoto per non cambiarlo)','reprint_pin','','password',false,'inputmode=numeric pattern="[0-9]{3,8}" maxlength=8 autocomplete=new-password').
  '</section>'.
  '<section class=surface><h2>Gamification</h2>'.
   '<p>Stato per questo evento: <strong>'.($gamificationOn?'attiva':'non attiva').'</strong>. '.
   'Quando è attiva, il check-in al totem assegna i punti previsti e il totem può mostrarli.</p>'.
   check('Mostra i punti sul totem dopo il check-in','show_gamification',$settings['show_gamification']).
   (flag($user['admin'])||organizesEvent((int)$user['id'],$id)?'<p>'.a('admin-gamification','Configura la gamification dell’evento',['e'=>$id]).'</p>':'').
  '</section>'.
  '<section class=surface><h2>Messaggio di benvenuto</h2>'.
   '<p>Il titolo sostituisce «Benvenuto!» nella schermata di attesa. Il messaggio compare sotto, e anche dopo il check-in: usalo per indicazioni come la sala o il guardaroba. Se lasci vuoto l’inglese, il totem usa il testo italiano.</p>'.
   in('Titolo in italiano (max 40 caratteri)','welcome_title_it',$settings['welcome_title_it'],'text',false,'maxlength=40 placeholder="Benvenuto!"').
   '<label>Messaggio in italiano (max 200 caratteri)<textarea name=welcome_text_it maxlength=200 rows=2>'.h($settings['welcome_text_it']).'</textarea></label>'.
   in('Title in English (max 40 characters)','welcome_title_en',$settings['welcome_title_en'],'text',false,'maxlength=40 placeholder="Welcome!"').
   '<label>Message in English (max 200 characters)<textarea name=welcome_text_en maxlength=200 rows=2>'.h($settings['welcome_text_en']).'</textarea></label>'.
  '</section>'.
  '<section class=surface><h2>Schermata di attesa</h2>'.
   check('Mostra i loghi degli sponsor attivi (solo per eventi pubblicati)','show_sponsors',$settings['show_sponsors']).
   '<label>Lingua iniziale'.$select('language',['it'=>'Italiano','en'=>'English'],$settings['language']).'</label>'.
   '<p>Il partecipante può sempre passare da italiano a inglese con il pulsante in alto; dopo ogni persona il totem torna alla lingua iniziale.</p>'.
  '</section>'.
  button('Salva impostazioni').'</form>'.
  '<section class=surface><h2>Stampa di prova</h2>'.
   '<p>Stampa un’etichetta di prova senza registrare nessun check-in. Ora la stampa è in simulazione: per vedere l’etichetta a schermo usa il pannello staff del totem.</p>'.
   post('desk-totem-settings',['e'=>$id]).'<input type=hidden name=test_print value=1>'.button('Stampa etichetta di prova','secondary').'</form>'.
  '</section>'.
  '<script defer src="'.h(asset('qrcode.js')).'"></script><script defer src="'.h(asset('badges.js?v=2')).'"></script>';
 page('Impostazioni totem',$body);
}
