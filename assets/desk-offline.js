(() => {
    const desk = document.querySelector("#desk-offline");
    if (!desk) return;
    const input = desk.querySelector("#badge-code");
    const camera = desk.querySelector("#camera-start");
    const submit = desk.querySelector("#desk-queue-scan");
    const retry = desk.querySelector("#desk-retry");
    const network = desk.querySelector("#desk-network");
    const state = desk.querySelector("#desk-state");
    const pending = desk.querySelector("#desk-pending");
    const scanResult = desk.querySelector("#desk-scan-result");
    const results = desk.querySelector("#desk-sync-results");
    const prefix = `eventizer:desk:${desk.dataset.scope}:`;
    const operation = `${prefix}scan:`;
    const stationKey = `${prefix}station`;
    const labels = {
        recorded: "Presenza registrata.",
        duplicate: "Possibile duplicato: la presenza era già registrata.",
        invalid: "Scansione rifiutata: biglietto non più valido. Verifica dal Desk."
    };
    const uuid = () => crypto.randomUUID().replaceAll("-", "");
    const MAX_AGE = 12 * 60 * 60 * 1000;
    let roster = new Map();
    const accepted = new Set();
    let syncedAt = 0, syncing = false, blocked = false, station, connected = false, attention = false;
    try {
        station = localStorage.getItem(stationKey) || uuid();
        localStorage.setItem(stationKey, station);
    } catch {
        network.textContent = "Memoria locale non disponibile: usa il Desk online.";
        retry.disabled = true;
        return;
    }

    function queue() {
        return Object.keys(localStorage).filter(key => key.startsWith(operation))
            .map(key => localStorage.getItem(key)).filter(value => value !== null).map(JSON.parse);
    }

    function ready() {
        return !blocked && Date.now() - syncedAt < MAX_AGE;
    }

    function refreshControls() {
        if (!ready()) {
            camera.disabled = submit.disabled = input.disabled = true;
            roster.clear();
        } else if (desk.querySelector("#camera-video").hidden) {
            camera.disabled = submit.disabled = input.disabled = false;
        }
        state.textContent = !ready() || attention ? "Da verificare" : connected ? "Online" : "Offline — in coda";
        pending.textContent = `Postazione ${station.slice(0, 8)} · ${queue().length} in attesa`;
    }

    function showOutcome(outcome) {
        if (outcome !== "recorded") attention = true;
        const item = document.createElement("li");
        item.textContent = labels[outcome];
        results.prepend(item);
        if (results.children.length > 25) results.lastElementChild.remove();
    }

    async function sync(forceRoster = false) {
        if (syncing || blocked) return;
        syncing = retry.disabled = true;
        try {
            let snapshot = forceRoster || Date.now() - syncedAt >= 5 * 60 * 1000;
            for (;;) {
                const waiting = queue();
                const scans = waiting.slice(0, 25);
                const response = await fetch(desk.dataset.sync, {
                    method: "POST", credentials: "same-origin", cache: "no-store",
                    signal: AbortSignal.timeout(12000),
                    body: new URLSearchParams({
                        csrf: desk.querySelector("[name=csrf]").value, station,
                        pending: Math.min(waiting.length, 500), scans: JSON.stringify(scans), roster: snapshot ? "1" : "0"
                    })
                });
                if (response.redirected || [400, 401, 403, 404].includes(response.status)) {
                    blocked = true;
                    network.textContent = "Sincronizzazione sospesa. Riapri la scansione rapida con lo stesso account: la coda resta in questo browser.";
                    return;
                }
                if (!response.ok || !response.headers.get("content-type")?.startsWith("application/json")) {
                    throw new Error("Sync unavailable");
                }
                const data = await response.json();
                if (snapshot) {
                    roster = new Map(data.roster);
                    syncedAt = Date.now();
                    snapshot = false;
                }
                if (data.outcomes.length !== scans.length || data.outcomes.some(({ key, outcome }, i) =>
                    key !== scans[i].key || !Object.hasOwn(labels, outcome))) throw new Error("Invalid receipts");
                data.outcomes.forEach(({ key, outcome }, i) => {
                    localStorage.removeItem(operation + key);
                    if (outcome !== "invalid") accepted.add(scans[i].hash);
                    showOutcome(outcome);
                });
                if (waiting.length <= scans.length) break;
            }
            network.textContent = `Connessa. Ultimo elenco biglietti: ${new Date(syncedAt).toLocaleTimeString("it-IT")}.`;
            connected = true;
        } catch {
            connected = false;
            network.textContent = ready()
                ? "Sincronizzazione non disponibile. Puoi scansionare i biglietti già sincronizzati."
                : "Sincronizzazione non disponibile; serve una connessione per caricare l’elenco dei biglietti.";
        } finally {
            syncing = false;
            retry.disabled = blocked;
            refreshControls();
        }
    }

    input.form.addEventListener("submit", async event => {
        event.preventDefault();
        if (!ready()) { refreshControls(); return; }
        const badge = input.value.trim().toLowerCase();
        if (!/^[a-f0-9]{32}$/.test(badge)) {
            scanResult.textContent = "Codice QR Eventizer non valido.";
            return;
        }
        input.value = "";
        try {
            const bytes = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(badge));
            const hash = Array.from(new Uint8Array(bytes), value => value.toString(16).padStart(2, "0")).join("");
            if (!ready()) { refreshControls(); return; }
            const person = roster.get(hash);
            const waiting = queue();
            if (!person) {
                scanResult.textContent = "Biglietto non sincronizzato: aggiorna l’elenco con la rete o verifica dal Desk online.";
            } else if (accepted.has(hash) || waiting.some(scan => scan.hash === hash)) {
                scanResult.textContent = "Possibile duplicato: questo biglietto è già stato acquisito su questa postazione.";
            } else if (waiting.length >= 500) {
                scanResult.textContent = "Coda piena: sincronizza prima di acquisire altri biglietti.";
            } else {
                const key = uuid();
                localStorage.setItem(operation + key, JSON.stringify({ key, hash, person }));
                scanResult.textContent = "Scansione accodata; la presenza sarà confermata dal server.";
                if (navigator.onLine) void sync();
            }
            refreshControls();
        } catch {
            scanResult.textContent = "Impossibile salvare la scansione in questo browser. Verifica la memoria locale.";
        }
        if (window.matchMedia("(pointer:fine)").matches) input.focus({preventScroll:true});
    });
    retry.addEventListener("click", () => {
        attention = false;
        void sync(true);
    });
    window.addEventListener("online", () => void sync(true));
    window.addEventListener("offline", () => {
        connected = false;
        network.textContent = ready() ? "Offline: i biglietti già sincronizzati vanno in coda." : "Offline: nessun elenco valido.";
        refreshControls();
    });
    window.addEventListener("beforeunload", event => {
        if (!queue().length) return;
        event.preventDefault();
        event.returnValue = "";
    });
    setInterval(() => void sync(), 30000);
    refreshControls();
    void sync(true);
})();
