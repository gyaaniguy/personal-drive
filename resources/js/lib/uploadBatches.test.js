import { test } from "node:test";
import assert from "node:assert/strict";
import { splitIntoBatches } from "./uploadBatches.js";

// PHP drops the files past max_file_uploads and refuses a request above
// post_max_size. A selection larger than that goes out as several requests.

const KB = 1024;
const MB = 1024 * KB;

const file = (name, size = 10) => ({ name, size });
const names = (batches) => batches.map((batch) => batch.map((f) => f.name));

test("a selection within the limits is one request", () => {
    const files = [file("a"), file("b"), file("c")];

    assert.deepEqual(
        names(
            splitIntoBatches(files, { maxFiles: 20, maxRequestBytes: 8 * MB }),
        ),
        [["a", "b", "c"]],
    );
});

test("no request holds more files than the server takes", () => {
    const files = ["a", "b", "c", "d", "e"].map((name) => file(name));

    assert.deepEqual(names(splitIntoBatches(files, { maxFiles: 2 })), [
        ["a", "b"],
        ["c", "d"],
        ["e"],
    ]);
});

test("no request is larger than the server takes", () => {
    const files = [
        file("a", 3 * MB),
        file("b", 3 * MB),
        file("c", 3 * MB),
        file("d", 1 * MB),
    ];

    assert.deepEqual(
        names(splitIntoBatches(files, { maxRequestBytes: 8 * MB })),
        [
            ["a", "b"],
            ["c", "d"],
        ],
    );
});

test("the request size leaves room for the form fields around the files", () => {
    // Two files of exactly half the limit do not fit: each part has headers.
    const files = [file("a", 4 * MB), file("b", 4 * MB)];

    assert.deepEqual(
        names(splitIntoBatches(files, { maxRequestBytes: 8 * MB })),
        [["a"], ["b"]],
    );
});

test("a file the server will refuse travels alone", () => {
    // Its request fails as a whole; no other file may be in it.
    const files = [file("a"), file("huge", 5 * MB), file("b")];

    assert.deepEqual(names(splitIntoBatches(files, { maxFileBytes: 2 * MB })), [
        ["huge"],
        ["a", "b"],
    ]);
});

test("a file larger than a whole request travels alone", () => {
    const files = [file("a"), file("huge", 9 * MB), file("b")];

    assert.deepEqual(
        names(splitIntoBatches(files, { maxRequestBytes: 8 * MB })),
        [["huge"], ["a", "b"]],
    );
});

test("a limit of 0 or no limits at all means one request", () => {
    const files = ["a", "b", "c"].map((name) => file(name, 5 * MB));

    assert.deepEqual(
        names(
            splitIntoBatches(files, {
                maxFiles: 0,
                maxRequestBytes: 0,
                maxFileBytes: 0,
            }),
        ),
        [["a", "b", "c"]],
    );
    assert.deepEqual(names(splitIntoBatches(files, undefined)), [
        ["a", "b", "c"],
    ]);
    assert.deepEqual(names(splitIntoBatches(files, null)), [["a", "b", "c"]]);
});

test("every file is sent exactly once", () => {
    const files = Array.from({ length: 152 }, (_, i) => file("f" + i, i * KB));
    const batches = splitIntoBatches(files, {
        maxFiles: 100,
        maxRequestBytes: 8 * MB,
        maxFileBytes: 2 * MB,
    });

    assert.deepEqual(
        batches
            .flat()
            .map((f) => f.name)
            .sort(),
        files.map((f) => f.name).sort(),
    );
    assert.ok(batches.every((batch) => batch.length <= 100));
});
