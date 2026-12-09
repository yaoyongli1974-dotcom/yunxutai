/* 云叙台 · 免登录亲友采访卡片与浏览器语音回忆录制 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.querySelector('[data-collect-form]');
        if (!form) return;

        // 1. 采访问题卡片点选
        var qInput = form.querySelector('input[name="question_prompt"]');
        var contentEl = form.querySelector('textarea[name="content"]');
        var cards = form.querySelectorAll('[data-question-card]');
        cards.forEach(function (card) {
            card.addEventListener('click', function () {
                var q = card.getAttribute('data-question-card') || '';
                cards.forEach(function (c) { c.classList.remove('chip--active'); });
                card.classList.add('chip--active');
                if (qInput) qInput.value = q;
                if (contentEl && !contentEl.value.trim()) {
                    contentEl.placeholder = '围绕「' + q + '」写下您的回忆，或直接按下方按钮口述录音…';
                }
            });
        });

        // 2. 语音录制（不支持 MediaRecorder 时平滑降级为本地文件选择）
        var voiceBox = form.querySelector('[data-collect-voice]');
        if (!voiceBox) return;
        var startBtn = voiceBox.querySelector('[data-voice-start]');
        var stopBtn = voiceBox.querySelector('[data-voice-stop]');
        var clearBtn = voiceBox.querySelector('[data-voice-clear]');
        var statusEl = voiceBox.querySelector('[data-voice-status]');
        var previewEl = voiceBox.querySelector('[data-voice-preview]');
        var fileInput = voiceBox.querySelector('input[type="file"][name="audio"]');
        var durInput = voiceBox.querySelector('input[name="audio_duration_sec"]');

        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function' || typeof window.MediaRecorder !== 'function') {
            if (startBtn) startBtn.hidden = true;
            if (stopBtn) stopBtn.hidden = true;
            if (statusEl) statusEl.textContent = '当前浏览器不支持直接录音，您也可以直接选择手机录好的语音文件（MP3 / M4A / WAV）。';
            return;
        }

        var recorder = null;
        var stream = null;
        var chunks = [];
        var startedAt = 0;
        var timer = null;

        function setStatus(text) {
            if (statusEl) statusEl.textContent = text;
        }

        function stopStream() {
            if (stream) {
                stream.getTracks().forEach(function (t) { t.stop(); });
                stream = null;
            }
            if (timer) {
                window.clearInterval(timer);
                timer = null;
            }
        }

        if (startBtn) {
            startBtn.addEventListener('click', function () {
                navigator.mediaDevices.getUserMedia({ audio: true })
                    .then(function (s) {
                        stream = s;
                        chunks = [];
                        recorder = new window.MediaRecorder(s);
                        startedAt = Date.now();
                        recorder.ondataavailable = function (ev) {
                            if (ev.data && ev.data.size > 0) chunks.push(ev.data);
                        };
                        recorder.onstop = function () {
                            stopStream();
                            var secs = Math.max(1, Math.round((Date.now() - startedAt) / 1000));
                            var mime = recorder.mimeType || 'audio/webm';
                            var ext = mime.indexOf('ogg') !== -1 ? 'ogg' : (mime.indexOf('mp4') !== -1 ? 'm4a' : 'webm');
                            var blob = new Blob(chunks, { type: mime });
                            if (typeof window.DataTransfer === 'function' && fileInput) {
                                var dt = new window.DataTransfer();
                                dt.items.add(new File([blob], 'memory-' + secs + 's.' + ext, { type: mime }));
                                fileInput.files = dt.files;
                            }
                            if (durInput) durInput.value = String(secs);
                            if (previewEl) {
                                previewEl.src = URL.createObjectURL(blob);
                                previewEl.hidden = false;
                            }
                            if (clearBtn) clearBtn.hidden = false;
                            if (startBtn) startBtn.disabled = false;
                            if (stopBtn) stopBtn.hidden = true;
                            setStatus('已完成录制（' + secs + ' 秒），随表单一起提交即可。');
                        };
                        recorder.start();
                        startBtn.disabled = true;
                        if (stopBtn) stopBtn.hidden = false;
                        timer = window.setInterval(function () {
                            var sElapsed = Math.floor((Date.now() - startedAt) / 1000);
                            setStatus('正在录音… ' + sElapsed + ' 秒（最长建议 3 分钟）');
                        }, 500);
                    })
                    .catch(function () {
                        setStatus('无法访问麦克风，请检查浏览器权限或改用下方文件选择。');
                    });
            });
        }

        if (stopBtn) {
            stopBtn.addEventListener('click', function () {
                if (recorder && recorder.state !== 'inactive') {
                    recorder.stop();
                }
            });
        }

        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                if (fileInput) fileInput.value = '';
                if (durInput) durInput.value = '0';
                if (previewEl) {
                    previewEl.removeAttribute('src');
                    previewEl.hidden = true;
                }
                clearBtn.hidden = true;
                setStatus('已清除当前录音，可重新录制。');
            });
        }
    });
})();
