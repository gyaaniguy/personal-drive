import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { JSDOM } from "jsdom";
import { createServer } from "vite";

// An empty list must say why it is empty. A search with no hits says "No
// results"; an empty folder, on the admin drive or in a guest share, is not
// "a folder that does not exist". Only a missing folder says that.
//
// The real file browser renders here in jsdom. Only the routers are
// replaced: Inertia's Link becomes a plain <a>; react-router's navigate does
// nothing. The guest page is checked for what it hands the file browser.

const jsRoot = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    "../..",
);

let vite;
let React;
let createRoot;
let act;
let DriveHome;
let FileBrowserSection;
let ShareFilesGuestHome;
let CutFilesProvider;

before(async () => {
    const dom = new JSDOM("<!doctype html><div id='app'></div>", {
        url: "http://localhost/drive",
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.localStorage = dom.window.localStorage;
    globalThis.sessionStorage = dom.window.sessionStorage;
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    globalThis.route = (name) => (name ? "/" + name : { current: () => false });
    globalThis.__browserProps = [];

    const inertiaStub = "\0inertia-react-stub";
    const reactRouterStub = "\0react-router-dom-stub";
    const browserStub = "\0file-browser-section-stub";
    vite = await createServer({
        configFile: false,
        logLevel: "silent",
        appType: "custom",
        server: { middlewareMode: true, hmr: false, ws: false, watch: null },
        optimizeDeps: { noDiscovery: true, include: [] },
        resolve: { alias: { "@": jsRoot } },
        ssr: { noExternal: ["@inertiajs/react", "react-router-dom"] },
        plugins: [
            {
                name: "inertia-react-stub",
                enforce: "pre",
                resolveId: (id, importer) =>
                    id === "@inertiajs/react"
                        ? inertiaStub
                        : id === "react-router-dom"
                          ? reactRouterStub
                          : id.endsWith("Components/FileBrowserSection.jsx") &&
                              importer?.endsWith("ShareFilesGuestHome.jsx")
                            ? browserStub
                            : null,
                load: (id) =>
                    id === reactRouterStub
                        ? "export const useNavigate = () => () => {};"
                        : id === browserStub
                          ? `export default (props) => {
                               globalThis.__browserProps.push(props);
                               return null;
                           };`
                          : id === inertiaStub
                            ? `import React from "react";
                           export const router = {
                               visit: () => {},
                               get: () => {},
                               post: () => {},
                               on: () => () => {},
                           };
                           export const usePage = () => ({
                               url: window.location.pathname + window.location.search,
                               props: { flash: {}, errors: {} },
                           });
                           export const useForm = () => ({});
                           export const Link = ({ href, title, children }) =>
                               React.createElement("a", { href, title }, children);`
                            : null,
            },
        ],
    });

    // react-dom looks for the DOM when it loads, so it comes after jsdom.
    React = (await import("react")).default;
    ({ createRoot } = (await import("react-dom/client")).default);
    ({ act } = React);
    DriveHome = (await vite.ssrLoadModule("@/Pages/Drive/DriveHome.jsx"))
        .default;
    FileBrowserSection = (
        await vite.ssrLoadModule(
            "@/Pages/Drive/Components/FileBrowserSection.jsx",
        )
    ).default;
    ShareFilesGuestHome = (
        await vite.ssrLoadModule("@/Pages/Drive/ShareFilesGuestHome.jsx")
    ).default;
    ({ CutFilesProvider } = await vite.ssrLoadModule(
        "@/Contexts/CutFilesContext.jsx",
    ));
});

after(async () => {
    await vite.close();
    globalThis.window.close();
});

async function renderedText(page, address, props) {
    window.history.replaceState(null, "", address);
    const container = document.getElementById("app");
    const root = createRoot(container);
    await act(async () => {
        root.render(
            React.createElement(
                CutFilesProvider,
                null,
                React.createElement(page, { files: [], token: "t", ...props }),
            ),
        );
    });
    const text = container.textContent;
    await act(async () => root.unmount());
    return text;
}

test("search with no hits says 'No results'", async () => {
    const text = await renderedText(DriveHome, "/search-files?query=zzz", {
        searchResults: true,
        folderExists: true,
        favorites: [],
    });
    assert.ok(text.includes("No results"), text);
    assert.ok(!text.includes("This folder does not exist"));
});

test("admin: an empty folder says 'Empty Results'", async () => {
    const text = await renderedText(DriveHome, "/drive/empty", {
        path: "/drive/empty",
        folderExists: true,
        favorites: [],
    });
    assert.ok(text.includes("Empty Results"), text);
    assert.ok(!text.includes("No results"));
});

test("admin: a missing folder says 'This folder does not exist'", async () => {
    const text = await renderedText(DriveHome, "/drive/missing", {
        path: "/drive/missing",
        folderExists: false,
        favorites: [],
    });
    assert.ok(text.includes("This folder does not exist"), text);
});

test("guest: the share page hands folderExists to the file browser", async () => {
    for (const folderExists of [true, false]) {
        globalThis.__browserProps.length = 0;
        await renderedText(ShareFilesGuestHome, "/shared/s/foo", {
            path: "/shared/s/foo",
            slug: "s",
            folderExists,
        });
        assert.ok(globalThis.__browserProps.length > 0);
        assert.equal(
            globalThis.__browserProps.at(-1).folderExists,
            folderExists,
        );
    }
});

test("guest: an empty shared folder says 'Empty Results'", async () => {
    const text = await renderedText(FileBrowserSection, "/shared/s/foo", {
        path: "/shared/s/foo",
        slug: "s",
        isAdmin: false,
        folderExists: true,
        favorites: [],
    });
    assert.ok(text.includes("Empty Results"), text);
    assert.ok(!text.includes("This folder does not exist"));
});

// A default "favorites" built on every render restarts the favorites effect
// forever; the render then never settles and this test times out.
test(
    "guest: the file browser settles when no favorites are passed",
    { timeout: 10000 },
    async () => {
        const text = await renderedText(FileBrowserSection, "/shared/s/foo", {
            path: "/shared/s/foo",
            slug: "s",
            isAdmin: false,
            folderExists: true,
        });
        assert.ok(text.includes("Empty Results"), text);
    },
);
