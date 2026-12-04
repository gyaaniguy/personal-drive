export const BATCH_SIZE = 15;

export function pendingThumbnailIds(files) {
    return files
        .filter(
            (file) =>
                !file.has_thumbnail &&
                ["image", "video"].includes(file.file_type),
        )
        .map((file) => file.id);
}

// The browser reports its address percent-encoded ("/drive/My%20Photos"); the
// server sends folder paths decoded ("/drive/My Photos"). An address with a
// bare "%" cannot be decoded and is already the path as the server reads it.
function browserPath() {
    const pathname = window.location.pathname;
    try {
        return decodeURIComponent(pathname);
    } catch {
        return pathname;
    }
}

/**
 * Ask the server for the missing thumbnails of a folder, one batch per
 * response. `post` is Inertia's router.post.
 */
export function startThumbnailGeneration(
    files,
    path,
    {
        post,
        defer = (run) => window.setTimeout(run, 0),
        currentPath = browserPath,
    },
) {
    const postBatch = (ids) => {
        post(
            "/gen-thumbs",
            { ids: ids.slice(0, BATCH_SIZE), path },
            {
                // No "flash": this runs unasked and retries files that can never
                // get a thumbnail, so its outcome must not raise an alert.
                only: ["files"],
                preserveScroll: true,
                onSuccess: () => {
                    if (currentPath() !== path) return;
                    const remainingIds = ids.slice(BATCH_SIZE);
                    if (remainingIds.length > 0) {
                        defer(() => postBatch(remainingIds));
                    }
                },
            },
        );
    };

    const ids = pendingThumbnailIds(files);
    if (ids.length > 0) {
        // Never post from the caller's mount effect: on first page load it runs
        // before Inertia's init effect, so the visit carries no asset version,
        // the server answers 409 and the browser reloads the whole page. A file
        // that can never get a thumbnail would repeat that on every load.
        defer(() => postBatch([...ids].reverse()));
    }
}
