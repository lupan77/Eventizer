<?php
declare(strict_types=1);
defined('AMV') || exit;

const DESK_STATUSES=[
 'checkin'=>'Check-in da fare',
 'badge'=>'Badge da ritirare',
 'delivered'=>'Badge consegnato',
];

const BADGE_PLAN_VERSION=3;

function deskFilterParams(): array {
 $filters=[];
 foreach(['categoria'=>EVENT_REGISTRATION_KINDS,'stato'=>DESK_STATUSES] as $key=>$options){
  $value=$_GET[$key]??'';
  if(is_string($value)&&isset($options[$value]))$filters[$key]=$value;
 }
 return $filters;
}

function lockOpenDesk(int $id): array {
 $event=one('SELECT * FROM events WHERE id=? FOR UPDATE',[$id]);
 if(!$event||!flag($event['desk_open'])||flag($event['archived']))throw new DomainException('Desk non attivo.');
 return $event;
}

function deskRecoveryMode(array $event): bool {
 return !flag($event['desk_open'])||flag($event['archived']);
}

function deskAreaLink(array $event): string {
 $params=['e'=>$event['id']];
 if(!deskRecoveryMode($event))return a('desk','Apri desk',$params,'button');
 return a('desk-fast','Recupera scansioni',$params,'button').
  (flag($event['archived'])?' '.a('desk','Consulta desk archiviato',$params,'button secondary'):'');
}

function registerDeskArrival(int $id,array $details,string $key,bool $confirmed,bool $emailLogin): ?array {
 return atomic(function()use($id,$details,$key,$confirmed,$emailLogin){
  $email=$details['email'];
  query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$email]);
  $event=lockOpenDesk($id);
  if(one('SELECT id FROM people WHERE event_id=? AND walkin_request=?',[$id,$key]))return null;
  $existing=one('SELECT p.checked_in FROM people p LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
   WHERE p.event_id=? AND '.eventPersonKey()."='email:'||? AND (p.eligible OR p.checked_in IS NOT NULL)
   ORDER BY p.checked_in DESC NULLS LAST LIMIT 1",[$id,$email]);
  if($existing)throw new DomainException($existing['checked_in']!==null?
   'Questa persona risulta già presente. Cerca il suo nominativo nel desk.':
   'Esiste già un iscritto con questa email. Cercalo nel desk.');
  $present=eventPresent($id);
  if(!$confirmed&&$present>=(int)$event['capacity'])return [$present,(int)$event['capacity']];
  [$first,$last,$company,$job]=[$details['first_name'],$details['last_name'],$details['company'],$details['job']];
  $account=portalAccount($email,false)??one('INSERT INTO portal_accounts
   (email,first_name,last_name,company,job,email_unverified) VALUES(?,?,?,?,?,true) RETURNING *',
   [$email,$first,$last,$company,$job])??throw new DomainException('Impossibile salvare il profilo.');
  $written=query('INSERT INTO people(event_id,first_name,last_name,email,company,job,badge,walkin_request,checked_in,
    sharing,registered,portal_account_id) VALUES(?,?,?,?,?,?,?,?,clock_timestamp(),true,true,?)
   ON CONFLICT(event_id,portal_account_id) DO UPDATE SET first_name=excluded.first_name,last_name=excluded.last_name,
    email=excluded.email,company=excluded.company,job=excluded.job,badge=excluded.badge,walkin_request=excluded.walkin_request,
    checked_in=excluded.checked_in,sharing=true,sharing_registrants=false,registered=true,eligible=true,cancelled_at=NULL,
    badge_pdf=NULL,print_owner=NULL,printed=NULL,delivered=NULL
   WHERE people.cancelled_at IS NOT NULL AND NOT people.eligible AND people.checked_in IS NULL',
   [$id,$first,$last,$email,$company,$job,bin2hex(random_bytes(16)),$key,$account['id']])->rowCount();
  if($written!==1)throw new DomainException('Iscrizione non disponibile. Cerca il nominativo nel desk.');
  query('DELETE FROM event_waitlist WHERE event_id=? AND account_id=?',[$id,$account['id']]);
  if(!$emailLogin&&$account['password_hash']===null&&!operatingAccountExists($email))
   query("INSERT INTO participant_applications(email,first_name,last_name,company,job,linkedin)
    VALUES(?,?,?,?,?,'') ON CONFLICT(email) DO NOTHING",[$email,$first,$last,$company,$job]);
  audit('arrivo registrato',$id);
  return null;
 });
}

function reception(string $r,bool $p): void {
 global $cfg;
 $id=id('e');
 if($r==='desk-index'&&!$p&&standard()&&($user=me())){
  $html=heading('Desk').'<div class=cards>';
  $events=desksFor((int)$user['id']);
  foreach($events as $event){
   routeEvent($event);
   $html.='<section class=surface><h2>'.h($event['title']).'</h2><p>'.h($event['venue']).'</p>'.
    deskAreaLink($event).'</section>';
  }
  page('Desk',$html.($events?'':'<p>Nessun desk assegnato è disponibile.</p>').'</div>');
  return;
 }
 if($r==='desk-index')$r='desk-login';
 if($r==='desk-login'){
  if($id&&$p){
   $pin=field('pin',4);
   if(!preg_match('/\A[0-9]{4}\z/',$pin))throw new DomainException('Inserisci quattro cifre.');
   $result=atomic(function()use($id,$pin,$cfg){
    $event=one("SELECT desk_open,archived,test_only,pin_epoch,pin_limit,CASE WHEN pin_window>clock_timestamp()-interval '2 minutes' THEN pin_fails ELSE 0 END AS fails FROM events WHERE id=? FOR UPDATE",[$id]);
    if(!$event||!flag($event['desk_open'])||flag($event['archived'])||flag($event['test_only']))return ['error'=>'Desk disabilitato.','status'=>403];
    if($event['fails']>=$event['pin_limit'])return ['error'=>'Troppi tentativi. Riprova tra due minuti.','status'=>429];
    $user=one('SELECT u.id,u.version,u.admin,u.test_only,d.version AS desk_version FROM users u JOIN desks d ON d.user_id=u.id
     WHERE d.event_id=? AND d.pin_hash=? AND u.active AND NOT u.test_only',
     [$id,hash_hmac('sha256',$id.':'.$pin,$cfg['secret'])]);
    if(!$user){
     query("UPDATE events SET pin_fails=CAST(? AS smallint)+1,
       pin_window=CASE WHEN CAST(? AS smallint)=0 THEN clock_timestamp() ELSE pin_window END WHERE id=?",
       [$event['fails'],$event['fails'],$id]);return ['error'=>'PIN non valido.','status'=>403];
    }
    return ['user'=>$user,'pin_epoch'=>(int)$event['pin_epoch']];
   });
   if(isset($result['error']))error($result['status'],$result['error']);
   startOperatorSession($result['user'],'desk',$id,
    ['pin_event'=>$id,'pin_epoch'=>$result['pin_epoch'],'pin_version'=>(int)$result['user']['desk_version']]);
   amvRedirect(deskLoginDestination(),['e'=>$id]);
  }
  $html=heading('Accoglienza','Accesso al desk');
  if($id){
   $e=event($id);
   $params=deskLoginParams($id,deskLoginDestination());
   if(deskRecoveryMode($e)){
    if(deskLoginDestination()==='desk-fast')amvRedirect('desk-account',$params+['scaduta'=>1]);
    error(403,'Desk non attivo.');
   }
   $html.='<section class="surface setup">'.operatorExpiredNotice().post('desk-login',$params).
    in('PIN della postazione','pin','','password',true,'inputmode=numeric maxlength=4 pattern="[0-9]{4}" autofocus').
    button('Entra al desk').'</form><p>'.a('desk-account','Usa il tuo account',$params).'</p></section>';
  }else{
   $html.='<div class=cards>';
   foreach(rows("SELECT e.id,e.slug,e.title,e.venue FROM events e WHERE e.desk_open AND e.published AND NOT e.archived
    AND NOT e.test_only
    AND EXISTS(SELECT 1 FROM desks d JOIN users u ON u.id=d.user_id WHERE d.event_id=e.id AND u.active
     AND NOT u.test_only) ORDER BY e.start_at") as $e){
    routeEvent($e);
    $html.='<section class=surface><h2>'.h($e['title']).'</h2><p>'.h($e['venue']).'</p>'.a('desk','Apri desk',['e'=>$e['id']],'button').'</section>';
   }
   $html.='<section class=surface><h2>Hai un account?</h2>'.a('login','Accedi alle tue assegnazioni').'</section></div>';
  }
  page('Desk',$html);return;
 }
 if(!$p&&$id&&!me()&&in_array($r,['desk-fast','desk-scan','desk-totem'],true))
  amvRedirect('desk-login',deskLoginParams($id,$r)+['scaduta'=>1]);
 if($r==='desk-sync'&&$p)deskSync($id);
 if($r==='desk-fast'&&!$p){
  $event=event($id);
  if(deskRecoveryMode($event)){
   $user=me();
   if(!standard())amvRedirect('desk-account',deskLoginParams($id,$r));
   if(!$user||!deskAssignmentAllows($user,$event,$_SESSION))error(403,'Accesso alla postazione revocato.');
   deskFast($event);
  }else deskFast(desk($id));
  return;
 }
 $event=desk($id,!$p&&in_array($r,['desk','desk-live'],true));
 switch($r){
 case 'desk-live':if($p)break; deskLive($id);return;
 case 'desk-queue':printQueue($id,$event,$p);return;
 case 'desk-scan':deskScan($event,$p);return;
 case 'desk-totem':deskTotem($event,$p);return;
 case 'desk-totem-print':if(!$p)break; deskTotemPrint($event);
 case 'desk-totem-settings':deskTotemSettings($event,$p);return;
 case 'desk-totem-admin':if(!$p)break; deskTotemAdmin($event);
 case 'desk-checkin':
 case 'desk-deliver':
 case 'desk-reset-pdf':
  if(!$p)break;
  $person=id('person');$args=[$id,$person];
  $statement=match($r){
   'desk-checkin'=>'UPDATE people SET checked_in=coalesce(checked_in,clock_timestamp()) WHERE event_id=? AND id=? AND eligible',
   'desk-deliver'=>'UPDATE people SET delivered=coalesce(delivered,clock_timestamp()) WHERE event_id=? AND id=? AND checked_in IS NOT NULL',
   'desk-reset-pdf'=>'UPDATE people SET badge_pdf=NULL WHERE event_id=? AND id=?'
  };
  $n=$r==='desk-checkin'?atomic(function()use($id,$statement,$args){
   lockOpenDesk($id);
   return query($statement,$args)->rowCount();
  }):query($statement,$args)->rowCount();
  if($n)audit($r,$id);
  flash(!$n?'Operazione non disponibile.':match($r){'desk-checkin'=>'Presenza registrata.','desk-deliver'=>'Consegna registrata.',default=>'Preparazione etichetta azzerata.'});
  amvRedirect('desk',['e'=>$id,'q'=>isset($_POST['q'])?field('q',200):'','size'=>(id('size')?:50),'p'=>(id('p')?:1)]+deskFilterParams());
 case 'desk-arrival':
  if(!$p){deskArrivalView($event,$id);return;}
  $first=field('first',100);$last=field('last',100);$email=email();$key=field('request',40);
  if($first===''||$last===''||!preg_match('/\A[a-f0-9]{32}\z/',$key))throw new DomainException('Controlla nome, cognome e richiesta.');
  if(($_POST['privacy']??null)!=='1')throw new DomainException('Conferma di aver mostrato l’informativa.');
  $company=field('company',160);$job=field('job',160);
  $confirmation=hash_hmac('sha256',serialize([$id,$key,$first,$last,$email,$company,$job,session_id()]),$cfg['secret']);
  $confirmed=hash_equals($confirmation,field('arrival_confirmation',64));
  $warning=registerDeskArrival($id,['email'=>$email,'first_name'=>$first,'last_name'=>$last,'company'=>$company,'job'=>$job],
   $key,$confirmed,mailMode(participantMailSettings())==='graph');
  if($warning){
   [$present,$capacity]=$warning;
   $form=post('desk-arrival',['e'=>$id]);
   foreach(['first'=>$first,'last'=>$last,'email'=>$email,'company'=>$company,'job'=>$job,'request'=>$key,
    'privacy'=>'1','arrival_confirmation'=>$confirmation] as $name=>$value)
    $form.='<input type=hidden name="'.$name.'" value="'.h($value).'">';
   page('Conferma arrivo oltre capienza',heading('Conferma arrivo oltre capienza',$event['title']).
    '<section class="surface setup"><p class=alert role=alert>Presenti: '.$present.' su '.$capacity.
    '. Registrare questo arrivo supererà la capienza prevista.</p><p>'.h($first.' '.$last).'</p>'.$form.
    '<div class=booking-actions>'.a('desk-arrival','Annulla',['e'=>$id],'button secondary').
    button('Conferma arrivo oltre capienza','danger').'</div></form></section>');return;
  }
  flash('Iscrizione e check-in registrati.');amvRedirect('desk',['e'=>$id,'q'=>$email]);
 case 'desk-batches':badgeBatches($id,$event,$p);return;
 case 'badge':
  if(!$p)break;
  $person=id('person');$block=id('block');
  if($person)$people=rows('SELECT * FROM people WHERE id=? AND event_id=? AND (eligible OR checked_in IS NOT NULL)',[$person,$id]);
  elseif($block){
   $plan=badgePlan($id);
   if(!$plan||!hash_equals($plan['key'],field('plan',40))||!isset($plan['blocks'][$block-1]))error(409,'Divisione scaduta. Riapri i blocchi.');
   $keys=$plan['blocks'][$block-1];$marks=implode(',',array_fill(0,count($keys),'?'));
   $rows=rows('SELECT * FROM ('.deskBadgePeople(false).") badge_people WHERE person_key IN ($marks)",[$id,...$keys]);
   $index=array_column($rows,null,'person_key');$people=[];
   foreach($keys as $k)if(isset($index[$k]))$people[]=$index[$k];
  }else $people=rows('SELECT * FROM ('.deskBadgePeople(false).') badge_people ORDER BY last_name,first_name,id',[$id]);
  if(!$people)error(404,'Nessuna etichetta disponibile.');
  $keys=array_column($people,'id');$marks=implode(',',array_fill(0,count($keys),'?'));
  query("UPDATE people SET badge_pdf=coalesce(badge_pdf,clock_timestamp()) WHERE event_id=? AND id IN ($marks)",[$id,...$keys]);
  printBadges($event,$people,$id,$block,$person>0&&id('stampa')===1);return;
 case 'desk':
  if($p){
   if(field('action')!=='category')error(405,'Operazione non disponibile.');
   atomic(function()use($id){
    lockOpenDesk($id);
    updateEventPersonCategory($id,id('person'));
   });
   flash('Categoria aggiornata. Puoi stampare il badge aggiornato.');
   $filters=deskFilterParams();
   $page=id('p')?:1;
   if(isset($filters['categoria'])&&$filters['categoria']!==field('registration_kind',32)){
    unset($filters['categoria']);
    $page=1;
   }
   amvRedirect('desk',['e'=>$id,'vista'=>'registrazione','q'=>field('q',200),'size'=>(id('size')?:50),'p'=>$page]+$filters);
  }
  deskView($event,$id);return;
 }
 error(405,'Operazione non disponibile.');
}
function deskView(array $e,int $id): void {
 $archived=flag($e['archived']);
 if($archived)$GLOBALS['desk_archive_view']=true;
 $value=$_GET['q']??'';$q=is_string($value)?substr(trim($value),0,200):'';
 $filters=deskFilterParams();
 $size=in_array(id('size'),[50,100,150],true)?id('size'):50;$page=max(1,id('p'));
 $identity=eventPersonKey();
 $search=$q!==''?",bool_or(strpos(lower(concat_ws(' ',p.first_name,p.last_name,p.email,p.company,p.job,p.badge,a.identity_email)),lower(?))>0)
  OVER (PARTITION BY $identity) AS matches":'';
 $roster=" FROM (SELECT DISTINCT ON ($identity) p.*$search FROM people p
  LEFT JOIN portal_accounts a ON a.id=p.portal_account_id
  WHERE p.event_id=? AND (p.eligible OR p.checked_in IS NOT NULL)
  ORDER BY $identity,(p.checked_in IS NOT NULL) DESC,".deskBadgeOrder().") roster";
 $where=$q!==''?' WHERE matches':' WHERE true';
 $queryParams=$q!==''?[$q,$id]:[$id];
 if(isset($filters['categoria'])){
  $where.=' AND badge_kind=?';
  $queryParams[]=$filters['categoria'];
 }
 $where.=match($filters['stato']??''){
  'checkin'=>' AND checked_in IS NULL',
  'badge'=>' AND checked_in IS NOT NULL AND delivered IS NULL',
  'delivered'=>' AND delivered IS NOT NULL',
  default=>'',
 };
 $searching=$archived||$q!==''||$filters!==[];
 $total=$searching?(int)one('SELECT count(*) AS n'.$roster.$where,$queryParams)['n']:0;
 $pages=max(1,(int)ceil($total/$size));$page=min($pages,$page);$offset=($page-1)*$size;
 $list=$total?rows('SELECT id,first_name,last_name,email,company,job,badge_kind AS registration_kind,registration_kind AS base_registration_kind,admin_staff,checked_in,badge_pdf,delivered,sharing,eligible'.
  $roster.$where.' ORDER BY last_name,first_name,id LIMIT '.$size.' OFFSET '.$offset,$queryParams):[];
 $results='<section id=desk-results class=surface><div class=section-head><h2 id=desk-results-heading tabindex=-1>Partecipanti</h2>'.
  ($searching?'<span class=pill data-desk-result-count>'.$total.($total===1?' risultato':' risultati').'</span>':'').'</div>';
 if($list)$results.='<ul class=list>';
 $opArgs=['e'=>$id,'size'=>$size,'p'=>$page]+$filters;
 $canSetCategory=standard()&&flag(me()['admin']??false);
 foreach($list as $x){
  $args=$opArgs+['person'=>$x['id']];
  $results.='<li><div><strong>'.h($x['first_name'].' '.$x['last_name']).'</strong><small>'.h(implode(' · ',array_filter([$x['job'],$x['company'],$x['email']]))).'</small><div class=tags>'.
   '<span class=pill>'.h(registrationBadgeLabel($x['registration_kind'])).'</span>'.
   ($x['checked_in']?'<span class=pill>Presente</span>':'').($x['badge_pdf']?'<span class=pill>Etichetta preparata</span>':'').($x['delivered']?'<span class=pill>Consegnato</span>':'').
   (flag($x['sharing'])?'<span class=pill>Condivisione attiva</span>':'').'</div></div>';
  if($archived){$results.='</li>';continue;}
  $results.='<div class=row>';
  $action=function(string $r,string $label,string $class='secondary')use($args,$q){
   return post($r,$args).'<input type=hidden name=q value="'.h($q).'">'.button($label,$class).'</form>';
  };
  if(!$x['checked_in']&&flag($x['eligible']))$results.=$action('desk-checkin','Check-in','');
  if(flag($x['eligible'])||$x['checked_in']){
   $results.=deskPrintButton($id,(int)$x['id'],(bool)($x['badge_pdf']||$x['delivered']));
   if($canSetCategory&&!flag($x['admin_staff']))
    $results.=eventPersonCategoryForm('desk',$args,$x,'<input type=hidden name=q value="'.h($q).'">');
  }
  if($x['checked_in']&&!$x['delivered'])$results.=$action('desk-deliver','Segna come consegnato');
  if($x['badge_pdf'])$results.=$action('desk-reset-pdf','Azzera preparazione etichetta');
  $results.='</div></li>';
 }
 $params=['e'=>$id,'vista'=>'registrazione','size'=>$size,'q'=>$q]+$filters;
 if($list)$results.='</ul>';
 if($pages>1)$results.='<nav class=pagination aria-label="Pagine del desk">'.
  ($page>1?a('desk','Precedente',$params+['p'=>$page-1],'pager'):'').'<span>Pagina '.$page.' di '.$pages.'</span>'.
  ($page<$pages?a('desk','Successiva',$params+['p'=>$page+1],'pager'):'').'</nav>';
 $results.='</section>';
 if(($_GET['partial']??null)==='1'){echo $results;return;}
 $count=eventDeskMetrics($id);
 $select='<label>Per pagina<select name=size>';foreach([50,100,150] as $n)$select.='<option'.($size===$n?' selected':'').'>'.$n.'</option>';
 $select.='</select></label>';
 $filterSelect=static function(string $label,string $name,array $options)use($filters): string {
  $html='<label>'.h($label).'<select name="'.h($name).'"><option value="">Tutti</option>';
  foreach($options as $key=>$value)$html.='<option value="'.h($key).'"'.(($filters[$name]??'')===$key?' selected':'').'>'.h($value).'</option>';
  return $html.'</select></label>';
 };
 $categories=['participant'=>registrationBadgeLabel('participant')]+EVENT_REGISTRATION_KINDS;
 $defaultScan=!$archived&&array_diff_key($_GET,array_flip(['e','r']))===[]?
  ' data-mobile-scan="'.h(url('desk-fast',['e'=>$id])).'"':'';
 $html=heading('Accoglienza',$e['title']).deskLiveMarkup($id,$count).
  ($archived?'<p class=muted>Evento archiviato · Sola lettura</p>':
   '<section class="surface desk-reader" aria-labelledby=desk-reader-heading><h2 id=desk-reader-heading>Scansiona con il lettore QR</h2>'.
   deskReaderForm($id).'</section>').
  '<section class=surface aria-labelledby=desk-search-heading><h2 id=desk-search-heading>Cerca partecipante</h2>'.
  '<form class="searchbar desk-searchbar" id=desk-search method=get action="'.h(url('desk',['e'=>$id])).'"'.$defaultScan.'>'.
  '<input type=hidden name=vista value=registrazione>'.
  in('Nome, email, azienda o QR','q',$q,'search',false,'autocomplete=off').
  $filterSelect('Categoria','categoria',$categories).$filterSelect('Stato','stato',DESK_STATUSES).$select.button('Cerca').'</form></section><p id=search-status role=status></p>'.
  $results;
 page('Accoglienza',$html);
}

function deskArrivalView(array $event,int $id): void {
 $html=heading('Nuovo arrivo',$event['title']).deskLiveMarkup($id,eventDeskMetrics($id)).
  '<section class="surface setup" id=desk-arrival>'.post('desk-arrival',['e'=>$id]).
  '<input type=hidden name=request value="'.bin2hex(random_bytes(16)).'"><div class=split>'.in('Nome','first').in('Cognome','last').'</div>'.
  in('Email','email','','email').in('Azienda','company','','text',false).in('Ruolo','job','','text',false).
  '<p class=muted>Per i nuovi profili gli aggiornamenti sugli eventi sono attivi. Il partecipante può disattivarli dal proprio profilo.</p>'.
  '<label class=toggle><input type=checkbox name=privacy value=1 required checked autocomplete=off>Informativa mostrata</label>'.
  button('Registra arrivo').'</form></section>';
 page('Nuovo arrivo',$html);
}
function badgePlan(int $id): ?array {
 $plan=$_SESSION['badges'][$id]??null;
 return ($plan['version']??null)===BADGE_PLAN_VERSION?$plan:null;
}

function badgeBatches(int $id,array $event,bool $p): void {
 if($p){
  $operation=field('operation');
  if($operation==='reset')unset($_SESSION['badges'][$id]);
  elseif($operation==='prepare'){
   $size=filter_var(field('size'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>500]]);
   if(!$size)throw new DomainException('Indica da 1 a 500 etichette per blocco.');
   $people=array_column(rows('SELECT person_key FROM ('.deskBadgePeople(false).') badge_people ORDER BY last_name,first_name,id',[$id]),'person_key');
   $_SESSION['badges'][$id]=['version'=>BADGE_PLAN_VERSION,'key'=>bin2hex(random_bytes(16)),'size'=>$size,'blocks'=>array_chunk($people,$size)];
  }else error(405,'Operazione non disponibile.');
  amvRedirect('desk-batches',['e'=>$id]);
 }
 $plan=badgePlan($id);
 $body=heading('Lotti di stampa',$event['title']).'<div class=toolbar>'.a('desk-queue','Coda badge',['e'=>$id]).'</div><div class=layout>'.
  '<section class=surface><h2>Blocchi numerati</h2>';
 if(!$plan||!$plan['blocks'])$body.='<p>Nessun blocco disponibile.</p>';
 foreach($plan['blocks']??[] as $i=>$keys){
  $body.='<div class=section-head><span>Blocco '.($i+1).' · '.($i*$plan['size']+1).'–'.($i*$plan['size']+count($keys)).'</span>'.
   post('badge',['e'=>$id,'block'=>$i+1]).'<input type=hidden name=plan value="'.h($plan['key']).'">'.button('Apri blocco','secondary').'</form></div>';
 }
 $body.='</section><aside class=surface><h2>Prepara una serie</h2>'.post('desk-batches',['e'=>$id]).
  '<input type=hidden name=operation value=prepare>'.in('Etichette per blocco','size',(string)($plan['size']??50),'number',true,'min=1 max=500').
  button($plan?'Ricalcola blocchi':'Prepara blocchi').'</form>';
 if($plan)$body.=post('desk-batches',['e'=>$id]).'<input type=hidden name=operation value=reset>'.button('Azzera divisione','secondary').'</form>';
 page('Lotti',$body.'</aside></div>');
}
function printBadges(array $e,array $people,int $id,int $block,bool $openPrint=false,?string $adminReturn=null): void {
 $title=$block?'Badge · blocco '.$block:'Etichette badge';
 $html=heading($title,$e['title']).'<div class="toolbar no-print"><button type=button id=print-page'.($openPrint?' data-open-print':'').'>Stampa o salva PDF</button>'.
  ($adminReturn?a($adminReturn,'Torna all’elenco',['e'=>$id]):a('desk-queue','Coda badge',['e'=>$id])).
  '<p>100 × 62 mm, orizzontale, scala 100%, senza margini o intestazioni.</p></div><div class=labels>';
 foreach($people as $x){
  $category=registrationBadgeLabel($x['badge_kind']);
  $html.='<article class=label-card><span class=label-brand>'.h($e['title']).'</span><div class=label-content><div><strong>'.
   h($x['first_name'].' '.$x['last_name']).'</strong><p>'.h($x['job']).'</p><p>'.h($x['company']).'</p></div>'.
   '<div class=label-code><span class=label-category>'.h($category).'</span>'.
   '<span class=qr data-qr="'.h($x['badge']).'"></span></div></div></article>';
 }
 page($title,$html.'</div><script defer src="'.h(asset('qrcode.js')).'"></script><script defer src="'.h(asset('badges.js?v=2')).'"></script>');
}

function printQueue(int $eventId, array $event, bool $isPost): void {
 $user=me();
 $admin=canManageEvent($user,$eventId);
 $userId=(int)$user['id'];
 if($isPost){
  $operation=field('operation',20);
  $person=id('person');
  atomic(function()use($operation,$person,$eventId,$userId,$admin){
   lockOpenDesk($eventId);
   if($operation==='claim'){
    $changed=query('UPDATE people SET print_owner=? WHERE id=(SELECT id FROM ('.deskBadgePeople().') badge_people
     WHERE delivered IS NULL AND print_owner IS NULL AND printed IS NULL ORDER BY checked_in,id LIMIT 1)',[$userId,$eventId])->rowCount();
   }else{
    $change=match($operation){
     'printed'=>'printed=coalesce(printed,clock_timestamp())',
     'release'=>'print_owner=NULL,printed=NULL',
     'deliver'=>'delivered=clock_timestamp()',
     default=>throw new DomainException('Operazione di coda non disponibile.')
    };
    $changed=query('UPDATE people SET '.$change.' WHERE id=(SELECT id FROM ('.deskBadgePeople().') badge_people
      WHERE id=? AND delivered IS NULL AND print_owner IS NOT NULL AND (print_owner=? OR CAST(? AS boolean))'.
     ($operation==='deliver'?' AND printed IS NOT NULL':'').')',[$eventId,$person,$userId,(int)$admin])->rowCount();
   }
   if($changed)audit('coda badge '.$operation,$eventId);
   flash($changed?'Coda aggiornata.':'Nessun lavoro disponibile per questa operazione.');
  });
  amvRedirect('desk-queue',['e'=>$eventId]);
 }
 $jobs=rows('SELECT p.id,p.first_name,p.last_name,p.badge_pdf,p.printed,p.print_owner,u.name AS operator
  FROM ('.deskBadgePeople().') p LEFT JOIN users u ON u.id=p.print_owner
  WHERE p.delivered IS NULL
  ORDER BY (p.print_owner=?) DESC NULLS LAST,p.checked_in,p.id',[$eventId,$userId]);
 $action=static fn(string $operation,string $caption,int $person=0)=>post('desk-queue',['e'=>$eventId,'person'=>$person]).
  '<input type=hidden name=operation value="'.h($operation).'">'.button($caption,$operation==='claim'?'':'secondary').'</form>';
 $params=['e'=>$eventId];
 $html=heading('Coda badge',$event['title']).deskLiveMarkup($eventId,eventDeskMetrics($eventId)).'<div class=toolbar>'.
  a('desk-batches','Lotti di stampa',$params,'button secondary').
  post('badge',$params).button('Stampa o ristampa tutte le etichette','secondary').'</form></div>'.
  '<section class=surface><h2>Coda condivisa</h2><div class=toolbar>'.
  a('desk-queue','Aggiorna coda',$params).$action('claim','Prendi il prossimo badge').'</div>';
 if(!$jobs)$html.='<p>Nessun badge in attesa di consegna.</p>';
 $html.='<ul class=list>';
 foreach($jobs as $job){
  $person=(int)$job['id'];$assigned=$job['print_owner']!==null;
  $html.='<li><div><strong>'.h($job['first_name'].' '.$job['last_name']).'</strong><small>'.
   h($job['printed']?'Stampa confermata':($job['badge_pdf']?'Etichetta preparata':'In attesa di stampa')).
   ($assigned?' · '.h($job['operator']):'').'</small></div><div class=row>';
  if($assigned && ($admin || $userId===(int)$job['print_owner'])){
   $html.=post('badge',['e'=>$eventId,'person'=>$person]).button('Apri etichetta','secondary').'</form>';
   $html.=$job['printed']?$action('deliver','Consegna',$person):$action('printed','Conferma stampa',$person);
   $html.=$action('release','Rimetti in coda',$person);
  }
  $html.='</div></li>';
 }
 page('Coda badge',$html.'</ul></section>');
}
