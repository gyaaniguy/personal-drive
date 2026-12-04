// Lets a page veto the browser's Back/Forward.
//
// Inertia swaps the page on "popstate" without firing its "before" event, and
// Chrome runs the listeners on window in the order they were added. So the
// veto has to listen before Inertia's router starts: app.jsx installs it.

const guards = new Set();

export function installHistoryGuard() {
    window.addEventListener(
        "popstate",
        (event) => {
            if (![...guards].every((allows) => allows())) {
                event.stopImmediatePropagation();
            }
        },
        true,
    );
}

// allows() returns false to keep the page. Returns the function that removes
// the guard again.
export function guardHistory(allows) {
    guards.add(allows);
    return () => guards.delete(allows);
}
