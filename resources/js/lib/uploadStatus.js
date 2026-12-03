// Helpers that keep an in-flight upload safe from Inertia visit interruptions.
//
// Inertia v1 allows only one active visit: starting another visit aborts the
// upload's request. User navigations (folder/breadcrumb links) are GET visits
// and remount the page, so we ask before letting one cancel an upload.
// Programmatic POSTs (the upload itself, gen-thumbs, delete, rename, search)
// pass through untouched; those preserve state, so if one still interrupts an
// upload the message below stays visible.

export const UPLOAD_INTERRUPTED_MESSAGE =
    "Upload stopped because you navigated away before it finished. Please try again.";

export const UPLOAD_LEAVE_CONFIRM =
    "An upload is still in progress. Leave this page and cancel it?";

// Decide whether an incoming Inertia visit should be blocked while an upload is
// in flight. Returns true to cancel the visit (keep the upload), false to allow.
export function shouldBlockVisit({ uploadActive, method, confirmLeave }) {
    if (!uploadActive) return false;
    if (method !== "get") return false;
    return !confirmLeave();
}

export function uploadFinishMessage(visit) {
    return visit?.interrupted ? UPLOAD_INTERRUPTED_MESSAGE : "";
}

// Inertia v1 runs the upload's onFinish on every outcome (success, validation
// error, a 413/500/non-Inertia response that only shows the error modal, and
// cancel), while onSuccess/onError/onCancel each fire for a subset only, so the
// upload lock must be released from onFinish or a failed upload jams the queue
// for every tab. The one outcome that keeps the lock is a successful upload
// that opened the replace/abort modal: the user resolves it, then releases.
export function shouldReleaseUploadLock({ replacePending } = {}) {
    return !replacePending;
}
