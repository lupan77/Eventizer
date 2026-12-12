"use strict";
(() => {
    const root = document.querySelector("#totem");
    if (!root) return;
    const config = JSON.parse(root.dataset.config);
    let seconds = Number(config.seconds) || 15;
    const $ = selector => root.querySelector(selector);
    const screens = [...root.querySelectorAll("[data-screen]")];
    const video = $("#totem-video");
    const cameraStatus = $("#totem-camera-status");
    const printButton = $("#totem-print");
    const reprintButton = $("#totem-reprint");
    const cancelButton = $("#totem-cancel");
    const countdown = $("#totem-countdown");
    const langButton = $("#totem-lang");
    const pinValue = $("#totem-pin-value");
    const pinError = $("#totem-pin-error");
    const canvas = document.createElement("canvas");
    const context = canvas.getContext("2d", {willReadFrequently: true});
    const QR = /^[0-9a-f]{32}$/i;

    const TEXT = {
        it: {
            welcome: "Benvenuto!", hint: "Mostra il QR del tuo biglietto alla fotocamera",
            tip: "Suggerimento: alza la luminosità del telefono", checking: "Verifica in corso…", hello: "Ciao",
            print: "Stampa etichetta", reprint: "Ristampa (staff)", skip: "Non stampare", close: "Chiudi",
            cancel: "Annulla", pinTitle: "PIN staff", pinHint: "Inserisci il PIN per ristampare l’etichetta",
            wifi: "Wi-Fi", wifiTitle: "Connettiti al Wi-Fi", wifiHint: "Inquadra il QR con la fotocamera del telefono",
            network: "Rete", password: "Password", thanks: "Grazie ai nostri sponsor",
            recorded: "Check-in registrato.", duplicate: "Eri già registrato.",
            alreadyPrinted: "La tua etichetta è già stata stampata. Per una copia chiedi allo staff.",
            points: n => `+${n} punti per il check-in!`, total: n => `Hai ${n} punti nella gamification.`,
            ready: "Etichetta pronta", printing: "Stampa in corso…",
            simulated: "Simulazione: nessuna stampante collegata, ecco l’etichetta che verrebbe stampata.",
            collect: "Ritira l’etichetta dalla stampante.",
            deskPickup: "Ritira l’etichetta al desk.",
            pauseTitle: "Totem in pausa", pauseHint: "Il check-in automatico riprenderà a breve. Nel frattempo rivolgiti al desk.",
            staffPinHint: "Inserisci il PIN per aprire il pannello staff",
            staffTitle: "Pannello staff", staffMode: "Modalità", modeNormal: "Normale", modeCheckin: "Solo check-in", modeAgenda: "Solo agenda",
            agendaScreenTitle: "Agenda", agendaScreenHint: "Il check-in al totem è chiuso. Per informazioni rivolgiti al desk.",
            agendaEmpty: "Nessuna sessione in programma.",
            modePause: "Pausa", staffSeconds: "Tempo per premere Stampa", staffSpeed: "Velocità banner sponsor",
            speedSlow: "Lenta", speedNormal: "Normale", speedFast: "Veloce",
            agendaOn: "Agenda visibile", agendaOff: "Agenda nascosta",
            testPrint: "Stampa di prova", staffClose: "Chiudi e riavvia il totem", saved: "Salvato.",
            testTitle: "Stampa di prova",
            agendaTitle: "Agenda", agendaNext: d => `Prossime sessioni · ${d}`, agendaNow: "In corso",
            noCamera: "Fotocamera non disponibile: rivolgiti al desk.",
            offline: "Connessione non disponibile. Rivolgiti al desk.",
            errors: {
                not_qr: "Questo non è il QR di un biglietto. Riprova o rivolgiti al desk.",
                invalid_ticket: "Biglietto non valido per questo evento. Rivolgiti al desk.",
                desk_closed: "Il desk non è attivo. Rivolgiti allo staff.",
                print_unavailable: "Etichetta non disponibile. Rivolgiti al desk.",
                already_printed: "Etichetta già stampata. Per una copia chiedi allo staff.",
                bad_pin: "PIN non valido.", pin_locked: "Troppi tentativi. Riprova tra due minuti.",
                bad_request: "Richiesta non valida.",
                paused: "Il totem è in pausa. Rivolgiti al desk.",
                print_disabled: "La stampa dal totem non è attiva. Ritira l’etichetta al desk.",
                staff_expired: "Sessione staff scaduta: inserisci di nuovo il PIN.",
                checkin_closed: "Il check-in dal totem è chiuso. Rivolgiti al desk."
            }
        },
        en: {
            welcome: "Welcome!", hint: "Show your ticket QR code to the camera",
            tip: "Tip: turn up your phone’s brightness", checking: "Checking…", hello: "Hi",
            print: "Print my badge", reprint: "Reprint (staff)", skip: "No badge, thanks", close: "Close",
            cancel: "Cancel", pinTitle: "Staff PIN", pinHint: "Enter the PIN to reprint the badge",
            wifi: "Wi-Fi", wifiTitle: "Join the Wi-Fi", wifiHint: "Scan the QR code with your phone camera",
            network: "Network", password: "Password", thanks: "Thanks to our sponsors",
            recorded: "You are checked in.", duplicate: "You were already checked in.",
            alreadyPrinted: "Your badge has already been printed. Ask the staff for a copy.",
            points: n => `+${n} points for checking in!`, total: n => `You have ${n} gamification points.`,
            ready: "Badge ready", printing: "Printing…",
            simulated: "Simulation: no printer connected, this is the badge that would be printed.",
            collect: "Please collect your badge from the printer.",
            deskPickup: "Please collect your badge at the desk.",
            pauseTitle: "Kiosk paused", pauseHint: "Self check-in will be back shortly. Meanwhile, please go to the desk.",
            staffPinHint: "Enter the PIN to open the staff panel",
            staffTitle: "Staff panel", staffMode: "Mode", modeNormal: "Normal", modeCheckin: "Check-in only", modeAgenda: "Agenda only",
            agendaScreenTitle: "Agenda", agendaScreenHint: "Self check-in is closed. Please ask at the desk for information.",
            agendaEmpty: "No sessions scheduled.",
            modePause: "Pause", staffSeconds: "Time to press Print", staffSpeed: "Sponsor banner speed",
            speedSlow: "Slow", speedNormal: "Normal", speedFast: "Fast",
            agendaOn: "Agenda shown", agendaOff: "Agenda hidden",
            testPrint: "Test print", staffClose: "Close and restart the kiosk", saved: "Saved.",
            testTitle: "Test print",
            agendaTitle: "Agenda", agendaNext: d => `Next sessions · ${d}`, agendaNow: "Now",
            noCamera: "Camera unavailable: please go to the desk.",
            offline: "Connection unavailable. Please go to the desk.",
            errors: {
                not_qr: "This is not a ticket QR code. Try again or go to the desk.",
                invalid_ticket: "This ticket is not valid for this event. Please go to the desk.",
                desk_closed: "The desk is not open. Please ask the staff.",
                print_unavailable: "Badge not available. Please go to the desk.",
                already_printed: "Badge already printed. Ask the staff for a copy.",
                bad_pin: "Wrong PIN.", pin_locked: "Too many attempts. Try again in two minutes.",
                bad_request: "Invalid request.",
                paused: "The kiosk is paused. Please go to the desk.",
                print_disabled: "Printing is not available here. Please collect your badge at the desk.",
                staff_expired: "Staff session expired: enter the PIN again.",
                checkin_closed: "Self check-in is closed. Please go to the desk."
            }
        }
    };

    // Messaggio di benvenuto personalizzato (impostazioni totem). Inglese vuoto = testo italiano.
    const welcome = config.welcome || {};
    const pick = (l, key) => ((welcome[l] || {})[key] || "").trim();
    for (const l of ["it", "en"]) {
        if (pick(l, "title")) TEXT[l].welcome = pick(l, "title");
        TEXT[l].info = pick(l, "text") || pick("it", "text");
    }

    let lang = config.language === "en" ? "en" : "it";
    let state = "idle";
    let current = null;          // {person, code}
    let lastResult = null;
    let timer = null;
    let lastCode = "";
    let lastCodeAt = 0;
    let pin = "";

    const t = () => TEXT[lang];
    function applyLanguage() {
        document.documentElement.lang = lang;
        root.querySelectorAll("[data-i18n]").forEach(node => {
            const value = t()[node.dataset.i18n];
            if (typeof value === "string") node.textContent = value;
        });
        root.querySelectorAll("[data-welcome-text]").forEach(node => { node.textContent = t().info; node.hidden = !t().info; });
        langButton.textContent = lang === "it" ? "EN" : "IT";
        if (root.classList.contains("no-camera")) cameraStatus.textContent = t().noCamera;
        if (state === "result" && lastResult) paintResult(lastResult);
        if (config.agenda && config.agenda.length && typeof agendaBox !== "undefined") paintAgenda();
    }
    langButton.addEventListener("click", () => { lang = lang === "it" ? "en" : "it"; applyLanguage(); });

    const show = name => {
        state = name;
        screens.forEach(s => { s.hidden = s.dataset.screen !== name; });
        root.dataset.state = name;
    };
    const clearTimer = () => { if (timer) { clearInterval(timer); clearTimeout(timer); timer = null; } };
    const later = (ms, fn) => { clearTimer(); timer = setTimeout(fn, ms); };
    const backToIdle = () => {
        clearTimer();
        current = null; lastResult = null; pin = "";
        if (lang !== config.language) { lang = config.language === "en" ? "en" : "it"; applyLanguage(); }
        show(config.totemMode === "pause" ? "pause" : config.totemMode === "agenda" ? "agenda" : "idle");
    };

    async function post(url, fields) {
        const body = new FormData();
        body.append("csrf", config.csrf);
        Object.entries(fields).forEach(([k, v]) => body.append(k, String(v)));
        const response = await fetch(url, {method: "POST", body, credentials: "same-origin"});
        const type = response.headers.get("content-type") || "";
        if (!type.includes("application/json")) {
            location.reload(); // sessione scaduta: torna al login del Desk
            throw new Error("session");
        }
        return response.json();
    }
    const errorText = data => t().errors[data?.code] || data?.error || t().offline;

    function showError(message) {
        $("#totem-error").textContent = message;
        show("error");
        later(5000, backToIdle);
    }

    function startCountdown(total) {
        clearTimer();
        let left = total;
        const paint = () => { countdown.textContent = left + " s"; root.style.setProperty("--left", String(left / total)); };
        paint();
        timer = setInterval(() => { left -= 1; if (left <= 0) { backToIdle(); return; } paint(); }, 1000);
    }

    function paintResult(data) {
        $("#totem-name").textContent = data.name;
        $("#totem-detail").textContent = data.detail || "";
        const canPrint = data.canPrint !== false;
        $("#totem-message").textContent = (data.checkin === "recorded" ? t().recorded : t().duplicate) +
            (!canPrint ? " " + t().deskPickup : data.printed ? " " + t().alreadyPrinted : "");
        const points = $("#totem-points");
        const p = data.points;
        points.hidden = !p || (!p.checkin && !p.total);
        if (p) points.textContent = data.checkin === "recorded" && p.checkin ? t().points(p.checkin) : t().total(p.total);
        printButton.hidden = data.printed || !canPrint;
        reprintButton.hidden = !data.printed || !canPrint;
        cancelButton.textContent = data.printed || !canPrint ? t().close : t().skip;
    }

    async function handleCode(raw) {
        const code = (raw || "").trim().toLowerCase();
        if (state !== "idle") return;
        const now = Date.now();
        if (code === lastCode && now - lastCodeAt < 20000) return; // stesso QR ancora davanti alla fotocamera
        lastCode = code; lastCodeAt = now;
        if (!QR.test(code)) { showError(t().errors.not_qr); return; }
        show("busy");
        try {
            const data = await post(config.scan, {code});
            if (!data.ok) { showError(errorText(data)); return; }
            current = {person: data.person, code};
            lastResult = data;
            paintResult(data);
            show("result");
            startCountdown(seconds);
        } catch (e) {
            if (e.message !== "session") showError(t().offline);
        }
    }

    function renderLabel(label) {
        const box = $("#totem-label");
        box.replaceChildren();
        const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined) n.textContent = text; return n; };
        const card = el("article", "label-card");
        const content = el("div", "label-content");
        const text = el("div");
        text.append(el("strong", "", label.name), el("p", "", label.job || ""), el("p", "", label.company || ""));
        const codeBox = el("div", "label-code");
        const qr = el("span", "qr");
        if (window.qrcode) { const q = qrcode(0, "M"); q.addData(label.qr); q.make(); qr.innerHTML = q.createSvgTag(3, 12); }
        codeBox.append(el("span", "label-category", label.category), qr);
        content.append(text, codeBox);
        card.append(el("span", "label-brand", label.event), content);
        box.append(card);
    }

    async function print(extra) {
        if (!current) return;
        clearTimer();
        show("busy");
        try {
            const data = await post(config.print, {...current, ...extra});
            if (!data.ok) {
                if (extra.reprint && (data.code === "bad_pin" || data.code === "pin_locked")) {
                    openPin(errorText(data));
                    return;
                }
                showError(errorText(data));
                return;
            }
            renderLabel(data.label);
            const simulated = data.mode === "simulation";
            $("#totem-print-title").textContent = simulated ? t().ready : t().printing;
            $("#totem-print-note").textContent = simulated ? t().simulated : t().collect;
            show("printing");
            later(simulated ? 8000 : 6000, backToIdle);
        } catch (e) {
            if (e.message !== "session") showError(t().offline);
        }
    }
    printButton.addEventListener("click", () => { if (state === "result") print({}); });
    cancelButton.addEventListener("click", backToIdle);

    // Tastierino PIN dello staff: ristampa controllata oppure apertura del pannello staff.
    let pinFor = "reprint";
    function openPin(message = "", purpose = "reprint") {
        pin = "";
        pinFor = purpose;
        pinValue.textContent = "";
        pinError.textContent = message;
        $("[data-i18n=pinHint]").textContent = purpose === "staff" ? t().staffPinHint : t().pinHint;
        show("pin");
        later(30000, backToIdle);
    }
    reprintButton.addEventListener("click", () => { if (state === "result") openPin(); });
    $("#totem-pin-cancel").addEventListener("click", backToIdle);
    root.querySelectorAll("[data-key]").forEach(button => button.addEventListener("click", () => {
        if (state !== "pin") return;
        later(30000, backToIdle);
        const key = button.dataset.key;
        if (key === "clear") pin = pin.slice(0, -1);
        else if (key === "ok") {
            if (pin.length >= 3) { if (pinFor === "staff") staffLogin(pin); else print({reprint: 1, pin}); }
            return;
        }
        else if (pin.length < 8) pin += key;
        pinError.textContent = "";
        pinValue.textContent = "•".repeat(pin.length);
    }));

    // Pannello staff: modalità, tempi, agenda e stampa di prova. Ogni modifica viene salvata subito.
    let staff = null;
    let staffChanged = false;
    const staffIdle = () => later(120000, closeStaff);
    function paintStaff() {
        root.querySelectorAll("#totem-staff-mode [data-mode]").forEach(b => b.setAttribute("aria-pressed", String(b.dataset.mode === staff.mode)));
        root.querySelectorAll("#totem-staff-speed [data-speed]").forEach(b => b.setAttribute("aria-pressed", String(b.dataset.speed === staff.sponsor_speed)));
        root.querySelectorAll("#totem-staff-agenda [data-agenda]").forEach(b => b.setAttribute("aria-pressed", String((b.dataset.agenda === "1") === staff.show_agenda)));
        $("#totem-staff-seconds").textContent = staff.print_seconds + " s";
    }
    async function staffCall(fields) {
        const data = await post(config.staff, fields);
        if (!data.ok && data.code === "staff_expired") { openPin(errorText(data), "staff"); return null; }
        return data;
    }
    async function staffLogin(code) {
        show("busy");
        try {
            const data = await post(config.staff, {action: "login", pin: code});
            if (!data.ok) { openPin(errorText(data), "staff"); return; }
            staff = data.state;
            $("#totem-staff-status").textContent = "";
            paintStaff();
            show("staff");
            staffIdle();
        } catch (e) {
            if (e.message !== "session") showError(t().offline);
        }
    }
    async function saveStaff(change) {
        const next = {...staff, ...change};
        staffIdle();
        try {
            const data = await staffCall({action: "save", mode: next.mode, print_seconds: next.print_seconds,
                sponsor_speed: next.sponsor_speed, show_agenda: next.show_agenda ? 1 : 0});
            if (!data) return;
            if (!data.ok) { $("#totem-staff-status").textContent = errorText(data); return; }
            staff = data.state;
            staffChanged = true;
            paintStaff();
            $("#totem-staff-status").textContent = t().saved;
        } catch (e) {
            if (e.message !== "session") $("#totem-staff-status").textContent = t().offline;
        }
    }
    async function closeStaff() {
        clearTimer();
        try { await post(config.staff, {action: "logout"}); } catch {}
        if (staffChanged) { location.reload(); return; }
        staff = null;
        backToIdle();
    }
    $("#totem-staff-open").addEventListener("click", () => {
        if (["idle", "pause", "agenda", "error", "result"].includes(state)) openPin("", "staff");
    });
    root.querySelectorAll("#totem-staff-mode [data-mode]").forEach(b => b.addEventListener("click", () => saveStaff({mode: b.dataset.mode})));
    root.querySelectorAll("#totem-staff-speed [data-speed]").forEach(b => b.addEventListener("click", () => saveStaff({sponsor_speed: b.dataset.speed})));
    root.querySelectorAll("#totem-staff-agenda [data-agenda]").forEach(b => b.addEventListener("click", () => saveStaff({show_agenda: b.dataset.agenda === "1"})));
    $("#totem-staff-less").addEventListener("click", () => saveStaff({print_seconds: Math.max(5, staff.print_seconds - 5)}));
    $("#totem-staff-more").addEventListener("click", () => saveStaff({print_seconds: Math.min(60, staff.print_seconds + 5)}));
    $("#totem-staff-close").addEventListener("click", closeStaff);
    $("#totem-staff-test").addEventListener("click", async () => {
        if (state !== "staff") return;
        show("busy");
        try {
            const data = await staffCall({action: "test_print"});
            if (!data) return;
            if (!data.ok) { show("staff"); $("#totem-staff-status").textContent = errorText(data); return; }
            renderLabel(data.label);
            const simulated = data.mode === "simulation";
            $("#totem-print-title").textContent = t().testTitle;
            $("#totem-print-note").textContent = simulated ? t().simulated : t().collect;
            show("printing");
            later(8000, () => { show("staff"); staffIdle(); });
        } catch (e) {
            if (e.message !== "session") showError(t().offline);
        }
    });

    // Agenda nella schermata di attesa: sessione in corso e le successive (al massimo 3).
    // In modalità "Solo agenda" la stessa agenda occupa lo schermo intero, con più sessioni.
    var agendaBox = $("#totem-agenda"); // var: applyLanguage può chiamare paintAgenda prima di questa riga
    var agendaFull = $("#totem-agenda-full");
    function renderAgendaInto(box, limit, emptyText) {
        const now = Date.now();
        const upcoming = (config.agenda || []).filter(s => Date.parse(s.end) > now);
        const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; n.textContent = text; return n; };
        if (!upcoming.length) {
            box.hidden = !emptyText;
            box.replaceChildren(...(emptyText ? [el("p", "totem-agenda-empty", emptyText)] : []));
            return;
        }
        box.hidden = false;
        const first = new Date(upcoming[0].start);
        const sameDay = first.toDateString() === new Date().toDateString();
        const day = first.toLocaleDateString(lang === "en" ? "en-GB" : "it-IT", {day: "2-digit", month: "2-digit"});
        // Sessioni consecutive: ci si ferma a un salto di oltre 12 ore (per esempio la notte tra due giorni di evento).
        const next = [];
        for (const s of upcoming) {
            if (next.length >= limit) break;
            if (next.length && Date.parse(s.start) - Date.parse(next[next.length - 1].start) > 12 * 3600e3) break;
            next.push(s);
        }
        const dayOf = s => new Date(s.start).toLocaleDateString(lang === "en" ? "en-GB" : "it-IT", {day: "2-digit", month: "2-digit"});
        const rows = next.map(s => {
            const live = Date.parse(s.start) <= now;
            const row = el("li", live ? "live" : "", "");
            const otherDay = new Date(s.start).toDateString() !== first.toDateString();
            const time = live ? t().agendaNow : (otherDay ? dayOf(s) + " " : "") + s.time;
            row.append(el("span", "totem-agenda-time", time), el("span", "totem-agenda-title", s.title));
            if (s.room) row.append(el("span", "totem-agenda-room", s.room));
            return row;
        });
        const list = document.createElement("ul");
        list.append(...rows);
        box.replaceChildren(el("p", "totem-agenda-head", sameDay ? t().agendaTitle : t().agendaNext(day)), list);
    }
    function paintAgenda() {
        if (agendaBox) renderAgendaInto(agendaBox, 3, "");
        if (agendaFull && config.totemMode === "agenda") renderAgendaInto(agendaFull, 8, t().agendaEmpty);
    }
    if (config.totemMode === "agenda" || (config.agenda && config.agenda.length)) { paintAgenda(); setInterval(paintAgenda, 30000); }

    // QR del Wi-Fi.
    if (config.wifi) {
        const box = $("#totem-wifi-qr");
        if (window.qrcode) { const q = qrcode(0, "M"); q.addData(config.wifi.payload); q.make(); box.innerHTML = q.createSvgTag(6, 12); }
        $("#totem-wifi-ssid").textContent = config.wifi.ssid;
        $("#totem-wifi-password").textContent = config.wifi.password || "—";
        $("#totem-wifi-password").previousElementSibling.hidden = !config.wifi.password;
        $("#totem-wifi-password").hidden = !config.wifi.password;
        $("#totem-wifi-open").addEventListener("click", () => {
            if (!["idle", "agenda", "result", "error"].includes(state)) return;
            show("wifi");
            later(45000, backToIdle);
        });
        $("#totem-wifi-close").addEventListener("click", backToIdle);
    }

    // Loghi degli sponsor: banner continuo da destra a sinistra, uno dopo l'altro.
    // Il nastro contiene due copie identiche della sequenza e scorre di metà della sua larghezza,
    // così il ricongiungimento non si vede. La sequenza si ripete finché riempie lo schermo.
    const strip = $("#totem-sponsor-strip");
    if (strip && config.sponsors.length) {
        const logo = (s, hidden) => {
            const img = document.createElement("img");
            img.src = s.logo; img.alt = hidden ? "" : s.name; img.decoding = "async";
            return img;
        };
        const track = document.createElement("div");
        track.className = "totem-sponsor-track";
        strip.replaceChildren(track);
        const build = () => {
            track.replaceChildren(logo(config.sponsors[0], true));          // misura un logo con le regole CSS attuali
            const probe = track.firstElementChild;
            const itemWidth = (probe.getBoundingClientRect().width + parseFloat(getComputedStyle(probe).marginRight)) || innerWidth * 0.28;
            const repeat = Math.max(1, Math.ceil(innerWidth / (itemWidth * config.sponsors.length)));
            const sequence = Array.from({length: repeat}, () => config.sponsors).flat();
            track.replaceChildren(
                ...sequence.map((s, i) => logo(s, i >= config.sponsors.length)),
                ...sequence.map(s => logo(s, true))
            );
            const factor = {slow: 0.6, normal: 1, fast: 1.6}[config.speed] || 1;
            const pixelsPerSecond = Math.max(40, innerWidth / 10 * factor);
            track.style.setProperty("--duration", (sequence.length * itemWidth / pixelsPerSecond).toFixed(1) + "s");
        };
        build();
        let resized = null;
        addEventListener("resize", () => { clearTimeout(resized); resized = setTimeout(build, 300); });
    }

    // Lettore QR USB/Bluetooth: si comporta da tastiera e scrive il codice seguito da Invio.
    // Nessun campo a schermo: i tasti vengono raccolti solo se arrivano in rapida successione.
    let typed = "";
    let typedAt = 0;
    document.addEventListener("keydown", event => {
        const now = Date.now();
        if (now - typedAt > 300) typed = "";
        typedAt = now;
        if (event.key === "Enter") {
            if (state === "idle" && typed.length === 32) { lastCode = ""; handleCode(typed); }
            typed = "";
        } else if (/^[0-9a-fA-F]$/.test(event.key) && typed.length < 32) {
            typed += event.key;
        }
    });

    async function startCamera() {
        try {
            const stream = await navigator.mediaDevices.getUserMedia({
                video: {facingMode: {ideal: "user"}, width: {ideal: 1280}, height: {ideal: 720}}, audio: false
            });
            video.srcObject = stream;
            await video.play();
            cameraStatus.textContent = "";
            requestAnimationFrame(scanLoop);
        } catch {
            root.classList.add("no-camera");
            cameraStatus.textContent = t().noCamera;
        }
    }

    let lastScan = 0;
    function scanLoop(time) {
        requestAnimationFrame(scanLoop);
        if (state !== "idle" || time - lastScan < 200 || !video.videoWidth || !window.jsQR) return;
        lastScan = time;
        const scale = Math.min(1, 640 / video.videoWidth);
        canvas.width = Math.round(video.videoWidth * scale);
        canvas.height = Math.round(video.videoHeight * scale);
        context.drawImage(video, 0, 0, canvas.width, canvas.height);
        const found = jsQR(context.getImageData(0, 0, canvas.width, canvas.height).data, canvas.width, canvas.height,
            {inversionAttempts: "dontInvert"});
        if (found?.data) handleCode(found.data);
    }

    const wake = async () => { try { await navigator.wakeLock?.request("screen"); } catch {} };
    document.addEventListener("visibilitychange", () => { if (document.visibilityState === "visible") wake(); });

    applyLanguage();
    backToIdle();
    wake();
    window.addEventListener("load", startCamera, {once: true});
})();
