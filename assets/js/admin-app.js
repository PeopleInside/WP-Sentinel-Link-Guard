document.addEventListener('DOMContentLoaded', () => {
  const l10n = window.slgAdminL10n || {};
  const scanningLabel = l10n.scanningText || 'Scanning...';
  const recheckingLabel = l10n.recheckingText || 'Rechecking...';
  const verifyingLabel = l10n.verifyingText || 'Checking...';
  const stoppingLabel = l10n.stoppingText || 'Stopping...';
  const stopIdleLabel = l10n.stopText || 'Stop scan';
  const stopShortLabel = l10n.stopShortText || 'Stop';
  const idleButtonLabel = l10n.idleButtonText || 'Run full scan';
  const recheckIdleLabel = l10n.recheckIdleText || 'Recheck pending links';
  const verifyIdleLabel = l10n.verifyIdleText || 'Verify unverified links';
  const progressFmt = l10n.progressFmt || 'Scanning: %processed% / %total% (%percent%%)';
  const recheckBtnFmt = l10n.recheckBtnFmt || 'Rechecking: %processed% / %total% (%percent%%)';
  const verifyBtnFmt = l10n.verifyBtnFmt || 'Checking: %processed% / %total% (%percent%%)';

  let activeChunkLoop = false;
  let stopRequested = false;
  let pollTimer = null;
  let stalledCount = 0;
  let lastObservedProcessed = -1;

  function showNoticeBanner(text) {
    document.querySelectorAll('[data-slg-notice]').forEach((banner) => {
      const textEl = banner.querySelector('[data-slg-notice-text]');
      if (text) {
        if (textEl) textEl.textContent = text;
        banner.style.display = '';
      } else {
        banner.style.display = 'none';
      }
    });
  }

  function applyLiveStatus(payload) {
    if (!payload) return;

    const processed = Number(payload.scan_processed_links ?? payload.processed ?? 0);
    const total = Number(payload.scan_total_links ?? payload.total ?? 0);
    const percent = Number(payload.scan_percent ?? payload.percent ?? 0);
    const scanMode = payload.scan_mode || 'idle';
    const isRunning = payload.scan_status === 'running' || payload.status === 'in_progress';

    document.querySelectorAll('.slg-surface').forEach((root) => {
      root.setAttribute('data-slg-scan-status', isRunning ? 'running' : 'idle');
      root.setAttribute('data-slg-scan-mode', scanMode);
    });

    document.querySelectorAll('[data-slg-progress-box]').forEach((box) => {
      box.style.display = isRunning ? '' : 'none';
    });

    if (payload.progress_title) {
      document.querySelectorAll('[data-slg-progress-title]').forEach((el) => {
        el.textContent = payload.progress_title;
      });
    }

    document.querySelectorAll('[data-slg-progress-fill]').forEach((bar) => {
      bar.style.width = Math.max(0, Math.min(100, percent)) + '%';
    });

    const pText = payload.progress_text || (processed + ' / ' + total + ' (' + percent + '%)');
    document.querySelectorAll('[data-slg-progress-text]').forEach((el) => {
      el.textContent = pText;
    });

    if (payload.subtitle) {
      document.querySelectorAll('[data-slg-subtitle]').forEach((el) => {
        el.textContent = payload.subtitle;
      });
    }

    if (payload.last_label) {
      document.querySelectorAll('[data-slg-last-label]').forEach((el) => {
        el.textContent = payload.last_label;
      });
    }

    if (payload.next_label) {
      document.querySelectorAll('[data-slg-next-label]').forEach((el) => {
        el.textContent = payload.next_label;
      });
    }

    if (typeof payload.notice === 'string' && payload.notice) {
      showNoticeBanner(payload.notice);
    } else if (typeof payload.last_notice === 'string' && payload.last_notice && !isRunning) {
      showNoticeBanner(payload.last_notice);
    }

    if (payload.counts) {
      Object.entries(payload.counts).forEach(([key, val]) => {
        document.querySelectorAll('[data-slg-metric="' + key + '"]').forEach((el) => {
          el.textContent = String(val);
        });
      });
    }

    document.querySelectorAll('.slg-stop-scan').forEach((btn) => {
      btn.style.display = isRunning ? '' : 'none';
      if (!isRunning) {
        btn.disabled = false;
        btn.textContent = btn.classList.contains('button-small') ? stopShortLabel : stopIdleLabel;
      }
    });

    document.querySelectorAll('.slg-trigger-scan').forEach((btn) => {
      if (isRunning) {
        btn.disabled = true;
        if (scanMode !== 'pending' && scanMode !== 'unverified') {
          btn.textContent = progressFmt
            .replace('%processed%', String(processed))
            .replace('%total%', String(total))
            .replace('%percent%', String(percent));
        }
      } else if (!activeChunkLoop) {
        btn.disabled = false;
        btn.textContent = idleButtonLabel;
      }
    });

    document.querySelectorAll('.slg-recheck-pending').forEach((btn) => {
      if (!btn.dataset.originalLabel) {
        btn.dataset.originalLabel = btn.textContent || recheckIdleLabel;
      }
      if (isRunning) {
        btn.disabled = true;
        if (scanMode === 'pending') {
          btn.textContent = recheckBtnFmt
            .replace('%processed%', String(processed))
            .replace('%total%', String(total))
            .replace('%percent%', String(percent));
        }
      } else if (!activeChunkLoop) {
        btn.disabled = false;
        btn.textContent = btn.dataset.originalLabel || recheckIdleLabel;
      }
    });

    document.querySelectorAll('.slg-verify-unverified').forEach((btn) => {
      if (!btn.dataset.originalLabel) {
        btn.dataset.originalLabel = btn.textContent || verifyIdleLabel;
      }
      if (isRunning) {
        btn.disabled = true;
        if (scanMode === 'unverified') {
          btn.textContent = verifyBtnFmt
            .replace('%processed%', String(processed))
            .replace('%total%', String(total))
            .replace('%percent%', String(percent));
        }
      } else if (!activeChunkLoop) {
        btn.disabled = false;
        btn.textContent = btn.dataset.originalLabel || verifyIdleLabel;
      }
    });
  }

  async function runChunk(startNew) {
    const res = await window.wp.apiFetch({
      path: '/sentinel-link-guard/v1/scan',
      method: 'POST',
      data: { start_new: startNew },
    });
    applyLiveStatus(res);
    return res;
  }

  async function pollStatusLoop() {
    if (!window.wp || !window.wp.apiFetch || activeChunkLoop) return;
    try {
      const status = await window.wp.apiFetch({
        path: '/sentinel-link-guard/v1/status',
        method: 'GET',
      });
      applyLiveStatus(status);

      if (status && status.scan_status === 'running') {
        const currentProcessed = Number(status.scan_processed_links || 0);
        if (currentProcessed === lastObservedProcessed) {
          stalledCount += 1;
        } else {
          stalledCount = 0;
          lastObservedProcessed = currentProcessed;
        }

        // If WP-Cron is delayed or disabled on low-traffic sites, advance the next chunk directly.
        if (stalledCount >= 2 && status.scan_mode === 'full' && !stopRequested) {
          stalledCount = 0;
          activeChunkLoop = true;
          try {
            const chunkRes = await runChunk(false);
            if (chunkRes && chunkRes.scan_status === 'idle') {
              if (!chunkRes.stopped && Array.isArray(chunkRes.browser_verify_candidates) && chunkRes.browser_verify_candidates.length > 0) {
                await runBrowserVerification(chunkRes.browser_verify_candidates);
              }
              window.location.reload();
              return;
            }
          } finally {
            activeChunkLoop = false;
          }
        }

        pollTimer = window.setTimeout(pollStatusLoop, 2500);
      } else if (pollTimer !== null) {
        pollTimer = null;
        if (status && Array.isArray(status.browser_verify_candidates) && status.browser_verify_candidates.length > 0) {
          await runBrowserVerification(status.browser_verify_candidates);
        }
        window.location.reload();
      }
    } catch (err) {
      pollTimer = window.setTimeout(pollStatusLoop, 4000);
    }
  }

  // Resume live polling automatically if a scan or recheck is already running when the page loads or refreshes.
  if (document.querySelector('.slg-surface[data-slg-scan-status="running"]')) {
    pollTimer = window.setTimeout(pollStatusLoop, 1200);
  }

  document.querySelectorAll('.slg-stop-scan').forEach((btn) => {
    btn.addEventListener('click', async () => {
      if (!window.wp || !window.wp.apiFetch) return;
      stopRequested = true;
      if (pollTimer !== null) {
        window.clearTimeout(pollTimer);
        pollTimer = null;
      }

      document.querySelectorAll('.slg-stop-scan').forEach((b) => {
        b.disabled = true;
        b.textContent = stoppingLabel;
      });

      try {
        const res = await window.wp.apiFetch({
          path: '/sentinel-link-guard/v1/stop',
          method: 'POST',
        });
        applyLiveStatus(res);
      } catch (err) {
        // Ignore transient network errors when forcing stop.
      } finally {
        activeChunkLoop = false;
        window.setTimeout(() => window.location.reload(), 450);
      }
    });
  });

  document.querySelectorAll('.slg-notice-close').forEach((btn) => {
    btn.addEventListener('click', async () => {
      showNoticeBanner('');
      if (window.wp && window.wp.apiFetch) {
        try {
          await window.wp.apiFetch({
            path: '/sentinel-link-guard/v1/dismiss-notice',
            method: 'POST',
          });
        } catch (err) {
          // Ignore dismiss persistence errors.
        }
      }
    });
  });

  document.querySelectorAll('.slg-trigger-scan').forEach((btn) => {
    btn.addEventListener('click', async () => {
      if (btn.disabled || activeChunkLoop || !window.wp || !window.wp.apiFetch) return;
      if (pollTimer !== null) {
        window.clearTimeout(pollTimer);
        pollTimer = null;
      }

      stopRequested = false;
      activeChunkLoop = true;
      btn.disabled = true;
      btn.textContent = scanningLabel;

      try {
        let startNew = true;
        let safetyCounter = 0;
        let lastRes = null;

        while (safetyCounter < 250 && !stopRequested) {
          safetyCounter += 1;
          const res = await runChunk(startNew);
          lastRes = res;
          startNew = false;

          if (res && !res.stopped && (res.status === 'in_progress' || res.scan_status === 'running')) {
            continue;
          }
          break;
        }

        if (lastRes && !lastRes.stopped && Array.isArray(lastRes.browser_verify_candidates) && lastRes.browser_verify_candidates.length > 0) {
          btn.textContent = browserCheckingLabel;
          await runBrowserVerification(lastRes.browser_verify_candidates);
        }

        window.location.reload();
      } catch (err) {
        activeChunkLoop = false;
        btn.disabled = false;
        btn.textContent = idleButtonLabel;
      }
    });
  });

  const ignoringLabel = l10n.ignoringText || 'Saving...';
  const browserCheckingLabel = l10n.browserCheckingText || 'Checking from browser...';

  async function probeUrlFromBrowser(rawUrl) {
    let targetUrl = rawUrl;
    if (window.location.protocol === 'https:' && /^http:\/\//i.test(targetUrl)) {
      targetUrl = 'https://' + targetUrl.slice(7);
    }
    const ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
    const timer = ctrl ? window.setTimeout(() => ctrl.abort(), 6000) : null;
    try {
      await fetch(targetUrl, {
        method: 'GET',
        mode: 'no-cors',
        cache: 'no-store',
        redirect: 'follow',
        credentials: 'omit',
        signal: ctrl ? ctrl.signal : undefined,
      });
      return true;
    } catch (err) {
      return false;
    } finally {
      if (timer !== null) window.clearTimeout(timer);
    }
  }

  async function runBrowserVerification(candidates) {
    if (!Array.isArray(candidates) || candidates.length === 0) {
      return false;
    }
    const results = [];
    for (let i = 0; i < candidates.length; i += 1) {
      const item = candidates[i];
      if (!item || !item.id || !item.url) continue;
      const reachable = await probeUrlFromBrowser(item.url);
      results.push({ id: item.id, reachable });
    }
    if (results.length === 0) return false;

    let verifyRes = null;
    if (window.wp && window.wp.apiFetch) {
      verifyRes = await window.wp.apiFetch({
        path: '/sentinel-link-guard/v1/browser-verify',
        method: 'POST',
        data: { results },
      });
    } else if (l10n.restBrowserUrl) {
      const resp = await window.fetch(l10n.restBrowserUrl, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-WP-Nonce': l10n.restNonce || '',
        },
        body: JSON.stringify({ results }),
      });
      verifyRes = await resp.json().catch(() => null);
    }
    if (verifyRes) {
      applyLiveStatus(verifyRes);
    }
    return Number((verifyRes && verifyRes.resolved) || 0) > 0;
  }

  async function runTargetedCursorQueue(btn, endpointPath, activeLabel) {
    if (btn.disabled || activeChunkLoop || !window.wp || !window.wp.apiFetch) return;
    if (pollTimer !== null) {
      window.clearTimeout(pollTimer);
      pollTimer = null;
    }

    stopRequested = false;
    activeChunkLoop = true;
    const original = btn.textContent;
    btn.disabled = true;
    btn.textContent = activeLabel;

    try {
      let afterId = 0;
      let startNew = true;
      let safety = 0;
      let lastRes = null;

      while (safety < 150 && !stopRequested) {
        safety += 1;
        const res = await window.wp.apiFetch({
          path: endpointPath,
          method: 'POST',
          data: { after_id: afterId, start_new: startNew },
        });
        lastRes = res;
        startNew = false;
        applyLiveStatus(res);

        if (res && !res.stopped && res.has_more && Number(res.last_id || 0) > afterId) {
          afterId = Number(res.last_id);
          continue;
        }
        break;
      }

      if (lastRes && !lastRes.stopped && Array.isArray(lastRes.browser_verify_candidates) && lastRes.browser_verify_candidates.length > 0) {
        btn.textContent = browserCheckingLabel;
        await runBrowserVerification(lastRes.browser_verify_candidates);
      }

      activeChunkLoop = false;
      window.setTimeout(() => window.location.reload(), 400);
    } catch (err) {
      activeChunkLoop = false;
      btn.disabled = false;
      btn.textContent = original;
    }
  }

  document.querySelectorAll('.slg-recheck-pending').forEach((btn) => {
    btn.addEventListener('click', () => runTargetedCursorQueue(btn, '/sentinel-link-guard/v1/recheck-pending', recheckingLabel));
  });

  document.querySelectorAll('.slg-verify-unverified').forEach((btn) => {
    btn.addEventListener('click', () => runTargetedCursorQueue(btn, '/sentinel-link-guard/v1/verify-unverified', verifyingLabel));
  });

  document.querySelectorAll('.slg-browser-verify-now').forEach((btn) => {
    btn.addEventListener('click', async () => {
      if (btn.disabled || activeChunkLoop || !window.wp || !window.wp.apiFetch) return;
      btn.disabled = true;
      const orig = btn.textContent;
      btn.textContent = browserCheckingLabel;
      try {
        const status = await window.wp.apiFetch({ path: '/sentinel-link-guard/v1/status', method: 'GET' });
        await runBrowserVerification((status && status.browser_verify_candidates) || []);
        window.setTimeout(() => window.location.reload(), 350);
      } catch (err) {
        btn.disabled = false;
        btn.textContent = orig;
      }
    });
  });

  document.querySelectorAll('.slg-open-ignore').forEach((btn) => {
    btn.addEventListener('click', () => {
      const linkId = btn.getAttribute('data-link-id');
      if (!linkId) return;
      const panel = btn.closest('td')?.querySelector('[data-ignore-panel="' + linkId + '"]');
      if (!panel) return;
      panel.style.display = panel.style.display === 'none' ? 'flex' : 'none';
    });
  });

  document.querySelectorAll('.slg-ignore-preset').forEach((sel) => {
    sel.addEventListener('change', () => {
      const customWrap = sel.closest('.slg-ignore-panel')?.querySelector('.slg-ignore-custom-wrap');
      if (!customWrap) return;
      customWrap.style.display = sel.value === 'custom' ? 'inline-flex' : 'none';
    });
  });

  document.querySelectorAll('.slg-ignore-cancel').forEach((btn) => {
    btn.addEventListener('click', () => {
      const panel = btn.closest('.slg-ignore-panel');
      if (panel) panel.style.display = 'none';
    });
  });

  document.querySelectorAll('.slg-ignore-confirm').forEach((btn) => {
    btn.addEventListener('click', async () => {
      if (!window.wp || !window.wp.apiFetch || btn.disabled) return;
      const panel = btn.closest('.slg-ignore-panel');
      const linkId = Number(btn.getAttribute('data-link-id') || 0);
      if (!panel || linkId <= 0) return;

      const preset = panel.querySelector('.slg-ignore-preset');
      let durationHours = 168;
      if (preset && preset.value === 'custom') {
        const valEl = panel.querySelector('.slg-ignore-custom-val');
        const unitEl = panel.querySelector('.slg-ignore-custom-unit');
        const num = Math.max(1, Number((valEl && valEl.value) || 1));
        const unit = Math.max(1, Number((unitEl && unitEl.value) || 24));
        durationHours = num * unit;
      } else if (preset) {
        durationHours = Math.max(0, Number(preset.value));
      }

      btn.disabled = true;
      btn.textContent = ignoringLabel;
      try {
        const res = await window.wp.apiFetch({
          path: '/sentinel-link-guard/v1/ignore-link',
          method: 'POST',
          data: { link_id: linkId, duration_hours: durationHours },
        });
        applyLiveStatus(res);
        window.setTimeout(() => window.location.reload(), 300);
      } catch (err) {
        btn.disabled = false;
      }
    });
  });

  async function sendTestEmailRequest(recipients, btn) {
    if (window.wp && window.wp.apiFetch) {
      try {
        return await window.wp.apiFetch({
          path: '/sentinel-link-guard/v1/test-email',
          method: 'POST',
          data: { recipients },
        });
      } catch (restErr) {
        if (!l10n.ajaxUrl) {
          throw restErr;
        }
      }
    } else if (l10n.restTestUrl) {
      const restNonce = (btn && btn.getAttribute('data-nonce')) || l10n.restNonce || '';
      try {
        const resp = await window.fetch(l10n.restTestUrl, {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': restNonce,
          },
          body: JSON.stringify({ recipients }),
        });
        const json = await resp.json().catch(() => ({}));
        if (resp.ok) {
          return json;
        }
        if (!l10n.ajaxUrl) {
          throw new Error((json && json.message) || l10n.testEmailErrorText || 'Error');
        }
      } catch (fetchRestErr) {
        if (!l10n.ajaxUrl) {
          throw fetchRestErr;
        }
      }
    }

    const ajaxUrl = l10n.ajaxUrl || window.ajaxurl || '/wp-admin/admin-ajax.php';
    const ajaxNonce = (btn && btn.getAttribute('data-ajax-nonce')) || l10n.ajaxNonce || '';
    const body = new window.URLSearchParams();
    body.set('action', 'slg_send_test_email');
    body.set('nonce', ajaxNonce);
    body.set('recipients', recipients);

    const ajaxResp = await window.fetch(ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
      },
      body: body.toString(),
    });
    const ajaxJson = await ajaxResp.json().catch(() => null);
    if (!ajaxResp.ok || !ajaxJson || !ajaxJson.success) {
      const msg = (ajaxJson && ajaxJson.data && ajaxJson.data.message)
        || (ajaxJson && ajaxJson.message)
        || (l10n.testEmailErrorText || 'Error while sending test email.');
      throw new Error(msg);
    }
    return ajaxJson.data || { sent: true, message: 'OK' };
  }

  document.addEventListener('click', async (event) => {
    const target = event.target;
    if (!(target instanceof Element)) return;
    const btn = target.closest('.slg-send-test-email');
    if (!btn || btn.disabled) return;
    event.preventDefault();

    const input = document.querySelector('input[name="slg_settings[email_recipients]"]');
    const statusEl = (btn.closest('td') && btn.closest('td').querySelector('.slg-test-email-status'))
      || document.querySelector('.slg-test-email-status');
    const sendingTestLabel = l10n.sendingTestText || 'Sending test email...';
    const testIdleLabel = l10n.testEmailIdleText || 'Send test email';
    const testErrorLabel = l10n.testEmailErrorText || 'Error while sending test email.';

    btn.disabled = true;
    btn.textContent = sendingTestLabel;
    if (statusEl) {
      statusEl.textContent = sendingTestLabel;
      statusEl.style.color = 'var(--slg-muted)';
    }

    try {
      const res = await sendTestEmailRequest(input ? input.value : '', btn);
      const okMsg = (res && res.message) ? res.message : 'OK';
      if (statusEl) {
        statusEl.textContent = okMsg;
        statusEl.style.color = 'var(--slg-ok)';
      }
      showNoticeBanner(okMsg);
    } catch (err) {
      const errMsg = (err && err.message) ? err.message : testErrorLabel;
      if (statusEl) {
        statusEl.textContent = errMsg;
        statusEl.style.color = 'var(--slg-danger)';
      }
      showNoticeBanner(errMsg);
    } finally {
      btn.disabled = false;
      btn.textContent = testIdleLabel;
    }
  });

  // Re-confirmation window preset / custom controls & dedicated schedule timing note in Settings tab.
  const scanFreqSel = document.querySelector('select[name="slg_settings[scan_frequency]"]');
  const reconfirmPreset = document.querySelector('.slg-reconfirm-preset');
  const reconfirmCustomWrap = document.querySelector('.slg-reconfirm-custom-wrap');
  const reconfirmVal = document.querySelector('.slg-reconfirm-custom-val');
  const reconfirmUnit = document.querySelector('.slg-reconfirm-custom-unit');
  const reconfirmHidden = document.querySelector('.slg-reconfirm-hours-hidden');
  const reconfirmPreview = document.querySelector('.slg-reconfirm-preview');
  const reconfirmSchedule = document.querySelector('.slg-reconfirm-schedule');
  const reconfirmTimingNote = document.querySelector('[data-slg-timing-note]');

  function formatHoursLabel(hours) {
    const h = Math.max(1, Math.floor(Number(hours) || 24));
    const day = l10n.customDayUnit || 'day';
    const days = l10n.customDaysUnit || 'days';
    const hour = l10n.customHourUnit || 'hour';
    const hoursLbl = l10n.customHoursUnit || 'hours';
    const andWord = l10n.customAndWord || 'and';
    if (h % 24 === 0) {
      const d = h / 24;
      if (d === 1) return '24 ' + hoursLbl + ' (1 ' + day + ')';
      return d + ' ' + days + ' (' + h + ' ' + hoursLbl + ')';
    }
    if (h === 1) return '1 ' + hour;
    if (h > 24) {
      const d = Math.floor(h / 24);
      const rem = h % 24;
      return h + ' ' + hoursLbl + ' (' + d + ' ' + (d === 1 ? day : days) + ' ' + andWord + ' ' + rem + ' ' + (rem === 1 ? hour : hoursLbl) + ')';
    }
    return h + ' ' + hoursLbl;
  }

  function syncReconfirmTimingNote() {
    if (!reconfirmTimingNote || !reconfirmHidden) return;
    const windowH = Math.max(1, Number(reconfirmHidden.value) || 24);
    const scanFreq = scanFreqSel ? scanFreqSel.value : 'every_6_hours';
    const schedKey = reconfirmSchedule ? reconfirmSchedule.value : 'next_scan';
    const scanHoursMap = l10n.scanFreqHours || {};
    const pendingHoursMap = l10n.pendingScheduleHours || {};
    const scanLabels = l10n.scanFreqLabels || {};
    const pendingLabels = l10n.pendingScheduleLabels || {};

    const scanH = Number(scanHoursMap[scanFreq] || 6);
    const scanLbl = scanLabels[scanFreq] || scanFreq;
    const winLbl = formatHoursLabel(windowH);

    let isWarning = false;
    let text = '';

    if (schedKey === 'next_scan' || !pendingHoursMap[schedKey]) {
      if (windowH < scanH && l10n.timingWarnNextFmt) {
        isWarning = true;
        text = l10n.timingWarnNextFmt
          .replace('%window%', winLbl)
          .replace('%scan%', scanLbl)
          .replace('%scan_window%', formatHoursLabel(scanH))
          .replace('%window_short%', winLbl);
      } else if (l10n.timingOkNextFmt) {
        text = l10n.timingOkNextFmt
          .replace('%scan%', scanLbl)
          .replace('%window%', winLbl);
      }
    } else {
      const dedH = Number(pendingHoursMap[schedKey] || 24);
      const dedLbl = pendingLabels[schedKey] || schedKey;
      if (dedH > windowH && l10n.timingWarnDedFmt) {
        isWarning = true;
        text = l10n.timingWarnDedFmt
          .replace('%ded%', dedLbl)
          .replace('%window%', winLbl)
          .replace('%window_again%', winLbl);
      } else if (l10n.timingOkDedFmt) {
        text = l10n.timingOkDedFmt
          .replace('%ded%', dedLbl)
          .replace('%scan%', scanLbl)
          .replace('%window%', winLbl);
      }
    }

    if (text) {
      reconfirmTimingNote.textContent = text;
      reconfirmTimingNote.classList.toggle('is-warning', isWarning);
    }
  }

  function syncReconfirmControls() {
    if (!reconfirmPreset) return;
    const isCustom = reconfirmPreset.value === 'custom';
    if (reconfirmCustomWrap) {
      reconfirmCustomWrap.style.display = isCustom ? 'inline-flex' : 'none';
    }
    if (!isCustom) {
      if (reconfirmHidden) reconfirmHidden.value = String(Math.max(1, Number(reconfirmPreset.value) || 24));
      if (reconfirmPreview) reconfirmPreview.hidden = true;
      syncReconfirmTimingNote();
      return;
    }

    const rawVal = Math.max(1, Math.floor(Number((reconfirmVal && reconfirmVal.value) || 24)));
    const isDays = reconfirmUnit && reconfirmUnit.value === 'days';
    let totalHours = isDays ? rawVal * 24 : rawVal;
    const clamped = totalHours > 2160;
    if (clamped) totalHours = 2160;

    if (reconfirmHidden) reconfirmHidden.value = String(totalHours);
    if (reconfirmPreview) {
      const unitWord = isDays
        ? (rawVal === 1 ? (l10n.customDayUnit || 'day') : (l10n.customDaysUnit || 'days'))
        : (rawVal === 1 ? (l10n.customHourUnit || 'hour') : (l10n.customHoursUnit || 'hours'));
      const label = rawVal + ' ' + unitWord;
      const fmt = l10n.customPreviewFmt || 'Selected custom period: %label% (%hours% hours). Remember to save.';
      reconfirmPreview.textContent = fmt
        .replace('%label%', label)
        .replace('%hours%', String(totalHours))
        + (clamped ? ' ' + (l10n.customMaxNote || 'Maximum allowed: 90 days (2160 hours).') : '');
      reconfirmPreview.hidden = false;
    }
    syncReconfirmTimingNote();
  }

  if (reconfirmPreset) {
    reconfirmPreset.addEventListener('change', syncReconfirmControls);
    if (reconfirmVal) reconfirmVal.addEventListener('input', syncReconfirmControls);
    if (reconfirmUnit) reconfirmUnit.addEventListener('change', syncReconfirmControls);
  }
  if (scanFreqSel) scanFreqSel.addEventListener('change', syncReconfirmTimingNote);
  if (reconfirmSchedule) reconfirmSchedule.addEventListener('change', syncReconfirmTimingNote);

  // Highlight and scroll smoothly to targeted settings row when navigated via hash anchor.
  const highlightHashes = ['#slg-reconfirm-setting', '#slg-reconfirm-schedule-setting'];
  function applySettingHashHighlight() {
    const hash = window.location.hash;
    if (!highlightHashes.includes(hash)) return;
    const row = document.querySelector(hash);
    if (!row) return;
    document.querySelectorAll('.slg-setting-highlight').forEach((el) => el.classList.remove('slg-setting-highlight'));
    row.classList.add('slg-setting-highlight');
    window.setTimeout(() => {
      row.scrollIntoView({ behavior: 'smooth', block: 'center' });
      const firstControl = row.querySelector('select, input:not([type="hidden"])');
      if (firstControl && typeof firstControl.focus === 'function') {
        firstControl.focus({ preventScroll: true });
      }
    }, 80);
  }
  applySettingHashHighlight();
  window.addEventListener('hashchange', applySettingHashHighlight);

  // Exceptions tab: dynamic placeholders/hints and permanent vs temporary duration controls.
  const excTypeSel = document.querySelector('.slg-exc-type');
  const excValInput = document.querySelector('.slg-exc-value');
  const excHintEl = document.querySelector('.slg-exc-hint');
  const excHints = l10n.excRuleHints || {};

  function syncExceptionTypeHint() {
    if (!excTypeSel) return;
    const meta = excHints[excTypeSel.value];
    if (!meta) return;
    if (excValInput && meta.placeholder) excValInput.setAttribute('placeholder', meta.placeholder);
    if (excHintEl && meta.hint) excHintEl.textContent = meta.hint;
  }

  if (excTypeSel) {
    excTypeSel.addEventListener('change', syncExceptionTypeHint);
    syncExceptionTypeHint();
  }

  const excDurMode = document.querySelector('.slg-exc-duration-mode');
  const excTempWrap = document.querySelector('.slg-exc-temp-wrap');
  const excTempPreset = document.querySelector('.slg-exc-temp-preset');
  const excCustomWrap = document.querySelector('.slg-exc-custom-wrap');

  function syncExceptionDuration() {
    if (!excDurMode) return;
    const isTemp = excDurMode.value === 'temporary';
    if (excTempWrap) excTempWrap.style.display = isTemp ? 'inline-flex' : 'none';
    if (excCustomWrap) {
      excCustomWrap.style.display = (isTemp && excTempPreset && excTempPreset.value === 'custom') ? 'inline-flex' : 'none';
    }
  }

  if (excDurMode) {
    excDurMode.addEventListener('change', syncExceptionDuration);
    if (excTempPreset) excTempPreset.addEventListener('change', syncExceptionDuration);
    syncExceptionDuration();
  }

  // Settings tab: warn before switching tabs or leaving the page with unsaved changes.
  const settingsForm = document.querySelector('.slg-settings-card');
  const unsavedBar = document.querySelector('[data-slg-unsaved-bar]');
  const unsavedModal = document.querySelector('[data-slg-unsaved-modal]');
  const modalStayBtn = document.querySelector('[data-slg-modal-stay]');
  const modalLeaveBtn = document.querySelector('[data-slg-modal-leave]');

  if (settingsForm) {
    const ignoredNames = new Set(['_wpnonce', '_wp_http_referer', 'option_page', 'action', 'submit']);
    let pendingLeaveUrl = '';
    let isSubmittingSettings = false;
    let isDirty = false;

    function serializeSettingsForm() {
      const pairs = [];
      const controls = settingsForm.querySelectorAll('input, select, textarea');
      controls.forEach((el) => {
        const name = el.getAttribute('name');
        if (!name || ignoredNames.has(name) || el.disabled) return;
        const type = (el.getAttribute('type') || '').toLowerCase();
        if (type === 'submit' || type === 'button' || type === 'reset') return;
        if (type === 'checkbox' || type === 'radio') {
          pairs.push(name + '=' + (el.checked ? '1' : '0'));
        } else {
          pairs.push(name + '=' + String(el.value));
        }
      });
      return pairs.join('&');
    }

    const initialSnapshot = serializeSettingsForm();

    function updateDirtyState() {
      isDirty = !isSubmittingSettings && serializeSettingsForm() !== initialSnapshot;
      if (unsavedBar) unsavedBar.hidden = !isDirty;
    }

    function openUnsavedModal(targetUrl) {
      pendingLeaveUrl = targetUrl;
      if (unsavedModal) {
        unsavedModal.hidden = false;
        if (modalStayBtn && typeof modalStayBtn.focus === 'function') {
          modalStayBtn.focus();
        }
      }
    }

    function closeUnsavedModal() {
      pendingLeaveUrl = '';
      if (unsavedModal) unsavedModal.hidden = true;
    }

    settingsForm.addEventListener('input', updateDirtyState);
    settingsForm.addEventListener('change', updateDirtyState);

    settingsForm.addEventListener('submit', () => {
      isSubmittingSettings = true;
      isDirty = false;
      if (unsavedBar) unsavedBar.hidden = true;
      closeUnsavedModal();
    });

    if (modalStayBtn) {
      modalStayBtn.addEventListener('click', () => {
        closeUnsavedModal();
        if (unsavedBar && !unsavedBar.hidden) {
          unsavedBar.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
      });
    }

    if (modalLeaveBtn) {
      modalLeaveBtn.addEventListener('click', () => {
        const dest = pendingLeaveUrl;
        isSubmittingSettings = true;
        isDirty = false;
        closeUnsavedModal();
        if (dest) {
          window.location.href = dest;
        }
      });
    }

    if (unsavedModal) {
      unsavedModal.addEventListener('click', (event) => {
        if (event.target === unsavedModal) {
          closeUnsavedModal();
        }
      });
    }

    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && unsavedModal && !unsavedModal.hidden) {
        closeUnsavedModal();
      }
    });

    document.addEventListener('click', (event) => {
      if (!isDirty || isSubmittingSettings) return;
      if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }
      const target = event.target;
      if (!(target instanceof Element)) return;
      const link = target.closest('a[href]');
      if (!link) return;
      if (link.closest('[data-slg-unsaved-modal]')) return;

      const rawHref = (link.getAttribute('href') || '').trim();
      if (!rawHref || rawHref.startsWith('#') || /^javascript:/i.test(rawHref)) return;
      if ((link.getAttribute('target') || '').toLowerCase() === '_blank') return;

      event.preventDefault();
      openUnsavedModal(link.href);
    });

    window.addEventListener('beforeunload', (event) => {
      if (!isDirty || isSubmittingSettings) return;
      event.preventDefault();
      event.returnValue = l10n.unsavedBeforeUnload || '';
      return l10n.unsavedBeforeUnload || '';
    });
  }
});
