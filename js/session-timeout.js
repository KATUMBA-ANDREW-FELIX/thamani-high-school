(function () {
    var script = document.currentScript;
    var logoutUrl = script && script.getAttribute('data-logout-url');
    if (!logoutUrl) return;

    var timeout = 5 * 60 * 1000;
    var timer;
    var lastActivity = Date.now();
    var lastHeartbeat = 0;

    function checkIdleTime() {
        var remaining = timeout - (Date.now() - lastActivity);
        if (remaining <= 0) {
            window.location.replace(logoutUrl);
            return;
        }
        clearTimeout(timer);
        timer = window.setTimeout(checkIdleTime, remaining);
    }

    function recordActivity() {
        lastActivity = Date.now();
        checkIdleTime();

        if (Date.now() - lastHeartbeat >= 30000) {
            lastHeartbeat = Date.now();
            fetch('session_heartbeat.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-Session-Heartbeat': '1' }
            }).then(function (response) {
                if (response.status === 401) window.location.replace(logoutUrl);
            }).catch(function (error) {
                console.warn('Unable to refresh the portal session.', error);
            });
        }
    }

    ['click', 'keydown', 'mousemove', 'scroll', 'touchstart'].forEach(function (eventName) {
        document.addEventListener(eventName, recordActivity, { passive: true });
    });
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) checkIdleTime();
    });
    window.addEventListener('focus', checkIdleTime);
    checkIdleTime();
})();
