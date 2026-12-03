import { useEffect, useRef } from "react";
import { useLocalStorageBool } from "@/Pages/Drive/Hooks/useLocalStorageBool.jsx";
import { fetchFileUrl } from "@/lib/fetchFileUrl.js";

const VideoPlayer = ({ id, slug, version }) => {
    const src = fetchFileUrl(id, slug, version);

    const [videoAutoplay] = useLocalStorageBool("videoAutoplay");

    const videoRef = useRef(null);

    useEffect(() => {
        if (videoRef.current) {
            videoRef.current.autoplay = videoAutoplay;
        }
    }, [videoAutoplay]);

    return (
        <div className="flex justify-center flex-col gap-y-2 ">
            <video
                ref={videoRef}
                key={id}
                controls
                autoPlay={videoAutoplay}
                className="max-w-full rounded-lg shadow-lg max-h-[90vh]"
            >
                <source src={src} type="video/mp4" />
                Your browser does not support the video tag.
            </video>
        </div>
    );
};

export default VideoPlayer;
