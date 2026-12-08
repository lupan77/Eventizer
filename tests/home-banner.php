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
}finally{
 foreach([$root.'/storage/appearance.php',$root.'/app/base.php'] as $path)
  if(is_file($path))unlink($path);
 foreach([$root.'/storage',$root.'/app',$root] as $path)
  if(is_dir($path))rmdir($path);
}
echo "Home banner checks passed.\n";
