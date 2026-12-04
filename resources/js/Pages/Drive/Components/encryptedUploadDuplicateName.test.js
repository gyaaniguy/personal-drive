import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { JSDOM } from "jsdom";
import { createServer } from "vite";

// "Upload Encrypted" zips the picked files in the browser and uploads the zip.
// When a file with that zip name already exists, the server keeps the new zip
// aside and asks whether to replace the existing one. The user has to get that
// question, or the archive they just made is thrown away unseen.
//
// The real upload menu, encrypted upload modal, replace dialog and Inertia
// router run here in jsdom. Only the network is faked: "drive" answers the way
// the Laravel app does.

const jsRoot = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    "../../..",
);

const FOLDER = "/drive/docs";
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
    // File name -> size in bytes.
    stored: new Map([["vault.zip", 1]]),
    staged: new Map(),
    flash: NO_FLASH,

    takeFlash() {
        const flash = this.flash;
        this.flash = NO_FLASH;
        return flash;
    },

    page(url, headers) {
        const props = {
            files: [...this.stored.keys()].map((name) => ({
                id: name,
                filename: name,
                file_type: "archive",
            })),
            path: url,
            flash: this.takeFlash(),
            errors: {},
        };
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

    // Each route does its work, then redirects back to the folder.
    routes: {
        // A new name is stored. An existing name is staged until the user
        // answers the replace question.
        "post /upload": (config) => {
            const uploads = config.data.getAll("files[]");
            const duplicates = uploads.filter((file) =>
                drive.stored.has(file.name),
            );
            duplicates.forEach((file) =>
                drive.staged.set(file.name, file.size),
            );
            uploads
                .filter((file) => !duplicates.includes(file))
                .forEach((file) => drive.stored.set(file.name, file.size));
            drive.flash =
                duplicates.length > 0
                    ? {
                          message: "Duplicates Detected",
                          status: true,
                          more_info: { replaceAbort: true },
                      }
                    : {
                          ...NO_FLASH,
                          message: "Files uploaded: 1 out of 1",
                          status: true,
                      };
        },
        "post /abort-replace": (config) => {
            const { action } = JSON.parse(config.data);
            if (action === "overwrite") {
                drive.staged.forEach((size, name) =>
                    drive.stored.set(name, size),
                );
            }
            drive.staged.clear();
            drive.flash = { ...NO_FLASH, message: "Done", status: true };
        },
        "post /gen-thumbs": () => {},
        "get /drive/docs": () => {},
    },

    adapter(config) {
        const key =
            config.method +
            " " +
            new URL(config.url, "http://localhost").pathname;
        drive.requests.push(key);
        drive.routes[key](config);
        return Promise.resolve({
            data: drive.page(FOLDER, config.headers),
            status: 200,
            statusText: "OK",
            headers: { "x-inertia": "true" },
            config,
            request: {},
        });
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
async function user(action, expected = () => true) {
    await act(async () => action());
    for (let waited = 0; waited < 2000 && !expected(); waited += 5) {
        await act(async () => sleep(5));
    }
    return expected();
}

const pickFiles = (input, files) => {
    Object.defineProperty(input, "files", { value: files, configurable: true });
    input.dispatchEvent(new window.Event("change", { bubbles: true }));
};

const type = (input, value) => {
    Object.getOwnPropertyDescriptor(
        window.HTMLInputElement.prototype,
        "value",
    ).set.call(input, value);
    input.dispatchEvent(new window.Event("input", { bubbles: true }));
};

const submit = (form) =>
    form.dispatchEvent(
        new window.Event("submit", { bubbles: true, cancelable: true }),
    );

const button = (label) =>
    [...document.querySelectorAll("button")].find(
        (candidate) =>
            candidate.getAttribute("aria-label") === label ||
            candidate.textContent.trim() === label,
    );

const replaceQuestionShown = () =>
    document.body.textContent.includes("Some Duplicates found");

// ---------------------------------------------------------------------- tests

test("an encrypted upload over an existing name asks to replace it, and can", async () => {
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

    await user(() => button("New").click());
    await user(() => button("Upload Encrypted").click());
    await user(() => {
        pickFiles(document.getElementById("ppFileInput"), [
            new File(["dear diary"], "diary.txt"),
        ]);
        type(document.getElementById("zipName"), "vault");
        type(document.getElementById("ppPassword"), "hunter2");
        type(document.getElementById("ppConfirmPassword"), "hunter2");
    });

    await user(
        () => submit(document.getElementById("zipName").form),
        () => replaceQuestionShown(),
    );
    assert.ok(drive.staged.has("vault.zip"), "the new zip reached the server");
    assert.ok(
        replaceQuestionShown(),
        "the user is not asked whether to replace the existing zip",
    );

    const newZipSize = drive.staged.get("vault.zip");
    await user(
        () => {
            document
                .querySelector("input[type=radio][value=overwrite]")
                .click();
            submit(document.querySelector("input[type=radio]").form);
        },
        () => !replaceQuestionShown(),
    );
    assert.equal(replaceQuestionShown(), false, "the question stayed open");
    assert.equal(
        drive.stored.get("vault.zip"),
        newZipSize,
        "the new encrypted zip did not replace the existing one",
    );
});
