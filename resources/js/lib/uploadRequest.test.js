import { test } from "node:test";
import assert from "node:assert/strict";
import axios from "axios";
import {
    sendUpload,
    UPLOAD_FAILED_MESSAGE,
    UPLOAD_TOO_LARGE_MESSAGE,
} from "./uploadRequest.js";

// The server answers an upload with a flash message and a redirect back to the
// folder. The upload is sent outside Inertia's router (which would abort it as
// soon as another visit starts), so the request itself has to ask for the
// folder's Inertia page object and read the flash message out of it.

const page = { component: "Drive/DriveHome", version: "v1" };

// A stub axios instance; "answer" plays the server.
const stubClient = (answer) =>
    axios.create({ adapter: async (config) => answer(config) });

const pageAnswer = (props) => (config) => ({
    data: { component: page.component, props, url: "/drive/docs" },
    status: 200,
    statusText: "OK",
    headers: { "x-inertia": "true" },
    config,
    request: {},
});

const failure = (status) => (config) =>
    Promise.reject(
        new axios.AxiosError("failed", "ERR_BAD_RESPONSE", config, null, {
            status,
            data: "",
            headers: {},
            config,
        }),
    );

const upload = (answer, options = {}) =>
    sendUpload(new FormData(), {
        page,
        client: stubClient(answer),
        ...options,
    });

test("the upload asks for the flash message as an Inertia page object", async () => {
    let sent;
    const formData = new FormData();
    await sendUpload(formData, {
        page,
        client: stubClient((config) => {
            sent = config;
            return pageAnswer({})(config);
        }),
    });

    assert.equal(sent.method, "post");
    assert.equal(sent.url, "/upload");
    assert.equal(sent.data, formData);
    assert.equal(sent.headers.get("X-Inertia"), "true");
    assert.equal(sent.headers.get("X-Inertia-Version"), "v1");
    assert.equal(
        sent.headers.get("X-Inertia-Partial-Component"),
        "Drive/DriveHome",
    );
    assert.equal(sent.headers.get("X-Inertia-Partial-Data"), "flash,errors");
    assert.equal(
        sent.headers.get("Accept"),
        "text/html, application/xhtml+xml",
    );
});

test("a stored upload reports the server's message", async () => {
    const result = await upload(
        pageAnswer({
            flash: { message: "Files uploaded: 2 out of 2", status: true },
            errors: {},
        }),
    );
    assert.deepEqual(result, {
        cancelled: false,
        message: "Files uploaded: 2 out of 2",
        status: true,
        replaceAbort: false,
    });
});

test("a failed upload reports the server's message as an error", async () => {
    const result = await upload(
        pageAnswer({
            flash: { message: "Some/All Files upload failed", status: false },
            errors: {},
        }),
    );
    assert.equal(result.message, "Some/All Files upload failed");
    assert.equal(result.status, false);
});

test("duplicates ask for the replace prompt", async () => {
    const result = await upload(
        pageAnswer({
            flash: {
                message: "Duplicates Detected",
                status: true,
                more_info: { replaceAbort: true },
            },
            errors: {},
        }),
    );
    assert.equal(result.message, "Duplicates Detected");
    assert.equal(result.replaceAbort, true);
});

test("validation errors are the message, not the generic flash text", async () => {
    const result = await upload(
        pageAnswer({
            flash: {
                message: "Please check the form for errors.",
                status: false,
            },
            errors: {
                "files.0": "The files.0 failed to upload.",
                path: "The path is invalid.",
            },
        }),
    );
    assert.equal(
        result.message,
        "The files.0 failed to upload., The path is invalid.",
    );
    assert.equal(result.status, false);
});

test("a body over the server's size limit says the file is too large", async () => {
    const result = await upload(failure(413));
    assert.equal(result.message, UPLOAD_TOO_LARGE_MESSAGE);
    assert.equal(result.status, false);
    assert.equal(result.cancelled, false);
});

test("a server error says the upload failed", async () => {
    const result = await upload(failure(500));
    assert.equal(result.message, UPLOAD_FAILED_MESSAGE);
    assert.equal(result.status, false);
});

test("a dropped connection says the upload failed", async () => {
    const result = await upload((config) =>
        Promise.reject(
            new axios.AxiosError("Network Error", "ERR_NETWORK", config),
        ),
    );
    assert.equal(result.message, UPLOAD_FAILED_MESSAGE);
    assert.equal(result.status, false);
});

// 409 is Inertia's "your page is outdated": the server keeps the flash message
// for the full page load that the next Inertia visit triggers.
test("an outdated page leaves the message to the page reload", async () => {
    const result = await upload(failure(409));
    assert.equal(result.message, "");
    assert.equal(result.cancelled, false);
});

test("a cancelled upload is not a failure", async () => {
    const controller = new AbortController();
    controller.abort();
    const result = await upload(pageAnswer({}), { signal: controller.signal });
    assert.deepEqual(result, {
        cancelled: true,
        message: "",
        status: true,
        replaceAbort: false,
    });
});

test("progress is reported as a whole percentage", async () => {
    const seen = [];
    await upload(
        (config) => {
            config.onUploadProgress({ progress: 0.426 });
            config.onUploadProgress({});
            return pageAnswer({})(config);
        },
        { onProgress: (progress) => seen.push(progress.percentage) },
    );
    assert.deepEqual(seen, [43, 0]);
});

test("a duplicate prompt reported as an error still asks to replace", async () => {
    // Files dropped by the server's upload limit turn the answer into an error,
    // but the kept duplicates still wait for replace or keep.
    const result = await upload(
        pageAnswer({
            flash: {
                message: "Duplicates Detected (Not received: 2 of 3 files)",
                status: false,
                more_info: { replaceAbort: true },
            },
        }),
    );

    assert.equal(result.status, false);
    assert.equal(result.replaceAbort, true);
});
