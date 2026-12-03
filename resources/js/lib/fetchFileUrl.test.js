import { test } from "node:test";
import assert from "node:assert/strict";
import { fetchFileUrl, fetchThumbUrl } from "./fetchFileUrl.js";

// An overwrite keeps the same id and slug but changes the file's mtime. The
// built URL must change with the mtime, otherwise the browser serves the old
// cached bytes after a replace (bug B09).
test("fetchFileUrl encodes the version so a changed file gets a new URL", () => {
    const before = fetchFileUrl("abc", "photo.jpg", 1000);
    const after = fetchFileUrl("abc", "photo.jpg", 2000);
    assert.notStrictEqual(before, after);
});

test("fetchThumbUrl encodes the version so a changed file gets a new URL", () => {
    const before = fetchThumbUrl("abc", "photo.jpg", 1000);
    const after = fetchThumbUrl("abc", "photo.jpg", 2000);
    assert.notStrictEqual(before, after);
});

test("fetchFileUrl keeps the id/slug path and appends the version as ?v", () => {
    assert.strictEqual(
        fetchFileUrl("abc", "photo.jpg", 1700000000),
        "/fetch-file/abc/photo.jpg?v=1700000000",
    );
});

test("fetchFileUrl omits the slug segment when there is no slug", () => {
    assert.strictEqual(
        fetchFileUrl("abc", undefined, 42),
        "/fetch-file/abc?v=42",
    );
});

test("fetchFileUrl omits the version when none is given", () => {
    assert.strictEqual(
        fetchFileUrl("abc", "photo.jpg"),
        "/fetch-file/abc/photo.jpg",
    );
});
