<?php
declare(strict_types=1);
defined('AMV') || exit;

const APPEARANCE_SETTINGS=STORAGE.'/appearance.php';
const SITE_LOGO=STORAGE.'/site-logo.image';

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
  '<div class=layout><section class=surface><h2>Testata del portale</h2>'.post('admin-appearance').
  '<input type=hidden name=action value=title><input type=hidden name=header_settings value=1>'.
  in('Titolo della testata','site_title',siteTitle(),'text',true,'maxlength=120').
  check('Mostra il titolo nella testata','show_heading',siteShowHeading()).button('Salva testata').'</form>'.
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
 $body.='</section><section class=surface><h2>SEO e footer pubblico</h2>'.post('admin-appearance').
  '<input type=hidden name=action value=seo><div class=split>'.
  in('Titolo SEO della home','home_seo_title',$settings['home_seo_title']??'','text',false,'maxlength=180').
  in('Descrizione SEO della home','home_seo_description',$settings['home_seo_description']??'','text',false,'maxlength=450').
  in('Titolo SEO del catalogo','catalog_seo_title',$settings['catalog_seo_title']??'','text',false,'maxlength=180').
  in('Descrizione SEO del catalogo','catalog_seo_description',$settings['catalog_seo_description']??'','text',false,'maxlength=450').
  '</div><label>Tag del footer, uno per riga<textarea name=tags rows=4 maxlength=1800>'.
  h($settings['tags']??"Azure\nMicrosoft\nCloud\nCommunity").'</textarea></label>'.button('Salva SEO e tag').'</form></section>';
 page('Aspetto del portale',$body);
}
