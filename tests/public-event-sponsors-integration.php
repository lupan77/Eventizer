<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','public','navigation','seo','appearance','pwa','participants','migrations','events','event-registration',
 'event-services','event-operations','event-engagement','covers','agenda','sponsor','brand-images','account-schema',
 'participant-booking','wallet','access','manage','gamification'] as $file)
 require_once __DIR__.'/../app/'.$file.'.php';

function checkPublicSponsors(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkPublicSponsors(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database.');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$db->exec('SET search_path TO amv_web, pg_catalog');
if(isset($argv[1])){
 $isPost=isset($argv[3]);
 $_SERVER['REQUEST_METHOD']=$isPost?'POST':'GET';
 $_SERVER['REQUEST_URI']=$argv[1];
 parse_str(parse_url($argv[1],PHP_URL_QUERY)??'',$_GET);
 if($isPost)$_POST=json_decode($argv[3],true,512,JSON_THROW_ON_ERROR);
 http_response_code(200);
 register_shutdown_function(static function(): void {fwrite(STDERR,(string)http_response_code());});
 [$route,$params]=requestRoute();
 $area=routeArea($route);
 if($area==='admin'){
  $actor=one('SELECT id,version FROM users WHERE email=?',[$argv[2]?:'admin@example.test']);
  $_SESSION=['uid'=>$actor['id'],'version'=>$actor['version'],'admin_mfa_verified'=>true];
 }elseif(!empty($argv[2])){
  setParticipantSession(one('SELECT * FROM portal_accounts WHERE identity_email=?',[$argv[2]]));
 }
 bindRoute($params);
 try{
  if($area==='admin')management($route,$isPost);
  elseif(str_starts_with($route,'participant-'))participantPortal($route,$isPost);
  else catalog($route);
 }catch(DomainException $ex){error(400,$ex->getMessage());}
 exit;
}

function publicSponsorRequest(string $path,int $status=200,string $identity='',?array $post=null): string {
 $process=proc_open([PHP_BINARY,__FILE__,$path,$identity,...($post===null?[]:[json_encode($post,JSON_THROW_ON_ERROR)])],
  [1=>['pipe','w'],2=>['pipe','w']],$pipes);
 checkPublicSponsors(is_resource($process),'Starting the public sponsor request failed.');
 $body=stream_get_contents($pipes[1]);fclose($pipes[1]);
 $response=stream_get_contents($pipes[2]);fclose($pipes[2]);
 checkPublicSponsors(proc_close($process)===0&&$response===(string)$status,'Unexpected response for '.$path.': '.$response);
 return $body;
}

checkPublicSponsors(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();

$events=[];
foreach(['conference','empty','private','archived','test-only'] as $slug)
 $events[$slug]=one("INSERT INTO events(title,slug,venue,description,start_at,end_at,published,archived,test_only,cover_present)
  VALUES('Global Azure & CollabDays 2027',?,'Treviso','Description',now()+interval '1 day',now()+interval '2 days',?,?,?,true)
  RETURNING id",[$slug,(int)($slug!=='private'),(int)($slug==='archived'),(int)($slug==='test-only')])['id'];

$svg='<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><rect width="1" height="1"/></svg>';
$logoId=one("INSERT INTO sponsors(event_id,name,logo) VALUES(?,'Logo sponsor',decode(?,'base64')) RETURNING id",
 [$events['conference'],base64_encode($svg)])['id'];
query("INSERT INTO sponsors(event_id,name,website) VALUES(?,'Linked & named','https://example.test/?x=1&y=2'),(?,'Plain sponsor','')",
 [$events['conference'],$events['conference']]);
$inactiveId=one("INSERT INTO sponsors(event_id,name,active,logo) VALUES(?,'Hidden sponsor',false,decode(?,'base64')) RETURNING id",
 [$events['conference'],base64_encode($svg)])['id'];

$path='/eventi/conference';
$sponsorPath=$path.'/sponsor';
$anonymous=publicSponsorRequest($path);
checkPublicSponsors(!str_contains($anonymous,'event-kofi-button'),'Ko-fi must be disabled by default.');
checkPublicSponsors(str_contains($anonymous,'href="'.$path.'/iscriviti">Iscriviti</a></div><nav'),
 'An anonymous visitor without an invitation must see Iscriviti.');
query("UPDATE events SET contact_email='info@example.test',kofi_enabled=true,kofi_code='Custom123' WHERE id=?",
 [$events['conference']]);
$event=publicSponsorRequest($path.'?invito=A1234');
$sponsor=publicSponsorRequest($sponsorPath.'?invito=A1234');
checkPublicSponsors(preg_match('~href="'.$path.'/iscriviti\?invito=A1234">Iscriviti</a></div><nav[^>]+><a[^>]+>Agenda</a><a[^>]+href="'.$sponsorPath.
 '\?invito=A1234">Sponsor</a><a[^>]+>Calendario</a><a[^>]+>Share</a><a[^>]+>Contatti</a><a[^>]+href="https://ko-fi.com/Custom123"[^>]*><span aria-hidden=true>&#x2661;</span>&nbsp;Supportaci</a>~',$event)===1,
 'The public menu must show Iscriviti, retain the invitation in both links and place the enabled Ko-fi link last.');
checkPublicSponsors(str_contains($sponsor,'class="event-header-image"')&&str_contains($sponsor,'<h1>Global Azure &amp; CollabDays 2027</h1>')&&
 str_contains($sponsor,'href="'.$path.'?invito=A1234#agenda"')&&str_contains($sponsor,'href="'.$path.'?invito=A1234#condividi"')&&
 str_contains($sponsor,'href="'.$path.'/iscriviti?invito=A1234"')&&!str_contains($sponsor,'id=agenda'),
 'Sponsors must reuse the event header and link back to the event details.');
checkPublicSponsors(str_contains($sponsor,'src="'.$sponsorPath.'/'.$logoId.'/logo" alt="Logo sponsor"')&&
 str_contains($sponsor,'href="https://example.test/?x=1&amp;y=2" rel=noreferrer>Linked &amp; named</a>')&&
 str_contains($sponsor,'<div class=event-sponsor-card>Plain sponsor</div>')&&!str_contains($sponsor,'Hidden sponsor'),
 'Only active sponsors should appear, with their logo or escaped name and optional link.');
checkPublicSponsors(publicSponsorRequest($sponsorPath.'/'.$logoId.'/logo')===$svg,'The public logo must return the uploaded image.');
publicSponsorRequest($sponsorPath.'/'.$inactiveId.'/logo',404);
publicSponsorRequest('/eventi/empty/sponsor/'.$logoId.'/logo',404);
checkPublicSponsors(str_contains(publicSponsorRequest('/eventi/empty/sponsor'),'Non ci sono ancora sponsor da mostrare.'),
 'An event without sponsors should show an empty state.');
foreach(['private','archived','test-only'] as $slug){
 $hiddenLogo=one("INSERT INTO sponsors(event_id,name,logo) VALUES(?,'Hidden logo',decode(?,'base64')) RETURNING id",
  [$events[$slug],base64_encode($svg)])['id'];
 publicSponsorRequest('/eventi/'.$slug.'/sponsor',404);
 publicSponsorRequest('/eventi/'.$slug.'/sponsor/'.$hiddenLogo.'/logo',404);
}

query("INSERT INTO users(name,email,admin,password_hash) VALUES('Admin','admin@example.test',true,'unused')");
$private=$events['private'];
$adminPath='/amministrazione/evento/sponsor?e='.$private;
$website='https://example.test/stand?x=1&y=2';
publicSponsorRequest($adminPath,303,post:['action'=>'save','name'=>'Stand contattato','website'=>$website]);
$stand=one("SELECT id,website FROM sponsors WHERE event_id=? AND name='Stand contattato'",[$private]);
checkPublicSponsors(($stand['website']??null)===$website,'Creating a sponsor must save its website.');
$editPath='/amministrazione/evento/sponsor/modifica?e='.$private.'&s='.$stand['id'];
checkPublicSponsors(str_contains(publicSponsorRequest($editPath),'value="'.h($website).'"'),
 'The existing sponsor website must appear in the editing form.');
publicSponsorRequest($editPath,400,post:['action'=>'save','name'=>'Stand contattato','website'=>'javascript:alert(1)']);
publicSponsorRequest($editPath,303,post:['action'=>'save','name'=>'Stand contattato','website'=>'','active'=>'1']);
checkPublicSponsors(one('SELECT website FROM sponsors WHERE id=?',[$stand['id']])['website']==='',
 'An administrator must be able to clear the website.');
query("UPDATE sponsors SET website=?,logo=decode(?,'base64') WHERE id=?",[$website,base64_encode($svg),$stand['id']]);
$textStand=one("INSERT INTO sponsors(event_id,name) VALUES(?,'Solo nome') RETURNING id",[$private])['id'];

$attendee='attendee@example.test';
$other='other@example.test';
$people=[];
foreach([$attendee,$other] as $email){
 $account=one("INSERT INTO portal_accounts(email) VALUES(?) RETURNING id",[$email]);
 $people[$email]=one("INSERT INTO people(event_id,portal_account_id,email,first_name,last_name,badge,registered,checked_in)
  VALUES(?,?,?,'Test','Participant',?,true,now()) RETURNING id",[$private,$account['id'],$email,bin2hex(random_bytes(16))])['id'];
}
checkPublicSponsors(str_contains(publicSponsorRequest($path,200,$other),'href="'.$path.'/iscriviti">Iscriviti</a></div><nav'),
 'A signed-in participant without a booking for this event must see Iscriviti.');
query("INSERT INTO people(event_id,portal_account_id,email,first_name,last_name,badge,registered)
 SELECT ?,id,email,'Test','Participant',?,true FROM portal_accounts WHERE identity_email=?",
 [$events['conference'],bin2hex(random_bytes(16)),$attendee]);
checkPublicSponsors(str_contains(publicSponsorRequest($path.'?invito=A1234',200,$attendee),
 'href="/i-miei-eventi/conference">Vedi iscrizione</a></div><nav'),
 'A participant already registered for this event must see Vedi iscrizione, even with an invitation.');
foreach([$stand['id'],$textStand] as $id)
 query('INSERT INTO contacts(event_id,sponsor_id,person_id) VALUES(?,?,?)',[$private,$id,$people[$attendee]]);
$detailsPath='/i-miei-eventi/private';
$bookPath=$detailsPath.'/rubrica';
$logoPath=$bookPath.'/'.$stand['id'].'/logo';
$details=publicSponsorRequest($detailsPath,200,$attendee);
checkPublicSponsors(str_contains($details,'aria-current=page>Dettagli</a>')&&str_contains($details,'>Rubrica</a>')&&
 !str_contains($details,'>Agenda</a>'),'Details must offer Rubrica but omit Agenda before a programme is synchronized.');
publicSponsorRequest($detailsPath.'/agenda',404,$attendee);
query("UPDATE events SET sessionize_id='source',agenda=? WHERE id=?",
 [json_encode(['sessions'=>[['id'=>'demo','startsAt'=>'2027-04-09T09:30:00','title'=>'Sessione di esempio']]],JSON_THROW_ON_ERROR),$private]);
$details=publicSponsorRequest($detailsPath,200,$attendee);
checkPublicSponsors(str_contains($details,'href="'.$detailsPath.'/agenda?vista=programma">Agenda</a>')&&
 str_contains($details,'Riepilogo iscrizione')&&!str_contains($details,'Sessione di esempio')&&!str_contains($details,'id=agenda')&&
 !str_contains($details,'>Sessioni salvate</a>'),
 'Details must link to the full programme without embedding the agenda.');
$programme=publicSponsorRequest($detailsPath.'/agenda?vista=programma',200,$attendee);
checkPublicSponsors(str_contains($programme,'aria-current=page>Agenda</a><a href="'.$detailsPath.'/agenda">Sessioni salvate</a>')&&
 str_contains($programme,'Sessione di esempio')&&
 str_contains($programme,'Salva nella mia agenda'),'The Agenda tab must show the synchronized programme and preserve session saving.');
publicSponsorRequest($detailsPath.'/agenda?vista=programma',303,$attendee,['session'=>'demo','operation'=>'save']);
$saved=publicSponsorRequest($detailsPath.'/agenda',200,$attendee);
checkPublicSponsors(str_contains($saved,'href="'.$detailsPath.'/agenda?vista=programma">Agenda</a><a href="'.
 $detailsPath.'/agenda" aria-current=page>Sessioni salvate</a>')&&str_contains($saved,'Rimuovi dalla mia agenda'),
 'A session saved from the programme must appear in the saved sessions view.');
$book=publicSponsorRequest($bookPath,200,$attendee);
checkPublicSponsors(str_contains($book,'aria-current=page>Rubrica</a>')&&str_contains($book,'class=event-sponsor-grid')&&
 str_contains($book,'href="'.h($website).'"')&&str_contains($book,'src="'.$logoPath.'" alt="Stand contattato"')&&
 str_contains($book,'<div class=event-sponsor-card>Solo nome</div>')&&!str_contains($book,'Hidden logo'),
 'Rubrica must use the sponsor grid and include only sponsors that captured this registration for this event.');
checkPublicSponsors(publicSponsorRequest($logoPath,200,$attendee)===$svg,'The owner must be able to load their sponsor logo for a non-public event.');
checkPublicSponsors(str_contains(publicSponsorRequest($bookPath,200,$other),'Nessuno sponsor ti ha ancora aggiunto'),
 'A different participant registered at the same event must see an empty address book.');
publicSponsorRequest($logoPath,404,$other);
publicSponsorRequest($logoPath,303);
publicSponsorRequest('/i-miei-eventi/conference/rubrica',404,$other);

$emptySponsor=one("INSERT INTO sponsors(event_id,name) VALUES(?,'Stand senza storico') RETURNING id",[$events['conference']])['id'];
$downloadSponsor=one("INSERT INTO sponsors(event_id,name) VALUES(?,'Stand con download') RETURNING id",[$private])['id'];
query("INSERT INTO sponsor_downloads(event_id,sponsor_id,actor,kind,rows_count)
 VALUES(?,?,'Admin','registrants',0)",[$private,$downloadSponsor]);
$conferencePath='/amministrazione/evento/sponsor?e='.$events['conference'];
$emptyPath=$conferencePath.'&s='.$emptySponsor;
$confirmPath='/amministrazione/evento/sponsor/modifica?e='.$events['conference'].'&s='.$emptySponsor.'&elimina=1';
$privateList=publicSponsorRequest($adminPath);
checkPublicSponsors(str_contains($privateList,'Disattiva sponsor')&&
 !str_contains($privateList,'s='.$stand['id'].'&amp;elimina=1')&&!str_contains($privateList,'s='.$downloadSponsor.'&amp;elimina=1')&&
 str_contains($privateList,'ha contatti o download registrati'),'The list must expose deactivation but hide deletion for sponsors with history.');
$archivedPath='/amministrazione/evento/sponsor?e='.$events['archived'];
$archivedSponsor=one('SELECT id FROM sponsors WHERE event_id=?',[$events['archived']])['id'];
publicSponsorRequest($archivedPath.'&s='.$archivedSponsor,409,post:['action'=>'disable']);
checkPublicSponsors(!str_contains(publicSponsorRequest($archivedPath),'Disattiva sponsor'),
 'Archived sponsor lists must remain read-only.');
$before=publicSponsorRequest($sponsorPath);
checkPublicSponsors(str_contains($before,'Stand senza storico'),'An active sponsor must be publicly listed.');
publicSponsorRequest($adminPath.'&s='.$stand['id'],303,post:['action'=>'disable']);
checkPublicSponsors(str_contains(publicSponsorRequest($bookPath,200,$attendee),'Stand contattato'),
 'Deactivating a sponsor must preserve its existing contacts in the participant address book.');
publicSponsorRequest($adminPath.'&s='.$stand['id'],400,post:['action'=>'delete']);
publicSponsorRequest($adminPath.'&s='.$downloadSponsor,400,post:['action'=>'delete']);
checkPublicSponsors((int)one('SELECT count(*) AS total FROM contacts WHERE sponsor_id=?',[$stand['id']])['total']===1&&
 one('SELECT 1 FROM sponsor_downloads WHERE sponsor_id=?',[$downloadSponsor])!==null,
 'A deletion request must not remove sponsors protected by either contacts or downloads.');

publicSponsorRequest($emptyPath,303,post:['action'=>'disable']);
checkPublicSponsors(str_contains(publicSponsorRequest($conferencePath),'Riattiva sponsor')&&
 !str_contains(publicSponsorRequest($sponsorPath),'Stand senza storico'),
 'Deactivation must offer reactivation and hide the sponsor from the public list.');
$organizer='organizer@example.test';
$organizerId=one('INSERT INTO users(name,email) VALUES(?,?) RETURNING id',['Organizer',$organizer])['id'];
query('INSERT INTO event_organizers(event_id,user_id) VALUES(?,?)',[$events['conference'],$organizerId]);
publicSponsorRequest($emptyPath,303,$organizer,['action'=>'enable']);
checkPublicSponsors(str_contains(publicSponsorRequest($sponsorPath),'Stand senza storico'),
 'Reactivation by an assigned organizer must restore the sponsor to the public list.');
publicSponsorRequest($emptyPath,403,$organizer,['action'=>'delete']);
publicSponsorRequest($adminPath.'&s='.$emptySponsor,404,post:['action'=>'delete']);
checkPublicSponsors(str_contains(publicSponsorRequest($confirmPath),'Elimina definitivamente')&&
 one('SELECT 1 FROM sponsors WHERE id=?',[$emptySponsor])!==null,
 'Opening the confirmation page must not delete the sponsor.');
query('INSERT INTO sponsor_users(user_id,sponsor_id) VALUES(?,?)',[$organizerId,$emptySponsor]);
publicSponsorRequest($emptyPath,303,post:['action'=>'delete']);
checkPublicSponsors(one('SELECT 1 FROM sponsors WHERE id=?',[$emptySponsor])===null&&
 one('SELECT 1 FROM sponsor_users WHERE sponsor_id=?',[$emptySponsor])===null&&
 one('SELECT 1 FROM users WHERE id=?',[$organizerId])!==null&&
 one("SELECT 1 FROM audit WHERE sponsor_id=? AND action='sponsor eliminato'",[$emptySponsor])!==null,
 'Confirming deletion must remove the stand and its assignments, but retain the account and audit record.');
echo "Public event sponsor integration checks passed.\n";
