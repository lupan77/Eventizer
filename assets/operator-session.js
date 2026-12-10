(() => {
    const notice = document.querySelector("#operator-session");
    if (!notice) return;
    const message = notice.querySelector("span");
    let checking;

    function check() {
        return checking ??= (async () => {
            const response = await fetch(notice.dataset.status, {
                credentials: "same-origin", cache: "no-store", signal: AbortSignal.timeout(12000)
            });
            let session;
            if (response.status !== 401) {
                if (!response.ok || response.redirected) throw new Error("Session status unavailable");
                session = await response.json();
                if (typeof session.csrf !== "string") throw new Error("Invalid session status");
            }
            if (session?.operator !== notice.dataset.operator) {
                message.textContent = "Sessione scaduta o accesso cambiato. ";
                notice.hidden = false;
                return false;
            }
            for (const input of document.querySelectorAll('input[name="csrf"]')) input.value = session.csrf;
            notice.hidden = true;
            return true;
        })().finally(() => { checking = undefined; });
    }

    const refresh = () => {
        if (document.visibilityState === "visible" && navigator.onLine) void check().catch(() => {});
    };
    window.operatorSession = {check};
    window.addEventListener("pageshow", refresh);
    window.addEventListener("online", refresh);
    document.addEventListener("visibilitychange", refresh);

    let verifiedForm;
    const pendingForms = new WeakSet();
    document.addEventListener("submit", async event => {
        const form = event.target;
        if (form.id === "desk-local-scan" || form === verifiedForm ||
            form.method !== "post" || !form.querySelector('input[name="csrf"]')) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        if (pendingForms.has(form)) return;
        pendingForms.add(form);
        try {
            if (!await check()) return;
            verifiedForm = form;
            form.requestSubmit(event.submitter ?? undefined);
        } catch {
            message.textContent = "Verifica dell’accesso non riuscita. Controlla la rete e riprova. ";
            notice.hidden = false;
        } finally {
            verifiedForm = undefined;
            pendingForms.delete(form);
        }
    }, true);
})();
