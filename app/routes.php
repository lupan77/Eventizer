<?php
declare(strict_types=1);
defined('AMV') || exit;

const AMV_ROUTES = [
 'privacy'=>'/privacy',
 'robots'=>'/robots.txt', 'sitemap'=>'/sitemap.xml',
 'app-manifest'=>'/applicazione/manifest.webmanifest', 'app-icon'=>'/applicazione/icona',
 'home-banner-image'=>'/testata/immagine', 'home-social-image'=>'/immagine-social',
 'home'=>'/', 'catalog'=>'/eventi', 'event'=>'/eventi/{event}', 'calendar'=>'/eventi/{event}/calendario', 'cover'=>'/eventi/{event}/copertina', 'site-logo'=>'/marchio', 'social-image'=>'/eventi/{event}/immagine-social',
 'event-referral'=>'/eventi/{event}/ref={ref}',
 'event-sponsors'=>'/eventi/{event}/sponsor', 'event-sponsor-logo'=>'/eventi/{event}/sponsor/{s}/logo',
 'participant-login'=>'/accedi', 'participant-code'=>'/accedi/codice', 'participant-register'=>'/accedi/registrati',
 'participant-oidc-start'=>'/accedi/social/inizia',
 'participant-oidc-staff-link'=>'/accedi/social/collega-operatore',
 'participant-oidc-reconcile'=>'/accedi/social/riconcilia-operatore',
 'participant-oidc-register'=>'/accedi/social/registrati',
 'participant-oidc-merge'=>'/accedi/social/collega-account',
 'participant-oidc-link-start'=>'/accedi/profilo/metodi/collega',
 'participant-oidc-link-confirm'=>'/accedi/profilo/metodi/conferma',
 'participant-oidc-verify-link'=>'/accedi/social/conferma',
 'participant-oidc-unlink'=>'/accedi/profilo/metodi/scollega',
 'participant-oidc-microsoft-callback'=>'/accedi/social/microsoft/callback',
 'participant-oidc-google-callback'=>'/accedi/social/google/callback',
 'participant-oidc-linkedin-callback'=>'/accedi/social/linkedin/callback',
 'participant-activate'=>'/accedi/attiva',
 'participant-real-access'=>'/accedi/iscrizioni-reali', 'participant-staff'=>'/accedi/password', 'participant-staff-legacy'=>'/accedi/account-operativo',
 'participant-password-reset'=>'/accedi/password/dimenticata', 'participant-password-code'=>'/accedi/password/reimposta',
 'participant-operating-password'=>'/accedi/password/operativa', 'participant-operating-password-code'=>'/accedi/password/operativa/codice',
 'participant-unsubscribe'=>'/accedi/annulla-avvisi', 'participant-home'=>'/i-miei-eventi',
 'participant-unsubscribe-one-click'=>'/accedi/annulla-avvisi/one-click',
 'participant-profile'=>'/accedi/profilo', 'participant-photo'=>'/accedi/profilo/foto',
 'participant-email-preference'=>'/accedi/profilo/avvisi',
 'participant-enrol'=>'/eventi/{event}/iscriviti', 'participant-event'=>'/i-miei-eventi/{event}',
 'participant-cancel'=>'/i-miei-eventi/{event}/annulla', 'participant-logout'=>'/esci',
 'participant-staff-questions'=>'/i-miei-eventi/{event}/domande-iscrizione',
 'participant-sharing'=>'/i-miei-eventi/{event}/dati-sponsor',
 'participant-sponsor-preferences'=>'/accedi/profilo/dati-sponsor',
 'participant-ticket-resend'=>'/i-miei-eventi/{event}/reinvia-biglietto', 'participant-ticket'=>'/i-miei-eventi/{event}/qr', 'participant-ticket-view'=>'/i-miei-eventi/{event}/biglietto',
 'participant-wallet'=>'/i-miei-eventi/{event}/biglietto/wallet',
 'participant-agenda'=>'/i-miei-eventi/{event}/agenda', 'participant-feedback'=>'/i-miei-eventi/{event}/feedback',
 'participant-address-book'=>'/i-miei-eventi/{event}/rubrica',
 'participant-address-book-logo'=>'/i-miei-eventi/{event}/rubrica/{s}/logo',
 'participant-gamification'=>'/i-miei-eventi/{event}/saldo-punti',
 'participant-gamification-ranking'=>'/i-miei-eventi/{event}/saldo-punti/classifica',
 'participant-gamification-room'=>'/i-miei-eventi/partecipazione/sala',
 'setup'=>'/installazione',
 'admin'=>'/amministrazione', 'admin-login'=>'/amministrazione/accedi', 'admin-mail'=>'/amministrazione/email-iscritti',
 'admin-mfa'=>'/amministrazione/verifica',
 'admin-assigned-events'=>'/area-operativa/eventi',
 'admin-mail-inbox'=>'/amministrazione/email-iscritti/test', 'admin-mail-certificate'=>'/amministrazione/email-iscritti/certificato',
 'admin-campaigns'=>'/amministrazione/comunicazioni', 'admin-campaign'=>'/amministrazione/comunicazioni/messaggio',
 'admin-campaign-status'=>'/amministrazione/comunicazioni/stato', 'admin-campaign-csv'=>'/amministrazione/comunicazioni/report',
 'admin-campaign-image'=>'/amministrazione/comunicazioni/immagine',
 'admin-campaign-count'=>'/amministrazione/comunicazioni/destinatari',
 'admin-reports'=>'/amministrazione/report',
 'admin-backup'=>'/amministrazione/backup', 'admin-backup-status'=>'/amministrazione/backup/stato',
 'admin-backup-download'=>'/amministrazione/backup/scarica',
 'admin-reports-portal-csv'=>'/amministrazione/report/portale',
 'admin-reports-event-csv'=>'/amministrazione/report/evento',
 'admin-campaign-settings'=>'/amministrazione/comunicazioni/impostazioni',
 'admin-campaign-reactivate'=>'/amministrazione/comunicazioni/riattiva-notifiche',
 'admin-appearance'=>'/amministrazione/aspetto',
 'admin-users'=>'/amministrazione/utenti', 'admin-users-all'=>'/amministrazione/utenti/tutti', 'admin-user'=>'/amministrazione/utente',
 'admin-event-preview'=>'/amministrazione/evento/anteprima', 'admin-ticket-resend'=>'/amministrazione/evento/reinvia-biglietto',
 'admin-reminder-test'=>'/amministrazione/evento/prova-promemoria',
 'admin-event-waitlist'=>'/amministrazione/evento/lista-attesa', 'admin-sponsor-edit'=>'/amministrazione/evento/sponsor/modifica',
 'admin-sponsor-logo'=>'/amministrazione/evento/sponsor/logo', 'admin-sponsor-log'=>'/amministrazione/evento/sponsor/download',
 'admin-event'=>'/amministrazione/evento', 'admin-archive'=>'/amministrazione/evento/archivia', 'admin-cover'=>'/amministrazione/evento/copertina',
 'admin-registration-links'=>'/amministrazione/evento/link-iscrizione',
 'admin-delete'=>'/amministrazione/evento/elimina', 'admin-duplicate'=>'/amministrazione/evento/duplica',
 'admin-complete'=>'/amministrazione/evento/concludi',
 'admin-sponsors'=>'/amministrazione/evento/sponsor', 'admin-attendance'=>'/amministrazione/evento/presenze',
 'admin-registrations'=>'/amministrazione/evento/iscritti', 'admin-registrations-csv'=>'/amministrazione/evento/iscritti/csv',
 'admin-participants'=>'/amministrazione/evento/partecipanti',
 'admin-cancelled'=>'/amministrazione/evento/cancellati',
 'admin-social-preview'=>'/amministrazione/evento/anteprima-social', 'admin-event-report'=>'/amministrazione/evento/report',
 'admin-event-referral'=>'/amministrazione/evento/referral',
 'admin-cover-preview'=>'/amministrazione/evento/anteprima-copertina', 'admin-agenda'=>'/amministrazione/evento/sessionize',
 'admin-desk-stations'=>'/amministrazione/evento/postazioni-desk',
 'admin-gamification'=>'/amministrazione/evento/gamification',
 'admin-gamification-room'=>'/amministrazione/evento/gamification/qr-sala',
 'login'=>'/area-operativa/accedi', 'areas'=>'/area-operativa', 'logout'=>'/area-operativa/esci',
 'desk-index'=>'/desk', 'desk'=>'/desk/{event}', 'desk-pin'=>'/desk/{event}/pin',
 'desk-account'=>'/desk/{event}/accedi', 'desk-checkin'=>'/desk/{event}/check-in', 'desk-arrival'=>'/desk/{event}/arrivo',
 'desk-scan'=>'/desk/{event}/scansiona', 'desk-live'=>'/desk/{event}/stato',
 'desk-fast'=>'/desk/{event}/scansione-rapida', 'desk-sync'=>'/desk/{event}/sincronizza',
 'desk-session'=>'/desk/{event}/sessione',
 'desk-batches'=>'/desk/{event}/lotti', 'desk-deliver'=>'/desk/{event}/consegna',
 'desk-reset-pdf'=>'/desk/{event}/azzera-etichetta',
 'desk-queue'=>'/desk/{event}/coda', 'badge'=>'/desk/{event}/badge',
 'sponsor-index'=>'/sponsor', 'sponsor-event'=>'/sponsor/{event}',
 'sponsor-session'=>'/sponsor/{event}/sessione',
 'stand'=>'/sponsor/{event}/stand/{s}', 'stand-capture'=>'/sponsor/{event}/stand/{s}/contatto',
 'stand-add'=>'/sponsor/{event}/stand/{s}/contatto/aggiungi',
 'stand-contact'=>'/sponsor/{event}/stand/{s}/contatto/scheda',
 'stand-config'=>'/sponsor/{event}/stand/{s}/configurazione',
 'stand-appointment'=>'/sponsor/{event}/stand/{s}/contatto/appuntamento',
 'stand-logo'=>'/sponsor/{event}/stand/{s}/logo', 'stand-csv'=>'/sponsor/{event}/stand/{s}/csv',
];

function portalBase(): string {
 $script=str_replace('\\','/',$_SERVER['SCRIPT_NAME']??'/index.php');
 return str_ends_with($script,'/index.php') ? rtrim(dirname($script),'/') : '';
}

function asset(string $name): string {
 return portalBase().'/assets/'.$name;
}

function routeArea(string $route): string {
 return match(true){
  $route==='setup'=>'setup',
  str_starts_with($route,'admin')=>'admin',
  str_starts_with($route,'desk')||$route==='badge'=>'desk',
  str_starts_with($route,'sponsor')||str_starts_with($route,'stand')=>'sponsor',
  in_array($route,['login','areas','logout'],true)=>'staff',
  default=>'public',
 };
}

function requestRoute(): array {
 $raw=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);
 $path=is_string($raw)?$raw:'/';
 $base=portalBase();
 if($base!==''&&($path===$base||str_starts_with($path,$base.'/'))) $path=substr($path,strlen($base));
 $path=rtrim($path,'/')?:'/';
 if($path==='/'||$path==='/index.php'){
  $legacy=$_GET['r']??'home';
  return [is_string($legacy)?$legacy:'missing',[]];
 }
 foreach(AMV_ROUTES as $name=>$template){
  if($template===$path)return [$name,[]];
  if(!str_contains($template,'{'))continue;
  $pattern=strtr($template,[
   '{event}'=>'(?P<event>[a-z0-9]+(?:-[a-z0-9]+)*)',
   '{s}'=>'(?P<s>[1-9][0-9]*)',
   '{ref}'=>'(?P<ref>[^/]+)',
  ]);
  if(preg_match('~\A'.$pattern.'\z~',$path,$matches))return [$name,array_filter($matches,'is_string',ARRAY_FILTER_USE_KEY)];
 }
 return ['missing',[]];
}

function routeEvent(array $event): void {
 $GLOBALS['event_slugs'][(int)$event['id']]=$event['slug'];
}

function eventSlug(int $eventId): ?string {
 if($eventId<1)return null;
 if(!isset($GLOBALS['event_slugs'][$eventId])&&isset($GLOBALS['db'])){
  $event=one('SELECT id,slug FROM events WHERE id=?',[$eventId]);
  if($event)routeEvent($event);
 }
 return $GLOBALS['event_slugs'][$eventId]??null;
}

function bindRoute(array $params): void {
 if(isset($params['event'])){
  unset($_GET['e']);
  $route=$GLOBALS['route'];
  $method=$_SERVER['REQUEST_METHOD'];
  $event=one('SELECT id,slug FROM events WHERE slug=?',[$params['event']]);
  if(!$event&&$method==='GET'&&in_array($route,['event','event-referral','participant-enrol','participant-event',
   'participant-cancel','participant-ticket-view','participant-staff-questions'],true)){
   $target=one('SELECT e.id,e.slug FROM event_slugs_history old JOIN events e ON e.id=old.event_id
    WHERE old.slug=? AND e.published AND NOT e.archived AND NOT e.test_only',[$params['event']]);
   if($target){
    if($route==='event-referral')$event=$target;
    else{
     routeEvent($target);
     $query=$route==='participant-enrol'&&is_string($_GET['invito']??null)?['invito'=>$_GET['invito']]:[];
     header('Location: '.url($route,['e'=>$target['id']]+$query),true,302);
     exit;
    }
   }
  }
  if(!$event&&$route==='participant-staff-questions')return;
  if(!$event)error(404,'Evento non trovato.');
  routeEvent($event);
  $_GET['e']=(string)$event['id'];
 }
 if(isset($params['s'])){
  $_GET['s']=$params['s'];
  if(!one('SELECT 1 FROM sponsors WHERE id=? AND event_id=?',[id('s'),id('e')]))
   error(404,'Stand non disponibile per questo evento.');
 }
}

function url(string $route='home',array $params=[]): string {
 $name=$route==='desk-login'?(empty($params['e'])?'desk-index':'desk-pin'):$route;
 $path=AMV_ROUTES[$name]??null;
 if($path===null)return portalBase().'/index.php?'.http_build_query(['r'=>$route]+$params);
 if(str_contains($path,'{event}')){
  $eventId=(int)($params['e']??0);
  if(!$eventId&&str_starts_with($name,'stand')&&!empty($params['s'])){
   $s=(int)$params['s'];
   if(!isset($GLOBALS['stand_events'][$s])){
    $match=one('SELECT s.event_id,e.slug FROM sponsors s JOIN events e ON e.id=s.event_id WHERE s.id=?',[$s]);
    if($match){
     $GLOBALS['stand_events'][$s]=(int)$match['event_id'];
     routeEvent(['id'=>$match['event_id'],'slug'=>$match['slug']]);
    }
   }
   $eventId=$GLOBALS['stand_events'][$s]??0;
  }
  $slug=eventSlug($eventId);
  if(!$slug)return portalBase().'/index.php?'.http_build_query(['r'=>$route]+$params);
  $path=str_replace('{event}',rawurlencode($slug),$path);
  unset($params['e']);
 }
 if(str_contains($path,'{s}')){
  $path=str_replace('{s}',(string)(int)($params['s']??0),$path);
  unset($params['s']);
 }
 if(str_contains($path,'{ref}')){
  $path=str_replace('{ref}',rawurlencode($params['ref']),$path);
  unset($params['ref']);
 }
 return portalBase().$path.($params?'?'.http_build_query($params):'');
}
