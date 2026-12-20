/* Sonidos de Juegos con Amigos: todo sintetizado con Web Audio, sin archivos.
   Uso: Sonidos.click(), Sonidos.silbato(), Sonidos.gol(), etc. Se silencia con Sonidos.toggle(). */
const Sonidos = (() => {
  let ctx = null, master = null;
  let on = (() => { try { return localStorage.getItem('juegos_sonido') !== 'off'; } catch (e) { return true; } })();
  const get = () => {
    if (!on) return null;
    if (!ctx) {
      const C = window.AudioContext || window.webkitAudioContext; if (!C) return null;
      ctx = new C(); master = ctx.createGain(); master.gain.value = .6; master.connect(ctx.destination);
    }
    if (ctx.state === 'suspended') ctx.resume();
    return ctx;
  };
  const hz = m => 440 * Math.pow(2, (m - 69) / 12);
  function nota(t, m, d, tipo = 'square', vol = .1, glis = 0) {
    const o = ctx.createOscillator(), g = ctx.createGain();
    o.type = tipo; o.frequency.setValueAtTime(hz(m), t);
    if (glis) o.frequency.exponentialRampToValueAtTime(hz(m + glis), t + d);
    g.gain.setValueAtTime(.0001, t); g.gain.exponentialRampToValueAtTime(vol, t + .012); g.gain.exponentialRampToValueAtTime(.0001, t + d);
    o.connect(g); g.connect(master); o.start(t); o.stop(t + d + .03);
  }
  function ruido(t, d, vol, desde, hasta, tipo = 'bandpass') {
    const len = Math.floor(ctx.sampleRate * d), b = ctx.createBuffer(1, len, ctx.sampleRate), x = b.getChannelData(0);
    for (let i = 0; i < len; i++) x[i] = Math.random() * 2 - 1;
    const s = ctx.createBufferSource(), f = ctx.createBiquadFilter(), g = ctx.createGain();
    f.type = tipo; f.Q.value = .8; f.frequency.setValueAtTime(desde, t); f.frequency.exponentialRampToValueAtTime(hasta, t + d);
    g.gain.setValueAtTime(.0001, t); g.gain.exponentialRampToValueAtTime(vol, t + Math.min(.15, d / 4)); g.gain.exponentialRampToValueAtTime(.0001, t + d);
    s.buffer = b; s.connect(f); f.connect(g); g.connect(master); s.start(t);
  }
  // silbato de árbitro: tono agudo con vibrato rápido
  function pito(t, d) {
    const o = ctx.createOscillator(), lfo = ctx.createOscillator(), lg = ctx.createGain(), g = ctx.createGain();
    o.type = 'sine'; o.frequency.value = 2900; lfo.frequency.value = 38; lg.gain.value = 140;
    lfo.connect(lg); lg.connect(o.frequency);
    g.gain.setValueAtTime(.0001, t); g.gain.exponentialRampToValueAtTime(.16, t + .02); g.gain.setValueAtTime(.16, t + d - .04); g.gain.exponentialRampToValueAtTime(.0001, t + d);
    o.connect(g); g.connect(master); o.start(t); lfo.start(t); o.stop(t + d + .02); lfo.stop(t + d + .02);
  }
  const ya = () => { const c = get(); return c ? c.currentTime + .015 : null; };
  return {
    click()   { const t = ya(); if (t == null) return; nota(t, 76, .05, 'triangle', .14); nota(t + .035, 88, .07, 'triangle', .1); },
    elegir()  { const t = ya(); if (t == null) return; [72, 76, 79, 84].forEach((m, i) => nota(t + i * .055, m, .16, 'square', .07)); },
    carta()   { const t = ya(); if (t == null) return; ruido(t, .22, .25, 600, 5000); nota(t + .12, 84, .18, 'triangle', .08); },
    voto()    { const t = ya(); if (t == null) return; nota(t, 67, .08, 'square', .08); nota(t + .07, 79, .14, 'square', .08); },
    silbato() { const t = ya(); if (t == null) return; pito(t, .18); pito(t + .26, .5); },
    gol()     { const t = ya(); if (t == null) return; ruido(t, 1.8, .35, 400, 1400); [60, 64, 67, 72].forEach((m, i) => nota(t + .1 + i * .1, m, i === 3 ? .6 : .14, 'square', .09)); },
    error()   { const t = ya(); if (t == null) return; nota(t, 55, .25, 'sawtooth', .09, -2); nota(t + .25, 50, .5, 'sawtooth', .09, -4); },
    ganar()   { const t = ya(); if (t == null) return; [[67,0,.12],[72,.12,.12],[76,.24,.12],[79,.36,.3],[76,.7,.12],[79,.82,.7]].forEach(([m,d,l]) => { nota(t + d, m, l, 'square', .09); nota(t + d, m - 12, l, 'triangle', .12); }); ruido(t + .8, 1.4, .2, 500, 1500); },
    perder()  { const t = ya(); if (t == null) return; [[67,0,.3],[66,.32,.3],[65,.64,.3],[64,.96,.8]].forEach(([m,d,l]) => nota(t + d, m, l, 'triangle', .14, d > .9 ? -1 : 0)); },
    // ¡Atrapamos al impostor! hinchada gritando gol + fanfarria en mayor
    atrapado() { const t = ya(); if (t == null) return; ruido(t, 2.4, .4, 350, 1600); pito(t, .12); pito(t + .18, .12); pito(t + .36, .6);
      [[60,.5,.14],[64,.64,.14],[67,.78,.14],[72,.92,.3],[67,1.24,.14],[72,1.38,.9]].forEach(([m,d,l]) => { nota(t + d, m, l, 'square', .1); nota(t + d, m + 7, l, 'triangle', .06); nota(t + d, m - 12, l, 'triangle', .12); }); },
    // Gana el impostor: risa malvada (ja-ja-ja que baja) + acorde menor oscuro
    impostorGana() { const t = ya(); if (t == null) return;
      [0, .16, .32, .48, .64].forEach((d, i) => nota(t + d, 70 - i * 2, .13, 'sawtooth', .09, -1));
      [[46,.9],[49,.9],[53,.9],[58,.9]].forEach(([m,d]) => nota(t + d, m, 1.6, 'sawtooth', .06));
      nota(t + .9, 34, 1.8, 'triangle', .22, -2); },
    mensaje() { const t = ya(); if (t == null) return; nota(t, 81, .07, 'sine', .12); nota(t + .06, 88, .1, 'sine', .09); },
    pitoCorto() { const t = ya(); if (t == null) return; pito(t, .35); },
    unlock()  { get(); },
    get on()  { return on; },
    toggle()  { on = !on; try { localStorage.setItem('juegos_sonido', on ? 'on' : 'off'); } catch (e) {} if (on) get(); else if (ctx) ctx.suspend(); return on; }
  };
})();
// los celulares solo dejan sonar después de un toque
document.addEventListener('pointerdown', () => Sonidos.unlock(), { passive: true });
