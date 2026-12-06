<?php
declare(strict_types=1);
defined('AMV') || exit;

function isPublicProduction(): bool {
 $host=strtolower($_SERVER['HTTP_HOST']??'');
 return $host==='eventizer.it'||$host==='eventizer.it:443';
}

function productionUrl(string $route,array $params=[]): string {
 return PRODUCT_URL.substr(url($route,$params),strlen(portalBase()));
}

function publicTags(string $text): array {
 $tags=[];
 foreach(preg_split('/[\r\n,]+/u',trim($text))?:[] as $tag){
  $tag=trim(preg_replace('/\s+/u',' ',$tag));
  if($tag===''||mb_strlen($tag)>45)continue;
  $tags[mb_strtolower($tag)]??=$tag;
 }
 return array_slice(array_values($tags),0,16);
}

function seoDescription(string $text,string $fallback): string {
 $text=trim(preg_replace('/\s+/u',' ',$text));
 return mb_substr($text===''?$fallback:$text,0,180);
}

function catalogSeo(string $route,bool $filtered=false): array {
 $settings=appearanceSettings();
 $catalog=$route==='catalog';
 $title=$settings[$catalog?'catalog_seo_title':'home_seo_title']??'';
 $description=$settings[$catalog?'catalog_seo_description':'home_seo_description']??'';
 $fallback=$catalog?'Consulta il catalogo degli eventi, scopri date, sedi e programmi e iscriviti online.':
  'Scopri gli eventi di '.siteTitle().', consulta i programmi e iscriviti online.';
 return ['title'=>$title,'browser_title'=>siteBrowserTitle(),'description'=>seoDescription($description,$fallback),'canonical'=>productionUrl($route),
  'noindex'=>$filtered,'image'=>PRODUCT_URL.'/assets/global-azure.jpg','image_alt'=>'Eventi della community',
  'structured'=>['@context'=>'https://schema.org','@type'=>$catalog?'CollectionPage':'WebSite',
   'name'=>$title?:($catalog?'I nostri eventi':siteTitle()),'url'=>productionUrl($route)]];
}

function eventSeo(array $event,?array $social=null): array {
 $id=(int)$event['id'];
 $customTitle=$event['seo_title'];
 $title=$customTitle!==''?$customTitle:$event['title'];
 $description=seoDescription($event['seo_description']?:$event['description'],$event['title'].' · '.formatEventTime($event['start_at']));
 $canonical=productionUrl('event',['e'=>$id]);
 $image=eventHasCover($event)?productionUrl('cover',['e'=>$id]):PRODUCT_URL.'/assets/global-azure.jpg';
 $socialImage=$social?productionUrl('social-image',['e'=>$id,'v'=>substr($social['hash'],0,12)]):$image;
 $structured=['@context'=>'https://schema.org','@type'=>'Event','name'=>$event['title'],'url'=>$canonical,
  'description'=>$description,'startDate'=>date(DATE_ATOM,strtotime($event['start_at'])),
  'endDate'=>date(DATE_ATOM,strtotime($event['end_at'])),'eventStatus'=>'https://schema.org/EventScheduled','image'=>[$image],
  'organizer'=>['@type'=>'Organization','name'=>siteTitle(),'url'=>productionUrl('home')]];
 $locations=[];
 if($event['address']!==''||$event['locality']!==''||$event['venue']!=='')
  $locations[]=['@type'=>'Place','name'=>$event['venue']?:eventLocation($event),
  'address'=>['@type'=>'PostalAddress','streetAddress'=>$event['address'],'addressLocality'=>eventLocation($event),'addressCountry'=>'IT']];
 if($event['online_url']!=='')$locations[]=['@type'=>'VirtualLocation','url'=>$event['online_url']];
 if($locations)$structured['location']=count($locations)===1?$locations[0]:$locations;
 if($locations)$structured['eventAttendanceMode']='https://schema.org/'.match(true){
  count($locations)===2=>'MixedEventAttendanceMode',
  $event['online_url']!==''=>'OnlineEventAttendanceMode',
  default=>'OfflineEventAttendanceMode',
 };
 if(strtotime($event['end_at'])>time()){
  $filled=one('SELECT count(*) AS total FROM people WHERE event_id=? AND ((registered AND eligible) OR checked_in IS NOT NULL)',[$id]);
  $status=eventRegistrationStatus($event);
  $structured['offers']=['@type'=>'Offer','url'=>productionUrl('participant-enrol',['e'=>$id]),'price'=>0,
   'priceCurrency'=>'EUR','availability'=>'https://schema.org/'.match(true){
    $status==='scheduled'=>'PreOrder',
    $status==='open'&&(int)$filled['total']<(int)$event['capacity']=>'InStock',
    default=>'SoldOut',
   }];
  if($event['registrations_open_at'])$structured['offers']['validFrom']=date(DATE_ATOM,strtotime($event['registrations_open_at']));
  if($event['registrations_close_at'])$structured['offers']['validThrough']=date(DATE_ATOM,strtotime($event['registrations_close_at']));
 }
 return ['title'=>$title,'browser_title'=>$customTitle!==''?$customTitle:siteBrowserTitle(),'description'=>$description,'canonical'=>$canonical,'noindex'=>flag($event['test_only']),
  'image'=>$socialImage,'image_alt'=>($social['alt']??'')?:$event['title'],'structured'=>$structured,'tags'=>publicTags($event['public_tags'])];
}

function seoHead(string $title,array $meta): string {
 $allowed=isPublicProduction()&&!($meta['noindex']??false)&&isset($meta['canonical'])&&http_response_code()<400;
 if(!$allowed)header('X-Robots-Tag: noindex, nofollow');
 $html=$allowed?'<link rel=canonical href="'.h($meta['canonical']).'">':'<meta name=robots content="noindex, nofollow">';
 if(!empty($meta['description']))$html.='<meta name=description content="'.h($meta['description']).'">';
 if(!$allowed)return $html;
 $properties=['og:locale'=>'it_IT','og:type'=>'website','og:site_name'=>siteTitle(),'og:title'=>$title,
  'og:description'=>$meta['description'],'og:url'=>$meta['canonical'],'og:image'=>$meta['image'],'og:image:alt'=>$meta['image_alt']];
 foreach($properties as $key=>$value)$html.='<meta property="'.$key.'" content="'.h($value).'">';
 $cards=['twitter:card'=>'summary_large_image','twitter:title'=>$title,'twitter:description'=>$meta['description'],'twitter:image'=>$meta['image'],
  'twitter:image:alt'=>$meta['image_alt']];
 foreach($cards as $key=>$value)$html.='<meta name="'.$key.'" content="'.h($value).'">';
 return $html.'<script type="application/ld+json">'.json_encode($meta['structured'],
  JSON_HEX_TAG|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).'</script>';
}

function portalFooter(string $area,array $meta): string {
 if($area!=='public')return '<footer class=wrap><span>'.h(siteTitle()).'</span></footer>';
 $settings=appearanceSettings();
 $tagText=implode("\n",$meta['tags']??[])."\n".($settings['tags']??"Azure\nMicrosoft\nCloud\nCommunity");
 $tags=publicTags($tagText);
 $matches=[];
 if($tags&&isset($GLOBALS['db'])&&http_response_code()<400){
  $matches=array_column(rows('SELECT topic FROM jsonb_array_elements_text(CAST(? AS jsonb)) tags(topic)
   WHERE EXISTS(SELECT 1 FROM events WHERE published AND NOT archived AND (NOT test_only OR CAST(? AS boolean))
   AND '.publicTagPredicate('topic').')',[json_encode($tags,JSON_THROW_ON_ERROR),(int)testModeActive()]),'topic');
 }
 $items='';
 foreach($tags as $tag){
  $href=in_array($tag,$matches,true)?url('catalog',['tag'=>$tag]):null;
  $items.='<li>'.($href?'<a href="'.h($href).'">'.h($tag).'</a>':'<span>'.h($tag).'</span>').'</li>';
 }
 return '<footer class="wrap portal-footer"><strong>'.h(siteTitle()).'</strong>'.
  ($items!==''?'<ul class=footer-tags aria-label="Argomenti degli eventi">'.$items.'</ul>':'').
  '<small>© 2026 Eventizer. Made with ☁️ &amp; 🍺 by Azure Meetup Veneto</small>'.installAppLink().'</footer>';
}

function servePublicDiscovery(string $route): never {
 $production=isPublicProduction();
 if($route==='robots'){
  header('Content-Type: text/plain; charset=UTF-8');
  echo "User-agent: *\nAllow: /\n";
  if($production)echo 'Sitemap: '.productionUrl('sitemap')."\n";
  exit;
 }
 header('Content-Type: application/xml; charset=UTF-8');
 echo '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
 if($production){
  foreach(['home','catalog'] as $name)echo '<url><loc>'.h(productionUrl($name)).'</loc></url>';
  foreach(query('SELECT id,slug FROM events WHERE published AND NOT archived AND NOT test_only ORDER BY slug') as $event){
   routeEvent($event);
   echo '<url><loc>'.h(productionUrl('event',['e'=>$event['id']])).'</loc></url>';
  }
 }
 echo '</urlset>';
 exit;
}
