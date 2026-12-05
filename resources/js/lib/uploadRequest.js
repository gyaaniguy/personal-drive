import axios from "axios";
import { sizeInRequest, splitIntoBatches } from "./uploadBatches.js";

export const UPLOAD_TOO_LARGE_MESSAGE =
    "File too large for server to handle. Please upload a smaller file.";

export const UPLOAD_FAILED_MESSAGE = "Upload failed. Please try again.";

const PAYLOAD_TOO_LARGE = 413;

// Inertia's answer to a request from a page with outdated assets. The server
// keeps the flash message for the full page load the next visit triggers.
const PAGE_OUTDATED = 409;

// "taken" says whether the server took the request's files and answered about
// them; it did not when it refused the request or the request never arrived.
// "notSentCount" is how many files of the selection the server never took.
const NO_RESULT = {
    cancelled: false,
    message: "",
    status: true,
    replaceAbort: false,
    taken: true,
    notSentCount: 0,
};

const CANCELLED = { ...NO_RESULT, cancelled: true, taken: false };

// The server answers an upload with a flash message and a redirect back to the
// folder. These are the headers of an Inertia partial reload: with them the
// redirected request returns the folder's page object holding that message.
function pageObjectHeaders(page) {
    return {
        Accept: "text/html, application/xhtml+xml",
        "X-Requested-With": "XMLHttpRequest",
        "X-Inertia": true,
        "X-Inertia-Version": page.version,
        "X-Inertia-Partial-Component": page.component,
        "X-Inertia-Partial-Data": "flash,errors",
    };
}

// Validation errors take precedence over the flash message, as in AlertBox.
function resultFromPage(pageObject) {
    const { flash = {}, errors = {} } = pageObject?.props ?? {};
    const validationErrors = Object.values(errors).flat();

    if (validationErrors.length > 0) {
        return {
            ...NO_RESULT,
            message: validationErrors.join(", "),
            status: false,
            taken: false,
        };
    }

    return {
        ...NO_RESULT,
        message: flash.message ?? "",
        status: flash.status ?? true,
        replaceAbort: Boolean(flash.more_info?.replaceAbort),
    };
}

function resultFromError(error) {
    if (axios.isCancel(error)) {
        return CANCELLED;
    }

    if (error.response?.status === PAGE_OUTDATED) {
        return NO_RESULT;
    }

    return {
        ...NO_RESULT,
        message:
            error.response?.status === PAYLOAD_TOO_LARGE
                ? UPLOAD_TOO_LARGE_MESSAGE
                : UPLOAD_FAILED_MESSAGE,
        status: false,
        taken: false,
    };
}

/**
 * Upload files and report how it went: { cancelled, message, status,
 * replaceAbort }. Never rejects.
 *
 * Deliberately not an Inertia visit. Inertia keeps one visit at a time and
 * aborts it when the next one starts, so an upload sent as a visit is lost as
 * soon as the user deletes, renames or searches, or a thumbnail request fires.
 * "page" is Inertia's current page (usePage()).
 */
export async function sendUpload(
    formData,
    { page, signal, onProgress = () => {}, client = axios },
) {
    try {
        const response = await client.post("/upload", formData, {
            signal,
            headers: pageObjectHeaders(page),
            onUploadProgress: (event) =>
                onProgress({
                    percentage: Math.round((event.progress ?? 0) * 100),
                }),
        });

        return resultFromPage(response.data);
    } catch (error) {
        return resultFromError(error);
    }
}

const uploadName = (file) =>
    file.webkitRelativePath || file.relativePath || file.name;

function uploadForm(files, path, uploadId) {
    const formData = new FormData();

    files.forEach((file) => formData.append("files[]", file, uploadName(file)));
    formData.append("path", path);
    formData.append("fileCount", files.length);
    formData.append("uploadId", uploadId);

    return formData;
}

// Ties the requests of one upload together on the server. It is no secret, and
// crypto.randomUUID does not exist on a page served over plain HTTP.
const newUploadId = () =>
    Date.now().toString(36) + "-" + Math.random().toString(36).slice(2, 12);

const sum = (numbers) => numbers.reduce((total, number) => total + number, 0);

const notSentNote = (count, reason) =>
    count > 0
        ? ` (Not sent: ${count} ${count === 1 ? "file" : "files"}. ${reason})`
        : "";

const cancelledNote = (count) =>
    count > 0
        ? ` (Cancelled: ${count === 1 ? "1 file was" : count + " files were"} not sent.)`
        : "";

// "summary" is the server's last answer; it covers every request it took.
function wholeUploadResult({ summary, refused, refusedCount, cancelledCount }) {
    if (!summary) {
        return refused ?? (cancelledCount > 0 ? CANCELLED : NO_RESULT);
    }

    const notes =
        notSentNote(refusedCount, refused?.message) +
        cancelledNote(cancelledCount);

    return notes
        ? {
              ...summary,
              message: summary.message + notes,
              status: false,
              notSentCount: refusedCount + cancelledCount,
          }
        : summary;
}

/**
 * Upload a selection and report how it went, like sendUpload. PHP limits the
 * files and the size of one request, so a larger selection goes out as several
 * requests; the server adds them up under one uploadId.
 *
 * A request the server refuses does not stop the others. Cancelling stops the
 * remaining ones; what the server already took stays stored.
 *
 * "limits" is the page's uploadLimits prop (see splitIntoBatches).
 */
export async function uploadInBatches(
    files,
    { path, limits, page, signal, onProgress = () => {}, client = axios },
) {
    const batches = splitIntoBatches(files, limits);
    const uploadId = newUploadId();
    const totalBytes = sum(files.map(sizeInRequest));
    const outcome = {
        summary: null,
        refused: null,
        refusedCount: 0,
        cancelledCount: 0,
    };
    let sentBytes = 0;

    for (const [index, batch] of batches.entries()) {
        const batchBytes = sum(batch.map(sizeInRequest));
        const result = await sendUpload(uploadForm(batch, path, uploadId), {
            page,
            signal,
            client,
            onProgress: ({ percentage }) =>
                onProgress({
                    percentage: Math.round(
                        ((sentBytes + (batchBytes * percentage) / 100) /
                            totalBytes) *
                            100,
                    ),
                }),
        });
        sentBytes += batchBytes;

        if (result.cancelled) {
            outcome.cancelledCount = batches.slice(index).flat().length;
            break;
        }
        if (result.taken) {
            outcome.summary = result;
            continue;
        }
        outcome.refused ??= result;
        outcome.refusedCount += batch.length;
    }

    return wholeUploadResult(outcome);
}
