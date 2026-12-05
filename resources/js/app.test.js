import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { JSDOM } from "jsdom";
import { createServer } from "vite";

// Browsers offer some features the drive needs (crypto.randomUUID, Web Locks)
// only on HTTPS and on localhost. On any other address, such as
// http://192.168.1.20:8080, the drive pages failed to load and stayed blank.
// The app now says so instead of starting.
//
// The real entry file runs here in jsdom, with the real Inertia app.

const jsRoot = path.dirname(fileURLToPath(import.meta.url));

const REJECTED_PAGE = {
    component: "Rejected",
    props: { message: "Signed out", errors: {} },
    url: "/rejected",
    version: "1",
};

const BROWSER_GLOBALS = [
    "document",
    "localStorage",
    "sessionStorage",
    "history",
    "location",
    "navigator",
    "Node",
    "Element",
    "HTMLElement",
    "Event",
    "CustomEvent",
    "MutationObserver",
];

let vite;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const shownText = () => document.body.textContent;

async function waitForText(text) {
    for (let waited = 0; waited < 3000 && !shownText().includes(text); ) {
        await sleep(10);
        waited += 10;
    }
}

// Inertia announces the first page once it has finished starting.
const appStarted = () =>
    new Promise((resolve) =>
        document.addEventListener("inertia:navigate", resolve, { once: true }),
    );

// Opens the app the way the browser does: the server's page data sits on #app
// and the entry file runs.
async function openApp({ secureAddress }) {
    document.body.innerHTML = "<div id='app'></div>";
    document.getElementById("app").dataset.page = JSON.stringify(REJECTED_PAGE);
    Object.defineProperty(window, "isSecureContext", {
        value: secureAddress,
        configurable: true,
    });

    vite.moduleGraph.invalidateAll();
    await vite.ssrLoadModule("@/app.jsx");
}

before(async () => {
    const dom = new JSDOM("<!doctype html><body></body>", {
        url: "http://192.168.1.20:8080/rejected",
    });
    globalThis.window = dom.window;
    // What Inertia and React reach for as globals in a browser.
    for (const name of BROWSER_GLOBALS) {
        Object.defineProperty(globalThis, name, {
            value: dom.window[name],
            configurable: true,
            writable: true,
        });
    }
    globalThis.requestAnimationFrame = (run) => setTimeout(run, 0);
    window.scrollTo = () => {};

    const noStyles = "\0no-styles";
    vite = await createServer({
        configFile: false,
        logLevel: "silent",
        appType: "custom",
        server: { middlewareMode: true, hmr: false, ws: false, watch: null },
        optimizeDeps: { noDiscovery: true, include: [] },
        resolve: { alias: { "@": jsRoot } },
        plugins: [
            {
                name: "no-styles",
                enforce: "pre",
                resolveId: (id) => (id.endsWith(".css") ? noStyles : null),
                load: (id) => (id === noStyles ? "" : null),
            },
        ],
    });
});

after(async () => {
    await vite.close();
    window.close();
});

test("an address that is not secure says why the app cannot run", async () => {
    await openApp({ secureAddress: false });
    await waitForText("This address is not secure");

    assert.ok(shownText().includes("This address is not secure"), shownText());
    assert.ok(shownText().includes("HTTPS"), shownText());
    assert.ok(shownText().includes("localhost"), shownText());
    assert.ok(!shownText().includes("Signed out"), "the app did not start");
});

test("a secure address starts the app", { timeout: 10000 }, async () => {
    const started = appStarted();
    await openApp({ secureAddress: true });
    await started;

    assert.ok(shownText().includes("Signed out"), shownText());
    assert.ok(!shownText().includes("This address is not secure"));
});
