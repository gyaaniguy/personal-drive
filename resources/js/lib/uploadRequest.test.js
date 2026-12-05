import { test } from "node:test";
import assert from "node:assert/strict";
import axios from "axios";
import {
    sendUpload,
    uploadInBatches,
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
        taken: true,
        notSentCount: 0,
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
        taken: false,
        notSentCount: 0,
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

// One selection can exceed what PHP takes in one request (max_file_uploads,
// post_max_size). It then goes out as several requests that share an uploadId;
// the server answers each with the result of the whole upload so far.

const fileOf = (name, content = "x") => new File([content], name);

const stored = (message, more = {}) =>
    pageAnswer({ flash: { message, status: true, ...more }, errors: {} });

// Plays the server: answers[i] answers the i-th request. Records the requests.
function recordingClient(answers) {
    const requests = [];
    const client = stubClient((config) => {
        const answer = answers[requests.length];
        requests.push(config.data);
        return answer(config);
    });

    return { client, requests };
}

const sentNames = (requests) =>
    requests.map((form) => form.getAll("files[]").map((file) => file.name));

test("a selection over the server's file limit goes out as several requests", async () => {
    const { client, requests } = recordingClient([
        stored("Files uploaded: 2 out of 2"),
        stored("Files uploaded: 4 out of 4"),
        stored("Files uploaded: 5 out of 5"),
    ]);

    const result = await uploadInBatches(
        ["a", "b", "c", "d", "e"].map((name) => fileOf(name)),
        { path: "docs", limits: { maxFiles: 2 }, page, client },
    );

    assert.deepEqual(sentNames(requests), [["a", "b"], ["c", "d"], ["e"]]);
    assert.deepEqual(
        requests.map((form) => form.get("fileCount")),
        ["2", "2", "1"],
    );
    assert.ok(requests.every((form) => form.get("path") === "docs"));
    assert.equal(result.message, "Files uploaded: 5 out of 5");
    assert.equal(result.status, true);
});

test("the requests of one upload share an id the server accepts; the next upload has another", async () => {
    const { client, requests } = recordingClient([
        stored("1"),
        stored("2"),
        stored("3"),
    ]);
    const options = { path: "", limits: { maxFiles: 1 }, page, client };

    await uploadInBatches([fileOf("a"), fileOf("b")], options);
    await uploadInBatches([fileOf("c")], options);

    const ids = requests.map((form) => form.get("uploadId"));
    assert.match(ids[0], /^[A-Za-z0-9_-]{8,64}$/);
    assert.equal(ids[1], ids[0]);
    assert.notEqual(ids[2], ids[0]);
});

test("a file from a folder is sent under its path in that folder", async () => {
    const { client, requests } = recordingClient([stored("ok")]);
    const inFolder = fileOf("a.txt");
    Object.defineProperty(inFolder, "webkitRelativePath", {
        value: "album/2024/a.txt",
    });
    const dropped = fileOf("b.txt");
    dropped.relativePath = "album/b.txt";

    await uploadInBatches([inFolder, dropped, fileOf("c.txt")], {
        path: "",
        page,
        client,
    });

    assert.deepEqual(sentNames(requests), [
        ["album/2024/a.txt", "album/b.txt", "c.txt"],
    ]);
});

test("a request the server refuses does not stop the others and is reported", async () => {
    const { client, requests } = recordingClient([
        stored("Files uploaded: 2 out of 2"),
        failure(413),
        stored("Duplicates Detected", { more_info: { replaceAbort: true } }),
    ]);

    const result = await uploadInBatches(
        ["a", "b", "c", "d", "e"].map((name) => fileOf(name)),
        { path: "", limits: { maxFiles: 2 }, page, client },
    );

    assert.equal(requests.length, 3);
    assert.equal(
        result.message,
        "Duplicates Detected (Not sent: 2 files. " +
            UPLOAD_TOO_LARGE_MESSAGE +
            ")",
    );
    assert.equal(result.status, false);
    assert.equal(result.replaceAbort, true);
    assert.equal(result.cancelled, false);
    assert.equal(result.notSentCount, 2);
});

test("a request refused by validation counts as not sent", async () => {
    const { client } = recordingClient([
        pageAnswer({
            flash: {},
            errors: { "files.0": "The files.0 failed to upload." },
        }),
        stored("Files uploaded: 1 out of 1"),
    ]);

    const result = await uploadInBatches([fileOf("a"), fileOf("b")], {
        path: "",
        limits: { maxFiles: 1 },
        page,
        client,
    });

    assert.equal(
        result.message,
        "Files uploaded: 1 out of 1 (Not sent: 1 file. The files.0 failed to upload.)",
    );
    assert.equal(result.status, false);
});

test("when the server takes no request, the first failure is the message", async () => {
    const { client, requests } = recordingClient([failure(413), failure(500)]);

    const result = await uploadInBatches([fileOf("a"), fileOf("b")], {
        path: "",
        limits: { maxFiles: 1 },
        page,
        client,
    });

    assert.equal(requests.length, 2);
    assert.equal(result.message, UPLOAD_TOO_LARGE_MESSAGE);
    assert.equal(result.status, false);
    assert.equal(result.replaceAbort, false);
});

test("cancelling stops the remaining requests and says what was left out", async () => {
    const controller = new AbortController();
    const { client, requests } = recordingClient([
        stored("Files uploaded: 2 out of 2"),
        () => {
            controller.abort();
            return Promise.reject(new axios.CanceledError("canceled"));
        },
        stored("never asked"),
    ]);

    const result = await uploadInBatches(
        ["a", "b", "c", "d", "e"].map((name) => fileOf(name)),
        {
            path: "",
            limits: { maxFiles: 2 },
            page,
            client,
            signal: controller.signal,
        },
    );

    assert.equal(requests.length, 2);
    assert.equal(
        result.message,
        "Files uploaded: 2 out of 2 (Cancelled: 3 files were not sent.)",
    );
    assert.equal(result.status, false);
    assert.equal(result.notSentCount, 3);
    // The files of the first request are stored: the list must be reloaded.
    assert.equal(result.cancelled, false);
});

test("cancelling before the server took anything is a plain cancel", async () => {
    const controller = new AbortController();
    controller.abort();
    const { client } = recordingClient([stored("never asked")]);

    const result = await uploadInBatches([fileOf("a"), fileOf("b")], {
        path: "",
        limits: { maxFiles: 1 },
        page,
        client,
        signal: controller.signal,
    });

    assert.equal(result.cancelled, true);
    assert.equal(result.message, "");
});

test("progress covers the whole selection, not one request", async () => {
    const seen = [];
    const half = (answer) => (config) => {
        config.onUploadProgress({ progress: 0.5 });
        config.onUploadProgress({ progress: 1 });
        return answer(config);
    };
    const { client } = recordingClient([half(stored("1")), half(stored("2"))]);

    await uploadInBatches([fileOf("a", "1234"), fileOf("b", "1234")], {
        path: "",
        limits: { maxFiles: 1 },
        page,
        client,
        onProgress: (progress) => seen.push(progress.percentage),
    });

    assert.deepEqual(seen, [25, 50, 75, 100]);
});
