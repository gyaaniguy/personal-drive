import { test } from "node:test";
import assert from "node:assert/strict";
import { parseDownloadFilename } from "./parseDownloadFilename.js";

// Exact Content-Disposition Symfony sends for a file named "Résumé 2024.pdf"
// (verified by running Response::download through the app). The header carries
// both an ASCII fallback (filename=) and the real name (filename*=, RFC 5987).
const nonAsciiHeader =
    "attachment; filename=\"Resume 2024.pdf\"; filename*=utf-8''R%C3%A9sum%C3%A9%202024.pdf";

test("parseDownloadFilename decodes the RFC 5987 name for a non-ASCII file (B10)", () => {
    assert.strictEqual(
        parseDownloadFilename(nonAsciiHeader),
        "Résumé 2024.pdf",
    );
});

test("parseDownloadFilename returns the quoted ASCII name when there is no filename*", () => {
    assert.strictEqual(
        parseDownloadFilename('attachment; filename="report.pdf"'),
        "report.pdf",
    );
});

test("parseDownloadFilename returns an unquoted token name", () => {
    assert.strictEqual(
        parseDownloadFilename("attachment; filename=ace.txt"),
        "ace.txt",
    );
});

test("parseDownloadFilename falls back to 'download' when the header is missing", () => {
    assert.strictEqual(parseDownloadFilename(undefined), "download");
});
