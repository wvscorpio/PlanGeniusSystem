/**
 * If the login has expired while a page is open, any button that talks to the server
 * (upload, save, delete...) used to fail with a confusing "Unauthorized" or a JSON error.
 * This watches those requests and, when the server says "not logged in", sends the
 * student to the login page with a clear "session expired" message instead.
 *
 * Loaded on every logged-in page through includes/header.php.
 */
(function () {
    if (window.__plangeniusSessionGuard || typeof window.fetch !== 'function') {
        return;
    }
    window.__plangeniusSessionGuard = true;

    const originalFetch = window.fetch.bind(window);
    let redirecting = false;

    function isSameOrigin(input) {
        try {
            const url = new URL(typeof input === 'string' ? input : input.url, window.location.href);
            return url.origin === window.location.origin;
        } catch (e) {
            return false;
        }
    }

    function sessionExpired() {
        if (redirecting) return;
        redirecting = true;
        window.location.href = 'login.php?expired=1';
    }

    window.fetch = function (input, init) {
        return originalFetch(input, init).then(function (response) {
            if (isSameOrigin(input)) {
                // 401 = not logged in; a redirect that ends on login.php = the page bounced us to log in
                const bouncedToLogin = response.redirected && /\/login\.php(\?|$)/.test(response.url);
                if (response.status === 401 || bouncedToLogin) {
                    sessionExpired();
                    // Never settle, so the page doesn't flash an error while it redirects
                    return new Promise(function () {});
                }
            }
            return response;
        });
    };
})();
