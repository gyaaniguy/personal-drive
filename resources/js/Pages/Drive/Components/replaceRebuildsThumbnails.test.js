import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { JSDOM } from "jsdom";
import { createServer } from "vite";

// "Replace with uploaded" only moves the files on the server; building the
// thumbnails there made a large batch of photos run past PHP's time limit.
// The server flags the replaced photos instead, so the folder page has to ask
// for their thumbnails once the replace is done.
//
// The real upload menu, replace dialog and Inertia router run here in jsdom.
// Only the network is faked: "drive" answers the way the Laravel app does.

const jsRoot = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    "../../..",
);

const FOLDER = "/drive/photos";
const COMPONENT = "Drive/DriveHome";
const NO_FLASH = { message: null, status: null, more_info: null };

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

let vite;
let React;
let act;
let createRoot;
let inertia;
let UploadMenu;
let root;

// ---------------------------------------------------------------- fake server

const drive = {
    requests: [],
    files: [
        {
            id: "01PIC",
            filename: "pic.jpg",
            file_type: "image",
            has_thumbnail: 1,
        },
        {
            id: "02DOC",
            filename: "doc.txt",
            file_type: "text",
            has_thumbnail: 0,
        },
    ],
    flash: NO_FLASH,

    page(url, headers) {
        const props = {
            files: this.files,
            path: url,
            flash: this.flash,
            errors: {},
        };
        this.flash = NO_FLASH;
        const isPartial =
            headers?.get("X-Inertia-Partial-Component") === COMPONENT;
        const only = isPartial
            ? headers.get("X-Inertia-Partial-Data").split(",")
            : Object.keys(props);
        return {
            component: COMPONENT,
            url,
            version: "v1",
            props: Object.fromEntries(
                Object.entries(props).filter(
                    ([key]) => key === "errors" || only.includes(key),
                ),
            ),
        };
    },

    routes: {
        // Both names exist already: staged, and the user is asked.
        "post /upload": () => {
            drive.flash = {
                message: "Duplicates Detected",
                status: true,
                more_info: { replaceAbort: true },
            };
        },
        // The files are replaced; the photo's old thumbnail is flagged stale.
        "post /abort-replace": () => {
            drive.files = drive.files.map((file) => ({
                ...file,
                has_thumbnail: 0,
            }));
            drive.flash = {
                ...NO_FLASH,
                message: "New files copied: 0. Files overwritten: 2",
                status: true,
            };
        },
        "post /gen-thumbs": () => {},
        "get /drive/photos": () => {},
    },

    adapter(config) {
        return new Promise((resolve) => {
            const request = {
                key:
                    config.method +
                    " " +
                    new URL(config.url, "http://localhost").pathname,
                config,
            };
            drive.requests.push(request);
            setTimeout(() => {
                drive.routes[request.key]();
                const isInertia = config.headers.get("X-Inertia");
                resolve({
                    data: isInertia
                        ? drive.page(FOLDER, config.headers)
                        : "<!doctype html>" +
                          JSON.stringify(drive.page(FOLDER)),
                    status: 200,
                    statusText: "OK",
                    headers: isInertia ? { "x-inertia": "true" } : {},
                    config,
                    request: {},
                });
            }, 0);
        });
    },

    find(key) {
        return drive.requests.find((request) => request.key === key);
    },
};

// ------------------------------------------------------------------- browser

before(async () => {
    const dom = new JSDOM("<!doctype html><div id='app'></div>", {
        url: "http://localhost" + FOLDER,
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.localStorage = dom.window.localStorage;
    globalThis.CustomEvent = dom.window.CustomEvent;
    globalThis.FileList = dom.window.FileList;
    globalThis.requestAnimationFrame = (run) => setTimeout(run, 0);
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    window.scrollTo = () => {};

    vite = await createServer({
        configFile: false,
        logLevel: "silent",
        appType: "custom",
        server: {
            middlewareMode: true,
            hmr: false,
            ws: false,
            watch: null,
        },
        optimizeDeps: { noDiscovery: true, include: [] },
        resolve: { alias: { "@": jsRoot } },
    });

    // react-dom looks for the DOM when it loads, so it comes after jsdom.
    React = (await import("react")).default;
    ({ createRoot } = (await import("react-dom/client")).default);
    ({ act } = React);
    (await import("axios")).default.defaults.adapter = drive.adapter;
    inertia = await import("@inertiajs/react");
    UploadMenu = (
        await vite.ssrLoadModule("@/Pages/Drive/Components/UploadMenu.jsx")
    ).default;
});

after(async () => {
    await act(async () => root.unmount());
    await vite.close();
    window.close();
});

function DrivePage({ files, path }) {
    return React.createElement(UploadMenu, {
        path,
        files,
        setStatusMessage: () => {},
    });
}

// Runs a user action, then waits until the page shows what the test expects.
async function user(action, expected) {
    await act(async () => action());
    for (let waited = 0; waited < 2000 && !expected(); waited += 5) {
        await act(async () => sleep(5));
    }
    return expected();
}

// ---------------------------------------------------------------------- tests

test("replacing photos makes the page ask for their new thumbnails", async () => {
    await act(async () => {
        await inertia.createInertiaApp({
            page: drive.page(FOLDER),
            resolve: () => DrivePage,
            progress: false,
            setup({ el, App, props }) {
                root = createRoot(el);
                root.render(React.createElement(App, props));
            },
        });
    });

    await user(
        () => {
            const input = document.querySelector("input[type=file][multiple]");
            Object.defineProperty(input, "files", {
                value: [
                    new File(["new"], "pic.jpg"),
                    new File(["new"], "doc.txt"),
                ],
                configurable: true,
            });
            input.dispatchEvent(new window.Event("change", { bubbles: true }));
        },
        () => document.body.textContent.includes("Some Duplicates found"),
    );
    assert.match(document.body.textContent, /Some Duplicates found/);
    // Give the upload's own thumbnail check time to run: nothing is stale yet.
    await act(async () => sleep(50));
    assert.equal(drive.find("post /gen-thumbs"), undefined);

    const thumbnails = await user(
        () => {
            const replace = document.querySelector(
                "input[type=radio][value=overwrite]",
            );
            replace.click();
            replace.form.dispatchEvent(
                new window.Event("submit", { bubbles: true, cancelable: true }),
            );
        },
        () => drive.find("post /gen-thumbs"),
    );

    assert.ok(drive.find("post /abort-replace"), "the replace was sent");
    assert.ok(thumbnails, "nobody asked for the replaced photo's thumbnail");
    assert.deepEqual(JSON.parse(thumbnails.config.data), {
        ids: ["01PIC"],
        path: FOLDER,
    });
    assert.doesNotMatch(document.body.textContent, /Some Duplicates found/);
});
