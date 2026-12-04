import { useEffect, useRef } from "react";
import { router, usePage } from "@inertiajs/react";
import { staysOnPage } from "@/lib/uploadStatus.js";
import { guardHistory } from "@/lib/historyGuard.js";

export const DISCARD_CONFIRM = "Discard changes? File has been edited.";

// Unsaved edits live only in the page: ask before anything replaces or unloads
// it. dirtyRef.current is true while there are edits that were never saved.
const useUnsavedChangesGuard = (dirtyRef) => {
    const pageRef = useRef(null);
    pageRef.current = usePage();

    useEffect(() => {
        const mayLeave = () => {
            if (!dirtyRef.current) return true;
            if (!window.confirm(DISCARD_CONFIRM)) return false;
            dirtyRef.current = false;
            return true;
        };

        // Reload, closing the tab, leaving the app: the browser asks.
        const onBeforeUnload = (event) => {
            if (!dirtyRef.current) return;
            event.preventDefault();
            event.returnValue = true;
        };

        // Back/Forward: the browser has already moved in the history, so
        // staying means putting this page's entry back.
        const removeHistoryGuard = guardHistory(() => {
            if (mayLeave()) return true;
            window.history.pushState(pageRef.current, "", pageRef.current.url);
            return false;
        });

        window.addEventListener("beforeunload", onBeforeUnload);
        const removeVisitGuard = router.on("before", (event) => {
            if (event.defaultPrevented || staysOnPage(event.detail.visit)) {
                return undefined;
            }
            return mayLeave() ? undefined : false;
        });

        return () => {
            window.removeEventListener("beforeunload", onBeforeUnload);
            removeHistoryGuard();
            removeVisitGuard();
        };
    }, []);
};

export default useUnsavedChangesGuard;
