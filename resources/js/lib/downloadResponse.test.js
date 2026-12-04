import test from "node:test";
import assert from "node:assert/strict";
import { isFileDownload, downloadFailureMessage } from "./downloadResponse.js";

const REJECTED_URL =
    "http://localhost/rejected?message=Too%20Many%20requests.%20Please%20try%20again%20later";

// What axios holds after the browser followed the throttle redirect.
const throttledResponse = () => ({
    data: new Blob(["<!DOCTYPE html><html><body>...</body></html>"]),
    headers: { "content-type": "text/html; charset=utf-8" },
    request: { responseURL: REJECTED_URL },
});

test("a throttled download (the HTML rejected page) is not a file to save", () => {
    assert.equal(isFileDownload(throttledResponse().headers), false);
});

test("a throttled download tells the guest to try again later", async () => {
    assert.equal(
        await downloadFailureMessage(throttledResponse()),
        "Download failed. Too Many requests. Please try again later",
    );
});

test("a single file and a zip are files to save", () => {
    assert.equal(
        isFileDownload({
            "content-type": "image/jpeg",
            "content-disposition": 'attachment; filename="p1.jpg"',
        }),
        true,
    );
    assert.equal(
        isFileDownload({
            "content-type": "application/zip",
            "content-disposition": "attachment; filename=personal_drive.zip",
        }),
        true,
    );
});

test("a downloaded .json file is a file to save", () => {
    assert.equal(
        isFileDownload({
            "content-type": "application/json",
            "content-disposition": "attachment; filename=data.json",
        }),
        true,
    );
});

test("a JSON error answer is not saved and its message is shown", async () => {
    const response = {
        data: new Blob([
            '{"status":false,"message":"Could not prepare download"}',
        ]),
        headers: { "content-type": "application/json" },
        request: { responseURL: "http://localhost/download-files" },
    };
    assert.equal(isFileDownload(response.headers), false);
    assert.equal(
        await downloadFailureMessage(response),
        "Download failed. Could not prepare download",
    );
});

test("an unknown answer without a file gives a plain failure message", async () => {
    const response = {
        data: new Blob(["<html></html>"]),
        headers: { "content-type": "text/html" },
        request: { responseURL: "http://localhost/login" },
    };
    assert.equal(await downloadFailureMessage(response), "Download failed");
});
