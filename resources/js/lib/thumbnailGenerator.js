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
        currentPath = () => window.location.pathname,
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
