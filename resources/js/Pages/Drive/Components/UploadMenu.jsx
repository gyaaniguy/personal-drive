"use client";

import { useEffect, useRef, useState } from "react";
import { router, usePage } from "@inertiajs/react";
import CreateItemModal from "./CreateFolderModal.jsx";
import useThumbnailGenerator from "@/Pages/Drive/Hooks/useThumbnailGenerator.jsx";
import { UploadCloudIcon } from "lucide-react";
import FileDropzone from "@/Pages/Drive/Components/DropZone.jsx";
import ReplaceAbortModal from "@/Pages/Drive/Components/ReplaceAbortModal.jsx";
import PasswordProtectedUploadModal from "@/Pages/Drive/Components/PasswordProtectedUploadModal.jsx";
import UploadQueueDialog from "@/Pages/Drive/Components/UploadQueueDialog.jsx";
import useUploadQueue from "@/Pages/Drive/Hooks/useUploadQueue.jsx";
import useIsMounted from "@/Pages/Drive/Hooks/useIsMounted.jsx";
import DropdownMenu from "@/Pages/Drive/Components/Generic/DropdownMenu.jsx";
import { shouldReleaseUploadLock } from "@/lib/uploadStatus.js";
import { sendUpload } from "@/lib/uploadRequest.js";

const menuItemClass =
    "block w-full rounded px-1 py-2 text-left text-sm hover:bg-gray-600 active:bg-gray-800";

const UploadMenu = ({ path, setStatusMessage, files }) => {
    const [isReplaceAbortModalOpen, setIsReplaceAbortModalOpen] =
        useState(false);
    const [uploadedFiles, setUploadedFiles] = useState([]);
    const uploadQueue = useUploadQueue();
    const page = usePage();
    const isMounted = useIsMounted();

    const fileInputRef = useRef(null);
    const folderInputRef = useRef(null);
    const resetFileFolderInput = () => {
        if (fileInputRef.current) {
            fileInputRef.current.value = ""; // Clears the selected files
        }
        if (folderInputRef.current) {
            folderInputRef.current.value = ""; // Clears the selected files
        }
    };

    const [isModalOpen, setIsModalOpen] = useState(false);
    const [isPwUploadModalOpen, setIsPwUploadModalOpen] = useState(false);
    const isFile = useRef(false);

    // Shows how the upload went and refreshes the folder. Returns true when the
    // replace/abort modal now owns the upload lock.
    function showUploadResult(result, uploaded) {
        resetFileFolderInput();
        setStatusMessage(result.message, result.status);

        if (result.cancelled) return false;

        router.reload({
            only: ["files", "flash"],
            onSuccess: () => setUploadedFiles(uploaded),
        });

        if (result.replaceAbort) {
            setIsReplaceAbortModalOpen(true);
        }

        return result.replaceAbort;
    }

    function uploadForm(selectedFileForUpload) {
        const formData = new FormData();

        selectedFileForUpload.forEach((file) => {
            const fileName =
                file.webkitRelativePath || file.relativePath || file.name;

            formData.append("files[]", file, fileName);
        });

        formData.append("path", path);
        formData.append("fileCount", selectedFileForUpload.length);

        return formData;
    }

    async function uploadFiles(
        selectedFileForUpload,
        onProgress,
        onCancelToken,
    ) {
        const abortController = new AbortController();
        let replacePending = false;

        try {
            setStatusMessage("Uploading...");
            onCancelToken({ cancel: () => abortController.abort() });

            const result = await sendUpload(uploadForm(selectedFileForUpload), {
                page,
                signal: abortController.signal,
                onProgress,
            });
            // A page that is gone (browser back) can show neither the result
            // nor the replace/abort modal.
            replacePending =
                isMounted.current &&
                showUploadResult(result, selectedFileForUpload);
        } finally {
            if (shouldReleaseUploadLock({ replacePending })) {
                uploadQueue.finish();
            }
        }
    }

    const handleUploadButton = async (event) => {
        let filesForUpload = Array.from(event.target.files || []);
        if (!filesForUpload.length) return;
        uploadQueue.add(filesForUpload, uploadFiles);
    };

    async function handleDroppedFiles(files) {
        uploadQueue.add(files, uploadFiles);
    }

    useEffect(() => {
        if (uploadedFiles.length > 0) {
            useThumbnailGenerator(files, path);
        }
    }, [uploadedFiles]);

    // The server replaces the files without building thumbnails; ask for
    // those of the replaced files now.
    function handleReplaceResolved(currentFiles) {
        uploadQueue.finish();
        useThumbnailGenerator(currentFiles, path);
    }

    return (
        <>
            {!isPwUploadModalOpen && (
                <FileDropzone onFilesAccepted={handleDroppedFiles} />
            )}
            {isReplaceAbortModalOpen && (
                <ReplaceAbortModal
                    isReplaceAbortModalOpen={isReplaceAbortModalOpen}
                    setIsReplaceAbortModalOpen={setIsReplaceAbortModalOpen}
                    onResolved={handleReplaceResolved}
                />
            )}
            <UploadQueueDialog
                items={uploadQueue.items}
                canCancel={uploadQueue.canCancel}
                onCancel={uploadQueue.cancel}
            />

            <DropdownMenu
                ariaLabel="New"
                label="New"
                icon={<UploadCloudIcon className="w-4 h-4 inline" />}
                width="w-32"
            >
                {({ close }) => (
                    <div role="menu" aria-orientation="vertical">
                        <button
                            onClick={() => {
                                isFile.current = true;
                                setIsModalOpen(true);
                                close();
                            }}
                            className={menuItemClass}
                            role="menuitem"
                        >
                            Create File
                        </button>
                        <button
                            onClick={() => {
                                isFile.current = false;
                                setIsModalOpen(true);
                                close();
                            }}
                            className={menuItemClass}
                            role="menuitem"
                        >
                            Create Folder
                        </button>
                        <button
                            onClick={() => {
                                fileInputRef.current.click();
                                close();
                            }}
                            className={menuItemClass}
                            role="menuitem"
                        >
                            Upload File
                        </button>
                        <button
                            onClick={() => {
                                folderInputRef.current.click();
                                close();
                            }}
                            className={menuItemClass}
                            role="menuitem"
                        >
                            Upload Folder
                        </button>
                        <button
                            onClick={() => {
                                setIsPwUploadModalOpen(true);
                                close();
                            }}
                            className={menuItemClass}
                            role="menuitem"
                        >
                            Upload Encrypted
                        </button>
                    </div>
                )}
            </DropdownMenu>

            <CreateItemModal
                isModalOpen={isModalOpen}
                setIsModalOpen={setIsModalOpen}
                path={path}
                isFile={isFile}
            />
            <PasswordProtectedUploadModal
                isModalOpen={isPwUploadModalOpen}
                setIsModalOpen={setIsPwUploadModalOpen}
                onUpload={handleDroppedFiles}
                setStatusMessage={setStatusMessage}
            />

            <input
                type="file"
                ref={fileInputRef}
                className="hidden"
                onChange={(e) => handleUploadButton(e)}
                multiple
            />
            <input
                type="file"
                ref={folderInputRef}
                className="hidden"
                onChange={(e) => handleUploadButton(e)}
                webkitdirectory="true"
                directory="true"
            />
        </>
    );
};

export default UploadMenu;
