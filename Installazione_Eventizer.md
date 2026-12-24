# Eventizer | Installazione e aggiornamento

Eventizer è il portale di gestione eventi. L’indirizzo di produzione previsto è [eventizer.it](https://eventizer.it).

Per installare da zero, pubblica i file della stessa revisione e completa [entrambi i passaggi del wizard](README.md#2-completa-il-wizard). Il wizard porta il database alla versione di schema della revisione in uso; prosegui con le verifiche del README prima di aprire il portale al pubblico. Per conservare eventi e iscrizioni di un portale esistente, ripristina invece il [backup](README.md#aggiornamenti-e-backup).

## Aggiorna il portale esistente

Esegui il [backup](README.md#aggiornamenti-e-backup) e sospendi i worker. Aggiorna `index.php`, `app/` e `assets/` dalla stessa revisione, conservando `storage/` e le regole del server web. Prima di riaprire il portale e riattivare i cron, esegui `php app/migrate.php` con lo stesso utente di PHP-FPM. Il ruolo PostgreSQL deve poter modificare le tabelle. Se il comando termina con codice diverso da `0`, mantieni la manutenzione attiva e controlla l’errore in standard error. Per provare la procedura, ripristina un dump della versione precedente in un database separato con gli invii disattivati.

Se pubblichi da un clone separato, usa l'[esempio di deploy con `rsync`](README.md#aggiornare-uninstallazione-esistente) per impostare i permessi a destinazione e verificare che PHP-FPM legga il codice prima della migrazione.

Sulla copia, verifica che `php app/migrate.php` segnali lo schema aggiornato alla prima esecuzione e già aggiornato alla seconda. Prima di riaprire al pubblico, controlla che il portale non restituisca più 503 e che `php app/mail-worker.php` e `php app/agenda-worker.php` terminino con codice `0`. Per il worker email, verifica inoltre che **Amministrazione → Comunicazioni → Servizio email** riporti un passaggio recente.

Nel passaggio allo schema 6, i messaggi storici illeggibili vengono segnalati nel log e lasciati invariati, senza collegamento all’evento. Gli altri messaggi continuano a essere elaborati dalla migrazione.

## Configura il backup completo

1. Installa i client PostgreSQL (`pg_dump` della stessa major del server sorgente, o più recente), `age` e l'estensione PHP `zip`. Abilita `proc_open`. `pg_dump` e `age` devono essere nel `PATH` sia di PHP-FPM sia del worker CLI. Usa lo stesso utente di servizio e non esporre `storage/` via HTTP.
2. Su una macchina fidata genera una coppia di chiavi con `age-keygen -o /percorso/riservato/eventizer.agekey`. Conserva il file privato separato dai backup. Imposta solo la chiave **pubblica** `age1…` come `EVENTIZER_BACKUP_RECIPIENT` nell'ambiente del pool PHP-FPM e del worker (per FPM, `env[EVENTIZER_BACKUP_RECIPIENT] = "age1…"`). Ricarica PHP-FPM.
3. Esegui `php /var/www/eventizer/app/backup-worker.php` con l'utente di PHP-FPM, poi pianificalo ogni minuto. Esempio per `/etc/cron.d/eventizer` (sostituisci chiave, utente e percorsi):

   ```cron
   PATH=/usr/bin:/bin
   EVENTIZER_BACKUP_RECIPIENT=age1…
   * * * * * www-data /usr/bin/php /var/www/eventizer/app/backup-worker.php
   ```

4. Vai in **Amministrazione → Backup → Crea backup completo**. Il worker prepara un solo lavoro alla volta. Se il lavoro resta **In coda**, verifica il cron, l'ambiente del worker e il suo standard error. Scarica l'archivio quando è **Pronto** e copialo in una destinazione riservata. I file in `storage/backups/` non scadono automaticamente: pianifica spazio e rimuovi solo gli archivi cifrati già trasferiti e ormai fuori dal periodo di conservazione.

Il pacchetto contiene un dump custom dello schema `amv_web`, impostazioni locali (compresi segreto, configurazione email e Wallet) e le immagini in `storage/`, incluse le testate compatte. Il manifest registra lo SHA-256 di ogni voce tranne il manifest stesso e la revisione applicativa quando disponibile (da `EVENTIZER_REVISION` nell'ambiente del worker o dai metadati di `git archive`). Non include ruoli PostgreSQL, codice, file di chiavi esterni, configurazione del server web, vecchi backup o dati della coda di backup. Il dump è coerente a livello PostgreSQL; per allinearlo anche ai file, evita modifiche al portale e sospendi gli altri worker durante la finestra di backup. Riserva spazio anche per dump, copie temporanee degli asset e ZIP. `pg_dump` e `age` hanno ciascuno un limite di 15 minuti; oltre il limite il lavoro passa a **Errore**.

## Ripristina un backup completo

1. Prepara un'installazione nuova e riservata, con lo schema applicativo assente e senza asset o configurazioni del portale nello `storage/`. Usa una versione di Eventizer che supporti lo schema dell'archivio. Come per l'installazione normale, abilita HTTPS e imposta `EVENTIZER_INSTALLER_KEY`. Il ruolo PostgreSQL di destinazione deve poter creare lo schema, senza essere superutente. Usa `pg_restore` compatibile con il dump e una versione PostgreSQL di destinazione compatibile con la sorgente.
2. In PHP-FPM abilita `zip` e `proc_open`, rendi disponibili `pg_restore`, `psql` e `age` nel `PATH` e imposta `env[EVENTIZER_BACKUP_IDENTITY] = "/percorso/riservato/eventizer.agekey"` per la chiave privata corrispondente. Non metterla nella directory pubblica. Il wizard usa una sola richiesta PHP-FPM: `age`, `pg_restore` e `psql` hanno ciascuno un limite di 5 minuti. Adegua `upload_max_filesize`, `post_max_size` (maggiore del limite del file), i timeout di PHP-FPM e del proxy/server web all'intera richiesta e lo spazio per upload, ZIP, dump, script SQL temporaneo e database. Usa solo archivi prodotti da un'istanza fidata: un dump PostgreSQL può contenere istruzioni eseguibili dal ruolo di destinazione.
3. Al primo passo del wizard, inserisci **nome del portale e connessione PostgreSQL di destinazione**, inclusi TLS e CA. Apri **Ripristino da backup**, seleziona **Ripristina da backup**, carica il `.zip.age` e premi **Continua**. Il wizard verifica i checksum prima di importare i dati (gli archivi in formato 1 restano leggibili, ma non hanno checksum individuali). Schema e amministratore attivo vengono verificati nella transazione d'importazione: se la verifica fallisce, correggi la causa e riprova, senza cancellare lo schema.
4. Se il wizard indica **Database importato, installazione incompleta**, risolvi la causa indicata e ricarica lo stesso `.zip.age` con lo stesso host, porta e database. Il wizard riprende senza sovrascrivere lo schema o i file già pubblicati. Se la richiesta è stata interrotta, segui lo stesso percorso: non eliminare `storage/restore-intent.php` né i file già pubblicati. Solo dopo aver verificato che nessun ripristino è in corso, puoi rimuovere eventuali directory temporanee `storage/restore-<identificativo>` rimaste. Per abbandonare il ripristino e cambiare destinazione, verifica lo stato del database precedente e riparti da una nuova istanza con storage vuoto. Rimuovi chiave d'installazione, variabile d'identità e copia della chiave privata dal server al termine.
5. Accedi con l'account amministratore dell'archivio. Il wizard mantiene il segreto applicativo ma non riusa le credenziali PostgreSQL sorgenti. Prima di aprire l'istanza, verifica login, eventi, immagini, QR e link pubblici. Aggiorna URL pubblico e integrazioni per la nuova sede. La posta viene ripristinata **disattivata**; in produzione verifica URL, credenziali, destinatari e invii rimasti in coda prima di riattivarla. Wallet non è attivo: se serve, verifica origini e percorsi delle chiavi esterne in `storage/wallet-restore.php` prima di rinominarlo in `wallet.php`. Su una copia di test con dati reali, limita l'accesso, lascia gli invii spenti e non avviare i worker di integrazione finché non sono isolati dai servizi di produzione.

Se il wizard ripropone il modulo dopo un errore, i dati di connessione non segreti restano compilati; reinserisci la chiave di installazione e le password e seleziona di nuovo l’archivio. Se invece PHP rifiuta l’intero modulo perché supera `post_max_size`, correggi il limite e usa il link **Installazione** nella pagina di errore per ripartire senza reinviare la richiesta.

Per un backup manuale di una release precedente, ripristina insieme il dump e lo `storage/` originale, adatta `storage/config.php` al database di destinazione mantenendo il segreto applicativo, disattiva gli invii e applica le migrazioni prima di aprire il portale.

## Cosa caricare

1. Clona il repository privato con un account autorizzato. Segui la [procedura del README](README.md#1-pubblica-i-file-e-configura-il-server-web) per copiare `index.php`, `app/`, `assets/` e `storage/`, inclusi i file di protezione nascosti. Usa la radice del sito o una sottocartella dedicata, per esempio `/eventi-test/`.
2. Configura HTTPS, riscrittura degli URL e protezione di `app/` e `storage/`. Genera la chiave per questa installazione come descritto nel [wizard](README.md#2-completa-il-wizard); non copiarla nella directory pubblica.
3. Apri l’indirizzo HTTPS del portale. Puoi usare anche `index.php?r=setup` nella stessa directory.

Il pacchetto contiene PHP, stili e script. La configurazione e le tabelle sono generate dal browser. Composer, Node e procedure di importazione SQL manuali non servono sul server.

## Server applicativo e indirizzi del portale

- PHP 8.3 o 8.4 con `PDO PostgreSQL` (`pdo_pgsql`), sessioni PHP, `DOM` e `mbstring` per l’editor, `cURL` per le integrazioni HTTPS e `OpenSSL` per la 2FA amministrativa, il servizio email e OIDC. Su Ubuntu 24.04 con PHP di sistema i pacchetti comprendono `php-fpm`, `php-pgsql` e `php-curl`.
- Su Red Hat Enterprise Linux con PHP dai repository standard, installa il driver con `sudo dnf install -y php-pgsql php-xml php-mbstring`, poi ricarica PHP-FPM con `sudo systemctl reload php-fpm`. Verifica il modulo con `sudo /usr/sbin/php-fpm -m | grep -x pdo_pgsql`. Se sono installate più versioni, usa il pacchetto e il servizio della versione che serve il portale.
- Il server web deve servire PHP e indicare a PHP che la richiesta è HTTPS. Su Nginx, verifica che il blocco FastCGI passi `HTTPS` (per esempio con `fastcgi_param HTTPS $https;` se il parametro non è già incluso).
- Le sessioni dei partecipanti durano 12 ore di inattività. Eventizer imposta almeno `43200` secondi per `session.gc_maxlifetime` durante le proprie richieste. Configura lo stesso minimo nel PHP che serve il portale e nell'eventuale pulizia esterna delle sessioni o TTL del gestore (ad esempio Redis). Se la directory delle sessioni è condivisa con applicazioni che usano una durata inferiore, assegna a Eventizer un `session.save_path` dedicato nel pool PHP-FPM, fuori dalla radice web. Cambiare directory disconnette le sessioni già aperte.
- La cartella `storage/` deve essere scrivibile dall’utente di PHP-FPM. Limita la scrittura a quella cartella. Per copertine fino a 4 MB, adegua i limiti di caricamento di PHP e del server web se sono inferiori.
- La VM applicativa deve raggiungere PostgreSQL su TCP 5432 e può effettuare richieste HTTPS in uscita alle due integrazioni. Per lo scanner da smartphone serve un certificato web riconosciuto dal dispositivo e il permesso per la fotocamera. La funzione **Scansiona QR** accetta anche un lettore 2D configurato come tastiera e il codice inserito manualmente.
- Per ottimizzare copertine, immagini social e testate abilita PHP GD con JPEG, PNG e WebP sia in PHP-FPM sia nella CLI (`php-gd` nei repository standard). Per rispettare l’orientamento dei JPEG da fotocamera abilita anche EXIF. Senza GD il caricamento resta disponibile, ma il file non viene ottimizzato.

### Accesso partecipanti con OpenID Connect

L’accesso email resta disponibile. OIDC usa Authorization Code con PKCE S256, il client PHP bloccato in `app/third-party/oidc/composer.lock` e chiavi pubbliche JWKS memorizzate per dieci minuti nel database. L’installazione distribuisce già `app/third-party/oidc/vendor/`; Composer non va eseguito sul server. PHP-FPM deve avere `curl`, `openssl` e `pdo_pgsql`. L’aggiornamento dello schema dalla versione 25 alla 26 crea identità e interruttori disattivati; eseguilo solo sulla copia di staging durante la verifica.

1. Registra applicazioni distinte per produzione e staging e usa solo i redirect HTTPS esatti. Per il dominio radice:

   | Provider | Callback |
   | --- | --- |
   | Microsoft Entra | `https://eventizer.it/accedi/social/microsoft/callback` |
   | Google | `https://eventizer.it/accedi/social/google/callback` |
   | LinkedIn | `https://eventizer.it/accedi/social/linkedin/callback` |

   Per Microsoft configura account aziendali/scolastici di qualsiasi organizzazione più account personali Microsoft (endpoint v2 `common`). In Google completa branding, audience e domini autorizzati richiesti dal progetto. In LinkedIn richiedi **Sign In with LinkedIn using OpenID Connect**. L’applicazione usa solo `openid profile email`: non richiede permessi aggiuntivi per Graph, contatti, directory, posta o refresh token.

   Per suggerire nome e cognome al primo accesso, se l'ID token non li contiene entrambi Eventizer consulta l'endpoint UserInfo del provider usando gli scope già richiesti. Occorre consentire HTTPS in uscita verso `graph.microsoft.com` per Microsoft, `openidconnect.googleapis.com` per Google e `api.linkedin.com` per LinkedIn. Se UserInfo non è disponibile o non corrisponde al soggetto autenticato, la registrazione resta disponibile e i campi mancanti vanno compilati manualmente; l'evento è registrato nel log PHP senza dati personali.

2. Copia `app/participant-oidc-config.example.php` fuori dal repository, dalla document root e da `storage/`, per esempio in `/etc/eventizer/oidc.php`. Inserisci l’origine pubblica HTTPS senza slash finale, gli ID client e i segreti. Imposta proprietario `root:www-data`, permessi `0640` e directory leggibile/attraversabile dal pool (`0750`); adatta il gruppo al server. Non includere il file in backup applicativi, repository o strumenti di supporto. Per un portale in sottocartella includi il prefisso nell’origine, ad esempio `https://eventizer.it/eventi`.

   ```php
   <?php
   return [
    'public_base_url'=>'https://eventizer.it',
    'providers'=>[
     'microsoft'=>['client_id'=>'ID_CLIENT_MICROSOFT','client_secret'=>'SEGRETO_MICROSOFT'],
     'google'=>['client_id'=>'ID_CLIENT_GOOGLE','client_secret'=>'SEGRETO_GOOGLE'],
     'linkedin'=>[
      'client_id'=>'ID_CLIENT_LINKEDIN','client_secret'=>'SEGRETO_LINKEDIN',
      'pkce_s256_enabled'=>false,
     ],
    ],
   ];
   ```

   Nel pool PHP-FPM imposta le variabili in modo esplicito, senza allargare l’accesso all’intero ambiente:

   ```ini
   env[EVENTIZER_OIDC_CONFIG_FILE] = /etc/eventizer/oidc.php
   env[EVENTIZER_OIDC_DISABLE] = 1
   ```

   Ricarica PHP-FPM e verifica che la pagina non mostri provider attivi. Per abilitare l’accesso, rimuovi `EVENTIZER_OIDC_DISABLE` (oppure impostalo a `0`) e ricarica PHP-FPM; la variabile `1` è il blocco di emergenza che prevale sulle impostazioni amministrative.

3. Esegui lo schema 26 soltanto su un database isolato o staging, poi accedi come amministratore globale con MFA. In **Amministrazione → Autenticazione** abilita prima il servizio globale e i soli provider provati. Per un pilot lascia **Nuove registrazioni** disattivate: i nuovi profili social restano chiusi, mentre un account Eventizer esistente senza provider può collegarne uno durante l'accesso. Quando un’identità OIDC non ancora collegata presenta l’email principale di un profilo esistente, Eventizer propone il collegamento e richiede il normale codice email prima di associare l’identità; il claim email da solo non dà accesso al profilo. Ogni profilo può ricevere al massimo un provider social; le associazioni multiple preesistenti restano invariate e utilizzabili. Non sono disponibili collegamento o scollegamento autonomi dal profilo. L'accesso email resta disponibile. Dopo i controlli del pilot abilita separatamente le nuove registrazioni. L’attivazione del collegamento è globale per provider, non c’è in questa versione una allowlist per singolo partecipante.

4. Completa prima in staging i test di callback, cookie `SameSite=Lax`, annullamento, rientro a un evento, login ripetuto e rotazione chiavi. Le callback non usano host inoltrati dal browser e non accettano redirect liberi. Il profilo principale conserva email, preferenze, iscrizioni e QR; un indirizzo provider modificato o assente passa dal normale OTP. Se il provider non è collegato, non viene associato automaticamente in base all’email. Le registrazioni social accettano l’email provider invariata anche senza `email_verified`: è una decisione applicativa, non una prova del controllo della casella.

   Google pubblica PKCE S256 nel discovery OIDC e Microsoft usa S256 in Authorization Code; per questi due il client lo richiede anche quando il discovery Microsoft non elenca il campo. Il discovery LinkedIn esaminato non pubblica `code_challenge_methods_supported`: il provider resta disattivato finché non hai verificato S256 con un’app di staging. Solo dopo tale prova imposta `pkce_s256_enabled` a `true` nel file protetto; non usare un downgrade a `plain`.

5. Per ruotare un segreto crea prima una nuova credenziale nell’app provider, sostituiscila atomicamente nel file protetto, ripristina i permessi, ricarica PHP-FPM e prova il flusso in staging. Revoca la credenziale precedente solo dopo la verifica. Se la configurazione manca o non è leggibile, il provider resta disabilitato. Per fermare subito tutti i provider imposta `EVENTIZER_OIDC_DISABLE=1` in PHP-FPM e ricarica il servizio; per una sola integrazione disattiva il provider dalla pagina amministrativa.

   I callback hanno `Cache-Control: no-store` e `Referrer-Policy: no-referrer`. Configura proxy, APM e CDN affinché non registrino query string, `code` o `state` e non memorizzino le tre callback o le rotte `/accedi/social/`; usa `$uri`, non `$request`/`$request_uri`, nel formato di access log Nginx dedicato, e disabilita caching/PWA per queste rotte. Eventizer non installa un service worker. Non aggiungere analytics alle callback. I log applicativi riportano solo provider e classe di errore, mai token o risposta grezza.

   Per il login Microsoft, Google e LinkedIn, la CSP delle sole pagine di accesso, registrazione, profilo, collegamento operativo e riconciliazione consente `https://login.microsoftonline.com`, `https://login.live.com`, `https://accounts.google.com` e `https://www.linkedin.com` in `form-action`: Chrome controlla anche il redirect esterno successivo al POST locale. Le altre pagine mantengono `form-action 'self'`. Eventuali CSP aggiunte dal server web o dal proxy devono essere compatibili: una seconda policy più restrittiva può continuare a bloccare il redirect. Il flusso completo va provato in Chrome.

   Se compare "Accesso con il provider non riuscito", cerca `AMV OIDC callback rejected` nel log PHP-FPM/Nginx. La diagnostica riporta `phase` (ad esempio `token_exchange`, `token_response`, `signature`, `claims`, `strict_claims`), `endpoint`, stato `http`, codice numerico `curl`, errore OAuth da elenco chiuso e al massimo cinque `provider_codes` numerici. Non contiene descrizioni del provider, URL completi, token, codici di autorizzazione, credenziali o dati del profilo. `http=0` indica che non e disponibile uno stato HTTP per l'ultima richiesta (ad esempio cache o errore di trasporto). Un errore nello scambio token non dimostra un difetto nella validazione issuer: controlla fase e codici prima di cambiare configurazione o controlli.

   Se un amministratore cambia l’email principale, i codici pendenti e i messaggi ordinari in coda (incluso il benvenuto) sono invalidati per il vecchio recapito. Gli avvisi di sicurezza già accodati per un collegamento o scollegamento restano invece destinati al precedente indirizzo, per informare il titolare del cambio di sicurezza; non vengono reindirizzati al nuovo recapito.

**Checklist di staging senza credenziali reali nei test automatici:** usa account di prova separati per Microsoft personale e aziendale, Gmail e Workspace, e un’app LinkedIn abilitata. Verifica consenso negato, annullamento, email mancante/modificata, OTP fallback, collegamento durante l'accesso e rifiuto di un secondo provider, account operativo/promosso, query string assente dai log, cache no-store, invio disattivato e disponibilità del QR senza posta. I test automatizzati usano firme RSA sintetiche e trasporto simulato; non dimostrano l’effettivo comportamento dei tenant, il PKCE LinkedIn, il proxy/CDN o Graph. Non abilitare LinkedIn in produzione prima della verifica manuale in staging.

**Scostamenti e impedimenti verificati:** il collaudo di account esistenti è gestito con il collegamento durante l'accesso e il blocco separato delle nuove registrazioni; non è disponibile una allowlist per singoli account pilota. LinkedIn rimane disattivato finché staging non conferma PKCE S256. Non sono state usate credenziali o account reali, quindi il callback effettivo dei provider, i log del reverse proxy/CDN e il comportamento tenant restano da verificare manualmente. Le suite PostgreSQL e PHP locali sono state eseguite su database temporanei; il test browser mobile non è stato eseguito perché Node.js/Playwright non sono disponibili, `backup-integration` non è stato eseguito perché mancano `age` e `age-keygen`, e la verifica Composer non è stata ripetuta perché `composer` non è installato nell’ambiente. La parte finale dei criteri originali ricevuti era troncata dopo il punto 11, quindi non è stato possibile verificare l’eventuale testo omesso.

### Accesso operativo con provider social

Gli amministratori senza un profilo partecipante verificato e collegato possono continuare a creare, riattivare e gestire eventi. Le loro iscrizioni automatiche restano in attesa; le iscrizioni già esistenti non vengono associate tramite email.

Lo schema 27 crea una relazione uno-a-uno tra gli ID del profilo partecipante e dell'utente operativo. Esegui `php app/migrate.php` prima della riapertura, dopo backup e prova su staging: la migrazione è rieseguibile e non crea collegamenti retroattivi per email. Non modificare direttamente i dati di produzione per creare associazioni. La corrispondenza dell'email individua soltanto un candidato: il collegamento richiede anche l'autenticazione recente con il provider e la MFA operativa preesistente. In caso di duplicati o collegamenti occupati interrompi e richiedi verifica assistita, senza fondere profili o trasferire ruoli.

Per una nuova promozione, un amministratore globale seleziona esplicitamente il profilo partecipante social in **Utenti e ruoli** e assegna il ruolo Admin, Organizer, Desk o Sponsor. Se esiste già un operatore non collegato, si applicano invece i controlli storici: la selezione per email non lo collega. Il partecipante accede con il provider associato; Admin e Organizer completano la 2FA locale Eventizer, configurandola al primo accesso se mai configurata. Fino alla conferma non possono accedere alle funzioni operative. Non è richiesta una password locale; se esiste già, resta valida. La sessione partecipante già aperta non acquisisce privilegi: è necessario un nuovo login.

Il login social di un profilo già associato resta disponibile anche se esiste un operatore con la stessa email e manca il collegamento operativo: non attribuisce ruoli. In caso di possibile collisione vengono mostrate solo le iscrizioni già legate all'ID del profilo; quelle legacy prive di ID restano in sospeso perché la sola email non ne dimostra la proprietà.

Un operatore storico senza collegamento può continuare ad accedere al profilo partecipante tramite il provider, senza ricevere ruoli. Se il candidato è univoco, non ci sono conflitti o revoche e dispone già della MFA operativa, Eventizer richiede una nuova autenticazione al provider quando necessaria e il codice MFA esistente, quindi collega i due ID. È possibile continuare come partecipante senza collegamento; se la verifica fallisce o viene saltata, l'eventuale destinazione di iscrizione viene conservata. Una proposta pendente per la stessa identità viene completata dal flusso automatico; quelle scadute non danno privilegi e quelle revocate o invalidate impediscono il collegamento automatico. Se la MFA non è mai stata configurata, il suo nuovo enrollment non prova il possesso dell'utenza storica: senza un collegamento verificato o un'altra prova indipendente il caso resta sospeso. Una MFA azzerata segue la procedura di riattivazione esistente.

#### Analisi dei collegamenti storici

Su una copia protetta del database, dopo backup verificato e aggiornamento del codice, esegui `php app/reconcile-staff-dry-run.php`. Il comando usa una transazione in sola lettura e produce JSON con conteggi e ID interni: `linked` (collegamenti validi), `automatic` (candidati alla verifica con provider recente e MFA esistente, **non** collegamenti già dimostrati), `manual` (candidati che richiedono ulteriori verifiche), `conflicts` (duplicati, collegamenti occupati o condizioni non valide) e `local_only` (nessun candidato social trovato per email, non prova dell'assenza di identità esterne). Proteggi il report come dato amministrativo. Il comando non crea collegamenti né aggiorna iscrizioni. La schermata **Seleziona account** mostra ID, provider, stato del profilo, ruoli, collegamento e presenza della MFA, senza segreti.

#### Riconciliazione assistita

1. Un amministratore globale attivo, diverso dall'operatore, apre **Utenti e ruoli → Seleziona account**, esamina profilo, identità social, operatore, ruoli e ambiti. Se gli indirizzi sono diversi può cercare esplicitamente l'ID operatore. Verifica l'assegnazione storica con il responsabile tramite un canale già noto, seleziona la coppia e l'identità esatta, registra il riferimento interno e conferma con un nuovo codice della propria MFA. Nome, email e ID non costituiscono prova. La proposta non concede privilegi; un operatore senza MFA preesistente non è ammissibile.
2. Il partecipante accede normalmente con l'identità scelta e apre **Esamina richiesta**. Rivede i ruoli, ripete l'accesso al provider e inserisce un codice della MFA operativa già esistente. Sono verificati provider, issuer e subject del token validato e un `auth_time` intero non precedente all'avvio meno 60 secondi né futuro oltre 60 secondi. Il codice MFA usato per completare il collegamento non viene richiesto nuovamente. Il login ordinario di un operatore già collegato continua a richiedere la MFA prevista dal ruolo, senza imporre `auth_time`.
3. La proposta scade dopo 24 ore ed è revocabile da un amministratore con MFA recente. Cambiamenti di identità, fattore, ruoli o ambiti, approvatore o collegamenti la invalidano; occorre una nuova verifica. Operazioni e invalidazioni sono registrate nell'audit. Un amministratore può anche revocare un collegamento verificato dalla gestione utenti.
4. Se l'autenticazione recente non è dimostrabile, la MFA manca o le evidenze sono insufficienti, non viene creato alcun collegamento: il login partecipante e le credenziali locali esistenti rimangono disponibili. Non usare l'email per attribuire ruoli o iscrizioni legacy prive di ID verificato. Le iscrizioni automatiche idonee vengono recuperate dopo il collegamento; eventuali conflitti rimangono da esaminare.

Lo schema 29 aggiunge una politica persistente per le revoche senza modificare le migrazioni distribuite. Le vecchie revoche registravano solo l'ID del collegamento eliminato: se ne esiste almeno una, non è possibile attribuirla con certezza e **tutti i nuovi collegamenti automatici e self-service restano bloccati**. I collegamenti già verificati continuano a funzionare e la riconciliazione assistita rimane disponibile per i casi ammissibili. Anche le nuove revoche bloccano l'automatismo per gli account interessati. Non cancellare l'audit o modificare la politica per aggirare il blocco.

Per aggiornare da schema 28, verifica backup e ripristino su una copia, distribuisci il codice, esegui `php app/migrate.php` prima della riapertura, poi il dry-run e il collaudo con provider reali. Non riconciliare in massa per email. Per il rollback sospendi le scritture e conserva un backup aggiornato: il codice schema 28 rifiuta lo schema 29, quindi **ripristinare soltanto il vecchio codice non funziona**. Serve una procedura di rollback compatibile provata su una copia, oppure il ripristino coordinato di codice e backup precedente con un piano verificato per conservare le modifiche successive. Il codice precedente può anche bloccare il login social e gli operatori senza password. Non modificare direttamente il numero di versione dello schema e non ripristinare il database attivo senza preservare registrazioni e modifiche successive.

Per un operatore storico, in alternativa al flusso automatico, accedi all'area operativa e apri **Accesso social operativo → Collega profilo**. Se il ruolo richiede MFA, reinserisci password e 2FA; per un ruolo senza obbligo MFA è richiesta una sessione operativa locale standard autenticata da non più di dieci minuti. In entrambi i casi ripeti l'accesso al provider già associato al profilo partecipante. Una sessione PIN o un cookie operativo ripristinato non costituisce questa prova. Il collegamento conserva entrambi gli ID, ruoli e storico. Se fallisce o segnala un conflitto, le credenziali locali restano disponibili; non creare collegamenti manuali o riprovare con un altro profilo senza verifica assistita. Un amministratore può revocare il collegamento dalla gestione utenti.

Al collegamento, Eventizer recupera le iscrizioni automatiche agli eventi non archiviati, non di prova e non conclusi. Se un'iscrizione pregressa non ha un'identità verificata, resta invariata e l'evento viene indicato in **Aree operative → Iscrizioni automatiche Staff** per una verifica assistita. Dopo la risoluzione, usa **Riprova iscrizioni automatiche**; l'operazione è ripetibile e non crea duplicati.

Il controllo di autenticazione recente richiede `prompt=login`, `max_age=0` e un `auth_time` valido nel token firmato. Prima del rilascio prova il collegamento storico con ogni provider e tipo di account effettivamente utilizzato: se il provider non restituisce un `auth_time` utilizzabile, il collegamento viene rifiutato e occorre mantenere l'accesso locale. Le prove simulate non verificano il comportamento reale dei provider. Verifica anche configurazione MFA, accesso diretto alle API, revoca e conservazione delle iscrizioni su staging.

**Stato del collaudo:** i test locali usano callback e token simulati; non è stato identificato uno staging per provare account reali Microsoft, Google e LinkedIn. Il collaudo operativo non è superato finché non riescono tutte e tre le prove reali. Non considerare una fusione del codice equivalente all'autorizzazione al rilascio. Se un provider non dimostra l'autenticazione recente richiesta, mantieni bloccati i nuovi collegamenti storici per quel provider e l'accesso locale disponibile.

Il callback accetta soltanto un `auth_time` intero non anteriore a 60 secondi prima dell'avvio del tentativo né successivo a 60 secondi dopo l'ora del server. Per Google il collegamento richiede esplicitamente il claim con il parametro `claims` descritto nella [documentazione ufficiale](https://developers.google.com/identity/openid-connect/reference); questa richiesta non aggiunge scope. La stessa pagina elenca `none`, `consent` e `select_account` per `prompt`, senza elencare `login`: il comportamento effettivo va verificato, senza rimuovere il controllo di recenza. [Microsoft](https://learn.microsoft.com/en-us/entra/identity-platform/v2-protocols-oidc) documenta `prompt=login`, mentre la [documentazione LinkedIn](https://learn.microsoft.com/en-us/linkedin/consumer/integrations/self-serve/sign-in-with-linkedin-v2) non elenca `auth_time` fra i claim supportati. Nessuno di questi riferimenti sostituisce una prova della configurazione effettiva in staging. Se la nuova autenticazione non è supportata o il claim è assente, malformato, troppo vecchio o futuro, non abilitare un collegamento alternativo sulla base di email, `iat`, ora del callback, prompt o MFA locale.

Nel log PHP, `AMV OIDC staff link` riporta esclusivamente provider, esito e motivo a elenco chiuso: `auth_time_missing`, `auth_time_invalid_type`, `auth_time_stale`, `auth_time_future`, `identity_mismatch`, `invalid_link_context`, `authorization_invalid_request`, `authorization_denied`, `authorization_error`, `authorization_code_invalid`, `provider_unavailable`, `token_validation_or_exchange` o `link_conflict_or_unavailable`. Un `invalid_request` non dimostra da solo che la nuova autenticazione non sia supportata: occorre accertarlo con il provider e la configurazione di staging, senza registrare token, parametri di callback o dati personali. I collegamenti già verificati per Admin e Organizer continuano a richiedere l'MFA locale; il login partecipante e quello operativo locale non dipendono da questo controllo di collegamento.

**Limite della verifica assistita:** la procedura approvata non sostituisce `auth_time` né autorizza una forzatura amministrativa. In caso di identità o profili già collegati, fermarsi senza fusioni o trasferimenti di privilegi. I nuovi collegamenti privi di `auth_time` valido restano bloccati anche dopo l'intervento umano.

### Apache su Red Hat

Crea il `.htaccess` alla radice del portale con le [regole del README](README.md#1-pubblica-i-file-e-configura-il-server-web). I file inclusi in `app/` e `storage/` bloccano invece l'accesso diretto a quelle directory. Verifica che `mod_rewrite` sia caricato con `sudo httpd -M | grep rewrite_module` e che la directory del portale permetta `AllowOverride FileInfo AuthConfig`. Se cambi la configurazione di Apache, esegui `sudo apachectl configtest && sudo systemctl reload httpd`.

Se conservi un `.htaccess` precedente con percorsi elencati uno per uno, inoltra anche `/testata/immagine` a `index.php` usando la regola specifica del README. Dopo l'aggiornamento carica un'immagine per il carosello e verifica che si apra dalla home pubblica.

### Nginx

Nel blocco del sito, lascia attivo il gestore PHP-FPM e aggiungi `try_files` alla sezione `location /` esistente. Blocca l’accesso diretto alle due directory indicate.

```nginx
location / { try_files $uri $uri/ /index.php?$query_string; }
location ^~ /storage/ { return 404; }
location ^~ /app/ { return 404; }
```

Per un’installazione sotto `/eventi-test/`, usa `location /eventi-test/` con fallback `/eventi-test/index.php?$query_string`. Usa lo stesso prefisso per i blocchi di protezione di `storage/` e `app/`. Verifica con `sudo nginx -t` e ricarica Nginx.

### Indirizzi da usare

| Area | Indirizzo |
|---|---|
| Home e catalogo | `/` e `/eventi` |
| Scheda pubblica | `/eventi/nome-evento` |
| Amministrazione | `/amministrazione` |
| Desk | `/desk/nome-evento` |
| Sponsor | `/sponsor/nome-evento` |
| Accesso per gli iscritti | `/accedi` |
| Registrazione di un account | `/accedi/registrati` |
| Eventi dell’iscritto | `/i-miei-eventi` |
| Profilo dell’iscritto | `/accedi/profilo` |

Usa lo stesso nome univoco nelle tre aree dell’evento. Lo trovi nella scheda evento in amministrazione. Se lo cambi, cambiano i link di quell’evento.

## Registrazione e passaggio a eventizer.it

Da **Iscriviti** il portale chiede prima l’email: chi ha già un account accede e poi risponde alle domande dell’evento; chi è nuovo compila insieme profilo e domande facoltative. Da **Accedi** nel menu si entra invece nel portale senza selezionare un evento. Le domande verranno mostrate solo al momento dell’iscrizione. Nome, cognome ed email sono obbligatori; azienda, ruolo e profilo LinkedIn sono facoltativi.

L’accesso da **Accedi** parte dall’indirizzo email. Admin e Organizer proseguono con password e Authenticator; gli altri con il codice inviato tramite Exchange Online. La barra principale segue l’utente nelle varie sezioni e mostra le voci **Desk**, **Sponsor** e **Admin** secondo i permessi. Ognuna delle tre aree ha anche un proprio menu. **Esci** chiude sia l’accesso al portale sia quello alle aree operative. Il PIN del desk continua ad aprire esclusivamente la postazione assegnata.

Quando pubblichi Eventizer alla radice di [eventizer.it](https://eventizer.it), configura il virtual host e un certificato HTTPS valido per `eventizer.it`. Imposta **Amministrazione → Comunicazioni → Limiti e link → Indirizzo pubblico HTTPS del portale** su `https://eventizer.it`. Per un’altra installazione usa il suo indirizzo pubblico effettivo, inclusa l’eventuale sottocartella. L’indirizzo serve anche per i link delle email di servizio, come quelli del biglietto e della lista d’attesa.

## Passo 1 — Collega PostgreSQL

| Campo | Valore per le VM di test |
|---|---|
| Host | `10.99.99.36` oppure il nome privato del server corrispondente al certificato |
| Porta | `5432` |
| Database | `amv_portale`, un database dedicato al nuovo portale |
| Utente PostgreSQL | `amv_app` se è il ruolo già predisposto per il test, oppure un ruolo dedicato |
| Password PostgreSQL | La password del ruolo applicativo |
| Connessione TLS | Per produzione, **Verifica certificato e nome**, con la CA disponibile sulla VM applicativa e hostname corrispondente al certificato. Se PostgreSQL di test offre già TLS con una CA di prova, puoi scegliere **TLS richiesto, ambiente di prova** |
| Chiave di installazione | La chiave per questa istanza, configurata con `EVENTIZER_INSTALLER_KEY` come descritto nel [README](README.md#2-completa-il-wizard) |

Il ruolo PostgreSQL applicativo deve già poter aprire una sessione. Se il database manca, la procedura si collega al database di servizio `postgres` e lo crea assegnandolo al ruolo applicativo. Per farlo puoi inserire le credenziali temporanee di un secondo ruolo con `CREATEDB` e facoltà di assegnare la proprietà a `amv_app`. Se il database dedicato esiste già con i permessi di creazione dello schema, lascia vuote le credenziali temporanee. L’installatore usa lo schema `amv_web`.

Se compare un errore, ricontrolla nell’ordine rete e firewall, accesso del ruolo in `pg_hba.conf`, modalità TLS e permessi PostgreSQL.
Il messaggio del wizard indica la fase e il codice `SQLSTATE`. Lo stesso messaggio compare nel log PHP con il prefisso `AMV installazione`.

Su Red Hat, se PostgreSQL risponde dalla shell della VM applicativa ma la connessione web fallisce, verifica anche gli eventi SELinux con `sudo ausearch -m AVC,USER_AVC -ts recent -i`. Se il gateway mostra un timeout, controlla il log di PHP-FPM e del server web con `sudo journalctl -u php-fpm -u nginx -u httpd --since '10 minutes ago' --no-pager`.

## Passo 2 — Crea il primo amministratore

Inserisci la stessa chiave, il tuo nome, l’email e la password dell’account del portale. La procedura salva la configurazione sul server, chiude l’installatore e apre la pagina di accesso. Le credenziali temporanee del database vengono usate solo nel primo passaggio.

Da **Amministrazione** crea l’evento e, nella relativa scheda, gli stand. Vai in **Utenti e ruoli** e scegli **Gestisci** accanto alla persona già registrata. Per inserire un utente nuovo usa **Aggiungi utente**. Puoi assegnare più ruoli dalla stessa scheda. L’email identifica univocamente la persona anche quando esistono un account reale e un profilo di prova, che compaiono nella stessa scheda con abilitazioni separate.

**Elimina utente globale** rimuove entrambi i contesti e i dati associati sul portale, comprese le presenze. Richiede la conferma dell’indirizzo e non è disponibile per il proprio account amministrativo. Per mantenere il profilo e gli altri eventi, apri **Iscritti** nell’evento interessato, usa il cestino accanto al nominativo e conferma l’annullamento: un eventuale check-in resta registrato.

| Ruolo | Ambito |
|---|---|
| Admin | Gestione del portale, eventi, partecipanti, esportazioni, utenti e assegnazioni |
| Desk | Uno o più eventi specifici. Accesso tramite account oppure tramite PIN di quattro cifre configurato per l’evento |
| Sponsor | Uno o più stand specifici, nello stesso evento o in eventi diversi |

L’accesso con il proprio account mostra le aree assegnate. L’accesso tramite PIN apre il solo desk selezionato. Limite tentativi e interruttore desk si configurano per singolo evento. Puoi aggiungere più utenti allo stesso sponsor.

Accedendo dalla pagina Desk o Sponsor dell’evento, lo stesso browser può riaprire l’area per **24 ore dal login**, anche dopo la chiusura del browser. La riapertura non prolunga la durata e non dà accesso all’amministrazione. Su un dispositivo condiviso usa **Esci**. Le scansioni Desk in attesa restano nel browser e ripartono dopo il login dello stesso operatore, sulla stessa postazione.

Esegui `php app/migrate.php` prima di riaprire il portale. Lo schema 12 applica la priorità del badge **Speaker → Staff → Sponsor → Attendee** (Admin attivi sempre **Staff**) e allinea le categorie alle assegnazioni esistenti. La migrazione non invia conferme né segna il check-in; per gli eventi conclusi o archiviati non crea nuove iscrizioni da assegnazioni Desk, Organizer o stand. Non servono nuovi cron, servizi o modifiche a PHP.

Quando attivi l’accesso operativo locale, le sessioni da partecipante vengono invalidate; la promozione esplicita di un profilo social verificato conserva invece la sessione partecipante senza attribuirle privilegi. Solo Admin e Organizer usano una password locale: con **Exchange Online** e il worker attivi, lascia il campo della nuova password vuoto per consentire all’utente di sceglierla al primo accesso dopo aver verificato l’email. Se la password esiste già, lasciare il campo vuoto la mantiene. Se non esiste e Exchange Online è disattivato, l’Admin deve impostarla, salvo promozione esplicita del profilo social.

Puoi partire anche da **Amministrazione → Gestisci evento → Sponsor → Utenti associati**. Seleziona un utente e premi **Associa utente**. Per un profilo registrato senza credenziali operative si apre la scheda utente con lo sponsor già selezionato: salva l’assegnazione. La stessa schermata dello sponsor permette di rimuovere un’associazione.

## Attiva gli account senza inviare email dal portale

Seleziona **Collaudo - Disabled** per consentire ai nuovi partecipanti di iscriversi e accedere con una password senza verifica email. Quando riattivi **Exchange Online**, potranno entrare con il solo codice e la password temporanea verrà rimossa alla verifica. Gli account che richiedono già un codice non ricevono una password di emergenza. Le credenziali già configurate di Admin e Organizer e il PIN del Desk continuano a funzionare.

Il recupero della password per Admin e Organizer usa **Exchange Online** e il worker della coda email. Il codice di sei cifre scade dopo 7 minuti per impostazione predefinita. La durata dei nuovi codici si configura (da 3 a 10 minuti) in **Comunicazioni → Servizio email → Codici email**. Da **Amministrazione → Utenti e ruoli → Gestisci**, un Admin può impostare una nuova password anche per un altro Admin o Organizer. La sostituzione della password invalida le sessioni precedenti della credenziale modificata.

### Recupero di emergenza dell'amministratore

Lo schema 24 rende obbligatoria la verifica in due passaggi anche per gli Organizer, oltre agli Admin. Esegui `php app/migrate.php` prima di riaprire il portale. La migrazione revoca le sessioni operative non Admin e quelle dei profili partecipante con una vecchia password. Al primo accesso con la password, chi non ha ancora configurato l’app deve scansionare il QR (in Microsoft Authenticator, **Altro account**), confermare il codice e salvare offline i codici di recupero. Tieni sincronizzato l’orologio del server. Le sessioni di Admin e Organizer non si riaprono con il solo cookie Desk o Sponsor; l’accesso tramite PIN rimane limitato al Desk.

Se perdi il telefono, accedi con la password e un codice di recupero monouso. Per sostituire il fattore, o se non hai più codici di recupero, chi gestisce il server può eseguire questo comando dopo aver verificato l’identità dell’amministratore:

```bash
php app/reset-admin-mfa.php admin@example.org
```

Il comando opera solo da CLI: revoca il fattore, i codici di recupero e le sessioni operative dell’Admin o Organizer indicato. Consegna il **codice di riattivazione** restituito dal comando direttamente all’interessato, senza salvarlo nei log. Scade dopo 15 minuti ed è monouso. L’utente accede con la propria password, usa il codice di riattivazione e conferma un codice generato dalla nuova app prima di riottenere l’accesso. Se il codice scade, riesegui il comando. Un ripristino da backup può riportare i fattori e i codici allo stato dell’archivio: se il backup precede un reset di sicurezza, ripetilo prima di riaprire il portale.

Se nessun amministratore riesce ad accedere, chi gestisce il server può reimpostare localmente la password di un amministratore globale attivo. Dalla directory di Eventizer, in una shell Bash, esegui il comando con un utente autorizzato a leggere `storage/config.php` e a usare la connessione PostgreSQL dell'applicazione. Sostituisci l'indirizzo di esempio con quello dell'amministratore. La password non è visibile mentre la digiti e non viene passata sulla riga di comando.

```bash
read -r -s -p 'Nuova password: ' EVENTIZER_NEW_PASSWORD
printf '\n'
printf '%s\n' "$EVENTIZER_NEW_PASSWORD" | php app/reset-admin-password.php admin@example.org
unset EVENTIZER_NEW_PASSWORD
```

Il comando non crea account, non cambia ruoli o permessi e non reimposta la 2FA. Dopo il messaggio di conferma, accedi da `/amministrazione/accedi` con la nuova password e il secondo fattore.

## Configura Microsoft 365 / Exchange Online

1. Nel tenant della casella dedicata crea un’app a singolo tenant in **Microsoft Entra → Registrazioni app**. Annota l’ID tenant e l’ID applicazione (client). In **Applicazioni aziendali** apri la stessa app e annota l’ID oggetto del service principal.
2. In Eventizer, apri **Amministrazione → Comunicazioni → Servizio email**, salva gli ID e l’UPN o l’ID oggetto della casella dedicata. Usa **Genera certificato** e poi **Scarica certificato pubblico**. Carica il file PEM in **Certificati e segreti → Certificati** della registrazione app. La chiave privata rimane cifrata sul server applicativo.

   I nuovi certificati riportano il nome `Eventizer Email`. Se hai già un certificato valido, non sostituirlo per il solo cambio di nome: il nuovo nome verrà usato al rinnovo.
3. In Exchange Online assegna `Application Mail.Send` al service principal con un ambito limitato alla casella. Usa il solo permesso con ambito circoscritto. Eventuali assegnazioni `Mail.Send` a livello di tenant in Entra si sommano ai permessi applicativi di Exchange. [Exchange Online Application RBAC](https://learn.microsoft.com/exchange/permissions-exo/application-rbac)
4. Nel portale seleziona **Exchange Online** e salvalo. In **Servizio email**, inserisci un indirizzo, scegli **Campagna** (header di disiscrizione con link fittizio) oppure **Evento** (senza header di disiscrizione) e premi **Invia test**. Per il test **Campagna** serve anche l’indirizzo pubblico HTTPS in **Limiti e link**. La pagina mostra se Microsoft Graph ha accettato il messaggio. Controlla la ricezione nella casella di destinazione.

Esempio PowerShell per una nuova assegnazione. Sostituisci i tre valori iniziali con quelli del tuo tenant. I comandi richiedono un account con i permessi di amministrazione Exchange appropriati. [Proprietà utilizzabili nei filtri Exchange](https://learn.microsoft.com/en-us/powershell/exchange/recipientfilter-properties?view=exchange-ps)

```powershell
Connect-ExchangeOnline
$appId = '<ID applicazione client in Entra>'
$spId = '<ID oggetto in Applicazioni aziendali>'
$mailboxAddress = '<UPN o indirizzo della casella dedicata>'
$mailbox = Get-EXOMailbox -Identity $mailboxAddress
$recipientFilter = "ExternalDirectoryObjectId -eq '$($mailbox.ExternalDirectoryObjectId)'"
Get-Recipient -Filter $recipientFilter | Format-Table Name,PrimarySmtpAddress

New-ServicePrincipal -AppId $appId -ObjectId $spId -DisplayName 'Eventizer'
New-ManagementScope -Name 'Eventizer - casella dedicata' -RecipientRestrictionFilter $recipientFilter
New-ManagementRoleAssignment -App $spId -Role 'Application Mail.Send' -CustomResourceScope 'Eventizer - casella dedicata'
Test-ServicePrincipalAuthorization -Identity $spId -Resource $mailboxAddress
```

Prima dell’assegnazione, verifica che `Get-Recipient` restituisca la sola casella prevista. Nel test percorri anche una seconda casella del tenant e verifica che sia fuori ambito. Per il portale puoi usare l’`ExternalDirectoryObjectId` restituito da Exchange come ID oggetto della casella. La VM applicativa deve raggiungere `login.microsoftonline.com` e `graph.microsoft.com` in HTTPS. [Richiesta di token con certificato](https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-client-creds-grant-flow) · [Microsoft Graph sendMail](https://learn.microsoft.com/en-us/graph/api/user-sendmail?view=graph-rest-1.0)

### Ritentativi in produzione

Pianifica il worker ogni minuto con lo stesso utente di PHP-FPM per recuperare gli invii temporaneamente falliti. Esegui prima il comando a mano per verificare percorso e accesso ai file. Qui l’utente di esempio è `apache` e il portale è in `/var/www/html/portale`.

```bash
sudo -u apache /usr/bin/php /var/www/html/portale/app/mail-worker.php
```

Con `crond`, aggiungi questa riga a `/etc/cron.d/amv-mail` adattando utente e percorso.

```cron
* * * * * apache /usr/bin/php /var/www/html/portale/app/mail-worker.php
```

Il worker dà precedenza ai codici di accesso e applica il tempo di attesa restituito da Microsoft quando riceve HTTP 429. In **Amministrazione → Comunicazioni → Servizio email** trovi l’ultimo passaggio completato (anche a coda vuota), l’ultimo errore e l’attesa del messaggio più vecchio. Il pannello segnala se non c’è un passaggio completato da 3 minuti, se una comunicazione è ancora programmata dopo l’orario previsto o se un codice in attesa scade entro 2 minuti. La VM applicativa deve restare operativa con il worker attivo durante l’invio.

Quando riattivi Exchange Online, il worker accoda gli avvisi di lista d’attesa non ancora accodati per le offerte tuttora valide e gli indirizzi verificati. La scadenza del posto riservato non cambia. Per un messaggio con **Esito da verificare**, consulta la traccia Exchange prima di reinviare.

Per verificare il recupero password senza Exchange Online, usa un database PostgreSQL temporaneo e vuoto:

```bash
EVENTIZER_TEST_PG_DSN='pgsql:dbname=eventizer_test' php tests/password-reset-integration.php
```

Il test crea lo schema e i dati fittizi nel database indicato, che va eliminato dopo l'esecuzione. Puoi specificare le credenziali tramite `PGUSER` e `PGPASSWORD`. Nessuna email viene inviata.

## Crea e pubblica un evento

1. Apri **Amministrazione → Nuovo evento**. Inserisci il nome, il nome univoco nell’URL, la località, l’indirizzo e gli orari di inizio e fine. L’editor propone un nome univoco mentre scrivi il nome dell’evento. Puoi modificarlo prima di salvare.
2. Scrivi la descrizione con l’editor e carica l’immagine di intestazione, consigliata a 1200 × 400 pixel (rapporto 3:1). La stessa immagine compare nella scheda del catalogo. Per la sede, il portale mostra la mappa ricavata dall’indirizzo. Per scegliere un punto preciso incolla l’URL di incorporamento o il codice fornito da **Condividi → Incorpora una mappa**. [Guida di Google Maps](https://support.google.com/maps/answer/7101463?hl=it)
3. Configura la capienza e scegli **Pubblica nel catalogo**, **Abilita Desk** e **Abilita Area Sponsor**. Nella home vengono mostrati prima gli eventi attivi messi in evidenza, poi gli altri appuntamenti attivi. Gli eventi conclusi riempiono solo gli eventuali posti rimasti: tra questi hanno priorità quelli selezionati esplicitamente. Salva e usa **Apri pagina pubblica**. La pagina è disponibile in `/eventi/nome-univoco`.
4. I visitatori scelgono **Iscriviti**, accedono o creano un account e tornano alla conferma dell’evento. L’iscrizione compare al desk e in **I miei eventi**, dopo il controllo della capienza.

### Anteprima e orari delle iscrizioni

Salva l’evento e usa **Anteprima pubblica** anche quando è in bozza. **Controlli prima della pubblicazione** riepiloga descrizione, sede, date, apertura delle iscrizioni, agenda e stato del Desk. In **Pubblicazione e operatività** puoi programmare, in ora italiana, apertura e chiusura delle iscrizioni. Se lasci le date vuote, ci si può iscrivere dalla pubblicazione fino alla fine dell’evento. Le date valgono anche per la lista d’attesa.

### Link di iscrizione e richieste facoltative

In **Amministrazione → Gestisci evento → Link di iscrizione**, il link **Partecipante** apre la consueta pagina pubblica dell’evento. Genera separatamente i link **Sponsor**, **Speaker** e **Staff** e inviali in privato: chi li riceve può usarli per iscriversi direttamente dopo l’accesso, anche a capienza raggiunta. La finestra di iscrizione vale per tutti e ogni iscrizione conta nel totale. Rigenerare un link invalida quello precedente e non cambia le iscrizioni già confermate. Una categoria vale solo per quell’evento e non abilita alcuna area operativa.

Nella creazione o modifica dell’evento, apri **Iscrizioni → Campi di iscrizione**. Scrivi fino a sei domande facoltative di testo, seleziona **Mostra domanda** per ciascuna da attivare e scegli le categorie a cui mostrarla. Seleziona **Partecipante** per il link pubblico e **Sponsor**, **Speaker** o **Staff** per i rispettivi inviti. Per una domanda comune, seleziona tutte le categorie. Le domande già configurate restano visibili a tutte le categorie se non modifichi la selezione. Le domande compaiono alla conferma dell’iscrizione. Le risposte sono specifiche dell’evento e quelle già raccolte restano consultabili ed esportabili dall’amministrazione anche se cambi le categorie.

Le risposte sono disponibili agli amministratori nella voce **Richieste** dell’elenco e nel CSV **Iscritti**. Disattivare una domanda non cancella le risposte già raccolte. Non compaiono nel CSV **Presenti** né negli export sponsor. Prima di inviare dati al ristorante, estrai dal CSV solo le informazioni necessarie per preparare e distribuire i pasti.

### Immagine social e in evidenza

In **Amministrazione → Evento → Pubblicazione → SEO - Immagine in evidenza** carica un JPG, PNG o WebP fino a 4 MB e impostane il testo alternativo. Le dimensioni consigliate sono **1200 × 630 pixel**. Lo stesso file viene usato per le anteprime dei link e, senza ritagli, nelle schede **In evidenza**, **I nostri eventi**, **I miei eventi** e nel dettaglio evento su mobile. Su desktop il dettaglio conserva l’intestazione dedicata. Se manca l’immagine social, **In evidenza**, **I nostri eventi** e il dettaglio su mobile mostrano l’intestazione senza ritagli, se disponibile. Il servizio che riceve il link decide come mostrare l’anteprima social. All’aggiornamento, una vecchia immagine dedicata a **In evidenza** viene recuperata se l’evento non ha già un’immagine social.

### Ottimizza le immagini già caricate

I nuovi caricamenti vengono elaborati al salvataggio. Il portale prepara varianti compatte fino a 600 px per le copertine, 800 px per le immagini social nelle schede e 900 px per le testate della home su mobile. Usa WebP quando disponibile e conserva JPEG o PNG per le anteprime social quando la conversione è possibile. Il ridimensionamento non ingrandisce né ritaglia l’immagine e non sostituisce un file web con uno più pesante.

Dopo l’aggiornamento, esegui una volta questo comando per recuperare anche lo storico. Fai prima un backup di PostgreSQL e `storage/`. Usa lo stesso utente di PHP-FPM, adattando utente e percorso:

```bash
sudo -u www-data /usr/bin/php /var/www/eventizer/app/optimize-images.php
```

Il comando include gli eventi archiviati, le copertine storiche su file e tutte le testate personalizzate. È ripetibile: salta le immagini già elaborate e segnala quelle che ha mantenuto senza ottimizzare. Non serve pianificarlo in cron. I backup conservano gli originali sostituiti.

Nella pagina evento, **Condividi** apre i pulsanti per LinkedIn, WhatsApp e Telegram e l’opzione **Copia link**.

### Capienza, lista d’attesa e promemoria

Nella scheda dell’evento puoi attivare la **Lista d’attesa** e impostare la durata delle nuove offerte da 1 a 168 ore (24 di default). Quando si libera un posto, il primo in lista può confermarlo entro la scadenza indicata, comunque prima della chiusura delle iscrizioni e dell’inizio dell’evento. Rinunce e scadenze liberano il posto. Il partecipante vede stato e scadenza in **I miei eventi**; con Exchange Online viene accodata un’email se il suo indirizzo è verificato. Con invio disattivato, nessuna email viene accodata.

Per attivare il **Promemoria automatico**, indica da 1 a 30 giorni di anticipo. In **Testo del promemoria automatico** puoi scrivere il messaggio dell’evento con grassetto, corsivo, sottolineatura, dimensione del testo, titoli, elenchi e link HTTPS. Se lasci il testo vuoto, viene usato il messaggio standard. Data, ora, sede, link alla mappa quando disponibile, link per annullare e QR del biglietto sono sempre aggiunti dal portale. Per inviare promemoria e offerte, mantieni attivo il worker email ogni minuto. I link usano l’indirizzo pubblico impostato in **Comunicazioni → Impostazioni** oppure `https://eventizer.it`. Se il portale è pubblicato in una sottocartella, includi il prefisso (per esempio `/web`) nell’indirizzo configurato.

In **Gestisci lista d’attesa**, usa **Sposta su** o **Sposta giù** per cambiare l’ordine, oppure seleziona una o più persone e premi **Riserva posti selezionati** per offrire posti anche oltre capienza. La riserva non è un’iscrizione: il partecipante deve confermare e può rispondere alle domande attive. L’admin può reinviare un avviso disponibile senza modificare la scadenza o liberare il posto con conferma. Con Exchange Online, gli admin attivi ricevono un avviso quando una persona entra in lista e quando un’iscrizione con link Sponsor, Speaker o Staff supera la capienza. I link riservati non passano dalla lista.

### Agenda Sessionize

Nella sezione **Agenda Sessionize** salva l’ID o l’URL della vista JSON **All data**. **Aggiorna da Sessionize** forza l’importazione e mostra l’anteprima. Per gli aggiornamenti automatici, esegui prima `sudo -u www-data /usr/bin/php /var/www/eventizer/app/agenda-worker.php`, poi aggiungi questa riga a `/etc/cron.d/eventizer`, adattando utente e percorsi:

```cron
*/5 * * * * www-data /usr/bin/php /var/www/eventizer/app/agenda-worker.php
```

Il PHP della CLI deve avere `pdo_pgsql` e `curl` e poter raggiungere Sessionize via HTTPS. Il worker, indipendente da quello email, tenta ogni 15 minuti circa per gli eventi non archiviati, in programma o in corso. Un errore compare nella pagina amministrativa e nei log del cron; l’ultima agenda valida rimane disponibile. La pagina pubblica raggruppa le sessioni per giorno e orario, indica sale e relatori e mostra un filtro quando ci sono più sale o track. Le sessioni plenarie e di servizio restano disponibili con il filtro attivo. [Documentazione API Sessionize](https://sessionize.com/playbook/api/)

Dopo l’iscrizione, apri **La mia agenda** dal dettaglio dell’evento. Da **Esplora il programma** puoi salvare sessioni di sale diverse. L’agenda segnala le sovrapposizioni di orario.

### Elenchi iscritti e presenti

I conteggi sono nella scheda dell’evento e in **Utenti e ruoli → Iscrizioni e presenze per evento**. **Iscritti** apre l’elenco delle iscrizioni attive. **Presenti** apre l’elenco dei check-in, compresi gli arrivi registrati direttamente al desk. Da ogni elenco, **Esporta CSV** scarica tutti i nominativi con nome, cognome, email, azienda, ruolo professionale, URL LinkedIn, nome dell’evento e categoria di iscrizione. Nella scheda evento, **Scarica CSV completo iscritti** scarica direttamente il CSV delle iscrizioni, comprese le colonne delle domande personalizzate.

In **Iscritti**, l’amministratore può usare **Reinvia biglietto** accanto alla singola iscrizione e leggere lo stato dell’ultimo invio. L’iscritto può chiederne il reinvio dal dettaglio in **I miei eventi**. Entrambe le operazioni usano la coda email e riutilizzano il QR salvato.

### Report e feedback

Nella scheda amministrativa apri **Report evento** per vedere iscritti, presenti, annullamenti e, dopo l’evento, assenti. **Esporta report CSV completo** include assenti, cancellati e arrivi al Desk: i nuovi arrivi risultano come **Iscrizione**, mentre **Desk** indica le presenze storiche senza iscrizione. Il CSV include risposte facoltative ancora conservate, origine, stato e date di check-in e annullamento. Il file è riservato all’uso amministrativo e distinto dagli export sponsor. **Esporta riepilogo CSV** scarica i conteggi e le medie.

In **Scheda evento → Iscrizioni → Feedback evento**, abilita il questionario per gli iscritti con check-in e imposta i minuti dall’inizio prima dell’apertura (120 di default, 0 per l’apertura all’inizio). Se l’evento si conclude prima della soglia, il questionario si apre alla conclusione. I partecipanti possono lasciare voti da 1 a 5 e un commento facoltativo. La pagina del report mostra solo il numero di risposte e le medie, non le singole risposte. Solo gli amministratori possono usare **Esporta feedback CSV**, che include voti, commenti, nome, cognome ed email del profilo.

## I miei eventi e profilo

**I miei eventi** mostra le iscrizioni in programma e quelle concluse. Le iscrizioni già salvate sono associate alla tua email verificata. Apri **Profilo** nella navigazione per modificare nome, cognome, azienda, associazione o community, ruolo, link LinkedIn e foto. La foto è visibile al titolare del profilo e viene inclusa nel backup del database.

Ogni nuova iscrizione genera un biglietto con QR personale. Il QR è sempre disponibile nel dettaglio dell’iscrizione; con Exchange Online viene incluso nell’email di conferma. La stessa stringa identificativa è stampata sull’etichetta del badge e resta valida nelle ristampe. **Mostra QR** in **I miei eventi** apre il QR in una vista ampia dedicata.

Su mobile il Desk si apre su **Scansiona QR**: apri la fotocamera e attendi l'esito, senza premere un pulsante di conferma. Su desktop **Cerca partecipante** include anche il campo per il lettore QR. Dopo la scansione compaiono nome, stato della coda badge e **Stampa badge**, che apre direttamente il dialogo di stampa. La preparazione dell'etichetta non conferma la stampa fisica. Le etichette riportano il nome dell'evento e la categoria sopra il QR; gli ingressi diretti sono **Attendee**.

Per usare la coda offline apri **Scansiona QR** sul telefono mentre la rete funziona, attendi che sia disponibile la fotocamera e lascia aperta questa pagina. Il contatore indica quante scansioni restano in attesa. Se un biglietto viene respinto dopo la sincronizzazione, cercalo con **Cerca per nome** e chiudi l'esito con **Segna come verificata** dopo il controllo. Verifica con due postazioni: scollega il telefono, scansiona un biglietto già sincronizzato, registralo anche sull'altra postazione e ricollega il telefono. La presenza e il badge in coda devono comparire una sola volta e **Stato postazioni** deve segnalare il duplicato. Il responsabile trova **Stato postazioni** nella scheda **Panoramica** di **Gestisci evento**. Lotti e ristampe sono in **Coda badge**.

Per accogliere chi non è già iscritto usa **Nuovo arrivo**. Inserisci nome, cognome ed email e conferma di aver mostrato l’informativa. Il Desk crea o collega il profilo del portale, iscrive all’evento e registra il check-in insieme. Un nuovo profilo accede con il codice di Exchange Online o, se il servizio è disattivato, tramite l’attivazione approvata in **Utenti e ruoli**. Il Desk non applica la lista d’attesa né il limite delle iscrizioni. Se il nuovo check-in supera la capienza, mostra il numero di persone già presenti e richiede una conferma esplicita prima di registrare l’arrivo.

Nel dettaglio dell’iscrizione, scegli **Annulla iscrizione**, spunta la conferma e premi **Conferma annullamento**. L’iscrizione scompare da **I miei eventi**, il biglietto viene invalidato e le risposte personalizzate vengono eliminate. Il posto torna disponibile se il partecipante non ha già fatto il check-in. Se le iscrizioni sono ancora aperte, il partecipante può iscriversi di nuovo, compilare le domande attive e ricevere un nuovo QR.

Eventizer accoda notifiche operative per i destinatari idonei. Con il servizio su **Collaudo - Disabled** non vengono spedite. Gli account creati senza verifica non ricevono notifiche all’indirizzo non verificato.

Se parti da un evento, **Crea account e continua** apre il modulo di conferma o la lista d’attesa, anche dopo l’eventuale verifica dell’email. Se il profilo non contiene nome o cognome, il modulo chiede di completare i dati anagrafici. Altrimenti riusa il profilo esistente senza richiedere di nuovo gli stessi dati. Le domande personalizzate vengono mostrate solo quando si può confermare l’iscrizione, non durante la creazione del profilo o l’ingresso in lista d’attesa. Dopo la conferma, **Mostra biglietto** apre il QR.

In fondo a **Profilo** trovi **Aggiornamento Eventi**. La pagina successiva mostra lo stato della preferenza e permette di disattivare o riattivare gli aggiornamenti.

In fondo a **Profilo**, apri **Dati Sponsor** e scegli un evento per autorizzare o revocare la condivisione. La scelta resta separata per ciascun evento.

## Comunicazioni agli iscritti

1. Vai in **Amministrazione → Comunicazioni → Limiti e link** e salva l’indirizzo pubblico HTTPS del portale. Le campagne generali includono sempre gli header `List-Unsubscribe` e `List-Unsubscribe-Post`; non modificano le email relative a un singolo evento. L’opzione **Mostra il link di disiscrizione nel testo delle email agli iscritti al portale** controlla solo il link visibile nel corpo. In **Servizio email**, compila **Indirizzo mittente per le campagne** se la casella Exchange è configurata con un ID oggetto o se il suo indirizzo SMTP è diverso dall’UPN.
2. Crea una comunicazione. **Iscritti a un evento** seleziona gli iscritti idonei all’invio per l’evento scelto. **Iscritti al portale con avvisi attivi** seleziona gli account verificati abilitati agli avvisi. Gli avvisi sono attivi per impostazione predefinita anche per i profili creati al Desk o con l’invio disattivato, ma non sono inviati finché l’indirizzo non è verificato. Gli iscritti possono sempre disattivarli da **Profilo → Aggiornamento Eventi**. Le preferenze già salvate non cambiano.
3. Scrivi l’oggetto e il messaggio. Se parti da **Scrivi agli iscritti** nella scheda evento, il pubblico dell’evento è già selezionato. L’editor supporta titoli, grassetto, corsivo, sottolineatura, aumento e riduzione della dimensione del testo, elenchi e link HTTPS. Puoi incorporare fino a tre immagini JPG o PNG da 500 kB ciascuna. Le immagini caricate vengono incluse nel messaggio. Il backup della cartella `storage/` deve includere anche questi file.

   Con Exchange Online attivo, usa **Invia prova** nell’editor per ricevere il messaggio corrente, comprese le immagini, all’indirizzo del tuo account amministratore. L’oggetto è preceduto da `[TEST]`; la prova include gli header di disiscrizione ma non modifica le preferenze, non salva la bozza e non contatta gli iscritti.

4. Salva la bozza, verifica il numero di indirizzi e scegli **Metti in coda ora** oppure **Programma invio** indicando data e ora in Italia. Il worker esegue entrambi gli invii. Puoi annullare una comunicazione programmata fino all’avvio. Il pubblico viene ricalcolato all’avvio e l’idoneità verificata prima dell’invio a ciascun destinatario.
5. Apri la scheda della comunicazione per leggere l’anteprima, seguire l’avanzamento o esportare il CSV con esiti e tentativi per indirizzo. Se il portale perde la conferma durante un invio, il report indica **Esito da verificare**. Usa la traccia di Exchange prima di riprovare per evitare un duplicato.
6. In **Storico**, usa **Elimina comunicazione** su una voce **Concluso** oppure **Elimina tutte le comunicazioni concluse**. Dopo la conferma vengono eliminati anche i report dal portale. Le email già inviate e le comunicazioni in altri stati rimangono invariate.

Per ripetere i collaudi di disiscrizione su un’installazione di prova, apri **Amministrazione → Comunicazioni → Riattiva notifiche**, accanto a **Servizio email**, e conferma. Il worker email già pianificato elabora la richiesta in background, anche con gli invii disattivati, in lotti di massimo 500 account. Puoi chiudere la pagina e usare **Aggiorna stato** al ritorno per vedere quanti account sono stati aggiornati. L’operazione non invia email, non coinvolge nuovi account e lascia invariate le disiscrizioni effettuate dopo la conferma. Non usarla sugli account reali che hanno scelto di disiscriversi.

### Quote di invio e recapito

Il portale invia un messaggio per indirizzo. Per impostazione iniziale riserva alle comunicazioni fino a **20 tentativi al minuto** e **4.000 in 24 ore**, su finestre mobili. Entrambi i valori si possono abbassare dalle impostazioni. Il limite complessivo degli invii del portale è 30/minuto e 10.000/24 ore. Gli invii effettuati fuori dal portale consumano le quote Exchange, incluse quelle della casella e quelle esterne di tutto il tenant. Prima dell’uso confronta la quota impostata con **Exchange Admin Center → Reports → Mail flow → Tenant Outbound External Recipients**. Microsoft applica un limite specifico alle caselle sul dominio predefinito `.onmicrosoft.com`. [Limiti Exchange Online](https://learn.microsoft.com/en-us/office365/servicedescriptions/exchange-online-service-description/exchange-online-limits)

**Accettata dal servizio** indica che Graph ha risposto HTTP 202. Per verificare la consegna apri **Exchange Admin Center → Mail flow → Message trace** e filtra per indirizzo del mittente, periodo e oggetto della comunicazione. Confronta gli esiti **Delivered** e **Failed** con gli indirizzi nel CSV del portale. Il report dell’app registra gli esiti del proprio invio. La verifica del recapito si consulta in Exchange. [Microsoft Graph sendMail](https://learn.microsoft.com/en-us/graph/api/user-sendmail?view=graph-rest-1.0) · [Message trace](https://learn.microsoft.com/en-us/exchange/monitoring/trace-an-email-message/message-trace-modern-eac)

Eventizer indica a Exchange che le email del portale sono in italiano (`it-IT`). Per controllare l’intestazione `Content-Language`, invia una nuova email di prova da **Comunicazioni → Servizio email** e apri il sorgente del messaggio ricevuto.

Prima di usare la disiscrizione one-click in produzione, apri il sorgente di una prova di tipo **Campagna** inviata da **Servizio email**. Verifica che Exchange conservi entrambi gli header e includa `list-unsubscribe` e `list-unsubscribe-post` nel campo `h=` di una firma DKIM valida. Per gli invii promozionali, abilita anche il link visibile nel corpo.

### Prova senza Exchange

In **Amministrazione → Comunicazioni → Servizio email** scegli **Collaudo - Disabled**. Puoi salvare bozze e collaudare le iscrizioni, ma per inviare comunicazioni è necessario Exchange Online. Le comunicazioni già programmate per Exchange riprendono quando lo riattivi; quelle programmate nella precedente modalità Test non vengono inviate.

## Personalizza testata e home

- In **Amministrazione → Aspetto del portale** carica un logo orizzontale, verticale o quadrato. L’immagine conserva le sue proporzioni nella testata. Puoi caricare un JPG, PNG, WebP o SVG statico fino a 2 MB. Per le immagini raster il limite è 2500 × 2500 pixel. L’opzione **Mostra il titolo nella testata** controlla il testo visualizzato accanto al logo.
- Nella scheda dell’evento seleziona **Metti in evidenza nella home** e salva. La home mostra fino a quattro eventi pubblicati. Seguono gli eventi conclusi dal più recente e, se avanzano posti, i prossimi eventi pubblicati. Ogni scheda di un evento passato riporta **Concluso**. Con un solo evento pubblicato, la home mostra la sua scheda anche senza una selezione manuale.
- Il pulsante **I nostri eventi** apre il catalogo con tutti gli eventi pubblicati. La ricerca nella testata propone risultati per titolo o sede mentre digiti. Puoi aprirne uno con clic o con frecce e Invio.

### SEO e tag del footer

In **Amministrazione → Aspetto del portale** imposta il **Titolo della scheda del browser**. Se lasci il campo vuoto, viene usato il nome del sito. Nella pagina pubblica di un evento, il **Titolo SEO** dell’evento, quando compilato, sostituisce per intero il titolo della scheda. In **SEO e footer pubblico** puoi personalizzare le anteprime social e le descrizioni della home e del catalogo, oltre ai tag comuni. La scheda evento contiene i campi SEO e i tag specifici. I tag mostrati nel footer aprono in una nuova scheda la ricerca dei post su LinkedIn (per esempio `Global Azure` cerca `#GlobalAzure`).

Sul dominio definitivo `eventizer.it`, `/robots.txt` indica la posizione della sitemap pubblica `/sitemap.xml`. La sitemap contiene home, catalogo ed eventi pubblicati reali. Le schede pubbliche hanno URL canonici, anteprime social e dati strutturati. Quando si cambia lo slug di un evento pubblico, l’indirizzo precedente reindirizza temporaneamente alla pagina nuova finché lo slug resta libero. Uno slug è riutilizzabile anche dopo l’eliminazione definitiva dell’evento; dopo la riassegnazione, l’indirizzo appartiene all’evento che lo usa. Controlla la sitemap e i dati strutturati dal dominio definitivo dopo la pubblicazione.

## App web su telefono

Nel footer, **Scarica l'app di Eventizer nel tuo telefono** apre l’installazione sui browser che la supportano o mostra come aggiungerla alla schermata Home. Il sito mostra lo stesso invito al primo accesso da telefono. **Continua nel sito** chiude l’invito e salva la preferenza nel browser. Su iPhone, in Safari, usa **Condividi → Aggiungi alla schermata Home** e attiva **Apri come app web** quando disponibile. [Guida Apple](https://support.apple.com/it-it/guide/iphone/iphea86e5236/ios)

In **Amministrazione → Aspetto del portale → Icona dell’app** carica un PNG quadrato da **512 × 512 px**, fino a 2 MB. Le versioni da **192 × 192 px** e **180 × 180 px** vengono generate automaticamente. Il pulsante di ripristino rimette l’icona predefinita. Il server deve inoltrare gli URL sotto `/applicazione/` a Eventizer. Le regole di Apache incluse nel pacchetto e il fallback Nginx descritto in questa guida coprono questi percorsi.

## Biglietti in Apple Wallet e Google Wallet

I provider sono indipendenti e facoltativi. Crea `storage/wallet.php` sulla sola istanza da configurare, leggibile da PHP-FPM e dal worker email. Mantieni le chiavi private fuori dalla directory pubblica e dal repository, con permessi che ne limitino la lettura all'utente di servizio. I percorsi di esempio vanno sostituiti; rimuovi la sezione di ogni provider che non vuoi abilitare.

```php
<?php
defined('AMV') || exit;

return [
    'apple' => [
        'pass_type' => 'pass.example.eventizer',
        'team' => 'ABCDE12345',
        'certificate' => '/etc/eventizer/wallet/apple-pass-cert.pem',
        'key' => '/etc/eventizer/wallet/apple-pass-key.pem',
        'wwdr' => '/etc/eventizer/wallet/apple-wwdr.pem',
    ],
    'google' => [
        'class_id' => '123456789.eventizer',
        'service_email' => 'wallet@example-project.iam.gserviceaccount.com',
        'origin' => 'eventizer.example',
        'key' => '/etc/eventizer/wallet/google-service-key.pem',
    ],
];
```

- **Apple:** registra un Pass Type ID nel tuo account Apple Developer ed emetti il relativo certificato. Usa il certificato Pass Type ID, la sua chiave privata corrispondente non cifrata e l'intermedio Apple WWDR che ha emesso il certificato, tutti in formato PEM. PHP deve avere `openssl`, `gd` e `zip`. [Guida Apple per creare un pass](https://developer.apple.com/documentation/walletpasses/building-a-pass).
- **Google:** configura un emittente Google Wallet API, abilita l'API nel progetto Google Cloud e autorizza l'account di servizio nell'emittente. Crea una classe **Generic Pass** (può essere condivisa da tutti gli eventi), usando l'ID completo `ID_EMITTENTE.suffisso`. Salva il valore `private_key` delle credenziali dell'account di servizio come file PEM, imposta `service_email` al valore `client_email` e usa come `origin` il solo host HTTPS pubblico. Per distribuire i pass al pubblico serve l'accesso alla pubblicazione; in modalità demo usa gli account di prova autorizzati. [Guida Google Wallet per il web](https://developers.google.com/wallet/generic/web).
- **Email:** verifica che **Comunicazioni → Limiti e link** punti all'indirizzo HTTPS pubblico corretto, inclusa l'eventuale sottocartella. Il link porta alla schermata del biglietto e, se necessario, chiede di accedere con l'account dell'iscrizione. Non contiene il QR. Con il servizio email disattivato, i pulsanti restano disponibili da **I miei eventi**.

Collauda prima con un evento fittizio: salva il pass su un iPhone e su un dispositivo Android, disattiva la rete del telefono e verifica che il Desk legga lo stesso QR. Poi annulla l'iscrizione: il pass già salvato può rimanere sul dispositivo, ma il Desk lo rifiuta quando verifica il biglietto con il server. I nuovi pass non vengono emessi per eventi archiviati o conclusi. Conserva configurazione e chiavi Wallet in un backup riservato e rinnova il certificato Apple prima della scadenza.

## Sponsor, loghi ed esportazioni

Apri **Amministrazione → Evento → Sponsor** per aggiungere uno sponsor e un logo facoltativo. Con **Modifica sponsor** puoi cambiare nome, logo, stato dello stand e autorizzazioni agli export. Quando manca il logo, appare il nome. Le associazioni agli utenti si gestiscono da **Utenti associati**.

Nello stand, **Apri fotocamera** legge il QR e apre la conferma di acquisizione. Dopo il salvataggio, **Scansiona un altro badge** riapre la fotocamera dalla scheda. Un badge già registrato apre direttamente la scheda esistente. Gli operatori dello stand condividono rubrica, note, tag, assegnazioni e stato del follow-up; il riepilogo conta solo i contatti ancora condivisibili.

I CSV si trovano nella scheda **Rubrica**. Il **CSV dei contatti dello stand** non richiede pubblicazione e include **Note**, **Tag**, **Assegnatario** e **Stato**. L’amministratore abilita separatamente **Iscritti** e **Soli presenti** per ciascuno sponsor: il primo include anche gli assenti che hanno autorizzato la condivisione senza check-in; il secondo include chi ha fatto check-in, anche al Desk, se consenziente. Il consenso storico, limitato alla presenza, può essere esteso dal partecipante in **Dati Sponsor**. Gli export estesi sono disponibili a evento concluso, nel periodo di pubblicazione configurato. **Registro download CSV** mostra utente, stand, tipo di file, data e numero di righe.

## Primo test

1. Su un'istanza di collaudo separata, crea un evento con dati fittizi, abilita desk e sponsor e pubblicalo nel catalogo.
2. Con Exchange Online attivo, apri **Iscriviti** con un indirizzo di test in grado di ricevere il codice. Verifica l’email, torna alla pagina dell’evento, compila le domande e conferma l’iscrizione; cerca poi il nominativo al desk.
3. Aggiungi un endpoint Sessionize **All data**. Usa **Agenda Sessionize → Aggiorna da Sessionize** e prova il filtro tra due o più sale.
4. Registra un arrivo al desk, prepara la sua etichetta e salvala in PDF o stampala dal browser su formato orizzontale 100 × 62 mm. Controlla la coda da un secondo account. La conferma della stampa fisica è esplicita nella coda.
5. Da telefono, scansiona un QR, conferma l’acquisizione e scansiona di nuovo lo stesso badge: deve aprirsi la stessa scheda. Aggiungi tag, nota e assegnatario, e cambia lo stato da un secondo account dello stand. Controlla riepilogo, CSV e isolamento tra stand. Per il CSV di tutti i presenti occorrono abilitazione dello stand, pubblicazione dell’export da parte dell’admin, termine dell’evento e autorizzazione alla condivisione per ciascun record.
6. Accoda un [backup completo](#configura-il-backup-completo), scaricalo e [ripristinalo](#ripristina-un-backup-completo) su un'istanza isolata prima di contare sulla procedura per il recupero della produzione.

## Stato del rilascio

- Verificati in locale il flusso di installazione su un database predisposto, gli URL in sottocartella, vista pubblica, compilazione dell’editor evento, iscrizioni con capienza, agenda a sei track, ruoli, PIN, check-in e CSV. L’iscrizione diretta e la verifica con codice sono state collaudate senza invii reali. Firma del certificato, richiesta Graph, priorità e ritentativi sono stati collaudati con risposte simulate.
- Le comunicazioni sono state provate con risposte simulate del servizio email. Il collaudo ha coperto l’editor, la coda, l’export, il controllo dei destinatari, le quote e i tentativi differiti.
- Il rilascio con menu per area, SEO e QR è stato provato in locale. Sono stati verificati l’aggiornamento delle tabelle, i permessi delle aree, i reindirizzamenti degli eventi, le direttive di indicizzazione e la richiesta Graph simulata con il QR. Restano da verificare in sede la scansione con il telefono, il lettore 2D e la stampa sulla Brother.
- Da verificare sulle VM Azure la creazione di un database partendo dal solo ruolo, la configurazione Sessionize dell’evento, il funzionamento su tre postazioni e sulle Brother QL‑700, il ripristino e il picco di giorno evento. Per Exchange Online resta il collaudo con il tenant e la casella effettivi.
- Il feedback è disponibile per i partecipanti con check-in. La coda offline copre solo il check-in con biglietti già sincronizzati; non sono previste una rubrica tra partecipanti o l’assegnazione dei ruoli operativi tramite invito email. L’eventuale storico del vecchio portale .NET richiede una migrazione separata.
