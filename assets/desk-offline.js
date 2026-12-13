(() => {
    const desk = document.querySelector("#desk-offline");
    if (!desk) return;
    let recovering = desk.dataset.recovery === "1";
    if (!recovering && !matchMedia("(max-width: 760px), (hover: none) and (pointer: coarse)").matches) {
        location.replace(desk.dataset.desktopScan);
        return;
    }
    const input = desk.querySelector("#badge-code");
    const camera = desk.querySelector("#camera-start");
    const retry = desk.querySelector("#desk-retry");
    const video = desk.querySelector("#camera-video");
    const scanResult = desk.querySelector("#camera-status");
    const pendingStatus = desk.querySelector("#desk-pending");
    const review = desk.querySelector("#desk-review");
    const reviewStatus = review.querySelector("#desk-review-status");
    const reviewList = review.querySelector("ul");
    const reprint = desk.querySelector("#desk-reprint");
    const prefix = `eventizer:desk:${desk.dataset.scope}:`;
    const operation = `${prefix}scan:`;
    const rejection = `${prefix}rejected:`;
    const stationKey = `${prefix}station`;
    const labels = {
        recorded: "Presenza registrata.",
        duplicate: "Presenza già registrata.",
        invalid: "Biglietto non valido.",
        invalid_time: "Orario della scansione non valido."
    };
    const uuid = () => crypto.randomUUID().replaceAll("-", "");
    const MAX_AGE = 12 * 60 * 60 * 1000;
    const syncError = "Sincronizzazione non riuscita. Riprova.";
    let roster = new Map();
    let syncedAt = 0, blocked = false, station, latestKey, renderedRejections;
    let syncInFlight, refreshingRoster;

    function stored(namespace) {
        return Object.keys(localStorage).filter(key => key.startsWith(namespace))
            .map(key => localStorage.getItem(key)).filter(value => value !== null).map(JSON.parse);
    }

    const queue = () => stored(operation);
    const scanTime = new Intl.DateTimeFormat("it-IT", {dateStyle: "short", timeStyle: "medium"});
    function renderQueue() {
        const pending = `Scansioni in attesa: ${queue().length}.`;
        if (pendingStatus.textContent !== pending) pendingStatus.textContent = pending;
        const rejected = stored(rejection).sort((a, b) => a.at - b.at);
        const signature = rejected.map(scan => scan.key).join(",");
        if (renderedRejections === signature) return;
        renderedRejections = signature;
        review.hidden = rejected.length === 0;
        reviewStatus.textContent = `Scansioni respinte da verificare: ${rejected.length}.`;
        reviewList.replaceChildren(...rejected.map(({key, at, suffix, person, outcome}) => {
            const item = document.createElement("li");
            const message = document.createElement("p");
            const reference = suffix ? `Biglietto …${suffix}` : (person ? `Partecipante #${person}` : `Scansione #${key.slice(-8)}`);
            message.textContent = `${labels[outcome] ?? labels.invalid} ${reference} · ${scanTime.format(at)}`;
            const search = document.createElement("a");
            search.className = "button secondary";
            search.href = desk.dataset.search;
            search.textContent = "Cerca per nome";
            const done = document.createElement("button");
            done.type = "button";
            done.className = "secondary";
            done.textContent = "Segna come verificata";
            done.addEventListener("click", () => {
                try {
                    localStorage.removeItem(rejection + key);
                    renderQueue();
                    (reviewList.querySelector("button") ?? pendingStatus).focus();
                } catch {
                    scanResult.textContent = "Impossibile aggiornare le scansioni da verificare.";
                }
            });
            const actions = document.createElement("div");
            actions.className = "row";
            actions.append(search, done);
            item.append(message, actions);
            return item;
        }));
    }

    try {
        station = localStorage.getItem(stationKey) || uuid();
        localStorage.setItem(stationKey, station);
        renderQueue();
    } catch {
        scanResult.textContent = "Memoria locale non disponibile.";
        return;
    }

    function ready() {
        return !recovering && !blocked && Date.now() - syncedAt < MAX_AGE;
    }

    function refreshControls() {
        if (recovering) {
            camera.hidden = true;
            reprint.hidden = true;
        }
        camera.disabled = !ready() || !video.hidden;
        if (!ready()) roster.clear();
    }

    function sync(forceRoster = false) {
        if (!navigator.onLine) return Promise.resolve(false);
        if (syncInFlight) {
            return forceRoster && !refreshingRoster ? syncInFlight.then(() => sync(true)) : syncInFlight;
        }
        refreshingRoster = forceRoster || Date.now() - syncedAt >= 5 * 60 * 1000;
        syncInFlight = syncDesk(refreshingRoster).finally(() => {
            syncInFlight = undefined;
        });
        return syncInFlight;
    }

    async function syncDesk(snapshot) {
        retry.disabled = true;
        try {
            blocked = !await window.operatorSession.check();
            if (blocked) {
                reprint.hidden = true;
                scanResult.textContent = "Scansioni conservate su questo dispositivo. Accedi con lo stesso operatore per sincronizzarle.";
                return false;
            }
            const csrf = desk.querySelector("[name=csrf]");
            let refreshed = false;
            for (;;) {
                const waiting = queue();
                const scans = waiting.slice(0, 25);
                const submittedCsrf = csrf.value;
                const response = await fetch(desk.dataset.sync, {
                    method: "POST", credentials: "same-origin", cache: "no-store",
                    signal: AbortSignal.timeout(12000),
                    body: new URLSearchParams({
                        csrf: submittedCsrf, station,
                        pending: Math.min(waiting.length, 500),
                        scans: JSON.stringify(scans.map(({key, hash, person, at}) => ({key, hash, person, at}))),
                        roster: snapshot && !recovering ? "1" : "0"
                    })
                });
                if (!refreshed && (response.status === 400 || response.status === 401 || response.redirected)) {
                    refreshed = true;
                    blocked = !await window.operatorSession.check();
                    if (blocked) {
                        reprint.hidden = true;
                        scanResult.textContent = "Scansioni conservate su questo dispositivo. Accedi con lo stesso operatore per sincronizzarle.";
                        return false;
                    }
                    if (submittedCsrf !== csrf.value) continue;
                }
                if (!response.ok || !response.headers.get("content-type")?.startsWith("application/json")) {
                    throw new Error("Sync unavailable");
                }
                const data = await response.json();
                if (data.recovery === true) {
                    recovering = true;
                    snapshot = false;
                    refreshControls();
                } else if (snapshot && !recovering) {
                    roster = new Map(data.roster);
                    syncedAt = Date.now();
                    snapshot = false;
                }
                if (data.outcomes.length !== scans.length || data.outcomes.some(({ key, outcome }, i) =>
                    key !== scans[i].key || !Object.hasOwn(labels, outcome))) throw new Error("Invalid receipts");
                data.outcomes.forEach(({ key, outcome, reprint: printUrl }, index) => {
                    if ((outcome === "invalid" || outcome === "invalid_time") && localStorage.getItem(operation + key) !== null) {
                        const {at, suffix, person} = scans[index];
                        localStorage.setItem(rejection + key, JSON.stringify({key, at: at ?? Date.now(), suffix, person, outcome}));
                    }
                    localStorage.removeItem(operation + key);
                    if (key === latestKey) {
                        scanResult.textContent = labels[outcome];
                        if (outcome === "duplicate" && printUrl) {
                            reprint.action = printUrl;
                            reprint.hidden = false;
                        }
                        latestKey = undefined;
                    }
                });
                renderQueue();
                if (!scans.length || !queue().length) break;
            }
            retry.hidden = true;
            if (recovering) {
                scanResult.textContent = "Desk chiuso. Nessuna scansione in attesa su questo dispositivo.";
            } else if (!latestKey && scanResult.dataset.initial === "1") {
                scanResult.textContent = "";
                delete scanResult.dataset.initial;
            }
            if (scanResult.textContent === syncError) scanResult.textContent = "";
            return true;
        } catch {
            if (recovering) scanResult.textContent = "Recupero non riuscito. Verifica la rete e usa il dispositivo e l’account originali.";
            else if (!ready()) scanResult.textContent = "Connessione necessaria per iniziare.";
            else if (latestKey) scanResult.textContent = "Scansione in coda. Non ancora confermata.";
            else scanResult.textContent = syncError;
            retry.hidden = false;
            return false;
        } finally {
            retry.disabled = blocked;
            refreshControls();
        }
    }

    camera.addEventListener("click", () => {
       latestKey = undefined;
       reprint.hidden = true;
    });
    input.form.addEventListener("submit", async event => {
        event.preventDefault();
       latestKey = undefined;
       reprint.hidden = true;
        if (!ready()) { refreshControls(); return; }
        const badge = input.value.trim().toLowerCase();
        delete scanResult.dataset.initial;
        if (!/^[a-f0-9]{32}$/.test(badge)) {
            scanResult.textContent = "Codice QR Eventizer non valido.";
            return;
        }
        input.value = "";
        scanResult.textContent = "Registrazione…";
        try {
            const bytes = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(badge));
            const hash = Array.from(new Uint8Array(bytes), value => value.toString(16).padStart(2, "0")).join("");
            if (!ready()) { refreshControls(); return; }
            let person = roster.get(hash);
            if (!person && navigator.onLine) {
                if (!await sync(true)) {
                    if (scanResult.textContent === "Registrazione…") {
                        scanResult.textContent = syncError;
                        retry.hidden = false;
                    }
                    return;
                }
                person = roster.get(hash);
            }
            const waiting = queue();
            const queued = waiting.find(scan => scan.hash === hash);
            if (!person) {
                scanResult.textContent = "Biglietto non disponibile su questa postazione.";
                retry.hidden = false;
            } else if (queued) {
                latestKey = queued.key;
                scanResult.textContent = "Scansione in coda. Non ancora confermata.";
                if (navigator.onLine) void sync();
            } else if (waiting.length >= 500) {
                scanResult.textContent = "Coda piena: sincronizza prima di acquisire altri biglietti.";
            } else {
                const key = uuid();
                localStorage.setItem(operation + key, JSON.stringify({ key, hash, person, suffix: badge.slice(-8), at: Date.now() }));
                renderQueue();
                latestKey = key;
                if (navigator.onLine) void sync();
                else scanResult.textContent = "Scansione in coda. Non ancora confermata.";
            }
            refreshControls();
        } catch {
            scanResult.textContent = "Impossibile salvare la scansione in questo browser. Verifica la memoria locale.";
        }
    });
    retry.addEventListener("click", () => void sync(true));
    window.addEventListener("online", () => void sync(true));
    document.addEventListener("visibilitychange", () => {
        if (document.visibilityState === "visible") void sync(true);
    });
    window.addEventListener("storage", event => {
        if (event.key !== null && !event.key.startsWith(operation) && !event.key.startsWith(rejection)) return;
        try {
            renderQueue();
        } catch {
            scanResult.textContent = "Impossibile leggere lo stato delle scansioni.";
        }
    });
    window.addEventListener("beforeunload", event => {
        if (!queue().length) return;
        event.preventDefault();
        event.returnValue = "";
    });
    setInterval(() => void sync(), 30000);
    refreshControls();
    scanResult.dataset.initial = "1";
    void sync(true);
})();
