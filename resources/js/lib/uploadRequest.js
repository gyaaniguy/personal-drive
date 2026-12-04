import axios from "axios";

export const UPLOAD_TOO_LARGE_MESSAGE =
    "File too large for server to handle. Please upload a smaller file.";

export const UPLOAD_FAILED_MESSAGE = "Upload failed. Please try again.";

const PAYLOAD_TOO_LARGE = 413;

// Inertia's answer to a request from a page with outdated assets. The server
// keeps the flash message for the full page load the next visit triggers.
const PAGE_OUTDATED = 409;

const NO_RESULT = {
    cancelled: false,
    message: "",
    status: true,
    replaceAbort: false,
};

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
        return { ...NO_RESULT, cancelled: true };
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
