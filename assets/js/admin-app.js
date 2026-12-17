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

        while (safetyCounter < 250 && !stopRequested) {
          safetyCounter += 1;
          const res = await runChunk(startNew);
          startNew = false;

          if (res && !res.stopped && (res.status === 'in_progress' || res.scan_status === 'running')) {
            continue;
          }
          break;
        }

        window.location.reload();
      } catch (err) {
        activeChunkLoop = false;
        btn.disabled = false;
        btn.textContent = idleButtonLabel;
      }
    });
  });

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

      while (safety < 150 && !stopRequested) {
        safety += 1;
        const res = await window.wp.apiFetch({
          path: endpointPath,
          method: 'POST',
          data: { after_id: afterId, start_new: startNew },
        });
        startNew = false;
        applyLiveStatus(res);

        if (res && !res.stopped && res.has_more && Number(res.last_id || 0) > afterId) {
          afterId = Number(res.last_id);
          continue;
        }
        break;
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
});
