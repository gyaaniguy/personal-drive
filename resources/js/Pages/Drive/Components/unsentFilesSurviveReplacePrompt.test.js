import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { JSDOM } from "jsdom";
import { createServer } from "vite";

// A selection goes out as several requests. When the server refuses one of
// them and another holds duplicates, the page first says which files were not
// sent and then asks about the duplicates. The answer to that question comes
// back from the server as a new message. The page tells the server how many
// files were not sent, so that the new message still says it.
//
// The real upload menu, replace dialog, alert box and Inertia router run here
// in jsdom. Only the network is faked: "drive" answers the way the Laravel app
// does.

const jsRoot = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    "../../..",
);

const FOLDER = "/drive/photos";
const COMPONENT = "Drive/DriveHome";
const NO_FLASH = { message: null, status: null, more_info: null };
const PAYLOAD_TOO_LARGE = 413;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

let vite;
let React;
let act;
let createRoot;
let inertia;
let axios;
let UploadMenu;
let AlertBox;
let root;

// ---------------------------------------------------------------- fake server

const drive = {
    requests: [],
    files: [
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
            // One file per request: the two files below are two requests.
            uploadLimits: { maxFiles: 1, maxRequestBytes: 0, maxFileBytes: 0 },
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
        // doc.txt exists already: staged, and the user is asked. The request
        // with huge.bin is over the server's size limit.
        "post /upload": (config) => {
            const [file] = config.data.getAll("files[]");
            if (file.name === "huge.bin") return PAYLOAD_TOO_LARGE;

            drive.flash = {
                message: "Duplicates Detected",
                status: true,
                more_info: { replaceAbort: true },
            };
        },
        "post /abort-replace": (config) => {
            const { notSentCount } = JSON.parse(config.data);
            drive.flash = {
                ...NO_FLASH,
                message:
                    "New files copied: 0. Files overwritten: 1" +
                    (notSentCount > 0 ? ` (Not sent: ${notSentCount})` : ""),
                status: notSentCount === 0,
            };
        },
        "post /gen-thumbs": () => {},
        "get /drive/photos": () => {},
    },

    adapter(config) {
        return new Promise((resolve, reject) => {
            const request = {
                key:
                    config.method +
                    " " +
                    new URL(config.url, "http://localhost").pathname,
                config,
            };
            drive.requests.push(request);
            setTimeout(() => {
                const failure = drive.routes[request.key](config);
                if (failure) {
                    reject(
                        new axios.AxiosError("failed", "ERR", config, null, {
                            status: failure,
                            data: "",
                            headers: {},
                            config,
                        }),
                    );
                    return;
                }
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
    axios = (await import("axios")).default;
    axios.defaults.adapter = drive.adapter;
    inertia = await import("@inertiajs/react");
    UploadMenu = (
        await vite.ssrLoadModule("@/Pages/Drive/Components/UploadMenu.jsx")
    ).default;
    AlertBox = (
        await vite.ssrLoadModule("@/Pages/Drive/Components/AlertBox.jsx")
    ).default;
});

after(async () => {
    await act(async () => root.unmount());
    await vite.close();
    window.close();
});

// The folder page as far as messages go: the upload menu reports through
// setStatusMessage, the alert box shows that message or the server's flash.
function DrivePage({ files, path }) {
    const [alert, setAlert] = React.useState({ message: "", status: true });

    return React.createElement(
        React.Fragment,
        null,
        React.createElement(AlertBox, {
            message: alert.message,
            alertStatus: alert.status,
        }),
        React.createElement(UploadMenu, {
            path,
            files,
            setStatusMessage: (message, status = true) =>
                setAlert({ message, status }),
        }),
    );
}

const NOT_SENT =
    "(Not sent: 1 file. File too large for server to handle. Please upload a smaller file.)";

// Runs a user action, then waits until the page shows what the test expects.
async function user(action, expected) {
    await act(async () => action());
    for (let waited = 0; waited < 2000 && !expected(); waited += 5) {
        await act(async () => sleep(5));
    }
    return expected();
}

// ---------------------------------------------------------------------- tests

test("files that were not sent stay in the message after the duplicate prompt", async () => {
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
                    new File(["new"], "doc.txt"),
                    new File(["huge"], "huge.bin"),
                ],
                configurable: true,
            });
            input.dispatchEvent(new window.Event("change", { bubbles: true }));
        },
        () => document.body.textContent.includes("Some Duplicates found"),
    );
    assert.ok(
        document.body.textContent.includes("Duplicates Detected " + NOT_SENT),
        document.body.textContent,
    );

    await user(
        () => {
            const replace = document.querySelector(
                "input[type=radio][value=overwrite]",
            );
            replace.click();
            replace.form.dispatchEvent(
                new window.Event("submit", { bubbles: true, cancelable: true }),
            );
        },
        () => document.body.textContent.includes("New files copied"),
    );
    // Let every message that is still on its way arrive: the last one stays.
    await act(async () => sleep(300));

    assert.ok(drive.find("post /abort-replace"), "the replace was sent");
    assert.equal(
        JSON.parse(drive.find("post /abort-replace").config.data).notSentCount,
        1,
    );
    assert.ok(
        document.body.textContent.includes(
            "New files copied: 0. Files overwritten: 1 (Not sent: 1)",
        ),
        document.body.textContent,
    );
});
