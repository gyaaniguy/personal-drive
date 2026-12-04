import { test, before, after, afterEach } from "node:test";
import assert from "node:assert/strict";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { JSDOM } from "jsdom";
import { createServer } from "vite";

// An upload can run for minutes while its progress panel floats over the
// folder, so the user keeps working. Nothing they do in the folder meanwhile
// (delete, thumbnails, ...) may stop the upload, and an action that leaves the
// folder has to ask first.
//
// The real upload menu, delete button, alert box and Inertia router run here
// in jsdom. Only the network is faked: "drive" below answers the way the
// Laravel app does (flash message, redirect back, Inertia page object).

const jsRoot = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    "../../..",
);

const FOLDER = "/drive/docs";
const COMPONENT = "Drive/DriveHome";
const LEAVE_PROMPT =
    "An upload is still in progress. Leave this page and cancel it?";
const NO_FLASH = { message: null, status: null, more_info: null };

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

let vite;
let React;
let act;
let createRoot;
let axios;
let inertia;
let components;
let root;

// What window.confirm was asked, and what the "user" answers.
const confirms = [];
let confirmAnswer = true;

// ---------------------------------------------------------------- fake server

const drive = {
    requests: [],
    files: [],
    flash: NO_FLASH,
    errors: {},
    uploadOutcome: "stored",

    reset() {
        this.requests = [];
        this.files = [{ id: "01OLD", filename: "old.txt", file_type: "text" }];
        this.flash = NO_FLASH;
        this.errors = {};
        this.uploadOutcome = "stored";
    },

    // Session flash data and validation errors reach exactly one response.
    takeFlash() {
        const flash = this.flash;
        this.flash = NO_FLASH;
        return flash;
    },
    takeErrors() {
        const errors = this.errors;
        this.errors = {};
        return errors;
    },

    page(url, headers) {
        const props = {
            files: this.files,
            path: url,
            flash: this.takeFlash(),
            errors: this.takeErrors(),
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

    // Each route does its work, then redirects to the page it returns.
    routes: {
        "post /upload": (request) => {
            const names = request.config.data
                .getAll("files[]")
                .map((file) => file.name);
            if (drive.uploadOutcome === "duplicates") {
                drive.flash = {
                    message: "Duplicates Detected",
                    status: true,
                    more_info: { replaceAbort: true },
                };
                return FOLDER;
            }
            if (drive.uploadOutcome === "rejected") {
                drive.flash = {
                    ...NO_FLASH,
                    message: "Please check the form for errors.",
                    status: false,
                };
                drive.errors = { "files.0": "The files.0 failed to upload." };
                return FOLDER;
            }
            drive.files = [
                ...drive.files,
                ...names.map((name) => ({
                    id: name,
                    filename: name,
                    file_type: "text",
                })),
            ];
            drive.flash = {
                ...NO_FLASH,
                message: `Files uploaded: ${names.length} out of ${names.length}`,
                status: true,
            };
            return FOLDER;
        },
        "post /delete-files": (request) => {
            const ids = JSON.parse(request.config.data).fileList;
            drive.files = drive.files.filter((file) => !ids.includes(file.id));
            drive.flash = {
                ...NO_FLASH,
                message: "Deleted " + ids.length + " files",
                status: true,
            };
            return FOLDER;
        },
        "post /gen-thumbs": () => {
            drive.flash = { ...NO_FLASH, message: "", status: true };
            return FOLDER;
        },
        "post /abort-replace": () => {
            drive.flash = {
                ...NO_FLASH,
                message: "New files copied: 0. Files skipped: 1",
                status: true,
            };
            return FOLDER;
        },
        "get /search-files": () => "/search-files",
        "get /drive/docs": () => FOLDER,
        "get /drive/other": () => "/drive/other",
    },

    adapter(config) {
        return new Promise((resolve, reject) => {
            const request = {
                key:
                    config.method +
                    " " +
                    new URL(config.url, "http://localhost").pathname,
                config,
                aborted: false,
                open: true,
                answer() {
                    if (!request.open) return;
                    request.open = false;
                    const url = drive.routes[request.key](request);
                    const isInertia = config.headers.get("X-Inertia");
                    resolve({
                        data: isInertia
                            ? drive.page(url, config.headers)
                            : "<!doctype html>" +
                              JSON.stringify(drive.page(url)),
                        status: 200,
                        statusText: "OK",
                        headers: isInertia ? { "x-inertia": "true" } : {},
                        config,
                        request: {},
                    });
                },
            };
            drive.requests.push(request);
            // Page loads answer at once; actions wait until a test lets them
            // finish.
            if (config.method === "get") {
                setTimeout(request.answer, 0);
            }
            config.signal?.addEventListener("abort", () => {
                request.aborted = true;
                request.open = false;
                reject(new axios.CanceledError(null, null, config));
            });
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
    window.confirm = (message) => {
        confirms.push(message);
        return confirmAnswer;
    };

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

    const load = async (file) => (await vite.ssrLoadModule(file)).default;
    components = {
        UploadMenu: await load("@/Pages/Drive/Components/UploadMenu.jsx"),
        DeleteButton: await load("@/Pages/Drive/Components/DeleteButton.jsx"),
        AlertBox: await load("@/Pages/Drive/Components/AlertBox.jsx"),
        generateThumbnails: await load(
            "@/Pages/Drive/Hooks/useThumbnailGenerator.jsx",
        ),
        useSearchUtil: await load("@/Pages/Drive/Hooks/useSearchUtil.jsx"),
    };
});

after(async () => {
    await vite.close();
    window.close();
});

const uploadLockHeld = async () =>
    (await navigator.locks.query()).held.some(
        (lock) => lock.name === "personal-drive-upload",
    );

afterEach(async () => {
    // Let every open request end and the upload lock go, or the next test's
    // upload would queue behind this one.
    await act(async () =>
        drive.requests.forEach((request) => request.answer()),
    );
    for (
        let waited = 0;
        waited < 2000 && (await uploadLockHeld());
        waited += 5
    ) {
        await act(async () => sleep(5));
    }
    await act(async () => root.unmount());
});

// The folder page, wired like FileBrowserSection: local status messages and
// server flash messages share one alert box.
function DrivePage({ files, path }) {
    const h = React.createElement;
    const [alert, setAlert] = React.useState({ seq: 0, message: "" });
    const notify = (message, status = true) =>
        setAlert(({ seq }) => ({ seq: seq + 1, message, status }));

    return h(
        "main",
        null,
        h(components.AlertBox, {
            key: alert.seq,
            message: alert.message,
            alertStatus: alert.status,
        }),
        path === FOLDER &&
            h(components.UploadMenu, { path, files, setStatusMessage: notify }),
        h(components.DeleteButton, { selectedFiles: new Set(["01OLD"]) }),
        h(
            "ul",
            { id: "files" },
            files.map((file) => h("li", { key: file.id }, file.filename)),
        ),
    );
}

async function openFolder() {
    drive.reset();
    localStorage.clear();
    confirms.length = 0;
    confirmAnswer = true;
    window.history.replaceState(null, "", FOLDER);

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

const uploadPanel = () =>
    document.querySelector("aside[aria-live]")?.textContent ?? "";
const alertText = () =>
    document.querySelector("[role=alert]")?.textContent ?? "";
const listedFiles = () =>
    [...document.querySelectorAll("#files li")].map((li) => li.textContent);
const button = (label) =>
    [...document.querySelectorAll("button")].find(
        (candidate) =>
            candidate.getAttribute("aria-label") === label ||
            candidate.textContent.trim() === label,
    );

// Picks report.pdf in the "Upload File" input and returns the upload request
// once it is on its way to the server.
async function startUpload() {
    const sent = await user(
        () =>
            pickFiles(document.querySelector("input[type=file][multiple]"), [
                new File(["%PDF"], "report.pdf"),
            ]),
        () => drive.find("post /upload"),
    );
    assert.ok(sent, "the upload request was sent");
    assert.match(uploadPanel(), /report\.pdf/, "the panel shows the upload");
    return sent;
}

// ---------------------------------------------------------------------- tests

test("deleting a file while an upload runs leaves the upload running", async () => {
    await openFolder();
    const upload = await startUpload();

    const deletion = await user(
        () => button("Delete selected files").click(),
        () => drive.find("post /delete-files"),
    );

    assert.ok(deletion, "the delete request was sent");
    assert.equal(upload.aborted, false, "the delete aborted the upload");
    assert.match(uploadPanel(), /report\.pdf/, "the upload left the panel");
    assert.deepEqual(confirms, ["Confirm Deletion?"], "no extra prompt");
});

test("an upload that outlives a delete is stored, listed and reported", async () => {
    await openFolder();
    const upload = await startUpload();
    const deletion = await user(
        () => button("Delete selected files").click(),
        () => drive.find("post /delete-files"),
    );

    await user(
        () => deletion.answer(),
        () => alertText() === "Deleted 1 files",
    );
    assert.equal(alertText(), "Deleted 1 files");

    await user(
        () => upload.answer(),
        () => listedFiles().includes("report.pdf") && uploadPanel() === "",
    );
    assert.deepEqual(listedFiles(), ["report.pdf"]);
    assert.equal(alertText(), "Files uploaded: 1 out of 1");
    assert.equal(uploadPanel(), "", "the finished upload left the panel");
    assert.deepEqual(confirms, ["Confirm Deletion?"], "no extra prompt");
});

test("background thumbnail generation leaves the upload running", async () => {
    await openFolder();
    const upload = await startUpload();

    const thumbnails = await user(
        () =>
            components.generateThumbnails(
                [{ id: "01PIC", file_type: "image", has_thumbnail: 0 }],
                FOLDER,
            ),
        () => drive.find("post /gen-thumbs"),
    );

    assert.ok(thumbnails, "the thumbnail request was sent");
    assert.equal(upload.aborted, false, "thumbnails aborted the upload");
    assert.match(uploadPanel(), /report\.pdf/, "the upload left the panel");
    assert.deepEqual(confirms, [], "a background job must never prompt");
});

test("searching while an upload runs asks first; declining keeps the upload", async () => {
    await openFolder();
    const upload = await startUpload();
    confirmAnswer = false;

    await user(() =>
        components
            .useSearchUtil()
            .handleSearch({ preventDefault() {} }, "notes"),
    );

    assert.deepEqual(confirms, [LEAVE_PROMPT]);
    assert.equal(drive.find("get /search-files"), undefined, "search was sent");
    assert.equal(upload.aborted, false, "the search aborted the upload");
    assert.match(uploadPanel(), /report\.pdf/, "the upload left the panel");
});

test("leaving the folder after confirming cancels the upload", async () => {
    await openFolder();
    const upload = await startUpload();

    const navigation = await user(
        () => inertia.router.visit("/drive/other"),
        () => drive.find("get /drive/other"),
    );

    assert.deepEqual(confirms, [LEAVE_PROMPT]);
    assert.ok(navigation, "the navigation went ahead");
    assert.equal(upload.aborted, true, "the upload kept running unseen");

    await user(
        () => {},
        () => window.location.pathname === "/drive/other",
    );
    assert.equal(window.location.pathname, "/drive/other");
    assert.deepEqual(
        JSON.parse(localStorage.getItem("personal-drive-uploads")),
        [],
    );
});

test("the cancel button stops the upload", async () => {
    await openFolder();
    const upload = await startUpload();

    await user(
        () => button("Cancel report.pdf upload").click(),
        () => uploadPanel() === "",
    );

    assert.equal(upload.aborted, true, "the request kept running");
    assert.equal(uploadPanel(), "", "the cancelled upload stayed in the panel");
    assert.equal(alertText(), "", "a cancelled upload is not an error");
});

test("duplicate files still raise the replace prompt and hold the queue", async () => {
    await openFolder();
    drive.uploadOutcome = "duplicates";
    const upload = await startUpload();

    await user(
        () => upload.answer(),
        () => document.body.textContent.includes("Some Duplicates found"),
    );
    assert.match(document.body.textContent, /Some Duplicates found/);
    assert.match(uploadPanel(), /report\.pdf/, "the queue moved on unanswered");

    const answer = await user(
        () => {
            document.querySelector("input[type=radio][value=abort]").click();
            submit(document.querySelector("input[type=radio]").form);
        },
        () => drive.find("post /abort-replace"),
    );
    await user(
        () => answer.answer(),
        () => uploadPanel() === "",
    );
    assert.doesNotMatch(document.body.textContent, /Some Duplicates found/);
    assert.equal(uploadPanel(), "", "the answered upload stayed in the panel");
    assert.deepEqual(confirms, [], "answering the prompt is not leaving");
});

test("a rejected upload shows the server's reason", async () => {
    await openFolder();
    drive.uploadOutcome = "rejected";
    const upload = await startUpload();

    await user(
        () => upload.answer(),
        () => uploadPanel() === "" && alertText() !== "Uploading...",
    );

    assert.equal(alertText(), "The files.0 failed to upload.");
    assert.equal(uploadPanel(), "", "the failed upload stayed in the panel");
});

test("an encrypted upload is not stopped by a background request either", async () => {
    await openFolder();
    await user(() => button("New").click());
    await user(() => button("Upload Encrypted").click());
    await user(() => {
        pickFiles(document.getElementById("ppFileInput"), [
            new File(["secret"], "diary.txt"),
        ]);
        type(document.getElementById("zipName"), "vault");
        type(document.getElementById("ppPassword"), "hunter2");
        type(document.getElementById("ppConfirmPassword"), "hunter2");
    });

    const upload = await user(
        () => submit(document.getElementById("zipName").form),
        () => drive.find("post /upload"),
    );
    assert.ok(upload, "the encrypted upload was sent");

    await user(
        () =>
            components.generateThumbnails(
                [{ id: "01PIC", file_type: "image", has_thumbnail: 0 }],
                FOLDER,
            ),
        () => drive.find("post /gen-thumbs"),
    );
    assert.equal(upload.aborted, false, "thumbnails aborted the upload");

    await user(
        () => {
            drive.find("post /gen-thumbs").answer();
            upload.answer();
        },
        () => listedFiles().includes("vault.zip"),
    );
    assert.deepEqual(listedFiles(), ["old.txt", "vault.zip"]);
    assert.equal(alertText(), "Files uploaded: 1 out of 1");
});
