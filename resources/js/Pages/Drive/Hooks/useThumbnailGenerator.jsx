import { router } from "@inertiajs/react";
import { startThumbnailGeneration } from "@/lib/thumbnailGenerator.js";

const useThumbnailGenerator = (files, path) => {
    startThumbnailGeneration(files, path, {
        post: (url, data, options) => router.post(url, data, options),
    });
};

export default useThumbnailGenerator;
