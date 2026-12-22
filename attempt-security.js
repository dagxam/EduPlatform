const AttemptSecurity = (() => {
  let state = null;
  let heartbeatTimer = null;
  let focusLossTimer = null;
  let focusLostSince = null;
  let focusWasEditing = false;
  let wasFullscreen = false;
  const HEARTBEAT_MIN_MS = 25000;
  const HEARTBEAT_JITTER_MS = 10000;
  // Brief visible blur can be a system/keyboard dialog, not a confirmed exit.
  const FOCUS_LOSS_GRACE_MS = 1000;
  let hiddenHandled = false;

  async function sendEvent(eventType, keepalive = false) {
    if (!state) return null;
    const current=state;
    const response = await fetch('./api/attempts/security-event.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ attempt_id: state.attemptId, event_type: eventType }),
      keepalive
    });
    const data = await response.json().catch(() => null);
    if (state===current && data?.terminated) {
      const callback = state?.onTerminated;
      stop();
      callback?.(data.result || null, data?.reason || null);
    }
    return data;
  }

  function scheduleHeartbeat(delay = null) {
    if (!state) return;
    if (heartbeatTimer) window.clearTimeout(heartbeatTimer);
    const nextDelay = delay ?? (HEARTBEAT_MIN_MS + Math.floor(Math.random() * HEARTBEAT_JITTER_MS));
    const current=state;
    heartbeatTimer = window.setTimeout(async () => {
      await heartbeat();
      if(state===current)scheduleHeartbeat();
    }, nextDelay);
  }

  async function heartbeat() {
    if (!state || document.hidden && isStrict()) return;
    const current=state;
    if(current.locked) { current.onHidden?.(current.lockReason||'hidden'); return; }
    try {
      const response = await fetch('./api/attempts/heartbeat.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ attempt_id: state.attemptId })
      });
      const data = await response.json().catch(() => null);
      if (state===current && response.ok && data?.active === false) {
        const callback = state.onTerminated;
        stop();
        callback?.(data?.result || null, data?.reason || null);
      }
    } catch {
      // Temporary connection errors must not destroy a valid attempt locally.
    }
  }

  function clearFocusTimers() {
    if (focusLossTimer) window.clearTimeout(focusLossTimer);
    focusLossTimer = null;
    focusLostSince = null;
    focusWasEditing = false;
  }

  function fullscreenActive() {
    return Boolean(document.fullscreenElement || document.webkitFullscreenElement);
  }

  function touchTextEditing() {
    // A soft keyboard/IME may temporarily take focus while a text editor remains active.
    // Avoid claiming that this ambiguous signal proves the student opened another app.
    if (!(typeof navigator !== 'undefined' && Number(navigator.maxTouchPoints || 0)>0)) return false;
    const element = document.activeElement;
    if (!element) return false;
    const tag = String(element.tagName || '').toUpperCase();
    return element.isContentEditable || tag === 'TEXTAREA' || tag === 'SELECT'
      || (tag === 'INPUT' && ['text','search','email','tel','url','number','password'].includes(String(element.type || 'text').toLowerCase()));
  }

  function isStrict() {
    return String(state?.focusPolicy || 'allow') === 'strict';
  }

  function terminateForFocusLoss(eventType = 'hidden') {
    if (!state || hiddenHandled || !isStrict()) return;
    hiddenHandled = true;
    state.locked = true;
    state.lockReason = eventType;
    clearFocusTimers();
    // Send an explicit, sticky terminal signal separately from the answer snapshot.
    // A mobile browser may suspend immediately, so never wait for a hidden timer.
    const terminalEvent = ({blur:'blur_exit',fullscreen:'fullscreen_exit',pagehide:'page_exit'})[eventType] || 'hidden_exit';
    sendEvent(terminalEvent, true).catch(() => {});
    state.onLocked?.(eventType);
    state.onHidden?.(eventType);
  }

  function handleVisibility() {
    if (!state) return;
    if (document.hidden) {
      if (isStrict()) terminateForFocusLoss('hidden');
      else sendEvent('hidden', true).catch(() => {});
      return;
    }

    if (state.locked) {
      state.onHidden?.(state.lockReason||'hidden');
      heartbeat();
      return;
    }

    if (isStrict() && focusLostSince!==null && !focusWasEditing && !document.hasFocus()
      && Date.now()-focusLostSince >= FOCUS_LOSS_GRACE_MS) {
      terminateForFocusLoss('blur');
      return;
    }
    hiddenHandled = false;
    sendEvent('visible').catch(() => {});
    heartbeat();
  }

  function handleWindowBlur() {
    if (!state || state.locked) return;
    if (focusLostSince===null) {
      focusLostSince=Date.now();
      focusWasEditing=touchTextEditing();
    }
    if (focusLossTimer) window.clearTimeout(focusLossTimer);
    focusLossTimer = window.setTimeout(() => {
      focusLossTimer=null;
      if (!state || document.hasFocus()) return;
      if (isStrict() && document.hidden) { terminateForFocusLoss('hidden'); return; }
      if (isStrict() && !focusWasEditing) { terminateForFocusLoss('blur'); return; }
      sendEvent('blur', true).catch(() => {});
    }, FOCUS_LOSS_GRACE_MS);
  }

  function handleWindowFocus() {
    if (!state) return;
    if (state.locked) {state.onHidden?.(state.lockReason || 'hidden');return;}
    const elapsed=focusLostSince===null?0:Date.now()-focusLostSince;
    // Timers can be frozen in suspended/nonfocused documents.
    if (isStrict() && !focusWasEditing && elapsed>=FOCUS_LOSS_GRACE_MS) {
      terminateForFocusLoss('blur');return;
    }
    clearFocusTimers();
    hiddenHandled = false;
    sendEvent('focus').catch(() => {});
  }

  function handlePageHide(event) {
    if (!state) return;
    if (isStrict()) terminateForFocusLoss('pagehide');
    else if (!event.persisted) sendEvent('hidden', true).catch(() => {});
  }

  function handleFullscreenChange() {
    if (!state || state.locked) return;
    const active=fullscreenActive();
    if (wasFullscreen && !active && isStrict()) terminateForFocusLoss('fullscreen');
    wasFullscreen=active;
  }

  function handleReconnect(){if(state&&!document.hidden){handleVisibility();}}


  function start({ attemptId, focusPolicy = 'allow', onLocked = null, onHidden = null, onTerminated = null }) {
    stop();
    state = {
      attemptId: Number(attemptId),
      focusPolicy: String(focusPolicy || 'allow'),
      locked: false,
      onLocked,
      onHidden,
      onTerminated
    };

    wasFullscreen=fullscreenActive();
    document.addEventListener('visibilitychange', handleVisibility);
    document.addEventListener('fullscreenchange', handleFullscreenChange);
    document.addEventListener('webkitfullscreenchange', handleFullscreenChange);
    window.addEventListener('blur', handleWindowBlur);
    window.addEventListener('focus', handleWindowFocus);
    window.addEventListener('pagehide', handlePageHide);
    window.addEventListener('online',handleReconnect);
    window.addEventListener('pageshow',handleReconnect);
    if (document.hidden && isStrict()) terminateForFocusLoss('hidden');
    else heartbeat();
    scheduleHeartbeat(25000 + Math.floor(Math.random() * 5000));
  }

  function stop() {
    document.removeEventListener('visibilitychange', handleVisibility);
    document.removeEventListener('fullscreenchange', handleFullscreenChange);
    document.removeEventListener('webkitfullscreenchange', handleFullscreenChange);
    window.removeEventListener('blur', handleWindowBlur);
    window.removeEventListener('focus', handleWindowFocus);
    window.removeEventListener('pagehide', handlePageHide);
    window.removeEventListener('online',handleReconnect);
    window.removeEventListener('pageshow',handleReconnect);
    if (heartbeatTimer) window.clearTimeout(heartbeatTimer);
    clearFocusTimers();
    heartbeatTimer = null;
    state = null;
    hiddenHandled = false;
    wasFullscreen = false;
  }

  function isLocked() {
    return Boolean(state?.locked);
  }

  return { start, stop, isLocked };
})();
