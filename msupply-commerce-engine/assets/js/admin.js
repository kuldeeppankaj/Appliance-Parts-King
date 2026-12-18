(function ($) {
    'use strict';

    // ------------------------------------------------------------------
    //  Phase 2 — Test connection
    // ------------------------------------------------------------------
    $(function () {
        if (typeof mscePhase2 === 'undefined') return;

        var $btn     = $('#msce-test-connection');
        var $spinner = $('#msce-test-spinner');
        var $result  = $('#msce-test-result');
        if (!$btn.length) return;

        $btn.on('click', function () {
            var action = $btn.data('action');
            var nonce  = $btn.data('nonce');

            $btn.prop('disabled', true);
            $spinner.css('visibility', 'visible').addClass('is-active');
            $result.empty().append('<p>' + mscePhase2.i18n.testing + '</p>');

            $.ajax({
                url:    mscePhase2.ajaxUrl,
                method: 'POST',
                data:   { action: action, _wpnonce: nonce }
            }).done(renderChecks).fail(function (xhr) {
                renderChecks(xhr.responseJSON || { success: false, data: { checks: [] } });
            }).always(function () {
                $btn.prop('disabled', false);
                $spinner.removeClass('is-active').css('visibility', 'hidden');
            });
        });

        function renderChecks(response) {
            $result.empty();
            var checks = (response && response.data && response.data.checks) || [];
            if (checks.length === 0) {
                $result.append('<p class="msce-error">' + mscePhase2.i18n.failed + '</p>');
                return;
            }
            var $list = $('<ul class="msce-checklist"></ul>');
            $.each(checks, function (i, c) {
                $('<li></li>').addClass(c.ok ? 'msce-check-pass' : 'msce-check-fail')
                    .text((c.ok ? '✓ ' : '✗ ') + c.message)
                    .appendTo($list);
            });
            $result.append($list);
        }

        // --- Show / Copy current access token (Postman-parity) ---------
        //  Token is masked in HTML; the reveal endpoint returns the live
        //  value only after admin + nonce checks. Caches the revealed value
        //  in a data attribute so subsequent Show clicks toggle without
        //  re-hitting the server.
        var $tokenDisplay = $('#msce-token-display');
        var $showBtn      = $('#msce-token-show');
        var $copyBtn      = $('#msce-token-copy');
        var $tokenFeedback = $('#msce-token-feedback');

        function fetchRevealedToken(nonce, action) {
            var cached = $tokenDisplay.data('revealed');
            if (cached) return $.Deferred().resolve(cached).promise();
            return $.post(mscePhase2.ajaxUrl, { action: action, _wpnonce: nonce })
                .then(function (resp) {
                    if (resp && resp.success && resp.data && resp.data.token) {
                        $tokenDisplay.data('revealed', resp.data.token);
                        return resp.data.token;
                    }
                    var msg = (resp && resp.data && resp.data.message) || 'Token unavailable.';
                    return $.Deferred().reject(msg).promise();
                }, function (xhr) {
                    var msg = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message)
                             || 'Token unavailable.';
                    return $.Deferred().reject(msg).promise();
                });
        }

        if ($showBtn.length) {
            $showBtn.on('click', function () {
                var masked  = $tokenDisplay.data('masked');
                var showing = $tokenDisplay.data('showing') === true;
                if (showing) {
                    $tokenDisplay.text(masked);
                    $tokenDisplay.data('showing', false);
                    $showBtn.text('Show');
                    $tokenFeedback.text('');
                    return;
                }
                $showBtn.prop('disabled', true).text('…');
                fetchRevealedToken($showBtn.data('nonce'), $showBtn.data('action'))
                    .done(function (token) {
                        $tokenDisplay.text(token);
                        $tokenDisplay.data('showing', true);
                        $showBtn.text('Hide');
                    })
                    .fail(function (msg) {
                        $tokenFeedback.text(msg).css('color', '#d63638');
                    })
                    .always(function () {
                        $showBtn.prop('disabled', false);
                    });
            });
        }

        if ($copyBtn.length) {
            $copyBtn.on('click', function () {
                $copyBtn.prop('disabled', true);
                fetchRevealedToken($copyBtn.data('nonce'), $copyBtn.data('action'))
                    .done(function (token) {
                        // navigator.clipboard requires HTTPS or localhost; fall back
                        // to the legacy execCommand path on plain HTTP admin areas.
                        var doneFeedback = function () {
                            $tokenFeedback.text('Copied to clipboard').css('color', '#00a32a');
                            setTimeout(function () { $tokenFeedback.text(''); }, 2500);
                        };
                        if (window.navigator && navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(token).then(doneFeedback, function () {
                                $tokenFeedback.text('Could not copy — your browser blocked clipboard access.').css('color', '#d63638');
                            });
                        } else {
                            var $temp = $('<textarea>').css({ position: 'absolute', left: '-9999px' }).val(token).appendTo('body');
                            $temp[0].select();
                            try { document.execCommand('copy'); doneFeedback(); }
                            catch (e) { $tokenFeedback.text('Could not copy.').css('color', '#d63638'); }
                            $temp.remove();
                        }
                    })
                    .fail(function (msg) {
                        $tokenFeedback.text(msg).css('color', '#d63638');
                    })
                    .always(function () {
                        $copyBtn.prop('disabled', false);
                    });
            });
        }

        // --- API Console (Postman-in-admin) -----------------------------
        //  Lets admins run arbitrary requests against the mSupply API using
        //  the current access token. Useful for verifying connectivity and
        //  inspecting response shapes before wiring real module classes.
        var $consoleCard = $('.msce-api-console');
        if ($consoleCard.length) {
            var $cMethod  = $('#msce-console-method');
            var $cPath    = $('#msce-console-path');
            var $cBody    = $('#msce-console-body');
            var $cHeaders = $('#msce-console-headers');
            var $cSend    = $('#msce-console-send');
            var $cSpin    = $('#msce-console-spinner');
            var $cResp    = $('#msce-console-response');
            var $cStatus  = $('#msce-console-status');
            var $cTime    = $('#msce-console-time');
            var $cError   = $('#msce-console-error');
            var $cBodyOut = $('#msce-console-body-out');

            var consoleAction = $consoleCard.data('action');
            var consoleNonce  = $consoleCard.data('nonce');

            $cSend.on('click', function () {
                var method  = ($cMethod.val() || 'GET').toUpperCase();
                var path    = ($cPath.val() || '').trim();
                var body    = ($cBody.val() || '').trim();
                var headers = ($cHeaders.val() || '').trim();

                if (path === '') {
                    $cError.text('Endpoint path is required.');
                    $cResp.show();
                    return;
                }

                $cSend.prop('disabled', true);
                $cSpin.css('visibility', 'visible').addClass('is-active');
                $cStatus.text('…').removeClass('msce-status-pass msce-status-fail').addClass('msce-status-unknown');
                $cTime.text('');
                $cError.text('');
                $cBodyOut.text('');
                $cResp.show();

                $.post(mscePhase2.ajaxUrl, {
                    action:   consoleAction,
                    _wpnonce: consoleNonce,
                    method:   method,
                    path:     path,
                    body:     body,
                    headers:  headers
                }).done(function (resp) {
                    if (resp && resp.success && resp.data && resp.data.response) {
                        var r    = resp.data.response;
                        var req  = resp.data.request || {};
                        var ok   = r.success;
                        var code = r.code || 0;
                        $cStatus.text(code > 0 ? code : '—')
                                .removeClass('msce-status-pass msce-status-fail msce-status-unknown')
                                .addClass(ok ? 'msce-status-pass' : 'msce-status-fail');
                        var timeParts = [ (r.duration_ms || 0) + ' ms' ];
                        if (req.token_source) {
                            timeParts.push('token: ' + req.token_source);
                        }
                        $cTime.text(timeParts.join(' · '));
                        $cError.text(r.error || '');
                        $cBodyOut.text(r.body || '(empty body)');
                    } else {
                        var msg = (resp && resp.data && resp.data.message) || 'Request failed.';
                        $cStatus.text('ERR').removeClass('msce-status-unknown').addClass('msce-status-fail');
                        $cError.text(msg);
                        if (resp && resp.data && resp.data.where) {
                            $cBodyOut.text('Server location: ' + resp.data.where + (resp.data.trace ? '\n\n' + resp.data.trace : ''));
                        } else {
                            $cBodyOut.text('');
                        }
                    }
                }).fail(function (xhr) {
                    // Surface as much detail as possible so the admin can see
                    // what actually went wrong on the server side (PHP fatal,
                    // 403, 404, etc.) instead of just "Request failed."
                    $cStatus.text(xhr.status > 0 ? xhr.status : 'ERR')
                            .removeClass('msce-status-unknown msce-status-pass')
                            .addClass('msce-status-fail');
                    var primary = '';
                    if (xhr.responseJSON && xhr.responseJSON.data) {
                        primary = xhr.responseJSON.data.message || '';
                        if (xhr.responseJSON.data.where) {
                            primary += ' (' + xhr.responseJSON.data.where + ')';
                        }
                    }
                    if (!primary) {
                        primary = xhr.statusText ? (xhr.status + ' ' + xhr.statusText) : 'AJAX request failed';
                    }
                    $cError.text(primary);
                    // Dump the raw response body verbatim so any HTML / stack
                    // trace / PHP warning is visible.
                    var raw = '';
                    if (xhr.responseText) {
                        raw = xhr.responseText.length > 8000
                            ? xhr.responseText.substring(0, 8000) + '\n\n…(truncated, see Network tab for full output)'
                            : xhr.responseText;
                    }
                    $cBodyOut.text(raw);
                }).always(function () {
                    $cSend.prop('disabled', false);
                    $cSpin.removeClass('is-active').css('visibility', 'hidden');
                });
            });

            // Convenience: Ctrl/Cmd+Enter in body or path runs the request.
            $cBody.add($cPath).add($cHeaders).on('keydown', function (e) {
                if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
                    e.preventDefault();
                    $cSend.trigger('click');
                }
            });
        }

        // --- Force Refresh Token button (Phase 2 add-on) ----------------
        // Forces AuthManager::refresh() and updates the status panel inline.
        // Shares the test-result region above so the admin sees one
        // consolidated feedback area.
        var $refreshBtn = $('#msce-force-refresh');
        if ($refreshBtn.length) {
            $refreshBtn.on('click', function () {
                var action = $refreshBtn.data('action');
                var nonce  = $refreshBtn.data('nonce');

                $refreshBtn.prop('disabled', true);
                $spinner.css('visibility', 'visible').addClass('is-active');
                $result.empty().append('<p>' + (mscePhase2.i18n.testing || 'Refreshing…') + '</p>');

                $.post(mscePhase2.ajaxUrl, { action: action, _wpnonce: nonce })
                    .done(function (resp) {
                        $result.empty();
                        var $list = $('<ul class="msce-checklist"></ul>');
                        if (resp && resp.success) {
                            $('<li class="msce-check-pass"></li>')
                                .text('✓ ' + ((resp.data && resp.data.message) || 'New token issued.'))
                                .appendTo($list);
                        } else {
                            var msg = (resp && resp.data && resp.data.message) || mscePhase2.i18n.failed;
                            $('<li class="msce-check-fail"></li>').text('✗ ' + msg).appendTo($list);
                        }
                        $result.append($list);
                        // Soft-refresh the page so the token-status table re-renders
                        // with the freshly-issued expiry, last_successful_auth, etc.
                        setTimeout(function () {
                            window.location.reload();
                        }, 1500);
                    })
                    .fail(function (xhr) {
                        var msg = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message)
                                || mscePhase2.i18n.failed;
                        $result.empty().append('<ul class="msce-checklist"><li class="msce-check-fail">✗ ' + msg + '</li></ul>');
                    })
                    .always(function () {
                        $refreshBtn.prop('disabled', false);
                        $spinner.removeClass('is-active').css('visibility', 'hidden');
                    });
            });
        }
    });

    // ------------------------------------------------------------------
    //  Phase 3 — Two-step price file upload + console log + progress
    // ------------------------------------------------------------------
    $(function () {
        if (typeof msceImports === 'undefined') return;

        var $card = $('.msce-import-card');
        if (!$card.length) return;

        var nonce        = $card.data('uploadNonce');
        var $dropzone    = $('#msce-dropzone');
        var $fileInput   = $('#msce-file-input');
        var $pickBtn     = $('#msce-pick-file');
        var $progress    = $('#msce-progress');
        var $stage       = $('#msce-progress-stage');
        var $percent     = $('#msce-progress-percent');
        var $fill        = $('#msce-progress-fill');
        var $pFile       = $('#msce-progress-file');
        var $pSpeed      = $('#msce-progress-speed');
        var $pProcessed  = $('#msce-progress-processed');
        var $pEta        = $('#msce-progress-eta');
        var $pCu         = $('#msce-progress-cu');
        var $pSf         = $('#msce-progress-sf');
        var $submitBtn   = $('#msce-submit-import');
        var $discardBtn  = $('#msce-discard-upload');
        var $cancelBtn   = $('#msce-cancel-import');
        var $newBtn      = $('#msce-new-import');
        var $errorBox    = $('#msce-import-error');
        var $supplierId  = $('#msce-supplier-id');
        var $log         = $('#msce-upload-log');
        var $logClear    = $('#msce-log-clear');

        // State: idle → uploading → uploaded → processing → completed/failed/cancelled.
        var state = 'idle';
        var pollTimer = null;
        var currentUid = null;     // import_uid once finalized
        var pendingUpload = null;  // { uploadUid, fileName } captured between upload + submit
        var lastProcessed = -1;    // tracks last logged batch count

        // --- Console log ------------------------------------------------
        function logLine(message, level) {
            level = level || 'info';
            var ts = new Date();
            var hh = pad2(ts.getHours()), mm = pad2(ts.getMinutes()), ss = pad2(ts.getSeconds());
            var $row = $('<div class="msce-log-line"></div>').addClass('msce-log-' + level);
            $('<span class="msce-log-ts"></span>').text('[' + hh + ':' + mm + ':' + ss + ']').appendTo($row);
            $('<span class="msce-log-msg"></span>').text(' ' + message).appendTo($row);
            $log.append($row);
            // Cap log lines to avoid unbounded growth.
            var $lines = $log.children();
            if ($lines.length > 500) {
                $lines.slice(0, $lines.length - 500).remove();
            }
            $log[0].scrollTop = $log[0].scrollHeight;
            // Mirror to the dev console for power users.
            var logFn = level === 'error' ? console.error : (level === 'warn' ? console.warn : console.log);
            logFn.call(console, '[MSCE] ' + message);
        }
        function pad2(n) { return (n < 10 ? '0' : '') + n; }

        $logClear.on('click', function () { $log.empty(); });

        // --- UI state transitions --------------------------------------
        function setState(next) {
            state = next;
            $submitBtn.toggle(state === 'uploaded');
            $discardBtn.toggle(state === 'uploaded');
            $cancelBtn.toggle(state === 'processing');
            $newBtn.toggle(state === 'completed' || state === 'failed' || state === 'cancelled');
        }

        function resetUi() {
            stopPolling();
            currentUid = null;
            pendingUpload = null;
            lastProcessed = -1;
            $progress.hide();
            $errorBox.hide().text('');
            $fill.css('width', '0%');
            $percent.text('0%');
            $pProcessed.text('0 / 0');
            $pCu.text('0 / 0');
            $pSf.text('0 / 0');
            $pSpeed.text('—'); $pEta.text('—'); $pFile.text('—');
            $log.empty();
            $fileInput.val('');
            setState('idle');
        }

        function showProgressUi(name) {
            $progress.show();
            $errorBox.hide().text('');
            $pFile.text(name);
        }

        function showError(msg) {
            $errorBox.text(msg).show();
            logLine(msg, 'error');
        }

        // --- File picker / drag-drop ----------------------------------
        $pickBtn.on('click', function () { $fileInput.trigger('click'); });
        $fileInput.on('change', function () {
            if (this.files && this.files[0]) startUpload(this.files[0]);
        });
        $dropzone.on('dragover dragenter', function (e) {
            e.preventDefault(); e.stopPropagation();
            $dropzone.addClass('is-drag');
        }).on('dragleave dragend drop', function () {
            $dropzone.removeClass('is-drag');
        }).on('drop', function (e) {
            e.preventDefault(); e.stopPropagation();
            var dt = e.originalEvent.dataTransfer;
            if (dt && dt.files && dt.files[0]) startUpload(dt.files[0]);
        });

        // --- Step 1: upload chunks ------------------------------------
        function startUpload(file) {
            resetUi();
            $progress.show();
            $pFile.text(file.name);
            logLine('Selected file: ' + file.name + ' (' + humanBytes(file.size) + ')');

            if (file.size > msceImports.maxBytes) {
                showError(msceImports.i18n.too_large + ' (' + humanBytes(file.size) + ' > ' + humanBytes(msceImports.maxBytes) + ')');
                setState('failed');
                return;
            }
            var ext = (file.name.split('.').pop() || '').toLowerCase();
            if (msceImports.extensions.indexOf(ext) === -1) {
                showError(msceImports.i18n.bad_ext + ' (.' + ext + ')');
                setState('failed');
                return;
            }

            setState('uploading');
            $stage.text(msceImports.i18n.uploading);

            var uploadUid = generateUid();
            // wp_localize_script turns top-level numbers into STRINGS, so "start + chunkSize" below
            // would concatenate ("1048576" + "1048576") and every chunk after the first would
            // send the whole rest of the file. Always work with a real number.
            var chunkSize = parseInt(msceImports.chunkSize, 10) || (1024 * 1024);
            var total     = Math.max(1, Math.ceil(file.size / chunkSize));
            var index     = 0;
            var uploadStart = Date.now();

            logLine('Slicing into ' + total + ' chunk(s) of ' + humanBytes(chunkSize) + ' each');
            logLine('Beginning upload (uid: ' + uploadUid + ')');

            (function sendNext() {
                if (index >= total) return onUploadComplete(uploadUid, file.name, uploadStart);

                var start = index * chunkSize;
                var end   = Math.min(start + chunkSize, file.size);
                var blob  = file.slice(start, end);

                var fd = new FormData();
                fd.append('action', msceImports.actions.chunk);
                fd.append('_wpnonce', nonce);
                fd.append('upload_uid', uploadUid);
                fd.append('chunk_index', index);
                fd.append('total_chunks', total);
                fd.append('file_name', file.name);
                fd.append('chunk', blob);

                var chunkStart = Date.now();
                $.ajax({
                    url: msceImports.ajaxUrl,
                    method: 'POST',
                    data: fd,
                    processData: false,
                    contentType: false
                }).done(function (resp) {
                    var ms = Date.now() - chunkStart;
                    var humanIdx = index + 1;
                    var received = (resp && resp.data && resp.data.received_bytes) || 0;
                    logLine('  ↑ chunk ' + humanIdx + '/' + total + ' (' + humanBytes(end - start) + ') in ' + ms + ' ms — total received: ' + humanBytes(received));
                    index++;
                    var pct = Math.round((index / total) * 100);
                    setBar(pct);
                    $percent.text(pct + '%');
                    sendNext();
                }).fail(function (xhr) {
                    var msg = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || msceImports.i18n.failed;
                    showError('Chunk ' + (index + 1) + '/' + total + ' failed: ' + msg);
                    setState('failed');
                });
            })();
        }

        function onUploadComplete(uploadUid, fileName, uploadStart) {
            var elapsed = ((Date.now() - uploadStart) / 1000).toFixed(1);
            logLine('All chunks uploaded in ' + elapsed + 's. Ready to submit for import.', 'success');
            setBar(100); $percent.text('100%');
            $stage.text('Upload complete · awaiting submit');
            pendingUpload = { uploadUid: uploadUid, fileName: fileName };
            setState('uploaded');
        }

        // --- Discard before submit ------------------------------------
        $discardBtn.on('click', function () {
            logLine('Upload discarded by user. (Temp file will be cleaned up by the server in the background.)', 'warn');
            resetUi();
        });

        // --- Step 2: submit → create import + poll --------------------
        $submitBtn.on('click', function () {
            if (!pendingUpload) return;
            $submitBtn.prop('disabled', true);

            logLine('Submitting upload — server is validating headers, checksum, and counting rows…');
            $stage.text(msceImports.i18n.validating);

            $.post(msceImports.ajaxUrl, {
                action:      msceImports.actions.finalize,
                _wpnonce:    nonce,
                upload_uid:  pendingUpload.uploadUid,
                file_name:   pendingUpload.fileName,
                supplier_id: $supplierId.val()
            }).done(function (resp) {
                if (!resp || !resp.success || !resp.data) {
                    showError(msceImports.i18n.failed);
                    setState('failed');
                    return;
                }
                currentUid = resp.data.import_uid;
                logLine('Import queued (import_uid: ' + currentUid + ')', 'success');
                if (resp.data.status && resp.data.status.total) {
                    logLine('Total rows to process: ' + resp.data.status.total.toLocaleString());
                }
                // If the server spawned a CLI worker, switch on the live console
                // widget that tails its stdout — same UX as watching an SSH
                // terminal, without SSH.
                if (resp.data.cli_dispatched) {
                    logLine('Background CLI worker launched — tailing its output below.', 'success');
                    startCliConsole(currentUid);
                }
                $stage.text(msceImports.i18n.processing);
                setBar(0); $percent.text('0%');
                lastProcessed = -1;
                updateProgressFromStatus(resp.data.status || {});
                setState('processing');
                // Two parallel loops:
                //   - startPolling: reads status JSON for UI updates only.
                //   - fireDriveBatch: drives one batch per AJAX call,
                //     chained to itself; replaces the removed cron worker.
                // If the server dispatched a background CLI worker
                // (cli_dispatched=true), it's already draining the queue
                // process-side — skip the browser-side driver to avoid
                // contending on the same import lock.
                startPolling();
                if ( ! resp.data.cli_dispatched ) {
                    fireDriveBatch();
                }
            }).fail(function (xhr) {
                var msg = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || msceImports.i18n.failed;
                showError(msg);
                setState('failed');
            }).always(function () {
                $submitBtn.prop('disabled', false);
            });
        });

        // --- Cancel in-flight import ----------------------------------
        $cancelBtn.on('click', function () {
            if (!currentUid || !window.confirm(msceImports.i18n.confirm_cancel)) return;
            logLine('Cancelling import…', 'warn');
            $.post(msceImports.ajaxUrl, {
                action: msceImports.actions.cancel,
                _wpnonce: nonce,
                import_uid: currentUid
            }).always(function () {
                stopPolling();
                $stage.text(msceImports.i18n.cancelled);
                logLine('Import cancelled.', 'warn');
                setState('cancelled');
            });
        });

        $newBtn.on('click', resetUi);

        // --- Polling --------------------------------------------------
        function startPolling() {
            stopPolling();
            poll();
            pollTimer = setInterval(poll, msceImports.pollMs);
        }
        function stopPolling() {
            if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
        }

        // --- Batch driver --------------------------------------------
        //
        // Drives one batch per AJAX call in a recursive chain, mirroring the
        // pattern the WC-sync and brand-sync flows use. Without this, the
        // import sits at "queued" forever — there's no longer a per-minute
        // cron worker draining the queue table (removed in 1.10 to lighten
        // server load).
        var driveInFlight = false;
        function fireDriveBatch() {
            if (!currentUid || driveInFlight) return;
            driveInFlight = true;
            $.post(msceImports.ajaxUrl, {
                action:     msceImports.actions.runBatch,
                _wpnonce:   nonce,
                import_uid: currentUid
            }).done(function (resp) {
                if (resp && resp.success && resp.data) {
                    updateProgressFromStatus(resp.data);
                    var s = (resp.data.status || '').toString();
                    if (s === 'completed' || s === 'failed' || s === 'cancelled') {
                        return; // poll() handles the terminal-state UI cleanup
                    }
                }
                // Chain next batch immediately — never more than one in flight.
                setTimeout(function () { if (currentUid) fireDriveBatch(); }, 50);
            }).fail(function () {
                // Back off briefly on transient network/HTTP errors.
                setTimeout(function () { if (currentUid) fireDriveBatch(); }, 3000);
            }).always(function () {
                driveInFlight = false;
            });
        }

        // --- Live CLI console (tails wp-content/uploads/msce-imports/cli-<uid>.log)
        var cliTailTimer  = null;
        var cliTailOffset = 0;
        var $cliConsoleWrap   = $('#msce-cli-console-wrap');
        var $cliConsole       = $('#msce-cli-console');
        var $cliConsoleStatus = $('#msce-cli-console-status');

        function startCliConsole(uid) {
            stopCliConsole();
            cliTailOffset = 0;
            $cliConsole.text('');
            $cliConsoleWrap.show();
            $cliConsoleStatus.text('streaming…');
            (function tick() {
                $.get(msceImports.ajaxUrl, {
                    action:     msceImports.actions.tailCli,
                    _wpnonce:   nonce,
                    import_uid: uid,
                    offset:     cliTailOffset
                }).done(function (resp) {
                    if (resp && resp.success && resp.data) {
                        if (resp.data.content) {
                            // Append raw bytes — preserves whitespace, alignment, etc.
                            $cliConsole[0].appendChild(document.createTextNode(resp.data.content));
                            $cliConsole[0].scrollTop = $cliConsole[0].scrollHeight;
                        }
                        if (typeof resp.data.new_offset === 'number') {
                            cliTailOffset = resp.data.new_offset;
                        }
                    }
                }).always(function () {
                    // Keep polling while widget is visible. The outer
                    // stop* functions clear cliTailTimer to end the loop.
                    cliTailTimer = setTimeout(tick, 1000);
                });
            })();
        }
        function stopCliConsole() {
            if (cliTailTimer) { clearTimeout(cliTailTimer); cliTailTimer = null; }
            $cliConsoleStatus.text('');
        }

        function poll() {
            if (!currentUid) { stopPolling(); return; }
            $.get(msceImports.ajaxUrl, {
                action:     msceImports.actions.status,
                _wpnonce:   nonce,
                import_uid: currentUid
            }).done(function (resp) {
                if (!resp || !resp.success || !resp.data) return;
                updateProgressFromStatus(resp.data);

                if (resp.data.status === 'completed') {
                    stopPolling();
                    // Give the tail one more cycle to flush the last lines, then stop.
                    setTimeout(stopCliConsole, 1500);
                    $stage.text(msceImports.i18n.completed);
                    logLine('Import completed: ' +
                        format(resp.data.processed) + ' processed, ' +
                        format(resp.data.created) + ' created, ' +
                        format(resp.data.updated) + ' updated, ' +
                        format(resp.data.failed) + ' failed.', 'success');
                    setState('completed');
                } else if (resp.data.status === 'failed' || resp.data.status === 'cancelled') {
                    stopPolling();
                    setTimeout(stopCliConsole, 1500);
                    $stage.text(resp.data.status === 'failed' ? msceImports.i18n.failed : msceImports.i18n.cancelled);
                    if (resp.data.error) showError(resp.data.error);
                    setState(resp.data.status);
                }
            });
        }

        function updateProgressFromStatus(s) {
            if (!s) return;
            var pct = Math.min(100, Math.max(0, parseFloat(s.percent || 0)));
            setBar(pct);
            $percent.text(pct.toFixed(1) + '%');
            $pFile.text(s.file_name || $pFile.text());
            $pProcessed.text(format(s.processed) + ' / ' + format(s.total));
            $pCu.text(format(s.created) + ' / ' + format(s.updated));
            $pSf.text(format(s.skipped) + ' / ' + format(s.failed));
            $pSpeed.text(s.speed_rps ? s.speed_rps + ' rows/s' : '—');
            $pEta.text(s.eta_seconds !== null && s.eta_seconds !== undefined ? humanDuration(s.eta_seconds) : '—');

            // Log batch progress (one line per batch advance).
            if (typeof s.processed === 'number' && s.processed !== lastProcessed) {
                if (lastProcessed >= 0) {
                    var delta = s.processed - lastProcessed;
                    logLine('  · batch processed ' + format(delta) + ' rows · total ' + format(s.processed) + ' / ' + format(s.total) +
                            ' (' + pct.toFixed(1) + '%' + (s.speed_rps ? ', ' + s.speed_rps + ' rows/s' : '') + ')');
                }
                lastProcessed = s.processed;
            }
            if (s.runtime_error) showError(s.runtime_error);
        }

        // --- Utils ----------------------------------------------------
        function setBar(pct) { $fill.css('width', pct + '%'); }
        function format(n) { return (n == null ? 0 : n).toLocaleString(); }
        function humanBytes(b) {
            if (b == null) return '0 B';
            if (b < 1024) return b + ' B';
            if (b < 1024 * 1024) return (b / 1024).toFixed(1) + ' KB';
            if (b < 1024 * 1024 * 1024) return (b / 1024 / 1024).toFixed(1) + ' MB';
            return (b / 1024 / 1024 / 1024).toFixed(2) + ' GB';
        }
        function humanDuration(sec) {
            sec = parseInt(sec, 10) || 0;
            if (sec < 60) return sec + 's';
            var m = Math.floor(sec / 60), s = sec % 60;
            if (m < 60) return m + 'm ' + s + 's';
            var h = Math.floor(m / 60); m = m % 60;
            return h + 'h ' + m + 'm';
        }
        function generateUid() {
            return 'u' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
        }
    });

    // ─── Shipping methods (Settings → Shipping) ────────────────────────────
    $(function () {
        var $card = $('.msce-shipping-card');
        if (!$card.length) { return; }

        var ajaxUrl     = (window.mscePhase2 && window.mscePhase2.ajaxUrl) || (window.ajaxurl || '/wp-admin/admin-ajax.php');
        var syncAction  = $card.data('sync-action');
        var nonce       = $card.data('nonce');
        var $syncBtn    = $('#msce-shipping-sync');
        var $syncSpin   = $('#msce-shipping-sync-spinner');
        var $syncStatus = $('#msce-shipping-sync-status');
        var $grid       = $('.msce-shipping-grid');
        var toggleAction = $grid.data('toggle-action');

        // Sync — calls /orders/getshippingmethods through the AJAX endpoint
        // and reloads the page so the new rows render in the grid.
        $syncBtn.on('click', function () {
            $syncBtn.prop('disabled', true);
            $syncSpin.css('visibility', 'visible').addClass('is-active');
            $syncStatus.text('').css('color', '');
            $.post(ajaxUrl, { action: syncAction, _ajax_nonce: nonce })
                .done(function (resp) {
                    if (resp && resp.success && resp.data) {
                        var d = resp.data;
                        $syncStatus
                            .css('color', '#1d6f30')
                            .text('Done — inserted ' + (d.inserted || 0) +
                                  ', updated ' + (d.updated || 0) +
                                  ', total ' + (d.total || 0));
                        setTimeout(function () { window.location.reload(); }, 700);
                    } else {
                        var msg = (resp && resp.data && resp.data.message) || 'Sync failed';
                        $syncStatus.css('color', '#9a2222').text(msg);
                    }
                })
                .fail(function (xhr) {
                    var msg = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message)
                              || ('HTTP ' + xhr.status);
                    $syncStatus.css('color', '#9a2222').text(msg);
                })
                .always(function () {
                    $syncBtn.prop('disabled', false);
                    $syncSpin.css('visibility', 'hidden').removeClass('is-active');
                });
        });

        // Per-row enabled toggle.
        $(document).on('change', '.msce-shipping-enabled', function () {
            var $cb    = $(this);
            var $row   = $cb.closest('tr');
            var $label = $cb.closest('.msce-toggle').find('span');
            var id     = parseInt($row.data('method-id'), 10);
            var on     = $cb.is(':checked');
            $cb.prop('disabled', true);
            $.post(ajaxUrl, {
                action:      toggleAction,
                _ajax_nonce: nonce,
                method_id:   id,
                enabled:     on ? '1' : '0'
            }).done(function (resp) {
                if (resp && resp.success) {
                    $label.text(on ? 'Enabled' : 'Disabled');
                } else {
                    // Revert on failure
                    $cb.prop('checked', !on);
                }
            }).fail(function () {
                $cb.prop('checked', !on);
            }).always(function () {
                $cb.prop('disabled', false);
            });
        });
    });

})(jQuery);
