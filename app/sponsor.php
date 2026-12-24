<?php
declare(strict_types=1);
defined('AMV') || exit;

const SPONSOR_EXPORTS=[
 'contacts'=>'CSV dei contatti dello stand','registrants'=>'CSV degli iscritti','present'=>'CSV dei soli presenti',
];
const SPONSOR_FOLLOW_UP=['pending'=>'Da ricontattare','in_progress'=>'In corso','completed'=>'Completato'];
const STAND_APPOINTMENT_MODES=['in_person'=>'In presenza','online'=>'Online'];
const SPONSOR_HISTORY='EXISTS(SELECT 1 FROM contacts c WHERE c.sponsor_id=s.id AND c.event_id=s.event_id)
 OR EXISTS(SELECT 1 FROM sponsor_downloads d WHERE d.sponsor_id=s.id AND d.event_id=s.event_id)';
const SPONSOR_CONSENT='p.sharing AND p.eligible
 AND NOT EXISTS(SELECT 1 FROM portal_accounts a
  WHERE a.identity_email=lower(btrim(p.email)) AND NOT a.test_only AND a.email_unverified)';
const SPONSOR_SHAREABLE=SPONSOR_CONSENT.' AND p.checked_in IS NOT NULL';
const STAND_PROFILE=' LEFT JOIN portal_accounts a ON a.id=p.portal_account_id AND NOT a.test_only AND NOT a.email_unverified';
const STAND_COMPANY="coalesce(nullif(btrim(a.company),''),p.company)";
const STAND_JOB="coalesce(nullif(btrim(a.job),''),p.job)";
const STAND_NAME_MATCH="EXISTS(SELECT 1 FROM (VALUES (concat_ws(' ',p.first_name,p.last_name)),
 (concat_ws(' ',p.last_name,p.first_name))) AS names(label) WHERE strpos(lower(label),lower(?))>0)";
const STAND_CONTACTS=' FROM contacts c JOIN people p ON p.event_id=c.event_id AND p.id=c.person_id
 LEFT JOIN contact_assignments ca ON ca.sponsor_id=c.sponsor_id AND ca.person_id=c.person_id
 LEFT JOIN users assignee ON assignee.id=ca.user_id AND assignee.active AND NOT assignee.test_only'.
 STAND_PROFILE.' WHERE c.sponsor_id=? AND c.event_id=? AND '.SPONSOR_SHAREABLE;

function manageSponsors(int $e,bool $saving): void {
 $event=adminScopedEvent($e);
 $archived=flag($event['archived']);
 if($archived&&($saving||id('s')))error(409,'L’evento è archiviato.');
 $sid=id('s');
 $sponsor=$sid?sponsorForAdmin($e,$sid):null;
 $action=$saving?field('action'):'';
 $globalAdmin=flag(me()['admin']);
 if($saving&&$sponsor&&in_array($action,['enable','disable','delete'],true))changeSponsorStatus($e,$sid,$action);
 if($sponsor&&(!$saving||in_array($action,['add-user','remove-user'],true))){
  admin();
  manageSponsorUsers($event,$sponsor,$saving);
  return;
 }
 if($saving&&!$sid&&in_array($action,['','save'],true))saveSponsor($event,null);
 if($saving&&$sponsor&&$action===''){
  admin();
  query("UPDATE sponsors SET active=?,full_export=?,export_until=CASE WHEN ?=1 THEN clock_timestamp()+interval '7 days' ELSE export_until END WHERE id=? AND event_id=?",
   [(int)isset($_POST['active']),(int)isset($_POST['full_export']),(int)isset($_POST['publish_export']),$sid,$e]);
  flash('Sponsor aggiornato.');
  amvRedirect('admin-sponsors',['e'=>$e]);
 }
 if($saving)error(405,'Operazione non disponibile.');
 $html=heading('Sponsor',$event['title']).'<div class=toolbar>'.a('admin-event','Torna all’evento',['e'=>$e]).
  ($globalAdmin?a('admin-users','Assegna utenti e ruoli'):'').a('admin-sponsor-log','Registro download CSV',['e'=>$e]).'</div><div class=cards>';
 foreach(rows('SELECT s.id,s.name,s.active,s.logo IS NOT NULL AS has_logo,
  (SELECT count(*) FROM sponsor_users su WHERE su.sponsor_id=s.id) AS members,('.SPONSOR_HISTORY.') AS has_history
  FROM sponsors s WHERE s.event_id=? ORDER BY s.name',[$e]) as $s){
  $params=['e'=>$e,'s'=>$s['id']];
  $active=flag($s['active']);
  $history=flag($s['has_history']);
  $html.='<section class=surface>'.sponsorMark($s,'admin-sponsor-logo',$e).
   '<p>'.($active?'Stand attivo':'Stand disattivato').'</p>'.($archived?'':'<div class=row>'.
   a('admin-sponsor-edit','Modifica sponsor',$params,'button secondary').
   ($globalAdmin?a('admin-sponsors','Utenti associati ('.$s['members'].')',$params,'button secondary'):'').
   post('admin-sponsors',$params).'<input type=hidden name=action value="'.($active?'disable':'enable').'">'.
   button($active?'Disattiva sponsor':'Riattiva sponsor','secondary').'</form>'.
   ($globalAdmin&&!$history?a('admin-sponsor-edit','Elimina sponsor',$params+['elimina'=>1],'button danger'):'').'</div>'.
   ($globalAdmin&&$history?'<p class=muted>Lo sponsor ha contatti o download registrati: puoi disattivarlo, ma non eliminarlo.</p>':'')).'</section>';
 }
 page('Sponsor',$html.($archived||!$globalAdmin?'':'<section class=surface><h2>Nuovo sponsor</h2>'.sponsorEditorForm($e,null).'</section>').'</div>');
}

function sponsorForAdmin(int $eventId,int $id): array {
 return one('SELECT s.id,s.name,s.website,s.active,s.full_export,s.registrants_export,s.export_until,s.logo IS NOT NULL AS has_logo,
  ('.SPONSOR_HISTORY.') AS has_history FROM sponsors s WHERE s.event_id=? AND s.id=?',
  [$eventId,$id])??error(404,'Sponsor non disponibile.');
}

function changeSponsorStatus(int $eventId,int $sponsorId,string $action): never {
 if($action==='delete')admin();
 atomic(function()use($eventId,$sponsorId,$action){
  if(!one('SELECT id FROM events WHERE id=? AND NOT archived FOR UPDATE',[$eventId]))
   throw new DomainException('Evento non disponibile o archiviato.');
  $sponsor=one('SELECT active FROM sponsors WHERE event_id=? AND id=? FOR UPDATE',[$eventId,$sponsorId])??
   throw new DomainException('Sponsor non disponibile.');
  if($action==='delete'){
   // Check after locking the sponsor so concurrent inserts referencing it cannot bypass the history check.
   if(flag(sponsorForAdmin($eventId,$sponsorId)['has_history']))
    throw new DomainException('Lo sponsor ha contatti o download registrati e non può essere eliminato.');
   query('DELETE FROM sponsors WHERE event_id=? AND id=?',[$eventId,$sponsorId]);
   audit('sponsor eliminato',$eventId,$sponsorId);
   return;
  }
  $active=$action==='enable';
  if($active===flag($sponsor['active']))return;
  query('UPDATE sponsors SET active=? WHERE event_id=? AND id=?',[(int)$active,$eventId,$sponsorId]);
  audit($active?'sponsor riattivato':'sponsor disattivato',$eventId,$sponsorId);
 });
 flash(match($action){'delete'=>'Sponsor eliminato.','enable'=>'Sponsor riattivato.',default=>'Sponsor disattivato.'});
 amvRedirect('admin-sponsors',['e'=>$eventId]);
}

function sponsorMark(array $sponsor,string $route,int $eventId): string {
 if(!flag($sponsor['has_logo']??false))return '<h2>'.h($sponsor['name']).'</h2>';
 return '<h2><img class=sponsor-logo src="'.h(url($route,['e'=>$eventId,'s'=>$sponsor['id']])).
  '" alt="'.h($sponsor['name']).'"></h2>';
}

function sponsorEditorForm(int $eventId,?array $sponsor): string {
 $params=['e'=>$eventId]+($sponsor?['s'=>$sponsor['id']]:[]);
 $body='<form method=post enctype="multipart/form-data" action="'.h(url($sponsor?'admin-sponsor-edit':'admin-sponsors',$params)).'">'.
  csrf().'<input type=hidden name=action value=save>'.in('Nome sponsor','name',$sponsor['name']??'','text',true,'maxlength=120').
  in('Sito web (facoltativo)','website',$sponsor['website']??'','url',false,'maxlength=2048 placeholder="https://"').
  '<label>Logo dello sponsor (facoltativo)<input type=file name=sponsor_logo accept="'.BRAND_IMAGE_ACCEPT.'"></label>'.
  '<p class=muted>JPG, PNG, WebP o SVG statico fino a 2 MB.</p>';
 if($sponsor&&flag($sponsor['has_logo']))$body.=check('Rimuovi il logo attuale','remove_logo');
 if($sponsor)$body.=check('Stand abilitato','active',flag($sponsor['active']));
 if($sponsor&&flag(me()['admin']))$body.=
  '<fieldset><legend>Esportazioni dell’evento</legend>'.
  check('Consenti CSV degli iscritti','registrants_export',flag($sponsor['registrants_export'])).
  check('Consenti CSV dei soli presenti','full_export',flag($sponsor['full_export'])).
  check('Pubblica gli export autorizzati per sette giorni','publish_export').
  ($sponsor['export_until']?'<p>Scadenza '.h(formatEventTime($sponsor['export_until'])).'</p>':'').'</fieldset>';
 return $body.button($sponsor?'Salva sponsor':'Crea sponsor').'</form>';
}

function editSponsor(int $eventId,bool $saving): void {
 $event=adminScopedEvent($eventId);
 if(flag($event['archived']))error(409,'L’evento è archiviato.');
 $sponsor=sponsorForAdmin($eventId,id('s'));
 if($saving)saveSponsor($event,$sponsor);
 $params=['e'=>$eventId,'s'=>$sponsor['id']];
 if(id('elimina')){
  admin();
  if(flag($sponsor['has_history']))error(409,'Lo sponsor ha contatti o download registrati e non può essere eliminato.');
  page('Elimina sponsor',heading('Elimina sponsor',$event['title']).'<section class="surface setup">'.
   '<p class=alert>L’eliminazione di <strong>'.h($sponsor['name']).'</strong> è definitiva. '.
   'Le associazioni allo stand saranno rimosse; gli account e le iscrizioni all’evento restano invariati.</p>'.
   post('admin-sponsors',$params).'<input type=hidden name=action value=delete><div class=row>'.
   a('admin-sponsors','Annulla',['e'=>$eventId],'button secondary').button('Elimina definitivamente','danger').'</div></form></section>');
  return;
 }
 $body=heading('Modifica sponsor',$event['title']).'<div class=toolbar>'.a('admin-sponsors','Torna agli sponsor',['e'=>$eventId]).
  (flag(me()['admin'])?a('admin-sponsors','Utenti associati',$params,'button secondary'):'').'</div><section class="surface setup">'.
  sponsorMark($sponsor,'admin-sponsor-logo',$eventId).sponsorEditorForm($eventId,$sponsor).'</section>';
 page('Modifica sponsor',$body);
}

function saveSponsor(array $event,?array $sponsor): never {
 if(!$sponsor)admin();
 $globalAdmin=flag(me()['admin']);
 if(!$globalAdmin&&(isset($_POST['registrants_export'])||isset($_POST['full_export'])||isset($_POST['publish_export'])))admin();
 $name=field('name',480);
 if($name===''||mb_strlen($name)>120)throw new DomainException('Inserisci un nome di massimo 120 caratteri.');
 $website=isset($_POST['website'])?standWebsite(field('website',2048)):null;
 [$logo,$remove]=sponsorLogoInput();
 $eventId=(int)$event['id'];
 [$id,$assignable]=atomic(function()use($eventId,$sponsor,$name,$website,$logo,$remove,$globalAdmin){
  $current=one('SELECT test_only,('.ROLE_ASSIGNABLE_EVENT.') AS assignable FROM events e WHERE id=? AND NOT archived FOR UPDATE',[$eventId]);
  if(!$current||(flag(me()['test_only'])&&!flag($current['test_only'])))throw new DomainException('Evento non disponibile.');
  if(!$sponsor){
   $created=one("INSERT INTO sponsors(event_id,name,website,logo) VALUES(?,?,?,decode(?,'base64')) RETURNING id",
    [$eventId,$name,$website??'',$logo===null?null:base64_encode($logo)]);
   $id=(int)$created['id'];
  }else{
   $id=(int)$sponsor['id'];
   $update="UPDATE sponsors SET name=?,active=?,website=coalesce(?,website),logo=CASE WHEN ?=1 THEN NULL ELSE coalesce(decode(?,'base64'),logo) END";
   $params=[$name,(int)isset($_POST['active']),$website,(int)$remove,$logo===null?null:base64_encode($logo)];
   if($globalAdmin){
    $update.=",full_export=?,registrants_export=?,
     export_until=CASE WHEN ?=1 THEN clock_timestamp()+interval '7 days' ELSE export_until END";
    array_push($params,(int)isset($_POST['full_export']),(int)isset($_POST['registrants_export']),(int)isset($_POST['publish_export']));
   }
   if(query($update.' WHERE id=? AND event_id=?',array_merge($params,[$id,$eventId]))->rowCount()!==1)
    throw new DomainException('Sponsor non disponibile.');
  }
  audit($sponsor?'sponsor aggiornato':'sponsor creato',$eventId,$id);
  return [$id,flag($current['assignable'])];
 });
 $associateUsers=!$sponsor&&$globalAdmin&&$assignable;
 flash($sponsor?'Sponsor aggiornato.':($associateUsers?'Sponsor creato. Ora puoi associare gli utenti.':'Sponsor creato.'));
 amvRedirect($associateUsers?'admin-sponsors':'admin-sponsor-edit',['e'=>$eventId,'s'=>$id]);
}

function sponsorLogoInput(): array {
 $logo=($_FILES['sponsor_logo']['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE?null:brandImageUpload('sponsor_logo');
 $remove=isset($_POST['remove_logo']);
 if($logo!==null&&$remove)throw new DomainException('Scegli se rimuovere o sostituire il logo.');
 return [$logo,$remove];
}

function outputSponsorLogo(int $eventId,int $sponsorId,bool $activeOnly=false): never {
 $row=one("SELECT encode(logo,'base64') AS logo FROM sponsors WHERE event_id=? AND id=?".
  ($activeOnly?' AND active':''),[$eventId,$sponsorId]);
 outputBrandImage($row&&$row['logo']?base64_decode($row['logo'],true):false);
}

function renderEventSponsors(int $eventId): string {
 $sponsors=rows('SELECT id,name,website,logo IS NOT NULL AS has_logo
  FROM sponsors WHERE event_id=? AND active ORDER BY lower(name),id',[$eventId]);
 $body='<section id=sponsor class="surface event-sponsors" aria-labelledby=event-sponsors-title><h2 id=event-sponsors-title>Sponsor</h2>';
 if(!$sponsors)return $body.'<p>Non ci sono ancora sponsor da mostrare.</p></section>';
 return $body.renderSponsorGrid($sponsors,$eventId,'event-sponsor-logo').'</section>';
}

function renderSponsorGrid(array $sponsors,int $eventId,string $logoRoute): string {
 $body='<ul class=event-sponsor-grid role=list>';
 foreach($sponsors as $sponsor){
  $name=h($sponsor['name']);
  $mark=flag($sponsor['has_logo'])?'<img src="'.h(url($logoRoute,['e'=>$eventId,'s'=>$sponsor['id']])).
   '" alt="'.$name.'" loading=lazy decoding=async>':$name;
  $body.='<li>'.($sponsor['website']===''?'<div class=event-sponsor-card>'.$mark.'</div>':
   '<a class=event-sponsor-card href="'.h($sponsor['website']).'" rel=noreferrer>'.$mark.'</a>').'</li>';
 }
 return $body.'</ul>';
}

function sponsorDownloadLog(int $eventId): void {
 $event=adminScopedEvent($eventId);
 $page=max(1,id('pagina'));
 $count=(int)one('SELECT count(*) AS total FROM sponsor_downloads WHERE event_id=?',[$eventId])['total'];
 $pages=max(1,(int)ceil($count/50));
 $page=min($page,$pages);
 $items=rows('SELECT d.*,s.name FROM sponsor_downloads d JOIN sponsors s ON s.id=d.sponsor_id AND s.event_id=d.event_id
  WHERE d.event_id=? ORDER BY d.downloaded_at DESC,d.id DESC LIMIT 50 OFFSET ?',[$eventId,($page-1)*50]);
 $html=heading('Registro download CSV',$event['title']).'<div class=toolbar>'.
  a('admin-sponsors','Torna agli sponsor',['e'=>$eventId]).'</div><section class=surface>';
 if(!$items)$html.='<p>Nessun download registrato.</p>';
 else{
  $html.='<ul class=list>';
  foreach($items as $item)$html.='<li><div><strong>'.h($item['name'].' · '.SPONSOR_EXPORTS[$item['kind']]).'</strong><small>'.
   h($item['actor'].' · '.formatEventTime($item['downloaded_at'])).'</small></div><span class=pill>'.
   h($item['rows_count']).' righe</span></li>';
  $html.='</ul>'.eventServicePager('admin-sponsor-log',$eventId,$page,$pages);
 }
 page('Registro download CSV',$html.'</section>');
}

function manageSponsorUsers(array $event,array $sponsor,bool $saving): void {
 $eid=(int)$event['id'];$sid=(int)$sponsor['id'];
 $params=['e'=>$eid,'s'=>$sid];
 $test=(int)flag($event['test_only']);
 $testAdmin=(int)flag(me()['test_only']);
 $assignable=flag(one('SELECT ('.ROLE_ASSIGNABLE_EVENT.') AS assignable FROM events e WHERE id=?',[$eid])['assignable']??false);
 if($saving){
  $action=field('action');
  if($action!=='remove-user'&&!$assignable)
   throw new DomainException('Non è possibile assegnare utenti a uno stand di un evento non attivo.');
  $selection=field('member',32);
  if(!preg_match('/\A(user|profile):([1-9][0-9]*)\z/',$selection,$match))
   throw new DomainException('Scegli un utente.');
  $id=(int)$match[2];
  if($action==='add-user'&&$match[1]==='profile'){
   $profile=one('SELECT id FROM portal_accounts WHERE id=? AND (NOT test_only OR CAST(? AS boolean))
    AND (NOT CAST(? AS boolean) OR test_only)',[$id,$test,$testAdmin]);
   if(!$profile)error(404,'Profilo non disponibile per questo sponsor.');
   amvRedirect('admin-user',['a'=>$profile['id'],'assegna'=>$sid]);
  }
  if($match[1]!=='user')error(400,'Utente non disponibile.');
  $version=atomic(function()use($action,$id,$eid,$sid,$testAdmin): ?int {
   query('SELECT pg_advisory_xact_lock(68170425)');
   $current=one('SELECT e.*,('.ROLE_ASSIGNABLE_EVENT.') AS assignable FROM sponsors s JOIN events e ON e.id=s.event_id
    WHERE s.id=? AND e.id=? AND NOT e.archived FOR UPDATE OF s,e',[$sid,$eid]);
   if(!$current||($testAdmin&&!flag($current['test_only'])))
    throw new DomainException('Sponsor non disponibile.');
   if($action==='remove-user')$changed=query('DELETE FROM sponsor_users m USING users u WHERE m.sponsor_id=? AND m.user_id=?
    AND u.id=m.user_id AND (NOT CAST(? AS boolean) OR u.test_only)',[$sid,$id,$testAdmin])->rowCount();
   else{
    if(!flag($current['assignable']))throw new DomainException('Non è possibile assegnare utenti a uno stand di un evento non attivo.');
    $operator=one('SELECT id,name,identity_email FROM users WHERE id=? AND active AND (NOT test_only OR CAST(? AS boolean))
     AND (NOT CAST(? AS boolean) OR test_only)',[$id,(int)flag($current['test_only']),$testAdmin]);
    if(!$operator)throw new DomainException('L’utente non ha un accesso operativo attivo per questo evento.');
    $changed=query('INSERT INTO sponsor_users(user_id,sponsor_id) VALUES(?,?) ON CONFLICT DO NOTHING',[$id,$sid])->rowCount();
    if($changed)registerEventRole($current,$operator,'sponsor');
   }
   if(!$changed)return null;
   $updated=one('UPDATE users SET version=version+1 WHERE id=? RETURNING version',[$id])??
    throw new DomainException('Utente non più disponibile.');
   audit($action==='remove-user'?'accesso sponsor rimosso':'accesso sponsor assegnato',$eid,$sid);
   return (int)$updated['version'];
  });
  if($id===(int)$_SESSION['uid']&&$version===(int)$_SESSION['version']+1)$_SESSION['version']=$version;
  flash($action==='remove-user'?'Associazione rimossa.':($version!==null?'Utente associato.':'L’utente era già associato.'));
  amvRedirect('admin-sponsors',$params);
 }
 $assigned=rows('SELECT u.id,u.name,u.email,u.active FROM sponsor_users m JOIN users u ON u.id=m.user_id
  WHERE m.sponsor_id=? AND (NOT CAST(? AS boolean) OR u.test_only) ORDER BY u.name,u.email,u.id',[$sid,$testAdmin]);
 $operators=$assignable?rows('SELECT id,name,email,test_only FROM users u WHERE active AND (NOT test_only OR CAST(? AS boolean))
  AND (NOT CAST(? AS boolean) OR test_only)
  AND NOT EXISTS(SELECT 1 FROM sponsor_users m WHERE m.sponsor_id=? AND m.user_id=u.id) ORDER BY lower(name),email,id',[$test,$testAdmin,$sid]):[];
 $profiles=$assignable?rows("SELECT id,trim(concat_ws(' ',first_name,last_name)) AS name,email,test_only FROM portal_accounts p
  WHERE (NOT test_only OR CAST(? AS boolean)) AND (NOT CAST(? AS boolean) OR test_only)
  AND NOT EXISTS(SELECT 1 FROM users u WHERE u.identity_email=p.identity_email AND u.test_only=p.test_only)
  ORDER BY name,email,id",[$test,$testAdmin]):[];
 $body=heading('Utenti associati',$sponsor['name']).'<div class=toolbar>'.
  a('admin-sponsors','Torna agli sponsor',['e'=>$eid]).a('admin-sponsor-edit','Modifica sponsor',$params).'</div>'.
  '<section class="surface setup"><h2>'.h($event['title']).'</h2>';
 if(!$assigned)$body.='<p class=muted>Nessun utente associato a questo sponsor.</p>';
 else{
  $body.='<ul class=list>';
  foreach($assigned as $user)$body.='<li><div><strong>'.h($user['name']).'</strong><small>'.h($user['email']).
   (flag($user['active'])?'':' · Accesso disattivo').'</small></div>'.post('admin-sponsors',$params).
   '<input type=hidden name=action value=remove-user><input type=hidden name=member value="user:'.h($user['id']).'">'.
   button('Rimuovi','secondary').'</form></li>';
  $body.='</ul>';
 }
 if(!$assignable)$body.='<p class=muted>Si possono assegnare nuovi utenti solo agli stand degli eventi attivi.</p>';
 elseif($operators||$profiles){
  $body.='<div class=sponsor-member-add>'.post('admin-sponsors',$params).'<input type=hidden name=action value=add-user>'.
   '<label>Utente<select name=member required><option value="">Scegli un utente</option>';
  foreach(['user'=>[$operators,'Accesso operativo attivo'],'profile'=>[$profiles,'Profili da abilitare']] as $type=>[$users,$label]){
   if(!$users)continue;
   $body.='<optgroup label="'.h($label).'">';
   foreach($users as $user)$body.='<option value="'.$type.':'.h($user['id']).'">'.h(
    ($user['name']===''?'':$user['name'].' · ').$user['email'].(flag($user['test_only'])?' · Test':'')).
    '</option>';
   $body.='</optgroup>';
  }
  $body.='</select></label>'.button('Associa utente').'</form></div>';
 }else $body.='<p class=muted>Nessun altro utente disponibile.</p>';
 $body.='<p class=sponsor-member-add>'.a('admin-users','Apri Utenti e ruoli').'</p>';
 if(!flag($event['sponsors_open'])&&!$test)
  $body.='<p class=muted>Lo stand non è accessibile dal menu Sponsor finché l’area operativa dell’evento è disabilitata. '.
   'Nelle '.a('admin-event','impostazioni Sponsor dell’evento',['e'=>$eid,'scheda'=>'sponsor']).
   ', seleziona <strong>Abilita Area Sponsor</strong> e salva.</p>';
 if(!flag($sponsor['active']))
  $body.='<p class=muted>Lo stand è disabilitato. Da '.a('admin-sponsor-edit','Modifica sponsor',$params).
   ', seleziona <strong>Stand abilitato</strong> e salva.</p>';
 page('Utenti associati',$body.'</section>');
}

function stand(string $r,bool $p): void {
 $sid=id('s');$s=sponsor($sid);$eid=(int)$s['event_id'];
 $params=['e'=>$eid,'s'=>$sid];
 $GLOBALS['stand_navigation']=$params;
 $archived=flag($s['archived']);
 if($archived&&$p)error(409,'L’evento è archiviato. Lo stand è in sola lettura.');
 if($r==='stand-logo'){if($p)error(405,'Operazione non disponibile.');outputSponsorLogo($eid,$sid);}
 if($r==='stand-capture'){
  if(!$p)error(405,'Operazione non disponibile.');
  standCapture($s,$params);return;
 }
 if($r==='stand-add'){
  if($archived)error(409,'L’evento è archiviato. Lo stand è in sola lettura.');
  if($p){standCapture($s,$params,manual:true);return;}
  $term=standSearchTerm();
  if(($_GET['partial']??null)==='1'){echo standAddResults($params,$term);return;}
 }
 if($r==='stand-contact'){
  standContact($s,$params,$p);return;
 }
 if($r==='stand-config'){
  standConfiguration($s,$params,$p);return;
 }
 if($r==='stand-appointment'){
  if($p)error(405,'Operazione non disponibile.');
  downloadStandAppointment($s,$params,id('person'));
 }
 $published=$s['export_until']&&strtotime($s['export_until'])>time()&&eventCompleted($s);
 $available=['contacts'=>true,'registrants'=>$published&&flag($s['registrants_export']),'present'=>$published&&flag($s['full_export'])];
 if($r==='stand-csv'){
  if($p)error(405,'Operazione non disponibile.');
  $kind=$_GET['tipo']??(id('full')===1?'present':'contacts');
  if(!is_string($kind)||!($available[$kind]??false))error(403,'CSV non disponibile per questo sponsor.');
  $select='SELECT p.first_name,p.last_name,'.STAND_COMPANY.' AS company,'.STAND_JOB.' AS job,p.email';
  $data=match($kind){
   'contacts'=>rows($select.",c.notes,c.tags,assignee.name AS assignee,c.follow_up,
    to_char(c.appointment_at AT TIME ZONE 'Europe/Rome','YYYY-MM-DD') AS appointment_date,
    to_char(c.appointment_at AT TIME ZONE 'Europe/Rome','HH24:MI') AS appointment_time,c.appointment_mode".STAND_CONTACTS.
    ' ORDER BY p.last_name,p.first_name,p.id',[$sid,$eid]),
   'registrants'=>rows($select.' FROM people p'.STAND_PROFILE.' WHERE p.event_id=? AND p.registered
    AND (p.checked_in IS NOT NULL OR p.sharing_registrants) AND '.SPONSOR_CONSENT.' ORDER BY p.last_name,p.first_name,p.id',[$eid]),
   'present'=>rows($select.' FROM people p'.STAND_PROFILE.' WHERE p.event_id=? AND '.SPONSOR_SHAREABLE.' ORDER BY p.last_name,p.first_name,p.id',[$eid]),
  };
  $user=me();
  atomic(function()use($eid,$sid,$user,$kind,$data){
   query('INSERT INTO sponsor_downloads(event_id,sponsor_id,user_id,actor,kind,rows_count) VALUES(?,?,?,?,?,?)',
    [$eid,$sid,$user['id'],$user['email'],$kind,count($data)]);
   audit(match($kind){'contacts'=>'export rubrica sponsor','registrants'=>'export iscritti sponsor','present'=>'export completo sponsor'},$eid,$sid);
  });
  $columns=['Nome','Cognome','Azienda','Ruolo','Email'];
  if($kind==='contacts'){
   array_push($columns,'Note','Tag','Assegnatario','Stato','Data appuntamento','Orario appuntamento (ora italiana)','Modalità appuntamento');
   foreach($data as &$row){
    $row['follow_up']=SPONSOR_FOLLOW_UP[$row['follow_up']];
    if($row['appointment_mode']!==null)$row['appointment_mode']=STAND_APPOINTMENT_MODES[$row['appointment_mode']];
   }
   unset($row);
  }
  csv(match($kind){'contacts'=>'contatti-sponsor.csv','registrants'=>'iscritti-sponsor.csv','present'=>'presenze-sponsor.csv'},$columns,$data);
 }
 if(!in_array($r,['stand','stand-add'],true)||$p)error(405,'Operazione non disponibile.');
 $downloads='';
 foreach($available as $kind=>$allowed){
  if($allowed)$downloads.='<p>'.a('stand-csv','Scarica '.SPONSOR_EXPORTS[$kind],['e'=>$eid,'s'=>$sid,'tipo'=>$kind],
   $kind==='contacts'?'button':'button secondary').'</p>';
 }
 $title='<div class=page-head><p>'.h($s['title']).'</p><h1 class="surface setup stand-logo-card">'.
  standBrand($s,$params).'</h1></div>';
 $tab=$r==='stand-add'?'aggiungi':standTab();
 if($archived&&$tab==='scansiona')$tab='rubrica';
 $mobileScan=$r==='stand'&&!$archived&&!isset($_GET['scheda'])&&!isset($_GET['q'])&&!isset($_GET['pagina']);
 $content=match($tab){
  'aggiungi'=>'<section class=surface><h2>Aggiungi contatto</h2>'.
   '<p class=muted>Cerca un partecipante presente che ha autorizzato la condivisione dei dati con gli sponsor.</p>'.
   standLiveSearch('stand-add',$params,'stand-contact',$term).standAddResults($params,$term).'</section>',
  'rubrica'=>standAddressBook($params,$downloads),
  'riepilogo'=>standSummary($params),
  default=>standScanner($params,'Apri fotocamera'),
 };
 page('Area sponsor',$title.
  ($archived?'<p class=muted>Evento archiviato · Sola lettura</p>':'').standTabs($params,$tab,$archived,$mobileScan).$content);
}

function standWebsite(string $value): string {
 if($value!==''&&(!filter_var($value,FILTER_VALIDATE_URL)||!in_array(strtolower(parse_url($value,PHP_URL_SCHEME)??''),['http','https'],true)
  ||parse_url($value,PHP_URL_USER)!==null))
  throw new DomainException('Inserisci un indirizzo completo del sito web (https:// o http://).');
 return $value;
}

function standBrand(array $stand,array $params): string {
 $name=h($stand['name']);
 $mark=flag($stand['has_logo'])?'<img class=sponsor-logo src="'.h(url('stand-logo',$params)).'" alt="'.$name.'">':$name;
 return $stand['website']===''?$mark:'<a href="'.h($stand['website']).'" rel=noreferrer>'.$mark.'</a>';
}

function standCandidateQuery(): string {
 return "SELECT p.id,p.first_name,p.last_name,lower(btrim(p.email)) AS email,p.portal_account_id,
  l.user_id AS verified_user_id,u.id AS user_id,
  EXISTS(SELECT 1 FROM portal_external_identities i WHERE i.portal_account_id=p.portal_account_id) AS social
  FROM people p
  LEFT JOIN staff_portal_links l ON l.portal_account_id=p.portal_account_id
  LEFT JOIN users u ON NOT u.test_only AND (u.id=l.user_id OR
   (l.user_id IS NULL AND u.identity_email=lower(btrim(p.email))))
  WHERE p.event_id=? AND p.eligible AND (p.registration_kind='sponsor' OR p.assigned_sponsor)
  AND ((u.id IS NOT NULL AND u.active) OR (u.id IS NULL AND EXISTS(
   SELECT 1 FROM portal_accounts a WHERE a.identity_email=lower(btrim(p.email)) AND NOT a.test_only AND NOT a.email_unverified
  )))
  AND NOT EXISTS(SELECT 1 FROM users other WHERE other.identity_email=u.identity_email AND NOT other.test_only AND other.id<>u.id)
  AND NOT EXISTS(SELECT 1 FROM sponsor_users m WHERE m.sponsor_id=? AND m.user_id=u.id)";
}

function addStandMember(array $params,int $person,int $actor): void {
 atomic(function()use($params,$person,$actor){
  query('SELECT pg_advisory_xact_lock(68170425)');
  $email=one('SELECT lower(btrim(email)) AS email FROM people WHERE event_id=? AND id=?',[$params['e'],$person])['email']??null;
  if($email===null)throw new DomainException('Utente sponsor non disponibile per questo evento.');
  query('SELECT pg_advisory_xact_lock(hashtextextended(?, 68170432))',[$email]);
  if(!one('SELECT 1 FROM sponsors s JOIN events e ON e.id=s.event_id
   JOIN sponsor_users m ON m.sponsor_id=s.id AND m.user_id=?
   JOIN users u ON u.id=m.user_id AND u.active AND NOT u.test_only
   WHERE e.id=? AND s.id=? AND s.active AND e.sponsors_open AND '.ROLE_ASSIGNABLE_EVENT.' FOR UPDATE OF s,e',
   [$actor,$params['e'],$params['s']]))
   throw new DomainException('Non puoi aggiungere utenti a questo stand.');
  $candidate=one(standCandidateQuery().' AND p.id=? AND lower(btrim(p.email))=? FOR SHARE OF p',
   [$params['e'],$params['s'],$person,$email]);
  if(!$candidate)throw new DomainException('Utente sponsor non disponibile o già associato.');
  $social=flag($candidate['social']);
  if(!$candidate['portal_account_id']&&one('SELECT 1 FROM portal_accounts a JOIN portal_external_identities i ON i.portal_account_id=a.id
   WHERE a.identity_email=? AND NOT a.test_only LIMIT 1',[$email]))
   throw new DomainException('Iscrizione non collegata al profilo social. Richiedi una verifica assistita.');
  $uid=$candidate['user_id'];
  if($social&&$uid!==null&&(int)($candidate['verified_user_id']??0)!==(int)$uid)
   throw new DomainException('Operatore e profilo social non sono collegati. Richiedi una verifica assistita.');
  if($uid===null){
   $uid=one('INSERT INTO users(name,email) VALUES(?,?) RETURNING id',
    [trim($candidate['first_name'].' '.$candidate['last_name']),$candidate['email']])['id'];
   if($social)staffOidcBind((int)$candidate['portal_account_id'],(int)$uid);
   else query('UPDATE portal_accounts SET password_version=password_version+1 WHERE identity_email=? AND NOT test_only',[$email]);
  }
  query('INSERT INTO sponsor_users(user_id,sponsor_id) VALUES(?,?)',[$uid,$params['s']]);
  audit('accesso sponsor assegnato',$params['e'],$params['s']);
 });
}

function lockEditableStand(array $params,int $actor): void {
 query('SELECT pg_advisory_xact_lock(68170425)');
 $current=one('SELECT 1 FROM sponsors s JOIN events e ON e.id=s.event_id
  JOIN sponsor_users m ON m.sponsor_id=s.id AND m.user_id=?
  JOIN users u ON u.id=m.user_id AND u.active AND NOT u.test_only
  WHERE e.id=? AND s.id=? AND s.active AND e.sponsors_open AND NOT e.archived AND NOT e.test_only
  FOR UPDATE OF s,e FOR SHARE OF u FOR KEY SHARE OF m',[$actor,$params['e'],$params['s']]);
 if(!$current)throw new DomainException('Configurazione dello stand non disponibile.');
}

function removeStandMember(array $params,int $member,int $actor): void {
 if($member===$actor)throw new DomainException('Non puoi rimuovere te stesso dallo stand.');
 atomic(function()use($params,$member,$actor){
  lockEditableStand($params,$actor);
  $changed=query('DELETE FROM sponsor_users m USING users u WHERE m.sponsor_id=? AND m.user_id=?
   AND u.id=m.user_id AND NOT u.test_only',[$params['s'],$member])->rowCount();
  if(!$changed)throw new DomainException('L’utente non è associato a questo stand.');
  audit('accesso sponsor rimosso',$params['e'],$params['s']);
 });
}

function standMemberResults(array $params,string $term): string {
 $html='<div id=stand-member-results>';
 if($term==='')return $html.'</div>';
 $matches=rows(standCandidateQuery().' AND '.STAND_NAME_MATCH.
  ' ORDER BY lower(p.last_name),lower(p.first_name),p.id LIMIT 26',[$params['e'],$params['s'],$term]);
 if(!$matches)return $html.'<p class=muted data-search-message>Nessun utente sponsor disponibile corrisponde alla ricerca.</p></div>';
 if(count($matches)>25)$html.='<p class=muted data-search-message>Troppi risultati. Specifica meglio il nome o il cognome.</p>';
 $html.=post('stand-config',$params).'<input type=hidden name=action value=add-user>'.
  '<fieldset><legend>Seleziona un utente sponsor</legend><ul class=list>';
 foreach(array_slice($matches,0,25) as $candidate)
  $html.='<li><label class=toggle><input type=radio name=member required value="'.h($candidate['id']).'"><span><strong>'.
   h($candidate['first_name'].' '.$candidate['last_name']).'</strong><small>'.h($candidate['email']).'</small></span></label></li>';
 return $html.'</ul></fieldset><div class=sponsor-member-add>'.button('Conferma aggiunta allo stand').'</div></form></div>';
}

function standSearchTerm(): string {
 $term=$_GET['q']??'';
 if(!is_string($term)||!preg_match('//u',$term)||str_contains($term,"\0")||mb_strlen($term)>120)
  throw new DomainException('Inserisci un termine di ricerca di massimo 120 caratteri.');
 return trim($term);
}

function standLiveSearch(string $route,array $params,string $prefix,string $term): string {
 return '<form id='.$prefix.'-search data-inline-search method=get action="'.h(url($route,$params)).'">'.
  in('Cerca per nome o cognome','q',$term,'search',true,'maxlength=120 autocomplete=off aria-controls='.$prefix.'-results').
  button('Cerca','secondary').'</form><p id='.$prefix.'-search-status class=sr-only role=status></p>';
}

function standAddResults(array $params,string $term): string {
 $html='<div id=stand-contact-results>';
 if($term==='')return $html.'</div>';
 $matches=rows('SELECT p.id,p.first_name,p.last_name,'.STAND_COMPANY.' AS company,'.STAND_JOB.' AS job
  FROM people p'.STAND_PROFILE.' WHERE p.event_id=? AND '.SPONSOR_SHAREABLE.' AND '.STAND_NAME_MATCH.
  ' ORDER BY lower(p.last_name),lower(p.first_name),p.id LIMIT 26',[$params['e'],$term]);
 if(!$matches)return $html.'<p class=muted data-search-message>Nessun partecipante disponibile corrisponde alla ricerca.</p></div>';
 if(count($matches)>25)$html.='<p class=muted data-search-message>Troppi risultati. Specifica meglio il nome o il cognome.</p>';
 $html.=post('stand-add',$params).'<fieldset><legend>Seleziona un partecipante</legend><ul class=list>';
 foreach(array_slice($matches,0,25) as $person){
  $details=implode(' · ',array_filter([$person['company'],$person['job']],fn(string $value)=>$value!==''));
  $html.='<li><label class=toggle><input type=radio name=member required value="'.h($person['id']).'"><span><strong>'.
   h($person['first_name'].' '.$person['last_name']).'</strong>'.($details===''?'':'<small>'.h($details).'</small>').'</span></label></li>';
 }
 return $html.'</ul></fieldset>'.button('Continua').'</form></div>';
}

function standConfiguration(array $stand,array $params,bool $saving): void {
 $actor=(int)me()['id'];
 if($saving){
  $action=field('action');
  if($action==='add-user'){
   $person=filter_var(field('member',19),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   if($person===false)throw new DomainException('Scegli un utente sponsor.');
   addStandMember($params,$person,$actor);
   flash('Utente associato.');
  }elseif($action==='remove-user'){
   $member=filter_var(field('member',19),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   if($member===false)throw new DomainException('Scegli un utente da rimuovere.');
   removeStandMember($params,$member,$actor);
   flash('Utente rimosso dallo stand.');
  }elseif($action==='profile'){
   $website=standWebsite(field('website',2048));
   [$logo,$remove]=sponsorLogoInput();
   atomic(function()use($params,$actor,$website,$logo,$remove){
    lockEditableStand($params,$actor);
    query("UPDATE sponsors SET website=?,logo=CASE WHEN ?=1 THEN NULL ELSE coalesce(decode(?,'base64'),logo) END WHERE id=?",
     [$website,(int)$remove,$logo===null?null:base64_encode($logo),$params['s']]);
    audit('profilo sponsor aggiornato',$params['e'],$params['s']);
   });
   flash('Configurazione aggiornata.');
  }else error(405,'Operazione non disponibile.');
  amvRedirect('stand-config',$params);
 }
 $archived=flag($stand['archived']);
 $assignable=!$archived&&one('SELECT 1 FROM events e WHERE e.id=? AND '.ROLE_ASSIGNABLE_EVENT,[$params['e']]);
 $partial=($_GET['partial']??null)==='1';
 if($partial&&!$assignable)error(403,'Puoi aggiungere utenti solo agli stand degli eventi attivi.');
 $term='';
 if($assignable){
  $term=standSearchTerm();
  if($partial){echo standMemberResults($params,$term);return;}
 }
 $html=heading('Configurazione',$stand['name']).'<section class="surface setup"><h2>Profilo aziendale</h2>'.
  (flag($stand['has_logo'])||$stand['website']!==''?'<h3>'.standBrand($stand,$params).'</h3>':'');
 if($archived)$html.='<p class=muted>Evento archiviato · Sola lettura</p>';
 else{
  $html.='<form method=post enctype="multipart/form-data" action="'.h(url('stand-config',$params)).'">'.
   csrf().'<input type=hidden name=action value=profile>'.
   '<label>Logo dell’azienda (facoltativo)<input type=file name=sponsor_logo accept="'.BRAND_IMAGE_ACCEPT.'"></label>'.
   '<p class=muted>JPG, PNG, WebP o SVG statico fino a 2 MB.</p>'.
   (flag($stand['has_logo'])?check('Rimuovi il logo attuale','remove_logo'):'').
   in('Sito web dell’azienda (facoltativo)','website',$stand['website'],'url',false,'maxlength=2048 placeholder="https://"').
   button('Salva profilo aziendale').'</form>';
 }
 $html.='</section><section class="surface setup"><h2>Utenti dello stand</h2><ul class=list>';
 foreach(standTeam($params['s'],true) as $operator){
  $name=h($operator['name']);
  $html.='<li><div><strong>'.$name.'</strong><small>'.h($operator['email']).
   (flag($operator['active'])?'':' · Accesso disattivo').'</small></div>';
  if(!$archived&&(int)$operator['id']!==$actor)
   $html.='<details><summary>Rimuovi<span class=sr-only> '.$name.'</span></summary>'.post('stand-config',$params).
    '<input type=hidden name=action value=remove-user><input type=hidden name=member value="'.h($operator['id']).'">'.
    '<p>Rimuovere '.$name.' da questo stand?</p>'.button('Conferma rimozione','secondary').'</form></details>';
  $html.='</li>';
 }
 $html.='</ul>';
 if($assignable){
  $html.='<p class=muted>Puoi aggiungere solo utenti con categoria Sponsor per questo evento.</p>'.
   standLiveSearch('stand-config',$params,'stand-member',$term).standMemberResults($params,$term);
 }elseif(!$archived)$html.='<p class=muted>Puoi aggiungere utenti solo agli stand degli eventi attivi.</p>';
 page('Configurazione',$html.'</section>');
}

function standTab(): string {
 $tab=$_GET['scheda']??'rubrica';
 return in_array($tab,['rubrica','riepilogo'],true)?$tab:'scansiona';
}

function standTabs(array $params,string $active,bool $archived=false,bool $mobileScan=false): string {
 $html='<nav class="section-tabs stand-tabs" aria-label="Sezioni dello stand"'.
  ($mobileScan?' data-mobile-scan="'.h(url('stand',$params+['scheda'=>'scansiona'])).'"':'').'>';
 $tabs=($archived?[]:['scansiona'=>'Scansiona','aggiungi'=>'+'])+['rubrica'=>'Rubrica','riepilogo'=>'Riepilogo'];
 foreach($tabs as $tab=>$label){
  $add=$tab==='aggiungi';
  $html.='<a href="'.h($add?url('stand-add',$params):url('stand',$params+['scheda'=>$tab])).'"'.
   ($add?' aria-label="Aggiungi contatto" title="Aggiungi contatto"':'').
   ($tab===$active?' aria-current=page':'').'>'.h($label).'</a>';
 }
 return $html.'</nav>';
}

function standScanner(array $params,string $label): string {
 return '<section class="surface setup" aria-labelledby=stand-scan-title><h2 id=stand-scan-title>Scansiona badge</h2>'.
  '<button type=button id=camera-start>'.h($label).'</button><video id=camera-video hidden playsinline muted></video><p id=camera-status role=status></p>'.
  post('stand-capture',$params).in('Codice badge','code','','text',true,
   'id=badge-code maxlength=32 autocomplete=off autocapitalize=none spellcheck=false data-submit-scan data-no-autofocus').
  button('Verifica contatto').'</form>'.
  '<script defer src="'.h(asset('jsqr.js')).'"></script><script defer src="'.h(asset('scanner.js').'?v=3').'"></script></section>';
}

function standAppointment(string $date,string $time,string $mode): array {
 if($date===''&&$time===''&&$mode==='')return [null,null];
 $local=$date.' '.$time;
 $start=preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}\z/',$local)?
  DateTimeImmutable::createFromFormat('!Y-m-d H:i',$local,new DateTimeZone('Europe/Rome')):false;
 if(!$start||$start->format('Y-m-d H:i')!==$local||str_starts_with($local,'0000-')||!isset(STAND_APPOINTMENT_MODES[$mode]))
  throw new DomainException('Per l’appuntamento indica una data, un orario e una modalità validi.');
 return [$start->format(DATE_ATOM),$mode];
}

function standAppointmentInput(): array {
 return [field('appointment_date',10),field('appointment_time',5),field('appointment_mode',12)];
}

function standAppointmentError(string $message): string {
 http_response_code(400);
 return '<div class=operation-error><div class="surface alert" role=alert>'.h($message).
  '</div><a href="#stand-appointment">Torna al modulo</a></div>';
}

function standAppointmentFields(?string $at=null,?string $mode=null,array $detail=[],?array $draft=null): string {
 $local=$at===null?null:(new DateTimeImmutable($at))->setTimezone(new DateTimeZone('Europe/Rome'));
 [$date,$time,$mode]=$draft??[$local?->format('Y-m-d')??'',$local?->format('H:i')??'',$mode];
 $options='<option value="">Scegli una modalità</option>';
 foreach(STAND_APPOINTMENT_MODES as $value=>$label)
  $options.='<option value='.$value.($value===$mode?' selected':'').'>'.$label.'</option>';
 return '<fieldset'.($draft===null?'':' id=stand-appointment tabindex=-1').'><legend>Appuntamento (facoltativo)</legend><div class=split>'.
  in('Data','appointment_date',$date,'date',false).
  in('Orario (ora italiana)','appointment_time',$time,'time',false).
  '</div><label>Modalità<select name=appointment_mode>'.$options.'</select></label>'.
  ($local===null?'':check('Rimuovi appuntamento al salvataggio','remove_appointment').
   '<p>'.standAppointmentDownload($detail).'</p>').'</fieldset>';
}

function standAppointmentDownload(array $detail): string {
 return a('stand-appointment','Scarica appuntamento (.ics)',$detail,'button secondary');
}

function standAppointmentSummary(array $contact,array $detail): string {
 if($contact['appointment_at']===null)return '';
 return '<h3>Appuntamento</h3><p>'.h(formatEventTime($contact['appointment_at']).' · '.
  STAND_APPOINTMENT_MODES[$contact['appointment_mode']]).'</p><p>'.standAppointmentDownload($detail).'</p>';
}

function downloadStandAppointment(array $stand,array $params,int $person): never {
 $contact=one('SELECT p.first_name,p.last_name,c.captured,c.appointment_at,c.appointment_mode'.
  STAND_CONTACTS.' AND p.id=? AND c.appointment_at IS NOT NULL',[$params['s'],$params['e'],$person]);
 if(!$contact)error(404,'Appuntamento non disponibile per questo stand.');
 $uid=hash('sha256',$params['e'].'|'.$params['s'].'|'.$person.'|'.($_SERVER['SERVER_NAME']??'amv'));
 outputCalendar(['BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//Eventizer//Portale Eventi//IT','BEGIN:VEVENT',
  'UID:'.$uid.'@amv','DTSTAMP:'.calendarUtc($contact['captured']),'DTSTART:'.calendarUtc($contact['appointment_at']),
  'SUMMARY:'.calendarText($stand['name'].' - '.$contact['first_name'].' '.$contact['last_name']),
  'DESCRIPTION:'.calendarText($stand['title']),
  'LOCATION:'.calendarText(STAND_APPOINTMENT_MODES[$contact['appointment_mode']]),'END:VEVENT','END:VCALENDAR'],
  'appuntamento-eventizer.ics');
}

function saveStandCapture(array $params,int $person,?string $code,int $operator,string $company,string $job,
 ?string $appointmentAt=null,?string $appointmentMode=null,string $notes=''): bool {
 return atomic(function()use($params,$person,$code,$operator,$company,$job,$appointmentAt,$appointmentMode,$notes){
  $written=query('INSERT INTO contacts(event_id,sponsor_id,person_id,captured_by,appointment_at,appointment_mode,notes)
   SELECT p.event_id,?,p.id,?,CAST(? AS timestamptz),?,? FROM people p WHERE p.id=? AND p.event_id=?'.
   ($code===null?'':' AND p.badge=?').' AND '.SPONSOR_SHAREABLE.'
   FOR SHARE OF p ON CONFLICT (sponsor_id,person_id) DO NOTHING',
   [$params['s'],$operator,$appointmentAt,$appointmentMode,$notes,$person,$params['e'],...($code===null?[]:[$code])])->rowCount();
  if(!$written)return false;
  if($company!==''||$job!=='')completeStandProfile($params,$person,$company,$job);
  return true;
 });
}

function completeStandProfile(array $params,int $person,string $company,string $job): bool {
 return query("UPDATE portal_accounts a
  SET company=CASE WHEN btrim(a.company)='' AND v.company<>'' THEN v.company ELSE a.company END,
      job=CASE WHEN btrim(a.job)='' AND v.job<>'' THEN v.job ELSE a.job END
  FROM contacts c JOIN people p ON p.event_id=c.event_id AND p.id=c.person_id
  CROSS JOIN (VALUES (CAST(? AS text),CAST(? AS text))) AS v(company,job)
  WHERE c.sponsor_id=? AND c.event_id=? AND p.id=?
   AND a.id=p.portal_account_id AND NOT a.test_only AND NOT a.email_unverified AND ".SPONSOR_SHAREABLE."
   AND ((btrim(a.company)='' AND v.company<>'') OR (btrim(a.job)='' AND v.job<>''))",
  [$company,$job,$params['s'],$params['e'],$person])->rowCount()>0;
}

function standProfileFields(array $person,string $company='',string $job=''): string {
 if($person['account_id']===null)return '';
 $fields='';
 if($person['profile_company']===null)$fields.=in('Azienda (facoltativo)','company',$company,'text',false,'maxlength=160');
 if($person['profile_job']===null)$fields.=in('Ruolo (facoltativo)','job',$job,'text',false,'maxlength=160');
 return $fields===''?'':'<p class=muted>Con il suo accordo, puoi aggiungere questi dati al profilo del partecipante.</p>'.$fields;
}

function standCapture(array $stand,array $params,bool $manual=false): void {
 $code=null;
 if($manual){
  $match=filter_var(field('member',19),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if($match===false)throw new DomainException('Seleziona un partecipante.');
 }else{
  $match=$code=badgeCode(field('code',100));
  if($code===null)throw new DomainException('Codice QR Eventizer non valido.');
 }
 $person=one("SELECT p.id,p.first_name,p.last_name,c.person_id AS existing,a.id AS account_id,
  nullif(btrim(a.company),'') AS profile_company,nullif(btrim(a.job),'') AS profile_job,".
  STAND_COMPANY.' AS company,'.STAND_JOB.' AS job
  FROM people p LEFT JOIN contacts c ON c.sponsor_id=? AND c.event_id=p.event_id AND c.person_id=p.id'.
  STAND_PROFILE.' WHERE p.event_id=? AND '.($manual?'p.id=?':'p.badge=?').' AND '.SPONSOR_SHAREABLE,[$params['s'],$params['e'],$match]);
 if(!$person)error(404,'Contatto non disponibile per questo stand.');
 $detail=$params+['person'=>$person['id']];
 if($person['existing']){
  flash('Contatto già acquisito da questo stand.');
  amvRedirect('stand-contact',$detail);
 }
 $alert=$company=$job=$notes='';
 $draft=null;
 if(isset($_POST['confirm'])){
  $draft=standAppointmentInput();
  try{[$appointmentAt,$appointmentMode]=standAppointment(...$draft);}
  catch(DomainException $ex){$alert=standAppointmentError($ex->getMessage());}
  $company=field('company',160);
  $job=field('job',160);
  if($manual)$notes=field('notes',8000);
  if(!standNotesValid($notes)||!mb_check_encoding([$company,$job],'UTF-8')||str_contains($company.$job,"\0"))
   throw new DomainException('Controlla azienda, ruolo e nota.');
  if($alert===''){
   $written=saveStandCapture($params,(int)$person['id'],$code,(int)me()['id'],$company,$job,$appointmentAt,$appointmentMode,$notes);
   if(!$written&&!one('SELECT 1'.STAND_CONTACTS.' AND p.id=?',[$params['s'],$params['e'],$person['id']]))
    error(404,'Contatto non più disponibile per questo stand.');
   flash($written?'Contatto registrato.':'Contatto già acquisito da questo stand.');
   amvRedirect('stand-contact',$detail);
  }
 }
 $known=implode(' · ',array_filter([$person['company'],$person['job']],fn(string $value)=>$value!==''));
 page('Conferma contatto',$alert.heading('Conferma contatto',$stand['name']).($manual?standTabs($params,'aggiungi'):'').
  '<section class=surface><p>'.h($person['first_name'].' '.$person['last_name']).'</p>'.($known===''?'':'<p>'.h($known).'</p>').
  post($manual?'stand-add':'stand-capture',$params).
  '<input type=hidden name='.($manual?'member':'code').' value="'.h($match).'"><input type=hidden name=confirm value=1>'.
  standProfileFields($person,$company,$job).($manual?standNotesField($notes):'').standAppointmentFields(draft:$draft).
  button('Registra contatto').'</form><p>'.
  ($manual?a('stand-add','Torna alla ricerca',$params):a('stand','Torna alla rubrica',$params+['scheda'=>'rubrica'])).'</p></section>');
}

function standNotesValid(string $notes): bool {
 return preg_match('//u',$notes)===1&&!str_contains($notes,"\0")&&mb_strlen($notes)<=2000;
}

function standNotesField(string $notes): string {
 return '<label>Nota privata dello stand<textarea name=notes maxlength=2000>'.h($notes).'</textarea></label>';
}

function standTeam(int $sid,bool $includeInactive=false): array {
 return rows('SELECT u.id,u.name,u.email,u.active FROM sponsor_users m JOIN users u ON u.id=m.user_id
  WHERE m.sponsor_id=? AND NOT u.test_only'.($includeInactive?'':' AND u.active').
  ' ORDER BY lower(u.name),u.email,u.id',[$sid]);
}

function standContact(array $stand,array $params,bool $saving): void {
 $person=id('person');
 $keys=[$params['s'],$params['e'],$person];
 $contact=one("SELECT p.first_name,p.last_name,".STAND_COMPANY.' AS company,'.STAND_JOB." AS job,p.email,
  a.id AS account_id,nullif(btrim(a.company),'') AS profile_company,nullif(btrim(a.job),'') AS profile_job,
  c.notes,c.revision,c.tags,c.follow_up,c.appointment_at,c.appointment_mode,assignee.id AS assignee_id".
  STAND_CONTACTS.' AND p.id=?',$keys)??error(404,'Contatto non disponibile per questo stand.');
 $detail=$params+['person'=>$person];
 if($saving){
  $action=field('action');
  if($action==='complete-profile'){
   $company=field('company',160);
   $job=field('job',160);
   if(($company===''&&$job==='')||!mb_check_encoding([$company,$job],'UTF-8')||str_contains($company.$job,"\0"))
    throw new DomainException('Inserisci un’azienda o un ruolo valido.');
   if(!completeStandProfile($params,$person,$company,$job))
    throw new DomainException('Nessun dato da completare o contatto non più disponibile.');
   flash('Profilo del partecipante aggiornato.');
   amvRedirect('stand-contact',$detail);
  }
  if($action!=='')error(405,'Operazione non disponibile.');
  $notes=field('notes',8000);
  $tagInput=field('tags',1360);
  $tags=standTags($tagInput);
  $status=field('follow_up',20);
  $revision=filter_var(field('revision',10),FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>2147483647]]);
  $assigned=field('assignee',19);
  $assignee=$assigned===''?null:filter_var($assigned,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!isset(SPONSOR_FOLLOW_UP[$status])||$revision===false||$assignee===false||
   !standNotesValid($notes))
   throw new DomainException('Controlla i dati di follow-up.');
  $appointmentAt=$contact['appointment_at'];
  $appointmentMode=$contact['appointment_mode'];
  if(field('remove_appointment',1)==='1'){
   $appointmentAt=$appointmentMode=null;
  }elseif(isset($_POST['appointment_date'])||isset($_POST['appointment_time'])||isset($_POST['appointment_mode'])){
   $draft=standAppointmentInput();
   try{
    [$appointmentAt,$appointmentMode]=standAppointment(...$draft);
    if($appointmentAt===null&&$contact['appointment_at']!==null)
     throw new DomainException('Per eliminare l’appuntamento, seleziona «Rimuovi appuntamento al salvataggio».');
   }catch(DomainException $ex){
    $contact=['notes'=>$notes,'tags'=>$tagInput,'follow_up'=>$status,'assignee_id'=>$assignee,'revision'=>$revision]+$contact;
    standContactForm($stand,$params,$detail,$contact,standAppointmentError($ex->getMessage()),$draft);
    return;
   }
  }
  $saved=atomic(function()use($params,$person,$keys,$notes,$tags,$status,$assignee,$revision,$appointmentAt,$appointmentMode){
   if($assignee!==null&&!one('SELECT 1 FROM sponsor_users m JOIN users u ON u.id=m.user_id
    WHERE m.sponsor_id=? AND u.id=? AND u.active AND NOT u.test_only FOR KEY SHARE OF m FOR SHARE OF u',
    [$params['s'],$assignee]))
    throw new DomainException('Scegli un operatore attivo di questo stand.');
   $saved=query('UPDATE contacts c SET notes=?,tags=?,follow_up=?,appointment_at=?,appointment_mode=?,revision=c.revision+1 FROM people p
    WHERE c.sponsor_id=? AND c.event_id=? AND c.person_id=? AND c.revision=?
    AND p.id=c.person_id AND p.event_id=c.event_id AND '.SPONSOR_SHAREABLE,
    [$notes,$tags,$status,$appointmentAt,$appointmentMode,...$keys,$revision])->rowCount();
   if(!$saved)return false;
   if($assignee===null)query('DELETE FROM contact_assignments WHERE sponsor_id=? AND person_id=?',[$params['s'],$person]);
   else query('INSERT INTO contact_assignments(sponsor_id,person_id,user_id) VALUES(?,?,?)
    ON CONFLICT (sponsor_id,person_id) DO UPDATE SET user_id=excluded.user_id',[$params['s'],$person,$assignee]);
   return true;
  });
  if(!$saved){
   http_response_code(409);
   $appointment=$appointmentAt===null?'Nessuno':formatEventTime($appointmentAt).' · '.STAND_APPOINTMENT_MODES[$appointmentMode];
   page('Scheda da verificare',heading('Scheda da verificare',$stand['name']).'<section class=surface>'.
    '<p>Un collega ha aggiornato la scheda o il contatto non è più disponibile. Le modifiche non sono state salvate. Copia la bozza prima di ricaricare.</p><pre>'.
    h('Stato: '.SPONSOR_FOLLOW_UP[$status]."\nTag: ".$tags."\nNota: ".$notes."\nAppuntamento: ".$appointment).'</pre>'.
    a('stand-contact','Ricarica scheda',$detail,'button secondary').' '.a('stand','Torna alla rubrica',$params+['scheda'=>'rubrica']).'</section>');
   return;
  }
  flash('Scheda contatto aggiornata.');
  amvRedirect('stand-contact',$detail);
 }
 $name=$contact['first_name'].' '.$contact['last_name'];
 if(flag($stand['archived'])){
  $assignee=$contact['assignee_id']?one('SELECT name FROM users WHERE id=?',[$contact['assignee_id']])['name']??'':'';
  page('Scheda contatto',heading($name,$stand['name']).standTabs($params,'rubrica',true).
   '<section class=surface><h2>Scheda contatto</h2><p>'.h(implode(' · ',array_filter([$contact['company'],$contact['job'],$contact['email']]))).
   '</p><dl><dt>Stato</dt><dd>'.h(SPONSOR_FOLLOW_UP[$contact['follow_up']]).'</dd>'.
   '<dt>Assegnatario</dt><dd>'.h($assignee?:'Non assegnato').'</dd><dt>Tag</dt><dd>'.h($contact['tags']).
   '</dd><dt>Nota privata dello stand</dt><dd>'.nl2br(h($contact['notes']),false).'</dd></dl>'.
   standAppointmentSummary($contact,$detail).'</section>');
  return;
 }
 standContactForm($stand,$params,$detail,$contact);
}

function standContactForm(array $stand,array $params,array $detail,array $contact,string $alert='',?array $draft=null): void {
 $fields=standProfileFields($contact);
 $html=$alert.heading($contact['first_name'].' '.$contact['last_name'],$stand['name']).standTabs($params,'rubrica').'<div class=stand-workspace>'.
  '<section class=surface><h2>Scheda contatto</h2><p>'.
  h(implode(' · ',array_filter([$contact['company'],$contact['job'],$contact['email']]))).'</p>'.
  ($fields===''?'':'<details><summary>Completa azienda e ruolo</summary>'.post('stand-contact',$detail).
   '<input type=hidden name=action value=complete-profile>'.$fields.button('Salva dati del profilo').'</form></details>').
  post('stand-contact',$detail).'<input type=hidden name=revision value="'.h($contact['revision']).'">'.
  '<div class=split><label>Stato<select name=follow_up>';
 foreach(SPONSOR_FOLLOW_UP as $value=>$label)
  $html.='<option value="'.$value.'"'.($contact['follow_up']===$value?' selected':'').'>'.h($label).'</option>';
 $html.='</select></label><label>Assegnatario<select name=assignee><option value="">Non assegnato</option>';
 foreach(standTeam($params['s']) as $operator)
  $html.='<option value="'.h($operator['id']).'"'.((int)$contact['assignee_id']===(int)$operator['id']?' selected':'').'>'.
   h($operator['name'].' · '.$operator['email']).'</option>';
 $html.='</select></label></div>'.in('Tag (separati da virgole)','tags',$contact['tags'],'text',false,
  'maxlength=340 placeholder="Demo, Partnership"').'<p class=muted>Fino a 10 tag, di massimo 32 caratteri ciascuno.</p>'.
  standNotesField($contact['notes']).
  standAppointmentFields($contact['appointment_at'],$contact['appointment_mode'],$detail,$draft).
  button('Salva scheda').'</form></section>'.standScanner($params,'Scansiona un altro badge').'</div>';
 page('Scheda contatto',$html);
}

function standTags(string $value): string {
 if(!preg_match('//u',$value)||preg_match('/\p{Cc}/u',$value))
  throw new DomainException('Inserisci tag validi separati da virgole.');
 $tags=[];
 foreach(explode(',',$value) as $label){
  $label=trim($label);
  if($label==='')continue;
  if(mb_strlen($label)>32)throw new DomainException('Ogni tag può contenere al massimo 32 caratteri.');
  $tags[mb_strtolower($label)]??=$label;
 }
 if(count($tags)>10)throw new DomainException('Inserisci al massimo 10 tag.');
 return implode(', ',$tags);
}

function standAddressBook(array $params,string $downloads): string {
 $term=$_GET['q']??'';
 if(!is_string($term)||!preg_match('//u',$term)||str_contains($term,"\0")||mb_strlen($term)>120)
  throw new DomainException('Inserisci un termine di ricerca di massimo 120 caratteri.');
 $term=trim($term);
 $page=min(id('pagina')?:1,intdiv(PHP_INT_MAX,50));
 $search=$term===''?[]:['q'=>$term];
 $found=rows('SELECT p.id,p.first_name,p.last_name,'.STAND_COMPANY.' AS company,c.tags,c.follow_up,assignee.name AS assignee'.STAND_CONTACTS.
  ($term===''?'':" AND EXISTS (SELECT 1 FROM (VALUES (concat_ws(' ',p.first_name,p.last_name)),
   (concat_ws(' ',p.last_name,p.first_name)),(".STAND_COMPANY.")) AS matches(label) WHERE strpos(lower(label),lower(?))>0)").
  ' ORDER BY c.captured DESC,c.person_id DESC LIMIT 51 OFFSET ?',[$params['s'],$params['e'],...array_values($search),($page-1)*50]);
 $html='<section class=surface><h2>Rubrica dello stand</h2><div class=row>'.$downloads.
  '</div><form method=get action="'.h(url('stand',$params)).
  '" class=stand-search><input type=hidden name=scheda value=rubrica>'.in('Cerca per nome o azienda','q',$term,'search',false,'maxlength=120').
  button('Cerca','secondary').'</form>';
 if($search)$html.='<p>'.a('stand','Azzera ricerca',$params+['scheda'=>'rubrica']).'</p>';
 if(!$found)$html.='<p class=muted>'.($search?'Nessun contatto corrisponde alla ricerca.':'Nessun contatto in questa pagina.').'</p>';
 else{
  $html.='<ul class=list>';
  foreach(array_slice($found,0,50) as $contact){
   $html.='<li><div>'.a('stand-contact',$contact['first_name'].' '.$contact['last_name'],$params+['person'=>$contact['id']]).
    '<small>'.h(implode(' · ',array_filter([$contact['company'],$contact['assignee']]))).'</small>'.
    ($contact['tags']===''?'':'<small>Tag: '.h($contact['tags']).'</small>').'</div>'.
    '<span class=pill>'.h(SPONSOR_FOLLOW_UP[$contact['follow_up']]).'</span></li>';
  }
  $html.='</ul>';
 }
 if($page>1||count($found)>50){
  $html.='<nav class="row pagination" aria-label="Pagine della rubrica">'.
   ($page>1?a('stand','Precedente',$params+$search+['scheda'=>'rubrica','pagina'=>$page-1],'button secondary'):'').
   '<span>Pagina '.h($page).'</span>'.
   (count($found)>50?a('stand','Successiva',$params+$search+['scheda'=>'rubrica','pagina'=>$page+1],'button secondary'):'').'</nav>';
 }
 return $html.'</section>';
}

function standSummary(array $params): string {
 $activity=[];
 foreach(standTeam($params['s']) as $operator)
  $activity[$operator['id']]=[$operator['name'].' · '.$operator['email'],0,0,0];
 $activity[0]=['Non attribuiti a operatori attivi',0,0,0];
 $total=$open=0;
 foreach(rows("SELECT c.captured_by,assignee.id AS assignee_id,count(*) AS total,
  count(*) FILTER (WHERE c.follow_up<>'completed') AS open".STAND_CONTACTS.
  ' GROUP BY c.captured_by,assignee.id',[$params['s'],$params['e']]) as $group){
  $total+=(int)$group['total'];$open+=(int)$group['open'];
  $capture=isset($activity[$group['captured_by']])?(int)$group['captured_by']:0;
  $assigned=isset($activity[$group['assignee_id']])?(int)$group['assignee_id']:0;
  $activity[$capture][1]+=(int)$group['total'];
  $activity[$assigned][2]+=(int)$group['open'];
  $activity[$assigned][3]+=(int)$group['total']-(int)$group['open'];
 }
 $html='<section class=surface><h2>Riepilogo dello stand</h2><p><strong>'.h($total).'</strong> contatti unici acquisiti · <strong>'.
  h($open).'</strong> follow-up aperti</p><h3>Attività per operatore</h3>'.
  '<p class=muted>Acquisizioni e follow-up attualmente assegnati.</p><ul class=list>';
 foreach($activity as $operatorId=>[$label,$captured,$assignedOpen,$completed]){
  if(!$operatorId&&!($captured||$assignedOpen||$completed))continue;
  $html.='<li><div><strong>'.h($label).'</strong><small>'.h($captured).' acquisiti · '.h($assignedOpen).
   ' follow-up aperti · '.h($completed).' follow-up completati</small></div></li>';
 }
 return $html.'</ul></section>';
}
