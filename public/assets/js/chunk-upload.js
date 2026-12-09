/* 云叙台 · 大文件分片断点续传前端控制器（CSP 合规，1 MiB 切片 + localStorage 续传） */
(function () {
    'use strict';

    function fingerprint(targetType, targetId, file) {
        return 'yxt_chunk_' + targetType + '_' + targetId + '_' + file.name + '_' + file.size + '_' + file.lastModified;
    }

    function initBox(box) {
        box.hidden = false;
        var targetType = box.getAttribute('data-target-type') || '';
        var targetId = box.getAttribute('data-target-id') || '';
        var csrfToken = box.getAttribute('data-csrf') || '';
        var fileInput = box.querySelector('[data-chunk-file]');
        var startBtn = box.querySelector('[data-chunk-start]');
        var pauseBtn = box.querySelector('[data-chunk-pause]');
        var statusEl = box.querySelector('[data-chunk-status]');
        var barFill = box.querySelector('[data-chunk-fill]');
        var kindSel = box.querySelector('[data-chunk-kind]');
        var visSel = box.querySelector('[data-chunk-visibility]');
        var capInp = box.querySelector('[data-chunk-caption]');

        if (!fileInput || !startBtn) return;

        var paused = false;
        var uploading = false;

        function setStatus(msg, pct) {
            if (statusEl) statusEl.textContent = msg;
            if (barFill && typeof pct === 'number') {
                barFill.style.width = Math.max(0, Math.min(100, pct)) + '%';
            }
        }

        if (pauseBtn) {
            pauseBtn.addEventListener('click', function () {
                paused = !paused;
                pauseBtn.textContent = paused ? '继续续传' : '暂停';
                if (!paused && !uploading) {
                    runUpload();
                } else if (paused) {
                    setStatus('已暂停，进度已保存在本地，可随时继续。');
                }
            });
        }

        function runUpload() {
            var file = fileInput.files && fileInput.files[0];
            if (!file) {
                setStatus('请先选择一个大文件。');
                return;
            }
            uploading = true;
            paused = false;
            startBtn.disabled = true;
            if (pauseBtn) pauseBtn.hidden = false;

            var fp = fingerprint(targetType, targetId, file);
            var savedUid = '';
            try { savedUid = window.localStorage.getItem(fp) || ''; } catch (e) {}

            function ensureSession() {
                if (savedUid) {
                    return window.fetch('/uploads/chunks/' + savedUid + '/status', { credentials: 'same-origin' })
                        .then(function (r) { return r.ok ? r.json() : null; })
                        .then(function (d) {
                            if (d && d.ok && d.status === 'uploading') {
                                return d;
                            }
                            savedUid = '';
                            return createSession();
                        })
                        .catch(function () { return createSession(); });
                }
                return createSession();
            }

            function createSession() {
                var fd = new FormData();
                fd.append('_token', csrfToken);
                fd.append('target_type', targetType);
                fd.append('target_id', targetId);
                fd.append('filename', file.name || 'upload.bin');
                fd.append('mime', file.type || 'application/octet-stream');
                fd.append('total_size', String(file.size));
                if (kindSel) fd.append('kind', kindSel.value);
                if (visSel) fd.append('visibility', visSel.value);
                if (capInp) fd.append('caption', capInp.value);

                return window.fetch('/uploads/chunks/init', {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin'
                }).then(function (r) { return r.json(); });
            }

            ensureSession().then(function (sess) {
                if (!sess || !sess.ok) {
                    uploading = false;
                    startBtn.disabled = false;
                    setStatus('初始化失败：' + (sess && sess.error ? sess.error : '请刷新重试'), 0);
                    return;
                }
                var uid = sess.upload_uid;
                try { window.localStorage.setItem(fp, uid); } catch (e) {}
                var chunkSize = sess.chunk_size || 1048576;
                var total = sess.total_chunks || 1;
                var doneSet = {};
                (sess.uploaded_chunks || []).forEach(function (idx) { doneSet[idx] = true; });

                var nextIdx = 0;
                function uploadNext() {
                    if (paused) {
                        uploading = false;
                        startBtn.disabled = false;
                        return;
                    }
                    while (nextIdx < total && doneSet[nextIdx]) {
                        nextIdx += 1;
                    }
                    var doneCount = Object.keys(doneSet).length;
                    var pct = Math.round(doneCount * 100 / total);
                    if (nextIdx >= total) {
                        setStatus('分片已传完，正在校验合并…', 99);
                        var cfd = new FormData();
                        cfd.append('_token', csrfToken);
                        window.fetch('/uploads/chunks/' + uid + '/complete', {
                            method: 'POST',
                            body: cfd,
                            credentials: 'same-origin'
                        })
                            .then(function (r) { return r.json(); })
                            .then(function (res) {
                                uploading = false;
                                startBtn.disabled = false;
                                if (pauseBtn) pauseBtn.hidden = true;
                                if (res && res.ok) {
                                    try { window.localStorage.removeItem(fp); } catch (e) {}
                                    setStatus('上传合并成功！刷新页面即可查看。', 100);
                                } else {
                                    setStatus('合并失败：' + (res && res.error ? res.error : '未知错误'), pct);
                                }
                            })
                            .catch(function () {
                                uploading = false;
                                startBtn.disabled = false;
                                setStatus('合并请求网络失败，可再次点击重试。', pct);
                            });
                        return;
                    }

                    var startByte = nextIdx * chunkSize;
                    var endByte = Math.min(file.size, startByte + chunkSize);
                    var slice = file.slice(startByte, endByte);
                    var pfd = new FormData();
                    pfd.append('_token', csrfToken);
                    pfd.append('chunk_index', String(nextIdx));
                    pfd.append('chunk', slice, 'part_' + nextIdx);

                    setStatus('正在上传分片 ' + (nextIdx + 1) + ' / ' + total + '（' + pct + '%）', pct);
                    window.fetch('/uploads/chunks/' + uid + '/part', {
                        method: 'POST',
                        body: pfd,
                        credentials: 'same-origin'
                    })
                        .then(function (r) { return r.json(); })
                        .then(function (res) {
                            if (!res || !res.ok) {
                                uploading = false;
                                startBtn.disabled = false;
                                setStatus('分片 #' + nextIdx + ' 上传失败：' + (res && res.error ? res.error : '网络异常') + '，可断点续传。', pct);
                                return;
                            }
                            doneSet[nextIdx] = true;
                            nextIdx += 1;
                            uploadNext();
                        })
                        .catch(function () {
                            uploading = false;
                            startBtn.disabled = false;
                            setStatus('网络中断，已传分片已保存，恢复后点击继续即可续传。', pct);
                        });
                }

                uploadNext();
            });
        }

        startBtn.addEventListener('click', runUpload);
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-chunk-uploader]').forEach(initBox);
    });
})();
