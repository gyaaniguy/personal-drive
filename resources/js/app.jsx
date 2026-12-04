import "../css/app.css";
import "./bootstrap";

import { createInertiaApp } from "@inertiajs/react";
import { resolvePageComponent } from "laravel-vite-plugin/inertia-helpers";
import { createRoot } from "react-dom/client";
import { BrowserRouter } from "react-router-dom";
import { CutFilesProvider } from "./Contexts/CutFilesContext";
import { installHistoryGuard } from "./lib/historyGuard.js";

const appName = import.meta.env.VITE_APP_NAME || "Laravel";

installHistoryGuard();

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.jsx`,
            import.meta.glob("./Pages/**/*.jsx"),
        ),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(
            <BrowserRouter>
                <CutFilesProvider>
                    <App {...props} />
                </CutFilesProvider>
            </BrowserRouter>,
        );
    },
    progress: {
        color: "#22BFFA",
        showSpinner: true,
    },
});
