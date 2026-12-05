import "../css/app.css";
import "./bootstrap";

import { createInertiaApp } from "@inertiajs/react";
import { resolvePageComponent } from "laravel-vite-plugin/inertia-helpers";
import { createRoot } from "react-dom/client";
import { BrowserRouter } from "react-router-dom";
import InsecureAddressNotice from "./Components/InsecureAddressNotice";
import { CutFilesProvider } from "./Contexts/CutFilesContext";
import { installHistoryGuard } from "./lib/historyGuard.js";

const appName = import.meta.env.VITE_APP_NAME || "Laravel";

function startApp() {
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
}

// The drive needs browser features (crypto.randomUUID, Web Locks) that exist
// only on HTTPS and on localhost. Elsewhere its pages fail to load and stay
// blank, so the app says why instead of starting.
if (window.isSecureContext === false) {
    createRoot(document.getElementById("app")).render(
        <InsecureAddressNotice />,
    );
} else {
    startApp();
}
