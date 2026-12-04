import { test, before, after, afterEach } from "node:test";
import assert from "node:assert/strict";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { JSDOM } from "jsdom";
import { createServer } from "vite";

// Text typed into the editor of the preview modal exists only in the page
// until it is saved. Whatever would throw the page away (browser Back, Ctrl+G
// "Go to folder", reload, closing the tab) has to ask first, the way closing
// the viewer does. And a save must not take back what was typed while it ran.
//
// The real viewer, editor, "Go to folder" box and Inertia router run here in
// jsdom. Only the network is faked: "drive" below answers like the Laravel app.

const jsRoot = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    "../../../..",
);

const HOME = "/drive";
const QUEUE = "/drive/queue";
const COMPONENT = "Drive/DriveHome";
const DISCARD_PROMPT = "Discard changes? File has been edited.";
const NOTES = { id: "01NOTES", filename: "notes.txt", file_type: "text" };
const ON_DISK = "line1\nline2\n";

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
    disk: ON_DISK,

    reset() {
        this.requests = [];
        this.disk = ON_DISK;
    },

    page(url) {
        return {
            component: COMPONENT,
            url,
            version: "v1",
            props: { files: url === HOME ? [NOTES] : [], path: url },
        };
    },

    routes: {
        "get /drive": () => drive.page(HOME),
        "get /drive/queue": () => drive.page(QUEUE),
        "post /gen-thumbs": () => drive.page(HOME),
        "get /fetch-file/01NOTES": () => drive.disk,
        "get /search-folders": () => ["queue"],
        "post /save-file": (request) => {
            drive.disk = JSON.parse(request.config.data).content;
            return { ok: true };
        },
    },

    adapter(config) {
        return new Promise((resolve) => {
            const request = {
                key:
                    config.method +
                    " " +
                    new URL(config.url, "http://localhost").pathname,
                config,
                open: true,
                answer() {
                    if (!request.open) return;
                    request.open = false;
                    resolve({
                        data: drive.routes[request.key](request),
                        status: 200,
                        statusText: "OK",
                        headers: config.headers.get("X-Inertia")
                            ? { "x-inertia": "true" }
                            : {},
                        config,
                        request: {},
                    });
                },
            };
            drive.requests.push(request);
            // Reads answer at once; a save waits until a test lets it finish.
            if (config.method === "get") {
                setTimeout(request.answer, 0);
            }
        });
    },

    find(key) {
        return drive.requests.find((request) => request.key === key);
    },
};

// ------------------------------------------------------------------- browser

before(async () => {
    const dom = new JSDOM("<!doctype html><div id='app'></div>", {
        url: "http://localhost" + QUEUE,
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.localStorage = dom.window.localStorage;
    globalThis.CustomEvent = dom.window.CustomEvent;
    globalThis.FileList = dom.window.FileList;
    globalThis.requestAnimationFrame = (run) => setTimeout(run, 0);
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    window.scrollTo = () => {};
    window.HTMLElement.prototype.scrollIntoView = () => {};
    globalThis.confirm = window.confirm = (message) => {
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
    globalThis.axios = axios;
    inertia = await import("@inertiajs/react");

    // Like app.jsx: the Back/Forward guard listens before Inertia starts.
    const { installHistoryGuard } = await vite.ssrLoadModule(
        "@/lib/historyGuard.js",
    );
    installHistoryGuard();

    const load = async (file) => (await vite.ssrLoadModule(file)).default;
    components = {
        MediaViewer: await load(
            "@/Pages/Drive/Components/FileList/MediaViewer.jsx",
        ),
        GoToFolder: await load("@/Pages/Drive/Components/GoToFolder.jsx"),
    };
});

after(async () => {
    await vite.close();
    window.close();
});

afterEach(async () => {
    await act(async () =>
        drive.requests.forEach((request) => request.answer()),
    );
    await act(async () => root.unmount());
});

// The folder page, wired like FileBrowserSection: a file list, the preview
// modal and the admin's "Go to folder" box.
function DrivePage({ files, path }) {
    const h = React.createElement;
    const [isModalOpen, setIsModalOpen] = React.useState(false);
    const [previewFile, setPreviewFile] = React.useState(null);
    const previewAbleFiles = React.useRef([]);
    previewAbleFiles.current = files;

    return h(
        "main",
        null,
        h("h1", null, path),
        h(components.GoToFolder),
        h(
            "ul",
            { id: "files" },
            files.map((file) =>
                h(
                    "li",
                    {
                        key: file.id,
                        onClick: () => {
                            setPreviewFile(file);
                            setIsModalOpen(true);
                        },
                    },
                    file.filename,
                ),
            ),
        ),
        previewFile &&
            h(components.MediaViewer, {
                previewFile,
                isModalOpen,
                setIsModalOpen,
                selectFileForPreview: setPreviewFile,
                previewAbleFiles,
                slug: undefined,
                isAdmin: true,
            }),
    );
}

// Runs a user action, then waits until the page shows what the test expects.
async function user(action, expected = () => true) {
    await act(async () => action());
    for (let waited = 0; waited < 2000 && !expected(); waited += 5) {
        await act(async () => sleep(5));
    }
    return expected();
}

// Time for anything still on its way (requests, history events) to land.
const settle = () => act(async () => sleep(60));

const shownFolder = () => document.querySelector("h1").textContent;
const editor = () => document.querySelector("textarea");
const editorNote = () =>
    document.querySelector("textarea + div span")?.textContent ?? "";

// A click on the backdrop closes the viewer, like Escape does.
const closeViewer = () => editor().closest(".fixed").click();

const setValue = (element, value) => {
    Object.getOwnPropertyDescriptor(
        Object.getPrototypeOf(element),
        "value",
    ).set.call(element, value);
    element.dispatchEvent(new window.Event("input", { bubbles: true }));
};

const press = (key, options = {}) =>
    (document.activeElement ?? document.body).dispatchEvent(
        new window.KeyboardEvent("keydown", {
            key,
            bubbles: true,
            cancelable: true,
            ...options,
        }),
    );

// Opens the queue folder, goes on to the home folder (so Back has somewhere to
// go), opens notes.txt and switches it to the editor.
async function openEditor() {
    drive.reset();
    localStorage.clear();
    confirmAnswer = true;
    window.history.replaceState(null, "", QUEUE);

    await act(async () => {
        await inertia.createInertiaApp({
            page: drive.page(QUEUE),
            resolve: () => DrivePage,
            progress: false,
            setup({ el, App, props }) {
                root = createRoot(el);
                root.render(React.createElement(App, props));
            },
        });
    });
    await user(
        () => inertia.router.visit(HOME),
        () => shownFolder() === HOME,
    );
    await user(
        () => document.querySelector("#files li").click(),
        () => document.querySelector("pre")?.textContent === ON_DISK,
    );
    await user(
        () => document.querySelector("pre").click(),
        () => editor(),
    );
    assert.equal(editor().value, ON_DISK, "the editor shows the file");
    confirms.length = 0;
}

const typeInEditor = (text) => user(() => setValue(editor(), text));

// Ctrl+G, type the folder name, Enter on the match.
async function goToQueueFolder() {
    await user(
        () => press("g", { ctrlKey: true }),
        () => document.querySelector("input[type=text]"),
    );
    await user(
        () => setValue(document.querySelector("input[type=text]"), "queue"),
        () => document.querySelector("ul:not(#files) li"),
    );
    await user(() =>
        document.querySelector("input[type=text]").dispatchEvent(
            new window.KeyboardEvent("keydown", {
                key: "Enter",
                bubbles: true,
                cancelable: true,
            }),
        ),
    );
    await settle();
}

const leavePage = () => {
    const event = new window.Event("beforeunload", { cancelable: true });
    window.dispatchEvent(event);
    return event;
};

// ---------------------------------------------------------------------- tests

test("browser Back with unsaved text asks first; declining keeps the text", async () => {
    await openEditor();
    await typeInEditor(ON_DISK + "important unsaved paragraph");
    confirmAnswer = false;

    await user(() => window.history.back());
    await settle();

    assert.deepEqual(confirms, [DISCARD_PROMPT], "Back did not ask");
    assert.equal(
        editor()?.value,
        ON_DISK + "important unsaved paragraph",
        "the unsaved text is gone",
    );
    assert.equal(shownFolder(), HOME);
    assert.equal(window.location.pathname, HOME, "the address left the page");

    // The history is as it was: Back still leads to the previous folder.
    confirmAnswer = true;
    await user(
        () => window.history.back(),
        () => shownFolder() === QUEUE,
    );
    assert.equal(shownFolder(), QUEUE);
    assert.equal(window.location.pathname, QUEUE);
});

test("browser Back with unsaved text leaves once the user agrees", async () => {
    await openEditor();
    await typeInEditor(ON_DISK + "draft");

    await user(
        () => window.history.back(),
        () => shownFolder() === QUEUE,
    );

    assert.deepEqual(confirms, [DISCARD_PROMPT]);
    assert.equal(shownFolder(), QUEUE);
    assert.equal(window.location.pathname, QUEUE);
});

test("browser Back from an untouched editor does not ask", async () => {
    await openEditor();

    await user(
        () => window.history.back(),
        () => shownFolder() === QUEUE,
    );

    assert.deepEqual(confirms, []);
    assert.equal(shownFolder(), QUEUE);
});

test("Ctrl+G to another folder with unsaved text asks first; declining keeps the text", async () => {
    await openEditor();
    await typeInEditor(ON_DISK + "CCC unsaved");
    confirmAnswer = false;

    await goToQueueFolder();

    assert.deepEqual(confirms, [DISCARD_PROMPT], "Go to folder did not ask");
    assert.equal(editor()?.value, ON_DISK + "CCC unsaved");
    assert.equal(shownFolder(), HOME);
});

test("Ctrl+G to another folder with unsaved text leaves once the user agrees", async () => {
    await openEditor();
    await typeInEditor(ON_DISK + "CCC unsaved");

    await goToQueueFolder();

    assert.deepEqual(confirms, [DISCARD_PROMPT]);
    assert.equal(shownFolder(), QUEUE);
});

test("a background refresh of the folder leaves the editor alone", async () => {
    await openEditor();
    await typeInEditor(ON_DISK + "still typing");

    const refresh = await user(
        () =>
            inertia.router.post(
                "/gen-thumbs",
                { ids: [], path: HOME },
                {
                    only: ["files", "flash", "errors"],
                    preserveState: true,
                    preserveScroll: true,
                },
            ),
        () => drive.find("post /gen-thumbs"),
    );
    await user(() => refresh.answer());
    await settle();

    assert.deepEqual(confirms, []);
    assert.equal(editor()?.value, ON_DISK + "still typing");
});

test("reloading or closing the tab with unsaved text asks first", async () => {
    await openEditor();
    assert.equal(leavePage().defaultPrevented, false, "nothing to lose yet");

    await typeInEditor(ON_DISK + "unsaved");

    assert.equal(leavePage().defaultPrevented, true);
});

test("text typed while a save runs stays in the editor and stays guarded", async () => {
    await openEditor();
    await typeInEditor(ON_DISK + "AAA");
    const save = await user(
        () => press("Enter", { ctrlKey: true }),
        () => drive.find("post /save-file"),
    );
    assert.ok(save, "the save was sent");

    await typeInEditor(ON_DISK + "AAABBB");
    await user(
        () => save.answer(),
        () => editorNote() === "Changes saved successfully!",
    );
    await settle();

    assert.equal(drive.disk, ON_DISK + "AAA");
    assert.equal(
        editor().value,
        ON_DISK + "AAABBB",
        "the save took back what was typed after it",
    );

    confirmAnswer = false;
    await user(() => closeViewer());

    assert.deepEqual(confirms, [DISCARD_PROMPT], "closing did not ask");
    assert.equal(editor()?.value, ON_DISK + "AAABBB");
});

test("once everything is saved, leaving does not ask", async () => {
    await openEditor();
    await typeInEditor(ON_DISK + "AAA");
    const save = await user(
        () => press("Enter", { ctrlKey: true }),
        () => drive.find("post /save-file"),
    );
    await user(
        () => save.answer(),
        () => editorNote() === "Changes saved successfully!",
    );
    await settle();

    assert.equal(editor().value, ON_DISK + "AAA");
    assert.equal(leavePage().defaultPrevented, false);

    await user(
        () => window.history.back(),
        () => shownFolder() === QUEUE,
    );

    assert.deepEqual(confirms, []);
    assert.equal(shownFolder(), QUEUE);
});
