"use strict";
// Cruscotto dal vivo dell'evento: legge i dati iniziali dalla pagina e li aggiorna periodicamente.
(() => {
    const board = document.querySelector("[data-live-board]");
    if (!board) return;
    const $ = (selector, root = board) => root.querySelector(selector);
    const SVG = "http://www.w3.org/2000/svg";
    const refreshMs = Math.max(10, parseInt(board.dataset.liveRefresh, 10) || 20) * 1000;
    const hideNames = document.querySelector("[data-live-hide-names]");
    const NAMES_KEY = "eventizer-live-hide-names";
    let last = null;
    let loading = false;

    const number = value => (value === null || value === undefined) ? "–" : Number(value).toLocaleString("it-IT");
    function setTile(key, value, hint) {
        const tile = $(`[data-live-tile="${key}"]`);
        const node = $(`[data-live="${key}"]`);
        if (node) node.textContent = value;
        if (tile && hint !== undefined) {
            let p = $(`[data-live-hint="${key}"]`, tile);
            if (!p) { p = document.createElement("p"); p.className = "live-hint"; p.dataset.liveHint = key; tile.append(p); }
            p.textContent = hint;
        }
    }
    function toggleTile(key, visible) {
        const tile = $(`[data-live-tile="${key}"]`);
        if (tile) tile.hidden = !visible;
    }

    function paintGauge(percent) {
        const circle = $("[data-live-gauge]");
        const length = 2 * Math.PI * 52;
        const ratio = percent === null ? 0 : Math.min(100, percent) / 100;
        circle.style.strokeDasharray = `${length}`;
        circle.style.strokeDashoffset = `${length * (1 - ratio)}`;
        setTile("percent", percent === null ? "–" : percent + "%");
    }

    function paintChart(timeline) {
        const box = $("[data-live-chart]");
        const empty = $("[data-live-chart-empty]");
        const total = timeline.reduce((sum, slot) => sum + slot.n, 0);
        empty.hidden = total > 0;
        box.hidden = total === 0;
        if (!total) { box.replaceChildren(); return; }
        const max = Math.max(...timeline.map(slot => slot.n), 1);
        const width = 600, height = 200, pad = 22, gap = 3;
        const barWidth = (width - gap * (timeline.length - 1)) / timeline.length;
        const svg = document.createElementNS(SVG, "svg");
        svg.setAttribute("viewBox", `0 0 ${width} ${height + pad}`);
        svg.setAttribute("preserveAspectRatio", "none");
        const labelEvery = Math.max(1, Math.ceil(timeline.length / 8));
        timeline.forEach((slot, i) => {
            const x = i * (barWidth + gap);
            const h = slot.n ? Math.max(3, slot.n / max * (height - 18)) : 0;
            const rect = document.createElementNS(SVG, "rect");
            rect.setAttribute("x", x); rect.setAttribute("y", height - h);
            rect.setAttribute("width", barWidth); rect.setAttribute("height", h);
            rect.setAttribute("rx", Math.min(4, barWidth / 3));
            rect.setAttribute("class", i === timeline.length - 1 ? "live-bar live-bar-now" : "live-bar");
            const title = document.createElementNS(SVG, "title");
            title.textContent = `${slot.t}: ${slot.n} arrivi`;
            rect.append(title);
            svg.append(rect);
            if (slot.n && barWidth >= 14) {
                const value = document.createElementNS(SVG, "text");
                value.setAttribute("x", x + barWidth / 2); value.setAttribute("y", height - h - 4);
                value.setAttribute("class", "live-bar-value");
                value.textContent = slot.n;
                svg.append(value);
            }
            if (i % labelEvery === 0 || i === timeline.length - 1) {
                const label = document.createElementNS(SVG, "text");
                label.setAttribute("x", x + barWidth / 2); label.setAttribute("y", height + pad - 4);
                label.setAttribute("class", "live-axis");
                label.textContent = slot.t;
                svg.append(label);
            }
        });
        box.replaceChildren(svg);
    }

    function paintRecent(recent) {
        const list = $("[data-live-recent]");
        $("[data-live-recent-empty]").hidden = recent.length > 0;
        const hidden = hideNames && hideNames.checked;
        list.replaceChildren(...recent.map(person => {
            const li = document.createElement("li");
            const time = document.createElement("span");
            time.className = "live-recent-time";
            time.textContent = person.time;
            const who = document.createElement("span");
            who.className = "live-recent-name";
            const parts = person.name.split(" ");
            who.textContent = hidden ? parts[0] + (parts.length > 1 ? " " + parts.slice(1).join(" ").charAt(0) + "." : "") : person.name;
            li.append(time, who);
            if (person.company && !hidden) {
                const company = document.createElement("span");
                company.className = "live-recent-company";
                company.textContent = person.company;
                li.append(company);
            }
            return li;
        }));
    }

    function paint(data) {
        last = data;
        paintGauge(data.percent);
        setTile("arrivals", number(data.arrivals), data.capacity ? `capienza ${number(data.capacity)}` : undefined);
        setTile("registered", number(data.registered),
            data.registered > data.arrivals ? `ne mancano ${number(data.registered - Math.min(data.arrivals, data.registered))}` : "tutti arrivati");
        setTile("last15", number(data.last15));
        setTile("last60", number(data.last60));
        setTile("desk", number(data.desk));
        setTile("totem", number(data.totem));
        setTile("walkins", number(data.walkins));
        setTile("printed", number(data.printed), data.delivered ? `consegnate ${number(data.delivered)}` : undefined);
        setTile("queued", number(data.queued));
        setTile("stations", `${number(data.stations.online)} / ${number(data.stations.total)}`);
        toggleTile("stations", data.stations.total > 0);
        setTile("waitlist", number(data.waitlist));
        toggleTile("waitlist", data.waitlist !== null);
        setTile("contacts", number(data.contacts));
        if (data.gamification) setTile("gamification", number(data.gamification.points), `${number(data.gamification.players)} partecipanti in classifica`);
        toggleTile("gamification", !!data.gamification);
        paintChart(data.timeline);
        paintRecent(data.recent);
        $("[data-live-status]").textContent = `Aggiornato alle ${data.updated} · ogni ${refreshMs / 1000} secondi`;
    }

    async function refresh() {
        if (document.hidden || loading) return;
        loading = true;
        try {
            const response = await fetch(board.dataset.liveUrl, {
                headers: {Accept: "application/json"}, cache: "no-store", signal: AbortSignal.timeout(10000)
            });
            if (!response.ok) throw new Error(String(response.status));
            paint(await response.json());
            $("[data-live-error]").hidden = true;
            board.classList.remove("live-stale");
        } catch {
            $("[data-live-error]").hidden = false;
            board.classList.add("live-stale");
        } finally {
            loading = false;
        }
    }

    try { paint(JSON.parse($("[data-live-initial]").textContent)); } catch { refresh(); }
    setInterval(refresh, refreshMs);
    document.addEventListener("visibilitychange", refresh);

    if (hideNames) {
        hideNames.checked = localStorage.getItem(NAMES_KEY) === "1";
        if (last) paintRecent(last.recent);
        hideNames.addEventListener("change", () => {
            localStorage.setItem(NAMES_KEY, hideNames.checked ? "1" : "0");
            if (last) paintRecent(last.recent);
        });
    }
    const fullscreen = document.querySelector("[data-live-fullscreen]");
    if (fullscreen) {
        if (!document.fullscreenEnabled) fullscreen.hidden = true;
        fullscreen.addEventListener("click", () => {
            if (document.fullscreenElement) document.exitFullscreen();
            else board.requestFullscreen().catch(() => {});
        });
    }
})();
