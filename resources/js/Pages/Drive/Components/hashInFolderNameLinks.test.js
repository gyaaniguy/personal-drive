import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { JSDOM } from "jsdom";
import { createServer } from "vite";

// A folder name may hold "#". In a link the browser reads "#" as the start of
// a fragment and leaves it out of the request, so a link to "C# notes" asks
// the server for the folder "C". Every folder link must lead to the folder
// that was clicked.
//
// The real file browser renders here in jsdom. Only the routers are replaced:
// Inertia's Link becomes a plain <a> and router.visit records the address it
// was given; react-router's navigate does nothing.

const jsRoot = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    "../../..",
);

const visits = [];
let vite;
let React;
let createRoot;
let act;
let FileBrowserSection;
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
    globalThis.__visits = visits;

    const inertiaStub = "\0inertia-react-stub";
    const reactRouterStub = "\0react-router-dom-stub";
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
                resolveId: (id) =>
                    id === "@inertiajs/react"
                        ? inertiaStub
                        : id === "react-router-dom"
                          ? reactRouterStub
                          : null,
                load: (id) =>
                    id === reactRouterStub
                        ? "export const useNavigate = () => () => {};"
                        : id === inertiaStub
                          ? `import React from "react";
                           export const router = {
                               visit: (url) => globalThis.__visits.push(url),
                               post: () => {},
                               on: () => () => {},
                           };
                           export const usePage = () => ({
                               url: window.location.pathname,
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
    FileBrowserSection = (
        await vite.ssrLoadModule(
            "@/Pages/Drive/Components/FileBrowserSection.jsx",
        )
    ).default;
    ({ CutFilesProvider } = await vite.ssrLoadModule(
        "@/Contexts/CutFilesContext.jsx",
    ));
});

after(async () => {
    await vite.close();
    globalThis.window.close();
});

const folder = (id, filename, public_path) => ({
    id,
    filename,
    public_path,
    is_dir: 1,
    file_type: "folder",
    has_thumbnail: 0,
    size: "",
    date: 1796342400,
});

// The folder the server would list for this address: it never sees the
// fragment, and it decodes the rest.
const folderServed = (href) =>
    decodeURIComponent(new URL(href, "http://localhost").pathname);

async function withFileBrowser({ viewMode, ...props }, check) {
    visits.length = 0;
    localStorage.setItem("viewMode", viewMode);
    const container = document.getElementById("app");
    const root = createRoot(container);
    await act(async () => {
        root.render(
            React.createElement(
                CutFilesProvider,
                null,
                React.createElement(FileBrowserSection, {
                    isAdmin: true,
                    folderExists: true,
                    favorites: [],
                    ...props,
                }),
            ),
        );
    });
    try {
        await check(container);
    } finally {
        await act(async () => root.unmount());
    }
}

const click = (element) =>
    act(async () => {
        element.dispatchEvent(
            new window.MouseEvent("click", { bubbles: true }),
        );
    });

test("tile view: the folder icon of 'C# notes' opens 'C# notes'", async () => {
    await withFileBrowser(
        {
            viewMode: "TileViewOne",
            path: "/drive",
            files: [folder("01FOLDER", "C# notes", "")],
        },
        (container) => {
            const link = container.querySelector(
                'a[href^="/drive/"]:not([title])',
            );
            assert.ok(link, "folder link rendered");
            assert.equal(
                folderServed(link.getAttribute("href")),
                "/drive/C# notes",
            );
        },
    );
});

test("tile view: a folder inside 'C# notes' opens from there", async () => {
    await withFileBrowser(
        {
            viewMode: "TileViewOne",
            path: "/drive/C# notes",
            files: [folder("01SUB", "100% done?", "C# notes")],
        },
        (container) => {
            const link = [...container.querySelectorAll("a")].find((a) =>
                a.getAttribute("href").includes("done"),
            );
            assert.ok(link, "folder link rendered");
            assert.equal(
                folderServed(link.getAttribute("href")),
                "/drive/C# notes/100% done?",
            );
        },
    );
});

test("list view: '..' inside 'C# notes/sub' goes up to 'C# notes'", async () => {
    await withFileBrowser(
        {
            viewMode: "ListView",
            path: "/drive/C# notes/sub",
            files: [folder("01DEEP", "deep", "C# notes/sub")],
        },
        (container) => {
            const up = container.querySelector('a[title="Go Up"]');
            assert.ok(up, "'..' rendered");
            assert.equal(
                folderServed(up.getAttribute("href")),
                "/drive/C# notes",
            );
        },
    );
});

test("favorites: opening the favorite folder 'C# notes' opens 'C# notes'", async () => {
    await withFileBrowser(
        {
            viewMode: "ListView",
            path: "/drive",
            files: [],
            favorites: [
                { id: 1, local_file: folder("01FOLDER", "C# notes", "") },
            ],
        },
        async (container) => {
            await click(
                container.querySelector('button[aria-label="Favorites"]'),
            );
            const favorite = [
                ...container.querySelectorAll("#favorites-list button"),
            ].find((button) => button.textContent.includes("C# notes"));
            assert.ok(favorite, "favorite listed");
            await click(favorite);
            assert.equal(visits.length, 1);
            assert.equal(folderServed(visits[0]), "/drive/C# notes");
        },
    );
});

test("favorites: opening a favorite file goes to its folder 'C# notes/sub'", async () => {
    await withFileBrowser(
        {
            viewMode: "ListView",
            path: "/drive",
            files: [],
            favorites: [
                {
                    id: 2,
                    local_file: {
                        ...folder("01FILE", "s1.jpg", "C# notes/sub"),
                        is_dir: 0,
                        file_type: "image",
                    },
                },
            ],
        },
        async (container) => {
            await click(
                container.querySelector('button[aria-label="Favorites"]'),
            );
            const favorite = [
                ...container.querySelectorAll("#favorites-list button"),
            ].find((button) => button.textContent.includes("s1.jpg"));
            assert.ok(favorite, "favorite listed");
            await click(favorite);
            assert.equal(visits.length, 1);
            assert.equal(folderServed(visits[0]), "/drive/C# notes/sub");
        },
    );
});
