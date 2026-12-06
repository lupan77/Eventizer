# Eventizer

Eventizer è un portale in italiano per pubblicare eventi, gestire le iscrizioni e accogliere i partecipanti. Comprende un catalogo pubblico, un'area personale, un pannello di amministrazione, un desk per check-in e badge e un'area riservata agli sponsor. È sviluppato in PHP e JavaScript e usa PostgreSQL.

## Funzionalità

### Sito pubblico

- **Home e catalogo:** eventi pubblicati, appuntamenti in evidenza, ricerca con suggerimenti per titolo o sede e filtri per tag.
- **Navigazione mobile:** il pulsante **Menu** raccoglie i link disponibili per il proprio ruolo; la ricerca resta visibile anche a menu chiuso.
- **Scheda evento:** descrizione formattata, copertina, date, indirizzo e mappa Google Maps, stato delle iscrizioni, esportazione calendario `.ics` e condivisione via link, LinkedIn, WhatsApp, Telegram o menu del dispositivo, se disponibile.
- **Programma:** importazione in amministrazione della vista JSON **All data** di Sessionize; agenda pubblica per giorno, orario, sala e relatori, con filtri per sala o track quando disponibili. L'importazione va ripetuta quando cambia il programma.
- **Aspetto e SEO:** logo, titolo, testi per home e catalogo, tag del footer, metadati e immagini social per evento. Sul dominio di produzione `eventizer.it` sono disponibili sitemap, URL canonici e dati strutturati per le pagine pubbliche; i vecchi slug delle schede pubbliche reindirizzano a quelli nuovi.
- **App web:** aggiunta alla schermata Home su browser compatibili, istruzioni su iPhone e Android e icona personalizzabile.

### Area partecipanti

- Con **Exchange Online**, gli utenti senza password usano un codice inviato alla loro email. Con il servizio su **Disattivata** o **Test** possono registrarsi autonomamente; dopo verifica manuale, l'amministratore consegna un codice monouso per impostare la password. Quella password funziona con tutte le modalità email. Gli account operativi usano le proprie credenziali.
- Iscrizione con dati precompilati e campi facoltativi per preferenze di pranzo e altre richieste. Il link pubblico rispetta orari e capienza. I link riservati per Sponsor, Speaker e Staff rispettano gli orari, ma consentono l'iscrizione anche a capienza raggiunta. Se l'evento è pieno e la lista d'attesa è attiva, il primo in coda riceve un'offerta quando si libera un posto, da confermare entro 24 ore o prima dell'inizio dell'evento.
- **I miei eventi:** stato di iscrizioni e lista d'attesa, biglietto personale con QR visualizzabile a schermo intero e reinviabile via email. L'annullamento invalida il biglietto e libera il posto se non è già stato registrato il check-in.
- **La mia agenda:** salvataggio delle sessioni preferite e segnalazione di sovrapposizioni. Dopo l'evento, chi ha fatto il check-in può lasciare voto e commento se il feedback è abilitato.
- Dal profilo, **Dati Sponsor** gestisce il consenso alla condivisione per ogni evento. La preferenza per gli aggiornamenti generali via email è separata: si gestisce da **Aggiornamento Eventi** o dal link di disiscrizione.

### Amministrazione

- Creazione, modifica, anteprima, duplicazione, archiviazione ed eliminazione degli eventi; checklist di pubblicazione, finestre di iscrizione in ora italiana, capienza, lista d'attesa e attivazione separata di desk e sponsor.
- Gestione di utenti e ruoli: amministratori del portale, operatori desk per eventi assegnati e operatori sponsor per stand assegnati. L'amministratore può anche aggiungere direttamente un partecipante a un evento.
- Nella scheda evento, **Link di iscrizione** mostra il link pubblico e consente di generare o sostituire separatamente i tre inviti riservati. La categoria riguarda solo l'iscrizione a quell'evento e non assegna permessi. In **Campi di iscrizione** puoi definire e attivare fino a sei domande facoltative di testo, senza campi predefiniti. Ogni iscrizione parte con risposte vuote. Le risposte sono visibili agli amministratori negli elenchi e nel CSV **Iscritti**, non nel CSV **Presenti** o negli export sponsor.
- Elenchi di iscritti e presenti con esportazione CSV, reinvio del biglietto, gestione di offerte e scadenze in lista d'attesa e report su iscrizioni, presenze, annullamenti, assenze e feedback. Dalla scheda evento, **Scarica CSV completo iscritti** include anche le risposte alle domande personalizzate.
- Gestione di sponsor, loghi, stand, assegnazioni, pubblicazione degli export e registro dei download; personalizzazione della testata, dell'icona dell'app e del contenuto pubblico.

### Desk e sponsor

- **Desk:** accesso con account assegnato o PIN a quattro cifre configurato per l'evento; ricerca per nome, email, azienda o QR; scansione da fotocamera, lettore 2D in modalità tastiera o inserimento manuale. L'operatore conferma il check-in e può registrare arrivi senza iscrizione, gestire un'eccezione alla capienza e registrare la consegna del badge.
- **Badge:** etichette singole, in lotti o ristampabili con lo stesso QR e la categoria dell'evento (**Attendee**, **Speaker**, **Sponsor** o **Staff**); stampa dal browser o salvataggio in PDF nel formato orizzontale 100 × 62 mm. La coda condivisa distingue la preparazione dalla conferma della stampa fisica; i contatori si aggiornano mentre il desk è aperto.
- **Nuovo arrivo e partecipanti:** l'elenco parte vuoto e si aggiorna mentre scrivi o imposti filtri per categoria, check-in e consegna badge. Per un nuovo arrivo, registra ingresso e scelta sponsor in un clic: usa **Registra con condivisione** solo dopo il sì esplicito del partecipante, altrimenti usa **Registra senza condivisione**.
- **Sponsor:** gli operatori acquisiscono i contatti autorizzati scansionando il badge e possono aggiungere note private, incluse come colonna **Note** solo nel CSV della rubrica del proprio stand. I CSV includono solo persone che hanno fatto check-in e autorizzato la condivisione. Gli export di iscritti presenti e di tutti i presenti richiedono l'abilitazione e la pubblicazione per lo stand e sono disponibili dopo l'evento.

### Email e comunicazioni

- Invio di codici di accesso, biglietti con QR, notifiche di annullamento, offerte dalla lista d'attesa e promemoria configurabili da 1 a 30 giorni prima dell'evento.
- Campagne verso gli iscritti a un evento o gli account verificati con avvisi attivi: editor con formattazione, dimensione del testo e immagini, bozze, invio in coda o programmato, annullamento prima dell'avvio, limiti di invio e report CSV per destinatario. **Scrivi agli iscritti** apre una bozza con l'evento preselezionato. Lo stesso editor di testo, senza immagini caricate, permette di personalizzare il promemoria automatico di ogni evento, che mantiene i dettagli e il biglietto QR. L'accettazione da parte di Microsoft Graph non certifica il recapito.
- Modalità **Disattivata**, **Test** ed **Exchange Online**. Test simula solo le prove email e le campagne, senza accessi simulati né invii reali. Le notifiche operative restano in coda fino all'attivazione di Exchange Online, nei limiti della loro scadenza.

## Installazione

### Requisiti

- Apache con `mod_rewrite` oppure Nginx con PHP-FPM, e certificato HTTPS valido. Per la scansione da telefono, il browser deve poter accedere alla fotocamera.
- PHP **8.3 o 8.4** con sessioni, `PDO` e `pdo_pgsql`, `DOM` (`php-xml`), `mbstring` e `zlib`. Abilita `cURL` per Sessionize e Microsoft Graph e `OpenSSL` per il servizio email. `GD` è facoltativo per il ridimensionamento delle immagini. Per le copertine fino a 4 MB, verifica i limiti di upload di PHP e del server web.
- PostgreSQL raggiungibile dall'applicazione (porta predefinita `5432`), con un ruolo dedicato autorizzato a creare lo schema e a mantenere le tabelle dell'applicazione. In produzione usa TLS con verifica del certificato e del nome del server.
- Non servono Node, una compilazione degli asset, Composer sul server o un'importazione SQL manuale: le dipendenze PHP sono incluse e il wizard crea le tabelle.

### 1. Pubblica i file e configura il server web

```bash
git clone https://github.com/lupan77/Eventizer.git
cd Eventizer
```

Il repository è privato: per clonarlo serve un account autorizzato. Nella directory servita dal sito copia **solo** `index.php`, `app/`, `assets/` e `storage/`, includendo i file nascosti dentro `app/` e `storage/`. Non esporre la copia Git, il file con la chiave d'installazione o altri file non necessari. Tra i file dell'applicazione, solo `storage/` deve essere scrivibile dall'utente che esegue PHP.

**Apache.** Abilita `mod_rewrite` e consenti `AllowOverride FileInfo AuthConfig` nella directory del portale, in modo che Apache applichi anche i divieti di accesso dei file `app/.htaccess` e `storage/.htaccess`. Il repository non contiene un `.htaccess` nella root: crealo accanto a `index.php` o integra queste regole nel file già presente:

```apache
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [END]
```

**Nginx.** Integra queste direttive nel virtual host HTTPS esistente, mantenendo attivo il blocco che passa PHP a PHP-FPM. Assicurati che FastCGI passi `HTTPS` a PHP, ad esempio con `fastcgi_param HTTPS $https;` se non è già incluso.

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}

location ^~ /app/ { return 404; }
location ^~ /storage/ { return 404; }
```

Per un'installazione in sottocartella, su Nginx aggiungi il prefisso al `location`, al percorso di fallback e a entrambi i blocchi di protezione. Su Apache colloca il `.htaccess` nella sottocartella del portale. Prima di aprire il wizard verifica che `app/` e `storage/` siano inaccessibili direttamente via HTTP.

### 2. Completa il wizard

1. Genera una chiave per questa installazione con `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`. Nella configurazione riservata del pool PHP-FPM (fuori da Git) imposta `env[EVENTIZER_INSTALLER_KEY] = "<chiave generata>"` e ricarica PHP-FPM. Limita l'accesso al wizard finché non hai completato entrambe le fasi. Apri la home in HTTPS oppure `/installazione` (fallback `index.php?r=setup`) e usa la chiave in entrambi i passaggi. Dopo l'installazione rimuovi l'impostazione e ricarica PHP-FPM.
2. **Collega PostgreSQL.** Indica il nome del portale, host, porta, nome del database, utente, password e modalità TLS. Se la CA non è già nota al client PostgreSQL, indica il percorso del file CA leggibile da PHP. Se il database esiste già, lascia vuoti i campi delle credenziali temporanee. Altrimenti il wizard può crearlo collegandosi al database di servizio `postgres` con un ruolo autorizzato a creare il database e assegnarne la proprietà all'utente applicativo.
3. **Crea il primo amministratore.** Inserisci nome, email e una password di almeno otto caratteri. Il wizard crea lo schema `amv_web` durante la configurazione del database e salva lo stato in `storage/config.php`. Al termine accedi da `/amministrazione`.

### 3. Configura l'email e fai la prima prova

1. In **Amministrazione → Servizio email** attiva **Test** per simulare messaggi di prova e campagne senza spedire email reali. In produzione configura **Exchange Online** con una casella dedicata, un'app Entra ID con certificato e il permesso `Application Mail.Send` circoscritto alla casella. Segui la [configurazione Microsoft 365](Installazione_Eventizer.md#configura-microsoft-365--exchange-online) e prova l'invio dall'amministrazione.
2. In **Comunicazioni → Limiti e link** imposta l'indirizzo HTTPS pubblico completo, inclusa l'eventuale sottocartella. Avvia il worker per elaborare code, promemoria, scadenze e invii programmati. Eseguilo prima manualmente con l'utente di PHP-FPM, ad esempio `sudo -u www-data /usr/bin/php /var/www/eventizer/app/mail-worker.php`. Poi pianificalo ogni minuto in `/etc/cron.d/eventizer`, adattando utente e percorsi:

   ```cron
   * * * * * www-data /usr/bin/php /var/www/eventizer/app/mail-worker.php
   ```

3. Su un'istanza di collaudo separata, crea un evento con dati fittizi. Con Test o Disattivata, invia una richiesta da **Registrati** e apri **Amministrazione → Utenti e ruoli → Richieste di attivazione**. Verifica fuori dal portale che il richiedente controlli l'indirizzo, approva e consegnagli il codice in privato. Il partecipante usa **Attiva con un codice** entro 24 ore e sceglie una password. Iscrivilo all'evento e apri il QR da **I miei eventi** per confermare il check-in dal desk.

| Area | Percorso |
| --- | --- |
| Catalogo e scheda evento | `/eventi`, `/eventi/{slug}` |
| Accesso, registrazione e profilo | `/accedi`, `/accedi/registrati`, `/accedi/profilo` |
| Eventi e biglietti personali | `/i-miei-eventi` |
| Amministrazione | `/amministrazione` |
| Accesso degli operatori | `/area-operativa/accedi` |
| Desk e sponsor | `/desk/{slug}`, `/sponsor/{slug}` |

## Aggiornamenti e backup

Prima di aggiornare, salva un backup del database PostgreSQL e di tutta la directory `storage/` in una destinazione riservata: contiene configurazione, credenziali, file caricati e, se presenti, impostazioni e certificato email. Distribuisci i nuovi file applicativi conservando `storage/` e le regole del server web. L'applicazione applica gli aggiornamenti dello schema al primo accesso; il ruolo PostgreSQL deve poter modificare le tabelle esistenti.

La precedente modalità di prova del portale non è più disponibile. Gli eventi storici di prova restano consultabili in amministrazione ma non sono pubblicabili: duplicali come bozze se vuoi riusarli. I profili preesistenti di prova richiedono una verifica dell'indirizzo prima di essere riutilizzati; se esiste già un profilo ordinario con quella email, questo ha la precedenza. I vecchi ruoli operativi di prova non vengono promossi. Controlla gli amministratori e le assegnazioni già presenti prima dell'aggiornamento. Le configurazioni SMTP legacy non inviano più: seleziona Exchange Online per riprendere gli invii ordinari e verifica le comunicazioni già pianificate con SMTP.

## Licenza

[Apache License 2.0](LICENSE).
