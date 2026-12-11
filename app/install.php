<?php
declare(strict_types=1);
defined('AMV') || exit;
function setupPostTooLarge(): bool {
 $limit=ini_parse_quantity((string)ini_get('post_max_size'));
 $length=(string)($_SERVER['CONTENT_LENGTH']??'');
 return $limit>0&&ctype_digit($length)&&$length>$limit;
}

function setupWrite(array $c,string $target=STATE): void {
 $tmp=tempnam(STORAGE,'state-');
 if($tmp===false)throw new DomainException('La cartella storage deve essere scrivibile da PHP.');
 // tempnam creates mode 0600. Write a PHP file that refuses direct HTTP execution.
 $tmpPhp=$tmp.'.php';
 if(!rename($tmp,$tmpPhp)) { @unlink($tmp);throw new DomainException('Impossibile salvare la configurazione.'); }
 try{
  $contents="<?php\ndefined('AMV') || exit;\nreturn ".var_export($c,true).";\n";
  if(file_put_contents($tmpPhp,$contents)!==strlen($contents)||!rename($tmpPhp,$target))
   throw new DomainException('Impossibile salvare la configurazione.');
  if(function_exists('opcache_invalidate'))opcache_invalidate($target,true);
 }finally{if(is_file($tmpPhp))unlink($tmpPhp);}
}
function initialize(): never {
 global $cfg,$db;
 $installerKey=getenv('EVENTIZER_INSTALLER_KEY',true);
 if($installerKey===false||!preg_match('/\A[0-9a-f]{64}\z/',$installerKey))
  error(503,'Installazione non disponibile: configura la chiave sul server.');
 $message='';
 if($_SERVER['REQUEST_METHOD']==='POST'){
  $key=$_POST['key']??null;
  if(!is_string($key)||!hash_equals($installerKey,$key))error(403,'Chiave di installazione non valida.');
  if(!extension_loaded('pdo_pgsql'))error(503,'Abilita PDO PostgreSQL sul server applicativo.');
  $lock=@fopen(STORAGE.'/install.lock.php','c+b');
  if(!$lock)error(503,'Rendi scrivibile la cartella storage per l’utente di PHP.');
  if(!flock($lock,LOCK_EX|LOCK_NB)){
   fclose($lock);
   error(409,'Un’installazione è già in corso. Attendi che termini e ricarica la pagina.');
  }
  $phase='Verifica della configurazione';
  try{
   clearstatcache(true,STATE);
   $cfg=is_file(STATE)?require STATE:null;
   if(($cfg['complete']??false))amvRedirect('admin-login');
   if(!$cfg){
    $restore=($_POST['restore']??null)==='1';
    $upload=$_FILES['backup_archive']??null;
    if(!$restore&&is_file(RESTORE_INTENT))
     throw new DomainException('C’è un tentativo di ripristino da verificare. Usa Ripristina da backup per continuare.');
    if($restore&&(($upload['error']??null)!==UPLOAD_ERR_OK||!is_string($upload['tmp_name']??null)||!is_uploaded_file($upload['tmp_name'])))
     throw new DomainException('Carica l’archivio .zip.age. Controlla i limiti di caricamento di PHP e del server web.');
    if(!$restore&&($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE)
     throw new DomainException('Seleziona Ripristina da backup per usare l’archivio caricato.');
    $c=['site'=>field('site',120),'host'=>field('host',253),'port'=>field('port',5),'name'=>field('name',63),
     'user'=>field('user',63),'password'=>inputPassword('dbpass',1024),'tls'=>field('tls',20),'ca'=>field('ca',512),
     'secret'=>bin2hex(random_bytes(32)),'complete'=>false];
    if(!$c['site'] || !preg_match('/\A[a-z0-9.:-]+\z/i',$c['host']) ||
       !ctype_digit($c['port']) || (int)$c['port']<1 || (int)$c['port']>65535 ||
       !preg_match('/\A[a-z][a-z0-9_]{0,62}\z/',$c['name']) ||
       !preg_match('/\A[a-z][a-z0-9_]{0,62}\z/',$c['user']) ||
       !in_array($c['tls'],['verify-full','require','disable'],true) ||
       ($c['ca']!=='' && (!preg_match('~\A/[a-zA-Z0-9_./ -]+\z~',$c['ca']) || !is_readable($c['ca']))))
      throw new DomainException('Controlla host, porta, identificativi PostgreSQL e percorso della CA.');
    $phase='Connessione al database del portale';
    try{$db=db($c);}
    catch(PDOException $exception){
     // Some PDO builds report a generic connection SQLSTATE for an absent database.
     if(!in_array(setupSqlState($exception),['3D000','08006'],true)||setupFailureReason($exception)!==null)
      throw $exception;
     $phase='Connessione al database di servizio postgres';
     $boot=field('boot_user',63);
     $bootPass=inputPassword('boot_password',1024);
     $maintenance=db($c,'postgres',$boot!==''?$boot:null,$boot!==''?$bootPass:null);
     limitSetupQueries($maintenance);
     $found=$maintenance->prepare('SELECT 1 FROM pg_database WHERE datname=?');
     $found->execute([$c['name']]);
     if($found->fetchColumn()){
      $phase='Connessione al database esistente del portale';
      throw $exception;
     }
     $phase='Creazione del database';
     try{$maintenance->exec('CREATE DATABASE "'.$c['name'].'" OWNER "'.$c['user'].'"');}
     catch(PDOException $e){if($e->getCode()!=='42P04')throw $e;}
     $phase='Connessione al database appena creato';
     $db=db($c);
    }
    if($db->query('SELECT current_database()')->fetchColumn()!==$c['name'])
     throw new DomainException('Il server non ha aperto il database selezionato.');
    limitSetupQueries($db);
    if($restore){
     $phase='Ripristino del backup';
     restoreFullBackup($upload['tmp_name'],$c);
     flash('Ripristino completato. Accedi con l’account amministratore del backup. L’invio email è disattivato.');
     amvRedirect('admin-login');
    }
    $phase='Creazione dello schema e delle tabelle';
    atomic(function() use ($db){
     $db->exec('SELECT pg_advisory_xact_lock(68170425)');
     $db->exec(require __DIR__.'/schema.php');
    });
    setupWrite($c);
    amvRedirect('setup');
   }
   $hash=makePassword('password');$name=field('fullname',100);$email=email();
   if($name==='')throw new DomainException('Inserisci il nome dell’amministratore.');
   $phase='Connessione per la creazione dell’amministratore';
   $db=db($cfg);$db->exec('SET search_path TO amv_web, pg_catalog');
   limitSetupQueries($db);
   $phase='Aggiornamento dello schema del portale';
   migratePortalSchema();
   $phase='Creazione dell’amministratore';
   atomic(function() use($name,$email,$hash){
    query('SELECT pg_advisory_xact_lock(68170425)');
    if(!one('SELECT id FROM users WHERE admin AND active LIMIT 1')){
     query('INSERT INTO users(name,email,password_hash,admin) VALUES(?,?,?,true)',[$name,$email,$hash]);
     syncAdminEventRegistrations();
    }
   });
   $cfg['complete']=true;setupWrite($cfg);
   flash('Installazione completata. Accedi con il tuo account amministratore.');
   amvRedirect('admin-login');
  }catch(DomainException $ex){$message=$ex->getMessage();}
  catch(PDOException $ex){
   $state=setupSqlState($ex);
   $code=preg_match('/\A[0-9A-Z]{5}\z/',$state)?$state:'sconosciuto';
   $reason=setupFailureReason($ex)??'PostgreSQL non ha completato l’operazione. Controlla i log del database per questo tentativo.';
   $message=$phase.'. '.$reason.' SQLSTATE '.$code.'.';
   error_log('AMV installazione. '.$message);
  }
  finally{flock($lock,LOCK_UN);fclose($lock);}
 }
 $step=is_array($cfg)?2:1;
 $body=heading('Installa il portale','Passo '.$step.' di 2').'<section class="surface setup">'.
  ($message?'<p role=alert class=alert>'.h($message).'</p>':'').
  '<h2>'.($step===1?'Collega PostgreSQL':'Crea l’amministratore').'</h2>'.
  ($step===1?'<form method=post enctype="multipart/form-data" action="'.h(url('setup')).'">'.csrf():post('setup')).
  in('Chiave di installazione','key','','password');
 if($step===1){
  $pendingRestore=is_file(RESTORE_INTENT);
  $submitted=static function(string $name,int $limit,string $default=''): string {
   $value=$_POST[$name]??null;
   return is_string($value)&&strlen($value)<=$limit?$value:$default;
  };
  $tls=$submitted('tls',20,'verify-full');
  $bootUser=$submitted('boot_user',63);
  if($pendingRestore)$body.='<p role=alert class=alert>Ripristino precedente da verificare. Se il database è già stato importato, ripeti con lo stesso database e archivio per completare l’installazione.</p>';
  $body.=in('Nome portale','site',$submitted('site',120,PRODUCT_NAME)).'<div class=split>'.
   in('Host PostgreSQL','host',$submitted('host',253)).in('Porta','port',$submitted('port',5,'5432'),'number').'</div>'.
   '<div class=split>'.in('Nome del database','name',$submitted('name',63,'amv_portale')).
   in('Utente PostgreSQL','user',$submitted('user',63,'amv_app')).'</div>'.
   in('Password PostgreSQL','dbpass','','password').'<label>Connessione PostgreSQL<select name=tls>'.
   '<option value=verify-full>Verifica certificato e nome</option>'.
   '<option value=require'.($tls==='require'?' selected':'').'>TLS richiesto, ambiente di prova</option>'.
   '<option value=disable'.($tls==='disable'?' selected':'').'>Senza TLS, solo test locale</option></select></label>'.
   in('Percorso CA sul server applicativo','ca',$submitted('ca',512),'text',false).
   '<details'.($bootUser!==''?' open':'').'><summary>Credenziali temporanee per creare il database</summary>'.
    in('Utente di installazione','boot_user',$bootUser,'text',false).in('Password temporanea','boot_password','','password',false).
   '<p>Se il database esiste già, lascia vuoti questi campi. Le credenziali temporanee non vengono salvate.</p></details>'.
   '<details'.($pendingRestore||!empty($_POST['restore'])?' open':'').'><summary>Ripristino da backup</summary>'.
   '<p>Usa un archivio Eventizer attendibile e un database vuoto. Le credenziali PostgreSQL sono quelle inserite sopra. Accederai con l’amministratore del backup.</p>'.
   check('Ripristina da backup','restore',$pendingRestore||($_POST['restore']??null)==='1').
   '<label>Archivio Eventizer (.zip.age)<input type=file name=backup_archive accept=".age"></label>';
  $missing=backupDependencies(true);
  if($missing)$body.='<p class=muted>'.h(implode(' ',$missing)).'</p>';
  $body.='</details>'.button('Continua');
 }else $body.=in('Nome','fullname').in('Email','email','','email').newPasswordInput('Password').button('Crea amministratore');
 page('Installazione',$body.'</form></section>');exit;
}

function limitSetupQueries(PDO $connection): void {
 $connection->exec("SET lock_timeout = '4s'");
 $connection->exec("SET statement_timeout = '10s'");
}

function setupSqlState(PDOException $exception): string {
 return (string)($exception->errorInfo[0]??$exception->getCode());
}

function setupFailureReason(PDOException $exception): ?string {
 $state=setupSqlState($exception);
 $detail=strtolower($exception->getMessage());
 return match(true){
  $state==='42501'=>'Il ruolo non dispone dei permessi richiesti in questa fase.',
  $state==='28P01'||str_contains($detail,'password authentication failed')=>
   'PostgreSQL ha rifiutato la password per il ruolo di questa fase.',
  str_contains($detail,'no pg_hba.conf entry')=>'Manca una regola corrispondente in pg_hba.conf.',
  str_contains($detail,'server does not support ssl')=>'Il server PostgreSQL non offre TLS nella modalità richiesta.',
  str_contains($detail,'certificate')||str_contains($detail,'ssl error')=>'La verifica TLS è fallita. Controlla modalità, CA e nome del server.',
  str_contains($detail,'connection refused')=>'La porta TCP ha rifiutato la connessione. Verifica che PostgreSQL ascolti su host e porta indicati.',
  str_contains($detail,'permission denied')=>'Il sistema operativo ha negato l’accesso. Su Red Hat verifica gli eventi SELinux di PHP-FPM.',
  str_contains($detail,'timeout expired')||str_contains($detail,'connection timed out')=>'PostgreSQL non ha risposto entro il tempo di connessione.',
  in_array($state,['55P03','57014'],true)=>'L’operazione è scaduta mentre PostgreSQL stava elaborando la richiesta o attendeva un blocco.',
  default=>null,
 };
}
