import { useEffect, useRef } from "react";

// Tells work that outlives a render (an upload) whether its component is still
// on the page.
const useIsMounted = () => {
    const isMounted = useRef(false);

    useEffect(() => {
        isMounted.current = true;

        return () => {
            isMounted.current = false;
        };
    }, []);

    return isMounted;
};

export default useIsMounted;
