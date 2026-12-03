import { fetchFileUrl } from "@/lib/fetchFileUrl.js";

const HtmlViewer = ({ id, slug, version }) => {
    const src = fetchFileUrl(id, slug, version);
    return (
        <iframe
            className="h-[90vh] w-[80vw] object-contain"
            src={src}
            title="HTML Content"
            frameBorder="0"
            sandbox=""
        />
    );
};

export default HtmlViewer;
