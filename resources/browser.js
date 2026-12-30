(function () {
    try {
        var tag = document.currentScript;
        if (!tag || !window.PerformanceObserver || !navigator.sendBeacon) return;

        var data = { p: tag.dataset.p, s: tag.dataset.s, cls: 0, inp: 0, calls: [] };
        var sent = false;

        var watch = function (type, options, each) {
            try {
                new PerformanceObserver(function (list) {
                    list.getEntries().forEach(each);
                }).observe(Object.assign({ type: type, buffered: true }, options));
            } catch (e) {}
        };

        watch('paint', {}, function (e) {
            if (e.name === 'first-contentful-paint') data.fcp = e.startTime;
        });
        watch('largest-contentful-paint', {}, function (e) {
            data.lcp = e.startTime;
        });
        watch('layout-shift', {}, function (e) {
            if (!e.hadRecentInput) data.cls += e.value;
        });
        watch('event', { durationThreshold: 40 }, function (e) {
            if (e.interactionId) data.inp = Math.max(data.inp, e.duration);
        });
        watch('resource', {}, function (e) {
            if ((e.initiatorType !== 'fetch' && e.initiatorType !== 'xmlhttprequest') || e.duration < 300 || data.calls.length >= 20) return;
            var url = new URL(e.name);
            var path = url.pathname.split('/').map(function (part) {
                return /\d/.test(part) || part.length > 30 ? '*' : part;
            });
            data.calls.push([url.origin === location.origin ? path.join('/') : url.hostname, Math.round(e.duration)]);
        });

        var send = function () {
            if (sent) return;
            sent = true;
            var nav = performance.getEntriesByType('navigation')[0];
            if (nav) {
                data.ttfb = nav.responseStart;
                data.load = nav.loadEventEnd;
            }
            data.m = matchMedia('(pointer: coarse)').matches ? 1 : 0;
            navigator.sendBeacon(tag.src.split('?')[0], JSON.stringify(data));
        };

        addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'hidden') send();
        });
        addEventListener('pagehide', send);
    } catch (e) {}
})();
