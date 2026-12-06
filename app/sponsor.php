<?php
declare(strict_types=1);
defined('AMV') || exit;

const SPONSOR_EXPORTS=[
 'contacts'=>'CSV dei contatti dello stand','registrants'=>'CSV degli iscritti presenti','present'=>'CSV di tutti i presenti',
];

function manageSponsors(int $e,bool $saving): void {
 $event=adminScopedEvent($e);
 if(flag($event['archived']))error(409,'L’evento è archiviato.');
 $sid=id('s');
 $sponsor=$sid?sponsorForAdmin($e,$sid):null;
 $action=$saving?field('action'):'';
 if($sponsor&&(!$saving||in_array($action,['add-user','remove-user'],true))){
  manageSponsorUsers($event,$sponsor,$saving);
  return;
 }
 if($saving&&!$sid&&in_array($action,['','save'],true))saveSponsor($event,null);
 if($saving&&$sponsor&&$action===''){
  query("UPDATE sponsors SET active=?,full_export=?,export_until=CASE WHEN ?=1 THEN clock_timestamp()+interval '7 days' ELSE export_until END WHERE id=? AND event_id=?",
   [(int)isset($_POST['active']),(int)isset($_POST['full_export']),(int)isset($_POST['publish_export']),$sid,$e]);
  flash('Sponsor aggiornato.');
  amvRedirect('admin-sponsors',['e'=>$e]);
 }
 if($saving)error(405,'Operazione non disponibile.');
 $html=heading('Sponsor',$event['title']).'<div class=toolbar>'.a('admin-event','Torna all’evento',['e'=>$e]).
  a('admin-users','Assegna utenti e ruoli').a('admin-sponsor-log','Registro download CSV',['e'=>$e]).'</div><div class=cards>';
 foreach(rows('SELECT id,name,active,logo IS NOT NULL AS has_logo,
  (SELECT count(*) FROM sponsor_users su WHERE su.sponsor_id=s.id) AS members
  FROM sponsors s WHERE event_id=? ORDER BY name',[$e]) as $s)
  $html.='<section class=surface>'.sponsorMark($s,'admin-sponsor-logo',$e).
   '<p>'.(flag($s['active'])?'Stand attivo':'Stand disattivato').'</p><div class=row>'.
   a('admin-sponsor-edit','Modifica sponsor',['e'=>$e,'s'=>$s['id']],'button secondary').
   a('admin-sponsors','Utenti associati ('.$s['members'].')',['e'=>$e,'s'=>$s['id']],'button secondary').'</div></section>';
 page('Sponsor',$html.'<section class=surface><h2>Nuovo sponsor</h2>'.sponsorEditorForm($e,null).'</section></div>');
}

function sponsorForAdmin(int $eventId,int $id): array {
 return one('SELECT id,name,active,full_export,registrants_export,export_until,logo IS NOT NULL AS has_logo
  FROM sponsors WHERE event_id=? AND id=?',[$eventId,$id])??error(404,'Sponsor non disponibile.');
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
  '<label>Logo dello sponsor (facoltativo)<input type=file name=sponsor_logo accept="'.BRAND_IMAGE_ACCEPT.'"></label>'.
  '<p class=muted>JPG, PNG, WebP o SVG statico fino a 2 MB.</p>';
 if($sponsor&&flag($sponsor['has_logo']))$body.=check('Rimuovi il logo attuale','remove_logo');
 if($sponsor)$body.=check('Stand abilitato','active',flag($sponsor['active'])).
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
 $body=heading('Modifica sponsor',$event['title']).'<div class=toolbar>'.a('admin-sponsors','Torna agli sponsor',['e'=>$eventId]).
  a('admin-sponsors','Utenti associati',$params,'button secondary').'</div><section class="surface setup">'.
  sponsorMark($sponsor,'admin-sponsor-logo',$eventId).sponsorEditorForm($eventId,$sponsor).'</section>';
 page('Modifica sponsor',$body);
}

function saveSponsor(array $event,?array $sponsor): never {
 $name=field('name',480);
 if($name===''||mb_strlen($name)>120)throw new DomainException('Inserisci un nome di massimo 120 caratteri.');
 $logo=($_FILES['sponsor_logo']['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE?null:brandImageUpload('sponsor_logo');
 $remove=isset($_POST['remove_logo']);
 if($logo!==null&&$remove)throw new DomainException('Scegli se rimuovere o sostituire il logo.');
 $eventId=(int)$event['id'];
 $id=atomic(function()use($eventId,$sponsor,$name,$logo,$remove){
  $current=one('SELECT test_only FROM events WHERE id=? AND NOT archived FOR UPDATE',[$eventId]);
  if(!$current||(flag(me()['test_only'])&&!flag($current['test_only'])))throw new DomainException('Evento non disponibile.');
  if(!$sponsor){
   $created=one("INSERT INTO sponsors(event_id,name,logo) VALUES(?,?,decode(?,'base64')) RETURNING id",
    [$eventId,$name,$logo===null?null:base64_encode($logo)]);
   $id=(int)$created['id'];
  }else{
   $id=(int)$sponsor['id'];
   query("UPDATE sponsors SET name=?,active=?,full_export=?,registrants_export=?,
    export_until=CASE WHEN ?=1 THEN clock_timestamp()+interval '7 days' ELSE export_until END,
    logo=CASE WHEN ?=1 THEN NULL ELSE coalesce(decode(?,'base64'),logo) END WHERE id=? AND event_id=?",
    [$name,(int)isset($_POST['active']),(int)isset($_POST['full_export']),(int)isset($_POST['registrants_export']),
     (int)isset($_POST['publish_export']),(int)$remove,$logo===null?null:base64_encode($logo),$id,$eventId]);
  }
  audit($sponsor?'sponsor aggiornato':'sponsor creato',$eventId,$id);
  return $id;
 });
 flash($sponsor?'Sponsor aggiornato.':'Sponsor creato. Ora puoi associare gli utenti.');
 amvRedirect($sponsor?'admin-sponsor-edit':'admin-sponsors',['e'=>$eventId,'s'=>$id]);
}

function outputSponsorLogo(int $eventId,int $sponsorId): never {
 $row=one("SELECT encode(logo,'base64') AS logo FROM sponsors WHERE event_id=? AND id=?",[$eventId,$sponsorId]);
 outputBrandImage($row&&$row['logo']?base64_decode($row['logo'],true):false);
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
 if($saving){
  $action=field('action');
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
  $changed=atomic(function()use($action,$id,$eid,$sid,$testAdmin){
   query('SELECT pg_advisory_xact_lock(68170425)');
   $current=one('SELECT e.test_only FROM sponsors s JOIN events e ON e.id=s.event_id
    WHERE s.id=? AND e.id=? AND NOT e.archived FOR UPDATE OF s,e',[$sid,$eid]);
   if(!$current||($testAdmin&&!flag($current['test_only'])))
    throw new DomainException('Sponsor non disponibile.');
   if($action==='remove-user')$changed=query('DELETE FROM sponsor_users m USING users u WHERE m.sponsor_id=? AND m.user_id=?
    AND u.id=m.user_id AND (NOT CAST(? AS boolean) OR u.test_only)',[$sid,$id,$testAdmin])->rowCount();
   else{
    $operator=one('SELECT id FROM users WHERE id=? AND active AND (NOT test_only OR CAST(? AS boolean))
     AND (NOT CAST(? AS boolean) OR test_only)',[$id,(int)flag($current['test_only']),$testAdmin]);
    if(!$operator)throw new DomainException('L’utente non ha un accesso operativo attivo per questo evento.');
    $changed=query('INSERT INTO sponsor_users(user_id,sponsor_id) VALUES(?,?) ON CONFLICT DO NOTHING',[$id,$sid])->rowCount();
   }
   if($changed)audit($action==='remove-user'?'accesso sponsor rimosso':'accesso sponsor assegnato',$eid,$sid);
   return $changed;
  });
  flash($action==='remove-user'?'Associazione rimossa.':($changed?'Utente associato.':'L’utente era già associato.'));
  amvRedirect('admin-sponsors',$params);
 }
 $assigned=rows('SELECT u.id,u.name,u.email,u.active FROM sponsor_users m JOIN users u ON u.id=m.user_id
  WHERE m.sponsor_id=? AND (NOT CAST(? AS boolean) OR u.test_only) ORDER BY u.name,u.email,u.id',[$sid,$testAdmin]);
 $operators=rows('SELECT id,name,email,test_only FROM users u WHERE active AND (NOT test_only OR CAST(? AS boolean))
  AND (NOT CAST(? AS boolean) OR test_only)
  AND NOT EXISTS(SELECT 1 FROM sponsor_users m WHERE m.sponsor_id=? AND m.user_id=u.id) ORDER BY lower(name),email,id',[$test,$testAdmin,$sid]);
 $profiles=rows("SELECT id,trim(concat_ws(' ',first_name,last_name)) AS name,email,test_only FROM portal_accounts p
  WHERE (NOT test_only OR CAST(? AS boolean)) AND (NOT CAST(? AS boolean) OR test_only)
  AND NOT EXISTS(SELECT 1 FROM users u WHERE u.identity_email=p.identity_email AND u.test_only=p.test_only)
  ORDER BY name,email,id",[$test,$testAdmin]);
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
 if($operators||$profiles){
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
 if(!flag($event['sponsors_open'])||!flag($sponsor['active']))
  $body.='<p class=muted>L’accesso richiede sia l’area sponsor dell’evento sia lo stand abilitati.</p>';
 page('Utenti associati',$body.'</section>');
}

function stand(string $r,bool $p): void {
 $sid=id('s');$s=sponsor($sid);$eid=(int)$s['event_id'];
 if($r==='stand-logo'){if($p)error(405,'Operazione non disponibile.');outputSponsorLogo($eid,$sid);}
 if($r==='stand-capture'){
  if(!$p)error(405,'Operazione non disponibile.');
  $code=strtolower(field('code',100));
  if(!preg_match('/\A[a-f0-9]{32}\z/',$code))throw new DomainException('QR AMV non valido.');
  $person=one('SELECT id,first_name,last_name FROM people WHERE event_id=? AND badge=? AND eligible AND sharing AND checked_in IS NOT NULL',[$eid,$code]);
  if(!$person)error(404,'Contatto non disponibile per questo stand.');
  if(isset($_POST['confirm'])){
   $written=query('INSERT INTO contacts(event_id,sponsor_id,person_id)
    SELECT event_id,?,id FROM people WHERE id=? AND event_id=? AND sharing AND eligible AND checked_in IS NOT NULL
    ON CONFLICT DO NOTHING',[$sid,$person['id'],$eid])->rowCount();
   flash($written?'Contatto registrato.':'Contatto già presente o non più disponibile.');amvRedirect('stand',['s'=>$sid]);
  }
  page('Conferma contatto',heading('Conferma contatto',$s['name']).'<section class=surface><p>'.h($person['first_name'].' '.$person['last_name']).'</p>'.
    post('stand-capture',['s'=>$sid]).'<input type=hidden name=code value="'.h($code).'"><input type=hidden name=confirm value=1>'.
    button('Registra contatto').'</form>'.a('stand','Torna alla rubrica',['s'=>$sid]).'</section>');return;
 }
 if($r==='stand-note' && $p){
  $saved=query('UPDATE contacts c SET notes=?,revision=c.revision+1 FROM people x
   WHERE c.sponsor_id=? AND c.event_id=? AND c.person_id=? AND c.revision=? AND x.id=c.person_id AND x.event_id=c.event_id AND x.sharing AND x.eligible AND x.checked_in IS NOT NULL',
   [field('notes',2000),$sid,$eid,id('person'),(int)field('revision',10)])->rowCount();
  if(!$saved){
   $draft=field('notes',2000);
   page('Nota da verificare',heading('Nota da verificare',$s['name']).'<div class=surface><p>La nota è stata modificata o il contatto non è più disponibile. Copia la bozza prima di tornare alla rubrica.</p><pre>'.h($draft).'</pre>'.a('stand','Torna alla rubrica',['s'=>$sid]).'</div>');return;
  }
  flash('Nota salvata.');amvRedirect('stand',['s'=>$sid]);
 }
 $published=$s['export_until']&&strtotime($s['export_until'])>time()&&strtotime($s['end_at'])<=time();
 $available=['contacts'=>true,'registrants'=>$published&&flag($s['registrants_export']),'present'=>$published&&flag($s['full_export'])];
 if($r==='stand-csv'){
  if($p)error(405,'Operazione non disponibile.');
  $kind=$_GET['tipo']??(id('full')===1?'present':'contacts');
  if(!is_string($kind)||!($available[$kind]??false))error(403,'CSV non disponibile per questo sponsor.');
  $select='SELECT p.first_name,p.last_name,p.company,p.job,p.email';
  $data=match($kind){
   'contacts'=>rows($select.',c.notes FROM people p JOIN contacts c ON c.event_id=p.event_id AND c.person_id=p.id
    WHERE c.sponsor_id=? AND p.event_id=? AND p.checked_in IS NOT NULL AND p.eligible AND p.sharing ORDER BY p.last_name,p.first_name,p.id',[$sid,$eid]),
   'registrants'=>rows($select.' FROM people p WHERE p.event_id=? AND p.registered AND p.checked_in IS NOT NULL AND p.eligible AND p.sharing ORDER BY p.last_name,p.first_name,p.id',[$eid]),
   'present'=>rows($select.' FROM people p WHERE p.event_id=? AND p.checked_in IS NOT NULL AND p.eligible AND p.sharing ORDER BY p.last_name,p.first_name,p.id',[$eid]),
  };
  $user=me();
  atomic(function()use($eid,$sid,$user,$kind,$data){
   query('INSERT INTO sponsor_downloads(event_id,sponsor_id,user_id,actor,kind,rows_count) VALUES(?,?,?,?,?,?)',
    [$eid,$sid,$user['id'],$user['email'],$kind,count($data)]);
   audit(match($kind){'contacts'=>'export rubrica sponsor','registrants'=>'export iscritti sponsor','present'=>'export completo sponsor'},$eid,$sid);
  });
  $columns=['Nome','Cognome','Azienda','Ruolo','Email'];
  if($kind==='contacts')$columns[]='Note';
  csv(match($kind){'contacts'=>'contatti-sponsor.csv','registrants'=>'iscritti-sponsor.csv','present'=>'presenze-sponsor.csv'},$columns,$data);
 }
 if($r!=='stand'||$p)error(405,'Operazione non disponibile.');
 $contacts=rows('SELECT p.*,c.notes,c.revision FROM contacts c JOIN people p ON p.event_id=c.event_id AND p.id=c.person_id
   WHERE c.sponsor_id=? AND c.event_id=? AND p.sharing AND p.eligible AND p.checked_in IS NOT NULL ORDER BY c.captured DESC',[$sid,$eid]);
 $downloads='';
 foreach($available as $kind=>$allowed){
  if($allowed)$downloads.='<p>'.a('stand-csv','Scarica '.SPONSOR_EXPORTS[$kind],['e'=>$eid,'s'=>$sid,'tipo'=>$kind],
   $kind==='contacts'?'button':'button secondary').'</p>';
 }
 $title=flag($s['has_logo'])?'<div class="page-head sponsor-heading"><p>'.h($s['title']).'</p><h1><img class=sponsor-logo src="'.
  h(url('stand-logo',['e'=>$eid,'s'=>$sid])).'" alt="'.h($s['name']).'"></h1></div>':heading($s['name'],$s['title']);
 $html=$title.'<div class=layout><aside class=surface><h2>Scansiona badge</h2>'.
  '<button type=button id=camera-start>Apri fotocamera</button><video id=camera-video hidden playsinline muted></video><p id=camera-status role=status></p>'.
  post('stand-capture',['s'=>$sid]).in('Codice badge','code','','text',true,'id=badge-code').button('Verifica contatto').'</form><hr>'.
  $downloads.
  '<script defer src="'.h(asset('jsqr.js')).'"></script><script defer src="'.h(asset('scanner.js')).'"></script></aside><section class=surface><h2>Rubrica dello stand <small>'.count($contacts).'</small></h2>';
 if(!$contacts)$html.='<p class=muted>Nessun contatto registrato.</p>';
 foreach($contacts as $c){
  $html.='<details><summary>'.h($c['first_name'].' '.$c['last_name']).'</summary><p>'.h(implode(' · ',array_filter([$c['company'],$c['job'],$c['email']]))).'</p>'.
   post('stand-note',['s'=>$sid,'person'=>$c['id']]).'<input type=hidden name=revision value="'.h($c['revision']).'">'.
   '<label>Nota privata dello sponsor<textarea name=notes maxlength=2000>'.h($c['notes']).'</textarea></label>'.button('Salva nota').'</form></details>';
 }
 page('Area sponsor',$html.'</section></div>');
}
