<?php
declare(strict_types=1);
defined('AMV') || exit;

const APPEARANCE_SETTINGS=STORAGE.'/appearance.php';
const SITE_LOGO=STORAGE.'/site-logo.image';
const HOME_SOCIAL_IMAGE=STORAGE.'/home-social.image';
const HOME_BANNER_LIMIT=5;
const HOME_BANNER_INTERVAL_DEFAULT=8;
const HOME_BANNER_INTERVAL_MIN=5;
const HOME_BANNER_INTERVAL_MAX=60;

function appearanceSettings(): array {
 return is_file(APPEARANCE_SETTINGS)?require APPEARANCE_SETTINGS:[];
}

function siteTitle(): string {
 global $cfg;
 return appearanceSettings()['title']??$cfg['site']??PRODUCT_NAME;
}

function siteBrowserTitle(): string {
 return (string)(appearanceSettings()['browser_title']??siteTitle());
}

function siteShowHeading(): bool {
 return (bool)(appearanceSettings()['show_heading']??true);
}

function siteMark(): string {
 return is_file(SITE_LOGO)
  ? '<img class=site-logo src="'.h(url('site-logo')).'" alt="">'
  : '<span aria-hidden=true>E</span>';
}

function homeSocialImageParams(): array {
 if(!is_file(HOME_SOCIAL_IMAGE))return [];
 $hash=hash_file('sha256',HOME_SOCIAL_IMAGE);
 return $hash===false?[]:['v'=>substr($hash,0,12)];
}

function homeBannerImagePath(int $slot): string {
 return STORAGE.'/home-banner-'.$slot.'.image';
}

function withHomeBannerImageLock(int $slot,callable $action): mixed {
 $lock=fopen(homeBannerImagePath($slot).'.lock','c');
 if($lock===false)throw new DomainException('Impossibile accedere all’immagine della testata.');
 try{
  if(!flock($lock,LOCK_EX))throw new DomainException('Impossibile bloccare l’immagine della testata.');
  return $action();
 }finally{fclose($lock);}
}

function storeHomeBannerImage(int $slot,string $contents): bool {
 [$main,$small,$optimized]=optimizePortalImage($contents,1800,900);
 $path=homeBannerImagePath($slot);
 // Associate the compact file with the exact main image, even across interrupted replacements.
 if($optimized)storePortalImageFile($path.'.compact',hash('sha256',$main,true).($small??''));
 storePortalImageFile($path,$main);
 return $optimized;
}

function homeBannerCompactData(string $path,string $main): ?string {
 if(!is_file($path.'.compact'))return null;
 $compact=file_get_contents($path.'.compact',false,null,0,PORTAL_IMAGE_LIMIT+33);
 if($compact===false||strlen($compact)>PORTAL_IMAGE_LIMIT+32||hash('sha256',$main,true)!==substr($compact,0,32))
  return null;
 return substr($compact,32);
}

function homeBannerDefaults(): array {
 return ['enabled'=>true,'label'=>'','title'=>"Gli eventi della\nnostra community.",'description'=>'','button'=>'I nostri eventi'];
}

function saveHomeBanner(): void {
 $slot=id('slot');
 if($slot<1||$slot>HOME_BANNER_LIMIT)throw new DomainException('Variante della testata non valida.');
 $banner=['enabled'=>isset($_POST['enabled'])];
 foreach(['label'=>60,'title'=>140,'description'=>240,'button'=>40] as $key=>$limit){
  $value=field('banner_'.$key,$limit*4);
  if(!mb_check_encoding($value,'UTF-8')||mb_strlen($value)>$limit)
   throw new DomainException('Controlla la lunghezza dei testi della testata.');
  $banner[$key]=$value;
 }
 if($banner['enabled']&&$banner['title']==='')throw new DomainException('Inserisci il titolo della variante attiva.');
 $path=homeBannerImagePath($slot);
 $remove=isset($_POST['remove_banner_image']);
 $replacement=($_FILES['banner_image']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE;
 if($replacement&&$remove)throw new DomainException('Scegli se sostituire o rimuovere l’immagine.');
 if($replacement){
  $contents=portalImageContents(uploadedPortalImage('banner_image',4_000_000,600,180,4000,2200));
  withHomeBannerImageLock($slot,fn()=>storeHomeBannerImage($slot,$contents));
 }
 if($remove)withHomeBannerImageLock($slot,function()use($path){
  foreach([$path,$path.'.compact'] as $file)
   if(is_file($file)&&!unlink($file))throw new DomainException('Impossibile rimuovere l’immagine della variante.');
 });
 $settings=appearanceSettings();
 $settings['home_banners'][$slot]=$banner;
 setupWrite($settings,APPEARANCE_SETTINGS);
}

function saveHomeBannerSettings(): void {
 $interval=filter_var(field('home_banner_interval'),FILTER_VALIDATE_INT,['options'=>[
  'min_range'=>HOME_BANNER_INTERVAL_MIN,'max_range'=>HOME_BANNER_INTERVAL_MAX,
 ]]);
 if($interval===false)throw new DomainException('Inserisci un intervallo intero da '.HOME_BANNER_INTERVAL_MIN.' a '.HOME_BANNER_INTERVAL_MAX.' secondi.');
 setupWrite([
  'home_banner_interval'=>$interval,
  'home_banner_show_controls'=>isset($_POST['home_banner_show_controls']),
 ]+appearanceSettings(),APPEARANCE_SETTINGS);
}

function homeBannerEditor(array $settings): string {
 $selected=id('slot')?:1;
 $html='<section class="surface appearance-banners"><h2>Testata della home</h2>'.
  '<p>Attiva fino a cinque varianti. Se ne attivi più di una, la testata scorre automaticamente. '.
  'Se non attivi alcuna variante, viene mostrata la testata predefinita.</p>'.
  post('admin-appearance',['scheda'=>'home']).'<input type=hidden name=action value=home-banner-settings>'.
  '<div class=banner-settings-row>'.
  in('Intervallo tra le varianti (secondi)','home_banner_interval',
   (string)($settings['home_banner_interval']??HOME_BANNER_INTERVAL_DEFAULT),'number',true,
   'min='.HOME_BANNER_INTERVAL_MIN.' max='.HOME_BANNER_INTERVAL_MAX).
  check('Mostra i pulsanti Precedente, Successiva e Pausa','home_banner_show_controls',$settings['home_banner_show_controls']??false).
  '</div>'.button('Salva impostazioni della testata').'</form>'.
  '<p class=muted>Immagini JPG, PNG o WebP fino a 4 MB, da 600 × 180 a 4000 × 2200 pixel. '.
  'Consigliato: circa 1800 × 570 pixel, con il soggetto principale a destra. Senza caricamento viene usata l’immagine predefinita.</p>';
 for($slot=1;$slot<=HOME_BANNER_LIMIT;$slot++){
  $banner=$settings['home_banners'][$slot]??($slot===1?homeBannerDefaults():['enabled'=>false,'label'=>'','title'=>'','description'=>'','button'=>'']);
  $path=homeBannerImagePath($slot);
  $html.='<details id="testata-'.$slot.'"'.($slot===$selected?' open':'').'><summary>Variante '.$slot.
   ($banner['enabled']?' · Attiva':' · Disattivata').'</summary>'.
   '<form method=post enctype="multipart/form-data" action="'.h(url('admin-appearance',['slot'=>$slot])).'">'.csrf().
   '<input type=hidden name=action value=home-banner>'.check('Mostra questa variante','enabled',$banner['enabled']).
   in('Occhiello (vuoto: nome del portale)','banner_label',$banner['label'],'text',false,'maxlength=60').
   '<label>Titolo<textarea name=banner_title rows=2 maxlength=140>'.h($banner['title']).'</textarea></label>'.
   '<label>Descrizione facoltativa<textarea name=banner_description rows=2 maxlength=240>'.h($banner['description']).'</textarea></label>'.
   in('Testo del pulsante per il catalogo (vuoto: nessun pulsante)','banner_button',$banner['button'],'text',false,'maxlength=40').
   '<label>Immagine della variante<input type=file name=banner_image accept="image/jpeg,image/png,image/webp"></label>';
  if(is_file($path))$html.='<p>'.a('home-banner-image','Vedi immagine attuale',['slot'=>$slot,'v'=>filemtime($path)]).'</p>'.
   check('Rimuovi l’immagine personalizzata','remove_banner_image');
  $html.=button('Salva variante '.$slot).'</form></details>';
 }
 return $html.'</section>';
}

function manageAppearance(bool $isPost): void {
 if($isPost){
  $action=field('action');
  if($action==='title'){
   $title=field('site_title',120);
   if($title==='')throw new DomainException('Inserisci il titolo del sito.');
   $settings=['title'=>$title];
   if(($_POST['header_settings']??null)==='1')$settings['show_heading']=isset($_POST['show_heading']);
   setupWrite($settings+appearanceSettings(),APPEARANCE_SETTINGS);
   flash('Titolo del sito aggiornato.');
  }elseif($action==='browser-title'){
   $title=field('browser_title',720);
   if(mb_strlen($title)>180)throw new DomainException('Il titolo della scheda può contenere fino a 180 caratteri.');
   $settings=appearanceSettings();
   if($title==='')unset($settings['browser_title']);
   else $settings['browser_title']=$title;
   setupWrite($settings,APPEARANCE_SETTINGS);
   flash('Titolo della scheda aggiornato.');
  }elseif($action==='app-icon'){
   saveAppIcon();
   flash('Icona dell’app aggiornata.');
  }elseif($action==='reset-app-icon'){
   if(is_file(APP_ICON)&&!unlink(APP_ICON))throw new DomainException('Impossibile ripristinare l’icona predefinita.');
   flash('Icona predefinita ripristinata.');
  }elseif($action==='home-banner-settings'){
   saveHomeBannerSettings();
   flash('Impostazioni della testata aggiornate.');
   amvRedirect('admin-appearance',['scheda'=>'home']);
  }elseif($action==='home-banner'){
   saveHomeBanner();
   flash('Variante della testata salvata.');
   header('Location: '.url('admin-appearance',['scheda'=>'home','slot'=>id('slot')]).'#testata-'.id('slot'),true,303);
   exit;
  }elseif($action==='seo'){
   $settings=['home_seo_title'=>field('home_seo_title',180),'home_seo_description'=>field('home_seo_description',450),
    'catalog_seo_title'=>field('catalog_seo_title',180),'catalog_seo_description'=>field('catalog_seo_description',450),
    'tags'=>implode("\n",publicTags(field('tags',1800)))];
   setupWrite($settings+appearanceSettings(),APPEARANCE_SETTINGS);
   flash('SEO e tag aggiornati.');
  }elseif($action==='home-social-image'){
   savePortalImage(uploadedPortalImage('home_social_image',PORTAL_IMAGE_LIMIT,400,180,5000,3500),HOME_SOCIAL_IMAGE);
   flash('Immagine social della home aggiornata.');
  }elseif($action==='remove-home-social-image'){
   if(is_file(HOME_SOCIAL_IMAGE)&&!unlink(HOME_SOCIAL_IMAGE))
    throw new DomainException('Impossibile rimuovere l’immagine social della home.');
   flash('Immagine social predefinita della home ripristinata.');
  }elseif($action==='logo'){
   saveBrandImage(brandImageUpload('site_logo'),SITE_LOGO);
   flash('Logo aggiornato.');
  }elseif($action==='remove-logo'){
   if(is_file(SITE_LOGO)&&!unlink(SITE_LOGO))throw new DomainException('Impossibile rimuovere il logo.');
   flash('Logo rimosso.');
  }else error(405,'Operazione non disponibile.');
  amvRedirect('admin-appearance',in_array($action,['seo','browser-title','home-social-image','remove-home-social-image'],true)?['scheda'=>'seo']:[]);
 }
 $tab=$_GET['scheda']??(id('slot')?'home':'identita');
 if(!in_array($tab,['home','seo'],true))$tab='identita';
 $body=heading('Aspetto del portale','Amministrazione').'<nav class=section-tabs aria-label="Sezioni di Aspetto del portale">';
 foreach(['identita'=>'Identità visiva','home'=>'Home','seo'=>'SEO e footer'] as $key=>$label)
  $body.='<a href="'.h(url('admin-appearance',['scheda'=>$key])).'"'.($key===$tab?' aria-current=page':'').'>'.h($label).'</a>';
 $body.='</nav>';
 $settings=appearanceSettings();
 if($tab==='home'){page('Aspetto del portale',$body.homeBannerEditor($settings));return;}
 if($tab==='seo'){
  $body.='<section class=surface><h2>SEO e footer pubblico</h2><h3>Titolo della scheda del browser</h3>'.
   post('admin-appearance').'<input type=hidden name=action value=browser-title>'.
   in('Titolo della scheda del browser','browser_title',$settings['browser_title']??'','text',false,
    'maxlength=180 placeholder="'.h(siteTitle()).'"').
   '<p class=muted>Se il campo è vuoto, viene usato il nome del sito. Per un evento puoi impostare il titolo in Pubblicazione.</p>'.
   button('Salva titolo della scheda').'</form>'.
   post('admin-appearance').'<input type=hidden name=action value=seo><div class=split>'.
   in('Titolo SEO della home','home_seo_title',$settings['home_seo_title']??'','text',false,'maxlength=180').
   in('Descrizione SEO della home','home_seo_description',$settings['home_seo_description']??'','text',false,'maxlength=450').
   in('Titolo SEO del catalogo','catalog_seo_title',$settings['catalog_seo_title']??'','text',false,'maxlength=180').
   in('Descrizione SEO del catalogo','catalog_seo_description',$settings['catalog_seo_description']??'','text',false,'maxlength=450').
   '</div><label>Tag del footer, uno per riga<textarea name=tags rows=4 maxlength=1800>'.
   h($settings['tags']??"Azure\nMicrosoft\nCloud\nCommunity").'</textarea></label>'.button('Salva SEO e tag').'</form>'.
   '<h3>Immagine social della home</h3>'.
   '<p>Usata solo quando condividi il link della home. Non modifica la testata, il catalogo o le anteprime dei singoli eventi.</p>'.
   '<form method=post enctype="multipart/form-data" action="'.h(url('admin-appearance',['scheda'=>'seo'])).'">'.csrf().
   '<input type=hidden name=action value=home-social-image>'.
   '<label>Immagine condivisa<input type=file name=home_social_image required accept="image/jpeg,image/png,image/webp"></label>'.
   '<p class=muted>Consigliato: 1200 × 630 pixel. JPG, PNG o WebP fino a 4 MB. Senza un caricamento viene usata l’immagine predefinita.</p>'.
   button('Salva immagine social').'</form>';
  if($image=homeSocialImageParams()){
   $body.='<p>'.a('home-social-image','Vedi immagine attuale',$image).'</p>'.
    post('admin-appearance',['scheda'=>'seo']).'<input type=hidden name=action value=remove-home-social-image>'.
    button('Ripristina immagine predefinita','secondary').'</form>';
  }
  $body.='</section>';
  page('Aspetto del portale',$body);return;
 }
 $identity='<div class="brand brand-preview">'.siteMark().(siteShowHeading()?'<strong>'.h(siteTitle()).'</strong>':'').'</div>';
 $icon=h(appIconUrl(192));
 $body.='<section class=surface><h2>Identità visiva</h2><div class="split identity-previews">'.
  '<div><h3>Anteprima desktop</h3><div class=identity-browser><span><img src="'.$icon.'" width=16 height=16 alt=""> '.
  h(siteBrowserTitle()).'</span>'.$identity.'</div></div>'.
  '<div><h3>Anteprima mobile</h3><div class=identity-mobile>'.$identity.
  '<p><img src="'.$icon.'" width=48 height=48 alt="Icona app"> '.h(siteTitle()).'</p></div></div></div>'.
  '<div class=split><div><h3>Barra di navigazione</h3>'.post('admin-appearance').
  '<input type=hidden name=action value=title><input type=hidden name=header_settings value=1>'.
  in('Titolo della testata','site_title',siteTitle(),'text',true,'maxlength=120').
  check('Mostra il titolo nella barra','show_heading',siteShowHeading()).button('Salva titolo del portale').'</form>'.
  '<h3>Logo</h3>'.
  '<form method=post enctype="multipart/form-data" action="'.h(url('admin-appearance')).'">'.csrf().
  '<input type=hidden name=action value=logo><label>File del logo<input type=file name=site_logo required accept="'.BRAND_IMAGE_ACCEPT.'"></label>'.
  '<p class=muted>JPG, PNG, WebP o SVG statico fino a 2 MB. Per le immagini raster il limite è 2500 × 2500 pixel.</p>'.button('Salva logo').'</form>';
 if(is_file(SITE_LOGO))$body.=post('admin-appearance').'<input type=hidden name=action value=remove-logo>'.button('Rimuovi logo','secondary').'</form>';
 $body.='</div><div class=appearance-app-icon><h3>Icona dell’app e favicon</h3>'.
  '<form method=post enctype="multipart/form-data" action="'.h(url('admin-appearance')).'"'.
  (function_exists('imagecreatefromstring')?'':' data-app-icon-form').'>'.csrf().
  '<input type=hidden name=action value=app-icon><label>File dell’icona<input type=file name=app_icon required accept="image/png"></label>'.
  '<p class=muted>PNG quadrato da 512 × 512 pixel, fino a 2 MB. Le versioni per Android e iPhone vengono generate automaticamente.</p>'.
  '<p role=status data-app-icon-status hidden></p>'.button('Salva icona').'</form>';
 if(is_file(APP_ICON))$body.=post('admin-appearance').'<input type=hidden name=action value=reset-app-icon>'.
  button('Ripristina icona predefinita','secondary').'</form>';
 $body.='<p class=muted>La favicon usa lo stesso PNG dell’icona dell’app e si aggiorna automaticamente.</p></div></div></section>';
 page('Aspetto del portale',$body);
}
