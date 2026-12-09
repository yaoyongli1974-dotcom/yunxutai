/* 云叙台 · 最小的渐进增强脚本
   - data-confirm：危险操作确认
   - data-toggle：展开收起
   - data-copy：复制链接（降级为全选）
   逻辑尽量放服务端，JS 仅做增强，禁用样式不影响可用性。 */

(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        // 危险操作确认
        document.querySelectorAll('form[data-confirm]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                var message = form.getAttribute('data-confirm');
                if (message && !window.confirm(message)) {
                    event.preventDefault();
                }
            });
        });

        // 折叠区域
        document.querySelectorAll('[data-toggle]').forEach(function (button) {
            button.addEventListener('click', function () {
                var target = document.querySelector(button.getAttribute('data-toggle'));
                if (target) {
                    target.hidden = !target.hidden;
                    button.setAttribute('aria-expanded', String(!target.hidden));
                }
            });
        });

        // 新手引导：跳过状态仅存在浏览器本地，不影响账号/数据逻辑
        document.querySelectorAll('[data-onboarding][data-onboarding-key]').forEach(function (panel) {
            var key = panel.getAttribute('data-onboarding-key') || '';
            try {
                if (key && window.localStorage.getItem(key) === '1') {
                    panel.hidden = true;
                }
            } catch (e) { /* 隐私模式下忽略 */ }
        });
        document.querySelectorAll('[data-onboarding-dismiss]').forEach(function (button) {
            button.addEventListener('click', function () {
                var panel = button.closest('[data-onboarding]');
                if (!panel) { return; }
                panel.hidden = true;
                var key = panel.getAttribute('data-onboarding-key') || '';
                if (key) {
                    try { window.localStorage.setItem(key, '1'); } catch (e) { /* 忽略 */ }
                }
            });
        });

        // 复制链接
        document.querySelectorAll('[data-copy]').forEach(function (button) {
            button.addEventListener('click', function () {
                var text = button.getAttribute('data-copy') || '';
                if (!text) { return; }
                var done = function () {
                    var old = button.textContent;
                    button.textContent = '已复制';
                    button.setAttribute('aria-live', 'polite');
                    window.setTimeout(function () { button.textContent = old; }, 2000);
                };
                if (navigator.clipboard && window.isSecurePage !== false) {
                    navigator.clipboard.writeText(text).then(done, function () { fallback(); });
                } else {
                    fallback();
                }
                function fallback() {
                    var input = document.querySelector('[data-copy-target]');
                    if (!input) { return; }
                    input.focus();
                    input.select();
                    try { document.execCommand('copy'); done(); } catch (e) { /* 忽略 */ }
                }
            });
        });

        // 打印海报与纪念册（遵守 CSP script-src 'self'，不使用内联 onclick）
        document.querySelectorAll('[data-print-trigger]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                window.print();
            });
        });

        // 适老化大字模式（持久化到 localStorage）
        var elderKey = 'yxt_elder_mode';
        var applyElder = function (enabled) {
            document.documentElement.classList.toggle('elder-mode', enabled);
            document.querySelectorAll('[data-elder-toggle]').forEach(function (b) {
                b.setAttribute('aria-pressed', enabled ? 'true' : 'false');
                b.textContent = enabled ? '标准字号' : '大字模式';
            });
        };
        try {
            if (window.localStorage.getItem(elderKey) === '1') {
                applyElder(true);
            }
        } catch (e) { /* 忽略 */ }
        document.querySelectorAll('[data-elder-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var next = !document.documentElement.classList.contains('elder-mode');
                applyElder(next);
                try { window.localStorage.setItem(elderKey, next ? '1' : '0'); } catch (e) { /* 忽略 */ }
            });
        });

        // 浏览器原生语音朗读（Web Speech API，支持生平/纪念文章/年记无障碍收听）
        var synth = window.speechSynthesis || null;
        var activeTtsBtn = null;
        var resetTtsBtn = function (b) {
            if (!b) return;
            b.textContent = b.getAttribute('data-tts-label') || '语音朗读';
            b.setAttribute('aria-pressed', 'false');
        };
        document.querySelectorAll('[data-tts-btn]').forEach(function (btn) {
            if (!synth || typeof window.SpeechSynthesisUtterance !== 'function') {
                btn.hidden = true;
                return;
            }
            btn.setAttribute('data-tts-label', btn.textContent || '语音朗读');
            btn.addEventListener('click', function () {
                var selector = btn.getAttribute('data-tts-target') || '';
                var target = selector ? document.querySelector(selector) : null;
                if (!target) return;
                if (activeTtsBtn === btn && synth.speaking) {
                    synth.cancel();
                    resetTtsBtn(btn);
                    activeTtsBtn = null;
                    return;
                }
                synth.cancel();
                resetTtsBtn(activeTtsBtn);
                var text = (target.textContent || '').replace(/\s+/g, ' ').trim();
                if (!text) return;
                var utter = new window.SpeechSynthesisUtterance(text.slice(0, 6000));
                utter.lang = 'zh-CN';
                utter.rate = 0.95;
                utter.onend = function () { resetTtsBtn(btn); activeTtsBtn = null; };
                utter.onerror = function () { resetTtsBtn(btn); activeTtsBtn = null; };
                activeTtsBtn = btn;
                btn.textContent = '停止朗读';
                btn.setAttribute('aria-pressed', 'true');
                synth.speak(utter);
            });
        });
        window.addEventListener('beforeunload', function () {
            if (synth && synth.speaking) synth.cancel();
        });

        // PWA Service Worker 注册（弱网缓存公开静态资源）
        if ('serviceWorker' in navigator && window.location.protocol !== 'file:') {
            navigator.serviceWorker.register('/sw.js').catch(function () {});
        }
    });
})();
