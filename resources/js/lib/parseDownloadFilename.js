/**
 * Read the file name out of a Content-Disposition response header.
 *
 * For a non-ASCII name Symfony sends both an ASCII fallback and the real name,
 * e.g. `attachment; filename="Resume 2024.pdf"; filename*=utf-8''R%C3%A9sum...`.
 * Prefer the RFC 5987 `filename*` value (percent-decoded); otherwise use the
 * quoted or token `filename` value; otherwise fall back to "download".
 */
export function parseDownloadFilename(contentDisposition) {
    if (!contentDisposition) {
        return "download";
    }
    const extended = /filename\*=(?:[^']*'[^']*')?([^;]+)/i.exec(
        contentDisposition,
    );
    if (extended) {
        try {
            return decodeURIComponent(extended[1].trim());
        } catch {
            // Malformed percent-encoding: fall back to the plain filename below.
        }
    }
    const plain = /filename=("?)([^";]+)\1/i.exec(contentDisposition);
    if (plain) {
        return plain[2].trim();
    }
    return "download";
}
