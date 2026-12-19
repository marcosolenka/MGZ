let sharedAudioCtx = null;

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

/**
 * RN16: Sinal sonoro padrão embutido (fallback) sintetizado via Web Audio API ("ding-dong").
 */
export async function playDefaultChime() {
  const ctx = getAudioContext();
  if (!ctx) return { ok: false, blocked: false, usedFallback: true };

  try {
    if (ctx.state === 'suspended') {
      await ctx.resume();
    }
    if (ctx.state !== 'running') {
      return { ok: false, blocked: true, usedFallback: true };
    }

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

    return { ok: true, blocked: false, usedFallback: true };
  } catch (err) {
    const blocked = err?.name === 'NotAllowedError';
    return { ok: false, blocked, usedFallback: true };
  }
}

/**
 * RF37 / RN16: Reproduz áudio personalizado configurado pelo Root, com fallback automático para o som padrão.
 */
export async function playAlertSound(customUrl) {
  const url = typeof customUrl === 'string' ? customUrl.trim() : '';
  if (!url) {
    return playDefaultChime();
  }

  try {
    const audio = new Audio(url);
    audio.preload = 'auto';
    await audio.play();
    return { ok: true, blocked: false, usedFallback: false };
  } catch (err) {
    if (err?.name === 'NotAllowedError') {
      return { ok: false, blocked: true, usedFallback: false };
    }
    // Falha ao carregar ou decodificar o áudio personalizado -> fallback automático (RN16)
    return playDefaultChime();
  }
}
