(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-voice-recorder]').forEach(function (box) {
            var startBtn = box.querySelector('[data-rec-start]');
            var stopBtn = box.querySelector('[data-rec-stop]');
            var statusEl = box.querySelector('[data-rec-status]');
            var previewEl = box.querySelector('[data-rec-preview]');
            var fileInput = box.querySelector('input[type="file"][name="audio"]');
            var durationInput = box.querySelector('input[name="duration_sec"]');

            if (!startBtn || !stopBtn || !fileInput) {
                return;
            }
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || typeof window.MediaRecorder === 'undefined') {
                if (statusEl) {
                    statusEl.textContent = '当前浏览器不支持网页直录，请直接选择本地录音文件上传。';
                }
                startBtn.disabled = true;
                return;
            }

            var recorder = null;
            var chunks = [];
            var stream = null;
            var startedAt = 0;

            startBtn.addEventListener('click', function () {
                navigator.mediaDevices.getUserMedia({ audio: true }).then(function (mediaStream) {
                    stream = mediaStream;
                    chunks = [];
                    startedAt = Date.now();
                    var mime = MediaRecorder.isTypeSupported('audio/webm') ? 'audio/webm' : '';
                    recorder = mime ? new MediaRecorder(mediaStream, { mimeType: mime }) : new MediaRecorder(mediaStream);
                    recorder.ondataavailable = function (e) {
                        if (e.data && e.data.size > 0) {
                            chunks.push(e.data);
                        }
                    };
                    recorder.onstop = function () {
                        var elapsed = Math.max(1, Math.round((Date.now() - startedAt) / 1000));
                        if (durationInput) {
                            durationInput.value = String(elapsed);
                        }
                        var blob = new Blob(chunks, { type: recorder.mimeType || 'audio/webm' });
                        var ext = (blob.type.indexOf('ogg') !== -1) ? 'ogg' : 'webm';
                        if (typeof DataTransfer !== 'undefined') {
                            var dt = new DataTransfer();
                            dt.items.add(new File([blob], 'voice-note.' + ext, { type: blob.type || 'audio/webm' }));
                            fileInput.files = dt.files;
                        }
                        if (previewEl) {
                            previewEl.src = URL.createObjectURL(blob);
                            previewEl.hidden = false;
                        }
                        if (statusEl) {
                            statusEl.textContent = '已录制 ' + elapsed + ' 秒，点击「保存语音附注」即可归档。';
                        }
                        if (stream) {
                            stream.getTracks().forEach(function (t) { t.stop(); });
                            stream = null;
                        }
                    };
                    recorder.start();
                    startBtn.disabled = true;
                    stopBtn.disabled = false;
                    if (statusEl) {
                        statusEl.textContent = '正在录音，请对着麦克风讲述老照片背后的故事……';
                    }
                }).catch(function () {
                    if (statusEl) {
                        statusEl.textContent = '未能获取麦克风权限，你仍可直接选择本地音频文件上传。';
                    }
                });
            });

            stopBtn.addEventListener('click', function () {
                if (recorder && recorder.state !== 'inactive') {
                    recorder.stop();
                }
                startBtn.disabled = false;
                stopBtn.disabled = true;
            });
        });
    });
})();
