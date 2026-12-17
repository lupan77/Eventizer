<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','navigation','appearance','public','pwa','seo','migrations','event-services','event-registration',
 'admin-roster','admin-reports','event-operations','manage','access','participants'] as $file)
 require_once __DIR__.'/../app/'.$file.'.php';

function checkCancelledRoster(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkCancelledRoster(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database.');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$area='admin';
if(isset($argv[1])){
 $db->exec('SET search_path TO amv_web, pg_catalog');
 $portalSchemaReady=true;
 $staff=one('SELECT id,version FROM users WHERE email=?',[$argv[3]??'admin@example.test']);
 $_SESSION=['uid'=>$staff['id'],'version'=>$staff['version'],'admin_mfa_verified'=>true];
 parse_str((string)parse_url($argv[1],PHP_URL_QUERY),$_GET);
 $_GET['e']=$argv[2]??'';
 $_SERVER['REQUEST_URI']=$argv[1];
 [$route]=requestRoute();
 management($route,false);
 exit;
}
checkCancelledRoster(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
$staff=one("INSERT INTO users(name,email,admin) VALUES('Admin','admin@example.test',true) RETURNING id,version");
$_SESSION=['uid'=>$staff['id'],'version'=>$staff['version'],'admin_mfa_verified'=>true];
$route='admin-cancelled';
$events=rows("INSERT INTO events(title,slug,venue,description,start_at,end_at)
 VALUES('Conference','conference','Venue','Description',now(),now()+interval '1 day'),
 ('Other event','other','Venue','Description',now(),now()+interval '1 day') RETURNING id");
[$event,$other]=array_map('intval',array_column($events,'id'));
foreach([
 [$event,'Cancelled','cancelled@example.test',false,true,true],
 [$event,'Older duplicate',' CANCELLED@example.test ',false,true,false],
 [$event,'Old enrolment','rebooked@example.test',false,true,false],
 [$event,'Rebooked','rebooked@example.test',true,false,false],
 [$other,'Other cancellation','elsewhere@example.test',false,true,false],
] as [$id,$name,$email,$eligible,$cancelled,$present]){
 query('INSERT INTO people(event_id,first_name,last_name,email,badge,registered,eligible,cancelled_at,checked_in)
  VALUES(?,?,?,?,?,true,?,CASE WHEN CAST(? AS boolean) THEN now() END,CASE WHEN CAST(? AS boolean) THEN now() END)',
  [$id,$name,'Participant',$email,bin2hex(random_bytes(16)),(int)$eligible,(int)$cancelled,(int)$present]);
}

$overview=adminEventOverview($event)[0];
checkCancelledRoster((int)$overview['registrations']===1&&(int)$overview['arrivals']===1&&(int)$overview['cancellations']===1,
 'The overview must count one cancellation without losing the preserved check-in or counting a rebooking twice.');
$links=adminRosterLinks($overview);
checkCancelledRoster(str_contains($links,'/amministrazione/evento/cancellati')&&str_contains($links,'>1 cancellato<'),
 'The event card must link to the cancellation list with its count.');
ob_start();
try{
 adminCancelledRoster($event);
 $html=ob_get_contents();
}finally{ob_end_clean();}
checkCancelledRoster(substr_count($html,'cancelled@example.test')===1&&!str_contains($html,'rebooked@example.test')&&
 !str_contains($html,'elsewhere@example.test'),'The roster must show distinct cancellations only for this event.');

function runReport(string $path,int $event=0,string $staff='admin@example.test'): string {
 $process=proc_open([PHP_BINARY,__FILE__,$path,(string)$event,$staff],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
 checkCancelledRoster(is_resource($process),'Starting the report request failed.');
 $output=stream_get_contents($pipes[1]);fclose($pipes[1]);
 $errors=stream_get_contents($pipes[2]);fclose($pipes[2]);
 checkCancelledRoster(proc_close($process)===0&&$errors==='', 'Report request failed: '.$errors);
 return $output;
}

function reportCsv(string $output): array {
 checkCancelledRoster(str_starts_with($output,"\xEF\xBB\xBF"),'The report must return CSV.');
 $stream=fopen('php://memory','w+');
 fwrite($stream,substr($output,3));rewind($stream);
 $columns=fgetcsv($stream,escape:'');
 $items=[];
 while($row=fgetcsv($stream,escape:'')){
  $item=array_combine($columns,$row);
  $items[$item['Email']]=$item;
 }
 fclose($stream);
 return $items;
}

$registrationsPath='/amministrazione/evento/iscritti';
query("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,eligible)
 SELECT ?,'Zelda','Search','roster-'||n||'@example.test',md5('roster-search-'||n),true,true FROM generate_series(1,51) n",[$event]);
$registrations=runReport($registrationsPath,$event);
checkCancelledRoster(str_contains($registrations,'Nome')&&str_contains($registrations,'Cerca iscritti')&&
 !str_contains($registrations,'data-column=LinkedIn')&&str_contains($registrations,'rebooked@example.test'),
 'The registration roster must show the default list and search without a LinkedIn column.');
checkCancelledRoster(preg_match('~aria-label="Reinvia biglietto".*aria-label="Stampa / ristampa badge".*<summary[^>]*title="Annulla iscrizione".*name=confirm value=1 required.*>Conferma annullamento<~s',$registrations)===1,
 'The roster must show resend, print and cancellation in order, and require explicit confirmation.');
$filtered=runReport($registrationsPath.'?q=ZELDA+SEARCH',$event);
checkCancelledRoster(str_contains($filtered,'q=ZELDA+SEARCH')&&str_contains($filtered,'Pagina 1 di 2')&&
 !str_contains($filtered,'rebooked@example.test'),'Filtering must be case insensitive and preserve pagination.');
$lastPage=runReport($registrationsPath.'?q=ZELDA+SEARCH&pagina=2',$event);
checkCancelledRoster(str_contains($lastPage,'Pagina 2 di 2')&&substr_count($lastPage,'@example.test</td>')===1,
 'The filter must also match registrations beyond the first page.');
$noMatches=runReport($registrationsPath.'?q=%25',$event);
checkCancelledRoster(str_contains($noMatches,'Nessun iscritto corrisponde alla ricerca.'),
 'A percent sign must not be interpreted as a search wildcard.');
$candidate=one("SELECT id,badge FROM people WHERE event_id=? AND email='roster-1@example.test'",[$event]);
$_GET=['person'=>(string)$candidate['id']];
csrfToken();
$_POST=['action'=>'cancel','booking_token'=>adminCancellationToken($event,(int)$candidate['id'],$candidate['badge'])];
try{
 adminRosterAction($event,'admin-registrations');
 throw new RuntimeException('An unchecked confirmation must not cancel the registration.');
}catch(DomainException $error){
 checkCancelledRoster(str_contains($error->getMessage(),'Conferma l’annullamento')&&
  flag(one('SELECT eligible FROM people WHERE id=?',[$candidate['id']])['eligible']),
  'The server must reject a cancellation without explicit confirmation and leave the registration active.');
}finally{
 $_GET=$_POST=[];
}
query("DELETE FROM people WHERE event_id=? AND email LIKE 'roster-%@example.test'",[$event]);

query("INSERT INTO portal_accounts(email,first_name,last_name,company,job,linkedin,password_hash)
 VALUES('portal@example.test','Portal','Profile','=Example','Engineer','https://www.linkedin.com/in/example/','test-hash')");
query("INSERT INTO portal_accounts(email,test_only,email_unverified,announcements)
 VALUES('legacy@example.test',true,true,false)");
query("INSERT INTO users(name,email) VALUES('Organizer','organizer@example.test')");
query("INSERT INTO event_organizers(event_id,user_id) SELECT ?,id FROM users WHERE email='organizer@example.test'",[$event]);
query("UPDATE events SET archived=true,registration_fields='{\"field_1\":{\"label\":\"Menu\",\"enabled\":false}}' WHERE id=?",[$event]);
query("UPDATE people SET registration_answers='{\"field_1\":\"Vegetariano\"}' WHERE event_id=? AND email='rebooked@example.test' AND eligible",[$event]);
foreach(['present@example.test'=>1,'desk@example.test'=>0] as $email=>$registered)
 query("INSERT INTO people(event_id,first_name,last_name,email,badge,registered,checked_in)
  VALUES(?,'Another','Participant',?,?,?,now())",[$event,$email,bin2hex(random_bytes(16)),$registered]);

$page=runReport('/amministrazione/report');
checkCancelledRoster(str_contains($page,'/amministrazione/report/portale')&&str_contains($page,'/amministrazione/report/evento')&&
 preg_match('~>Comunicazioni</a><a [^>]+>Report</a>~',$page)===1&&str_contains($page,'Archiviato'),
 'The Report tab must follow Comunicazioni and offer both exports, including archived events.');
$output=runReport('/amministrazione/report/portale');
$profiles=reportCsv($output);
checkCancelledRoster(count($profiles)===2&&$profiles['portal@example.test']['Azienda']==="'=Example"&&
 $profiles['portal@example.test']['Ruolo']==='Engineer'&&$profiles['legacy@example.test']['Tipo profilo']==='Test'&&
 $profiles['legacy@example.test']['Data e ora verifica email']===''&&!str_contains($output,'test-hash'),
 'The portal export must include all profiles and safe profile data, but no credential secrets.');
$path='/amministrazione/report/evento';
$current=reportCsv(runReport($path,$event));
checkCancelledRoster($current['rebooked@example.test']['Stato']==='In attesa di check-in',
 'Unchecked registrations must not be counted as no-shows before the event ends.');
query("UPDATE events SET start_at=now()-interval '2 days',end_at=now()-interval '1 day' WHERE id=?",[$event]);
$final=reportCsv(runReport($path,$event));
checkCancelledRoster(count($final)===3&&$final['rebooked@example.test']['Stato']==='Assente'&&
 $final['rebooked@example.test']['Domanda 1 - Menu']==='Vegetariano'&&$final['present@example.test']['Stato']==='Presente'&&
 $final['cancelled@example.test']['Stato']==='Cancellato'&&$final['cancelled@example.test']['Data e ora annullamento']!==''&&
 $final['cancelled@example.test']['Domanda 1 - Menu']==='',
 'The event export must include only its registrants, statuses, dates and retained answers.');
$full=reportCsv(runReport('/amministrazione/evento/report?csv=3',$event));
checkCancelledRoster(count($full)===4&&$full['desk@example.test']['Origine']==='Desk'&&$full['desk@example.test']['Stato']==='Presente',
 'The full event report must also include historical arrivals without a registration.');
foreach(['/amministrazione/report/portale',$path] as $export)
 checkCancelledRoster(str_contains(runReport($export,$event,'organizer@example.test'),'riservata agli amministratori'),
  'An organizer must not be able to download the administrative exports.');

query("INSERT INTO event_feedback(event_id,account_id,rating,comment,updated_at)
 SELECT ?,id,1,'Legacy response',now()-interval '1 day' FROM portal_accounts WHERE email='legacy@example.test'",[$event]);
query("INSERT INTO event_feedback(event_id,account_id,comment,location_rating,organization_rating,sessions_rating,catering_rating)
 SELECT ?,id,'New response',5,4,3,2 FROM portal_accounts WHERE email='portal@example.test'",[$event]);
query("INSERT INTO event_feedback(event_id,account_id,rating,comment)
 SELECT ?,id,4,'Other event response' FROM portal_accounts WHERE email='portal@example.test'",[$other]);
$reportPath='/amministrazione/evento/report';
$feedbackCsv=runReport($reportPath.'?csv=2',$event);
$feedbackRows=array_map(fn($line)=>str_getcsv($line,escape:''),explode("\n",trim(substr($feedbackCsv,3))));
checkCancelledRoster($feedbackRows===[
 ['Nome','Cognome','Email','Voto complessivo (storico)','Commento','Location','Organizzazione','Qualità sessioni','Catering e servizio'],
 ['Portal','Profile','portal@example.test','','New response','5','4','3','2'],
 ['','','legacy@example.test','1','Legacy response','','','',''],
 ],'The feedback CSV must identify respondents, include only this event and leave missing legacy values blank.');
$adminReport=runReport($reportPath,$event);
$report=runReport($reportPath,$event,'organizer@example.test');
foreach([$adminReport,$report] as $html)
 checkCancelledRoster(str_contains($html,'Location</dt><dd>5.00')&&
  str_contains($html,'Risposte al questionario</dt><dd>2')&&stripos($html,'media su 5')===false&&
  !str_contains($html,'New response')&&!str_contains($html,'Legacy response')&&!str_contains($html,'Qualità sessioni: 3 / 5'),
  'The event report must display averages and the response count, not individual ratings or comments.');
$deniedFeedback=runReport($reportPath.'?csv=2',$event,'organizer@example.test');
checkCancelledRoster(str_contains($adminReport,'Esporta feedback CSV')&&!str_contains($report,'Esporta feedback CSV')&&
 str_contains($deniedFeedback,'riservata agli amministratori')&&!str_contains($deniedFeedback,'New response'),
 'Only administrators can see the feedback export button or download feedback.');

echo "Cancelled roster integration checks passed.\n";
