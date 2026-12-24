# Eventizer

Eventizer è un portale in italiano per pubblicare eventi, gestire le iscrizioni e accogliere i partecipanti. Comprende un catalogo pubblico, un'area personale, un pannello di amministrazione, un desk per check-in e badge e un'area riservata agli sponsor. È sviluppato in PHP e JavaScript e usa PostgreSQL.

**Indice:** [Funzionalità](#funzionalità) · [Guida operativa](#guida-operativa) · [Installazione](#installazione) · [Aggiornamenti e backup](#aggiornamenti-e-backup) · [Aprire un file `.zip.age`](#aprire-un-file-zipage) · [Risoluzione dei problemi](#risoluzione-dei-problemi) · [Guida tecnica di approfondimento](Installazione_Eventizer.md)

## Funzionalità

### Gamification

- **Attivazione per evento:** è disattivata per impostazione predefinita. Dalla panoramica dell’evento l’amministratore può attivarla e scegliere le sale Sessionize abilitate. Ogni sala conta come una track; le singole sessioni non assegnano punti.
- **QR per sala:** stampa un QR fisso per ogni sala abilitata. Durante l’evento chi ha già fatto check-in al Desk può scansionarlo e confermare la presenza, senza personale in sala. Il QR può essere condiviso e non costituisce una prova di presenza. Se cambia la sorgente Sessionize o l’identificativo della sala, occorre ristamparlo.
- **Accrediti preimpostati:** 5 punti automatici al check-in, 10 per ogni sponsor diverso che salva il contatto secondo le preferenze di condivisione e 10 per il primo feedback, a prescindere dal voto. La disattivazione ferma i nuovi accrediti senza cancellare lo storico.
- **Missioni (punteggi preimpostati):** Esplora l’evento (15 punti) richiede 2 sponsor e 2 sale diverse; Fuori dal track (10) richiede 2 sale diverse; Anche nel pomeriggio (15) richiede una presenza dalle 12:00, ora italiana; Passaporto Sponsor (15) richiede 4 sponsor diversi. Tutte per uno (20) richiede una sequenza di scansioni che copra tutte le sale abilitate, con almeno 30 minuti tra due scansioni consecutive della sequenza. Le scansioni ravvicinate restano valide per le altre missioni.
- **Classifica:** quando la Gamification è attiva, chi ottiene punti entra automaticamente in classifica, anche con i soli punti del check-in. Non ci sono opzioni per entrare o uscire. Precede chi ha più punti; a parità di punteggio, chi ha raggiunto quel totale per primo. In **I miei eventi → Saldo punti** compaiono totale, missioni e storico. Gli altri iscritti vedono nome, cognome sostituito da `***` e punti; l’amministratore ha una vista con i nomi completi.
- **Azzeramento:** per un evento non archiviato, in **Gamification → Azzera classifica Gamification**, l’amministratore può cancellare punti, missioni completate e scansioni delle sale del solo evento. Rimangono invariati impostazioni, iscrizioni, check-in al desk e statistiche Referral. Le attività già registrate non riaccreditano automaticamente punti.

### Sito pubblico

- **Home e catalogo:** la home mostra fino a quattro eventi pubblicati: prima quelli attivi messi in evidenza, poi gli altri appuntamenti attivi. Sia in **In evidenza** sia in **I nostri eventi**, le schede degli eventi attivi mostrano gli orari di inizio e fine in ora italiana, con la data di fine se diversa da quella di inizio. Gli eventi conclusi occupano solo i posti rimasti nella home; tra questi hanno priorità quelli messi in evidenza. Nel catalogo puoi cercare per titolo o sede e filtrare per tag.
- **Navigazione mobile:** il pulsante **Menu** raccoglie i link disponibili per il proprio ruolo; la ricerca resta visibile anche a menu chiuso.
- **Scheda evento:** descrizione formattata, copertina, date, indirizzo e mappa Google Maps, link per partecipare online, stato delle iscrizioni ed esportazione calendario `.ics`. L'**Immagine social e in evidenza** è condivisa tra le anteprime social, **In evidenza** nella home, **I nostri eventi**, **I miei eventi** e il dettaglio evento su mobile, dove viene mostrata senza ritagli. Su desktop il dettaglio mantiene la copertina. **Condividi** apre il riquadro con le icone **LinkedIn**, **WhatsApp**, **Telegram**, **Mail** e **Copia link**.
- **Sponsor:** tra **Agenda** e **Calendario**, il pulsante **Sponsor** apre una pagina con la stessa testata dell'evento. Gli sponsor attivi sono mostrati in una griglia di quattro per riga su desktop, con il logo (o il nome se manca il logo) e un link al loro sito, se impostato.
- **Informativa cookie:** il banner spiega l'uso dei cookie tecnici e segnala le mappe incorporate di Google Maps. **Accetto** chiude il banner e salva la presa visione nel browser.
- **Informativa privacy:** la pagina pubblica `/privacy`, raggiungibile anche dal footer senza effettuare l'accesso, descrive i trattamenti e i contatti per le richieste sui dati personali.
- **Programma:** importazione in amministrazione della vista JSON **All data** di Sessionize; agenda pubblica per giorno, orario, sala e relatori, con ricerca testuale e filtri per sala o track quando disponibili. Le sessioni plenarie e di servizio restano visibili con il filtro per sala o track. L'importazione va ripetuta quando cambia il programma. L'agenda con sessioni usa margini più stretti per lasciare spazio alle schede; quando è vuota mantiene l'allineamento con gli altri riquadri. Gli orari a lato sono più piccoli del testo base dell'agenda e più vicini alle schede.
- **Aspetto e SEO:** logo, titolo, testi per home e catalogo, tag del footer, metadati e immagini social per evento. Sul dominio di produzione `eventizer.it` sono disponibili sitemap, URL canonici e dati strutturati per le pagine pubbliche; i vecchi slug delle schede pubbliche reindirizzano a quelli nuovi finché non vengono riutilizzati.
- **App web:** aggiunta alla schermata Home su browser compatibili, istruzioni su iPhone e Android e icona personalizzabile. La scansione rapida del Desk può continuare senza rete dopo aver sincronizzato i biglietti.

### Area partecipanti

- **Durata dell'accesso:** la sessione dei partecipanti scade dopo **12 ore di inattività**. Il conto parte dal login e si rinnova quando si usa il portale da autenticati, anche tramite i QR delle sale. Le sessioni operative di Desk e Sponsor non cambiano.
- Da **Accedi** inserisci l'email: se è già presente prosegui con l'accesso, altrimenti completi la registrazione. Partecipanti e operatori senza ruolo Admin o Organizer accedono con un codice numerico di sei cifre inviato tramite **Exchange Online**. La durata predefinita è di 7 minuti; un amministratore può cambiarla (da 3 a 10 minuti) in **Comunicazioni → Servizio email → Codici email**. Vale per i nuovi codici, inclusi quelli di recupero e prima impostazione della password per Admin e Organizer. In **Collaudo - Disabled** non partono email: i nuovi partecipanti possono creare un account senza verifica e accedere con una password temporanea. Riattivato Exchange Online, accedono con il solo codice; la verifica conserva account e iscrizioni e rimuove la password temporanea. Chi aveva già un account con il solo codice non può impostare una password di emergenza. Se parti da un evento, **Crea account e continua** ti porta alla conferma dell'iscrizione o alla lista d'attesa: creare l'account non prenota un posto. Una nuova registrazione senza evento apre il catalogo **Eventi**; l'accesso a un account esistente apre **I miei eventi**.
- **Accesso social:** se configurati e abilitati, i provider Microsoft, Google e LinkedIn compaiono nella pagina di accesso. In fase di registrazione, nome e cognome separati forniti dal provider sono suggeriti e modificabili; se non disponibili, vanno inseriti. Un nuovo account può usare l'email fornita dal provider senza un ulteriore codice; se l'indirizzo manca o viene modificato occorre verificarlo via email. Per associare un provider a un profilo esistente senza identità social servono conferma e codice email. È possibile aggiungere un solo provider per profilo; le associazioni multiple preesistenti restano utilizzabili. Non sono disponibili collegamento o scollegamento dal profilo e resta disponibile l'accesso con email secondo le regole del servizio.
- **Password dimenticata?** Con Exchange Online attivo, solo Admin e Organizer possono reimpostare la password con un codice email di sei cifre. Se il recupero via email non è disponibile, un amministratore può impostare una nuova password da **Utenti e ruoli**, oppure chi gestisce il server può seguire la [procedura di emergenza per un Admin](Installazione_Eventizer.md#recupero-di-emergenza-dellamministratore). Le nuove password richiedono almeno 10 caratteri, una maiuscola, un numero e un carattere speciale tra `. , - _ ! @ # ? $ % & * + ; : =`.
- **Due percorsi di accesso:** da **Iscriviti** si accede o si crea il profilo per proseguire con l'evento selezionato. Da **Accedi** nel menu si entra senza selezionare un evento. Le domande facoltative vengono mostrate solo quando si può confermare l'iscrizione. Dopo la conferma, **Mostra biglietto** apre il QR.
- **Capienza e lista d'attesa:** a capienza raggiunta, la scheda pubblica mostra **Posti esauriti** oppure **Entra in lista d'attesa**, se attiva. I link riservati per Sponsor, Speaker e Staff rispettano gli orari ma consentono l'iscrizione diretta anche oltre capienza. Quando si libera un posto, il primo in coda può confermarlo entro la durata configurata per l'evento (1–168 ore, 24 di default), e comunque prima dell'inizio dell'evento o della chiusura delle iscrizioni. Lo stato e la scadenza sono visibili in **I miei eventi** anche senza email.
- **I miei eventi:** stato di iscrizioni e lista d'attesa, biglietto personale con QR visualizzabile a schermo intero e reinviabile via email. L'annullamento invalida il biglietto, elimina le risposte alle domande personalizzate e libera il posto se non è già stato registrato il check-in. In caso di reiscrizione le domande attive vanno compilate di nuovo.
- **Dettagli, Agenda e Rubrica:** nella scheda della propria iscrizione, **Dettagli** mostra il riepilogo e il biglietto. **Agenda** compare quando c'è un programma sincronizzato da Sessionize e apre una pagina separata con salvataggio delle sessioni e segnalazione di sovrapposizioni. **Rubrica** mostra solo gli sponsor che hanno aggiunto quel partecipante alla propria rubrica dell'evento, con il link al sito se disponibile.
- **Feedback evento:** abilitalo in **Scheda evento → Iscrizioni → Feedback evento**. Si apre 120 minuti dopo l’inizio per impostazione predefinita; puoi cambiare l’attesa per ogni evento (0 per aprirlo all’inizio). Se l’evento termina prima della soglia, si apre alla conclusione. Chi ha fatto il check-in trova **Lascia un feedback** in **I miei eventi** e nel dettaglio dell’iscrizione, anche durante l’evento e fino all’archiviazione. I voti per **Location**, **Organizzazione**, **Qualità sessioni** e **Catering e servizio** sono obbligatori e vanno da 1 a 5. Il commento è facoltativo.
- **Profilo:** aggiorna nome, cognome, azienda o community, ruolo professionale, URL LinkedIn e foto. **Dati Sponsor** gestisce la condivisione per ogni evento. Gli aggiornamenti sono attivi per i nuovi profili, anche quelli creati al Desk, e si possono disattivare da **Profilo → Aggiornamento Eventi**. Una nuova iscrizione a un evento reale, confermata personalmente con un account verificato, riattiva automaticamente gli aggiornamenti disattivati. Le iscrizioni fatte da un operatore non cambiano questa preferenza.

### Amministrazione

- Creazione, modifica, anteprima, duplicazione, archiviazione ed eliminazione degli eventi; checklist di pubblicazione, finestre di iscrizione in ora italiana, capienza, lista d'attesa e attivazione separata di desk e sponsor.
- Gestione di utenti e ruoli: amministratori del portale, **Organizer** per uno o più eventi, operatori desk per eventi assegnati e operatori sponsor per stand assegnati. L'amministratore può anche aggiungere direttamente un partecipante a un evento.
- **Autenticazione social:** in **Amministrazione → Autenticazione** un amministratore globale può abilitare il servizio, i provider configurati e separatamente le nuove registrazioni social. Per configurazione, migrazione e collaudo consulta la [guida OIDC](Installazione_Eventizer.md#accesso-partecipanti-con-openid-connect).
- **Primo accesso social:** nome e cognome disponibili dal provider sono suggeriti separatamente e restano modificabili. I valori mancanti si compilano manualmente; gli accessi successivi non sovrascrivono il profilo.
- **Accesso operativo social:** Admin, Organizer, Desk e Sponsor accedono con il provider senza password o MFA Eventizer. Al login o durante una sessione social valida, gli account storici vengono collegati automaticamente all'operatore con email univoca o con proposta storica compatibile, secondo la scelta dell'amministratore di considerare affidabili gli utenti pregressi. La scheda amministrativa mostra insieme i casi compatibili anche prima del login e li collega quando si salvano profilo o ruoli. La MFA resta obbligatoria per gli accessi locali Admin e Organizer. Revoche, duplicati e conflitti impediscono il collegamento.
- **Iscrizioni automatiche Admin:** senza un profilo verificato e collegato, le iscrizioni restano in attesa ma gli eventi si possono creare e riattivare. Dopo il collegamento sono recuperate per gli eventi disponibili. In **Aree operative** l'amministratore vede gli eventi che richiedono verifica assistita e può riprovare dopo la risoluzione; profili distinti e iscrizioni non verificate non vengono attribuiti per email.
- Negli accessi locali, Admin e Organizer usano **password e codice a sei cifre** generato da Microsoft Authenticator o un’altra app TOTP. Al primo accesso locale configurano l’app e salvano i codici di recupero monouso. Per sostituire il fattore, segui la [procedura di recupero da server](Installazione_Eventizer.md#recupero-di-emergenza-dellamministratore).
- Nella scheda evento, **Link di iscrizione** mostra il link pubblico e consente di generare o sostituire separatamente i tre inviti riservati. La categoria riguarda solo l'iscrizione a quell'evento e non assegna permessi. In **Campi di iscrizione** puoi definire fino a sei domande facoltative di testo e scegliere per ciascuna le categorie a cui mostrarla. Ogni iscrizione parte con risposte vuote. Le risposte sono visibili agli amministratori negli elenchi e nel CSV **Iscritti**, non nel CSV **Presenti** o negli export sponsor.
- Elenchi di iscritti e presenti con esportazione CSV, reinvio del biglietto e report su iscrizioni, presenze, annullamenti, assenze e feedback. In **Gestisci lista d'attesa** gli admin possono riordinare la coda e riservare posti a una o più persone anche oltre capienza; ciascuna deve confermare la propria iscrizione. Dalla scheda evento, **Scarica CSV completo iscritti** include anche le risposte alle domande personalizzate.
- [Contest Referral](#contest-referral): link da condividere e classifica separata per evento, accessibile agli amministratori e agli Organizer degli eventi assegnati.
- Gestione di sponsor, loghi, stand, assegnazioni, pubblicazione degli export e registro dei download; personalizzazione della testata, dell'icona dell'app e del contenuto pubblico.

### Organizer

In **Amministrazione → Utenti e ruoli**, apri la scheda dell'utente, abilita l'account operativo e seleziona uno o più eventi dal menu **Ruolo Organizer per evento**, senza attivare **Amministratore della piattaforma**. Per revocare l'accesso a un evento ancora selezionabile, deselezionalo e salva.

Per trovare un account in **Utenti e ruoli**, digita il nome, il cognome o l'email nella barra di ricerca. L'elenco è vuoto finché non scrivi e si aggiorna durante la ricerca. Se trovi più di 50 risultati, restringi la ricerca prima di scegliere **Gestisci**.

Con **Tutti gli utenti** puoi consultare l'elenco completo, con nome, cognome e le icone per modificare o eliminare l'utente, 50 righe per pagina. Un profilo e un operatore collegati sono mostrati in un'unica riga anche se hanno indirizzi diversi, purché non vi siano account in conflitto. Per eliminare definitivamente un utente devi digitare il suo indirizzo email nella schermata di conferma. Non puoi eliminare l'account con cui sei collegato.

L'eliminazione rimuove il profilo e l'operatore collegato quando l'identità è univoca, anche se hanno indirizzi diversi, insieme alle iscrizioni e alle identità social riconducibili al profilo. Rimuove anche le relative proposte di riconciliazione; se l'utente era solo l'approvatore di una proposta di terzi, la proposta è conservata con i dati dell'approvatore anonimizzati e, se ancora pendente, viene annullata. I blocchi necessari a impedire nuovi collegamenti automatici non autorizzati sono conservati per gli altri utenti coinvolti. Eventuali profili ambigui richiedono una verifica prima della cancellazione. Le copie di backup, le esportazioni, i log esterni e i dati eventualmente presenti in contenuti liberi non sono cancellati automaticamente; alcuni eventi di audit rimangono senza il riferimento diretto all'utente.

Per correggere nome, cognome o indirizzo di un iscritto al portale, apri la sua scheda e usa **Profilo → Salva**. Puoi scegliere di aggiornare anche i nominativi nelle iscrizioni agli eventi non ancora iniziati, escludendo eventi archiviati o conclusi; le iscrizioni senza collegamento al profilo sono aggiornate solo se l'indirizzo è verificato e non viene cambiato. Senza questa scelta, e per gli eventi in corso o passati, i nominativi delle iscrizioni restano invariati. Il nuovo indirizzo non deve essere già associato a un altro profilo o a un'iscrizione; se lo cambi, l'utente dovrà accedere con quello nuovo. Le iscrizioni senza collegamento mantengono l'indirizzo precedente se non era verificato. Biglietti e ruoli restano invariati. Le abilitazioni si modificano a parte in **Ruoli operativi → Salva ruoli**.

Per un nuovo utente operativo inserisci nome e cognome separatamente. Se un operatore esistente non ha un profilo, inserisci entrambi i campi nella sua scheda: il nominativo precedente non viene separato automaticamente. Il profilo creato deve verificare l'indirizzo email; i biglietti delle nuove assegnazioni restano in attesa fino alla verifica o alla scadenza dell'evento. La verifica avviene usando un codice email per l'accesso oppure per impostare o reimpostare la password operativa. Gli operatori storici che accedono prima di completare il profilo possono inserirvi nome e cognome.

Se per lo stesso evento esiste già una vecchia iscrizione non collegata a un profilo, un account con email non verificata deve verificare l'indirizzo prima di iscriversi o ricevere una nuova assegnazione per quell'evento. Dopo la verifica ripeti l'operazione: l'iscrizione esistente viene riutilizzata.

Accedendo con password e Authenticator da `/area-operativa/accedi`, l'Organizer trova **Eventi assegnati** nel menu e in **Aree operative**. Può modificare i contenuti e la pubblicazione nel catalogo, gestire iscrizioni, agenda, desk e configurazione degli stand sponsor, e consultare i report dei soli eventi assegnati. L'accesso al Desk richiede che il Desk dell'evento sia abilitato; per entrare nell'area riservata di uno stand serve anche l'assegnazione come operatore sponsor. L'Organizer non può gestire utenti o ruoli, creare, duplicare, archiviare o eliminare eventi, scegliere gli eventi in evidenza in home né accedere alle campagne o alle impostazioni del portale. Le schede degli eventi pubblicati restano consultabili da chiunque nel catalogo.

L'Organizer può modificare nome, logo e stato degli stand esistenti e generare i link riservati per il proprio evento. Non può cambiare direttamente la categoria di una persona. Solo un amministratore della piattaforma può creare lo sponsor, gestire le assegnazioni da **Amministrazione** e abilitare o pubblicare per sette giorni i CSV estesi. Gli operatori già assegnati possono aggiungere o rimuovere colleghi da **Configurazione**, nei limiti descritti sotto. I CSV operativi delle liste **Iscritti** e **Partecipanti presenti** restano disponibili all'Organizer per gli eventi assegnati.

### Desk e sponsor

- **Desk:** accesso con account assegnato o PIN a quattro cifre configurato per l'evento; ricerca per nome, email, azienda o QR; scansione da fotocamera, lettore 2D in modalità tastiera o inserimento manuale. L'operatore conferma il check-in e può registrare arrivi senza iscrizione, gestire un'eccezione alla capienza e registrare la consegna del badge.
- **Badge:** etichette singole, in lotti o ristampabili con lo stesso QR e la categoria dell'evento (**Attendee**, **Speaker**, **Sponsor** o **Staff**); stampa dal browser o salvataggio in PDF nel formato orizzontale 100 × 62 mm. **Tutte le etichette** e **Lotti di stampa** usano lo stesso criterio di unicità della coda condivisa. Il lotto conserva l'ordine dei partecipanti e usa il record valido al momento della stampa. La coda distingue la preparazione dalla conferma della stampa fisica; i contatori si aggiornano mentre il desk è aperto.
- **Cerca partecipante** si aggiorna mentre scrivi o imposti filtri. In **Nuovo arrivo**, **Registra arrivo** richiede nome, cognome, email e conferma dell'informativa; crea o collega il profilo del portale, iscrive all'evento e salva la presenza. La condivisione sponsor segue il default delle nuove iscrizioni. Il check-in di un iscritto non cambia le preferenze già salvate. Se il nuovo arrivo supera la capienza, serve una seconda conferma.
- **Sponsor:** la navbar dello stand include **Eventi Sponsor**, **Stand dell’evento** e **Configurazione**. Nel riquadro dello stand compare il logo oppure, se manca, il nome centrato dello sponsor. Le schede, nell’ordine, sono **Scansiona**, **+** (Aggiungi contatto), **Rubrica** e **Riepilogo**. Aprendo uno stand attivo, su mobile si apre **Scansiona** e su desktop **Rubrica**. Gli export estesi distinguono gli iscritti dai soli presenti e richiedono abilitazione, pubblicazione e consenso.
- Lo sponsor può compilare azienda e ruolo durante l'acquisizione o, in seguito, con **Completa azienda e ruolo** nella scheda del contatto. I campi sono facoltativi e compaiono solo se mancano nel profilo verificato del partecipante, anche se l'iscrizione riporta già quei dati. L'aggiornamento non sovrascrive valori già presenti nel profilo globale e non modifica l'iscrizione.

### Email e comunicazioni

- Invio di codici di accesso, biglietti con QR, notifiche di annullamento, offerte dalla lista d'attesa e promemoria configurabili da 1 a 30 giorni prima dell'evento. Con Exchange Online, gli admin attivi ricevono un avviso per ogni nuovo ingresso in lista e per ogni iscrizione su invito oltre capienza.
- Comunicazioni agli iscritti a un evento o agli account verificati con avvisi attivi, con conteggio prima del salvataggio, bozze, riepilogo prima della conferma, invio in coda o programmato e report CSV per destinatario. **Scrivi agli iscritti** apre l'editor con l'evento preselezionato. Comunicazioni e promemoria condividono editor, anteprima e invio di prova del testo corrente; le immagini caricate sono disponibili solo nelle comunicazioni. L'accettazione da parte di Microsoft Graph non certifica il recapito.
- Modalità **Collaudo - Disabled** ed **Exchange Online**. Con l'invio disattivato non partono email; lo stato precedente **Test** viene trattato come **Collaudo - Disabled**. Le notifiche operative per gli indirizzi verificati possono restare in coda nei limiti della loro scadenza.

## Guida operativa

### 1. Prepara e pubblica un evento

1. In **Amministrazione → Nuovo evento** inserisci titolo, slug (la parte finale dell'URL), località, indirizzo, inizio e fine. Per un evento online aggiungi il relativo URL. Puoi riutilizzare uno slug dopo averlo cambiato nell'evento precedente o dopo aver eliminato definitivamente quell'evento. Finché resta libero e l'evento originale è pubblicato, i vecchi link a scheda, iscrizione (anche con invito), area personale dell'evento, annullamento e biglietto reindirizzano al nuovo indirizzo. Non riassegnare uno slug se i link già distribuiti devono continuare a portare all'evento originale.
2. Compila la descrizione con l'editor. Per l'immagine di intestazione usa preferibilmente **1200 × 400 px** (3:1). Per la mappa usa l'indirizzo oppure incolla il collegamento di incorporamento di Google Maps. In **Pubblicazione → SEO - Immagine in evidenza** puoi impostare titolo, descrizione, tag e caricare una sola immagine da **1200 × 630 px** (consigliati; JPG, PNG o WebP fino a 4 MB) con testo alternativo. Se omessa, viene usata la copertina, quando disponibile.
3. Imposta capienza, finestra di iscrizione (ora italiana) e lista d'attesa. Se non imposti una finestra, le iscrizioni sono disponibili dalla pubblicazione alla fine dell'evento. L'apertura del **Desk**, quella dell'**Area Sponsor** e la scelta di mettere l'evento in evidenza sono indipendenti.
4. In **Campi di iscrizione**, scrivi fino a sei domande di testo, seleziona **Mostra domanda** per ciascuna da attivare e scegli una o più categorie: **Partecipante**, **Sponsor**, **Speaker** o **Staff**. Le domande esistenti restano visibili a tutte le categorie finché non modifichi la selezione. Disattivare una domanda o cambiarne le categorie non cancella le risposte esistenti, mentre annullare un'iscrizione cancella le relative risposte. Una domanda non si può rinominare finché ci sono risposte salvate.
5. Salva la bozza. Verifica la pagina con **Anteprima pubblica** e **Controlli prima della pubblicazione**. Quando è pronta, attiva **Pubblica nel catalogo** e verifica **Apri pagina pubblica**.

In **Pubblicazione → Supportaci** puoi abilitare il pulsante **♡ Supportaci** nel menu pubblico dell'evento su desktop e su mobile. Il pulsante è disattivato per impostazione predefinita. Il codice `U0C32CAR2A` è già compilato; puoi sostituirlo con un altro codice o incollare lo snippet **Widget_2** da cui Eventizer estrae il codice. Il pulsante apre Ko-fi senza caricare script esterni sulla pagina dell'evento.

In **Pubblicazione → Gestione evento**, **Segna come concluso** chiude le iscrizioni senza cambiare le date salvate. Alla fine prevista, oppure dopo la conclusione manuale, il sito mostra **Evento concluso** al posto di data e ora.

L'amministratore può **Archiviare** un evento per nasconderlo dal sito e dall'area partecipanti. Admin, organizer assegnati e operatori con accesso a desk o stand continuano a consultare i dati autorizzati; per riabilitare l'evento occorre prima **Rimuoverlo dall'archivio**. Se l'evento è ancora in programma o in corso, il ripristino riallinea le iscrizioni Staff degli amministratori attivi. Il desk resta disattivato dopo il ripristino: puoi riabilitarlo dalla scheda **Desk**. Per consultare il desk archiviato si usa l'account operativo, non il PIN.

**Elimina evento** non richiede l'archiviazione. La pagina di conferma avvisa che l'operazione è irreversibile e richiede un codice di otto cifre generato al momento. Vengono rimossi i dati legati all'evento, incluse iscrizioni, presenze, badge, contatti, campagne e messaggi tracciati per quell'evento. Gli utenti e i profili globali rimangono; le email già consegnate non possono essere ritirate. Per le email anteriori alla migrazione, il collegamento può essere recuperato solo quando il riferimento all'evento è ancora presente.

Se il database non risponde al salvataggio, il modulo di recupero conserva i dati inviati nella pagina corrente. Quando il portale torna disponibile, usa **Controlla lo stato dell’evento** per aprire in un'altra scheda l'evento esistente o, per un nuovo evento, l'elenco in amministrazione. Verifica se il salvataggio è riuscito prima di riprovare. Le immagini selezionate vanno caricate di nuovo.

### 2. Distribuisci i link e carica il programma

| Link di iscrizione | Uso | Comportamento |
| --- | --- | --- |
| **Partecipante** | Diffondi la scheda `/eventi/{slug}` | Richiede iscrizioni aperte e disponibilità; propone la lista d'attesa se attiva. Il badge riporta **Attendee**. |
| **Sponsor**, **Speaker**, **Staff** | Genera e invia ogni link riservato da **Link di iscrizione** | Permette una nuova iscrizione con la categoria del link, anche a capienza raggiunta ma entro la finestra di iscrizione. Non modifica un'iscrizione già attiva e non assegna accessi operativi. |

I nuovi link riservati usano cinque caratteri alfanumerici dopo `?invito=` e distinguono maiuscole e minuscole. I link precedenti restano validi finché non li rigeneri. Rigenerare un link non cambia le iscrizioni esistenti. Ogni modulo mostra solo le domande attive per la categoria del link usato. Dopo la conferma, verifica il QR nel dettaglio in **I miei eventi**. Nell'elenco **Iscritti**, l'icona a busta reinvia il biglietto con lo stesso QR; l'icona a catena apre il profilo LinkedIn, se disponibile. Un annullamento invalida il biglietto e un'eventuale nuova iscrizione ne genera uno nuovo.

Se l'evento è pieno, entrare in lista non conferma l'iscrizione e non chiede le risposte. Compila le domande attive quando confermi il posto riservato. In **Gestisci lista d'attesa** l'admin può spostare una persona su o giù, oppure selezionare più persone nella stessa pagina e offrire loro un posto anche oltre capienza. La riserva resta valida fino alla scadenza indicata, anche se nel frattempo entra qualcuno con un link riservato o al Desk.

Per il programma, salva l'ID o l'URL **All data** nella sezione **Agenda Sessionize**. Il [worker Sessionize](Installazione_Eventizer.md#agenda-sessionize), se pianificato sul server, importa gli aggiornamenti circa ogni 15 minuti per gli eventi in programma o in corso. **Aggiorna da Sessionize** resta disponibile per forzare l'importazione. Le sessioni devono rientrare nelle giornate dell'evento (ora italiana). La pagina mostra l'ultimo tentativo e l'ultimo aggiornamento riuscito; un errore di Sessionize non sostituisce l'ultima agenda valida. Da **I miei eventi**, apri un'iscrizione e scegli **Agenda**: puoi cercare e salvare sessioni, rivederle nella scheda **Sessioni salvate** accanto ad **Agenda** e individuare orari sovrapposti.

#### Contest Referral

1. Per un evento pubblico non concluso, aggiungi `/ref={referral}` all'indirizzo della scheda evento. Esempio: `https://eventizer.it/eventi/globalazure-collabdays-2027/ref=Team%20Verde`. Non serve creare prima il referral: puoi scegliere fino a 120 caratteri, distinguendo maiuscole e minuscole. Codifica gli spazi e gli altri caratteri riservati dell'URL.
2. Condividi un link con uno slug diverso per ciascun concorrente. Chi lo apre arriva direttamente alla scheda pubblica dell'evento e può iscriversi normalmente.
3. Dalla gestione dell'evento, apri **Referral** subito dopo **Pubblicazione**. La classifica è ordinata per totale decrescente: 1 punto per clic valido e 5 per iscrizione attiva con email verificata. La sola lista d'attesa non dà punti e un'iscrizione annullata non li mantiene.

| Ref | Clic | Iscritti | Totale |
| --- | ---: | ---: | ---: |
| Team Verde | 1 | 1 | 6 |

Vale il primo clic per evento da ciascun browser (cookie) e indirizzo IPv4 o prefisso IPv6 `/64`, anche tra referral diversi. Un clic può essere associato a una sola nuova iscrizione, completata dallo stesso browser, e ogni account può contribuire una sola volta per evento. Il conteggio è automatico anche aprendo il link dalla barra degli indirizzi, se il browser segnala una navigazione alla pagina. I precaricamenti riconoscibili non contano; se il clic non è valido, ad esempio perché la rete è già stata conteggiata, la scheda dell'evento si apre comunque. Il controllo può accorpare utenti su reti condivise e non garantisce l'assenza di frodi. Il report non mostra gli IP: la tabella conserva identificatori pseudonimi, non gli indirizzi in chiaro. Dietro un proxy, configura il server web perché `REMOTE_ADDR` contenga l'indirizzo del visitatore proveniente soltanto da proxy fidati.

L'attribuzione sopravvive all'accesso al portale nella stessa sessione anche se il browser non conserva il cookie Referral. L'indirizzo IP da solo non basta per collegare un'iscrizione a un clic.

Sotto il box **Referral**, scegli **Azzera statistiche Referral** e conferma per cancellare clic e attribuzioni del solo evento. Per un evento pubblico non concluso, puoi riaprire lo stesso link dallo stesso browser e dalla stessa rete e ricaricare la classifica per vedere il nuovo clic. Le iscrizioni restano intatte e non vengono attribuite retroattivamente: per provare anche i cinque punti, usa un account con email verificata che non si è mai iscritto all'evento.

#### Attiva Gamification e stampa i QR per le sale

1. Dalla **Panoramica** dell'evento, apri **Configura Gamification**, seleziona **Abilita Gamification** e spunta le sale da includere nelle missioni. In **Accrediti e missioni** puoi modificare i punteggi preimpostati (da 0 a 1000). Usa 0 per non assegnare punti a una voce; le visite agli sponsor contano comunque per le missioni abilitate. I punti già assegnati non cambiano.
2. Salva e apri **QR da stampare per sala**. I QR hanno il doppio dei pixel per lato, a parità di dimensioni di stampa. Stampa e affiggi all'ingresso il QR di ogni sala abilitata.
3. I partecipanti fanno il normale check-in al Desk. Alla sala, scansionano il QR con il telefono, accedono a Eventizer se necessario e selezionano **Registra partecipazione**. Il progresso delle missioni compare in **I miei eventi → Saldo punti**.

Se configurati, **Apple Wallet** e **Google Wallet** permettono di salvare lo stesso QR del badge da **I miei eventi → Mostra QR** o dal link **Salva il biglietto nel Wallet** nell'email. Serve una connessione per aggiungerlo; una volta salvato lo puoi mostrare al Desk anche offline. Annullare l'iscrizione invalida il QR al Desk, anche se il pass rimane sul telefono. Vedi [come attivare i Wallet](Installazione_Eventizer.md#biglietti-in-apple-wallet-e-google-wallet).

### 3. Prepara postazioni, ruoli e stand

| Ruolo | Come si assegna | Ambito |
| --- | --- | --- |
| **Amministratore** | **Utenti e ruoli → Gestisci** o **Aggiungi utente** | Impostazioni del portale, eventi, account, assegnazioni, report e comunicazioni. |
| **Organizer** | **Utenti e ruoli → Gestisci → Ruolo Organizer per evento** | Gestione degli eventi assegnati, senza amministrazione del portale né assegnazione di ruoli. |
| **Operatore desk** | Assegna gli eventi in **Utenti e ruoli**, oppure configura un PIN di quattro cifre per l'evento | L'account apre le aree assegnate; il PIN apre solo il desk selezionato ed è soggetto al limite di tentativi configurato. |
| **Operatore sponsor** | **Sponsor → Utenti associati** oppure **Utenti e ruoli** | Solo gli stand assegnati. Uno stand può avere più operatori e un operatore più stand. |

**Sponsor**, **Staff** e **Speaker** sono categorie per il singolo evento, non permessi operativi. L'Admin può modificarle da **Iscritti**; il link riservato può assegnarle al momento dell'iscrizione. Assegnare **Desk oppure Organizer** assegna anche **Staff**; assegnare uno stand come Admin assegna **Sponsor**. Se la persona non è ancora iscritta, il portale la iscrive e accoda la normale email di conferma. Per le nuove iscrizioni Staff propone anche le domande facoltative al primo accesso.

Il badge mostra una sola categoria: **Speaker → Staff → Sponsor → Attendee**, in quest'ordine. Gli Admin attivi fanno eccezione e hanno sempre **Staff**. Per esempio, Speaker + Staff stampa **Speaker**, mentre Staff + Sponsor stampa **Staff**. La priorità riguarda la stampa, non revoca ruoli o categorie: una persona con badge Speaker o Staff può mantenere la categoria Sponsor ed essere aggiunta allo stand.

In **Amministrazione → Utenti e ruoli → Gestisci**, il riquadro **Ruolo staff per evento** è accanto a **Ruolo Organizer per evento**. Seleziona gli eventi e premi **Salva utente** per salvare insieme le assegnazioni Staff e i ruoli operativi. Per chi non è già iscritto, il portale conferma l'iscrizione, accoda la normale email di conferma e al primo accesso propone le domande facoltative configurate per Staff. Assegnare solo Staff non attiva un account operativo. La persona può proseguire senza rispondere e le risposte a domande non mostrate restano invariate. Togliere la categoria Staff non annulla l'iscrizione.

Gli amministratori attivi sono iscritti automaticamente agli eventi non di prova ancora operativi, senza check-in automatico. Se duplichi un evento passato, l'iscrizione Staff nella copia avviene quando salvi le nuove date e la bozza torna operativa. La migrazione introdotta nello schema 12 allinea le assegnazioni esistenti senza inviare email retroattive; per gli eventi conclusi o archiviati non crea né riattiva iscrizioni.

La categoria del badge è distinta dal ruolo: avere **Staff** o **Sponsor** non concede l'accesso al Desk o a uno stand. Se revochi sia Desk sia Organizer per un evento, si perde lo Staff derivato da quei ruoli, non quello assegnato separatamente. L'iscrizione resta attiva e il badge usa la categoria applicabile con priorità più alta. I menu dei ruoli mostrano solo eventi reali, non archiviati e non ancora conclusi; **Salva utente** non modifica le assegnazioni degli eventi esclusi.

Per Admin e Organizer, con **Exchange Online** e il worker attivi puoi lasciare vuoto il campo della nuova password: al primo accesso l'utente può scegliere la propria dopo aver verificato l'email. Se l'invio è disattivato, l'amministratore deve impostare la prima password. Gli altri operatori non usano password.

Se imposti la prima password partendo dal Desk, da uno stand o da un'iscrizione, accedi poi con la nuova password e Authenticator: il portale riprende il percorso iniziale se è ancora disponibile per il tuo account. Se non puoi più iscriverti perché l'evento non è disponibile, le iscrizioni non sono aperte o l'invito è stato sostituito, trovi il motivo in **I miei eventi**.

In **Amministrazione → Iscritti**, usa **Cerca iscritti** per filtrare l’elenco per nome, cognome, email, azienda o ruolo. Accanto a ogni nominativo trovi le azioni disponibili: reinvia il biglietto, stampa o ristampa il badge, annulla l’iscrizione. Il link LinkedIn resta nel CSV, ma non nella tabella.

Per annullare una sola iscrizione, apri il cestino accanto al nominativo, spunta la conferma e premi **Conferma annullamento**. Il check-in già registrato resta nel report e le iscrizioni agli altri eventi non cambiano. Per rimuovere invece account, ruoli, iscrizioni e presenze da tutti gli eventi, usa **Utenti e ruoli → Gestisci → Elimina utente globale** e conferma digitando l’email. L’indirizzo potrà registrarsi di nuovo. Gli invii già partiti, i backup e i file già esportati non vengono ritirati.

### 4. Gestisci l'accoglienza e la consegna dei badge

1. Apri il desk dell'evento: su mobile si apre **Scansiona QR**, su desktop **Cerca partecipante**. In **Cerca partecipante** puoi cercare per nome, email, azienda o codice QR oppure usare i filtri per categoria, check-in e consegna. I sei contatori si aggiornano ogni 15 secondi mentre la pagina è visibile; su mobile sono disposti su due righe da tre.
2. Su mobile **Scansiona QR** mostra la fotocamera e il risultato della scansione. Su desktop usa il lettore 2D nel campo **Codice biglietto** oppure apri **Scansiona QR**. Il check-in avviene senza una seconda conferma; su desktop compaiono nome, stato della coda e **Stampa badge**. Se il server conferma che la presenza era già registrata, su entrambi compare **Ristampa badge**, che apre direttamente il dialogo di stampa senza registrare una seconda presenza.
3. Per chi non è iscritto usa **Nuovo arrivo**: non passa dalla lista d'attesa. Mostra l'informativa e registra l'arrivo. Il partecipante può accedere al portale con la stessa email e trovare l'evento in **I miei eventi**. Un nuovo profilo verifica l'email con il codice di accesso di Exchange Online; senza Exchange Online, un amministratore gestisce l'attivazione da **Utenti e ruoli**. Se il nuovo arrivo supera la soglia delle presenze effettive, il Desk mostra il conteggio e richiede **Conferma arrivo oltre capienza**. Iscrizioni senza check-in, posti riservati e badge consegnati non determinano l'avviso. Gli arrivi da desk hanno badge **Attendee**.
4. Prepara un'etichetta singola o un lotto numerato. **Stampa o salva PDF** apre la stampa del browser: usa **100 × 62 mm**, orientamento orizzontale. Solo un amministratore può modificare la categoria dal menu **Categoria** nei risultati del Desk o negli elenchi **Iscritti** e **Presenti**, poi ristampare il badge con lo stesso QR. La ristampa non conferma la stampa fisica: per allineare la coda fra le postazioni, prendi in carico il badge, conferma la stampa e registra la consegna in **Coda badge**.

Desk, capienza, report e coda badge contano una persona una sola volta per evento, usando l'email normalizzata del profilo o del nominativo. Per i dati storici senza email ogni nominativo resta distinto. Se un duplicato ha già un badge consegnato, l'altra riga non riapre il lavoro. Annullare un'iscrizione dopo il check-in non cancella la presenza; un nuovo arrivo con la stessa email non viene registrato di nuovo. Lotti e ristampe sono in **Coda badge**. Il responsabile può aprire **Stato postazioni** dalla scheda **Panoramica** di **Gestisci evento**.

**Azzera preparazione etichetta** non annulla la conferma di stampa fisica nella coda.

**Scansione mobile con coda offline.** Prima dell'accoglienza apri **Scansiona QR** con la rete attiva e attendi che **Apri fotocamera** sia disponibile. Se un QR manca dall'elenco locale e sei online, il Desk aggiorna l'elenco e riprova la stessa scansione. Tieni aperta la pagina: fuori rete puoi acquisire i QR già sincronizzati e la schermata indica che la scansione non è ancora confermata. L'elenco dura fino a 12 ore dall'ultimo aggiornamento e resta solo in memoria. La coda (fino a 500 scansioni) resta invece nel browser per lo stesso evento e account, anche se la pagina si chiude. Dopo la riapertura serve la rete per ricaricare l'elenco. Non cancellare i dati del sito prima dello svuotamento della coda.

Al ritorno della rete il Desk verifica la sessione dell'operatore e invia automaticamente le scansioni con il token CSRF aggiornato. Per accodare un QR nel browser non serve una verifica online. Il contatore mostra quante scansioni sono in attesa; solo dopo la risposta del server viene mostrato **Presenza registrata**. Il server tollera fino a 5 secondi di anticipo dell'orologio del dispositivo rispetto al proprio. Le scansioni respinte restano nel browser sotto **Scansioni da verificare** anche dopo aver ricaricato la pagina. Usa **Cerca per nome** e, dopo il controllo, **Segna come verificata**. Nuovi arrivi, ricerca, scansione desktop, etichette e consegna richiedono la connessione. In **Amministrazione → Evento → Postazioni Desk** il coordinatore vede ultimo contatto, coda dichiarata dalla postazione, possibili duplicati e scansioni rifiutate, comprese quelle con orario non valido.

Se il Desk è già chiuso o l'evento è archiviato, torna alla pagina di scansione oppure apri **Recupera scansioni** da **Aree operative** sullo stesso browser. Accedi con lo stesso account operatore ancora autorizzato, non con il PIN. La pagina sincronizza la coda senza riaprire la fotocamera né scaricare l'elenco dei biglietti. La presenza usa l'ora acquisita dal dispositivo; per gli eventi archiviati la scansione deve risalire a una giornata dell'evento. I punti di check-in sono riconosciuti anche dopo l'archiviazione se l'ora è precedente o uguale a quella di archiviazione registrata. Le richieste dei client precedenti senza orario conservano il comportamento precedente.

### 5. Scegli la comunicazione o l'esportazione giusta

In **Iscrizioni → Promemoria**, imposta un anticipo da 1 a 30 giorni per vedere la data prevista; lascia il campo vuoto per disattivare l'invio. L'orario previsto è calcolato nel fuso `Europe/Rome`. Se è trascorso da meno di 24 ore, il form indica **Invio imminente** e il worker può ancora recuperare l'invio; da 24 ore in poi il form indica **Non verrà inviato**. Il promemoria è destinato agli iscritti che non hanno ancora effettuato il check-in.

Scegli **Usa il messaggio standard** o **Personalizza messaggio**. Se torni al messaggio standard e salvi, il form chiede conferma prima di eliminare il testo personalizzato già salvato. Se annulli, il form non salva e riapre l'editor senza perdere il testo. Dopo il primo salvataggio dell'evento, l'anteprima usa il testo corrente e i dati salvati, con dettagli, link e un QR di esempio. **Feedback evento** ha impostazioni separate e riguarda chi risulta presente.

Per un messaggio manuale usa **Scrivi agli iscritti** nella scheda evento, oppure crea una bozza da **Comunicazioni**. Scegli fra iscritti a un evento e account verificati con avvisi attivi. L'editor delle campagne permette anche fino a tre immagini JPG o PNG da 500 kB ciascuna.

In **Comunicazioni → Limiti e link**, l'indirizzo pubblico HTTPS è obbligatorio per le comunicazioni agli iscritti al portale. Il link di disiscrizione è un'opzione separata, disattivata per impostazione predefinita.

Quando scegli il pubblico, il conteggio compare anche prima di salvare. L'anteprima mostra mittente, oggetto e corpo; su mobile si apre con **Mostra anteprima email**. Con Exchange Online attivo, **Invia prova** manda il messaggio corrente, immagini comprese, solo all'indirizzo amministrativo indicato. L'oggetto inizia con `[TEST]`; la prova non salva la bozza e non include il link di disiscrizione.

Per l'invio ai destinatari, usa **Salva bozza**, scegli **Appena possibile** o **Programma invio**, poi seleziona **Rivedi e invia**. Controlla evento, pubblico, conteggio, mittente e orario in fuso italiano prima di confermare. Se nel frattempo cambiano il conteggio o il mittente, rivedi l'invio dalla bozza. Puoi annullare una campagna programmata prima dell'avvio. Il sistema ricalcola i destinatari all'avvio e ne verifica l'idoneità prima dell'invio. Nel report **Accettate dal servizio** significa che Microsoft Graph ha preso in carico le email, non che sono arrivate: per il recapito consulta **Message trace** in Exchange.

In **Comunicazioni → Storico**, sotto l'elenco, **Gestisci storico** mostra quante comunicazioni concluse e quanti report verranno eliminati. Le email già inviate non vengono ritirate. Se alcuni file immagine non vengono rimossi, **Riprova la pulizia delle immagini** resta disponibile nella stessa sezione anche quando lo storico è vuoto.

| Esportazione | Cosa contiene e quando usarla |
| --- | --- |
| **Report → Scarica CSV iscritti al portale** | Un profilo per riga, con identificativo, nome, cognome, email, azienda, ruolo, LinkedIn, presenza della foto, verifica email, preferenze sugli aggiornamenti e indicazione dei profili di test. Non include credenziali né il contenuto delle foto. |
| **Report → Scarica CSV iscritti all’evento** | Seleziona un evento, anche archiviato. Una riga per iscritto, con stato, date di check-in e annullamento e risposte facoltative conservate. Prima della fine, gli iscritti senza check-in risultano **In attesa di check-in**; dopo, **Assente**. Le presenze storiche senza iscrizione non sono incluse. |
| **Scarica CSV completo iscritti** | Iscrizioni attive con dati anagrafici, professionali e LinkedIn, evento, categoria e risposte alle domande personalizzate. |
| **Presenti → Esporta CSV** | Persone con check-in, compresi gli arrivi da desk; non include le risposte facoltative. |
| **Report evento → Esporta report CSV completo** | Solo per gli amministratori: una riga per persona, compresi assenti, cancellati e arrivi registrati al Desk. Include dati anagrafici, professionali, LinkedIn, categoria, domande facoltative, origine, stato e date disponibili. Voti e commenti del questionario sono in un CSV separato. |
| **Report evento → Esporta riepilogo CSV** | Amministratori e organizzatori degli eventi assegnati vedono il numero di risposte e le medie per voce nella pagina e nel riepilogo CSV, senza le singole risposte. |
| **Report evento → Esporta feedback CSV** | Solo per gli amministratori: tutte le risposte dell’evento con nome, cognome ed email del profilo, voti per voce e commento. I voti complessivi storici sono inclusi nel CSV ma non entrano nelle medie per voce. |
| **CSV dei contatti dello stand** | Solo contatti acquisiti dal proprio stand, presenti e con condivisione autorizzata; include **Note**, **Tag**, **Assegnatario**, **Stato** e **data, ora italiana e modalità dell’appuntamento**. Le colonne dell’appuntamento restano vuote se non è stato fissato. Esporta tutta la rubrica, indipendentemente dalla ricerca a video. |
| **CSV sponsor Iscritti / Soli presenti** | Il primo include gli iscritti consenzienti, anche assenti se hanno autorizzato la condivisione senza check-in. Il secondo include solo chi ha fatto check-in, compresi gli arrivi da desk, sempre con consenso. Le autorizzazioni precedenti restano limitate alla presenza fino a nuova conferma in **Dati Sponsor**. Entrambi richiedono l'abilitazione per stand e la conclusione dell'evento; l'admin può pubblicarli per sette giorni. Non includono le risposte personalizzate. |
| **Report comunicazione** | Stato, esiti e tentativi per indirizzo. In caso di **Esito da verificare**, controlla prima Exchange per evitare un invio duplicato. |

I CSV sponsor (Rubrica, Iscritti e Soli presenti) usano azienda e ruolo del profilo verificato, se compilati; per ogni campo mancante usano il dato registrato per l'evento.

La sezione **Report**, dopo **Comunicazioni**, è riservata agli amministratori del portale. Il CSV degli iscritti a un evento si chiama `report-iscritti-evento.csv`, mentre dalla scheda evento si scarica `report-completo-evento.csv`. Nel report completo, **Presente** indica un check-in registrato, salvo che lo stato sia **Cancellato**. I nuovi arrivi registrati al Desk compaiono con **Origine: Iscrizione**, perché il Desk crea anche l'iscrizione; **Origine: Desk** identifica le presenze storiche senza iscrizione. **Assente** indica un iscritto attivo senza check-in alla data dell'export. **Cancellato** indica un'iscrizione non più attiva: se la persona ha fatto check-in, la data rimane visibile. Una reiscrizione valida prevale sull'annullamento precedente. Le risposte facoltative eliminate all'annullamento non vengono ripristinate: le relative celle restano vuote.

Nello stand assegnato puoi scansionare il QR, digitare il codice del badge o premere **+** e cercare per nome o cognome. La ricerca si aggiorna mentre scrivi e mostra solo partecipanti presenti che hanno autorizzato la condivisione. Seleziona la persona, completa azienda e ruolo se mancanti e concordati, aggiungi una nota privata facoltativa e premi **Registra contatto**. Se la persona è già in rubrica, si apre la scheda esistente senza creare un duplicato. Dalla scheda puoi aggiornare il follow-up o premere **Scansiona un altro badge**.

L'amministratore crea lo sponsor e assegna il primo utente da **Utenti associati** oppure da **Utenti e ruoli**. L'assegnazione amministrativa attribuisce la categoria **Sponsor** per quell'evento e, se necessario, iscrive la persona e accoda la conferma. Per un evento non archiviato, il menu operativo **Sponsor** compare se l'account operativo attivo è assegnato ad almeno uno stand abilitato in un evento con l'Area Sponsor attiva. Nell'editor dell'evento, apri la scheda **Sponsor**, seleziona **Abilita Area Sponsor** e premi **Salva evento**. Lo stato dello stand si controlla da **Modifica sponsor → Stand abilitato**. Un amministratore che associa il proprio account da **Utenti associati** può proseguire nella stessa sessione.

Il sito web è facoltativo e si può inserire alla creazione o in **Modifica sponsor**. Se è impostato, nello stand si apre cliccando sul logo o, se non c'è un logo, sul nome dello sponsor. Da **Configurazione**, ogni membro può aggiornare logo e sito aziendale e aggiungere colleghi. Digita il nome o il cognome, seleziona una persona e premi **Conferma aggiunta allo stand**. La ricerca propone solo colleghi idonei con categoria Sponsor nello stesso evento e non ancora associati; possono comparire anche se il loro badge riporta una categoria più prioritaria. Un operatore sponsor accede con il codice inviato via Exchange Online, a meno che il suo account richieda già la 2FA perché è Admin o Organizer.

Nell'elenco **Sponsor** di un evento non archiviato, gli amministratori e gli Organizer assegnati possono scegliere **Disattiva sponsor** o **Riattiva sponsor**. La disattivazione nasconde lo sponsor dalla pagina pubblica e blocca l'accesso allo stand senza perdere associazioni, contatti o download registrati. **Elimina sponsor** è riservato agli amministratori e richiede conferma: è disponibile solo se lo stand non ha contatti né download registrati. L'eliminazione rimuove lo stand e le sue associazioni, ma non gli account o le iscrizioni all'evento.

Da **Utenti dello stand**, scegli **Rimuovi** accanto a un collega e premi **Conferma rimozione**. L'account, l'iscrizione, la categoria Sponsor e gli accessi agli altri stand restano invariati. I suoi incarichi di follow-up in quello stand vengono liberati, ma i contatti e le note restano. Non puoi rimuovere te stesso. Per un evento concluso ma non archiviato non si possono aggiungere nuovi membri; gli stand degli eventi archiviati sono in sola lettura.

Puoi aggiungere un appuntamento facoltativo durante la registrazione del contatto o dalla sua scheda in **Rubrica**. Indica data, ora italiana e modalità **In presenza** o **Online**. Per cambiarlo, modifica i campi e premi **Salva scheda**; per eliminarlo, seleziona **Rimuovi appuntamento al salvataggio** prima di salvare. Dalla scheda puoi scaricare il file `.ics` da importare nel calendario. Il file non invia inviti, non crea una riunione online e le modifiche in Eventizer non aggiornano automaticamente i calendari in cui era già stato importato.

La rubrica è condivisa tra gli operatori dello stesso stand. Cerca un contatto per nome, cognome o azienda. Nella scheda puoi salvare una nota interna, fino a 10 tag separati da virgole (per esempio `Demo, Partnership`), scegliere un operatore attivo dello stand come assegnatario e impostare **Da ricontattare**, **In corso** o **Completato**. Il riepilogo mostra i contatti unici, i follow-up aperti (i primi due stati) e, per operatore, le acquisizioni e i follow-up attualmente assegnati. Le acquisizioni precedenti all'aggiornamento, prive di autore, sono conteggiate come non attribuite.

Nelle nuove iscrizioni, comprese quelle automatiche per ruolo e le reiscrizioni dopo un annullamento, la condivisione dopo il check-in è attiva per impostazione predefinita. La condivisione senza check-in richiede un'autorizzazione separata in **Profilo → Dati Sponsor**. A parte la migrazione una tantum dello schema 23, ripetere un'iscrizione attiva non cambia le preferenze salvate. Un contatto è visibile in rubrica, nel riepilogo e nel CSV solo finché è condivisibile. Se revoca la condivisione, non è più possibile scaricare neanche l'appuntamento; i file già scaricati non vengono revocati retroattivamente. I recapiti associati a un account con email non verificata non sono disponibili agli sponsor.

### 6. Personalizza il portale

La gestione dell'evento è divisa in **Panoramica**, **Iscrizioni**, **Agenda**, **Desk**, **Sponsor** e **Pubblicazione**. In **Iscrizioni**, **Gestisci partecipanti** raccoglie iscritti, lista d'attesa, presenti e cancellati. La voce **Cancellati**, disponibile anche nella scheda dell'evento, esclude chi ha confermato una nuova iscrizione. Capienza, date e campi sono in **Impostazioni iscrizione**; **Promemoria** e **Feedback evento** hanno sezioni distinte. L'indicatore **Modifiche non salvate** resta visibile anche cambiando scheda, finché non salvi o ripristini i valori originali. In **I miei eventi** il biglietto del prossimo evento è in evidenza; le iscrizioni di prova già associate a un'identità verificata sono consultabili nello storico, senza QR operativo.

In **Panoramica → Informazioni**, imposta l'**Email pubblica di contatto** per mostrare **Contatti** subito dopo **Share** nella scheda pubblica. Con Exchange Online, lo stesso indirizzo riceve una copia informativa di ogni nuova conferma di iscrizione, con nome, cognome ed email del partecipante ma senza il biglietto QR, e gli avvisi di annullamento richiesti dai partecipanti al posto degli amministratori della piattaforma. Le email al partecipante non cambiano. Se il campo è vuoto, il pulsante non compare e gli avvisi di annullamento continuano ad arrivare agli amministratori.

Con un indirizzo di contatto salvato e Exchange Online attivo, in **Iscrizioni → Promemoria** puoi usare **Invia prova** anche se il promemoria automatico è disattivato. La prova usa il testo corrente (o quello standard), arriva solo al contatto salvato dell'evento, non modifica le impostazioni e non contiene un biglietto QR né un link di annullamento.

In **Amministrazione → Aspetto del portale**, **Identità visiva** raggruppa titolo, logo, icona e favicon con anteprime desktop e mobile. **Home** gestisce la testata; **SEO e footer** contiene i metadati, i tag pubblici e l’**Immagine social della home**. Quest’ultima si può caricare o ripristinare indipendentemente dalla testata e non cambia le anteprime del catalogo o dei singoli eventi. Il logo accetta JPG, PNG, WebP e SVG statico fino a 2 MB. Ogni tag del footer apre la ricerca dei post su LinkedIn per il corrispondente hashtag.

Con più varianti attive, la testata della home scorre automaticamente ogni 8 secondi. In **Aspetto del portale → Home** puoi impostare un intervallo da 5 a 60 secondi. Le frecce ai lati consentono di scorrere manualmente; il pulsante di pausa ferma la rotazione. La rotazione è disattivata se il visitatore ha impostato la preferenza per il movimento ridotto.

Eventizer usa **Raleway** per i titoli e **Oxanium** per tag, date, etichette e sottomenu. Il testo corrente usa i font di sistema. I file WOFF2 (Fontsource 5.3.1) sono inclusi in `assets/fonts/` e serviti dallo stesso sito, senza richieste a servizi esterni.

Per l'app web, carica un PNG quadrato da **512 × 512 px**, fino a 2 MB; il portale prepara anche le versioni **192 × 192** e **180 × 180**. Su mobile, dal footer l'utente può avviare l'installazione oppure seguire le istruzioni per aggiungere il sito alla schermata Home. Su iPhone usa **Condividi → Aggiungi alla schermata Home** in Safari; su Android usa **Installa app** o **Aggiungi a schermata Home** nel menu del browser.

La **favicon** della scheda del browser usa lo stesso PNG da **192 × 192 px** dell'app web. L'anteprima in amministrazione si aggiorna insieme all'icona, senza un caricamento separato.

In **Home → Testata della home** puoi salvare fino a cinque varianti, ciascuna con immagine, occhiello, titolo, descrizione facoltativa e testo del pulsante del catalogo. Carica JPG, PNG o WebP fino a 4 MB (consigliato **1800 × 570 px**, con il soggetto a destra); senza immagine viene usato lo sfondo originale. Salva ogni variante separatamente. Con più varianti attive, la testata scorre automaticamente secondo l’intervallo impostato. I pulsanti **Precedente**, **Successiva** e **Pausa** sono nascosti per impostazione predefinita: puoi attivarli con l’opzione accanto all’intervallo. Se il server rifiuta immagini valide prima del caricamento, controlla `upload_max_filesize`, `post_max_size` e il limite del server web.

Con PHP GD, Eventizer ottimizza al caricamento le copertine, le immagini social e le testate personalizzate. Per applicare lo stesso trattamento ai file esistenti senza ricaricarli, segui la [procedura per le immagini già caricate](Installazione_Eventizer.md#ottimizza-le-immagini-già-caricate).

Sul dominio di produzione verifica che `/robots.txt` punti a `/sitemap.xml`, che gli eventi pubblicati compaiano nella sitemap e che le pagine abbiano URL canonici e anteprime social coerenti. Le funzioni di indicizzazione sono pensate per `eventizer.it`, non per le istanze di collaudo.

## Installazione

### Requisiti

- Apache con `mod_rewrite` oppure Nginx con PHP-FPM, e certificato HTTPS valido. Per la scansione da telefono, il browser deve poter accedere alla fotocamera.
- PHP **8.3 o 8.4** con sessioni, `PDO` e `pdo_pgsql`, `DOM` (`php-xml`), `mbstring`, `zlib` e `OpenSSL` per la 2FA amministrativa e il servizio email. Abilita `cURL` per Sessionize e Microsoft Graph. `GD` è facoltativo per il ridimensionamento delle immagini. Per le copertine fino a 4 MB, verifica i limiti di upload di PHP e del server web.
- PostgreSQL raggiungibile dall'applicazione (porta predefinita `5432`), con un ruolo dedicato autorizzato a creare lo schema e a mantenere le tabelle dell'applicazione. In produzione usa TLS con verifica del certificato e del nome del server.
- Non servono Node, una compilazione degli asset, Composer sul server o un'importazione SQL manuale: le dipendenze PHP sono incluse e il wizard crea le tabelle.

### 1. Pubblica i file e configura il server web

```bash
git clone https://github.com/lupan77/Eventizer.git
cd Eventizer
```

Nella directory servita dal sito copia **solo** `index.php`, `app/`, `assets/` e `storage/`, includendo i file nascosti dentro `app/` e `storage/`. Non esporre la copia Git, il file con la chiave d'installazione o altri file non necessari. Tra i file dell'applicazione, solo `storage/` deve essere scrivibile dall'utente che esegue PHP.

**Permessi del codice.** A ogni deploy, verifica che l'utente del pool PHP-FPM possa leggere `index.php` e i file di `app/` e possa attraversare le directory superiori. Adatta il percorso e l'utente (`www-data` nell'esempio):

```bash
sudo -u www-data test -r /var/www/eventizer/index.php || echo 'index.php non leggibile'
sudo -u www-data find /var/www/eventizer/app -type f -name '*.php' ! -readable -print
```

I comandi non devono stampare nulla. Un file di codice con proprietario `root:root` e modo `0600` non è leggibile dal pool `www-data`: se il log indica quel file, controlla il percorso con `sudo namei -l /var/www/eventizer/app/install.php` (sostituisci il nome con quello nel log). In un deploy con codice `root:root`, usa `sudo chmod 0644 /var/www/eventizer/app/install.php` per correggere **solo il file di codice interessato**. Per un deploy che usa un gruppo dedicato, mantieni il suo schema di proprietà e permessi. Non applicare `chmod` ricorsivi e non cambiare i permessi di `storage/` o delle chiavi per risolvere questo errore. Il cambio dei permessi non richiede un reload di PHP-FPM.

**Apache.** Abilita `mod_rewrite` e consenti `AllowOverride FileInfo AuthConfig` nella directory del portale, in modo che Apache applichi anche i divieti di accesso dei file `app/.htaccess` e `storage/.htaccess`. Il repository non contiene un `.htaccess` nella root: crealo accanto a `index.php` o integra queste regole nel file già presente:

```apache
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [END]
```

Se usi referral che contengono `/` (`%2F` nel link), il virtual host deve consentire il carattere codificato senza decodificarlo prima del routing (`AllowEncodedSlashes NoDecode`).

Se mantieni un vecchio `.htaccess` con un elenco esplicito di percorsi, aggiungi questa regola prima di eventuali regole finali o di fallback. Con la configurazione qui sopra non serve aggiungerla.

```apache
RewriteRule ^testata/immagine/?$ index.php [END]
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
2. **Collega PostgreSQL.** Indica il nome del portale, host, porta, nome del database, utente, password e modalità TLS. Se la CA non è già nota al client PostgreSQL, indica il percorso del file CA leggibile da PHP. Crea prima il ruolo applicativo in PostgreSQL. Se il database esiste già, lascia vuoti i campi delle credenziali temporanee; il ruolo applicativo deve poter creare lo schema nel database. Altrimenti il wizard può creare il database collegandosi al database di servizio `postgres` con un ruolo autorizzato a crearlo e assegnarne la proprietà al ruolo applicativo.
3. **Crea il primo amministratore.** Inserisci nome, email e una password conforme ai requisiti mostrati nel modulo. Il primo passaggio crea lo schema `amv_web` e le tabelle di base; il secondo applica le stesse migrazioni degli aggiornamenti, fino alla versione richiesta dal codice installato, e crea l'amministratore. Lo schema include anche le tabelle delle Comunicazioni e la coda per ritentare la rimozione delle immagini. Il wizard segna l'installazione come completata in `storage/config.php` solo dopo questi passaggi. Non serve importare un dump SQL né eseguire `app/migrate.php` a mano.

Prima di aprire il portale al pubblico, accedi da `/amministrazione`, verifica che **Comunicazioni → Storico** si apra e mostri l'elenco vuoto, quindi avvia i worker come indicato sotto. Se vuoi verificare lo schema via CLI, `php app/migrate.php` deve rispondere `Schema già aggiornato`.

Una nuova installazione non contiene eventi, iscrizioni o dati dimostrativi. Per trasferire un'istanza esistente o creare una copia di collaudo, usa **Ripristino da backup** al primo passo del wizard e segui la [procedura di recupero](#ripristinare-un-backup-dal-wizard).

### 3. Configura l'email e fai la prima prova

1. Lascia il servizio su **Collaudo - Disabled** in **Amministrazione → Comunicazioni → Servizio email** per collaudare le iscrizioni senza spedire email. In produzione configura **Exchange Online** con una casella dedicata, un'app Entra ID con certificato e il permesso `Application Mail.Send` circoscritto alla casella. Segui la [configurazione Microsoft 365](Installazione_Eventizer.md#configura-microsoft-365--exchange-online) e prova l'invio dall'amministrazione.
2. In **Comunicazioni → Limiti e link** imposta l'indirizzo HTTPS pubblico completo, inclusa l'eventuale sottocartella. Avvia il worker per elaborare code, promemoria, scadenze e invii programmati. Eseguilo prima manualmente con l'utente di PHP-FPM, ad esempio `sudo -u www-data /usr/bin/php /var/www/eventizer/app/mail-worker.php`. Poi pianificalo ogni minuto in `/etc/cron.d/eventizer`, adattando utente e percorsi:

   ```cron
   * * * * * www-data /usr/bin/php /var/www/eventizer/app/mail-worker.php
   ```

3. Su un'istanza di collaudo separata, crea un evento fittizio. In **Collaudo - Disabled**, parti da **Iscriviti** con un indirizzo nuovo, scegli una password e conferma l'iscrizione. Apri il QR da **I miei eventi**. Riattiva **Exchange Online** e verifica di poter accedere con il solo codice e ritrovare lo stesso biglietto.

Il worker dà un primo turno ai codici di verifica e recupero password e uno alle campagne prima di preparare liste d'attesa e promemoria. L'ordine iniziale si alterna tra passaggi, per evitare che una coda piena impedisca il servizio dell'altra; successivamente il worker alterna le due code. In **Comunicazioni → Servizio email → Stato del worker** controlla l'ultimo passaggio completato (anche a coda vuota), l'ultimo errore e da quanto aspetta il messaggio più vecchio. Un errore nella preparazione di un evento, incluso un lock che non si libera in tempo, viene segnalato con il suo ID e non interrompe la preparazione degli altri eventi o l'elaborazione della coda email. Il pannello segnala se non c'è stato un passaggio negli ultimi 3 minuti, se una campagna è ancora programmata dopo l'orario previsto o se un codice in attesa scade entro 2 minuti.

I limiti iniziali per le campagne sono 20 tentativi al minuto e 4.000 in 24 ore; quelli complessivi del portale sono 30 e 10.000, rispettivamente. Sono limiti applicativi, non garanzie di recapito né quote del tenant: confrontali con i limiti effettivi di Exchange. Per la configurazione del certificato, le autorizzazioni ristrette alla singola casella e i dettagli della coda, consulta la [guida Microsoft 365](Installazione_Eventizer.md#configura-microsoft-365--exchange-online).

| Area | Percorso |
| --- | --- |
| Catalogo e scheda evento | `/eventi`, `/eventi/{slug}` |
| Informativa privacy | `/privacy` |
| Iscrizione all'evento | `/eventi/{slug}/iscriviti` |
| Accesso, registrazione e profilo | `/accedi`, `/accedi/registrati`, `/accedi/profilo` |
| Eventi e biglietti personali | `/i-miei-eventi` |
| Amministrazione | `/amministrazione` |
| Accesso degli operatori | `/area-operativa/accedi` |
| Eventi assegnati all'Organizer | `/area-operativa/eventi` |
| Desk e sponsor | `/desk/{slug}`, `/sponsor/{slug}` |
| Servizio email e comunicazioni | `/amministrazione/email-iscritti`, `/amministrazione/comunicazioni` |
| Aspetto del portale | `/amministrazione/aspetto` |

Se installi in una sottocartella, anteponi lo stesso prefisso a tutti i percorsi (ad esempio `/eventizer/amministrazione`).

### Collaudo prima di un evento

1. Su un'istanza separata, con email disattivata e dati fittizi, prova una nuova iscrizione da **Iscriviti**, poi accedi dal menu e iscriviti a un secondo evento con domande diverse. Raggiungi la capienza, verifica il link riservato, riordina la lista e riserva posti a più persone. Conferma un'offerta da **I miei eventi**, annulla l'iscrizione e verifica che alla reiscrizione non compaiano le vecchie risposte.
2. Importa un programma con più sale. Prova ricerca, filtri e salvataggio delle sessioni. Apri home, scheda e biglietto da telefono; verifica che la grafica da **1200 × 630 px** sia la stessa in **In evidenza** e **I miei eventi**, senza ritagli. Prova il QR con la fotocamera e con il lettore previsto per l'evento.
3. Simula il desk con almeno due postazioni: a prenotazioni piene ma con presenze sotto soglia, un nuovo arrivo non deve mostrare l'avviso. Quando le presenze raggiungono la capienza, verifica che il nominativo successivo non venga registrato prima della conferma. Prova anche la coda condivisa, la ristampa e la consegna; il QR stampato deve essere leggibile senza modificare la scala di stampa.
4. Con due operatori dello stesso stand e uno di un altro stand, prova acquisizione con consenso, nuova scansione dello stesso badge, ricerca, tag, assegnazione, cambio di stato e CSV. Controlla che gli operatori dello stesso stand condividano la rubrica e che la revoca del consenso escluda il contatto da scheda, riepilogo ed export. Dopo l'archiviazione, riapri dalla rubrica la scheda di un contatto che condivide ancora i dati: i dati salvati devono essere visibili, senza comandi di modifica o scansione. Verifica che il CSV amministrativo riporti le risposte ai campi facoltativi e che i CSV sponsor non le contengano.
5. Se usi Exchange Online, prova con destinatari di collaudo il codice di verifica, il biglietto, una campagna e gli avvisi per ingresso in lista, posto riservato e invito oltre capienza. Prima di riattivare gli invii su un'istanza esistente, controlla la coda. Le conferme di annullamento scadono dopo 24 ore e vengono scartate se il partecipante si è reiscritto o se il worker non può verificare l'annullamento. Gli avvisi amministrativi di annullamento scadono dopo 24 ore e richiedono un amministratore ancora attivo al momento dell'invio.
6. Assegna due eventi diversi a due Organizer che non siano amministratori. Con ciascuno verifica che possa modificare solo il proprio evento, aprirne il Desk abilitato, modificare uno stand già creato dall'Admin e scaricare i CSV operativi di iscritti e presenti. Verifica anche che non possa creare stand, associare utenti da Amministrazione o pubblicare gli export estesi. In entrambi gli elenchi **Torna agli eventi** deve aprire **Eventi assegnati**, senza mostrare **Utenti e ruoli**. Revoca un'assegnazione e verifica che l'Organizer non abbia più accesso a quell'evento.

## Aggiornamenti e backup

### Aggiornare un'installazione esistente

**Accesso social (schema 26).** Prima di riaprire un'installazione aggiornata esegui `php app/migrate.php`. I provider sono disattivati inizialmente; l'accesso email resta disponibile. Configurazione protetta, callback, diagnostica e collaudo sono descritti nella [guida OIDC](Installazione_Eventizer.md#accesso-partecipanti-con-openid-connect).

**Collegamenti operativi social (schema 29).** Gli operatori collegati usano direttamente il provider; gli accessi locali mantengono la MFA prevista. Al login o durante una sessione social valida, i profili storici con corrispondenza univoca sono collegati automaticamente. La modifica non richiede una nuova migrazione. L'inventario `php app/reconcile-staff-dry-run.php` non modifica i dati. Per aggiornamento, rischi, revoche e limitazioni consulta la [guida OIDC](Installazione_Eventizer.md#accesso-operativo-con-provider-social).

Gli amministratori locali senza collegamento mantengono l'accesso e possono gestire gli eventi; le loro iscrizioni automatiche sono in attesa del collegamento verificato.

Il collegamento self-service avviato da una sessione operativa locale richiede un `auth_time` valido nel token verificato; il normale login federato e il collegamento automatico degli account storici non lo richiedono. I log non contengono token o claim personali.

**Prima del rilascio:** collauda con account reali Microsoft, Google e LinkedIn il collegamento storico, `auth_time` nel collegamento self-service, MFA locale, accesso alle API e recupero delle iscrizioni; i test simulati non dimostrano il comportamento dei provider. Il collaudo reale non è stato eseguito. LinkedIn deve restare disabilitato finché PKCE S256 non sia verificato in staging.

**Preferenze degli iscritti (schema 23).** Esegui `php app/migrate.php` prima di riaprire il portale. Una sola volta, la migrazione riattiva la condivisione con gli sponsor dopo il check-in e gli aggiornamenti via email per gli iscritti a eventi reali, inclusi quelli conclusi o archiviati, anche se le preferenze erano state disattivate. Esclude le iscrizioni annullate e i dati di prova. Non concede nuove autorizzazioni alla condivisione senza check-in, non riattiva le email degli account non verificati e non invia messaggi. Le preferenze possono essere disattivate di nuovo dal profilo.

**Esiti email transazionali (schema 20).** Esegui `php app/migrate.php` prima di riaprire il portale. In **Servizio email**, per un messaggio con **Esito da verificare** controlla la traccia Exchange prima di reinviare. Eventizer non ritenta automaticamente un invio che potrebbe essere già stato accettato.

**Referral (schema 19).** Esegui `php app/migrate.php` prima di riaprire il portale. I clic e le iscrizioni precedenti non vengono attribuiti retroattivamente.

**Feedback per voce (schema 16).** Esegui `php app/migrate.php` prima di riaprire il portale. I voti complessivi e i commenti già raccolti restano invariati.

**Desk e missioni sponsor (schema 22).** Esegui `php app/migrate.php` prima di riaprire il portale. L'aggiornamento conserva i punti esistenti e riparte dalle visite sponsor già accreditate per il progresso delle missioni. Non ricostruisce l'ora di archiviazione degli eventi già archiviati.

**Gamification (schema 15).** Esegui `php app/migrate.php` prima di riaprire il portale. L’aggiornamento conserva lo storico dei punti, abilita per le missioni le sale che avevano almeno una sessione con punti nell’agenda corrente e non converte gli accrediti delle sessioni in presenze in sala.

**2FA obbligatoria per Admin e Organizer (schema 24).** Esegui `php app/migrate.php` prima di riaprire il portale. La migrazione revoca le sessioni operative non Admin e quelle dei profili partecipante con una vecchia password. Al primo accesso, chi non ha ancora configurato il secondo fattore entra con la password, scansiona il QR in Microsoft Authenticator scegliendo **Altro account** (o usa un'altra app TOTP compatibile) e conferma con un codice a sei cifre. L'accesso ai propri strumenti resta bloccato fino alla conferma. Salva offline gli otto codici di recupero monouso, mostrati solo al termine della configurazione.

Se perdi il telefono, puoi accedere con la password e un codice di recupero. Per sostituire il fattore di un Admin o Organizer, chi gestisce il server può eseguire `php app/reset-admin-mfa.php utente@example.org`: il comando revoca fattore, codici e sessioni per quell'utente e genera un codice di riattivazione monouso valido 15 minuti. Per rientrare servono la password, il codice di riattivazione e un codice della nuova app. Il reset della password non rimuove la 2FA. Vedi la [procedura di recupero da server](Installazione_Eventizer.md#recupero-di-emergenza-dellamministratore).

1. Prima di sostituire i file, salva un backup. Se stai aggiornando da una versione senza **Backup completo**, salva un `pg_dump` in formato custom e copia l'intera directory `storage/` in una destinazione riservata.
2. Durante la finestra di manutenzione, sospendi i worker e distribuisci `index.php`, `app/` e `assets/` dalla stessa revisione, conservando `storage/` e le regole del server web. È importante aggiornare PHP e CSS insieme: il portale cambia la versione nell'URL dei fogli di stile per sostituire la copia in cache.

   **Deploy con `rsync` da un clone separato.** `rsync -a` conserva i permessi del clone: dopo `--chown=root:root`, un file PHP con modo `0600` non è più leggibile dal pool. Imposta i permessi a destinazione con `--chmod`. Questo esempio usa codice di proprietà `root:root` e pool `www-data`; adatta i percorsi e l'utente al tuo server. Le directory ricevono `0755`, i file ordinari `0644` e quelli già eseguibili `0755`.

   ```bash
   (
     set -eu
     cd "$HOME/Eventizer"
     sudo rsync -a --chown=root:root --chmod=F644 \
       index.php /var/www/eventizer/index.php
     sudo rsync -a --delete --chown=root:root --chmod=D755,Fugo=rX,Fu+w \
       app/ /var/www/eventizer/app/
     sudo rsync -a --delete --chown=root:root --chmod=D755,Fugo=rX,Fu+w \
       assets/ /var/www/eventizer/assets/

     cd /var/www/eventizer
     if ! sudo -u www-data test -r index.php; then
       echo 'Deploy interrotto: PHP-FPM non può leggere index.php.' >&2
       exit 1
     fi
     unreadable=$(sudo -u www-data find app -type f -name '*.php' ! -readable -print)
     if [ -n "$unreadable" ]; then
       printf 'Deploy interrotto: PHP-FPM non può leggere:\n%s\n' "$unreadable" >&2
       exit 1
     fi
   )
   ```

   Esegui il blocco dopo `git pull --ff-only` e gli eventuali controlli sul clone. `--delete` rimuove i file assenti dal clone solo sotto `app/` e `assets/`: non usarlo se lì mantieni file locali da conservare. Il blocco non tocca `storage/` né le regole del server web nella directory principale. Se termina con un errore, mantieni la manutenzione attiva e non procedere alla migrazione o al reload.

3. Dalla directory del portale, esegui `php app/migrate.php` con lo stesso utente di PHP-FPM e PHP CLI con `pdo_pgsql`. Il ruolo PostgreSQL configurato deve poter modificare le tabelle. Il comando è ripetibile: riapri il servizio solo dopo un esito positivo (codice di uscita `0`). Le visite e i worker non migrano il database. Verifica `/amministrazione`, una pagina evento, un accesso, il desk e il worker, quindi riattiva i cron.

   Esempio per Nginx con pool PHP-FPM eseguito da `www-data` (adatta percorso e utente al server):

   ```bash
   cd /var/www/eventizer && \
     sudo -u www-data ls -l storage/config.php app/migrate.php && \
     sudo -u www-data php app/migrate.php
   ```

4. Prova il [ripristino dal wizard](#ripristinare-un-backup-dal-wizard) su un'istanza separata e riservata, con gli invii bloccati. Non usare la produzione per la prima prova.

La precedente modalità di prova del portale non è più disponibile. Gli eventi storici di prova restano consultabili in amministrazione ma non sono pubblicabili: duplicali come bozze se vuoi riusarli. I profili preesistenti di prova richiedono una verifica dell'indirizzo prima di essere riutilizzati; se esiste già un profilo ordinario con quella email, questo ha la precedenza. I vecchi ruoli operativi di prova non vengono promossi. Controlla gli amministratori e le assegnazioni già presenti prima dell'aggiornamento. Le configurazioni SMTP legacy non inviano più: seleziona Exchange Online per riprendere gli invii ordinari e verifica le comunicazioni già pianificate con SMTP.

In **I miei eventi**, un account ordinario con email verificata può consultare in sola lettura anche le iscrizioni storiche di prova associate solo alla stessa email. Non vengono riattivati biglietti o funzioni operative. Dopo l'aggiornamento, ricrea i lotti di stampa eventualmente già preparati.

### Configurare il backup completo

L'archivio contiene lo schema PostgreSQL `amv_web`, gli asset locali (incluse le testate compatte per mobile) e le impostazioni di Eventizer, incluso il segreto applicativo. Il manifest registra formato, versione dello schema, data e checksum SHA-256 del dump, delle impostazioni e di ogni asset. Include la revisione applicativa se l'ambiente del worker espone `EVENTIZER_REVISION` (per esempio il commit del deploy) o se i sorgenti sono stati prodotti con `git archive`. Non contiene il codice, i ruoli PostgreSQL, le chiavi esterne o la configurazione del server web. Su un'installazione già attiva applica prima la migrazione descritta sopra; **Backup completo** richiede lo schema 7 o successivo, secondo la versione installata.

1. **Sul server Eventizer**, installa `age`, il client PostgreSQL (`pg_dump` della stessa major del server o più recente) e PHP `zip`. Abilita `proc_open` sia in PHP-FPM sia nella CLI. Esempio per Ubuntu 24.04, PHP 8.3 e PostgreSQL 16 o precedente:

   ```bash
   sudo apt update
   sudo apt install -y age postgresql-client-16 php8.3-zip cron
   ```

2. **Su una macchina fidata con `age` installato**, genera la chiave una sola volta. Se il file esiste già, esegui solo `age-keygen -y`:

   ```bash
   umask 077
   age-keygen -o "$HOME/eventizer.agekey"
   age-keygen -y "$HOME/eventizer.agekey"
   ```

   `$HOME/eventizer.agekey` è la **chiave privata**: conservala separata dagli archivi, con una copia protetta. `age-keygen -y` stampa la **chiave pubblica** `age1…`: è l'unico valore da copiare sul server che produce i backup. Per aprire un archivio serve la chiave privata corrispondente; una nuova chiave non apre i backup precedenti.

3. **Sul server**, imposta la chiave pubblica e il `PATH` nel **pool PHP-FPM che serve Eventizer**. Se ci sono sia `eventizer` sia `www` e il sito usa `eventizer`, configura `[eventizer]`, non `[www]`. Su Ubuntu 24.04 con PHP 8.3 puoi usare `sudo vi /etc/php/8.3/fpm/pool.d/zz-eventizer-backup.conf` per aggiungere queste righe a un pool già esistente. Sostituisci `age1...` e, se diverso, il nome del pool. Se il pool ha già un `PATH` personalizzato, mantienilo e assicurati che includa le directory di `pg_dump` e `age`.

   ```ini
   [eventizer]
   env[EVENTIZER_BACKUP_RECIPIENT] = "age1..."
   env[PATH] = /usr/local/bin:/usr/bin:/bin
   ```

   ```bash
   sudo /usr/sbin/php-fpm8.3 -t && sudo systemctl reload php8.3-fpm
   ```

4. Configura il worker ogni minuto. Il cron ha un ambiente separato da PHP-FPM e deve ricevere **la stessa chiave pubblica**. Con `sudo vi /etc/cron.d/eventizer-backup`, aggiungi queste righe, adattando chiave, utente del pool, binario PHP e percorso del portale:

   ```cron
   PATH=/usr/local/bin:/usr/bin:/bin
   EVENTIZER_BACKUP_RECIPIENT=age1...
   * * * * * www-data /usr/bin/php8.3 /var/www/eventizer/app/backup-worker.php
   ```

   ```bash
   sudo chmod 0644 /etc/cron.d/eventizer-backup
   sudo systemctl enable --now cron
   ```

   Su altre distribuzioni verifica i nomi dei pacchetti e dei servizi: per esempio su Red Hat il servizio cron è `crond`, il pool può essere in `/etc/php-fpm.d/` e l'utente può essere `apache`. Usa lo stesso utente che serve Eventizer e assicurati che possa scrivere in `storage/`, che deve rimanere inaccessibile via HTTP. Vedi anche la [guida tecnica](Installazione_Eventizer.md#configura-il-backup-completo).

### Creare e scaricare un backup

1. Accedi come amministratore della piattaforma e apri **Amministrazione → Backup → Crea backup completo**. È possibile avere un solo lavoro attivo per istanza.
2. Il lavoro passa da **In coda** a **In preparazione** quando parte il worker. Se resta in coda, controlla il cron. Per vedere subito eventuali errori, esegui il worker a mano dopo aver accodato il lavoro (sostituisci la chiave pubblica, l'utente e i percorsi):

   ```bash
   sudo -u www-data env PATH=/usr/local/bin:/usr/bin:/bin EVENTIZER_BACKUP_RECIPIENT='age1...' \
     /usr/bin/php8.3 /var/www/eventizer/app/backup-worker.php
   ```

3. `pg_dump` e `age` hanno ciascuno un limite di 15 minuti. Se un comando lo supera, il worker lo termina, porta il lavoro a **Errore** con il nome del comando e rilascia il lock. Controlla il carico del server e lo spazio disponibile prima di accodare un nuovo backup.
4. Quando lo stato è **Pronto**, premi **Scarica backup**. Conserva il `.zip.age` fuori dal server e la chiave privata separatamente. La pagina mostra la dimensione in MB o GB, gli ultimi 50 lavori e lo spazio occupato da tutti gli archivi presenti in `storage/backups/`, anche quelli fuori dall’elenco. Il download non elimina il file e gli archivi non scadono automaticamente. Pianifica la conservazione e rimuovi manualmente solo gli archivi scaduti già copiati altrove. Per backup in cui database e asset devono corrispondere, evita scritture sul portale e sospendi gli altri worker durante la preparazione.

Se la pagina segnala che `pg_dump` e `age` non sono nel `PATH` o che manca `EVENTIZER_BACKUP_RECIPIENT`, controlla i pacchetti e il **pool che serve il sito**. Le variabili esportate nel terminale o impostate solo nel cron non valgono per PHP-FPM.

### Aprire un file `.zip.age`

Decifra l'archivio solo su una macchina fidata dove hai sia il `.zip.age` sia il file privato `eventizer.agekey`. Questo blocco chiede il percorso del backup e crea lo ZIP in una nuova directory privata, senza modificare l'archivio originale:

```bash
(
  set -e
  umask 077
  read -r -p 'Percorso del file .zip.age (senza virgolette): ' ARCHIVIO
  CARTELLA=$(mktemp -d "$HOME/eventizer-aperto.XXXXXX")
  age -d -i "$HOME/eventizer.agekey" \
    -o "$CARTELLA/backup.zip" -- "$ARCHIVIO"
  printf 'ZIP da aprire: %s/backup.zip\n' "$CARTELLA"
)
```

Apri lo ZIP dal percorso stampato con il tuo gestore di archivi. Se la chiave si trova altrove, modifica il percorso passato a `-i`. Lo ZIP decifrato contiene dati personali e segreti **in chiaro**: non inviarlo e non lasciarlo in cartelle condivise. Eliminalo quando hai finito. Per un ripristino dal wizard **non serve decifrare** il file: usa il `.zip.age` originale.

### Preparare PHP-FPM e il server web per il ripristino

Il wizard elabora il ripristino in **un'unica richiesta PHP-FPM**. `age` (decifratura), `pg_restore` (generazione dello script SQL) e `psql` (importazione e verifica) hanno **300 secondi ciascuno**, quindi fino a 900 secondi complessivi per i soli comandi. Aggiungi margine per upload, estrazione dello ZIP, checksum e scritture. I valori sotto sono un punto di partenza da provare con un archivio rappresentativo, non una garanzia per ogni dimensione. Aumentare i timeout web non modifica i limiti dei singoli comandi.

1. **Installa i client sul server di destinazione.** Per Ubuntu 24.04, PHP 8.3 e dump compatibili con il client PostgreSQL 16:

   ```bash
   sudo apt update
   sudo apt install -y age postgresql-client-16 php8.3-zip
   ```

   `postgresql-client-16` installa `pg_restore` e `psql`, non il server PostgreSQL. Per un dump generato con un client più recente, installa client compatibili e verifica anche la compatibilità del server di destinazione. Nel pool devono essere disponibili `zip`, `pdo_pgsql` e `proc_open`.

2. **Modifica il pool effettivamente usato dal sito.** Confronta il socket o l'indirizzo nel `fastcgi_pass` di Nginx o nel gestore `proxy:…|fcgi://…` di Apache con `listen` nel pool. Usa preferibilmente un pool e un virtual host di collaudo dedicati. Nell'esempio il pool è `[eventizer]`, l'utente è `www-data` e il file è `/etc/php/8.3/fpm/pool.d/eventizer.conf`: apri il file effettivo con `sudo vi /etc/php/8.3/fpm/pool.d/eventizer.conf` e integra le direttive **nel blocco esistente**, senza duplicarlo. Mantieni eventuali directory già necessarie al sito. Se hai più versioni dei client, anteponi la directory dei binari scelti (su Ubuntu, per esempio `/usr/lib/postgresql/16/bin`).

   Le righe nel blocco seguente vanno nel file di configurazione del pool: **non incollarle nel terminale**.

   ```ini
   env[PATH] = /usr/local/bin:/usr/bin:/bin
   env[EVENTIZER_BACKUP_IDENTITY] = "/percorso/riservato/eventizer.agekey"
   request_terminate_timeout = 1200s
   php_admin_value[max_execution_time] = 1200
   php_admin_value[max_input_time] = 300
   php_admin_value[upload_max_filesize] = 512M
   php_admin_value[post_max_size] = 540M
   ```

   Imposta anche `EVENTIZER_INSTALLER_KEY` come nella [procedura del wizard](#2-completa-il-wizard). Il file privato `age` va **fuori dalla directory pubblica**, leggibile solo dall'utente del pool; anche le directory superiori devono consentirgli di raggiungerlo. `request_terminate_timeout` limita la durata reale della richiesta presa in carico da FPM; `max_execution_time` da solo non copre le attese dei processi esterni su Linux. `max_input_time` riguarda la lettura dell'input da parte di PHP: adattalo se il caricamento è lento. `post_max_size` deve superare `upload_max_filesize` per contenere anche il resto del modulo multipart. Verifica lo spazio per il file caricato nella directory temporanea di PHP, eventuali buffer del proxy, ZIP decifrato, dump e script SQL temporanei in `storage/`, nonché per il database.

   ```bash
   sudo /usr/sbin/php-fpm8.3 -t && sudo systemctl reload php8.3-fpm
   sudo -u www-data env PATH=/usr/local/bin:/usr/bin:/bin sh -c \
     'command -v psql pg_restore age && psql --version && pg_restore --version && age --version'
   sudo -u www-data test -r /percorso/riservato/eventizer.agekey
   ```

   Adatta utente, percorsi e `PATH` all'esempio effettivamente configurato. Questi comandi verificano binari e permessi con l'utente di servizio; la verifica del **pool effettivo** si fa dal wizard, aprendo **Ripristino da backup** e controllando che non elenchi dipendenze mancanti. Non pubblicare una pagina `phpinfo()` per diagnosticare il problema: può esporre variabili riservate.

3. **Configura solo il server web che usi.** Modifica con `vi` il virtual host HTTPS esistente, senza cambiare il socket, le regole di riscrittura o i divieti di accesso ad `app/` e `storage/`.

   **Nginx → PHP-FPM:** inserisci `client_max_body_size` nel `server` di Eventizer e `fastcgi_read_timeout` nel blocco che contiene `fastcgi_pass` per `index.php`. Non metterlo soltanto in un `location /installazione` se `try_files` inoltra internamente a `index.php`.

   ```nginx
   # Nel server HTTPS di Eventizer:
   client_max_body_size 540m;
   # Nel location FastCGI effettivo:
   fastcgi_read_timeout 1320s;
   ```

   ```bash
   sudo nginx -t && sudo systemctl reload nginx
   ```

   **Apache → PHP-FPM (`mod_proxy_fcgi`):** nel `<VirtualHost>` HTTPS di Eventizer, non in `.htaccess`, imposta:

   ```apache
   ProxyTimeout 1320
   LimitRequestBody 566231040
   ```

   `LimitRequestBody` è in byte (qui 540 MiB). Se il backend FastCGI ha un proprio `timeout=` su `ProxyPass` o `ProxySet`, adegua anche quello. Su Ubuntu:

   ```bash
   sudo apache2ctl configtest && sudo systemctl reload apache2
   ```

   Controlla anche eventuali reverse proxy, bilanciatori o CDN davanti al sito: i loro limiti di dimensione e di attesa della risposta non devono interrompere la richiesta prima di PHP-FPM. Per un ulteriore Nginx che inoltra via HTTP usa `proxy_read_timeout`, non `fastcgi_read_timeout`; per un limite assoluto conta anche la durata dell'upload. Se l'intermediario ha un limite fisso troppo breve, esegui il collaudo da un endpoint HTTPS riservato che non attraversa quell'intermediario, non da un wizard pubblico.

### Ripristinare un backup dal wizard

1. Prepara una nuova installazione riservata, un database PostgreSQL senza lo schema `amv_web` e uno `storage/` senza dati di un altro portale. Applica la [configurazione di PHP-FPM e del server web](#preparare-php-fpm-e-il-server-web-per-il-ripristino).
2. In `/installazione`, inserisci il nome del portale e i dati **del PostgreSQL di destinazione**, inclusi TLS e CA. Seleziona **Ripristina da backup**, carica il `.zip.age` originale e premi **Continua**. Usa solo archivi di un'istanza fidata. Il wizard verifica i checksum prima di importare; i vecchi archivi in formato 1 restano leggibili, ma non hanno checksum individuali. La versione dello schema e la presenza di un amministratore attivo vengono controllate prima del commit: se la verifica fallisce, i dati non vengono importati.
3. Se il wizard indica **Database importato, installazione incompleta**, correggi la causa e ripeti con **lo stesso archivio, host, porta e database**. Il wizard riprende senza reimportare i dati; non eliminare `storage/restore-intent.php` o i file già pubblicati. Se il browser riceve un timeout, controlla i log e aspetta che la richiesta precedente termini prima di riprovare: un errore del proxy non dimostra che l'importazione sia fallita.
4. Accedi con l'amministratore del backup e verifica eventi, immagini (incluse le testate su mobile), QR, URL pubblico e integrazioni. L'invio email resta disattivato: su un ambiente di test, lascialo spento. Al termine, rimuovi la copia della chiave privata, `EVENTIZER_BACKUP_IDENTITY` e `EVENTIZER_INSTALLER_KEY`. Se avevi alzato i limiti solo per il ripristino, ripristina quelli precedenti, controlla le configurazioni e ricarica i servizi.

Per abbandonare un tentativo, gestire i temporanei, riattivare le integrazioni o recuperare da un backup manuale, consulta la [procedura tecnica di ripristino](Installazione_Eventizer.md#ripristina-un-backup-completo).

L'aggiornamento elimina dal database i vecchi campi fissi **Preferenza pranzo** e **Note e richieste particolari**. Le risposte alle domande personalizzate restano invariate.

La disattivazione di un account operativo o la modifica delle sue credenziali revoca anche l'accesso partecipante ottenuto con quelle credenziali. Le sessioni partecipante aperte prima di questo aggiornamento richiedono un nuovo accesso una sola volta.

## Risoluzione dei problemi

| Sintomo | Cosa controllare |
| --- | --- |
| Il wizard non si apre | HTTPS riconosciuto da PHP, `EVENTIZER_INSTALLER_KEY` disponibile agli effettivi processi PHP, `storage/` scrivibile, riscrittura degli URL. Per Apache controlla `mod_rewrite`; per Nginx controlla `try_files` e FastCGI. |
| Il sito restituisce `500` subito dopo un deploy | Cerca `Failed to open stream: Permission denied` nell'error log del virtual host. Un test di configurazione di PHP-FPM riuscito non verifica i permessi del codice: controlla il file indicato nel log con l'utente del pool, come in [Pubblica i file e configura il server web](#1-pubblica-i-file-e-configura-il-server-web). |
| Il wizard non si collega a PostgreSQL | Host, porta, rete e firewall, `pg_hba.conf`, nome e password del ruolo, TLS e CA. Il wizard mostra la fase e il codice `SQLSTATE`; consulta i log di PHP-FPM. |
| Il wizard segnala `psql`, `pg_restore` o `age` non disponibile | Controlla pacchetti, permessi e `env[PATH]` del pool collegato al socket effettivo, poi ricarica PHP-FPM. Non basta che il comando funzioni nella tua shell. |
| Il caricamento restituisce `413` o il wizard non riceve l'archivio | Se il wizard indica `post_max_size`, correggi il limite PHP e usa il link **Installazione** per tornare al modulo senza reinviare la richiesta. Se il `413` arriva prima del wizard, controlla `client_max_body_size`, `LimitRequestBody` e i limiti dei proxy. Se il wizard riceve il modulo ma non il file, verifica anche `upload_max_filesize`. |
| Il ripristino restituisce `502` o `504` | Controlla i log del web server, del proxy e di PHP-FPM (per esempio `sudo journalctl -u php8.3-fpm --since "30 min ago"`). Verifica i timeout effettivi e lo stato del tentativo prima di riprovare. |
| Un utente con accesso tramite codice non riesce ad accedere | Verifica che **Exchange Online** sia attivo e che il codice sia stato inviato. Non c'è un ripiego su password, nemmeno per i profili che ne avevano una prima dell'aggiornamento. |
| Le email rimangono in coda | Controlla **Servizio email → Stato del worker**. Se l'ultimo passaggio è assente o risale a più di 3 minuti prima, controlla cron e i suoi log. Se il worker è attivo, verifica modalità, certificato, casella, autorizzazione Exchange e quote. Prima di ripetere un invio dall'esito incerto, controlla il report e la traccia Exchange. |
| L'agenda è vuota o non aggiornata | Usa l'ID o l'URL della vista **All data** corretta, verifica l'accesso HTTPS in uscita e ripeti l'importazione dall'amministrazione. |
| La fotocamera non si avvia | Usa un URL HTTPS con certificato valido e verifica il permesso del browser. Usa lettore 2D o inserimento manuale come alternativa. |
| Manca il menu Sponsor per uno stand di un evento non archiviato | Accedi con l'account operativo assegnato allo stand. Verifica **Stand abilitato** in **Modifica sponsor** e **Abilita Area Sponsor** nella scheda **Sponsor** dell'editor dell'evento. |
| Manca un export sponsor o un contatto | Verifica l'assegnazione, lo stato dello stand, il check-in e il consenso. Per gli export estesi controlla anche il termine dell'evento, il tipo di CSV abilitato e la scadenza della pubblicazione. |
| Il layout usa stili precedenti | Distribuisci `app/` e `assets/` dalla stessa revisione e verifica l'eventuale cache del server o della CDN. |

Per configurare PostgreSQL e TLS, impostare i permessi Microsoft 365 con Application RBAC, diagnosticare PHP-FPM e approfondire i singoli flussi, consulta la [guida tecnica](Installazione_Eventizer.md).

## Licenza

Il codice è distribuito sotto [Apache License 2.0](LICENSE). Le attribuzioni del progetto sono nel file [NOTICE](NOTICE), incluso negli ZIP sorgente delle release pubblicate da tag che contengono il file. Se ridistribuisci Eventizer o una sua versione modificata, conserva gli avvisi e le attribuzioni pertinenti secondo la sezione 4 della licenza.

Se ospiti un'istanza di Eventizer, ti invitiamo a mostrare il credito «Powered by Eventizer» nel footer. Il credito nel footer non è un requisito della licenza.

I font sono distribuiti separatamente sotto SIL Open Font License 1.1: [Raleway](assets/fonts/raleway-OFL.txt) e [Oxanium](assets/fonts/oxanium-OFL.txt).

I fork possono indicare la loro origine. La licenza del codice non autorizza l'uso del nome o del logo di Eventizer per presentare un fork come versione ufficiale.
