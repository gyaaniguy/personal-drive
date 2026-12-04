import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { JSDOM } from "jsdom";
import { createServer } from "vite";

// Delete and rename answer "go back to the page you came from", and the
// browser reloads that address. So the results page needs an address that
// brings the same results again: one that carries the search text.
//
// The real search hook and Inertia router run here in jsdom. Only the network
// is faked: like Laravel, it answers with the page for the requested address.

const jsRoot = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    "../../..",
);

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

let vite;
let React;
let act;
let root;
let inertia;
let useSearchUtil;
const requests = [];

const page = (url) => ({
    component: "Drive/DriveHome",
    url,
    version: "v1",
    props: { files: [], errors: {} },
});

before(async () => {
    const dom = new JSDOM("<!doctype html><div id='app'></div>", {
        url: "http://localhost/drive/docs",
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.CustomEvent = dom.window.CustomEvent;
    globalThis.FileList = dom.window.FileList;
    globalThis.requestAnimationFrame = (run) => setTimeout(run, 0);
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    window.scrollTo = () => {};

    vite = await createServer({
        configFile: false,
        logLevel: "silent",
        appType: "custom",
        server: { middlewareMode: true, hmr: false, ws: false, watch: null },
        optimizeDeps: { noDiscovery: true, include: [] },
        resolve: { alias: { "@": jsRoot } },
    });

    // react-dom looks for the DOM when it loads, so it comes after jsdom.
    React = (await import("react")).default;
    const { createRoot } = (await import("react-dom/client")).default;
    ({ act } = React);
    const axios = (await import("axios")).default;
    axios.defaults.adapter = async (config) => {
        const url = new URL(config.url, "http://localhost");
        requests.push({ method: config.method, url });
        return {
            data: page(url.pathname + url.search),
            status: 200,
            statusText: "OK",
            headers: { "x-inertia": "true" },
            config,
            request: {},
        };
    };
    inertia = await import("@inertiajs/react");
    useSearchUtil = (
        await vite.ssrLoadModule("@/Pages/Drive/Hooks/useSearchUtil.jsx")
    ).default;

    await act(async () => {
        await inertia.createInertiaApp({
            page: page("/drive/docs"),
            resolve: () => () => null,
            progress: false,
            setup({ el, App, props }) {
                root = createRoot(el);
                root.render(React.createElement(App, props));
            },
        });
    });
});

after(async () => {
    await act(async () => root.unmount());
    await vite.close();
    window.close();
});

test("the search results page gets an address that brings the same results again", async () => {
    await act(async () =>
        useSearchUtil().handleSearch({ preventDefault() {} }, "report 2024"),
    );
    for (let waited = 0; waited < 2000 && requests.length === 0; waited += 5) {
        await act(async () => sleep(5));
    }
    await act(async () => sleep(20));

    assert.equal(requests.length, 1, "one search request");
    // A reload, or a redirect back, is a GET of the address shown.
    assert.equal(requests[0].method, "get");
    assert.equal(window.location.pathname, "/search-files");
    assert.equal(
        new URLSearchParams(window.location.search).get("query"),
        "report 2024",
        "the address must carry the search text",
    );
});
