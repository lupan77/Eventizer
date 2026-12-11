<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('AMV',true);

function checkBanner(bool $condition,string $message): void {
 if(!$condition)throw new RuntimeException($message);
}

$root=sys_get_temp_dir().'/eventizer-home-banner-'.bin2hex(random_bytes(8));
checkBanner(mkdir($root,0700),'Could not create test directory.');
try{
 // base.php resolves storage relative to itself; keep the live settings out of this test.
 checkBanner(mkdir($root.'/app',0700)&&mkdir($root.'/storage',0700),'Could not create test storage.');
 checkBanner(copy(__DIR__.'/../app/base.php',$root.'/app/base.php'),'Could not copy the bootstrap.');
 require $root.'/app/base.php';
 require __DIR__.'/../app/routes.php';
 require __DIR__.'/../app/install.php';
 require __DIR__.'/../app/appearance.php';
 require __DIR__.'/../app/public.php';
 require __DIR__.'/../app/events.php';
 require __DIR__.'/../app/seo.php';
 require __DIR__.'/../app/covers.php';
 require __DIR__.'/../app/event-engagement.php';

 $initial=['title'=>'Eventizer test','home_banners'=>[2=>homeBannerDefaults()]];
 setupWrite($initial,APPEARANCE_SETTINGS);
 checkBanner(!str_contains(homeBannerMarkup(),'class=banner-controls'),'Carousels must hide controls by default.');
 checkBanner(str_contains(homeBannerEditor($initial),'name="home_banner_show_controls" value=1 >'),
  'The editor option must be unchecked by default.');

 $_POST=['home_banner_interval'=>'7','home_banner_show_controls'=>'1'];
 saveHomeBannerSettings();
 $settings=appearanceSettings();
 checkBanner($settings===['home_banner_interval'=>7,'home_banner_show_controls'=>true]+$initial,
  'Saving must persist both options and keep other settings.');
 checkBanner(str_contains(homeBannerEditor($settings),'name="home_banner_show_controls" value=1 checked'),
  'The editor must reflect the saved checked state.');
 $html=homeBannerMarkup();
 checkBanner(substr_count($html,'data-banner-step=')===2&&str_contains($html,'data-banner-pause'),
  'Checking the option must show both arrows and the pause control.');

 unset($_POST['home_banner_show_controls']);
 saveHomeBannerSettings();
 $html=homeBannerMarkup();
 checkBanner(appearanceSettings()['home_banner_show_controls']===false&&!str_contains($html,'class=banner-controls')&&
  str_contains($html,'data-banner-carousel="7"')&&substr_count($html,'class=catalog-banner')===2,
  'Unchecking the option must remove the controls without removing the variants or rotation interval.');

 $_SERVER['HTTP_HOST']='eventizer.it';
 http_response_code(200);
 $event=['id'=>1,'slug'=>'test-event','title'=>'Test event','seo_title'=>'','seo_description'=>'','description'=>'Test',
  'start_at'=>'2025-01-01T09:00:00Z','end_at'=>'2025-01-01T17:00:00Z','public_tags'=>'','address'=>'','locality'=>'',
  'venue'=>'','online_url'=>'','test_only'=>false,'cover_present'=>false];
 $upcoming=['start_at'=>'2099-04-09T07:00:00Z','end_at'=>'2099-04-09T15:00:00Z']+$event;
 $overnight=['end_at'=>'2099-04-09T23:00:00Z']+$upcoming;
 checkBanner(str_contains(cards([$upcoming],showEndTime:true),'<p class=event-date>09/04/2099 · 09:00 – 17:00</p>'),
  'Home cards must show both times in Italian local time without repeating the same date.');
 checkBanner(str_contains(cards([$overnight],showEndTime:true),'<p class=event-date>09/04/2099 · 09:00 – 10/04/2099 · 01:00</p>'),
  'Home cards must include the end date when the event crosses midnight in Italian local time.');
 checkBanner(str_contains(cards([['manually_completed'=>true]+$upcoming],showEndTime:true),'<p class=event-date>Evento concluso</p>'),
  'Completed home cards must keep the completion label.');
 checkBanner(str_contains(cards([$upcoming]),'<p class=event-date>09/04/2099 · 09:00</p>'),
  'Catalog cards must keep the existing date and start time.');
 routeEvent($event);
 $social=['hash'=>str_repeat('a',64),'alt'=>'Event image'];
 $default=PRODUCT_URL.'/assets/global-azure.jpg';
 checkBanner(catalogSeo('home')['image']===$default,'Without a custom image, the home must use the default.');
 $catalog=catalogSeo('catalog');
 $withSocial=eventSeo($event,$social);
 $withCover=eventSeo(['cover_present'=>true]+$event);
 $withoutImages=eventSeo($event);

 $path=__DIR__.'/../assets/global-azure';
 storePortalImageFile(HOME_SOCIAL_IMAGE,portalImageContents($path.'.jpg'));
 $homeMeta=catalogSeo('home');
 $newImage=$homeMeta['image'];
 $tags=seoHead('Eventi',$homeMeta);
 checkBanner(str_starts_with($newImage,PRODUCT_URL.'/immagine-social?v=')&&
  str_contains($tags,'property="og:image" content="'.h($newImage).'"')&&
  str_contains($tags,'name="twitter:image" content="'.h($newImage).'"'),
  'Both social tags must use the absolute, versioned home image URL.');
 $_SERVER['REQUEST_URI']=substr($newImage,strlen(PRODUCT_URL));
 checkBanner(requestRoute()===['home-social-image',[]]&&routeArea('home-social-image')==='public',
  'The home image URL must resolve to its own public route.');
 checkBanner(catalogSeo('catalog')===$catalog&&eventSeo($event,$social)===$withSocial&&
  eventSeo(['cover_present'=>true]+$event)===$withCover&&eventSeo($event)===$withoutImages&&homeBannerMarkup()===$html,
  'The home image must not change the catalog, event sharing metadata, or the banner.');

 storePortalImageFile(HOME_SOCIAL_IMAGE,portalImageContents($path.'-mobile.jpg'));
 checkBanner(catalogSeo('home')['image']!==$newImage,'Replacing the image must change its URL.');
 unlink(HOME_SOCIAL_IMAGE);
 checkBanner(catalogSeo('home')['image']===$default,'Removing the image must restore the default.');
}finally{
 foreach([$root.'/storage/appearance.php',$root.'/storage/home-social.image',$root.'/app/base.php'] as $path)
  if(is_file($path))unlink($path);
 foreach([$root.'/storage',$root.'/app',$root] as $path)
  if(is_dir($path))rmdir($path);
}
echo "Home banner checks passed.\n";
