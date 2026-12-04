// Helpers that keep an in-flight upload attached to its page.
//
// An upload is sent outside Inertia's router (see uploadRequest.js), so
// whatever the user does in the folder runs next to it. Its progress panel,
// cancel button and result handling live in the folder page though: a visit
// that replaces that page would leave the upload running unseen. So we ask
// before such a visit, and cancel the upload when the user goes ahead.

export const UPLOAD_LEAVE_CONFIRM =
    "An upload is still in progress. Leave this page and cancel it?";

// A partial reload that preserves state only refreshes props of the current
// page: delete, rename, thumbnails, the file list reload after an upload.
// Every other visit (folder links, search, paste) replaces or resets the page.
export const staysOnPage = (visit) =>
    visit.preserveState === true && visit.only.length > 0;

// Decide whether an incoming Inertia visit should be blocked while an upload is
// in flight. Returns true to cancel the visit (keep the upload), false to allow.
export function shouldBlockVisit({ uploadActive, visit, confirmLeave }) {
    if (!uploadActive) return false;
    if (staysOnPage(visit)) return false;
    return !confirmLeave();
}

// The upload lock must be released on every outcome (stored, rejected, failed,
// cancelled), or one upload jams the queue for every tab. The one outcome that
// keeps the lock is an upload that opened the replace/abort modal: the user
// resolves it, then releases.
export function shouldReleaseUploadLock({ replacePending } = {}) {
    return !replacePending;
}
