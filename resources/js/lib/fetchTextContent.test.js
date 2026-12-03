import { test } from "node:test";
import assert from "node:assert/strict";
import axios from "axios";
import { fetchTextContent } from "./fetchTextContent.js";

// A stub axios instance whose adapter returns a raw text/plain body, exactly
// as the /fetch-file endpoint serves a text file.
function stubClient(body) {
    return axios.create({
        adapter: async (config) => ({
            data: body,
            status: 200,
            statusText: "OK",
            headers: { "content-type": "text/plain" },
            config,
            request: {},
        }),
    });
}

test("fetchTextContent returns a JSON-object body as a string, not an object", async () => {
    const result = await fetchTextContent(
        "/fetch-file/1",
        stubClient('{"a":1}'),
    );
    assert.strictEqual(typeof result, "string");
    assert.strictEqual(result, '{"a":1}');
});

test("fetchTextContent keeps the quotes on a quoted-string body", async () => {
    const result = await fetchTextContent(
        "/fetch-file/1",
        stubClient('"quoted"'),
    );
    assert.strictEqual(result, '"quoted"');
});
