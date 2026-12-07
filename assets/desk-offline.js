(() => {
    const desk = document.querySelector("#desk-offline");
    if (!desk) return;
    if (!matchMedia("(max-width: 760px), (hover: none) and (pointer: coarse)").matches) {
        location.replace(desk.dataset.desktopScan);
        return;
    }
    const input = desk.querySelector("#badge-code");
    const camera = desk.querySelector("#camera-start");
    const retry = desk.querySelector("#desk-retry");
    const video = desk.querySelector("#camera-video");
    const scanResult = desk.querySelector("#camera-status");
    const reprint = desk.querySelector("#desk-reprint");
    const prefix = `eventizer:desk:${desk.dataset.scope}:`;
    const operation = `${prefix}scan:`;
    const stationKey = `${prefix}station`;
    const labels = {
        recorded: "Presenza registrata.",
        duplicate: "Presenza già registrata.",
        invalid: "Biglietto non valido."
    };
    const uuid = () => crypto.randomUUID().replaceAll("-", "");
    const MAX_AGE = 12 * 60 * 60 * 1000;
    let roster = new Map();
    let syncedAt = 0, syncing = false, blocked = false, station, latestKey;
    try {
        station = localStorage.getItem(stationKey) || uuid();
        localStorage.setItem(stationKey, station);
    } catch {
        scanResult.textContent = "Memoria locale non disponibile.";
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
        camera.disabled = !ready() || !video.hidden;
        if (!ready()) roster.clear();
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
                    reprint.hidden = true;
                    scanResult.textContent = "Sessione scaduta o postazione non disponibile. Riapri il Desk.";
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
                data.outcomes.forEach(({ key, outcome, reprint: printUrl }) => {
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
                if (!scans.length || !queue().length) break;
            }
            retry.hidden = true;
            if (!latestKey && scanResult.dataset.initial === "1") {
                scanResult.textContent = "";
                delete scanResult.dataset.initial;
            }
        } catch {
            if (!ready()) scanResult.textContent = "Connessione necessaria per iniziare.";
            else if (latestKey) scanResult.textContent = "Scansione in coda. Non ancora confermata.";
            retry.hidden = ready();
        } finally {
            syncing = false;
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
            const person = roster.get(hash);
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
                localStorage.setItem(operation + key, JSON.stringify({ key, hash, person }));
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
