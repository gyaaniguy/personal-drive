import { test, afterEach } from "node:test";
import assert from "node:assert/strict";
import { BATCH_SIZE, startThumbnailGeneration } from "./thumbnailGenerator.js";

// The browser reports the address of a folder percent-encoded
// ("/drive/My%20Photos"); the server sends the folder path decoded
// ("/drive/My Photos"). Both name the same folder, so a user who stays there
// must get every thumbnail, not only the first batch.

const realWindow = globalThis.window;
afterEach(() => {
    globalThis.window = realWindow;
});

// Opens a folder with two batches of images at the given browser address and
// returns how many batches were requested while the user stayed there.
function batchesRequested(folderPath, browserPathname) {
    globalThis.window = { location: { pathname: browserPathname } };
    const posts = [];
    const deferred = [];
    const runDeferred = () => deferred.splice(0).forEach((run) => run());
    const files = Array.from({ length: BATCH_SIZE + 5 }, (_, i) => ({
        id: "f" + i,
        file_type: "image",
        has_thumbnail: false,
    }));

    startThumbnailGeneration(files, folderPath, {
        post: (url, data, options) => posts.push({ url, data, options }),
        defer: (run) => deferred.push(run),
    });
    runDeferred();
    posts[0].options.onSuccess();
    runDeferred();
    return posts.length;
}

test("plain folder name: every batch is requested", () => {
    assert.equal(batchesRequested("/drive/queue", "/drive/queue"), 2);
});

test("folder name with a space: every batch is requested", () => {
    assert.equal(batchesRequested("/drive/My Photos", "/drive/My%20Photos"), 2);
});

test("non-ASCII folder name: every batch is requested", () => {
    assert.equal(batchesRequested("/drive/Été", "/drive/%C3%89t%C3%A9"), 2);
});

test("folder name with '#', '?' and '%': every batch is requested", () => {
    assert.equal(
        batchesRequested("/drive/50% off #1?", "/drive/50%25%20off%20%231%3F"),
        2,
    );
});

test("address with a bare '%': every batch is requested", () => {
    assert.equal(batchesRequested("/drive/100%", "/drive/100%"), 2);
});

test("the user left for another folder: remaining batches stop", () => {
    assert.equal(batchesRequested("/drive/My Photos", "/drive/My%20Videos"), 1);
});
