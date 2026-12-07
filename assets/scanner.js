const start = document.querySelector("#camera-start");
const badgeInput = document.querySelector("#badge-code");
if (badgeInput?.hasAttribute("data-submit-scan") && !badgeInput.hasAttribute("data-no-autofocus") && window.matchMedia("(pointer:fine)").matches) {
    badgeInput.focus({preventScroll:true});
}
start?.addEventListener("click", async () => {
    const video = document.querySelector("#camera-video");
    const status = document.querySelector("#camera-status");
    let stream;
    start.disabled = true;
    status.textContent = "";
    try {
        stream = await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:"environment"}},audio:false});
        video.srcObject = stream;
        video.hidden = false;
        await video.play();
        const canvas = document.createElement("canvas");
        const context = canvas.getContext("2d", {willReadFrequently:true});
        const until = Date.now()+25000;
        while (Date.now()<until) {
            if (video.videoWidth) {
                const scale = Math.min(1,640/video.videoWidth);
                canvas.width = Math.round(video.videoWidth*scale);
                canvas.height = Math.round(video.videoHeight*scale);
                context.drawImage(video,0,0,canvas.width,canvas.height);
                const code=jsQR(context.getImageData(0,0,canvas.width,canvas.height).data,canvas.width,canvas.height);
                if (/^[0-9a-f]{32}$/i.test(code?.data??"")) {
                    badgeInput.value=code.data;
                    if (badgeInput.hasAttribute("data-submit-scan")) {
                        badgeInput.form.requestSubmit();
                    } else {
                        status.textContent="Codice acquisito. Seleziona Verifica contatto.";
                    }
                    return;
                }
            }
            await new Promise(resolve=>setTimeout(resolve,150));
        }
        status.textContent="Nessun QR AMV rilevato.";
    } catch { status.textContent=badgeInput.type==="hidden"?"Fotocamera non disponibile.":"Fotocamera non disponibile. Inserisci il codice manualmente."; }
    finally {stream?.getTracks().forEach(track=>track.stop());video.hidden=true;start.disabled=false;}
});
