<?php
declare(strict_types=1);
defined('AMV') || exit;

const APPEARANCE_SETTINGS=STORAGE.'/appearance.php';
const SITE_LOGO=STORAGE.'/site-logo.image';
const SITE_FAVICON=STORAGE.'/favicon.png';
const HOME_BANNER_LIMIT=5;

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

function siteFaviconUrl(): string {
 return url('favicon',is_file(SITE_FAVICON)?['v'=>filemtime(SITE_FAVICON)]:
  (is_file(APP_ICON)?['v'=>filemtime(APP_ICON),'app'=>1]:[]));
}

function homeBannerImagePath(int $slot): string {
 return STORAGE.'/home-banner-'.$slot.'.image';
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
 if($replacement)savePortalImage(uploadedPortalImage('banner_image',4_000_000,600,180,4000,2200),$path);
 if($remove&&is_file($path)&&!unlink($path))throw new DomainException('Impossibile rimuovere l’immagine della variante.');
 $settings=appearanceSettings();
 $settings['home_banners'][$slot]=$banner;
 setupWrite($settings,APPEARANCE_SETTINGS);
}

function homeBannerEditor(array $settings): string {
 $selected=id('slot')?:1;
 $html='<section class="surface appearance-banners"><h2>Testata della home</h2>'.
  '<p>Attiva fino a cinque varianti. Saranno mostrate in ordine numerico; con una sola variante la testata resta fissa. '.
  'Se non attivi alcuna variante, viene mostrata la testata predefinita. Salva una variante alla volta.</p>'.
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
  }elseif($action==='favicon'){
   $file=uploadedPortalImage('favicon',2_000_000,16,16,512,512);
   [$width,$height,$type]=getimagesize($file);
   if($type!==IMAGETYPE_PNG||$width!==$height)throw new DomainException('Carica una favicon PNG quadrata.');
   savePortalImage($file,SITE_FAVICON);
   flash('Favicon aggiornata.');
  }elseif($action==='reset-favicon'){
   if(is_file(SITE_FAVICON)&&!unlink(SITE_FAVICON))throw new DomainException('Impossibile ripristinare la favicon.');
   flash('La favicon usa ora l’icona dell’app.');
  }elseif($action==='home-banner'){
   saveHomeBanner();
   flash('Variante della testata salvata.');
   header('Location: '.url('admin-appearance',['slot'=>id('slot')]).'#testata-'.id('slot'),true,303);
   exit;
  }elseif($action==='seo'){
   $settings=['home_seo_title'=>field('home_seo_title',180),'home_seo_description'=>field('home_seo_description',450),
    'catalog_seo_title'=>field('catalog_seo_title',180),'catalog_seo_description'=>field('catalog_seo_description',450),
    'tags'=>implode("\n",publicTags(field('tags',1800)))];
   setupWrite($settings+appearanceSettings(),APPEARANCE_SETTINGS);
   flash('SEO e tag aggiornati.');
  }elseif($action==='logo'){
   saveBrandImage(brandImageUpload('site_logo'),SITE_LOGO);
   flash('Logo aggiornato.');
  }elseif($action==='remove-logo'){
   if(is_file(SITE_LOGO)&&!unlink(SITE_LOGO))throw new DomainException('Impossibile rimuovere il logo.');
   flash('Logo rimosso.');
  }else error(405,'Operazione non disponibile.');
  amvRedirect('admin-appearance');
 }
 $body=heading('Aspetto del portale','Amministrazione').'<div class=toolbar>'.a('admin','Torna alla gestione eventi').'</div>'.
  '<div class=layout><section class=surface><h2>Barra di navigazione</h2>'.post('admin-appearance').
  '<input type=hidden name=action value=title><input type=hidden name=header_settings value=1>'.
  in('Titolo della testata','site_title',siteTitle(),'text',true,'maxlength=120').
  check('Mostra il titolo nella barra','show_heading',siteShowHeading()).button('Salva titolo del portale').'</form>'.
  '<h3>Titolo della scheda del browser</h3>'.post('admin-appearance').'<input type=hidden name=action value=browser-title>'.
  in('Titolo della scheda del browser','browser_title',appearanceSettings()['browser_title']??'','text',false,
   'maxlength=180 placeholder="'.h(siteTitle()).'"').
  '<p class=muted>Se il campo è vuoto, viene usato il nome del sito. Per un evento puoi impostare il titolo della scheda in SEO e tag.</p>'.
  button('Salva titolo della scheda').'</form></section>'.
  '<section class=surface><h2>Logo</h2><div class="brand brand-preview">'.siteMark().
  (siteShowHeading()?'<strong>'.h(siteTitle()).'</strong>':'').'</div>'.
  '<form method=post enctype="multipart/form-data" action="'.h(url('admin-appearance')).'">'.csrf().
  '<input type=hidden name=action value=logo><label>File del logo<input type=file name=site_logo required accept="'.BRAND_IMAGE_ACCEPT.'"></label>'.
  '<p class=muted>JPG, PNG, WebP o SVG statico fino a 2 MB. Per le immagini raster il limite è 2500 × 2500 pixel.</p>'.button('Salva logo').'</form>';
 if(is_file(SITE_LOGO))$body.=post('admin-appearance').'<input type=hidden name=action value=remove-logo>'.button('Rimuovi logo','secondary').'</form>';
 $settings=appearanceSettings();
 $body.='</section></div><section class="surface appearance-app-icon"><h2>Icona dell’app</h2>'.
  '<img src="'.h(appIconUrl(192)).'" width=72 height=72 alt="Icona attuale di Eventizer">'.
  '<form method=post enctype="multipart/form-data" action="'.h(url('admin-appearance')).'"'.
  (function_exists('imagecreatefromstring')?'':' data-app-icon-form').'>'.csrf().
  '<input type=hidden name=action value=app-icon><label>File dell’icona<input type=file name=app_icon required accept="image/png"></label>'.
  '<p class=muted>PNG quadrato da 512 × 512 pixel, fino a 2 MB. Le versioni per Android e iPhone vengono generate automaticamente.</p>'.
  '<p role=status data-app-icon-status hidden></p>'.button('Salva icona').'</form>';
 if(is_file(APP_ICON))$body.=post('admin-appearance').'<input type=hidden name=action value=reset-app-icon>'.
  button('Ripristina icona predefinita','secondary').'</form>';
 $body.='</section><section class="surface appearance-app-icon"><h2>Favicon della scheda del browser</h2>'.
  '<img src="'.h(siteFaviconUrl()).'" width=48 height=48 alt="Favicon attuale">'.
  '<p class=muted>Senza una favicon separata, il browser usa l’icona dell’app web. Per personalizzarla, carica un PNG quadrato da 16 a 512 pixel, fino a 2 MB; consigliato 32 × 32.</p>'.
  '<form method=post enctype="multipart/form-data" action="'.h(url('admin-appearance')).'">'.csrf().
  '<input type=hidden name=action value=favicon><label>File della favicon<input type=file name=favicon accept="image/png" required></label>'.
  button('Salva favicon').'</form>';
 if(is_file(SITE_FAVICON))$body.=post('admin-appearance').'<input type=hidden name=action value=reset-favicon>'.
  button('Usa l’icona dell’app','secondary').'</form>';
 $body.='</section>'.homeBannerEditor($settings).'<section class=surface><h2>SEO e footer pubblico</h2>'.post('admin-appearance').
  '<input type=hidden name=action value=seo><div class=split>'.
  in('Titolo SEO della home','home_seo_title',$settings['home_seo_title']??'','text',false,'maxlength=180').
  in('Descrizione SEO della home','home_seo_description',$settings['home_seo_description']??'','text',false,'maxlength=450').
  in('Titolo SEO del catalogo','catalog_seo_title',$settings['catalog_seo_title']??'','text',false,'maxlength=180').
  in('Descrizione SEO del catalogo','catalog_seo_description',$settings['catalog_seo_description']??'','text',false,'maxlength=450').
  '</div><label>Tag del footer, uno per riga<textarea name=tags rows=4 maxlength=1800>'.
  h($settings['tags']??"Azure\nMicrosoft\nCloud\nCommunity").'</textarea></label>'.button('Salva SEO e tag').'</form></section>';
 page('Aspetto del portale',$body);
}
