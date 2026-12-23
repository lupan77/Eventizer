const assert = require("node:assert/strict");
const {execFileSync} = require("node:child_process");
const {createHash} = require("node:crypto");
const {unlink} = require("node:fs/promises");
const {join} = require("node:path");
const {chromium, devices} = require("playwright");

const [origin, sessionDir, php, firstBadge, secondBadge, freshBadge] = process.argv.slice(2);
const scanPath = "/desk/event/scansione-rapida";

async function login(page, name, returnToScanner = true) {
    await page.goto(`${origin}/desk/event/accedi${returnToScanner ? "?torna=desk-fast" : ""}`);
    const email = `${name}@example.test`;
    await page.locator('[name="email"]').fill(email);
    await page.getByRole("button", {name: "Continua", exact: true}).click();
    await page.waitForURL(`${origin}/accedi/codice`);
    const code = execFileSync(php, [join(__dirname, "operator-session-integration.php"), "--mailbox-email", email], {encoding: "utf8"});
    await page.locator('[name="code"]').fill(code);
    await page.getByRole("button", {name: "Verifica codice", exact: true}).click();
    await page.waitForURL(`${origin}${returnToScanner ? scanPath : "/desk/event"}`);
}

async function submitBadge(page, badge) {
    await page.evaluate(code => {
        const input = document.querySelector("#badge-code");
        input.value = code;
        input.form.requestSubmit();
    }, badge);
}

async function queueScan(page, badge) {
    await page.locator("#camera-start:enabled").waitFor();
    await page.context().setOffline(true);
    await submitBadge(page, badge);
    await page.waitForFunction(() => document.querySelector("#desk-pending").textContent.includes(": 1."));
}

async function checkPageTitleSizes(browser) {
    for (const width of [320, 768, 1440]) {
        const context = await browser.newContext({viewport: {width, height: 900}});
        try {
            const page = await context.newPage();
            await page.goto(`${origin}/eventi`);
            const reference = await page.locator("#eventi h1").evaluate(element => getComputedStyle(element).fontSize);
            for (const [path, selector] of [
                ["/", ".banner-copy h1"],
                ["/privacy", "main h1"],
                ["/accedi", "main h1"],
                ["/eventi/event", ".event-intro h1"],
            ]) {
                await page.goto(`${origin}${path}`);
                assert.equal(await page.locator(selector).first().evaluate(element => getComputedStyle(element).fontSize),
                    reference, `${path} title must match the catalog at ${width}px`);
            }
            const sizes = await page.evaluate(() => {
                const fixture = document.createElement("div");
                fixture.innerHTML = '<div class="participant-area-header"><h1>Profilo</h1></div>' +
                    '<div class="booking-detail"><h1>Iscrizione</h1></div>' +
                    '<h1 class="stand-logo-card">Stand</h1>' +
                    '<div class="banner-track"><div class="banner-copy"><h2>Banner</h2></div></div>' +
                    '<div class="hero"><h1>Home</h1></div><h1>Fotocamera</h1>';
                document.body.classList.add("desk-camera-page");
                document.querySelector("main").append(fixture);
                const result = Array.from(fixture.querySelectorAll("h1,h2"),
                    element => getComputedStyle(element).fontSize);
                fixture.remove();
                document.body.classList.remove("desk-camera-page");
                return result;
            });
            assert(sizes.every(size => size === reference), `Special page titles must match at ${width}px: ${sizes}`);
        } finally {
            await context.close();
        }
    }
}

async function main() {
    const browser = await chromium.launch({executablePath: process.env.CHROME_BIN || undefined});
    try {
        await checkPageTitleSizes(browser);
        const context = await browser.newContext(devices["Pixel 7"]);
        const page = await context.newPage();
        const freshHash = createHash("sha256").update(freshBadge).digest("hex");
        await page.route("**/sincronizza", async route => {
            const response = await route.fetch();
            const data = await response.json();
            assert(data.roster.some(([hash]) => hash === freshHash));
            data.roster = data.roster.filter(([hash]) => hash !== freshHash);
            await route.fulfill({response, json: data});
        }, {times: 1});
        await login(page, "desk");
        await page.locator("#camera-start:enabled").waitFor();
        await submitBadge(page, freshBadge);
        await page.waitForFunction(() => document.querySelector("#camera-status").textContent === "Presenza registrata.");
        const csrf = page.locator("#desk-offline [name=csrf]").first();
        const oldCsrf = await csrf.inputValue();
        await queueScan(page, firstBadge);
        const session = (await context.cookies()).find(cookie => cookie.name === "amv_portale");
        await unlink(join(sessionDir, `sess_${session.value}`));
        const synced = page.waitForResponse(response => response.url().endsWith("/sincronizza") && response.ok());
        await context.setOffline(false);
        await page.evaluate(() => document.dispatchEvent(new Event("visibilitychange")));
        assert.equal((await (await synced).json()).outcomes[0].outcome, "recorded");
        assert.notEqual(await csrf.inputValue(), oldCsrf);
        await page.waitForFunction(() => document.querySelector("#desk-pending").textContent.includes(": 0."));
        const restoredSession = (await context.cookies()).find(cookie => cookie.name === "amv_portale");
        assert.notEqual(restoredSession.value, session.value);

        await queueScan(page, secondBadge);
        const otherTab = await context.newPage();
        // Suspend the old tab's network while the other account signs in.
        await page.route("**/desk/event/sessione", route => route.abort());
        await context.setOffline(false);
        await login(otherTab, "other", false);
        await page.unroute("**/desk/event/sessione");
        const submissions = [];
        page.on("request", request => {
            if (request.url().endsWith("/sincronizza")) submissions.push(request);
        });
        await page.evaluate(() => document.dispatchEvent(new Event("visibilitychange")));
        await page.locator("#operator-session").waitFor();
        assert.match(await page.locator("#desk-pending").textContent(), /: 1\./);
        assert.equal(submissions.length, 0);

        const returned = otherTab.waitForResponse(response => response.url().endsWith("/sincronizza") && response.ok());
        await login(otherTab, "desk");
        assert.equal((await (await returned).json()).outcomes[0].outcome, "recorded");
        await otherTab.waitForFunction(() => document.querySelector("#desk-pending").textContent.includes(": 0."));
        console.log("Mobile Chromium resume, CSRF refresh and same-operator replay passed.");
    } finally {
        await browser.close();
    }
}

main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
