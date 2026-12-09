/* Relinkly admin screen. No dependencies. */
(function () {
    'use strict';
    var cfg = window.relinklyAdmin;
    if (!cfg) {
        return;
    }
    var t = cfg.i18n;

    function post(data) {
        var body = new URLSearchParams();
        body.append('nonce', cfg.nonce);
        Object.keys(data).forEach(function (k) {
            body.append(k, data[k]);
        });
        return fetch(cfg.ajax, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        }).then(function (r) {
            return r.json();
        });
    }

    /* Check now / Full rescan: call the server in slices until everything is done. */
    var progress = document.getElementById('relinkly-progress');
    var runBtn = document.getElementById('relinkly-run');
    var fullBtn = document.getElementById('relinkly-full');

    function setBusy(busy) {
        [runBtn, fullBtn].forEach(function (b) {
            if (b) {
                b.disabled = busy;
            }
        });
    }

    function loop(full, rounds) {
        post({ action: 'relinkly_run', full: full ? 1 : 0 }).then(function (res) {
            if (!res || !res.success) {
                progress.textContent = (res && res.data && res.data.message) || t.error;
                setBusy(false);
                return;
            }
            var d = res.data;
            if (d.done || rounds > 400) {
                progress.textContent = t.done;
                window.location.reload();
                return;
            }
            progress.textContent = d.indexing ? t.indexing : t.checking + ' ' + t.left.replace('%d', d.due);
            window.setTimeout(function () {
                loop(false, rounds + 1);
            }, 300);
        }).catch(function () {
            progress.textContent = t.error;
            setBusy(false);
        });
    }

    if (runBtn) {
        runBtn.addEventListener('click', function () {
            setBusy(true);
            progress.textContent = t.working;
            loop(false, 0);
        });
    }
    if (fullBtn) {
        fullBtn.addEventListener('click', function () {
            if (!window.confirm(t.confirmFull)) {
                return;
            }
            setBusy(true);
            progress.textContent = t.working;
            loop(true, 0);
        });
    }

    /* Row actions. */
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.relinkly-op, .relinkly-save, .relinkly-cancel');
        if (!btn) {
            return;
        }
        var row = btn.closest('.relinkly-row');
        if (!row) {
            return;
        }
        var id = row.getAttribute('data-id');
        var msg = row.querySelector('.relinkly-msg');
        var edit = row.querySelector('.relinkly-edit');

        if (btn.classList.contains('relinkly-cancel')) {
            edit.hidden = true;
            return;
        }
        var op = btn.classList.contains('relinkly-save') ? 'replace' : btn.getAttribute('data-op');
        if (op === 'edit') {
            edit.hidden = false;
            edit.querySelector('input').focus();
            return;
        }
        if (op === 'unlink' && !window.confirm(t.confirmUnlink)) {
            return;
        }
        var data = { action: 'relinkly_link', id: id, op: op };
        if (op === 'replace') {
            data.url = edit.querySelector('input').value;
        }
        msg.className = 'relinkly-msg';
        msg.textContent = t.working;
        btn.disabled = true;
        post(data).then(function (res) {
            btn.disabled = false;
            var text = res && res.data && res.data.message ? res.data.message : t.error;
            msg.textContent = text;
            msg.className = 'relinkly-msg ' + (res && res.success ? 'is-ok' : 'is-error');
            if (res && res.success) {
                row.closest('tr').classList.add('relinkly-done');
                if (edit) {
                    edit.hidden = true;
                }
            }
        }).catch(function () {
            btn.disabled = false;
            msg.textContent = t.error;
            msg.className = 'relinkly-msg is-error';
        });
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.closest('.relinkly-edit input')) {
            e.preventDefault();
            e.target.closest('.relinkly-edit').querySelector('.relinkly-save').click();
        }
    });
})();
