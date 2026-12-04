import { test } from "node:test";
import assert from "node:assert/strict";
import {
    BATCH_SIZE,
    pendingThumbnailIds,
    startThumbnailGeneration,
} from "./thumbnailGenerator.js";

const image = (id, has_thumbnail = false) => ({
    id,
    file_type: "image",
    has_thumbnail,
});

// Fake of Inertia's router.post plus a manual scheduler, so a test decides
// when "later" happens.
function harness(currentPath = "/drive/pics") {
    const posts = [];
    const deferred = [];
    return {
        posts,
        deferred,
        runDeferred: () => deferred.splice(0).forEach((run) => run()),
        options: {
            post: (url, data, options) => posts.push({ url, data, options }),
            defer: (run) => deferred.push(run),
            currentPath: () => currentPath,
        },
    };
}

test("only images and videos without a thumbnail are pending", () => {
    const files = [
        image("a"),
        image("b", true),
        { id: "c", file_type: "video", has_thumbnail: 0 },
        { id: "d", file_type: "text", has_thumbnail: 0 },
        { id: "e", file_type: "folder", has_thumbnail: 0 },
    ];
    assert.deepEqual(pendingThumbnailIds(files), ["a", "c"]);
});

test("nothing pending: nothing is posted or scheduled", () => {
    const h = harness();
    startThumbnailGeneration([image("a", true)], "/drive/pics", h.options);
    h.runDeferred();
    assert.equal(h.posts.length, 0);
});

// The tile view starts generation from its mount effect. On first page load
// that effect runs before Inertia's own init effect, so a visit made right
// there carries no X-Inertia-Version; the server answers its redirect with
// 409 and the browser reloads the whole page. A file that can never get a
// thumbnail then repeats this on every load: an endless reload.
test("the request is not made inside the caller's mount effect", () => {
    const h = harness();
    startThumbnailGeneration([image("a")], "/drive/pics", h.options);
    assert.equal(h.posts.length, 0, "must wait until the router is ready");

    h.runDeferred();
    assert.equal(h.posts.length, 1);
    assert.equal(h.posts[0].url, "/gen-thumbs");
    assert.deepEqual(h.posts[0].data, { ids: ["a"], path: "/drive/pics" });
});

// Generation runs unasked in the background and is retried on every visit for
// a file that cannot get a thumbnail (SVG, corrupt video). Its result must not
// reach the alert box, or such a folder shows an error each time it is opened.
test("the response refreshes the file list only, not the flash message", () => {
    const h = harness();
    startThumbnailGeneration([image("a")], "/drive/pics", h.options);
    h.runDeferred();
    assert.deepEqual(h.posts[0].options.only, ["files"]);
});

test("ids go out in batches, last file first, one batch per response", () => {
    const h = harness();
    const files = Array.from({ length: BATCH_SIZE + 2 }, (_, i) =>
        image("f" + i),
    );
    startThumbnailGeneration(files, "/drive/pics", h.options);
    h.runDeferred();

    assert.equal(h.posts.length, 1);
    assert.equal(h.posts[0].data.ids.length, BATCH_SIZE);
    assert.equal(h.posts[0].data.ids[0], "f" + (BATCH_SIZE + 1));

    h.posts[0].options.onSuccess();
    assert.equal(h.posts.length, 1, "next batch waits its turn");
    h.runDeferred();
    assert.equal(h.posts.length, 2);
    assert.deepEqual(h.posts[1].data.ids, ["f1", "f0"]);

    h.posts[1].options.onSuccess();
    h.runDeferred();
    assert.equal(h.posts.length, 2, "no request once every id was sent");
});

test("remaining batches stop when the user left the folder", () => {
    const h = harness("/drive/elsewhere");
    const files = Array.from({ length: BATCH_SIZE + 1 }, (_, i) =>
        image("f" + i),
    );
    startThumbnailGeneration(files, "/drive/pics", h.options);
    h.runDeferred();
    h.posts[0].options.onSuccess();
    h.runDeferred();
    assert.equal(h.posts.length, 1);
});
