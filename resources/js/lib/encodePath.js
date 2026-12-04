// Folder and file names may hold characters that mean something in a URL
// ("#", "?", "%"). Encodes each segment of a decoded path so a link built from
// it leads to that exact path.
export function encodePath(path) {
    return path.split("/").map(encodeURIComponent).join("/");
}
