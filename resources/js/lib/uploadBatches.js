// Room for the form's other fields, and for the headers of each file's part.
const REQUEST_OVERHEAD_BYTES = 16 * 1024;
const FILE_OVERHEAD_BYTES = 1024;

const NO_LIMIT = Infinity;

const limitOf = (value) => (value > 0 ? value : NO_LIMIT);

/** What a file adds to the size of its request. */
export const sizeInRequest = (file) => file.size + FILE_OVERHEAD_BYTES;

/**
 * Split a selection into requests the server accepts. PHP drops the files
 * past max_file_uploads without an error and refuses a request above
 * post_max_size, so a larger selection goes out as several requests.
 *
 * "limits" is { maxFiles, maxRequestBytes, maxFileBytes }; 0 or a missing
 * value means no limit.
 */
export function splitIntoBatches(files, limits) {
    const maxFiles = limitOf(limits?.maxFiles);
    const maxFileBytes = limitOf(limits?.maxFileBytes);
    const maxBatchBytes =
        limitOf(limits?.maxRequestBytes) - REQUEST_OVERHEAD_BYTES;

    const batches = [];
    let batch = [];
    let batchBytes = 0;

    const closeBatch = () => {
        if (batch.length > 0) batches.push(batch);
        batch = [];
        batchBytes = 0;
    };

    for (const file of files) {
        const bytes = sizeInRequest(file);

        // The server refuses this file and with it the whole request, so no
        // other file may share that request.
        if (file.size > maxFileBytes || bytes > maxBatchBytes) {
            batches.push([file]);
            continue;
        }

        if (batch.length >= maxFiles || batchBytes + bytes > maxBatchBytes) {
            closeBatch();
        }
        batch.push(file);
        batchBytes += bytes;
    }
    closeBatch();

    return batches;
}
