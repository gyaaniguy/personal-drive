/**
 * Build the URL that streams a stored file (or its thumbnail).
 *
 * A file's id survives an overwrite (the row is updated, not replaced), so the
 * path is byte-for-byte identical before and after a replace. The streamed
 * response is cached by the browser for a long time, so the same path keeps
 * serving the old bytes. Appending the file's mtime as a version makes the URL
 * change whenever the content changes, so the browser refetches the new file.
 */
export function fetchFileUrl(id, slug, version) {
    return buildFetchUrl("/fetch-file/", id, slug, version);
}

export function fetchThumbUrl(id, slug, version) {
    return buildFetchUrl("/fetch-thumb/", id, slug, version);
}

function buildFetchUrl(base, id, slug, version) {
    let src = base + id;
    src += slug ? "/" + slug : "";
    if (version !== undefined && version !== null && version !== "") {
        src += "?v=" + version;
    }
    return src;
}
