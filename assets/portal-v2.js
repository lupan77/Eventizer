const cookieNotice = document.querySelector("[data-cookie-notice]");
if (cookieNotice) {
    const button = cookieNotice.querySelector("button");
    const storageKey = "eventizer.cookie-notice.v1:" + document.querySelector('link[rel="manifest"]').getAttribute("href");
    try {
        cookieNotice.hidden = localStorage.getItem(storageKey) === "acknowledged";
    } catch {
        cookieNotice.hidden = false;
    }
    button.addEventListener("click", () => {
        cookieNotice.hidden = true;
        try {
            localStorage.setItem(storageKey, "acknowledged");
        } catch {}
    });
}

const bannerCarousel=document.querySelector("[data-banner-carousel]");
if(bannerCarousel){
    const track=bannerCarousel.querySelector(".banner-track");
    const controls=bannerCarousel.querySelector(".banner-controls");
    const pause=controls?.querySelector("[data-banner-pause]");
    const slides=[...track.children];
    const reducedMotion=window.matchMedia("(prefers-reduced-motion:reduce)");
    const delay=Number(bannerCarousel.dataset.bannerCarousel)*1000;
    let frame,timer,paused=false;
    let hovered=window.matchMedia("(hover:hover)").matches&&bannerCarousel.matches(":hover");
    const active=()=>Math.min(slides.length-1,Math.max(0,Math.round(track.scrollLeft/track.clientWidth)||0));
    const go=index=>track.scrollTo({left:index*track.clientWidth,behavior:reducedMotion.matches?"instant":"smooth"});
    const step=offset=>go((active()+offset+slides.length)%slides.length);
    function scheduleRotation(){
        clearTimeout(timer);
        if(paused||hovered||document.hidden||reducedMotion.matches||bannerCarousel.querySelector(":focus-visible"))return;
        timer=setTimeout(()=>{
            step(1);
            scheduleRotation();
        },delay);
    }
    function updateCurrent(){
        const current=active();
        slides.forEach((slide,index)=>{
            slide.inert=index!==current&&!slide.contains(document.activeElement);
        });
    }
    track.addEventListener("scroll",()=>{
        cancelAnimationFrame(frame);
        frame=requestAnimationFrame(updateCurrent);
        scheduleRotation();
    },{passive:true});
    controls?.querySelectorAll("[data-banner-step]").forEach(button=>button.addEventListener("click",()=>{
        step(Number(button.dataset.bannerStep));
        scheduleRotation();
    }));
    pause?.addEventListener("click",()=>{
        paused=!paused;
        pause.setAttribute("aria-pressed",String(paused));
        scheduleRotation();
    });
    bannerCarousel.addEventListener("pointerenter",event=>{
        if(event.pointerType!=="mouse")return;
        hovered=true;
        scheduleRotation();
    });
    bannerCarousel.addEventListener("pointerleave",event=>{
        if(event.pointerType!=="mouse")return;
        hovered=false;
        scheduleRotation();
    });
    bannerCarousel.addEventListener("focusin",scheduleRotation);
    bannerCarousel.addEventListener("focusout",()=>requestAnimationFrame(()=>{
        updateCurrent();
        scheduleRotation();
    }));
    document.addEventListener("visibilitychange",scheduleRotation);
    function updateMotion(){
        if(pause)pause.hidden=reducedMotion.matches;
        scheduleRotation();
    }
    reducedMotion.addEventListener("change",updateMotion);
    if(controls)controls.hidden=false;
    bannerCarousel.classList.add("is-enhanced");
    updateCurrent();
    updateMotion();
}

const navToggle=document.querySelector(".nav-toggle");
document.querySelectorAll(".role-picker").forEach(picker=>{
    const count=picker.querySelector("[data-role-count]");
    const updateCount=()=>{
        const selected=picker.querySelectorAll("input:checked").length;
        count.textContent=selected?" ("+selected+")":"";
    };
    picker.addEventListener("change",updateCount);
    picker.addEventListener("invalid",()=>{picker.open=true;},true);
    window.addEventListener("pageshow",updateCount);
    updateCount();
});
document.querySelectorAll("[data-role-desk]").forEach(option=>{
    const checkbox=option.querySelector("input[type=checkbox]");
    const pin=option.querySelector("input[type=password]");
    const updatePin=()=>{
        pin.disabled=!checkbox.checked;
        pin.closest("label").hidden=pin.disabled;
    };
    checkbox.addEventListener("change",updatePin);
    window.addEventListener("pageshow",updatePin);
    updatePin();
});
const eventEditorTabs=document.querySelector("[data-event-editor-tabs]");
if(eventEditorTabs){
    const tabs=[...document.querySelectorAll("[data-admin-event-tabs] [data-event-tab]")];
    const panels=[...eventEditorTabs.querySelectorAll("[data-event-panel]")];
    const form=eventEditorTabs.querySelector(".event-editor");
    function show(tab){
        panels.forEach(panel=>{panel.hidden=panel.dataset.eventPanel!==tab;});
        tabs.forEach(link=>{
            if(link.dataset.eventTab===tab)link.setAttribute("aria-current","page");
            else link.removeAttribute("aria-current");
        });
        if(form)form.elements.editor_tab.value=tab;
    }
    show(eventEditorTabs.dataset.eventEditorTabs);
    tabs.forEach(link=>link.addEventListener("click",event=>{
        if(event.button!==0||event.metaKey||event.ctrlKey||event.shiftKey||event.altKey)return;
        event.preventDefault();
        if(link.getAttribute("aria-current")==="page")return;
        history.pushState(null,"",link.href);
        show(link.dataset.eventTab);
    }));
    window.addEventListener("popstate",()=>{
        const tab=new URLSearchParams(location.search).get("scheda");
        show(tabs.some(link=>link.dataset.eventTab===tab)?tab:"panoramica");
    });
    let revealing=false;
    form?.addEventListener("invalid",event=>{
        if(revealing)return;
        const panel=event.target.closest("[data-event-panel]");
        if(!panel)return;
        revealing=true;
        setTimeout(()=>{revealing=false;},0);
        if(panel.hidden){
            const link=tabs.find(link=>link.dataset.eventTab===panel.dataset.eventPanel);
            if(link)history.replaceState(null,"",link.href);
            show(panel.dataset.eventPanel);
        }
    },true);
}
const eventErrorLink=document.querySelector("[data-event-error-link]");
eventErrorLink?.addEventListener("click",event=>{
    const field=document.getElementById(eventErrorLink.hash.slice(1));
    if(!field)return;
    event.preventDefault();
    const panel=field.closest("[data-event-panel]");
    if(panel?.hidden)document.querySelector(`[data-admin-event-tabs] [data-event-tab="${panel.dataset.eventPanel}"]`)?.click();
    const editor=field.closest("[data-event-editor], [data-campaign-editor]");
    (editor?.querySelector("[contenteditable]:not([hidden])")??field).focus();
});
const portalNav=document.querySelector("#portal-navigation");
if(navToggle&&portalNav){
    const compact=window.matchMedia("(max-width:950px)");
    function setNavigation(open){
        navToggle.setAttribute("aria-expanded",String(open));
        portalNav.hidden=compact.matches&&!open;
    }
    function syncNavigation(){
        const focused=document.activeElement;
        navToggle.hidden=!compact.matches;
        setNavigation(false);
        if(compact.matches&&portalNav.contains(focused))navToggle.focus();
        else if(!compact.matches&&focused===navToggle)portalNav.querySelector("a")?.focus();
    }
    navToggle.addEventListener("click",()=>setNavigation(portalNav.hidden));
    navToggle.closest("header").addEventListener("keydown",event=>{
        if(event.key!=="Escape"||event.defaultPrevented||!compact.matches||portalNav.hidden)return;
        setNavigation(false);
        navToggle.focus();
    });
    compact.addEventListener("change",syncNavigation);
    syncNavigation();
}

const siteSearch=document.querySelector("#site-search");
if(siteSearch){
    const form=siteSearch.form;
    const preview=form.querySelector(".search-preview");
    const list=form.querySelector("#site-search-results");
    const status=form.querySelector("#site-search-status");
    let timer,controller,active=-1;

    siteSearch.setAttribute("role","combobox");
    siteSearch.setAttribute("aria-autocomplete","list");
    siteSearch.setAttribute("aria-controls",list.id);
    siteSearch.setAttribute("aria-expanded","false");

    function select(index){
        if(active>=0)list.children[active]?.setAttribute("aria-selected","false");
        active=index;
        if(active<0){
            siteSearch.removeAttribute("aria-activedescendant");
            return;
        }
        const item=list.children[active];
        item.setAttribute("aria-selected","true");
        siteSearch.setAttribute("aria-activedescendant",item.id);
        item.scrollIntoView({block:"nearest"});
    }
    function close(){
        clearTimeout(timer);
        controller?.abort();
        preview.hidden=true;
        siteSearch.setAttribute("aria-expanded","false");
        select(-1);
        list.replaceChildren();
        status.textContent="";
    }
    async function suggest(term){
        const current=new AbortController();
        controller=current;
        const endpoint=new URL(form.action);
        endpoint.searchParams.set("q",term);
        endpoint.searchParams.set("format","suggestions");
        try{
            const response=await fetch(endpoint,{signal:current.signal,cache:"no-store"});
            if(!response.ok)throw Error();
            const events=await response.json();
            if(current.signal.aborted||document.activeElement!==siteSearch)return;
            for(const [index,event] of events.entries()){
                const item=document.createElement("li");
                item.id="event-suggestion-"+index;
                item.setAttribute("role","option");
                item.setAttribute("aria-selected","false");
                const link=document.createElement("a");
                link.href=event.url;
                link.tabIndex=-1;
                const name=document.createElement("strong");
                name.textContent=event.title;
                const details=document.createElement("small");
                details.textContent=[event.date,event.venue].filter(Boolean).join(" · ");
                link.append(name,details);
                item.append(link);
                list.append(item);
            }
            status.textContent=events.length===0?"Nessun evento trovato":events.length===1?"1 evento trovato":events.length+" eventi trovati";
            status.classList.toggle("sr-only",events.length>0);
            preview.hidden=false;
            siteSearch.setAttribute("aria-expanded","true");
        }catch{
            if(!current.signal.aborted)close();
        }
    }
    function schedule(){
        close();
        const value=siteSearch.value.trim();
        if(value.length>=2)timer=setTimeout(()=>suggest(value),160);
    }
    siteSearch.addEventListener("input",schedule);
    siteSearch.addEventListener("focus",schedule);
    siteSearch.addEventListener("keydown",event=>{
        if(event.key==="Escape"&&!preview.hidden){
            event.preventDefault();
            close();
        }
        const count=list.children.length;
        if(!count||preview.hidden)return;
        if(event.key==="ArrowDown"||event.key==="ArrowUp"){
            event.preventDefault();
            const step=event.key==="ArrowDown"?1:-1;
            select(active<0?(step===1?0:count-1):(active+step+count)%count);
        }else if(event.key==="Enter"&&active>=0){
            event.preventDefault();
            location.assign(list.children[active].firstElementChild.href);
        }
    });
    form.addEventListener("focusout",event=>{
        if(!form.contains(event.relatedTarget))close();
    });
}

const search=document.querySelector("#desk-search");
const mobileScan=document.querySelector("[data-mobile-scan]")?.dataset.mobileScan;
const operatorMobile=(search||mobileScan)&&matchMedia("(max-width: 760px), (hover: none) and (pointer: coarse)").matches;
if(mobileScan&&!location.hash&&operatorMobile){
    location.replace(mobileScan);
}
if(search){
    if(!operatorMobile&&matchMedia("(pointer: fine)").matches&&!location.search&&!location.hash){
        document.querySelector(".desk-reader #badge-code")?.focus({preventScroll:true});
    }
    let timer,controller;
    const status=document.querySelector("#search-status");
    const url=()=>new URL(search.action+"?"+new URLSearchParams(new FormData(search)),location.href);
    const refresh=async (requested,paginationLink)=>{
        controller?.abort();
        if(!requested.searchParams.get("q")?.trim()&&!requested.searchParams.get("categoria")&&!requested.searchParams.get("stato")){
            const results=document.querySelector("#desk-results");
            results.querySelector("[data-desk-result-count]")?.remove();
            results.replaceChildren(results.querySelector(".section-head"));
            requested.searchParams.delete("q");
            history.replaceState(null,"",requested);
            status.textContent="Ricerca azzerata.";
            return;
        }
        const current=new AbortController();controller=current;
        const endpoint=new URL(requested);endpoint.searchParams.set("partial","1");
        try{
            const response=await fetch(endpoint,{signal:current.signal,cache:"no-store"});
            if(!response.ok||response.redirected)throw Error();
            const fragment=new DOMParser().parseFromString(await response.text(),"text/html").querySelector("#desk-results");
            if(current.signal.aborted)return;
            if(!fragment)throw Error();
            const moveFocus=paginationLink&&
                (document.activeElement===paginationLink||document.activeElement===document.body);
            document.querySelector("#desk-results").replaceWith(fragment);
            history.replaceState(null,"",requested);
            status.textContent=fragment.querySelector("[data-desk-result-count]")?.textContent ?? "";
            if(moveFocus)fragment.querySelector("#desk-results-heading")?.focus();
        }catch{if(!current.signal.aborted)status.textContent="Aggiornamento non riuscito. Premi Cerca per riprovare.";}
    };
    search.elements.q.addEventListener("input",()=>{
        clearTimeout(timer);controller?.abort();
        if(search.elements.q.value.trim())timer=setTimeout(()=>refresh(url()),200);
        else refresh(url());
    });
    search.querySelectorAll("select").forEach(select=>{
        select.addEventListener("change",()=>{clearTimeout(timer);refresh(url());});
    });
    document.addEventListener("click",event=>{
        const link=event.target.closest("#desk-results .pagination a");
        if(!link||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
        event.preventDefault();clearTimeout(timer);refresh(new URL(link.href),link);
    });
}

const rosterSearch=document.getElementById("roster-search");
if(rosterSearch){
    const input=rosterSearch.elements.q;
    const results=document.getElementById("roster-results");
    const status=document.getElementById("roster-search-status");
    let timer,controller;
    input.addEventListener("input",()=>{
        clearTimeout(timer);
        controller?.abort();
        const request=new AbortController();
        controller=request;
        const endpoint=new URL(rosterSearch.action);
        const params=new URLSearchParams(new FormData(rosterSearch));
        if(!input.value.trim())params.delete("q");
        endpoint.search=params;
        timer=setTimeout(async()=>{
            try{
                const response=await fetch(endpoint,{signal:request.signal,cache:"no-store"});
                if(!response.ok||response.redirected)throw Error();
                const fragment=new DOMParser().parseFromString(await response.text(),"text/html").getElementById(results.id);
                if(request.signal.aborted)return;
                if(!fragment)throw Error();
                history.replaceState(history.state,"",endpoint);
                results.replaceChildren(...fragment.childNodes);
                status.className="sr-only";
                status.textContent=results.querySelector("h2").textContent;
            }catch{
                if(request.signal.aborted)return;
                status.className="muted";
                status.textContent="Ricerca non riuscita. Premi Cerca per riprovare.";
            }
        },200);
    });
}

for(const form of document.querySelectorAll("[data-inline-search]")){
    const input=form.elements.q;
    const retry=form.querySelector("button");
    const status=document.getElementById(`${form.id}-status`);
    const resultId=input.getAttribute("aria-controls");
    const results=document.getElementById(resultId);
    let timer,controller;
    const announce=(message,visible=false)=>{
        status.className=visible?"muted":"sr-only";
        status.textContent=message;
    };
    const updateConfirmation=()=>{
        const confirm=results.querySelector("form button");
        if(confirm)confirm.disabled=!results.querySelector("input[name=member]:checked");
    };
    updateConfirmation();
    results.addEventListener("change",updateConfirmation);
    const refresh=async term=>{
        const current=new AbortController();
        controller=current;
        const endpoint=new URL(form.action);
        endpoint.searchParams.set("q",term);
        endpoint.searchParams.set("partial","1");
        try{
            const response=await fetch(endpoint,{signal:current.signal,cache:"no-store"});
            if(!response.ok||response.redirected)throw Error();
            const fragment=new DOMParser().parseFromString(await response.text(),"text/html").getElementById(resultId);
            if(current.signal.aborted)return;
            if(!fragment)throw Error();
            results.replaceChildren(...fragment.childNodes);
            updateConfirmation();
            announce(results.querySelector("[data-search-message]")?.textContent ?? "Risultati disponibili.");
        }catch{
            if(current.signal.aborted)return;
            announce("Ricerca non riuscita. Premi Cerca per riprovare.",true);
            retry.hidden=false;
        }
    };
    const scheduleSearch=delay=>{
        clearTimeout(timer);
        controller?.abort();
        results.replaceChildren();
        retry.hidden=true;
        const term=input.value.trim();
        if(!term){announce("Ricerca azzerata.");return;}
        announce("Ricerca in corso…",true);
        timer=setTimeout(()=>refresh(term),delay);
    };
    retry.hidden=true;
    input.addEventListener("input",()=>scheduleSearch(200));
    form.addEventListener("submit",event=>{
        event.preventDefault();
        scheduleSearch(0);
    });
}

const installer = document.querySelector("[data-install-app]");
if (installer) {
    const invitation = document.querySelector("[data-install-invitation]");
    const standalone = window.matchMedia("(display-mode: standalone)").matches || navigator.standalone;
    const mobile = navigator.userAgentData?.mobile || /Android|iPhone|iPad|iPod/i.test(navigator.userAgent) ||
        window.matchMedia("(hover: none) and (pointer: coarse)").matches;
    const storageKey = "eventizer.install-invite:" + document.querySelector('link[rel="manifest"]').getAttribute("href");
    let installPrompt, prompting = false;
    let dismissed = false;
    try {
        dismissed = localStorage.getItem(storageKey) === "dismissed";
    } catch {}
    function dismissInvitation() {
        if (invitation) invitation.hidden = true;
        try {
            localStorage.setItem(storageKey, "dismissed");
        } catch {}
    }
    function showInstructions() {
        const instructions = invitation.querySelector("#install-instructions");
        instructions.hidden = false;
        invitation.querySelector("[data-install-start]").setAttribute("aria-expanded", "true");
    }
    async function promptToInstall(fallback) {
        const prompt = installPrompt;
        installPrompt = null;
        prompting = true;
        try {
            await prompt.prompt();
            const choice = await prompt.userChoice;
            if (choice.outcome === "accepted") dismissInvitation();
        } catch {
            fallback();
        } finally {
            prompting = false;
        }
    }
    if (mobile && !standalone) {
        installer.hidden = false;
        if (invitation && !dismissed) invitation.hidden = false;
        window.addEventListener("beforeinstallprompt", event => {
            event.preventDefault();
            installPrompt = event;
        });
        installer.querySelector("summary").addEventListener("click", event => {
            if (prompting) {
                event.preventDefault();
            } else if (installPrompt) {
                event.preventDefault();
                promptToInstall(() => { installer.open = true; });
            }
        });
        invitation?.querySelector("[data-install-start]").addEventListener("click", () => {
            if (prompting) return;
            if (installPrompt) promptToInstall(showInstructions);
            else showInstructions();
        });
        invitation?.querySelector("[data-install-dismiss]").addEventListener("click", dismissInvitation);
        window.addEventListener("appinstalled", () => {
            dismissInvitation();
            installer.hidden = true;
        });
    }
}

const appIconForm = document.querySelector("[data-app-icon-form]");
if (appIconForm) {
    const input = appIconForm.elements.app_icon;
    const status = appIconForm.querySelector("[data-app-icon-status]");
    let variants, preparing = false;
    appIconForm.addEventListener("formdata", event => {
        for (const [size, blob] of variants || []) {
            event.formData.set("app_icon_" + size, blob, "eventizer-" + size + ".png");
        }
    });
    input.addEventListener("change", () => {
        variants = null;
        status.hidden = true;
    });
    appIconForm.addEventListener("submit", async event => {
        if (variants) return;
        event.preventDefault();
        if (preparing) return;
        const file = input.files[0];
        if (!file) return;
        const button = event.submitter;
        preparing = true;
        if (button) button.disabled = true;
        status.hidden = false;
        status.textContent = "Preparazione dell’icona in corso…";
        try {
            if (file.size > 2000000) throw new Error();
            const source = await new Promise((resolve, reject) => {
                const reader = new FileReader();
                reader.onload = () => resolve(reader.result);
                reader.onerror = reject;
                reader.readAsDataURL(file);
            });
            const image = new Image();
            image.src = source;
            await image.decode();
            if (image.naturalWidth !== 512 || image.naturalHeight !== 512) throw new Error();
            const resized = await Promise.all([192, 180].map(async size => {
                const canvas = document.createElement("canvas");
                canvas.width = canvas.height = size;
                canvas.getContext("2d").drawImage(image, 0, 0, size, size);
                const blob = await new Promise(resolve => canvas.toBlob(resolve, "image/png"));
                if (!blob) throw new Error();
                return [size, blob];
            }));
            if (input.files[0] !== file) return;
            variants = resized;
        } catch {
            if (input.files[0] === file) status.textContent = "Scegli un PNG quadrato da 512 × 512 pixel, fino a 2 MB.";
        } finally {
            preparing = false;
            if (button) button.disabled = false;
        }
        if (variants) appIconForm.requestSubmit(button ?? undefined);
    });
}

const shareEvent = document.querySelector("[data-share-event]");
if (shareEvent) {
    const status = shareEvent.querySelector("[data-share-status]");
    const copy = shareEvent.querySelector("[data-copy-event]");
    const link = shareEvent.querySelector("[data-share-link]");
    const input = link.querySelector("input");
    const inform = message => {
        status.textContent = message;
        status.hidden = false;
    };
    copy.hidden = false;
    link.hidden = true;
    copy.addEventListener("click", async () => {
        if (navigator.clipboard?.writeText) {
            try {
                await navigator.clipboard.writeText(input.value);
                inform("Link copiato.");
                return;
            } catch { /* Fall back to selecting the link. */ }
        }
        link.hidden = false;
        input.focus();
        input.select();
        inform("Seleziona e copia il link dell’evento.");
    });
}

const deskMetrics = document.querySelector("[data-desk-live]");
if (deskMetrics) {
    const metrics = [...deskMetrics.querySelectorAll("[data-metric]")];
    const errorMessage = document.querySelector("[data-desk-live-error]");
    let loading = false;
    async function refreshDesk() {
        if (document.hidden || loading) return;
        loading = true;
        try {
            const response = await fetch(deskMetrics.dataset.deskLive, {
                headers: {Accept:"application/json"},
                signal: AbortSignal.timeout(10000)
            });
            if (!response.ok) throw new Error();
            const snapshot = await response.json();
            if (metrics.some(node => !Number.isInteger(snapshot[node.dataset.metric]))) throw new Error();
            metrics.forEach(node => { node.textContent = snapshot[node.dataset.metric]; });
            errorMessage.hidden = true;
        } catch {
            errorMessage.hidden = false;
        } finally {
            loading = false;
        }
    }
    setInterval(refreshDesk, 15000);
    document.addEventListener("visibilitychange", refreshDesk);
}

const backupStatus = document.querySelector("[data-backup-status]");
if (backupStatus) {
    const refreshBackup = async () => {
        if (!document.hidden) {
            try {
                const response = await fetch(backupStatus.dataset.backupStatus, {
                    headers: {Accept: "application/json"},
                    signal: AbortSignal.timeout(10000)
                });
                if (!response.ok) throw new Error();
                const job = await response.json();
                if (job.status !== backupStatus.dataset.state) {
                    window.location.reload();
                    return;
                }
            } catch {
                // The manual refresh link remains available when polling fails.
            }
        }
        setTimeout(refreshBackup, 5000);
    };
    setTimeout(refreshBackup, 5000);
}
