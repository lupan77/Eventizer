<?php
declare(strict_types=1);
defined('AMV') || exit;

function catalog(string $r): void {
 if(in_array($r,['robots','sitemap'],true))servePublicDiscovery($r);
 if($r==='site-logo')outputBrandImage(@file_get_contents(SITE_LOGO,false,null,0,2_000_001));
 if($r==='home-banner-image'){
  $slot=id('slot');
  if($slot<1||$slot>HOME_BANNER_LIMIT)error(404,'Immagine non disponibile.');
  $banner=appearanceSettings()['home_banners'][$slot]??null;
  $path=homeBannerImagePath($slot);
  if(!is_file($path)||(!($banner['enabled']??false)&&(!standard()||!flag(me()['admin']??false))))
   error(404,'Immagine non disponibile.');
  $image=file_get_contents($path,false,null,0,PORTAL_IMAGE_LIMIT+1);
  if($image!==false&&id('w')===900)$image=homeBannerCompactData($path,$image)?:$image;
  if(($banner['enabled']??false)&&isPublicProduction())header('Cache-Control: public, max-age=300');
  outputPortalImage($image);
 }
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
  $invite=$_GET['invito']??null;
  publicEventPage($event,false,is_string($invite)&&preg_match('/\A(?:[A-Za-z0-9]{5}|[0-9a-f]{64})\z/',$invite)?$invite:null);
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
 $args=[];
 if($term!=='')$args[]=$term;
 if($tag!==''){
  $where.=' AND '.publicTagPredicate('?');
  $args[]=$tag;
  $args[]=$tag;
 }
 $image=$suggestions?'':', (SELECT hash FROM event_social_images WHERE event_id=events.id) AS social_image_hash';
 return rows("SELECT id,slug,title,venue,locality,online_url,cover_present,test_only,start_at,end_at".$image."
  FROM events WHERE published AND NOT archived AND NOT test_only".$where."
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

function homeBannerMarkup(): string {
 $saved=appearanceSettings()['home_banners']??[];
 $slides=[];
 for($slot=1;$slot<=HOME_BANNER_LIMIT;$slot++){
  $banner=$saved[$slot]??($slot===1?homeBannerDefaults():null);
  if($banner['enabled']??false)$slides[$slot]=$banner;
 }
 if(!$slides)$slides=[0=>homeBannerDefaults()];
 $multiple=count($slides)>1;
 $html=$multiple?'<section class=banner-carousel data-banner-carousel aria-label="Testata della home">'.
  '<div class=banner-track id=home-banner-track tabindex=0 aria-label="Varianti della testata">':'';
 $dots='';
 foreach($slides as $slot=>$banner){
  $first=$slot===array_key_first($slides);
  $titleTag=$first?'h1':'h2';
  $path=homeBannerImagePath($slot);
  $custom=$slot&&isset($saved[$slot])&&is_file($path);
  $params=$custom?['slot'=>$slot,'v'=>filemtime($path)]:[];
  $source=$custom?
   'src="'.h(url('home-banner-image',$params)).'"':
   'src="'.h(asset('global-azure.jpg')).'" srcset="'.h(asset('global-azure-mobile.jpg')).' 900w, '.
   h(asset('global-azure.jpg')).' 1800w" sizes="(max-width:760px) 100vw, 1200px"';
  $image='<img '.$source.' alt="" width=1200 height=400 '.($first?'fetchpriority=high':'loading=lazy').'>';
  if($custom)$image='<picture><source media="(max-width: 760px)" srcset="'.h(url('home-banner-image',$params+['w'=>900])).'">'.$image.'</picture>';
  $html.='<article class=catalog-banner>'.$image.
   '<div class=banner-copy><p class=kicker>'.h($banner['label']?:siteTitle()).'</p>'.
   '<'.$titleTag.'>'.nl2br(h($banner['title']),false).'</'.$titleTag.'>'.
   ($banner['description']!==''?'<p class=banner-description>'.nl2br(h($banner['description']),false).'</p>':'').
   ($banner['button']!==''?a('catalog',$banner['button'],[],'button'):'').'</div></article>';
  if($multiple)$dots.='<button type=button class=banner-dot data-banner-dot aria-label="'.h('Mostra: '.$banner['title']).'"'.
   ($first?' aria-current=true':'').'></button>';
 }
 return $multiple?$html.'</div><div class=banner-controls hidden>'.
  '<button type=button class=secondary data-banner-step="-1" aria-label="Variante precedente">‹</button>'.
  $dots.'<button type=button class=secondary data-banner-step="1" aria-label="Variante successiva">›</button></div></section>':$html;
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
 $featured=rows("SELECT id,slug,title,venue,locality,online_url,cover_present,test_only,start_at,end_at,
  (SELECT hash FROM event_social_images WHERE event_id=events.id) AS social_image_hash
  FROM events WHERE published AND NOT archived AND NOT test_only
  ORDER BY CASE WHEN featured THEN 0 WHEN end_at<CURRENT_TIMESTAMP THEN 1 ELSE 2 END,
  (end_at>=CURRENT_TIMESTAMP) DESC,CASE WHEN end_at>=CURRENT_TIMESTAMP THEN start_at END,
  end_at DESC,id DESC LIMIT 4");
 page('Eventi',homeBannerMarkup().'<section id=eventi class=featured-events><h2>In evidenza</h2>'.cards($featured).'</section>',catalogSeo('home'));
}

function cards(array $events): string {
 if(!$events)return '<p class=catalog-empty>Nessun evento da mostrare.</p>';
 $s='<div class="cards catalog-grid">';
 foreach($events as $e){
  routeEvent($e);
  $params=['e'=>$e['id']];
  $past=strtotime($e['end_at'])<time();
  $href=url('event',$params);
  $art=isset($e['social_image_hash'])?
   '<img class=event-card-image loading=lazy decoding=async alt="" src="'.h(eventSocialImageUrl((int)$e['id'],$e['social_image_hash'],compact:true)).'">':
   (eventHasCover($e)?publicCoverMarkup((int)$e['id'],'event-card-image'):
    '<div class="event-art art-'.(crc32($e['slug'])%4).'" aria-hidden=true></div>');
  $s.='<article class="surface event-card"><a class=cover-link href="'.h($href).'" tabindex="-1" aria-hidden=true>'.$art.'</a><div class=card-content>'.
   '<p class=event-date>'.h(formatEventTime($e['start_at'])).'</p><h3><a href="'.h($href).'">'.h($e['title']).'</a></h3>'.
   '<p>'.h(eventLocation($e)).'</p>'.($past?'<span class="pill event-closed">Concluso</span>':'').
   '</div></article>';
 }
 return $s.'</div>';
}

