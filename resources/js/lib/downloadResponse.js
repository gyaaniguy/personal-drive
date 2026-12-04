/**
 * Only a response sent as an attachment is a file to save. Anything else
 * (a JSON error, or the HTML page the browser lands on after a redirect,
 * e.g. when the guest rate limit is hit) is a failed download.
 */
export function isFileDownload(headers) {
    const contentDisposition = headers["content-disposition"] ?? "";
    return contentDisposition.trim().toLowerCase().startsWith("attachment");
}

/**
 * The message to show for a response that is not a file. Takes the reason
 * from the JSON body, or from the "/rejected?message=..." page the request
 * was redirected to.
 */
export async function downloadFailureMessage(response) {
    const reason = await failureReason(response);
    return reason ? "Download failed. " + reason : "Download failed";
}

async function failureReason(response) {
    const contentType = response.headers["content-type"] ?? "";
    if (contentType.includes("application/json")) {
        try {
            return JSON.parse(await response.data.text()).message;
        } catch {
            return undefined;
        }
    }
    const responseUrl = response.request?.responseURL;
    if (!responseUrl) {
        return undefined;
    }
    const url = new URL(responseUrl, "http://localhost");
    if (url.pathname !== "/rejected") {
        return undefined;
    }
    return url.searchParams.get("message") ?? undefined;
}
