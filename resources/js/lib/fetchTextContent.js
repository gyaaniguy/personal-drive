import axios from "axios";

/**
 * Fetch a file's body as plain text.
 *
 * axios would otherwise run its default forcedJSONParsing on any body that
 * happens to be valid JSON (regardless of Content-Type), turning the content
 * of a text file such as `{"a":1}` or `"quoted"` into a non-string value.
 * Rendering that non-string in the viewer crashes React.
 */
export async function fetchTextContent(src, client = axios) {
    const response = await client.get(src, {
        responseType: "text",
        transformResponse: [(data) => data],
    });
    return response.data;
}
