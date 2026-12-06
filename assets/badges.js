document.querySelectorAll("[data-qr]").forEach(node => {
    const code = qrcode(0, "M");
    code.addData(node.dataset.qr);
    code.make();
    node.innerHTML = code.createSvgTag(3, 12);
});
document.querySelector("#print-page")?.addEventListener("click", () => window.print());
