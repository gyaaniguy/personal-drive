import { useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { shouldBlockVisit, UPLOAD_LEAVE_CONFIRM } from "@/lib/uploadStatus.js";

const STORAGE_KEY = "personal-drive-uploads";

// Identifies this tab; only the tab that started an upload can cancel it.
const TAB_ID = crypto.randomUUID();

const readQueue = () => JSON.parse(localStorage.getItem(STORAGE_KEY) || "[]");

const getName = (files) => {
    if (files.length !== 1) return `${files.length} files`;

    return files[0].webkitRelativePath?.split("/")[0] || files[0].name;
};

const useUploadQueue = () => {
    const queueRef = useRef(readQueue());
    const doneRef = useRef(null);
    const cancelTokensRef = useRef(new Map());
    const cancelledIdsRef = useRef(new Set());
    const activeRef = useRef(false);
    const [items, setItems] = useState(queueRef.current);

    const save = (nextItems) => {
        queueRef.current = nextItems;
        localStorage.setItem(
            STORAGE_KEY,
            JSON.stringify(nextItems, (key, value) =>
                key === "progress" ? undefined : value,
            ),
        );
        setItems(nextItems);
    };

    const update = (id, changes) => {
        save(
            queueRef.current.map((item) =>
                item.id === id ? { ...item, ...changes } : item,
            ),
        );
    };

    const remove = (id) => {
        save(queueRef.current.filter((item) => item.id !== id));
    };

    const finish = () => {
        doneRef.current?.();
    };

    const add = (files, upload) => {
        const item = {
            id: crypto.randomUUID(),
            name: getName(files),
            status: "queued",
            owner: TAB_ID,
        };

        save([...queueRef.current, item]);

        void navigator.locks
            .request(
                "personal-drive-upload",
                () =>
                    new Promise((done) => {
                        if (cancelledIdsRef.current.has(item.id)) {
                            done();
                            return;
                        }

                        doneRef.current = done;
                        activeRef.current = true;
                        update(item.id, { status: "uploading" });

                        const onProgress = (progress) => {
                            if (progress.percentage == null) return;

                            update(item.id, {
                                progress: Math.round(progress.percentage),
                                status:
                                    progress.percentage >= 100
                                        ? "processing"
                                        : "uploading",
                            });
                        };
                        const onCancelToken = (token) => {
                            cancelTokensRef.current.set(item.id, token);
                        };

                        upload(files, onProgress, onCancelToken);
                    }),
            )
            .finally(() => {
                activeRef.current = false;
                doneRef.current = null;
                cancelTokensRef.current.delete(item.id);
                cancelledIdsRef.current.delete(item.id);
                remove(item.id);
            });
    };

    const canCancel = (item) =>
        item.owner === TAB_ID &&
        (item.status === "queued" || item.status === "uploading");

    const cancel = (id) => {
        const item = queueRef.current.find((entry) => entry.id === id);
        if (!item || !canCancel(item)) return;

        if (item.status === "queued") {
            cancelledIdsRef.current.add(id);
            remove(id);
            return;
        }

        cancelTokensRef.current.get(id)?.cancel();
    };

    useEffect(() => {
        void navigator.locks.query().then(({ held }) => {
            if (held.some((lock) => lock.name === "personal-drive-upload")) {
                return;
            }

            save([]);
        });
    }, []);

    useEffect(() => {
        const sync = (event) => {
            if (event.key !== STORAGE_KEY) return;

            queueRef.current = readQueue();
            setItems(queueRef.current);
        };

        window.addEventListener("storage", sync);

        return () => window.removeEventListener("storage", sync);
    }, []);

    // Cancels this tab's uploads: the request in flight is aborted and the
    // queued ones never start.
    const cancelOwnUploads = () => {
        queueRef.current
            .filter((item) => item.owner === TAB_ID)
            .forEach((item) => {
                cancelledIdsRef.current.add(item.id);
                cancelTokensRef.current.get(item.id)?.cancel();
            });
    };

    // Keep an in-flight upload attached to this page: ask before a visit that
    // would replace the page, and cancel the upload when the user leaves.
    useEffect(() => {
        const confirmLeave = () => {
            const leaves = window.confirm(UPLOAD_LEAVE_CONFIRM);
            if (leaves) cancelOwnUploads();
            return leaves;
        };

        return router.on("before", (event) =>
            shouldBlockVisit({
                uploadActive: activeRef.current,
                visit: event.detail.visit,
                confirmLeave,
            })
                ? false
                : undefined,
        );
    }, []);

    return { add, cancel, canCancel, finish, items };
};

export default useUploadQueue;
