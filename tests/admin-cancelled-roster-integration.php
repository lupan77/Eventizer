<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);
foreach(['base','routes','navigation','appearance','public','pwa','seo','migrations','event-services','admin-roster'] as $file)
 require_once __DIR__.'/../app/'.$file.'.php';

function checkCancelledRoster(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$dsn=getenv('EVENTIZER_TEST_PG_DSN');
checkCancelledRoster(is_string($dsn)&&str_starts_with($dsn,'pgsql:'),'Set EVENTIZER_TEST_PG_DSN to a disposable PostgreSQL database.');
$db=new PDO($dsn,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
checkCancelledRoster(!one("SELECT to_regnamespace('amv_web') AS name")['name'],'The test requires a database without the amv_web schema.');
atomic(fn()=>$db->exec(require __DIR__.'/../app/schema.php'));
$db->exec('SET search_path TO amv_web, pg_catalog');
migratePortalSchema();
$staff=one("INSERT INTO users(name,email,admin) VALUES('Admin','admin@example.test',true) RETURNING id,version");
$_SESSION=['uid'=>$staff['id'],'version'=>$staff['version']];
$area='admin';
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

echo "Cancelled roster integration checks passed.\n";
