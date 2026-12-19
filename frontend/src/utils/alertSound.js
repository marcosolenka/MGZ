let sharedAudioCtx = null;
let activeAudioEl = null;

function getAudioContext() {
  if (typeof window === 'undefined') return null;
  const AudioCtx = window.AudioContext || window.webkitAudioContext;
  if (!AudioCtx) return null;
  if (!sharedAudioCtx) {
    sharedAudioCtx = new AudioCtx();
  }
  return sharedAudioCtx;
}

export async function unlockAudio() {
  const ctx = getAudioContext();
  if (ctx && ctx.state === 'suspended') {
    try {
      await ctx.resume();
    } catch {
      return false;
    }
  }
  return true;
}

function scheduleEndCallback(startedAt, minDurationMs, onEnd) {
  if (typeof onEnd !== 'function') return;
  const elapsed = Date.now() - startedAt;
  const remaining = Math.max(0, minDurationMs - elapsed);
  if (remaining === 0) {
    onEnd();
  } else {
    setTimeout(onEnd, remaining);
  }
}

/**
 * RN16: Sinal sonoro padrão embutido (fallback) sintetizado via Web Audio API ("ding-dong").
 */
export async function playDefaultChime({ onStart, onEnd, minDurationMs = 2200 } = {}) {
  const startedAt = Date.now();
  const ctx = getAudioContext();
  if (!ctx) {
    if (typeof onStart === 'function') onStart();
    scheduleEndCallback(startedAt, minDurationMs, onEnd);
    return { ok: false, blocked: false, usedFallback: true };
  }

  try {
    if (ctx.state === 'suspended') {
      await ctx.resume();
    }
    if (ctx.state !== 'running') {
      if (typeof onStart === 'function') onStart();
      scheduleEndCallback(startedAt, minDurationMs, onEnd);
      return { ok: false, blocked: true, usedFallback: true };
    }

    if (typeof onStart === 'function') onStart();

    const now = ctx.currentTime;
    const notes = [
      { freq: 880, start: 0, dur: 0.24, gain: 0.26 },
      { freq: 1174.66, start: 0.18, dur: 0.42, gain: 0.28 },
    ];

    notes.forEach(({ freq, start, dur, gain }) => {
      const osc = ctx.createOscillator();
      const env = ctx.createGain();
      osc.type = 'sine';
      osc.frequency.setValueAtTime(freq, now + start);

      env.gain.setValueAtTime(0.0001, now + start);
      env.gain.exponentialRampToValueAtTime(gain, now + start + 0.02);
      env.gain.exponentialRampToValueAtTime(0.0001, now + start + dur);

      osc.connect(env);
      env.connect(ctx.destination);
      osc.start(now + start);
      osc.stop(now + start + dur + 0.02);
    });

    const chimeDurationMs = 650;
    setTimeout(() => {
      scheduleEndCallback(startedAt, minDurationMs, onEnd);
    }, chimeDurationMs);

    return { ok: true, blocked: false, usedFallback: true };
  } catch (err) {
    const blocked = err?.name === 'NotAllowedError';
    if (typeof onStart === 'function') onStart();
    scheduleEndCallback(startedAt, minDurationMs, onEnd);
    return { ok: false, blocked, usedFallback: true };
  }
}

/**
 * RF37 / RN16: Reproduz áudio personalizado configurado pelo Root, com fallback automático para o som padrão.
 * Sincroniza callbacks onStart/onEnd com a duração real do áudio (respeitando minDurationMs para efeito visual).
 */
export async function playAlertSound(customUrl, { onStart, onEnd, minDurationMs = 2200 } = {}) {
  const url = typeof customUrl === 'string' ? customUrl.trim() : '';
  if (!url) {
    return playDefaultChime({ onStart, onEnd, minDurationMs });
  }

  // Interrompe áudio anterior se uma nova chamada/rechamada disparar enquanto ainda tocava
  if (activeAudioEl) {
    try {
      activeAudioEl.pause();
      activeAudioEl.currentTime = 0;
    } catch {
      // ignora
    }
    activeAudioEl = null;
  }

  const startedAt = Date.now();
  let ended = false;
  let safetyTimer = null;

  const finishOnce = () => {
    if (ended) return;
    ended = true;
    if (safetyTimer) {
      clearTimeout(safetyTimer);
      safetyTimer = null;
    }
    scheduleEndCallback(startedAt, minDurationMs, onEnd);
  };

  try {
    const audio = new Audio(url);
    audio.preload = 'auto';
    activeAudioEl = audio;

    audio.addEventListener(
      'ended',
      () => {
        if (activeAudioEl === audio) activeAudioEl = null;
        finishOnce();
      },
      { once: true }
    );

    audio.addEventListener(
      'loadedmetadata',
      () => {
        if (Number.isFinite(audio.duration) && audio.duration > 0) {
          if (safetyTimer) clearTimeout(safetyTimer);
          safetyTimer = setTimeout(finishOnce, Math.ceil(audio.duration * 1000) + 600);
        }
      },
      { once: true }
    );

    await audio.play();
    if (typeof onStart === 'function') onStart();
    if (!safetyTimer) {
      const fallbackMs =
        Number.isFinite(audio.duration) && audio.duration > 0
          ? Math.ceil(audio.duration * 1000) + 600
          : 30000;
      safetyTimer = setTimeout(finishOnce, fallbackMs);
    }
    return { ok: true, blocked: false, usedFallback: false };
  } catch (err) {
    if (err?.name === 'NotAllowedError') {
      if (typeof onStart === 'function') onStart();
      finishOnce();
      return { ok: false, blocked: true, usedFallback: false };
    }
    // Falha ao carregar ou decodificar o áudio personalizado -> fallback automático (RN16)
    return playDefaultChime({ onStart, onEnd, minDurationMs });
  }
}
