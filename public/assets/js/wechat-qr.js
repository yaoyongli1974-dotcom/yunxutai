/* 云叙台 · 微信扫码登录轮询与刷新控制器（CSP 合规，无内联脚本） */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var box = document.querySelector('[data-wechat-qr-box]');
        if (!box) return;

        var qrImgEl = box.querySelector('[data-qr-svg]');
        var statusEl = box.querySelector('[data-qr-status]');
        var countdownEl = box.querySelector('[data-qr-countdown]');
        var refreshBtn = box.querySelector('[data-qr-refresh]');
        var demoBtn = box.querySelector('[data-qr-demo]');

        var statusUrl = box.getAttribute('data-status-url') || '';
        var consumeUrl = box.getAttribute('data-consume-url') || '';
        var createUrl = box.getAttribute('data-create-url') || '';
        var demoUrl = box.getAttribute('data-demo-url') || '';
        var csrfToken = box.getAttribute('data-csrf') || '';
        var nextPath = box.getAttribute('data-next') || '/dashboard';
        var remaining = parseInt(box.getAttribute('data-expires-in') || '180', 10);
        var stopped = false;

        function setStatus(text) {
            if (statusEl) statusEl.textContent = text;
        }

        function setCountdown(secs) {
            if (countdownEl) {
                countdownEl.textContent = secs > 0 ? ('二维码有效期剩余 ' + secs + ' 秒') : '二维码已过期，请点击刷新';
            }
        }

        function consumeLogin() {
            stopped = true;
            setStatus('已在手机确认，正在安全登录…');
            var fd = new FormData();
            fd.append('_token', csrfToken);
            window.fetch(consumeUrl, {
                method: 'POST',
                body: fd,
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data && data.ok && data.redirect) {
                        window.location.assign(data.redirect);
                        return;
                    }
                    stopped = false;
                    setStatus('登录确认失败：' + (data && data.error ? data.error : '请刷新二维码重试'));
                })
                .catch(function () {
                    stopped = false;
                    setStatus('网络异常，请刷新二维码重试。');
                });
        }

        function pollStatus() {
            if (stopped || !statusUrl) return;
            window.fetch(statusUrl, { credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (data) {
                    if (!data) return;
                    if (typeof data.expires_in === 'number') {
                        remaining = data.expires_in;
                        setCountdown(remaining);
                    }
                    if (data.status === 'pending') {
                        setStatus('请使用微信或“云叙台”微信小程序扫码');
                    } else if (data.status === 'scanned') {
                        setStatus('已扫码，请在手机端点击“确认登录”');
                    } else if (data.status === 'confirmed') {
                        consumeLogin();
                    } else if (data.status === 'cancelled') {
                        stopped = true;
                        setStatus('手机端已取消本次登录，请刷新二维码。');
                        if (refreshBtn) refreshBtn.hidden = false;
                    } else if (data.status === 'expired' || data.status === 'consumed') {
                        stopped = true;
                        setStatus('二维码已失效，请刷新后重新扫描。');
                        if (refreshBtn) refreshBtn.hidden = false;
                    }
                })
                .catch(function () {});
        }

        function refreshQr() {
            if (!createUrl) return;
            var fd = new FormData();
            fd.append('_token', csrfToken);
            fd.append('next', nextPath);
            window.fetch(createUrl, {
                method: 'POST',
                body: fd,
                credentials: 'same-origin'
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!data || !data.ok) return;
                    statusUrl = data.status_url;
                    consumeUrl = data.consume_url;
                    demoUrl = data.demo_url;
                    remaining = data.expires_in || 180;
                    stopped = false;
                    if (qrImgEl && data.qr_svg) {
                        qrImgEl.innerHTML = data.qr_svg;
                    }
                    if (refreshBtn) refreshBtn.hidden = true;
                    setCountdown(remaining);
                    setStatus('二维码已刷新，请使用微信扫码');
                })
                .catch(function () {});
        }

        if (refreshBtn) {
            refreshBtn.addEventListener('click', refreshQr);
        }

        if (demoBtn) {
            demoBtn.addEventListener('click', function () {
                if (!demoUrl) return;
                demoBtn.disabled = true;
                var fd = new FormData();
                fd.append('_token', csrfToken);
                window.fetch(demoUrl, {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin'
                })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (data && data.ok) {
                            consumeLogin();
                        } else {
                            demoBtn.disabled = false;
                        }
                    })
                    .catch(function () { demoBtn.disabled = false; });
            });
        }

        window.setInterval(function () {
            if (!stopped && remaining > 0) {
                remaining -= 1;
                setCountdown(remaining);
            }
        }, 1000);

        window.setInterval(pollStatus, 2000);
    });
})();
