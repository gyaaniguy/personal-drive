import { router } from "@inertiajs/react";

function useSearchUtil() {
    async function handleSearch(e, searchText) {
        e.preventDefault();
        // A GET: delete and rename redirect back to this address, so it has
        // to bring the same results again.
        router.get("/search-files", { query: searchText });
    }

    return { handleSearch };
}

export default useSearchUtil;
