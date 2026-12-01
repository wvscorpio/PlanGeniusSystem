/**
 * Jump to one assignment/exam card: open its course folder, scroll to it and highlight it.
 *
 * Used by assignments.php and exam.php:
 *   - Open the page with ?focus=<id>  (notifications use this)
 *   - After saving, call reloadAndFocus(id) instead of location.reload()
 *
 * Relies on each page's own resetAllFilters() and selectCourseFolder(slug).
 */
(function () {
    const params = new URLSearchParams(window.location.search);
    const focusId = params.get('focus');

    // Don't let the browser restore the old scroll position when we are about to jump to an item
    if (focusId && 'scrollRestoration' in history) {
        history.scrollRestoration = 'manual';
    }

    /**
     * Reload the page and show the given item (pass nothing to just reload at the top).
     * options.openEdit = true also opens that item's edit form after the jump.
     */
    window.reloadAndFocus = function (id, options) {
        const url = new URL(window.location.href);
        url.searchParams.delete('filter');
        url.searchParams.delete('focus');
        url.searchParams.delete('edit');
        if (id) {
            url.searchParams.set('focus', String(id));
            if (options && options.openEdit) {
                url.searchParams.set('edit', '1');
            }
        }
        window.location.href = url.toString();
    };

    /** Open the folder that holds the card, scroll to it and highlight it. Returns false if not found. */
    window.focusOnItem = function (elementId) {
        const card = document.getElementById(elementId);
        if (!card) {
            return false;
        }

        // Clear filters so the card cannot be hidden by a status/priority/search filter
        if (typeof resetAllFilters === 'function') {
            resetAllFilters();
        }

        const drawer = card.closest('.folder-items-drawer');
        if (drawer && typeof selectCourseFolder === 'function') {
            selectCourseFolder(drawer.dataset.folderSlug);
        }
        card.style.display = 'block';

        // Wait for the folder to open before scrolling, so the position is correct
        setTimeout(function () {
            card.scrollIntoView({ behavior: 'smooth', block: 'center' });
            card.classList.add('pg-focus-highlight');
            setTimeout(function () {
                card.classList.remove('pg-focus-highlight');
            }, 2600);
        }, 200);

        return true;
    };

    /** Called once on page load. prefix is "assignment-" or "exam-". Returns true if it jumped. */
    window.focusFromUrl = function (prefix) {
        if (!focusId || !/^\d+$/.test(focusId)) {
            return false;
        }

        // Remove ?focus / ?edit from the address bar so a manual refresh doesn't jump again
        const url = new URL(window.location.href);
        url.searchParams.delete('focus');
        url.searchParams.delete('edit');
        history.replaceState(null, '', url.toString());

        return window.focusOnItem(prefix + focusId);
    };

    // Highlight style (kept here so both pages share it)
    const style = document.createElement('style');
    style.textContent =
        '.pg-focus-highlight{outline:3px solid #6366f1;outline-offset:3px;border-radius:12px;' +
        'box-shadow:0 0 0 8px rgba(99,102,241,.18);transition:outline-color .4s,box-shadow .4s;}';
    document.head.appendChild(style);
})();
