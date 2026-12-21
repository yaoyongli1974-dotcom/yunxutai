/* 云叙台 · COS Multipart 业务上传增强（Web 同源，X-CSRF-Token + 二进制分片） */
(function () {
    'use strict';

    function parse(p) { return p.then(function (r) { return r.json().then(function (d) { return { ok: r.ok, data: d }; }); }); }

    function init(box) {
        box.hidden = false;
        var archiveId = box.getAttribute('data-target-id') || '';
        var csrf = box.getAttribute('data-csrf') || '';
        var fileInput = box.querySelector('[data-cos-file]');
        var startBtn = box.querySelector('[data-cos-start]');
        var abortBtn = box.querySelector('[data-cos-abort]');
        var statusEl = box.querySelector('[data-cos-status]');
        var fill = box.querySelector('[data-cos-fill]');
        if (!fileInput || !startBtn) return;

        var key = '';
        var cancelled = false;
        var partConcurrency = 2;
        function setStatus(txt, pct) {
            if (statusEl) statusEl.textContent = txt;
            if (fill && typeof pct === 'number') fill.style.width = Math.max(0, Math.min(100, pct)) + '%';
        }
        function headers(json) {
            var h = { 'X-CSRF-Token': csrf };
            if (json) h['Content-Type'] = 'application/json';
            return h;
        }
        function api(method, path, body, json) {
            return parse(window.fetch(path, {
                method: method,
                headers: headers(json),
                credentials: 'same-origin',
                body: body
            }));
        }
        function calculateSha(file) {
            if (!window.crypto || !window.crypto.subtle) return Promise.resolve('');
            return file.arrayBuffer().then(function (buf) {
                return window.crypto.subtle.digest('SHA-256', buf);
            }).then(function (d) {
                return Array.prototype.map.call(new Uint8Array(d), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
            }).catch(function () { return ''; });
        }
        function postPart(n, blob) {
            return api('POST', '/uploads/multipart/' + key + '/part/' + n, blob, false).then(function (r) {
                if (!r.data.ok) throw new Error(r.data.error || '分片失败');
                return r.data;
            });
        }
        function run() {
            var file = fileInput.files && fileInput.files[0];
            if (!file || !archiveId) { setStatus('请选择文件', 0); return; }
            cancelled = false;
            startBtn.disabled = true;
            if (abortBtn) abortBtn.hidden = false;
            setStatus('正在计算校验值…', 0);
            calculateSha(file).then(function (sha) {
                return api('POST', '/uploads/multipart', JSON.stringify({
                    business_id: archiveId,
                    filename: file.name || 'upload.bin',
                    mime_type: file.type || 'application/octet-stream',
                    file_size: file.size,
                    expected_sha256: sha
                }), true);
            }).then(function (r) {
                if (!r.data.ok) throw new Error(r.data.error || '创建失败');
                key = r.data.upload_key;
                var partSize = r.data.part_size || 8388608;
                var total = Math.ceil(file.size / partSize);
                var next = 1;
                var done = 0;
                function worker() {
                    if (cancelled) return Promise.resolve();
                    if (next > total) return Promise.resolve();
                    var n = next++;
                    var slice = file.slice((n - 1) * partSize, Math.min(file.size, n * partSize));
                    return postPart(n, slice).then(function () {
                        done += 1;
                        setStatus('分片 ' + done + '/' + total, Math.round(done * 100 / total));
                        return worker();
                    });
                }
                var workers = [];
                for (var i = 0; i < partConcurrency; i++) workers.push(worker());
                return Promise.all(workers);
            }).then(function () {
                if (cancelled) return;
                setStatus('正在校验并登记文件…', 99);
                return api('POST', '/uploads/multipart/' + key + '/complete', '{}', true);
            }).then(function (r) {
                if (!r || !r.data || !r.data.ok) throw new Error((r && r.data && r.data.error) || '完成失败');
                setStatus('归档成功，刷新页面查看文件。', 100);
            }).catch(function (e) {
                setStatus('失败：' + (e && e.message ? e.message : '未知错误') + '（任务可查询后继续）', 0);
            }).finally(function () {
                startBtn.disabled = false;
                if (abortBtn) abortBtn.hidden = true;
            });
        }
        function abort() {
            if (!key) return;
            api('POST', '/uploads/multipart/' + key + '/abort', '{}', true).then(function (r) {
                cancelled = true;
                setStatus(r.data.ok ? '已取消上传' : ('取消失败：' + r.data.error), 0);
            });
        }
        startBtn.addEventListener('click', run);
        if (abortBtn) abortBtn.addEventListener('click', abort);
    }
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-cos-multipart-uploader]').forEach(init);
    });
})();
