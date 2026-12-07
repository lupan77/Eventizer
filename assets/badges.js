document.querySelectorAll("[data-qr]").forEach(node => {
    const code = qrcode(0, "M");
    code.addData(node.dataset.qr);
    code.make();
    node.innerHTML = code.createSvgTag(3, 12);
});
const printButton = document.querySelector("#print-page");
printButton?.addEventListener("click", () => window.print());
if (printButton?.hasAttribute("data-open-print")) window.addEventListener("load", () => window.print(), {once:true});
