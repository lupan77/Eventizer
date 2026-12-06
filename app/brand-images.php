<?php
declare(strict_types=1);
defined('AMV') || exit;

const BRAND_IMAGE_ACCEPT='image/jpeg,image/png,image/webp,image/svg+xml,.svg';

function brandImageUpload(string $field): string {
 $file=$_FILES[$field]??[];
 if(($file['error']??null)!==UPLOAD_ERR_OK||$file['size']>2_000_000||!is_uploaded_file($file['tmp_name']))
  throw new DomainException('Carica un logo fino a 2 MB.');
 $contents=file_get_contents($file['tmp_name'],false,null,0,2_000_001);
 if(!$contents||strlen($contents)>2_000_000)throw new DomainException('Impossibile leggere il logo.');
 if(@getimagesizefromstring($contents)){
  uploadedPortalImage($field,2_000_000,1,1,2500,2500);
  return $contents;
 }
 return staticSvgLogo($contents);
}

function staticSvgLogo(string $contents): string {
 if(!class_exists(DOMDocument::class)||str_contains($contents,"\0")||preg_match('/<!\s*(DOCTYPE|ENTITY)/i',$contents))
  throw new DomainException('Carica un SVG statico senza dichiarazioni esterne.');
 $source=new DOMDocument();
 if(!$source->loadXML($contents,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)||
  $source->doctype||$source->documentElement?->localName!=='svg'||
  $source->documentElement->namespaceURI!=='http://www.w3.org/2000/svg')
  throw new DomainException('Il file deve essere un’immagine JPG, PNG, WebP o SVG valida.');
 $safe=new DOMDocument();
 $root=copySvgLogoNode($safe,$source->documentElement);
 $safe->appendChild($root);
 if(!$root->hasAttribute('viewBox')){
  $width=$root->getAttribute('width');
  $height=$root->getAttribute('height');
  if(!preg_match('/\A([0-9]+(?:\.[0-9]+)?)(?:px)?\z/i',$width,$w)||
   !preg_match('/\A([0-9]+(?:\.[0-9]+)?)(?:px)?\z/i',$height,$h)||min((float)$w[1],(float)$h[1])<=0)
   throw new DomainException('Il logo SVG deve avere un viewBox o dimensioni in pixel.');
  $root->setAttribute('viewBox','0 0 '.$w[1].' '.$h[1]);
 }
 if(!preg_match('/\A *(-?[0-9.e+]+)[ ,]+(-?[0-9.e+]+)[ ,]+([0-9.e+]+)[ ,]+([0-9.e+]+) *\z/i',
  trim(preg_replace('/\s+/',' ',$root->getAttribute('viewBox'))),$box)||
  !is_numeric($box[1])||!is_numeric($box[2])||!is_numeric($box[3])||!is_numeric($box[4])||
  min((float)$box[3],(float)$box[4])<=0||!is_finite((float)$box[3])||!is_finite((float)$box[4]))
  throw new DomainException('Il viewBox del logo SVG non è valido.');
 $logo=$safe->saveXML($root);
 if(!$logo||strlen($logo)>2_000_000)throw new DomainException('Il logo SVG supera 2 MB.');
 return $logo;
}

function copySvgLogoNode(DOMDocument $document,DOMElement $from,int $depth=0): DOMElement {
 $elements=['svg','g','defs','path','rect','circle','ellipse','line','polyline','polygon','text','tspan',
  'title','desc','linearGradient','radialGradient','stop','clipPath','mask','pattern','symbol','use'];
 $attributes=['id','x','y','x1','y1','x2','y2','cx','cy','r','rx','ry','fx','fy','fr','width','height',
  'viewBox','preserveAspectRatio','d','points','dx','dy','rotate','transform','gradientTransform','gradientUnits',
  'spreadMethod','offset','clipPathUnits','maskUnits','maskContentUnits','patternTransform','patternUnits','patternContentUnits'];
 $presentation=['fill','fill-opacity','fill-rule','opacity','color','stroke','stroke-width','stroke-opacity',
  'stroke-dasharray','stroke-dashoffset','stroke-linecap','stroke-linejoin','stroke-miterlimit','clip-path',
  'clip-rule','mask','stop-color','stop-opacity','font-size','font-weight','font-family','font-style',
  'text-anchor','dominant-baseline','letter-spacing','display','visibility','vector-effect','paint-order'];
 if($depth>48||$from->namespaceURI!=='http://www.w3.org/2000/svg'||!in_array($from->localName,$elements,true))
  throw new DomainException('Il logo SVG contiene elementi non adatti a un’immagine statica.');
 $target=$document->createElementNS('http://www.w3.org/2000/svg',$from->localName);
 foreach($from->attributes as $attr){
  $name=$attr->localName;$value=trim($attr->value);
  if(preg_match('/^on/i',$name))throw new DomainException('Il logo SVG contiene script.');
  if($name==='href'&&in_array($from->localName,['use','linearGradient','radialGradient','pattern'],true)){
   if(!preg_match('/\A#[a-zA-Z0-9_.:-]+\z/',$value))throw new DomainException('Il logo SVG contiene risorse esterne.');
   $target->setAttribute('href',$value);
  }elseif(!$attr->namespaceURI&&in_array($name,$attributes,true))$target->setAttribute($name,$value);
  elseif(!$attr->namespaceURI&&in_array($name,$presentation,true))setSvgLogoPresentation($target,$name,$value);
  elseif(!$attr->namespaceURI&&$name==='style'){
   foreach(explode(';',$value) as $declaration){
    [$property,$setting]=array_pad(explode(':',$declaration,2),2,'');
    if(in_array(trim($property),$presentation,true))setSvgLogoPresentation($target,trim($property),trim($setting));
   }
  }
 }
 foreach($from->childNodes as $child){
  if($child instanceof DOMElement&&$child->localName!=='metadata')
   $target->appendChild(copySvgLogoNode($document,$child,$depth+1));
  elseif($child instanceof DOMText&&in_array($from->localName,['text','tspan','title','desc'],true))
   $target->appendChild($document->createTextNode($child->nodeValue));
 }
 return $target;
}

function setSvgLogoPresentation(DOMElement $element,string $name,string $value): void {
 if(preg_match('/\Aurl\(\s*["\']?#[a-z0-9_.:-]+["\']?\s*\)\z/i',$value)||preg_match('/\A[\p{L}\p{N}\s#.%,"\'+()\-]+\z/u',$value)&&!preg_match('/url|expression/i',$value)){
  $element->setAttribute($name,$value);
 }else throw new DomainException('Il logo SVG contiene una proprietà grafica non supportata.');
}

function outputBrandImage(string|false $content): never {
 if(is_string($content)&&str_starts_with($content,'<svg xmlns="http://www.w3.org/2000/svg"')){
  header("Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'");
  header('Content-Type: image/svg+xml');
  header('Content-Length: '.strlen($content));
  echo $content;
  exit;
 }
 outputPortalImage($content);
}

function saveBrandImage(string $content,string $path): void {
 $temporary=tempnam(STORAGE,'logo-');
 if(!$temporary)throw new DomainException('La cartella storage deve essere scrivibile.');
 try{
  if(file_put_contents($temporary,$content)!==strlen($content)||!chmod($temporary,0600)||!rename($temporary,$path))
   throw new DomainException('Impossibile salvare il logo.');
 }finally{if(is_file($temporary))unlink($temporary);}
}
