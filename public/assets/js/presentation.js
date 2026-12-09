/* 云叙台 · 追思会大屏投屏、展馆全屏自动轮播与 Web Audio 舒缓轻音乐 */
(function () {
    'use strict';

    // 基于五声调式柔和正弦和弦的本地零依赖氛围轻音乐
    function createAmbientPlayer() {
        var AudioCtx = window.AudioContext || window.webkitAudioContext;
        var ctx = null;
        var gainNode = null;
        var timer = null;
        var playing = false;
        var notes = [261.63, 293.66, 329.63, 392.00, 440.00, 523.25];
        var step = 0;

        function playNote() {
            if (!ctx || !gainNode || !playing) return;
            var now = ctx.currentTime;
            var osc = ctx.createOscillator();
            var env = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(notes[step % notes.length], now);
            step += 1;
            env.gain.setValueAtTime(0.0001, now);
            env.gain.linearRampToValueAtTime(0.08, now + 1.2);
            env.gain.exponentialRampToValueAtTime(0.0001, now + 4.4);
            osc.connect(env);
            env.connect(gainNode);
            osc.start(now);
            osc.stop(now + 4.6);
        }

        return {
            isSupported: function () { return !!AudioCtx; },
            isPlaying: function () { return playing; },
            start: function () {
                if (!AudioCtx || playing) return false;
                if (!ctx) {
                    ctx = new AudioCtx();
                    gainNode = ctx.createGain();
                    gainNode.gain.setValueAtTime(0.6, ctx.currentTime);
                    gainNode.connect(ctx.destination);
                }
                if (ctx.state === 'suspended') {
                    ctx.resume().catch(function () {});
                }
                playing = true;
                playNote();
                timer = window.setInterval(playNote, 3200);
                return true;
            },
            stop: function () {
                playing = false;
                if (timer) {
                    window.clearInterval(timer);
                    timer = null;
                }
            },
            toggle: function () {
                if (playing) {
                    this.stop();
                    return false;
                }
                return this.start();
            }
        };
    }

    function escapeHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function initBgmButtons(player) {
        document.querySelectorAll('[data-bgm-toggle]').forEach(function (btn) {
            if (!player.isSupported()) {
                btn.hidden = true;
                return;
            }
            btn.addEventListener('click', function () {
                var on = player.toggle();
                document.querySelectorAll('[data-bgm-toggle]').forEach(function (b) {
                    b.setAttribute('aria-pressed', on ? 'true' : 'false');
                    b.textContent = on ? '暂停轻音乐' : '播放舒缓轻音乐';
                });
            });
        });
    }

    function initGatheringScreen(player) {
        var root = document.querySelector('[data-gathering-screen]');
        if (!root) return;

        var feedUrl = root.getAttribute('data-feed-url') || '';
        var intervalSec = Math.max(3, parseInt(root.getAttribute('data-interval') || '8', 10));
        var imgEl = root.querySelector('[data-slide-img]');
        var capEl = root.querySelector('[data-slide-caption]');
        var countEl = root.querySelector('[data-entry-count]');
        var feedListEl = root.querySelector('[data-entry-list]');
        var fsBtn = root.querySelector('[data-fullscreen-btn]');

        var photos = [];
        try {
            photos = JSON.parse(root.getAttribute('data-photos') || '[]') || [];
        } catch (e) { photos = []; }
        var idx = 0;

        function showSlide() {
            if (!photos.length || !imgEl) return;
            var item = photos[idx % photos.length];
            imgEl.src = item.url;
            imgEl.alt = item.caption || '纪念影像';
            if (capEl) capEl.textContent = item.caption || '';
            idx = (idx + 1) % photos.length;
        }
        if (photos.length > 1) {
            window.setInterval(showSlide, intervalSec * 1000);
        }

        if (fsBtn && root.requestFullscreen) {
            fsBtn.addEventListener('click', function () {
                if (!document.fullscreenElement) {
                    document.documentElement.requestFullscreen().catch(function () {});
                } else {
                    document.exitFullscreen().catch(function () {});
                }
            });
        }

        if (feedUrl) {
            window.setInterval(function () {
                window.fetch(feedUrl, { credentials: 'same-origin' })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (data) {
                        if (!data) return;
                        if (countEl && typeof data.entry_count === 'number') {
                            countEl.textContent = String(data.entry_count);
                        }
                        if (Array.isArray(data.photos) && data.photos.length) {
                            photos = data.photos;
                        }
                        if (feedListEl && Array.isArray(data.entries)) {
                            feedListEl.innerHTML = data.entries.slice(0, 12).map(function (entry) {
                                var rel = entry.relation ? '（' + escapeHtml(entry.relation) + '）' : '';
                                var eulogy = entry.eulogy ? '<p class="screen-entry__body">' + escapeHtml(entry.eulogy) + '</p>' : '';
                                return '<article class="screen-entry"><p class="screen-entry__head"><strong>'
                                    + escapeHtml(entry.attendee_name) + rel + '</strong><span>'
                                    + escapeHtml(entry.tribute_label) + '</span></p>' + eulogy + '</article>';
                            }).join('');
                        }
                    })
                    .catch(function () {});
            }, 10000);
        }

        window.addEventListener('beforeunload', function () {
            player.stop();
        });
    }

    function initExhibitionSlideshow(player) {
        var trigger = document.querySelector('[data-exhibition-slideshow-btn]');
        var modal = document.querySelector('[data-exhibition-slideshow]');
        if (!trigger || !modal) return;

        var slides = [];
        try {
            slides = JSON.parse(modal.getAttribute('data-slides') || '[]') || [];
        } catch (e) { slides = []; }
        if (!slides.length) {
            trigger.disabled = true;
            return;
        }

        var titleEl = modal.querySelector('[data-exh-slide-title]');
        var subEl = modal.querySelector('[data-exh-slide-sub]');
        var bodyEl = modal.querySelector('[data-exh-slide-body]');
        var pageEl = modal.querySelector('[data-exh-slide-page]');
        var prevBtn = modal.querySelector('[data-exh-prev]');
        var nextBtn = modal.querySelector('[data-exh-next]');
        var closeBtn = modal.querySelector('[data-exh-close]');
        var autoBtn = modal.querySelector('[data-exh-autoplay]');
        var current = 0;
        var timer = null;
        var autoplay = true;

        function renderSlide(index) {
            current = (index + slides.length) % slides.length;
            var s = slides[current];
            if (titleEl) titleEl.textContent = s.title || '';
            if (subEl) subEl.textContent = s.subtitle || '';
            if (bodyEl) bodyEl.textContent = s.body || '';
            if (pageEl) pageEl.textContent = (current + 1) + ' / ' + slides.length;
        }

        function stopTimer() {
            if (timer) {
                window.clearInterval(timer);
                timer = null;
            }
        }

        function startTimer() {
            stopTimer();
            if (autoplay && slides.length > 1) {
                timer = window.setInterval(function () { renderSlide(current + 1); }, 8000);
            }
        }

        trigger.addEventListener('click', function () {
            modal.hidden = false;
            renderSlide(0);
            startTimer();
        });
        if (closeBtn) {
            closeBtn.addEventListener('click', function () {
                modal.hidden = true;
                stopTimer();
                player.stop();
            });
        }
        if (prevBtn) {
            prevBtn.addEventListener('click', function () {
                renderSlide(current - 1);
                startTimer();
            });
        }
        if (nextBtn) {
            nextBtn.addEventListener('click', function () {
                renderSlide(current + 1);
                startTimer();
            });
        }
        if (autoBtn) {
            autoBtn.addEventListener('click', function () {
                autoplay = !autoplay;
                autoBtn.textContent = autoplay ? '暂停轮播' : '自动轮播';
                startTimer();
            });
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        var player = createAmbientPlayer();
        initBgmButtons(player);
        initGatheringScreen(player);
        initExhibitionSlideshow(player);
    });
})();
