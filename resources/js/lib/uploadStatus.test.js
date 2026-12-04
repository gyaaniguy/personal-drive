import { test } from "node:test";
import assert from "node:assert/strict";
import { shouldBlockVisit, shouldReleaseUploadLock } from "./uploadStatus.js";

// --- shouldBlockVisit: the guard that keeps an upload attached to its page.
// An upload runs next to whatever the user does in the folder. Only a visit
// that replaces the page would cut it off from its progress panel, so that
// one asks first (returning true blocks the visit and keeps the upload).

// Inertia's "before" event hands over the visit; these are the options the
// app's own calls end up with.
const partialRefresh = { method: "post", preserveState: true, only: ["files"] };
const reloadAfterUpload = {
    method: "get",
    preserveState: true,
    only: ["files", "flash"],
};
const folderLink = { method: "get", preserveState: false, only: [] };
const search = { method: "post", preserveState: true, only: [] };
const paste = {
    method: "post",
    preserveState: false,
    only: ["files", "flash"],
};

const prompt = (answer) => {
    const asked = { count: 0 };
    return {
        asked,
        confirmLeave: () => {
            asked.count += 1;
            return answer;
        },
    };
};

test("no upload in flight: every visit is allowed", () => {
    const { asked, confirmLeave } = prompt(true);
    assert.equal(
        shouldBlockVisit({
            uploadActive: false,
            visit: folderLink,
            confirmLeave,
        }),
        false,
    );
    assert.equal(asked.count, 0, "must not prompt when nothing is uploading");
});

test("navigation during upload is blocked when the user declines", () => {
    assert.equal(
        shouldBlockVisit({
            uploadActive: true,
            visit: folderLink,
            confirmLeave: () => false,
        }),
        true,
    );
});

test("navigation during upload is allowed when the user confirms leaving", () => {
    assert.equal(
        shouldBlockVisit({
            uploadActive: true,
            visit: folderLink,
            confirmLeave: () => true,
        }),
        false,
    );
});

test("delete, rename and thumbnail requests during upload pass without a prompt", () => {
    const { asked, confirmLeave } = prompt(false);
    assert.equal(
        shouldBlockVisit({
            uploadActive: true,
            visit: partialRefresh,
            confirmLeave,
        }),
        false,
    );
    assert.equal(asked.count, 0, "they stay on the page: nothing to confirm");
});

test("the file list reload after an upload passes without a prompt", () => {
    const { asked, confirmLeave } = prompt(false);
    assert.equal(
        shouldBlockVisit({
            uploadActive: true,
            visit: reloadAfterUpload,
            confirmLeave,
        }),
        false,
    );
    assert.equal(asked.count, 0);
});

test("a search during upload asks first: it replaces the folder page", () => {
    const { asked, confirmLeave } = prompt(false);
    assert.equal(
        shouldBlockVisit({ uploadActive: true, visit: search, confirmLeave }),
        true,
    );
    assert.equal(asked.count, 1);
});

test("a paste during upload asks first: it resets the folder page", () => {
    const { asked, confirmLeave } = prompt(false);
    assert.equal(
        shouldBlockVisit({ uploadActive: true, visit: paste, confirmLeave }),
        true,
    );
    assert.equal(asked.count, 1);
});

// --- shouldReleaseUploadLock: the queue must never jam. Every upload outcome
// (stored, rejected, failed, cancelled) releases the upload lock. The lone
// exception is an upload that opened the replace/abort modal: it keeps the
// lock until the user resolves that modal.

test("an upload with no replace prompt releases the lock", () => {
    assert.equal(shouldReleaseUploadLock({ replacePending: false }), true);
    assert.equal(shouldReleaseUploadLock({}), true);
    assert.equal(shouldReleaseUploadLock(), true);
});

test("an upload awaiting the replace/abort modal keeps the lock", () => {
    assert.equal(shouldReleaseUploadLock({ replacePending: true }), false);
});
