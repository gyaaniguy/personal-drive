import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { JSDOM } from "jsdom";
import { createServer } from "vite";

// Search results use the same tile view as a folder. /gen-thumbs answers with
// a redirect to the folder it was given; the results page has none to give, so
// the answer is the root folder and its files replace the results. So the tile
// view must only ask for thumbnails when it shows a folder.

const jsRoot = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    "../../../..",
);

const routerPosts = [];
let vite;
let React;
let createRoot;
let act;
let TileViewOne;

before(async () => {
    const dom = new JSDOM("<!doctype html><div id='app'></div>", {
        url: "http://localhost/search-files?query=logo",
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    globalThis.__routerPosts = routerPosts;

    const inertiaStub = "\0inertia-react-stub";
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
        ssr: { noExternal: ["@inertiajs/react"] },
        plugins: [
            {
                name: "inertia-react-stub",
                enforce: "pre",
                resolveId: (id) =>
                    id === "@inertiajs/react" ? inertiaStub : null,
                load: (id) =>
                    id === inertiaStub
                        ? `import React from "react";
                           export const router = {
                               post: (url, data, options) =>
                                   globalThis.__routerPosts.push({ url, data, options }),
                           };
                           export const Link = ({ href, children }) =>
                               React.createElement("a", { href }, children);`
                        : null,
            },
        ],
    });

    // react-dom looks for the DOM when it loads, so it comes after jsdom.
    React = (await import("react")).default;
    ({ createRoot } = (await import("react-dom/client")).default);
    ({ act } = React);
    TileViewOne = (
        await vite.ssrLoadModule(
            "@/Pages/Drive/Components/FileList/TileViewOne.jsx",
        )
    ).default;
});

after(async () => {
    await vite.close();
    globalThis.window.close();
});

const pendingImage = {
    id: "01JPENDINGIMAGE",
    filename: "logo.svg",
    file_type: "image",
    has_thumbnail: 0,
    is_dir: 0,
    public_path: "pics",
    size: 10,
    date: "2026-12-04",
};

// Mounts the tile view with one image that has no thumbnail and
// returns the Inertia POSTs it made once every timer has fired.
async function postsAfterOpeningTileView({ path }) {
    routerPosts.length = 0;
    const container = document.getElementById("app");
    const root = createRoot(container);
    await act(async () => {
        root.render(
            React.createElement(TileViewOne, {
                filesCopy: [pendingImage],
                path,
                isAdmin: true,
                isSearch: path === undefined,
                selectedFiles: new Set(),
                favoriteFileIds: new Set(),
                sortDetails: { key: "", order: "desc" },
                sortCol: (files) => files,
                setFilesCopy: () => {},
                handlerSelectFile: () => {},
                handleSelectAllToggle: () => {},
                handleFileClick: () => {},
                setStatusMessage: () => {},
                setAlertStatus: () => {},
            }),
        );
    });
    assert.match(container.textContent, /logo\.svg/, "tile view rendered");
    await new Promise((resolve) => window.setTimeout(resolve, 20));
    await act(async () => root.unmount());
    return [...routerPosts];
}

test("folder tile view asks the server for missing thumbnails", async () => {
    const posts = await postsAfterOpeningTileView({ path: "/drive/pics" });
    assert.deepEqual(
        posts.map((post) => post.url),
        ["/gen-thumbs"],
    );
});

test("search results tile view makes no request that would replace the results", async () => {
    // The search results page has no "path" prop.
    const posts = await postsAfterOpeningTileView({ path: undefined });
    assert.deepEqual(posts, [], "the answer would be the root folder");
});
