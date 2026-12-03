import { fetchFileUrl } from "@/lib/fetchFileUrl.js";

const ImageViewer = ({ id, slug, version }) => {
    const src = fetchFileUrl(id, slug, version);
    return (
        <img
            key={src}
            className="max-h-screen  object-contain"
            src={src} // Dynamically load the file
            alt="Selected File"
        />
    );
};

export default ImageViewer;
