<?php
declare(strict_types=1);
defined('AMV') || exit;

function catalog(string $r): void {
 if(in_array($r,['robots','sitemap'],true))servePublicDiscovery($r);
 if($r==='site-logo')outputBrandImage(@file_get_contents(SITE_LOGO,false,null,0,2_000_001));
 if($r==='catalog'&&($_GET['format']??null)==='suggestions')eventSuggestions();
 if(in_array($r,['home','catalog'],true)){
  publicCatalog($r);
  return;
 }
 if($r==='social-image')serveEventSocialImage(id('e'));
 if($r==='cover'){
  publicCover(id('e'));
 }
 if($r==='calendar'){
  $event=event(id('e'));
  if(!publicEventVisible($event))error(404,'Evento non pubblicato.');
  sendCalendar($event);
 }
 if($r==='event'){
  $event=event(id('e'));
  if(!publicEventVisible($event))error(404,'Evento non pubblicato.');
  publicEventPage($event);
  return;
 }
 error(404,'Pagina non trovata.');
}

function sendCalendar(array $event): never {
 $escape=static fn(string $value)=>str_replace(["\\","\r\n","\r","\n",';',','],["\\\\","\\n","\\n","\\n","\\;","\\,"],$value);
 $utc=static fn(string $instant)=>gmdate('Ymd\THis\Z',strtotime($instant));
 $lines=['BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//AMV//Portale Eventi//IT','BEGIN:VEVENT',
  'UID:'.hash('sha256',$event['id'].'|'.$event['slug'].'|'.($_SERVER['SERVER_NAME']??'amv')).'@amv',
  'DTSTAMP:'.gmdate('Ymd\THis\Z'),'DTSTART:'.$utc($event['start_at']),'DTEND:'.$utc($event['end_at']),
  'SUMMARY:'.$escape($event['title']),'LOCATION:'.$escape(eventAddress($event)),
  'DESCRIPTION:'.$escape($event['description']),
  'END:VEVENT','END:VCALENDAR'];
 header('Content-Type: text/calendar; charset=UTF-8');
 header('Content-Disposition: attachment; filename="evento-amv.ics"');
 foreach($lines as $line){
  if(preg_match_all('/./us',$line,$matches)){
   $part='';
   foreach($matches[0] as $char){
    if(strlen($part.$char)>75){echo $part."\r\n";$part=' ';}
    $part.=$char;
   }
   echo $part."\r\n";
  }
 }
 exit;
}
function ensureFeaturedColumn(): void {
 $column=one("SELECT 1 FROM pg_catalog.pg_attribute
  WHERE attrelid='events'::regclass AND attname='featured' AND NOT attisdropped");
 if($column)return;
 atomic(function(){
  query("SET LOCAL lock_timeout = '4s'");
  query('ALTER TABLE events ADD COLUMN IF NOT EXISTS featured boolean NOT NULL DEFAULT false');
 });
}

function publicSearchTerm(): string {
 $value=$_GET['q']??'';
 if(!is_string($value)||strlen($value)>480||!preg_match('//u',$value))return '';
 return trim($value);
}

function catalogTag(): string {
 $tag=$_GET['tag']??'';
 return is_string($tag)&&strlen($tag)<=180&&preg_match('//u',$tag)?trim($tag):'';
}

function publicTagPredicate(string $value): string {
 return "(lower($value)=ANY(string_to_array(lower(public_tags),chr(10)))
  OR strpos(lower(concat_ws(' ',title,venue,locality,address)),lower($value))>0)";
}

function publicSearchBar(string $term): string {
 return '<form class=site-search role=search method=get action="'.h(url('catalog')).'">'.
  '<label class=sr-only for=site-search>Cerca eventi</label>'.
  '<input type=search id=site-search name=q value="'.h($term).'" placeholder="Cerca eventi" maxlength=120 autocomplete=off>'.
  '<button class=search-submit type=submit aria-label="Cerca"><span class=lens aria-hidden=true></span></button>'.
  '<div class=search-preview hidden><p id=site-search-status role=status></p><ul id=site-search-results role=listbox aria-label="Eventi suggeriti"></ul></div></form>';
}

function publicEventMatches(string $term,bool $suggestions=false,string $tag=''): array {
 $where=$term!==''?" AND strpos(
  translate(lower(concat_ws(' ',title,venue,locality,address)),'àáâäèéêëìíîïòóôöùúûüç','aaaaeeeeiiiioooouuuuc'),
  translate(lower(?),'àáâäèéêëìíîïòóôöùúûüç','aaaaeeeeiiiioooouuuuc'))>0":'';
 $args=[(int)testModeActive()];
 if($term!=='')$args[]=$term;
 if($tag!==''){
  $where.=' AND '.publicTagPredicate('?');
  $args[]=$tag;
  $args[]=$tag;
 }
 return rows("SELECT id,slug,title,venue,locality,online_url,cover_present,test_only,start_at,end_at FROM events WHERE published AND NOT archived AND (NOT test_only OR ?)".$where."
  ORDER BY (end_at>=clock_timestamp()) DESC,CASE WHEN end_at>=clock_timestamp() THEN start_at END,end_at DESC,id DESC".
  ($suggestions?' LIMIT 6':''),$args);
}

function eventSuggestions(): never {
 $term=publicSearchTerm();
 $results=[];
 if(preg_match('/.{2}/us',$term)){
  foreach(publicEventMatches($term,true) as $event){
   routeEvent($event);
   $results[]=['title'=>$event['title'],'venue'=>eventLocation($event),'date'=>formatEventTime($event['start_at']),
    'closed'=>strtotime($event['end_at'])<time(),'url'=>url('event',['e'=>$event['id']])];
  }
 }
 header('Content-Type: application/json; charset=utf-8');
 header('X-Robots-Tag: noindex, nofollow');
 echo json_encode($results,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
 exit;
}

function publicCatalog(string $route): void {
 if($route==='catalog'){
  $term=publicSearchTerm();
  $tag=catalogTag();
  $matches=publicEventMatches($term,false,$tag);
  $filter=implode(' · ',array_filter([$term,$tag],fn($value)=>$value!==''));
  $summary=$filter!==''?'<p class=catalog-query>Risultati per «'.h($filter).'» · '.count($matches).'</p>':'';
  page('I nostri eventi','<section id=eventi class=catalog-standalone><h1>I nostri eventi</h1>'.$summary.cards($matches).'</section>',
   catalogSeo('catalog',array_key_exists('tag',$_GET)||array_key_exists('q',$_GET)));
  return;
 }
 ensureFeaturedColumn();
 $featured=rows("SELECT id,slug,title,venue,locality,online_url,cover_present,test_only,start_at,end_at FROM events WHERE published AND NOT archived AND (NOT test_only OR ?)
  ORDER BY CASE WHEN featured THEN 0 WHEN end_at<CURRENT_TIMESTAMP THEN 1 ELSE 2 END,
  (end_at>=CURRENT_TIMESTAMP) DESC,CASE WHEN end_at>=CURRENT_TIMESTAMP THEN start_at END,
  end_at DESC,id DESC LIMIT 4",[(int)testModeActive()]);
 $banner='<section class=catalog-banner><img src="'.h(asset('global-azure.jpg')).'" srcset="'.h(asset('global-azure-mobile.jpg')).' 900w, '.
  h(asset('global-azure.jpg')).' 1800w" sizes="(max-width: 760px) 100vw, 1200px" alt="" fetchpriority=high width=1200 height=400>'.
  '<div class=banner-copy><p class=kicker>'.h(siteTitle()).'</p><h1>Gli eventi della<br>nostra community.</h1>'.
  a('catalog','I nostri eventi',[],'button').'</div></section>';
 page('Eventi',$banner.'<section id=eventi class=featured-events><h2>In evidenza</h2>'.cards($featured).'</section>',catalogSeo('home'));
}

function cards(array $events): string {
 if(!$events)return '<p class=catalog-empty>Nessun evento da mostrare.</p>';
 $s='<div class="cards catalog-grid">';
 foreach($events as $e){
  routeEvent($e);
  $params=['e'=>$e['id']];
  $past=strtotime($e['end_at'])<time();
  $href=url('event',$params);
  $art=eventHasCover($e)?publicCoverMarkup((int)$e['id'],'event-card-image'):
   '<div class="event-art art-'.(crc32($e['slug'])%4).'" aria-hidden=true></div>';
  $s.='<article class="surface event-card"><a class=cover-link href="'.h($href).'" tabindex="-1" aria-hidden=true>'.$art.'</a><div class=card-content>'.
   '<p class=event-date>'.h(formatEventTime($e['start_at'])).'</p><h3><a href="'.h($href).'">'.h($e['title']).'</a></h3>'.
   '<p>'.h(eventLocation($e)).'</p>'.($past?'<span class="pill event-closed">Concluso</span>':'').
   '</div></article>';
 }
 return $s.'</div>';
}

