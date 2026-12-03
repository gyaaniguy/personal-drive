import { test } from "node:test";
import assert from "node:assert/strict";
import {
    shouldBlockVisit,
    uploadFinishMessage,
    UPLOAD_INTERRUPTED_MESSAGE,
} from "./uploadStatus.js";

// --- shouldBlockVisit: the guard that keeps an upload alive across navigation.
// Inertia aborts the active upload visit when another visit starts. User
// navigations are GET visits; blocking one (returning true) keeps the upload.

test("no upload in flight: every visit is allowed", () => {
    let asked = false;
    const confirmLeave = () => {
        asked = true;
        return true;
    };
    assert.equal(
        shouldBlockVisit({ uploadActive: false, method: "get", confirmLeave }),
        false,
    );
    assert.equal(asked, false, "must not prompt when nothing is uploading");
});

test("navigation during upload is blocked when the user declines", () => {
    assert.equal(
        shouldBlockVisit({
            uploadActive: true,
            method: "get",
            confirmLeave: () => false,
        }),
        true,
    );
});

test("navigation during upload is allowed when the user confirms leaving", () => {
    assert.equal(
        shouldBlockVisit({
            uploadActive: true,
            method: "get",
            confirmLeave: () => true,
        }),
        false,
    );
});

test("programmatic POSTs during upload pass without a prompt", () => {
    let asked = false;
    const confirmLeave = () => {
        asked = true;
        return false;
    };
    assert.equal(
        shouldBlockVisit({ uploadActive: true, method: "post", confirmLeave }),
        false,
    );
    assert.equal(asked, false, "gen-thumbs/upload POSTs must not be confirmed");
});

// --- uploadFinishMessage: surface an interruption that still slips through
// (a state-preserving POST visit does not remount, so the message stays).

test("interrupted upload shows a visible message", () => {
    const message = uploadFinishMessage({
        interrupted: true,
        cancelled: false,
    });
    assert.equal(message, UPLOAD_INTERRUPTED_MESSAGE);
    assert.notEqual(message, "");
});

test("completed upload shows no message", () => {
    assert.equal(uploadFinishMessage({ completed: true }), "");
});

test("user-cancelled upload shows no message", () => {
    assert.equal(uploadFinishMessage({ cancelled: true }), "");
});

test("missing visit shows no message", () => {
    assert.equal(uploadFinishMessage(undefined), "");
});
