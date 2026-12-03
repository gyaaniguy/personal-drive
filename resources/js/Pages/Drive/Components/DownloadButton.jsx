import { useState } from "react";
import { DownloadIcon } from "lucide-react";
import Button from "./Generic/Button.jsx";
import NProgress from "nprogress";
import { parseDownloadFilename } from "../../../lib/parseDownloadFilename.js";

const DownloadButton = ({
    setSelectedFiles,
    selectedFiles,
    classes,
    setStatusMessage,
    setSelectAllToggle,
    slug,
    setAlertStatus,
    ...props
}) => {
    const [isDownloading, setIsDownloading] = useState(false);
    function generateAndClickDownloadLink(response) {
        // Create blob link to download
        const blob = new Blob([response.data], {
            type: response.headers["content-type"],
        });
        const url = window.URL.createObjectURL(blob);
        // Create temporary link and trigger download
        const link = document.createElement("a");
        link.href = url;
        // Try to get filename from response headers
        const contentDisposition = response.headers["content-disposition"];
        const fileName = parseDownloadFilename(contentDisposition);
        link.setAttribute("download", fileName);
        document.body.appendChild(link);
        link.click();
        // Cleanup
        link.parentNode.removeChild(link);
        window.URL.revokeObjectURL(url);
    }

    const handleDownload = async (e) => {
        e.stopPropagation();
        setIsDownloading(true);
        NProgress.start();

        try {
            setStatusMessage("Downloading...");
            setAlertStatus(true);
            const formData = {
                fileList: Array.from(selectedFiles),
            };

            if (slug) {
                formData.slug = slug;
            }

            const response = await axios({
                url: "/download-files",
                method: "POST",
                responseType: "blob",
                data: formData,
                onDownloadProgress: (event) => {
                    if (!event.total) return;
                    NProgress.set(event.loaded / event.total);
                },
            });

            setStatusMessage("");
            const contentType = response.headers["content-type"];

            if (contentType === "application/json") {
                const jsonResponse = JSON.parse(await response.data.text());

                if (!jsonResponse.status && !jsonResponse.message) {
                    generateAndClickDownloadLink(response);
                }

                if (!jsonResponse.status && jsonResponse.message) {
                    setAlertStatus(jsonResponse.status);
                    setStatusMessage("Download failed " + jsonResponse.message);
                }
            } else {
                generateAndClickDownloadLink(response);
            }
        } catch {
            setAlertStatus(false);
            setStatusMessage("Download failed");
        } finally {
            NProgress.done();
            setIsDownloading(false);
            setSelectedFiles?.(new Set());
            setSelectAllToggle?.(false);
        }
    };
    return (
        <Button
            size="selected"
            classes={`border border-green-800 text-green-200 hover:bg-green-950 active:bg-gray-900 ${classes} ${isDownloading ? "cursor-not-allowed" : ""}`}
            {...props}
            aria-label={props["aria-label"] ?? "Download selected files"}
            title={props.title ?? "Download selected files"}
            disabled={isDownloading}
            onClick={handleDownload}
        >
            {isDownloading ? (
                <div className="w-5 h-5 border-t-2 border-blue-300 border-solid rounded-full animate-spin"></div>
            ) : (
                <>
                    <DownloadIcon className="text-center text-green-500  w-4 h-4" />{" "}
                    {!classes && (
                        <span className="hidden lg:inline">Download</span>
                    )}
                </>
            )}
        </Button>
    );
};

export default DownloadButton;
