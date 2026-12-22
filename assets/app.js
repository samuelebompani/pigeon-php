(() => {
  'use strict';

  const CHAT_POLL_MS = 2500;
  const CHAT_HIDDEN_POLL_MS = 10000;
  const HOME_POLL_MS = 15000;
  const MAX_BACKOFF_MS = 30000;
  const SCROLL_RESTORE_KEY = 'pigeon.scrollRestore';
  const SCROLL_RESTORE_MAX_AGE_MS = 15000;
  const PUSH_SYNC_KEY = 'pigeon.push.sync';
  const PUSH_SYNC_TTL_MS = 24 * 60 * 60 * 1000;
  const i18nMeta = document.querySelector('meta[name="pigeon-i18n"]');
  let I18N = { locale: 'it', strings: {} };
  try {
    if (i18nMeta && i18nMeta.content) {
      const parsed = JSON.parse(i18nMeta.content);
      if (parsed && typeof parsed === 'object') {
        I18N = {
          locale: parsed.locale === 'en' ? 'en' : 'it',
          strings: parsed.strings && typeof parsed.strings === 'object' ? parsed.strings : {},
        };
      }
    }
  } catch (error) {
    // Se il payload non è leggibile restano le chiavi come fallback.
  }
  const LOCALE = I18N.locale;
  const TIME_LOCALE = LOCALE === 'en' ? 'en-GB' : 'it-IT';

  function t(key, params = {}) {
    const strings = I18N.strings;
    let text = Object.prototype.hasOwnProperty.call(strings, key) ? strings[key] : key;
    Object.keys(params).forEach((name) => {
      text = text.split(':' + name).join(String(params[name]));
    });
    return text;
  }

  const PERSONALITIES = {
    grumpy: t('pigeon.personality_grumpy'),
    affectionate: t('pigeon.personality_affectionate'),
    chaotic: t('pigeon.personality_chaotic'),
    lazy: t('pigeon.personality_lazy'),
    dramatic: t('pigeon.personality_dramatic'),
  };

  const lottieStages = new WeakMap();
  const pigeonLottieJsonCache = new Map();
  const reduceMotionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');
  const FLIGHT_ABORT = Symbol('flight-abort');
  const pushState = { active: false, registration: null };

  restoreScrollSnapshot();
  initFlashes();
  initFormStability();
  initBrowserNotifications();
  initGlobalNotifications();
  initTotpQr();
  const pwaNav = initPwaNavigation();
  initPwa();
  initPigeonFlight();
  initInvite();
  initAvatarPreview();
  initStaticPigeonLotties();

  const chat = document.querySelector('[data-chat]');
  const home = document.querySelector('[data-home]');
  if (chat) {
    initChat(chat);
  }
  if (home) {
    initHome(home);
  }

  // --- Utility ------------------------------------------------------------

  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) {
      node.className = className;
    }
    if (text !== undefined) {
      node.textContent = text;
    }
    return node;
  }

  // --- Stabilità del layout: avvisi e posizione dopo un'azione ------------

  function initFlashes() {
    document.querySelectorAll('.flash').forEach((flash) => {
      if (!(flash instanceof HTMLElement)) {
        return;
      }
      const close = el('button', 'flash-close', '×');
      close.type = 'button';
      close.setAttribute('aria-label', t('js.dismiss'));
      close.title = t('js.dismiss');

      const dismiss = () => {
        if (flash.classList.contains('is-hiding')) {
          return;
        }
        flash.classList.add('is-hiding');
        window.setTimeout(() => flash.remove(), reduceMotionQuery.matches ? 0 : 220);
      };
      close.addEventListener('click', dismiss);
      flash.appendChild(close);

      // Gli esiti positivi spariscono da soli; gli errori restano finché non
      // vengono letti o chiusi.
      if (flash.classList.contains('flash-success') || flash.classList.contains('flash-info')) {
        const timer = window.setTimeout(dismiss, 5500);
        flash.addEventListener('mouseenter', () => window.clearTimeout(timer), { once: true });
        flash.addEventListener('focusin', () => window.clearTimeout(timer), { once: true });
      }
    });
  }

  function initFormStability() {
    // Anche fuori dalla PWA installata i form POST ricaricano la pagina:
    // salviamo qui la posizione prima che il browser navighi, così al ritorno
    // i blocchi restano dove l'utente li aveva lasciati.
    document.addEventListener('submit', (event) => {
      if (event.defaultPrevented) {
        return;
      }
      const form = event.target;
      if (!(form instanceof HTMLFormElement)) {
        return;
      }
      if (form.target && form.target !== '_self') {
        return;
      }
      const method = (form.getAttribute('method') || 'get').toLowerCase();
      if (method !== 'post') {
        return;
      }
      const rawAction = form.getAttribute('action');
      if (rawAction === null) {
        return;
      }
      let actionUrl;
      try {
        actionUrl = new URL(rawAction || location.href, location.href);
      } catch (error) {
        return;
      }
      if (actionUrl.origin !== location.origin || !/^https?:$/.test(actionUrl.protocol)) {
        return;
      }
      saveScrollSnapshot(actionUrl, captureScrollSnapshot());
    });
  }

  function captureScrollSnapshot() {
    const anchors = [];
    document.querySelectorAll('[data-anchor-id]').forEach((node) => {
      const rect = node.getBoundingClientRect();
      if (rect.width === 0 && rect.height === 0) {
        return;
      }
      if (rect.bottom <= 0 || rect.top >= window.innerHeight) {
        return;
      }
      anchors.push({ id: node.dataset.anchorId, top: Math.round(rect.top) });
    });
    anchors.sort((a, b) => a.top - b.top || a.id.localeCompare(b.id));

    return { y: Math.round(window.scrollY), anchors };
  }

  function saveScrollSnapshot(url, snapshot) {
    if (!snapshot || url.pathname !== location.pathname) {
      return;
    }
    try {
      window.sessionStorage.setItem(SCROLL_RESTORE_KEY, JSON.stringify({
        path: url.pathname + url.search,
        y: snapshot.y,
        anchors: snapshot.anchors,
        at: Date.now(),
      }));
    } catch (error) {
      // Senza sessionStorage la pagina torna in cima, come prima.
    }
  }

  function clearScrollSnapshot() {
    try {
      window.sessionStorage.removeItem(SCROLL_RESTORE_KEY);
    } catch (error) {
      // niente da fare
    }
  }

  function restoreScrollSnapshot() {
    let saved = null;
    try {
      const raw = window.sessionStorage.getItem(SCROLL_RESTORE_KEY);
      if (!raw) {
        return;
      }
      window.sessionStorage.removeItem(SCROLL_RESTORE_KEY);
      saved = JSON.parse(raw);
    } catch (error) {
      return;
    }
    if (!saved || !Number.isFinite(saved.at)
      || Date.now() - saved.at > SCROLL_RESTORE_MAX_AGE_MS) {
      return;
    }
    if (saved.path !== location.pathname + location.search) {
      return;
    }

    const byId = new Map();
    document.querySelectorAll('[data-anchor-id]').forEach((node) => {
      if (!byId.has(node.dataset.anchorId)) {
        byId.set(node.dataset.anchorId, node);
      }
    });

    const apply = () => {
      if (Array.isArray(saved.anchors)) {
        for (const anchor of saved.anchors) {
          const node = byId.get(anchor.id);
          if (!node) {
            continue;
          }
          const rect = node.getBoundingClientRect();
          const target = window.scrollY + rect.top - anchor.top;
          window.scrollTo(0, Math.max(0, Math.round(target)));
          return;
        }
      }
      window.scrollTo(0, Math.max(0, Math.round(Number(saved.y) || 0)));
    };

    if ('scrollRestoration' in window.history) {
      window.history.scrollRestoration = 'manual';
    }
    apply();
    window.requestAnimationFrame(() => {
      apply();
      window.setTimeout(() => {
        if ('scrollRestoration' in window.history) {
          window.history.scrollRestoration = 'auto';
        }
      }, 300);
    });
  }

  function pigeonHungerBand(hunger) {
    return hunger >= 80 ? 'desperate' : hunger >= 40 ? 'hungry' : 'content';
  }

  function buildPigeonArt(className, options = {}) {
    const wrapper = el('span', className);
    wrapper.classList.add('pigeon-stage');

    if (options.personality) {
      wrapper.classList.add('pigeon--' + options.personality);
    }
    if (Number.isFinite(options.hunger)) {
      wrapper.classList.add('pigeon--' + pigeonHungerBand(options.hunger));
    }

    const template = document.querySelector(options.egg
      ? 'template[data-pigeon-egg-template]'
      : 'template[data-pigeon-art-template]');
    const source = template && template.content.firstElementChild;

    if (source) {
      wrapper.appendChild(source.cloneNode(true));
    } else {
      wrapper.textContent = options.egg ? '🥚' : '🕊️';
    }

    return wrapper;
  }

  function buildDovecote(className) {
    const wrapper = el('span', className);
    const template = document.querySelector('template[data-pigeon-dovecote-template]');
    const source = template && template.content.firstElementChild;

    if (source) {
      wrapper.appendChild(source.cloneNode(true));
    } else {
      wrapper.textContent = '🏠';
    }

    return wrapper;
  }

  function buildDovecoteBadge() {
    const badge = buildDovecote('pigeon-strip-dovecote is-static');
    badge.setAttribute('aria-hidden', 'true');
    return badge;
  }

  // --- Lottie (Pip) -------------------------------------------------------

  function lottieAnimationSrc(host, animation) {
    const base = host.dataset.lottieBase || '';
    const version = host.dataset.lottieVersion || '';
    const suffix = version !== '' ? '?v=' + encodeURIComponent(version) : '';
    if (base !== '') {
      return base + 'pip-' + animation + '.json' + suffix;
    }
    const current = host.dataset.lottieSrc || '';
    if (current !== '') {
      return current.replace(/[^/]+$/, 'pip-' + animation + '.json') + suffix;
    }
    return '';
  }

  // --- Aspetto di Pip -----------------------------------------------------
  // I JSON Lottie restano quelli base (senza le 77 MB di varianti colore):
  // `pipStyle` li ricolora e mostra solo accessori e cibo scelti.

  function pigeonLookFromData(style) {
    const data = style && typeof style === 'object' ? style : {};
    const accessories = Array.isArray(data.accessories)
      ? data.accessories.filter((item) => typeof item === 'string' && item !== '')
      : [];
    return {
      color: typeof data.color === 'string' && data.color ? data.color : 'grigio',
      eyes: typeof data.eyes === 'string' ? data.eyes : '',
      food: typeof data.food === 'string' && data.food ? data.food : 'panettone',
      accessories,
    };
  }

  function setPigeonLook(host, style) {
    if (!host) {
      return;
    }
    const look = pigeonLookFromData(style);
    host.dataset.pigeonColor = look.color;
    host.dataset.pigeonFood = look.food;
    if (look.eyes) {
      host.dataset.pigeonEyes = look.eyes;
    } else {
      delete host.dataset.pigeonEyes;
    }
    host.dataset.pigeonAccessories = look.accessories.join(',');
  }

  function readPigeonLook(host) {
    if (!host) {
      return pigeonLookFromData(null);
    }
    const rawAccessories = host.dataset.pigeonAccessories || '';
    const accessories = rawAccessories === ''
      ? []
      : rawAccessories.split(',').map((item) => item.trim()).filter(Boolean);
    return {
      color: host.dataset.pigeonColor || 'grigio',
      eyes: host.dataset.pigeonEyes || '',
      food: host.dataset.pigeonFood || 'panettone',
      accessories,
    };
  }

  function fetchPigeonLottieJson(url) {
    if (!pigeonLottieJsonCache.has(url)) {
      const request = window.fetch(url, { credentials: 'same-origin' })
        .then((response) => {
          if (!response.ok) {
            throw new Error('Lottie HTTP ' + response.status);
          }
          return response.json();
        });
      request.catch(() => {
        pigeonLottieJsonCache.delete(url);
      });
      pigeonLottieJsonCache.set(url, request);
    }
    return pigeonLottieJsonCache.get(url);
  }

  function stylePigeonLottieData(animationName, host, json) {
    const look = readPigeonLook(host);
    if (typeof window.pipStyle !== 'function') {
      return json;
    }
    const accessories = look.accessories.slice();
    const hasFeet = accessories.some((item) => (
      item === 'shoes' || item === 'skates' || item === 'heels'
    ));
    if (animationName === 'skate' && !hasFeet) {
      // `pip-skate` ha i pattini già attivi: se non è stata scelta
      // un'altra calzatura, li mostriamo anche qui (come in anteprima).
      accessories.push('skates');
    }
    try {
      return window.pipStyle(json, {
        color: look.color,
        eyes: look.eyes || undefined,
        food: look.food,
        accessories,
      });
    } catch (error) {
      return json;
    }
  }

  function pigeonLottieHost(stage) {
    if (!stage) {
      return null;
    }
    return stage.matches('[data-pigeon-lottie]')
      ? stage
      : stage.querySelector('[data-pigeon-lottie]');
  }

  /**
   * Ogni piccione ha più livelli Lottie sovrapposti, uno per animazione.
   * I livelli restano caricati e si scambiano in dissolvenza: così non si
   * distrugge e ricrea il canvas a ogni cambio (era la causa dei lampeggi).
   */
  function getLottieStage(host) {
    let stage = lottieStages.get(host);
    if (!stage) {
      stage = {
        host,
        layers: new Map(),
        active: null,
        pending: null,
        autoplay: true,
        destroyed: false,
      };
      lottieStages.set(host, stage);
    }
    return stage;
  }

  function syncLottieLayerOptions(layer) {
    const animation = layer && layer.animation;
    if (!animation) {
      return;
    }
    const options = layer.options || {};
    if ('loop' in animation) {
      animation.loop = options.loop !== false;
    }
    if (Number.isFinite(options.speed) && options.speed > 0
      && typeof animation.setSpeed === 'function') {
      animation.setSpeed(options.speed);
    }
  }

  function applyLottieLayerOptions(layer, options = {}) {
    if (!layer) {
      return;
    }
    layer.options = Object.assign({}, layer.options || {}, options);
    syncLottieLayerOptions(layer);
  }

  function ensurePigeonLottieLayer(host, animationName, options = {}) {
    if (!host || !window.lottie || reduceMotionQuery.matches) {
      return null;
    }

    const stage = getLottieStage(host);
    let layer = stage.layers.get(animationName);
    if (layer && layer.failed) {
      stage.layers.delete(animationName);
      layer = null;
    }
    if (layer) {
      applyLottieLayerOptions(layer, options);
      return layer;
    }

    let container = null;
    if (stage.layers.size === 0) {
      container = host.querySelector('[data-lottie-canvas]');
    }
    if (!container) {
      container = document.createElement('span');
      container.className = 'pigeon-lottie-canvas';
      container.setAttribute('data-lottie-canvas', '');
      host.appendChild(container);
    }
    container.dataset.lottieLayer = animationName;

    const source = lottieAnimationSrc(host, animationName);
    if (source === '') {
      return null;
    }

    layer = {
      name: animationName,
      container,
      animation: null,
      ready: false,
      failed: false,
      options: {},
      promise: null,
    };
    stage.layers.set(animationName, layer);
    applyLottieLayerOptions(layer, options);

    const markFailed = () => {
      const anyReady = Array.from(stage.layers.values()).some((item) => item.ready);
      if (!anyReady) {
        host.classList.remove('is-lottie-ready');
      }
    };

    layer.promise = fetchPigeonLottieJson(source)
      .then((json) => {
        if (stage.destroyed) {
          return null;
        }
        const data = stylePigeonLottieData(animationName, host, json);
        const animation = window.lottie.loadAnimation({
          container,
          renderer: 'svg',
          loop: layer.options.loop !== false,
          autoplay: false,
          animationData: data,
          rendererSettings: {
            preserveAspectRatio: 'xMidYMid meet',
            progressiveLoad: true,
          },
        });
        layer.animation = animation;
        syncLottieLayerOptions(layer);

        const markReady = () => {
          if (layer.ready) {
            return;
          }
          layer.ready = true;
          host.classList.add('is-lottie-ready');
          // Segnala che l'animazione ha cambiato ingombro: la chat in fondo
          // può riallineare lo scroll (vedi pin dopo il caricamento iniziale).
          host.dispatchEvent(new CustomEvent('pigeon-lottie-ready', { bubbles: true }));
          if (stage.pending === animationName) {
            activatePigeonLottieLayer(stage, animationName);
          }
        };

        animation.addEventListener('DOMLoaded', markReady);
        animation.addEventListener('data_failed', markFailed);
        if (animation.isLoaded) {
          markReady();
        }
        return animation;
      })
      .catch((error) => {
        if (stage.destroyed) {
          return null;
        }
        layer.failed = true;
        markFailed();
        if (!layer.ready && stage.layers.get(animationName) === layer) {
          stage.layers.delete(animationName);
        }
        throw error;
      });
    layer.promise.catch(() => {});
    return layer;
  }

  function activatePigeonLottieLayer(stage, animationName) {
    const target = stage.layers.get(animationName);
    if (!target) {
      return;
    }
    stage.active = animationName;

    stage.layers.forEach((layer) => {
      if (layer === target) {
        layer.container.classList.add('is-active');
        if (!layer.ready || !stage.autoplay) {
          return;
        }
        try {
          layer.animation.play();
        } catch (error) {
          // Ignora: animazione non ancora disponibile.
        }
        return;
      }

      layer.container.classList.remove('is-active');
      try {
        layer.animation.pause();
      } catch (error) {
        // Ignora: animazione già conclusa.
      }
    });
  }

  function initPigeonLottie(host, options = {}) {
    if (!host || !window.lottie || reduceMotionQuery.matches) {
      return null;
    }

    const animationName = host.dataset.lottieAnimation || 'idle';
    const layer = ensurePigeonLottieLayer(host, animationName, options);
    if (!layer) {
      return null;
    }

    const stage = getLottieStage(host);
    stage.autoplay = options.autoplay !== false;
    stage.pending = animationName;
    if (layer.ready) {
      activatePigeonLottieLayer(stage, animationName);
    }
    return layer.animation;
  }

  function initStaticPigeonLotties() {
    document.querySelectorAll('[data-pigeon-lottie]').forEach((host) => {
      initPigeonLottie(host);
    });
  }

  /**
   * Butta via lo stage Lottie di un contenitore (animazioni comprese) per
   * poterne ricreare uno con un look diverso senza lasciare canvas orfani.
   */
  function destroyPigeonLottieStage(host) {
    if (!host) {
      return;
    }
    const stage = lottieStages.get(host);
    if (stage) {
      stage.destroyed = true;
      stage.layers.forEach((layer) => {
        if (layer.animation && typeof layer.animation.destroy === 'function') {
          try {
            layer.animation.destroy();
          } catch (error) {
            // Ignora: il player potrebbe essere già stato smontato.
          }
        }
      });
      lottieStages.delete(host);
    }
    host.querySelectorAll('.pigeon-lottie-canvas').forEach((canvas) => canvas.remove());
    host.classList.remove('is-lottie-ready');
  }

  /**
   * Riapplica il look a un contenitore già montato, mantenendo lo stesso host
   * (utile per l'anteprima nel nido e per aggiornare gli sticker in chat).
   */
  function applyPigeonLookToHost(host, style, animationName) {
    if (!host) {
      return;
    }
    destroyPigeonLottieStage(host);
    setPigeonLook(host, style);
    if (animationName) {
      host.dataset.lottieAnimation = animationName;
      host.dataset.lottieSrc = lottieAnimationSrc(host, animationName);
    }
    initPigeonLottie(host);
  }

  function preloadPigeonLottie(stage, names) {
    const host = pigeonLottieHost(stage);
    if (!host || !host.isConnected || !window.lottie || reduceMotionQuery.matches) {
      return;
    }
    const lottieStage = getLottieStage(host);
    names.forEach((name) => {
      if (!lottieStage.layers.has(name)) {
        ensurePigeonLottieLayer(host, name, { loop: true, autoplay: false });
      }
    });
  }

  function setPigeonLottieAnimation(stage, animationName, options = {}) {
    const host = pigeonLottieHost(stage);
    if (!host) {
      return null;
    }

    host.dataset.lottieAnimation = animationName;
    host.dataset.lottieSrc = lottieAnimationSrc(host, animationName);

    const lottieStage = getLottieStage(host);
    lottieStage.autoplay = options.autoplay !== false;
    lottieStage.pending = animationName;

    const layer = ensurePigeonLottieLayer(host, animationName, options);
    if (!layer) {
      return null;
    }
    if (layer.ready) {
      activatePigeonLottieLayer(lottieStage, animationName);
    }
    return layer.animation;
  }

  function setPigeonLottiePlaying(stage, playing) {
    const host = pigeonLottieHost(stage);
    if (!host) {
      return;
    }

    const lottieStage = getLottieStage(host);
    lottieStage.autoplay = !!playing;
    const layer = lottieStage.active
      ? lottieStage.layers.get(lottieStage.active)
      : null;
    if (!layer || !layer.ready) {
      return;
    }

    try {
      if (playing) {
        layer.animation.play();
      } else {
        layer.animation.pause();
      }
    } catch (error) {
      // Ignora: animazione già conclusa.
    }
  }

  /**
   * `pip-turn` è un giro completo: la prima metà porta il piccione dal profilo
   * destro a quello sinistro. La riproduciamo una sola volta, specchiata se il
   * piccione sta già guardando a sinistra, così da ottenere un vero cambio di
   * direzione visibile.
   */
  function playPigeonTurnOnce(stage, options = {}) {
    return new Promise((resolve) => {
      if (!stage || !window.lottie || reduceMotionQuery.matches) {
        resolve(false);
        return;
      }
      const host = pigeonLottieHost(stage);
      if (!host || !host.dataset.lottieSrc) {
        resolve(false);
        return;
      }

      const speed = Number.isFinite(options.speed) && options.speed > 0
        ? options.speed
        : 2.4;
      setPigeonLottieAnimation(stage, 'turn', {
        loop: false,
        autoplay: false,
        speed,
      });
      const lottieStage = getLottieStage(host);
      const layer = lottieStage.layers.get('turn');
      if (!layer) {
        resolve(false);
        return;
      }

      let animation = layer.animation;
      let endFrame = 96;
      let settled = false;
      let loadTimer = null;
      let playTimer = null;

      const finish = (played) => {
        if (settled) {
          return;
        }
        settled = true;
        window.clearTimeout(loadTimer);
        window.clearTimeout(playTimer);
        if (animation) {
          animation.removeEventListener('enterFrame', onFrame);
          animation.removeEventListener('complete', onComplete);
          animation.removeEventListener('data_failed', onFailed);
          animation.removeEventListener('DOMLoaded', start);
        }
        if (played && animation) {
          try {
            animation.pause();
          } catch (error) {
            // Ignora: l'animazione potrebbe essere già stata distrutta.
          }
        }
        resolve(played);
      };

      const onFrame = () => {
        if (animation && animation.currentFrame >= endFrame - 0.5) {
          finish(true);
        }
      };
      const onComplete = () => finish(true);
      const onFailed = () => finish(false);

      const start = () => {
        if (settled || !animation) {
          return;
        }
        window.clearTimeout(loadTimer);
        if (document.visibilityState === 'hidden') {
          finish(false);
          return;
        }
        const totalFrames = Number(animation.totalFrames) || 192;
        endFrame = Math.max(1, Math.round(totalFrames * 0.5));
        try {
          animation.goToAndStop(0, true);
          animation.playSegments([0, endFrame], true);
        } catch (error) {
          finish(false);
          return;
        }
        playTimer = window.setTimeout(
          () => finish(true),
          Math.round((endFrame / 60) * 1000 / speed) + 600
        );
      };

      const bind = (loadedAnimation) => {
        if (settled) {
          return;
        }
        if (!loadedAnimation) {
          finish(false);
          return;
        }
        animation = loadedAnimation;
        window.clearTimeout(loadTimer);
        loadTimer = window.setTimeout(() => finish(false), 1600);
        animation.addEventListener('enterFrame', onFrame);
        animation.addEventListener('complete', onComplete);
        animation.addEventListener('data_failed', onFailed);
        if (animation.isLoaded) {
          start();
        } else {
          animation.addEventListener('DOMLoaded', start, { once: true });
        }
      };

      if (animation) {
        bind(animation);
      } else {
        loadTimer = window.setTimeout(() => finish(false), 4000);
        layer.promise.then(bind, () => finish(false));
      }
    });
  }

  function buildPigeonLottie(className, animationName, options = {}) {
    const template = document.querySelector('template[data-pigeon-lottie-template]');
    if (!template || !window.lottie || reduceMotionQuery.matches) {
      return buildPigeonArt(className, options);
    }

    const wrapper = el('span', className);
    wrapper.classList.add('pigeon-stage');
    if (options.personality) {
      wrapper.classList.add('pigeon--' + options.personality);
    }
    if (Number.isFinite(options.hunger)) {
      wrapper.classList.add('pigeon--' + pigeonHungerBand(options.hunger));
    }

    const source = template.content.firstElementChild;
    if (!source) {
      return buildPigeonArt(className, options);
    }

    const art = source.cloneNode(true);
    art.dataset.lottieAnimation = animationName;
    art.dataset.lottieSrc = lottieAnimationSrc(art, animationName);
    setPigeonLook(art, options.style || options.look || null);
    wrapper.appendChild(art);
    initPigeonLottie(art);
    return wrapper;
  }

  function formatTime(iso) {
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
      return '';
    }
    return date.toLocaleTimeString(TIME_LOCALE, { hour: '2-digit', minute: '2-digit' });
  }

  async function apiRequest(url, options = {}) {
    const init = {
      method: options.method || 'GET',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    };

    if (options.body !== undefined) {
      init.method = 'POST';
      init.headers['Content-Type'] = 'application/json';
      if (options.csrf) {
        init.headers['X-CSRF-Token'] = options.csrf;
      }
      init.body = JSON.stringify(options.body);
    }

    let response;
    try {
      response = await fetch(url, init);
    } catch (networkError) {
      const error = new Error(t('js.connection_lost'));
      error.network = true;
      throw error;
    }

    let data = null;
    try {
      data = await response.json();
    } catch (parseError) {
      data = null;
    }

    if (!response.ok) {
      const error = new Error(
        data && data.error ? data.error : t('js.server_error', { status: response.status })
      );
      error.status = response.status;
      throw error;
    }

    return data || {};
  }

  // --- Notifiche push -----------------------------------------------------
  // Web Push (service worker + PushManager): le notifiche arrivano anche con
  // l'app chiusa. Il polling globale resta come fallback per i browser senza
  // PushManager o per chi non ha ancora sottoscritto questo dispositivo.

  function pushBase64UrlToBytes(value) {
    const normalized = String(value || '').replace(/-/g, '+').replace(/_/g, '/');
    const padded = normalized + '='.repeat((4 - normalized.length % 4) % 4);
    const raw = window.atob(padded);
    const bytes = new Uint8Array(raw.length);
    for (let i = 0; i < raw.length; i += 1) {
      bytes[i] = raw.charCodeAt(i);
    }
    return bytes;
  }

  function pushBytesToBase64Url(buffer) {
    if (!buffer) {
      return '';
    }
    const bytes = new Uint8Array(buffer);
    let raw = '';
    for (let i = 0; i < bytes.length; i += 1) {
      raw += String.fromCharCode(bytes[i]);
    }
    return window.btoa(raw).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }

  function readPushSync() {
    try {
      const raw = window.localStorage.getItem(PUSH_SYNC_KEY);
      if (!raw) {
        return null;
      }
      const parsed = JSON.parse(raw);
      return parsed && typeof parsed === 'object' ? parsed : null;
    } catch (error) {
      return null;
    }
  }

  function writePushSync(endpoint) {
    try {
      window.localStorage.setItem(PUSH_SYNC_KEY, JSON.stringify({
        endpoint,
        locale: LOCALE,
        at: Date.now(),
      }));
    } catch (error) {
      // storage non disponibile: si risincronizza al prossimo avvio
    }
  }

  function initBrowserNotifications() {
    const buttons = Array.from(document.querySelectorAll('[data-enable-notifications]'));
    const testButtons = Array.from(document.querySelectorAll('[data-test-notifications]'));
    const status = document.querySelector('[data-notify-status]');
    const dot = document.querySelector('[data-notify-state]');
    const feedback = document.querySelector('[data-notify-feedback]');
    if (buttons.length === 0 && testButtons.length === 0 && !status && !dot) {
      return;
    }

    const pushMeta = document.querySelector('meta[name="pigeon-push-url"]');
    const csrfMeta = document.querySelector('meta[name="pigeon-csrf"]');
    const pushUrl = pushMeta && pushMeta.content ? pushMeta.content : '';
    const hasNotification = 'Notification' in window;
    const canPush = hasNotification
      && 'serviceWorker' in navigator
      && 'PushManager' in window
      && pushUrl !== '';

    let busy = false;
    let subscribed = false;
    let lastError = '';

    function render() {
      let text = t('js.notifications_pending');
      let state = 'pending';
      let showEnable = true;
      let showTest = false;

      if (busy) {
        text = t('js.notifications_subscribing');
        showEnable = false;
      } else if (!hasNotification) {
        text = t('js.notifications_unsupported');
        state = 'off';
        showEnable = false;
      } else if (Notification.permission === 'denied') {
        text = t('js.notifications_blocked');
        state = 'off';
        showEnable = false;
      } else if (Notification.permission === 'granted') {
        if (!canPush) {
          text = t('js.notifications_active_fallback');
          state = 'on';
          showEnable = false;
        } else if (subscribed) {
          text = t('js.notifications_active');
          state = 'on';
          showEnable = false;
          showTest = true;
        } else if (lastError) {
          text = t('js.notifications_error', { error: lastError });
          state = 'off';
        } else {
          text = t('js.notifications_pending');
          state = 'pending';
        }
      }

      if (status) {
        status.textContent = text;
      }
      if (dot) {
        dot.dataset.state = state;
      }
      buttons.forEach((button) => {
        button.hidden = !showEnable;
        button.disabled = busy;
      });
      testButtons.forEach((button) => {
        button.hidden = !showTest;
        button.disabled = busy;
      });
    }

    function getRegistration() {
      if (!('serviceWorker' in navigator)) {
        return Promise.resolve(null);
      }
      return Promise.race([
        navigator.serviceWorker.ready,
        new Promise((resolve) => window.setTimeout(() => resolve(null), 8000)),
      ]).catch(() => null);
    }

    async function fetchPushConfig() {
      if (!pushUrl) {
        throw new Error(t('js.notifications_unsupported'));
      }
      const config = await apiRequest(pushUrl + '?action=config');
      if (!config || typeof config.vapid_public !== 'string' || config.vapid_public === '') {
        throw new Error(t('js.notifications_unsupported'));
      }
      return config;
    }

    function getSubscriptionKeys(subscription) {
      let json = {};
      try {
        json = typeof subscription.toJSON === 'function' ? subscription.toJSON() : {};
      } catch (error) {
        json = {};
      }
      const endpoint = String(subscription.endpoint || (json && json.endpoint) || '');
      const keys = json && json.keys ? json.keys : {};
      if (endpoint === '' || !keys.p256dh || !keys.auth) {
        return null;
      }
      return { endpoint, keys: { p256dh: String(keys.p256dh), auth: String(keys.auth) } };
    }

    async function saveSubscription(config, subscription) {
      const payload = getSubscriptionKeys(subscription);
      if (!payload) {
        throw new Error(t('js.notifications_unsupported'));
      }
      const csrf = (csrfMeta && csrfMeta.content) || (config && config.csrf_token) || '';
      if (csrf === '') {
        throw new Error(t('js.notifications_unsupported'));
      }
      await apiRequest(pushUrl, {
        body: { action: 'subscribe', subscription: payload, locale: LOCALE },
        csrf,
      });
      writePushSync(payload.endpoint);
    }

    async function syncSubscription(interactive) {
      if (!canPush) {
        return false;
      }
      if (Notification.permission !== 'granted') {
        if (!interactive) {
          return false;
        }
        let permission = Notification.permission;
        try {
          permission = await Notification.requestPermission();
        } catch (error) {
          permission = Notification.permission;
        }
        if (permission !== 'granted') {
          render();
          return false;
        }
      }

      const reg = await getRegistration();
      if (!reg || !reg.pushManager) {
        throw new Error(t('js.notifications_unsupported'));
      }

      let subscription = await reg.pushManager.getSubscription().catch(() => null);
      let config = null;
      let created = false;

      if (interactive) {
        config = await fetchPushConfig();
        // Se le chiavi VAPID del server sono cambiate (es. database
        // ricreato), la vecchia sottoscrizione non riceverebbe più nulla.
        if (subscription && subscription.options && subscription.options.applicationServerKey) {
          const currentKey = pushBytesToBase64Url(subscription.options.applicationServerKey);
          if (currentKey !== config.vapid_public) {
            await subscription.unsubscribe().catch(() => {});
            subscription = null;
          }
        }
      }

      if (!subscription) {
        if (!config) {
          config = await fetchPushConfig();
        }
        const applicationServerKey = pushBase64UrlToBytes(config.vapid_public);
        subscription = await reg.pushManager.subscribe({
          userVisibleOnly: true,
          applicationServerKey,
        });
        created = true;
      }

      const payload = getSubscriptionKeys(subscription);
      if (!payload) {
        throw new Error(t('js.notifications_unsupported'));
      }
      const info = readPushSync();
      const needsSync = interactive || created
        || !info
        || info.endpoint !== payload.endpoint
        || info.locale !== LOCALE
        || !Number.isFinite(Number(info.at))
        || Date.now() - Number(info.at) > PUSH_SYNC_TTL_MS;
      if (needsSync) {
        if (!config) {
          config = await fetchPushConfig();
        }
        await saveSubscription(config, subscription);
      }

      pushState.registration = reg;
      pushState.active = true;
      subscribed = true;
      lastError = '';
      return true;
    }

    buttons.forEach((button) => {
      button.addEventListener('click', async () => {
        if (busy) {
          return;
        }
        busy = true;
        lastError = '';
        render();
        try {
          if (canPush) {
            await syncSubscription(true);
          } else if (hasNotification) {
            try {
              await Notification.requestPermission();
            } catch (error) {
              // il browser può rifiutare la richiesta senza mostrare un prompt
            }
          }
        } catch (error) {
          lastError = error && error.message ? error.message : t('js.connection_lost');
        } finally {
          busy = false;
          render();
          document.dispatchEvent(new CustomEvent('pigeon-notifications-changed'));
        }
      });
    });

    testButtons.forEach((button) => {
      button.addEventListener('click', async () => {
        if (busy) {
          return;
        }
        button.disabled = true;
        try {
          const csrf = (csrfMeta && csrfMeta.content) || '';
          const data = await apiRequest(pushUrl, { body: { action: 'test' }, csrf });
          const sent = Number(data.sent) || 0;
          if (feedback) {
            feedback.hidden = false;
            feedback.textContent = sent > 0
              ? t('js.notifications_test_sent')
              : t('js.notifications_test_none');
          }
        } catch (error) {
          if (feedback) {
            feedback.hidden = false;
            feedback.textContent = error && error.message
              ? error.message
              : t('js.connection_lost');
          }
        } finally {
          button.disabled = false;
        }
      });
    });

    render();

    if (canPush && hasNotification && Notification.permission === 'granted') {
      syncSubscription(false)
        .catch((error) => {
          subscribed = false;
          pushState.active = false;
          lastError = error && error.message ? error.message : t('js.connection_lost');
        })
        .finally(render);
    }
  }

  // --- Notifiche globali --------------------------------------------------
  // Su tutte le pagine dell'app, non solo in chat: interroga l'API delle
  // attività quando la scheda/app è in secondo piano e mostra le notifiche
  // tramite il service worker (necessario su Android/PWA installata).

  const GLOBAL_NOTIFY_VISIBLE_MS = 15000;
  const GLOBAL_NOTIFY_HIDDEN_MS = 10000;

  function notifyText(message) {
    if (message.sticker) {
      const label = t('sticker.' + message.sticker);
      const stickerText = label === 'sticker.' + message.sticker ? message.sticker : label;
      return '🕊️ ' + stickerText;
    }
    const content = String(message.content || '').trim();
    return content !== '' ? content : t('js.notification_empty');
  }

  function initGlobalNotifications() {
    const urlMeta = document.querySelector('meta[name="pigeon-notifications-url"]');
    if (!urlMeta || !urlMeta.content || !('Notification' in window)) {
      return;
    }
    const url = urlMeta.content;
    const notifyMessages = (document.querySelector('meta[name="pigeon-notify-messages"]') || {}).content !== '0';
    const notifyPigeon = (document.querySelector('meta[name="pigeon-notify-pigeon"]') || {}).content !== '0';
    const baseUri = document.baseURI;
    const iconUrl = new URL('assets/icon-192.png', baseUri).href;

    let sinceId = null;
    let timer = null;
    let polling = false;
    let running = false;
    let swRegistration = null;

    if ('serviceWorker' in navigator) {
      navigator.serviceWorker.getRegistration()
        .then((reg) => {
          if (reg) {
            swRegistration = reg;
          }
        })
        .catch(() => {});
    }

    async function getRegistration() {
      if (swRegistration) {
        return swRegistration;
      }
      if (!('serviceWorker' in navigator)) {
        return null;
      }
      try {
        const reg = await Promise.race([
          navigator.serviceWorker.ready,
          new Promise((resolve) => window.setTimeout(() => resolve(null), 2500)),
        ]);
        if (reg) {
          swRegistration = reg;
        }
        return reg;
      } catch (error) {
        return null;
      }
    }

    async function displayForChat(chatWith, list) {
      const latest = list[list.length - 1];
      const partner = String(chatWith || '');
      const isPigeon = latest.is_pigeon === true;
      const title = isPigeon ? t('js.pigeon_default') : partner;
      let body = isPigeon
        ? notifyText(latest)
        : String(latest.author || partner) + ': ' + notifyText(latest);
      if (list.length > 1) {
        body += ' · ' + t('js.notification_more', { count: list.length - 1 });
      }
      const chatUrl = new URL('chat.php?with=' + encodeURIComponent(partner), baseUri).href;
      const options = {
        body,
        tag: 'pigeon-chat-' + partner,
        renotify: true,
        icon: iconUrl,
        badge: iconUrl,
        data: { url: chatUrl, chatWith: partner },
      };

      const reg = await getRegistration();
      if (reg && typeof reg.showNotification === 'function') {
        try {
          await reg.showNotification(title, options);
          return;
        } catch (error) {
          // fallback sotto: alcuni ambienti non permettono showNotification
        }
      }
      try {
        const notification = new Notification(title, options);
        notification.addEventListener('click', () => {
          window.focus();
          window.location.href = chatUrl;
          notification.close();
        });
      } catch (error) {
        // il browser non consente notifiche senza service worker
      }
    }

    async function showNotifications(messages) {
      const filtered = (messages || []).filter((message) => {
        if (!message) {
          return false;
        }
        return message.is_pigeon ? notifyPigeon : notifyMessages;
      });
      if (filtered.length === 0) {
        return;
      }
      const grouped = new Map();
      filtered.forEach((message) => {
        const key = String(message.chat_with || '');
        if (!grouped.has(key)) {
          grouped.set(key, []);
        }
        grouped.get(key).push(message);
      });
      for (const [chatWith, list] of grouped) {
        await displayForChat(chatWith, list);
      }
    }

    function schedule() {
      clearTimeout(timer);
      if (!running || pushState.active) {
        return;
      }
      const delay = document.visibilityState === 'hidden'
        ? GLOBAL_NOTIFY_HIDDEN_MS
        : GLOBAL_NOTIFY_VISIBLE_MS;
      timer = window.setTimeout(() => poll(), delay);
    }

    async function poll() {
      if (polling || !running) {
        return;
      }
      if (pushState.active) {
        running = false;
        clearTimeout(timer);
        return;
      }
      if (Notification.permission !== 'granted') {
        running = false;
        clearTimeout(timer);
        return;
      }
      polling = true;
      try {
        const query = sinceId === null
          ? '?activity=1'
          : '?activity=1&since_id=' + encodeURIComponent(String(sinceId));
        const data = await apiRequest(url + query);
        const latest = Number(data.latest_message_id) || 0;
        if (sinceId === null) {
          sinceId = latest;
        } else {
          const messages = Array.isArray(data.messages) ? data.messages : [];
          if (latest > sinceId) {
            sinceId = latest;
          }
          if (document.visibilityState === 'hidden' && messages.length > 0) {
            await showNotifications(messages);
          }
        }
      } catch (error) {
        if (error && error.status === 401) {
          running = false;
          clearTimeout(timer);
          return;
        }
      } finally {
        polling = false;
        schedule();
      }
    }

    function start() {
      if (running || pushState.active || Notification.permission !== 'granted') {
        return;
      }
      running = true;
      clearTimeout(timer);
      poll();
    }

    function stop() {
      running = false;
      clearTimeout(timer);
    }

    function onVisibilityChange() {
      if (pushState.active || Notification.permission !== 'granted') {
        return;
      }
      if (!running) {
        start();
        return;
      }
      clearTimeout(timer);
      poll();
    }

    document.addEventListener('visibilitychange', onVisibilityChange);
    document.addEventListener('pigeon-notifications-changed', () => {
      if (pushState.active) {
        stop();
        return;
      }
      start();
    });
    start();
  }

  // --- 2FA: codice QR -----------------------------------------------------

  function initTotpQr() {
    const root = document.querySelector('[data-totp-uri]');
    if (!root) {
      return;
    }

    const frame = root.querySelector('[data-totp-qr]');
    const uri = root.dataset.totpUri || '';
    if (!frame || uri === '' || typeof window.qrcode !== 'function') {
      return;
    }

    try {
      const qr = window.qrcode(0, 'M');
      qr.addData(uri);
      qr.make();
      const label = root.dataset.totpLabel || t('js.qr_default_label');
      frame.innerHTML = qr.createSvgTag({
        cellSize: 4,
        margin: 0,
        scalable: true,
        alt: label,
        title: label,
      });
      root.dataset.qrState = 'ready';
    } catch (error) {
      // La chiave testuale resta visibile come alternativa.
      root.dataset.qrState = 'error';
    }
  }

  // --- PWA: service worker e installazione --------------------------------

  const INSTALL_DISMISS_KEY = 'pigeon.install.dismissed';
  const INSTALL_DISMISS_MS = 30 * 24 * 60 * 60 * 1000;

  function pwaIsStandalone() {
    return window.matchMedia('(display-mode: standalone)').matches
      || window.matchMedia('(display-mode: fullscreen)').matches
      || window.navigator.standalone === true;
  }

  /**
   * Navigazione "piatta" per la PWA installata.
   *
   * Home (e login/registrazione) sono radici: dai dettagli (chat, nido,
   * profilo, admin) Indietro torna alla radice, dalla radice chiude l'app.
   * I link ai dettagli vengono sostituiti (niente catene nella cronologia),
   * gli overlay della chat aggiungono una voce temporanea per chiudersi col
   * tasto Indietro e i form POST usano fetch + redirect JSON per non lasciare
   * voci extra nella cronologia.
   */
  function initPwaNavigation() {
    const inactive = {
      setOverlay() {},
      onBack() {},
      navigate(href) {
        window.location.href = href;
      },
    };
    if (!pwaIsStandalone() || typeof URL !== 'function' || !window.history) {
      return inactive;
    }

    const homeMeta = document.querySelector('meta[name="pigeon-home"]');
    if (!homeMeta || !homeMeta.content) {
      return inactive;
    }

    let homeUrl;
    try {
      homeUrl = new URL(homeMeta.content, location.href);
    } catch (error) {
      return inactive;
    }
    if (homeUrl.origin !== location.origin) {
      return inactive;
    }

    const HOME_PATH = homeUrl.pathname;
    const ROOT_DIR = HOME_PATH.endsWith('/index.php')
      ? HOME_PATH.slice(0, -'index.php'.length)
      : HOME_PATH.replace(/[^/]*$/, '');
    const LOGIN_PATH = ROOT_DIR + 'login.php';
    const REGISTER_PATH = ROOT_DIR + 'register.php';
    const PENDING_KEY = 'pigeon.nav.pending';
    const AUTH_PENDING_KEY = 'pigeon.nav.auth';
    const PENDING_TTL_MS = 10000;

    function isHomeUrl(url) {
      return url.origin === location.origin
        && (url.pathname === HOME_PATH || url.pathname === ROOT_DIR);
    }

    function isAuthUrl(url) {
      return url.origin === location.origin
        && (url.pathname === LOGIN_PATH || url.pathname === REGISTER_PATH);
    }

    function isRootUrl(url) {
      return isHomeUrl(url) || isAuthUrl(url);
    }

    function readPending() {
      try {
        const raw = window.sessionStorage.getItem(PENDING_KEY);
        if (!raw) {
          return null;
        }
        window.sessionStorage.removeItem(PENDING_KEY);
        const parsed = JSON.parse(raw);
        if (!parsed || typeof parsed !== 'object') {
          return null;
        }
        if (!Number.isFinite(parsed.at) || Date.now() - parsed.at > PENDING_TTL_MS) {
          return null;
        }
        return typeof parsed.rootBelow === 'boolean' ? parsed : null;
      } catch (error) {
        return null;
      }
    }

    function writePending(rootBelow) {
      try {
        window.sessionStorage.setItem(PENDING_KEY, JSON.stringify({
          rootBelow: rootBelow === true,
          at: Date.now(),
        }));
      } catch (error) {
        // Senza sessionStorage la navigazione resta comunque funzionante.
      }
    }

    function writePendingAuth(href) {
      try {
        window.sessionStorage.setItem(AUTH_PENDING_KEY, JSON.stringify({
          href,
          at: Date.now(),
        }));
      } catch (error) {
        // Senza sessionStorage si perde solo il messaggio di destinazione.
      }
    }

    function readPendingAuth() {
      try {
        const raw = window.sessionStorage.getItem(AUTH_PENDING_KEY);
        if (!raw) {
          return null;
        }
        window.sessionStorage.removeItem(AUTH_PENDING_KEY);
        const parsed = JSON.parse(raw);
        if (!parsed || typeof parsed.href !== 'string'
          || !Number.isFinite(parsed.at) || Date.now() - parsed.at > PENDING_TTL_MS) {
          return null;
        }
        return parsed.href;
      } catch (error) {
        return null;
      }
    }

    function currentNavState() {
      const raw = window.history.state;
      return raw && raw.pigeon && typeof raw.pigeon === 'object' ? raw.pigeon : null;
    }

    const initialUrl = new URL(location.href);
    const initialRoot = isRootUrl(initialUrl);
    const pending = readPending();
    const existing = currentNavState();
    const initialWasOverlay = Boolean(existing && existing.screen === 'overlay');
    let rootBelow = false;
    let guarded = false;

    if (!initialRoot) {
      if (pending && typeof pending.rootBelow === 'boolean') {
        rootBelow = pending.rootBelow;
      } else if (existing && typeof existing.rootBelow === 'boolean') {
        rootBelow = existing.rootBelow === true;
        guarded = existing.guarded === true;
      }
    }

    const currentScreen = {
      root: initialRoot,
      home: isHomeUrl(initialUrl),
      auth: isAuthUrl(initialUrl),
      rootBelow,
    };
    let directLaunchGuardActive = false;
    let ignorePopstate = 0;

    if (initialRoot) {
      window.history.replaceState({ pigeon: { screen: 'root' } }, '', location.href);
      if (isAuthUrl(initialUrl)) {
        const pendingAuthHref = readPendingAuth();
        if (pendingAuthHref) {
          let pendingAuthUrl;
          try {
            pendingAuthUrl = new URL(pendingAuthHref, location.href);
          } catch (error) {
            pendingAuthUrl = null;
          }
          if (pendingAuthUrl && isAuthUrl(pendingAuthUrl)) {
            window.location.replace(pendingAuthUrl.href);
          }
        }
      }
    } else {
      window.history.replaceState(
        { pigeon: { screen: 'detail', rootBelow, guarded } },
        '',
        location.href
      );
      // Avvio diretto su un dettaglio (es. scorciatoia Profilo): una voce
      // "guardia" sullo stesso URL fa scattare popstate a Indietro, così
      // invece di uscire dall'app si torna alla home.
      if (!rootBelow && !guarded) {
        window.history.pushState(
          { pigeon: { screen: 'detail', rootBelow: false, guarded: true } },
          '',
          location.href
        );
        directLaunchGuardActive = true;
      } else if (!rootBelow && guarded) {
        directLaunchGuardActive = true;
      }
      if (initialWasOverlay) {
        // Dopo un reload con un overlay aperto la voce temporanea non serve
        // più: torna alla voce del dettaglio sottostante senza trattarla
        // come un Indietro dell'utente.
        ignorePopstate += 1;
        window.history.back();
      }
    }

    let overlayPushed = false;
    let pendingNav = null;
    const backHandlers = [];

    function setOverlay(open) {
      if (open) {
        if (!overlayPushed) {
          overlayPushed = true;
          window.history.pushState({
            pigeon: {
              screen: 'overlay',
              rootBelow: currentScreen.rootBelow === true,
              guarded: directLaunchGuardActive,
            },
          }, '', location.href);
        }
        return;
      }
      if (overlayPushed) {
        overlayPushed = false;
        ignorePopstate += 1;
        window.history.back();
      }
    }

    function onBack(handler) {
      if (typeof handler === 'function') {
        backHandlers.push(handler);
      }
    }

    function runBackHandlers() {
      for (let i = backHandlers.length - 1; i >= 0; i -= 1) {
        try {
          if (backHandlers[i]() === true) {
            return true;
          }
        } catch (error) {
          // Un handler rotto non deve bloccare il tasto Indietro.
        }
      }
      return false;
    }

    function navigate(targetHref) {
      let targetUrl;
      try {
        targetUrl = new URL(targetHref, location.href);
      } catch (error) {
        location.href = targetHref;
        return;
      }
      if (targetUrl.origin !== location.origin || !/^https?:$/.test(targetUrl.protocol)) {
        location.href = targetUrl.href;
        return;
      }
      if (overlayPushed) {
        pendingNav = targetUrl.href;
        window.history.back();
        return;
      }
      if (!currentScreen.root && !currentScreen.rootBelow && directLaunchGuardActive) {
        // Avvio diretto su un dettaglio: prima si consuma la voce guardia,
        // poi si sostituisce la voce base così la cronologia resta pulita.
        pendingNav = targetUrl.href;
        directLaunchGuardActive = false;
        window.history.back();
        return;
      }

      const targetHome = isHomeUrl(targetUrl);
      const targetAuth = isAuthUrl(targetUrl);
      const targetRoot = targetHome || targetAuth;

      if (!currentScreen.root && targetRoot) {
        if (targetAuth) {
          // Logout: dopo il POST la sessione è già chiusa. Tornare alla voce
          // radice fa scattare il redirect al login e lascia una sola voce.
          if (currentScreen.rootBelow) {
            if (targetUrl.search === '') {
              window.history.back();
              return;
            }
            // Con query (es. ?deleted=1) la destinazione va ripresa quando la
            // voce radice arriva al login, così Indietro esce dall'app.
            writePendingAuth(targetUrl.href);
            window.history.back();
            return;
          }
          writePending(false);
          location.replace(targetUrl.href);
          return;
        }
        if (currentScreen.rootBelow) {
          window.history.back();
          return;
        }
        writePending(false);
        location.replace(targetUrl.href);
        return;
      }

      if (targetRoot) {
        writePending(false);
        location.replace(targetUrl.href);
        return;
      }

      if (!currentScreen.root) {
        writePending(currentScreen.rootBelow === true);
        location.replace(targetUrl.href);
        return;
      }

      writePending(true);
      location.assign(targetUrl.href);
    }

    function applyInlineFormAlert(html) {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const sourceAlert = doc.querySelector('.form-error, .form-notice');
      if (!sourceAlert) {
        return false;
      }
      clearScrollSnapshot();
      const imported = document.importNode(sourceAlert, true);
      const currentAlert = document.querySelector('.form-error, .form-notice');
      if (currentAlert) {
        currentAlert.replaceWith(imported);
        return true;
      }
      const form = document.querySelector('main form.form, .auth-card form.form');
      if (form && form.parentNode) {
        form.parentNode.insertBefore(imported, form);
        return true;
      }
      return false;
    }

    function replaceDocumentFromHtml(html) {
      clearScrollSnapshot();
      const doc = new DOMParser().parseFromString(html, 'text/html');
      if (!doc || !doc.documentElement) {
        window.location.reload();
        return;
      }
      const imported = document.importNode(doc.documentElement, true);
      document.documentElement.replaceWith(imported);
      window.scrollTo(0, 0);
    }

    async function submitForm(form, actionUrl) {
      const scrollSnapshot = captureScrollSnapshot();
      const method = (form.getAttribute('method') || 'post').toUpperCase();
      const submitButtons = form.querySelectorAll(
        'button[type="submit"], button:not([type]), input[type="submit"]'
      );
      const reEnable = () => {
        submitButtons.forEach((button) => {
          button.disabled = false;
        });
      };
      submitButtons.forEach((button) => {
        button.disabled = true;
      });

      try {
        const response = await fetch(actionUrl.href, {
          method,
          body: new FormData(form),
          credentials: 'same-origin',
          headers: { 'X-Pigeon-Navigation': 'replace' },
        });
        const contentType = response.headers.get('content-type') || '';
        if (contentType.includes('application/json')) {
          const data = await response.json();
          if (data && typeof data.redirect === 'string' && data.redirect !== '') {
            let redirectUrl;
            try {
              redirectUrl = new URL(data.redirect, location.href);
            } catch (error) {
              redirectUrl = actionUrl;
            }
            saveScrollSnapshot(redirectUrl, scrollSnapshot);
            navigate(data.redirect);
            return;
          }
        }
        const html = await response.text();
        if (applyInlineFormAlert(html)) {
          reEnable();
          return;
        }
        replaceDocumentFromHtml(html);
      } catch (error) {
        saveScrollSnapshot(actionUrl, scrollSnapshot);
        reEnable();
        form.submit();
      }
    }

    window.addEventListener('popstate', () => {
      if (ignorePopstate > 0) {
        ignorePopstate -= 1;
        return;
      }
      const navTarget = pendingNav;
      pendingNav = null;
      if (overlayPushed) {
        overlayPushed = false;
        if (navTarget) {
          runBackHandlers();
          navigate(navTarget);
          return;
        }
        if (runBackHandlers()) {
          return;
        }
      }
      directLaunchGuardActive = false;
      if (navTarget) {
        navigate(navTarget);
        return;
      }
      const state = currentNavState();
      if (!isRootUrl(new URL(location.href))
        && state && state.screen === 'detail' && state.rootBelow === false) {
        writePending(false);
        location.replace(homeUrl.href);
      }
    });

    // Se la pagina torna dalla bfcache dopo un back, ricaricarla per mostrare
    // dati aggiornati (es. home dopo logout o nuovi messaggi).
    window.addEventListener('pageshow', (event) => {
      if (event.persisted) {
        window.location.reload();
      }
    });

    document.addEventListener('click', (event) => {
      if (event.defaultPrevented || event.button !== 0
        || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }
      const anchor = event.target && event.target.closest
        ? event.target.closest('a[href]')
        : null;
      if (!anchor) {
        return;
      }
      if (anchor.target && anchor.target !== '_self') {
        return;
      }
      if (anchor.hasAttribute('download') || anchor.dataset.pigeonNative !== undefined) {
        return;
      }
      const rawHref = anchor.getAttribute('href') || '';
      if (rawHref === '' || rawHref.startsWith('#')) {
        return;
      }
      let targetUrl;
      try {
        targetUrl = new URL(anchor.href, location.href);
      } catch (error) {
        return;
      }
      if (targetUrl.origin !== location.origin || !/^https?:$/.test(targetUrl.protocol)) {
        return;
      }
      event.preventDefault();
      if (targetUrl.href === location.href) {
        window.scrollTo(0, 0);
        return;
      }
      navigate(targetUrl.href);
    }, true);

    document.addEventListener('submit', (event) => {
      if (event.defaultPrevented) {
        return;
      }
      const form = event.target;
      if (!(form instanceof HTMLFormElement)) {
        return;
      }
      // Form gestiti interamente da JavaScript (composer e ricerca chat).
      if (form.hasAttribute('data-composer') || form.hasAttribute('data-chat-search-form')) {
        return;
      }
      if (form.target && form.target !== '_self') {
        return;
      }
      const rawAction = form.getAttribute('action');
      if (rawAction === null) {
        return;
      }
      let actionUrl;
      try {
        // getAttribute: un input chiamato "action" coprirebbe form.action.
        actionUrl = new URL(rawAction || location.href, location.href);
      } catch (error) {
        return;
      }
      if (actionUrl.origin !== location.origin || !/^https?:$/.test(actionUrl.protocol)) {
        return;
      }
      const method = (form.getAttribute('method') || 'get').toLowerCase();
      event.preventDefault();
      if (method === 'get') {
        const params = new URLSearchParams();
        new FormData(form).forEach((value, key) => {
          if (typeof value === 'string') {
            params.append(key, value);
          }
        });
        actionUrl.search = params.toString();
        navigate(actionUrl.href);
        return;
      }
      submitForm(form, actionUrl);
    }, true);

    return { setOverlay, onBack, navigate };
  }

  function pwaInstallDismissed() {
    try {
      const raw = window.localStorage.getItem(INSTALL_DISMISS_KEY);
      if (!raw) {
        return false;
      }
      const at = Number(raw);
      return !Number.isFinite(at) || Date.now() - at < INSTALL_DISMISS_MS;
    } catch (error) {
      return false;
    }
  }

  function pwaDismissInstall() {
    try {
      window.localStorage.setItem(INSTALL_DISMISS_KEY, String(Date.now()));
    } catch (error) {
      // storage non disponibile (navigazione privata): il banner resta solo in memoria
    }
  }

  function initPwa() {
    const swMeta = document.querySelector('meta[name="pigeon-sw"]');
    const swUrl = swMeta && swMeta.content ? swMeta.content : '';
    if ('serviceWorker' in navigator && swUrl !== '') {
      navigator.serviceWorker.register(swUrl).catch(() => {
        // Senza HTTPS o in ambienti particolari la PWA resta comunque utilizzabile.
      });
    }

    if (pwaIsStandalone()) {
      return;
    }

    // Niente banner su login/registrazione: la pagina auth non ha la topbar
    // e il prompt di installazione resta comunque raggiungibile dalla home.
    if (!document.querySelector('.topbar')) {
      return;
    }

    let deferredPrompt = null;
    let banner = null;
    let bannerMode = null;
    const isIos = /iphone|ipad|ipod/i.test(navigator.userAgent);

    const removeBanner = () => {
      if (banner) {
        banner.remove();
        banner = null;
        bannerMode = null;
      }
    };

    const buildBanner = (mode) => {
      if (banner) {
        if (bannerMode === mode) {
          return banner;
        }
        removeBanner();
      }
      const box = el('div', 'install-prompt');
      box.setAttribute('role', 'region');
      box.setAttribute('aria-label', t('js.install_aria'));

      const icon = el('img', 'install-prompt-icon');
      icon.src = new URL('assets/icon-192.png', document.baseURI).href;
      icon.alt = '';
      icon.width = 28;
      icon.height = 28;
      icon.setAttribute('aria-hidden', 'true');

      const copy = el('div', 'install-prompt-copy');
      const heading = el('strong', 'install-prompt-title', t('js.install_aria'));
      const text = el('p', 'install-prompt-text');
      if (mode === 'prompt') {
        text.textContent = t('js.install_prompt');
      } else if (mode === 'ios') {
        text.textContent = t('js.install_ios');
      } else {
        text.textContent = t('js.install_manual');
      }
      copy.append(heading, text);

      const actions = el('div', 'install-prompt-actions');

      if (mode === 'prompt') {
        const accept = el('button', 'btn btn-primary btn-small');
        accept.type = 'button';
        accept.textContent = t('js.install_button');
        accept.addEventListener('click', async () => {
          if (!deferredPrompt) {
            return;
          }
          accept.disabled = true;
          try {
            deferredPrompt.prompt();
            await deferredPrompt.userChoice;
          } catch (error) {
            // prompt non più disponibile: si nasconde e basta
          }
          deferredPrompt = null;
          removeBanner();
        });
        actions.appendChild(accept);
      }

      const close = el('button', 'btn btn-ghost btn-small install-prompt-close');
      close.type = 'button';
      close.title = t('js.install_dismiss');
      close.setAttribute('aria-label', t('js.install_dismiss'));
      close.textContent = '✕';
      close.addEventListener('click', () => {
        pwaDismissInstall();
        removeBanner();
      });
      actions.appendChild(close);

      box.append(icon, copy, actions);

      // Inserito nel flusso della pagina (non sopra il layout): in home nel
      // main della colonna principale, altrove come prima sezione del <main>.
      const homeMain = document.querySelector('[data-home] .home-main');
      const pageMain = document.querySelector('main.page');
      const host = homeMain || pageMain;
      if (host) {
        host.insertBefore(box, host.firstElementChild);
      } else {
        return box;
      }

      banner = box;
      bannerMode = mode;
      return box;
    };

    window.addEventListener('beforeinstallprompt', (event) => {
      event.preventDefault();
      deferredPrompt = event;
      if (!pwaInstallDismissed()) {
        buildBanner('prompt');
      }
    });

    window.addEventListener('appinstalled', () => {
      deferredPrompt = null;
      removeBanner();
      try {
        window.localStorage.removeItem(INSTALL_DISMISS_KEY);
      } catch (error) {
        // niente da fare
      }
    });

    // Il banner compare sempre (finché non viene chiuso): se il browser non
    // emette beforeinstallprompt mostra le istruzioni per il menu, così
    // l'installazione resta raggiungibile anche senza prompt nativo.
    if (!pwaInstallDismissed()) {
      window.setTimeout(() => {
        if (!banner && !pwaInstallDismissed()) {
          buildBanner(deferredPrompt ? 'prompt' : (isIos ? 'ios' : 'manual'));
        }
      }, isIos ? 1200 : 900);
    }
  }

  // --- Nido: il piccione vola --------------------------------------------

  function initPigeonFlight() {
    const hero = document.querySelector('[data-pigeon-flight]');
    const bird = hero && hero.querySelector('[data-pigeon-avatar]');
    const button = hero && hero.querySelector('[data-pigeon-fly]');
    if (!hero || !bird || !button) {
      return;
    }

    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const lottieHost = bird.querySelector('[data-pigeon-lottie]');
    const idleAnimation = bird.dataset.pigeonIdle
      || (lottieHost ? (lottieHost.dataset.lottieAnimation || 'idle') : 'idle');
    const initialAnimation = lottieHost
      ? (lottieHost.dataset.lottieAnimation || 'idle')
      : 'idle';
    const introEat = !!lottieHost && initialAnimation === 'eat' && idleAnimation !== 'eat';

    let flying = false;
    let autoTimer = null;

    if (introEat) {
      initPigeonLottie(lottieHost, { loop: false });
      const eatStage = getLottieStage(lottieHost);
      const eatLayer = eatStage.layers.get(initialAnimation);
      if (eatLayer && eatLayer.promise) {
        eatLayer.promise.then((animation) => {
          if (!animation) {
            return;
          }
          animation.addEventListener('complete', () => {
            if (!flying) {
              setPigeonLottieAnimation(bird, idleAnimation);
            }
          }, { once: true });
        }).catch(() => {});
      }
      // Il pasto è già stato registrato: togliamo `fed` dalla barra indirizzi
      // così un refresh non fa rimangiare Pip all'infinito.
      if (window.history && typeof window.history.replaceState === 'function') {
        const currentUrl = new URL(window.location.href);
        if (currentUrl.searchParams.get('fed') === '1') {
          currentUrl.searchParams.delete('fed');
          window.history.replaceState(null, '', currentUrl.pathname + currentUrl.search + currentUrl.hash);
        }
      }
    } else {
      initPigeonLottie(lottieHost);
    }

    const styleForm = document.querySelector('.pigeon-style-form');
    if (styleForm && lottieHost && !reduceMotion.matches) {
      let previewTimer = 0;
      styleForm.addEventListener('change', () => {
        if (flying) {
          return;
        }
        window.clearTimeout(previewTimer);
        previewTimer = window.setTimeout(() => {
          if (flying) {
            return;
          }
          const checkedColor = styleForm.querySelector('input[name="color"]:checked');
          const checkedEyes = styleForm.querySelector('input[name="eyes"]:checked');
          const foodSelect = styleForm.querySelector('select[name="food"]');
          const accessories = [];
          styleForm.querySelectorAll('select[name^="accessory_"]').forEach((select) => {
            if (select.value) {
              accessories.push(select.value);
            }
          });
          applyPigeonLookToHost(lottieHost, {
            color: checkedColor ? checkedColor.value : 'grigio',
            eyes: checkedEyes && checkedEyes.value ? checkedEyes.value : null,
            food: foodSelect ? foodSelect.value : 'panettone',
            accessories,
          }, idleAnimation);
        }, 70);
      });
    }

    function finishFlight() {
      bird.classList.remove('is-flying');
      if (lottieHost) {
        setPigeonLottieAnimation(bird, idleAnimation);
      }
      button.disabled = false;
      flying = false;
    }

    function fly() {
      if (flying || document.visibilityState === 'hidden') {
        return;
      }

      flying = true;
      button.disabled = true;
      bird.classList.add('is-flying');
      if (lottieHost && !reduceMotion.matches) {
        setPigeonLottieAnimation(bird, 'fly');
      }

      if (typeof bird.animate !== 'function') {
        window.setTimeout(finishFlight, 900);
        return;
      }

      if (reduceMotion.matches) {
        const hop = bird.animate([
          { transform: 'translateY(0)' },
          { transform: 'translateY(-8px)' },
          { transform: 'translateY(0)' },
        ], { duration: 1100, easing: 'ease-in-out' });
        hop.addEventListener('finish', finishFlight);
        hop.addEventListener('cancel', finishFlight);
        return;
      }

      const heroRect = hero.getBoundingClientRect();
      const birdRect = bird.getBoundingClientRect();
      const travelX = Math.min(
        heroRect.width * 0.42,
        Math.max(0, heroRect.right - birdRect.right - 10)
      );
      const up = Math.min(58, Math.max(0, birdRect.top - 8));
      const down = Math.min(32, Math.max(0, heroRect.bottom - birdRect.bottom - 6));

      // Il piccione sale sopra la scheda, attraversa il nido in alto e torna
      // al posatoio: così non copre nome e personalità durante il volo.
      const flight = bird.animate([
        { transform: 'translate(0, 0) rotate(0deg) scale(1)' },
        {
          transform: 'translate(' + (travelX * 0.08) + 'px, ' + (-up) + 'px) rotate(-12deg) scale(0.92)',
          offset: 0.14,
        },
        {
          transform: 'translate(' + (travelX * 0.5) + 'px, ' + (-up) + 'px) rotate(-4deg) scale(0.9)',
          offset: 0.32,
        },
        {
          transform: 'translate(' + travelX + 'px, ' + (-up * 0.35) + 'px) rotate(9deg) scale(0.94)',
          offset: 0.5,
        },
        {
          transform: 'translate(' + (travelX * 0.75) + 'px, ' + down + 'px) rotate(6deg) scale(0.96)',
          offset: 0.68,
        },
        {
          transform: 'translate(' + (travelX * 0.3) + 'px, ' + (-up * 0.55) + 'px) rotate(-6deg) scale(0.98)',
          offset: 0.84,
        },
        { transform: 'translate(0, 0) rotate(0deg) scale(1)' },
      ], {
        duration: 6800,
        easing: 'ease-in-out',
      });
      flight.addEventListener('finish', finishFlight);
      flight.addEventListener('cancel', finishFlight);
    }

    function scheduleAutoFlight() {
      window.clearTimeout(autoTimer);
      if (reduceMotion.matches) {
        return;
      }
      autoTimer = window.setTimeout(() => {
        fly();
        scheduleAutoFlight();
      }, 45000 + Math.random() * 20000);
    }

    button.addEventListener('click', fly);

    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'visible') {
        scheduleAutoFlight();
      } else {
        window.clearTimeout(autoTimer);
      }
    });

    scheduleAutoFlight();
  }

  // --- Home: badge non letti ---------------------------------------------

  function initHome(root) {
    const url = root.dataset.notificationsUrl;
    const baseTitle = document.title;
    let timer = null;
    let polling = false;
    let stopped = false;

    function updateBadges(chats) {
      const counts = {};
      let total = 0;
      (chats || []).forEach((chat) => {
        counts[chat.username] = chat.unread;
        total += chat.unread;
      });

      document.querySelectorAll('[data-unread-for]').forEach((badge) => {
        const count = counts[badge.dataset.unreadFor] || 0;
        badge.textContent = String(count);
        badge.hidden = count === 0;
      });

      document.title = total > 0 ? '(' + total + ') ' + baseTitle : baseTitle;
    }

    async function poll() {
      if (polling || stopped) {
        return;
      }
      polling = true;
      try {
        const data = await apiRequest(url);
        updateBadges(data.chats);
      } catch (error) {
        if (error.status === 401) {
          window.location.reload();
          return;
        }
      } finally {
        polling = false;
        if (!stopped) {
          clearTimeout(timer);
          timer = setTimeout(poll, HOME_POLL_MS);
        }
      }
    }

    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'hidden') {
        stopped = true;
        clearTimeout(timer);
      } else {
        stopped = false;
        clearTimeout(timer);
        poll();
      }
    });

    if (document.visibilityState !== 'hidden') {
      poll();
    } else {
      stopped = true;
    }
  }

  // --- Profilo: anteprima avatar -------------------------------------------
  // Il grande avatar in testa al profilo si aggiorna mentre si scelgono
  // simbolo e colore, senza aspettare il salvataggio.

  function initAvatarPreview() {
    const preview = document.querySelector('[data-avatar-preview]');
    const form = document.querySelector('[data-avatar-form]');
    if (!preview || !form) {
      return;
    }

    const emojiInputs = Array.from(form.querySelectorAll('input[name="avatar_emoji"]'));
    const colorClasses = Array.from(
      form.querySelectorAll('input[name="avatar_color"]'),
      (input) => 'avatar-' + input.value
    );
    const artClasses = emojiInputs
      .map((input) => input.value)
      .filter((value) => value.startsWith('art-'))
      .map((value) => 'avatar-art-' + value.slice(4));

    form.addEventListener('change', (event) => {
      const input = event.target;
      if (!(input instanceof HTMLInputElement) || !input.checked) {
        return;
      }
      if (input.name === 'avatar_emoji') {
        preview.classList.remove('avatar-art', ...artClasses);
        if (input.value.startsWith('art-')) {
          preview.textContent = '';
          preview.classList.add('avatar-art', 'avatar-art-' + input.value.slice(4));
        } else {
          preview.textContent = input.value;
        }
      } else if (input.name === 'avatar_color') {
        colorClasses.forEach((name) => preview.classList.remove(name));
        preview.classList.add('avatar-' + input.value);
      }
    });
  }

  // --- Invito -------------------------------------------------------------
  // Condivide il link del sito con il testo d'invito: usa il foglio di
  // condivisione nativo dove c'è, altrimenti copia negli appunti.

  function initInvite() {
    const buttons = Array.from(document.querySelectorAll('[data-invite]'));
    if (buttons.length === 0) {
      return;
    }

    async function copyText(text) {
      if (navigator.clipboard && window.isSecureContext) {
        try {
          await navigator.clipboard.writeText(text);
          return true;
        } catch (error) {
          // fallback sotto
        }
      }
      const area = el('textarea');
      area.value = text;
      area.setAttribute('readonly', '');
      area.style.position = 'fixed';
      area.style.opacity = '0';
      document.body.appendChild(area);
      area.select();
      let copied = false;
      try {
        copied = document.execCommand('copy');
      } catch (error) {
        copied = false;
      }
      area.remove();
      return copied;
    }

    buttons.forEach((button) => {
      const label = button.textContent;
      let resetTimer = 0;

      button.addEventListener('click', async () => {
        const url = button.dataset.inviteUrl || document.baseURI;
        const text = button.dataset.inviteText || '';

        if (navigator.share) {
          try {
            await navigator.share({ title: document.title, text, url });
            return;
          } catch (error) {
            if (error && error.name === 'AbortError') {
              return;
            }
          }
        }

        const copied = await copyText(text ? text + ' ' + url : url);
        if (!copied) {
          // Ultima spiaggia: mostra il testo da copiare a mano.
          try {
            window.prompt(t('js.invite_manual'), text ? text + ' ' + url : url);
          } catch (error) {
            // il browser può bloccare i prompt
          }
        }
        button.textContent = copied ? t('js.invite_copied') : t('js.invite_failed');
        window.clearTimeout(resetTimer);
        resetTimer = window.setTimeout(() => {
          button.textContent = label;
        }, 2200);
      });
    });
  }

  // --- Chat ---------------------------------------------------------------

  function initChat(root) {
    const me = root.dataset.me;
    const meEmoji = root.dataset.meEmoji || '🕊️';
    const meColor = root.dataset.meColor || 'amber';
    const meAvatar = root.dataset.meAvatar || ('avatar avatar-' + meColor);
    const otherUser = root.dataset.with;
    const otherEmoji = root.dataset.otherEmoji || '📜';
    const otherColor = root.dataset.otherColor || 'slate';
    const otherAvatar = root.dataset.otherAvatar || ('avatar avatar-' + otherColor);
    const csrf = root.dataset.csrf;
    const messagesUrl = root.dataset.messagesUrl;
    const typingUrl = root.dataset.typingUrl || '';
    const pigeonUrl = root.dataset.pigeonUrl;
    const nidoUrl = root.dataset.nidoUrl;
    const chatUrl = root.dataset.chatUrl || '';
    const focusId = parseInt(root.dataset.focusId || '0', 10) || 0;
    const editWindowMs = (parseInt(root.dataset.editWindow || '900', 10) || 900) * 1000;
    const loginUrl = root.dataset.loginUrl || 'login.php';
    const notifyMessages = root.dataset.notifyMessages === '1';
    const notifyPigeon = root.dataset.notifyPigeon === '1';
    const baseTitle = document.title;
    const bootTime = Date.now();

    const messagesEl = root.querySelector('[data-messages]');
    const panelEl = root.querySelector('[data-pigeon-panel]');
    const flightLayer = root.querySelector('[data-chat-flight]');
    const form = root.querySelector('[data-composer]');
    const input = form.querySelector('input[name="content"]');
    const submitBtn = form.querySelector('button[type="submit"]');
    const noteEl = root.querySelector('[data-chat-note]');
    const headSubEl = root.querySelector('.chat-head-sub');
    const defaultHeadSub = headSubEl ? headSubEl.textContent : '';
    const searchToggle = root.querySelector('[data-toggle-search]');
    const searchPanel = root.querySelector('[data-chat-search]');
    const searchForm = root.querySelector('[data-chat-search-form]');
    const searchInput = root.querySelector('#chat-search-input');
    const searchResultsEl = root.querySelector('[data-chat-search-results]');
    const closeSearchBtn = root.querySelector('[data-close-search]');
    const composerContext = root.querySelector('[data-composer-context]');
    const composerContextLabel = root.querySelector('[data-composer-context-label]');
    const composerContextCancel = root.querySelector('[data-composer-context-cancel]');
    const pinnedBanner = root.querySelector('[data-pinned-banner]');
    const pinnedTextEl = root.querySelector('[data-pinned-text]');
    const pinnedOpen = root.querySelector('[data-pinned-open]');
    const pinnedRemove = root.querySelector('[data-pinned-remove]');
    const stickerToggle = root.querySelector('[data-toggle-stickers]');
    const stickerPicker = root.querySelector('[data-sticker-picker]');
    const stickerNamesFromServer = (root.dataset.stickerNames || '')
      .split(',')
      .map((item) => item.trim())
      .filter(Boolean);
    const stickerNames = stickerNamesFromServer.length > 0
      ? stickerNamesFromServer
      : [
          'idle', 'fly', 'peck', 'coo', 'turn', 'walk',
          'hop', 'sleep', 'happy', 'dance', 'read', 'sad', 'skate', 'eat', 'flies-around',
        ];
    let stickerPickerBuilt = false;
    const defaultSubmitLabel = submitBtn.textContent;
    const REACTION_EMOJIS = ['❤️', '😂', '😮', '😢', '👍', '🐦'];
    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const defaultPlaceholder = input.placeholder;
    let chatStatus = root.dataset.chatStatus || 'none';
    let chatCanSend = !input.disabled;

    function applyChatState(chat) {
      if (!chat) {
        return;
      }
      chatCanSend = chat.can_send === true;
      input.disabled = !chatCanSend;
      submitBtn.disabled = !chatCanSend;
      if (stickerToggle) {
        stickerToggle.disabled = !chatCanSend;
      }
      form.classList.toggle('is-disabled', !chatCanSend);
      if (chatCanSend) {
        input.placeholder = defaultPlaceholder;
      } else if (chat.send_block_reason) {
        input.placeholder = chat.send_block_reason;
      }
    }

    let lastId = 0;
    let pollTimer = null;
    let polling = false;
    let paused = true;
    let backoff = 0;
    let immediate = false;
    let lastPigeonSignature = '';
    let pigeonName = '';
    let unread = 0;
    let initialLoadDone = false;
    let lastPigeonData = null;
    let lastStickerStyleSignature = JSON.stringify(null);
    let flightPigeon = null;
    let flightPigeonKey = '';
    let flying = false;
    let autoFlightTimer = null;
    let autoFlights = 0;
    let activeFlight = null;
    let flightFacing = 1;
    let lastFlightPattern = '';
    let pendingFlightRequest = false;
    let lastSync = '';
    let partnerReadId = 0;
    let partnerReadsEnabled = false;
    let partnerTyping = false;
    let replyTarget = null;
    let editingMessage = null;
    let editDraftBefore = '';
    let focusUsed = false;
    let activePicker = null;
    let activeMenu = null;
    let pinnedMessage = null;
    let firstUnreadId = 0;
    let dividerPlaced = false;
    let lastTypingSentAt = 0;
    let typingStopTimer = null;
    let searchDebounce = null;
    const pendingActions = new Set();
    const messageCache = new Map();
    const seen = new Set();
    const CHAT_PERCH_SCALE = 0.55;
    const draftKey = 'pigeon-draft:' + otherUser;
    let overlaySyncQueued = false;

    function syncOverlayHistory() {
      if (overlaySyncQueued) {
        return;
      }
      overlaySyncQueued = true;
      Promise.resolve().then(() => {
        overlaySyncQueued = false;
        const open = Boolean(
          activePicker
          || activeMenu
          || (stickerPicker && !stickerPicker.hidden)
          || (searchPanel && !searchPanel.hidden)
          || editingMessage !== null
          || replyTarget !== null
        );
        pwaNav.setOverlay(open);
      });
    }

    function showNote(message) {
      noteEl.textContent = message;
      noteEl.hidden = false;
    }

    function hideNote() {
      if (!noteEl.hidden) {
        noteEl.hidden = true;
        noteEl.textContent = '';
      }
    }

    function goToLogin() {
      pwaNav.navigate(loginUrl);
    }

    function canPollHidden() {
      return ('Notification' in window)
        && Notification.permission === 'granted'
        && (notifyMessages || notifyPigeon);
    }

    function updateUnreadTitle() {
      document.title = unread > 0 ? '(' + unread + ') ' + baseTitle : baseTitle;
    }

    function schedule(delay) {
      clearTimeout(pollTimer);
      pollTimer = setTimeout(poll, delay);
    }

    function pollNow() {
      immediate = true;
      clearTimeout(pollTimer);
      if (!polling && !paused) {
        poll();
      }
    }

    function stopPolling() {
      paused = true;
      clearTimeout(pollTimer);
    }

    function startPolling() {
      paused = false;
      pollNow();
    }

    async function poll() {
      if (polling || paused) {
        return;
      }
      polling = true;
      const hidden = document.visibilityState === 'hidden';

      try {
        const url = messagesUrl
          + '?with=' + encodeURIComponent(otherUser)
          + '&since_id=' + encodeURIComponent(String(lastId))
          + (hidden ? '' : '&mark_read=1')
          + (lastSync !== '' && lastId > 0 ? '&since_change=' + encodeURIComponent(lastSync) : '')
          + (!focusUsed && focusId > 0 && lastId === 0 ? '&around_id=' + encodeURIComponent(String(focusId)) : '');

        const data = await apiRequest(url);
        const nextStatus = data.chat && data.chat.status
          ? String(data.chat.status)
          : chatStatus;
        if (nextStatus !== chatStatus) {
          window.location.reload();
          return;
        }
        applyChatState(data.chat);

        if (typeof data.sync_at === 'string' && data.sync_at !== '') {
          lastSync = data.sync_at;
        }

        const loading = messagesEl.querySelector('.messages-loading');
        if (loading) {
          loading.remove();
        }

        const incoming = Array.isArray(data.messages) ? data.messages : [];
        if (hidden) {
          countIncoming(incoming);
        }

        if (lastId === 0 && Number(data.first_unread_id) > 0) {
          firstUnreadId = Number(data.first_unread_id);
        }
        renderPigeon(data.pigeon);
        appendMessages(incoming);
        focusUsed = true;
        if (Array.isArray(data.changes)) {
          data.changes.forEach((message) => updateMessage(message));
        }
        updateReceipts(data.receipts);
        setPartnerTyping(data.typing === true);
        renderPinned(data.pinned === undefined ? null : data.pinned);
        backoff = 0;
        if (!hidden) {
          unread = 0;
          updateUnreadTitle();
          hideNote();
        }
      } catch (error) {
        if (error.status === 401) {
          goToLogin();
          return;
        }
        if (error.status === 400 || error.status === 404) {
          showNote(error.message);
          paused = true;
          return;
        }
        backoff = backoff === 0 ? 2000 : Math.min(backoff * 2, MAX_BACKOFF_MS);
        showNote(error.network ? t('js.connection_retrying') : error.message);
      } finally {
        polling = false;
        if (paused) {
          return;
        }
        if (immediate) {
          immediate = false;
          schedule(0);
        } else if (backoff > 0) {
          schedule(backoff);
        } else {
          schedule(document.visibilityState === 'hidden' ? CHAT_HIDDEN_POLL_MS : CHAT_POLL_MS);
        }
      }
    }

    function countIncoming(messages) {
      let notable = [];
      for (const message of messages) {
        if (!message) {
          continue;
        }
        if (message.is_pigeon) {
          if (!notifyPigeon) {
            continue;
          }
        } else if (message.author === me || !notifyMessages) {
          continue;
        }
        // La prima richiesta in background restituisce anche la cronologia:
        // notifichiamo solo i messaggi arrivati dopo l'apertura della pagina.
        const created = Date.parse(message.created_at);
        if (Number.isFinite(created) && created < bootTime - 5000) {
          continue;
        }
        notable.push(message);
      }
      if (notable.length === 0) {
        return;
      }

      unread += notable.length;
      updateUnreadTitle();
    }

    function appendFormattedText(container, text) {
      const source = String(text ?? '');
      const pattern = /(`[^`\n]+`|\*\*[^*\n]+\*\*|\*[^*\n]+\*|_[^_\n]+_|~[^~\n]+~|https?:\/\/[^\s<>]+)/g;
      let lastIndex = 0;
      let match;
      while ((match = pattern.exec(source)) !== null) {
        if (match.index > lastIndex) {
          container.appendChild(document.createTextNode(source.slice(lastIndex, match.index)));
        }
        const token = match[0];
        if (token.startsWith('`')) {
          container.appendChild(el('code', null, token.slice(1, -1)));
        } else if (token.startsWith('**')) {
          container.appendChild(el('strong', null, token.slice(2, -2)));
        } else if (token.startsWith('*')) {
          container.appendChild(el('em', null, token.slice(1, -1)));
        } else if (token.startsWith('_')) {
          container.appendChild(el('em', null, token.slice(1, -1)));
        } else if (token.startsWith('~')) {
          container.appendChild(el('del', null, token.slice(1, -1)));
        } else {
          let url = token;
          let trailing = '';
          const punct = url.match(/[.,;:!?)\]}'"»]+$/);
          if (punct) {
            trailing = punct[0];
            url = url.slice(0, -trailing.length);
          }
          const link = el('a', null, url);
          link.href = url;
          link.target = '_blank';
          link.rel = 'noopener noreferrer nofollow';
          container.appendChild(link);
          if (trailing !== '') {
            container.appendChild(document.createTextNode(trailing));
          }
        }
        lastIndex = pattern.lastIndex;
      }
      if (lastIndex < source.length) {
        container.appendChild(document.createTextNode(source.slice(lastIndex)));
      }
    }

    function plainMessageText(text) {
      return String(text ?? '')
        .replace(/`([^`\n]+)`/g, '$1')
        .replace(/\*\*([^*\n]+)\*\*/g, '$1')
        .replace(/\*([^*\n]+)\*/g, '$1')
        .replace(/_([^_\n]+)_/g, '$1')
        .replace(/~([^~\n]+)~/g, '$1')
        .replace(/\s+/g, ' ')
        .trim();
    }

    function stickerLabel(sticker) {
      return t('sticker.' + sticker);
    }

    function messagePreviewText(message) {
      if (!message) {
        return '';
      }
      if (message.is_deleted || message.is_expired) {
        return message.is_expired ? t('js.expired_message') : t('js.deleted_message');
      }
      if (message.sticker) {
        return t('js.sticker_label', { name: stickerLabel(message.sticker) });
      }
      return plainMessageText(message.content);
    }

    function currentPigeonStyle() {
      return lastPigeonData && lastPigeonData.style ? lastPigeonData.style : null;
    }

    function messageAuthorName(message) {
      if (!message) {
        return '';
      }
      if (message.is_pigeon) {
        return pigeonName || t('js.pigeon_default');
      }
      if (message.author === me) {
        return t('js.you');
      }
      return message.author || '';
    }

    function replyAuthorName(reply) {
      if (!reply) {
        return '';
      }
      if (reply.is_pigeon) {
        return pigeonName || t('js.pigeon_default');
      }
      if (reply.author === me) {
        return t('js.you');
      }
      return reply.author || '';
    }

    function canEditMessage(message) {
      if (!message || message.is_pigeon || message.author !== me
        || message.is_deleted || message.sticker) {
        return false;
      }
      const created = Date.parse(message.created_at);
      if (!Number.isFinite(created)) {
        return false;
      }
      return (Date.now() - created) <= editWindowMs;
    }

    function canDeleteMessage(message) {
      return !!message && !message.is_pigeon && message.author === me && !message.is_deleted;
    }

    function miniAction(action, icon, label, id) {
      const button = el('button', 'log-action', icon);
      button.type = 'button';
      button.dataset.messageAction = action;
      button.dataset.messageId = String(id);
      button.setAttribute('aria-label', label);
      button.title = label;
      return button;
    }

    function updateMessageStatus(row, message) {
      const statusEl = row.querySelector('[data-log-status]');
      if (!statusEl) {
        return;
      }
      const read = partnerReadsEnabled && partnerReadId >= message.id;
      statusEl.textContent = read ? '✓✓' : '✓';
      statusEl.classList.toggle('is-read', read);
      const label = read ? t('js.read') : t('js.sent');
      statusEl.setAttribute('aria-label', label);
      statusEl.title = label;
    }

    function updateAllStatuses() {
      messageCache.forEach((message, id) => {
        const row = messagesEl.querySelector('.log-entry[data-message-id="' + id + '"]');
        if (row) {
          updateMessageStatus(row, message);
        }
      });
    }

    function updateReceipts(receipts) {
      if (!receipts) {
        return;
      }
      const enabled = receipts.enabled === true;
      const lastRead = Number(receipts.last_read_id) || 0;
      if (enabled === partnerReadsEnabled && lastRead === partnerReadId) {
        return;
      }
      partnerReadsEnabled = enabled;
      partnerReadId = lastRead;
      updateAllStatuses();
    }

    function setPartnerTyping(typing) {
      const next = typing === true;
      if (next === partnerTyping) {
        return;
      }
      partnerTyping = next;
      if (!headSubEl) {
        return;
      }
      headSubEl.textContent = next ? t('js.typing', { username: otherUser }) : defaultHeadSub;
      headSubEl.classList.toggle('is-typing', next);
    }

    function updateMessage(message) {
      if (!message || !Number.isInteger(message.id) || !messageCache.has(message.id)) {
        return;
      }
      const oldRow = messagesEl.querySelector('.log-entry[data-message-id="' + message.id + '"]');
      if (message.is_expired) {
        messageCache.delete(message.id);
        if (oldRow) {
          oldRow.remove();
        }
        if (editingMessage && editingMessage.id === message.id) {
          resetComposerContext(false);
          input.value = '';
        }
        if (pinnedMessage && pinnedMessage.id === message.id) {
          renderPinned(null);
        }
        return;
      }
      messageCache.set(message.id, message);
      if (oldRow) {
        if (activePicker && oldRow.contains(activePicker)) {
          closePicker();
        }
        if (activeMenu && oldRow.contains(activeMenu)) {
          closeMenu();
        }
        oldRow.replaceWith(buildMessage(message));
      }
    }

    function appendMessages(messages) {
      if (!Array.isArray(messages) || messages.length === 0) {
        maybeShowEmptyState();
        return;
      }

      const wasInitialLoad = !initialLoadDone;
      const stick = isNearBottom() || wasInitialLoad;
      let appended = 0;

      for (const message of messages) {
        if (!message || !Number.isInteger(message.id) || seen.has(message.id)) {
          continue;
        }
        seen.add(message.id);
        if (message.id > lastId) {
          lastId = message.id;
        }
        messageCache.set(message.id, message);
        messagesEl.appendChild(buildMessage(message));
        appended += 1;
      }

      if (appended === 0) {
        return;
      }

      removeEmptyState();
      initialLoadDone = true;

      if (!dividerPlaced && firstUnreadId > 0 && focusId === 0) {
        const rows = [...messagesEl.querySelectorAll('.log-entry')];
        const target = rows.find((row) => parseInt(row.dataset.messageId || '0', 10) >= firstUnreadId);
        if (target) {
          const divider = el('div', 'new-messages-divider');
          divider.setAttribute('role', 'separator');
          divider.setAttribute('aria-label', t('js.new_messages'));
          divider.appendChild(el('span', null, t('js.new_messages')));
          messagesEl.insertBefore(divider, target);
          dividerPlaced = true;
        }
      }

      if (!focusUsed && focusId > 0) {
        const target = messagesEl.querySelector('.log-entry[data-message-id="' + focusId + '"]');
        if (target) {
          target.classList.add('is-highlighted');
          requestAnimationFrame(() => {
            target.scrollIntoView({ block: 'center' });
          });
          window.setTimeout(() => target.classList.remove('is-highlighted'), 2600);
          return;
        }
      }

      if (stick) {
        scrollToBottom(wasInitialLoad);
      }
    }

    function buildMessage(message) {
      const isPigeon = message.is_pigeon === true;
      const isMine = !isPigeon && message.author === me;
      const hasSticker = !!message.sticker && !message.is_deleted;

      const row = el('article', 'log-entry '
        + (isPigeon ? 'log-pigeon' : isMine ? 'log-mine' : 'log-theirs')
        + (message.is_deleted ? ' is-deleted' : '')
        + (hasSticker ? ' is-sticker' : ''));
      row.dataset.messageId = String(message.id);

      const avatar = isPigeon
        ? buildPigeonArt('log-avatar log-avatar-pigeon')
        : el('span', 'log-avatar ' + (isMine ? meAvatar : otherAvatar),
            isMine ? meEmoji : otherEmoji);
      avatar.setAttribute('aria-hidden', 'true');
      row.appendChild(avatar);

      const body = el('div', 'log-body');
      const meta = el('header', 'log-meta');
      meta.appendChild(el('span', 'log-author', messageAuthorName(message)));
      const time = el('time', 'log-time', formatTime(message.created_at));
      time.dateTime = message.created_at;
      meta.appendChild(time);
      if (message.edited_at && !message.is_deleted) {
        meta.appendChild(el('span', 'log-edited', t('js.edited')));
      }
      if (message.expires_at && !message.is_deleted && !message.is_expired) {
        const expiring = el('span', 'log-expiring', '⏳');
        expiring.setAttribute('aria-label', t('js.expiring_message'));
        expiring.title = t('js.expiring_message');
        meta.appendChild(expiring);
      }
      if (isMine) {
        const status = el('span', 'log-status');
        status.dataset.logStatus = '';
        meta.appendChild(status);
      }
      const actions = el('span', 'log-actions');
      if (!message.is_deleted) {
        actions.appendChild(miniAction('reply', '↩', t('js.reply'), message.id));
        actions.appendChild(miniAction('react', '😊', t('js.react'), message.id));
        actions.appendChild(miniAction('more', '⋯', t('js.more'), message.id));
      }
      meta.appendChild(actions);
      body.appendChild(meta);

      if (message.reply_to) {
        const reply = el('div', 'log-reply');
        reply.dataset.replyTo = String(message.reply_to.id);
        reply.appendChild(el('strong', 'log-reply-author', replyAuthorName(message.reply_to)));
        reply.appendChild(document.createTextNode(': '));
        reply.appendChild(el('span', 'log-reply-text', messagePreviewText(message.reply_to)));
        body.appendChild(reply);
      }

      if (hasSticker) {
        const stickerWrap = el('div', 'log-sticker');
        const art = buildPigeonLottie('log-sticker-art', message.sticker, {
          loop: true,
          autoplay: true,
          style: currentPigeonStyle(),
        });
        art.setAttribute('aria-hidden', 'true');
        stickerWrap.appendChild(art);
        stickerWrap.appendChild(el('span', 'sr-only',
          t('js.sticker_label', { name: stickerLabel(message.sticker) })));
        body.appendChild(stickerWrap);
      } else {
        const text = el('p', 'log-text' + (message.is_deleted ? ' is-deleted' : ''));
        if (message.is_deleted) {
          text.textContent = t('js.deleted_message');
        } else {
          appendFormattedText(text, message.content);
        }
        body.appendChild(text);
      }

      if (Array.isArray(message.reactions) && message.reactions.length > 0) {
        const reactions = el('div', 'log-reactions');
        const summary = message.reactions
          .map((reaction) => reaction.emoji + (reaction.count > 1 ? ' ' + reaction.count : ''))
          .join(' ');
        reactions.setAttribute('aria-label', t('js.reactions_aria', { summary }));
        message.reactions.forEach((reaction) => {
          const chip = el('button', 'reaction-chip' + (reaction.mine ? ' is-mine' : ''));
          chip.type = 'button';
          chip.dataset.messageAction = 'react';
          chip.dataset.messageId = String(message.id);
          chip.dataset.reaction = reaction.emoji;
          chip.setAttribute('aria-pressed', reaction.mine ? 'true' : 'false');
          chip.setAttribute('aria-label', t('js.react_with', { emoji: reaction.emoji }));
          chip.textContent = reaction.emoji + (reaction.count > 1 ? ' ' + reaction.count : '');
          reactions.appendChild(chip);
        });
        body.appendChild(reactions);
      }

      row.appendChild(body);
      updateMessageStatus(row, message);
      return row;
    }

    function maybeShowEmptyState() {
      if (initialLoadDone || messagesEl.querySelector('.log-entry')) {
        return;
      }
      removeEmptyState();
      const empty = el('div', 'messages-empty');
      const bird = buildPigeonArt('messages-empty-bird', { egg: true });
      bird.setAttribute('aria-hidden', 'true');
      empty.appendChild(bird);
      empty.appendChild(el('p', 'messages-empty-title', t('js.empty_title')));
      empty.appendChild(el('p', 'muted', t('js.empty_body')));
      messagesEl.appendChild(empty);
      initialLoadDone = true;
    }

    function removeEmptyState() {
      const empty = messagesEl.querySelector('.messages-empty');
      if (empty) {
        empty.remove();
      }
    }

    function isNearBottom() {
      return messagesEl.scrollHeight - messagesEl.scrollTop - messagesEl.clientHeight < 80;
    }

    function scrollToBottom(instant = false) {
      requestAnimationFrame(() => {
        if (!instant) {
          messagesEl.scrollTop = messagesEl.scrollHeight;
          return;
        }
        // All'apertura della chat si salta subito in fondo: con
        // scroll-behavior: smooth il salto verrebbe animato e sembrerebbe
        // che la chat scorra da sola.
        const previousBehavior = messagesEl.style.scrollBehavior;
        messagesEl.style.scrollBehavior = 'auto';
        messagesEl.scrollTop = messagesEl.scrollHeight;
        messagesEl.style.scrollBehavior = previousBehavior;
      });
    }

    // --- Risposte, modifica, reazioni, ricerca -----------------------------

    function updateComposerContext() {
      syncOverlayHistory();
      if (!composerContext) {
        return;
      }
      if (editingMessage) {
        composerContext.hidden = false;
        composerContextLabel.textContent = t('js.editing_message');
        submitBtn.textContent = t('js.save');
      } else if (replyTarget) {
        composerContext.hidden = false;
        const preview = replyTarget.preview ? ' — ' + replyTarget.preview : '';
        composerContextLabel.textContent = t('js.replying_to', { author: replyTarget.author }) + preview;
        submitBtn.textContent = defaultSubmitLabel;
      } else {
        composerContext.hidden = true;
        composerContextLabel.textContent = '';
        submitBtn.textContent = defaultSubmitLabel;
      }
    }

    function resetComposerContext(restoreInput) {
      const wasEditing = editingMessage !== null;
      editingMessage = null;
      replyTarget = null;
      updateComposerContext();
      if (wasEditing && restoreInput) {
        input.value = editDraftBefore;
      }
      editDraftBefore = '';
    }

    function startReply(message) {
      closePicker();
      closeMenu();
      if (editingMessage) {
        editingMessage = null;
        input.value = editDraftBefore;
        editDraftBefore = '';
      }
      replyTarget = {
        id: message.id,
        author: messageAuthorName(message),
        preview: messagePreviewText(message).slice(0, 60),
      };
      updateComposerContext();
      input.focus();
    }

    function startEdit(message) {
      if (!canEditMessage(message)) {
        return;
      }
      closePicker();
      closeMenu();
      editDraftBefore = input.value;
      replyTarget = null;
      editingMessage = { id: message.id };
      input.value = message.content;
      updateComposerContext();
      input.focus();
      try {
        input.setSelectionRange(input.value.length, input.value.length);
      } catch (error) {
        // Campo non selezionabile in alcuni browser.
      }
    }

    function closePicker() {
      if (activePicker) {
        const row = activePicker.closest('.log-entry');
        if (row) {
          row.classList.remove('has-picker');
        }
        activePicker.remove();
        activePicker = null;
        syncOverlayHistory();
      }
    }

    function closeMenu() {
      if (activeMenu) {
        const row = activeMenu.closest('.log-entry');
        if (row) {
          row.classList.remove('has-menu');
        }
        activeMenu.remove();
        activeMenu = null;
        syncOverlayHistory();
      }
    }

    function menuItem(action, icon, label, id, extraClass) {
      const button = el('button', 'message-menu-item' + (extraClass ? ' ' + extraClass : ''));
      button.type = 'button';
      button.dataset.messageAction = action;
      if (id) {
        button.dataset.messageId = String(id);
      }
      button.appendChild(el('span', 'message-menu-icon', icon));
      button.appendChild(el('span', null, label));
      return button;
    }

    function openMessageMenu(message, button) {
      const wasSame = activeMenu && activeMenu.dataset.menuFor === String(message.id);
      closeMenu();
      if (wasSame) {
        return;
      }
      const row = button.closest('.log-entry');
      const body = row ? row.querySelector('.log-body') : null;
      if (!body) {
        return;
      }
      const menu = el('div', 'message-menu');
      menu.dataset.menuFor = String(message.id);
      menu.appendChild(menuItem('bookmark', '🔖',
        message.saved ? t('js.unbookmark') : t('js.bookmark'),
        message.id, message.saved ? 'is-active' : ''));
      const isPinned = pinnedMessage && pinnedMessage.id === message.id;
      menu.appendChild(menuItem(isPinned ? 'unpin' : 'pin', '📌',
        isPinned ? t('js.unpin') : t('js.pin'), message.id));
      if (canEditMessage(message)) {
        menu.appendChild(menuItem('edit', '✎', t('js.edit'), message.id));
      }
      if (canDeleteMessage(message)) {
        menu.appendChild(menuItem('delete', '🗑', t('js.delete'), message.id, 'is-danger'));
      }
      body.appendChild(menu);
      activeMenu = menu;
      row.classList.add('has-menu');
      syncOverlayHistory();
    }

    function stickerNameLabel(sticker) {
      return t('sticker.' + sticker);
    }

    function buildStickerPicker() {
      if (stickerPickerBuilt || !stickerPicker) {
        return;
      }

      // Le animazioni nuove sono più pesanti: carichiamo solo quelle visibili
      // nella griglia dello sticker picker, il resto quando si scorre.
      const loadStickerArt = (placeholder, name) => {
        const art = buildPigeonLottie('sticker-option-art', name, {
          loop: true,
          autoplay: true,
          style: currentPigeonStyle(),
        });
        art.setAttribute('aria-hidden', 'true');
        placeholder.replaceWith(art);
      };
      let stickerObserver = null;
      if ('IntersectionObserver' in window) {
        stickerObserver = new IntersectionObserver((entries) => {
          entries.forEach((entry) => {
            if (!entry.isIntersecting) {
              return;
            }
            stickerObserver.unobserve(entry.target);
            const placeholder = entry.target.querySelector('.sticker-option-art');
            if (placeholder) {
              loadStickerArt(placeholder, entry.target.dataset.stickerName);
            }
          });
        }, { root: stickerPicker, rootMargin: '80px' });
      }

      stickerNames.forEach((name) => {
        const button = el('button', 'sticker-option');
        button.type = 'button';
        button.dataset.stickerName = name;
        const label = stickerNameLabel(name);
        button.setAttribute('aria-label', t('js.send_sticker', { name: label }));
        button.appendChild(el('span', 'sticker-option-art'));
        button.appendChild(el('span', 'sticker-option-label', label));
        stickerPicker.appendChild(button);
        if (stickerObserver) {
          stickerObserver.observe(button);
        } else {
          const placeholder = button.querySelector('.sticker-option-art');
          if (placeholder) {
            loadStickerArt(placeholder, name);
          }
        }
      });
      stickerPickerBuilt = true;
    }

    function closeStickerPicker() {
      if (!stickerPicker) {
        return;
      }
      const wasOpen = !stickerPicker.hidden;
      stickerPicker.hidden = true;
      if (stickerToggle) {
        stickerToggle.setAttribute('aria-expanded', 'false');
      }
      if (wasOpen) {
        syncOverlayHistory();
      }
    }

    function openStickerPicker() {
      if (!stickerPicker || !chatCanSend) {
        return;
      }
      buildStickerPicker();
      closePicker();
      closeMenu();
      stickerPicker.hidden = false;
      if (stickerToggle) {
        stickerToggle.setAttribute('aria-expanded', 'true');
      }
      syncOverlayHistory();
    }

    function renderPinned(pinned) {
      pinnedMessage = pinned && !pinned.is_deleted && !pinned.is_expired ? pinned : null;
      if (!pinnedBanner || !pinnedTextEl) {
        return;
      }
      if (!pinnedMessage) {
        pinnedBanner.hidden = true;
        pinnedTextEl.textContent = '';
        return;
      }
      pinnedBanner.hidden = false;
      pinnedTextEl.textContent = messageAuthorName(pinnedMessage) + ': ' + messagePreviewText(pinnedMessage);
    }

    async function pinMessageAction(action, message) {
      try {
        const body = action === 'unpin'
          ? { with: otherUser, action: 'unpin' }
          : { with: otherUser, action: 'pin', message_id: message.id };
        const data = await apiRequest(messagesUrl, { body, csrf });
        renderPinned(data.pinned === undefined ? null : data.pinned);
        hideNote();
        pollNow();
      } catch (error) {
        if (error.status === 401) {
          goToLogin();
          return;
        }
        showNote(error.message);
      }
    }

    async function toggleBookmark(message) {
      const key = 'bookmark:' + message.id;
      if (pendingActions.has(key)) {
        return;
      }
      pendingActions.add(key);
      try {
        const data = await apiRequest(messagesUrl, {
          body: { with: otherUser, action: 'bookmark', message_id: message.id },
          csrf,
        });
        if (data.message) {
          updateMessage(data.message);
        }
        hideNote();
        pollNow();
      } catch (error) {
        if (error.status === 401) {
          goToLogin();
          return;
        }
        showNote(error.message);
      } finally {
        pendingActions.delete(key);
      }
    }

    async function sendSticker(sticker) {
      if (!chatCanSend || !stickerNames.includes(sticker)) {
        return;
      }
      try {
        const data = await apiRequest(messagesUrl, {
          body: { with: otherUser, action: 'send', sticker },
          csrf,
        });
        const nextStatus = data.chat && data.chat.status
          ? String(data.chat.status)
          : chatStatus;
        if (nextStatus !== chatStatus) {
          window.location.reload();
          return;
        }
        applyChatState(data.chat);
        hideNote();
        pollNow();
      } catch (error) {
        if (error.status === 401) {
          goToLogin();
          return;
        }
        showNote(error.message);
      }
    }

    function openReactionPicker(message, button) {
      const wasSame = activePicker && activePicker.dataset.pickerFor === String(message.id);
      closePicker();
      closeMenu();
      if (wasSame) {
        return;
      }
      const row = button.closest('.log-entry');
      const body = row ? row.querySelector('.log-body') : null;
      if (!body) {
        return;
      }
      const picker = el('div', 'reaction-picker');
      picker.dataset.pickerFor = String(message.id);
      REACTION_EMOJIS.forEach((emoji) => {
        const option = el('button', 'reaction-option', emoji);
        option.type = 'button';
        option.dataset.messageAction = 'react';
        option.dataset.messageId = String(message.id);
        option.dataset.reaction = emoji;
        option.setAttribute('aria-label', t('js.react_with', { emoji }));
        picker.appendChild(option);
      });
      body.appendChild(picker);
      activePicker = picker;
      row.classList.add('has-picker');
      syncOverlayHistory();

      // Se il messaggio è in fondo alla lista, il picker sotto la bolla
      // finirebbe fuori dall'area visibile (o sotto il composer): aprilo sopra.
      const listRect = messagesEl.getBoundingClientRect();
      const bodyRect = body.getBoundingClientRect();
      const pickerRect = picker.getBoundingClientRect();
      const overflowsBottom = pickerRect.bottom > listRect.bottom - 6;
      const fitsAbove = bodyRect.top - pickerRect.height - 8 >= listRect.top;
      if (overflowsBottom && fitsAbove) {
        picker.classList.add('reaction-picker-up');
      }
    }

    async function reactToMessage(message, emoji) {
      const key = 'react:' + message.id;
      if (pendingActions.has(key)) {
        return;
      }
      pendingActions.add(key);
      closePicker();
      closeMenu();
      try {
        const data = await apiRequest(messagesUrl, {
          body: { with: otherUser, action: 'react', message_id: message.id, emoji },
          csrf,
        });
        if (data.message) {
          updateMessage(data.message);
        }
        hideNote();
        pollNow();
      } catch (error) {
        if (error.status === 401) {
          goToLogin();
          return;
        }
        showNote(error.message);
      } finally {
        pendingActions.delete(key);
      }
    }

    async function deleteMessage(message) {
      if (!window.confirm(t('js.delete_confirm'))) {
        return;
      }
      try {
        const data = await apiRequest(messagesUrl, {
          body: { with: otherUser, action: 'delete', message_id: message.id },
          csrf,
        });
        if (data.message) {
          updateMessage(data.message);
        }
        if (editingMessage && editingMessage.id === message.id) {
          resetComposerContext(false);
          input.value = '';
        }
        hideNote();
        pollNow();
      } catch (error) {
        if (error.status === 401) {
          goToLogin();
          return;
        }
        showNote(error.message);
      }
    }

    function sendTyping(active, force) {
      if (!typingUrl || chatStatus !== 'accepted') {
        return;
      }
      const now = Date.now();
      if (active && !force && now - lastTypingSentAt < 2000) {
        return;
      }
      lastTypingSentAt = active ? now : 0;
      apiRequest(typingUrl, {
        body: { with: otherUser, typing: active },
        csrf,
      }).catch(() => {});
    }

    function queueTypingFromInput() {
      if (editingMessage) {
        return;
      }
      window.clearTimeout(typingStopTimer);
      if (input.value.trim() === '') {
        sendTyping(false, true);
        return;
      }
      sendTyping(true, false);
      typingStopTimer = window.setTimeout(() => sendTyping(false, true), 3500);
    }

    function saveDraft() {
      if (editingMessage) {
        return;
      }
      try {
        if (input.value.trim() === '') {
          window.localStorage.removeItem(draftKey);
        } else {
          window.localStorage.setItem(draftKey, input.value);
        }
      } catch (error) {
        // localStorage può essere disabilitato.
      }
    }

    function restoreDraft() {
      if (editingMessage) {
        return;
      }
      try {
        const draft = window.localStorage.getItem(draftKey);
        if (draft) {
          input.value = draft;
        }
      } catch (error) {
        // localStorage può essere disabilitato.
      }
    }

    function openSearch() {
      if (!searchPanel) {
        return;
      }
      searchPanel.hidden = false;
      if (searchToggle) {
        searchToggle.setAttribute('aria-expanded', 'true');
      }
      if (searchInput) {
        searchInput.focus();
        searchInput.select();
      }
      syncOverlayHistory();
    }

    function closeSearch() {
      if (!searchPanel) {
        return;
      }
      searchPanel.hidden = true;
      if (searchToggle) {
        searchToggle.setAttribute('aria-expanded', 'false');
      }
      if (searchResultsEl) {
        searchResultsEl.replaceChildren();
      }
      window.clearTimeout(searchDebounce);
      syncOverlayHistory();
    }

    function renderSearchResults(results) {
      if (!searchResultsEl) {
        return;
      }
      searchResultsEl.replaceChildren();
      if (!Array.isArray(results) || results.length === 0) {
        searchResultsEl.appendChild(el('p', 'chat-search-empty muted', t('js.search_empty')));
        return;
      }
      const separator = chatUrl.includes('?') ? '&' : '?';
      results.forEach((result) => {
        const link = el('a', 'chat-search-result');
        link.href = chatUrl + separator + 'm=' + encodeURIComponent(String(result.id));
        const meta = el('span', 'chat-search-meta');
        meta.appendChild(el('strong', null, messageAuthorName(result)));
        const time = el('time', null, formatTime(result.created_at));
        time.dateTime = result.created_at;
        meta.appendChild(time);
        link.appendChild(meta);
        link.appendChild(el('span', 'chat-search-snippet', plainMessageText(result.content)));
        searchResultsEl.appendChild(link);
      });
    }

    async function runSearch() {
      if (!searchInput || !searchResultsEl) {
        return;
      }
      const query = searchInput.value.trim();
      if (query === '') {
        searchResultsEl.replaceChildren();
        return;
      }
      searchResultsEl.replaceChildren(el('p', 'chat-search-empty muted', t('js.searching')));
      try {
        const data = await apiRequest(
          messagesUrl + '?with=' + encodeURIComponent(otherUser)
            + '&search=' + encodeURIComponent(query)
        );
        if (searchInput.value.trim() !== query) {
          return;
        }
        renderSearchResults(data.results);
      } catch (error) {
        if (error.status === 401) {
          goToLogin();
          return;
        }
        searchResultsEl.replaceChildren(el('p', 'chat-search-empty muted', error.message));
      }
    }

    messagesEl.addEventListener('click', (event) => {
      const actionEl = event.target.closest('[data-message-action]');
      if (actionEl) {
        const id = parseInt(actionEl.dataset.messageId || '0', 10);
        const message = messageCache.get(id);
        if (message) {
          const action = actionEl.dataset.messageAction;
          if (action === 'react') {
            if (actionEl.dataset.reaction) {
              event.preventDefault();
              reactToMessage(message, actionEl.dataset.reaction);
            } else {
              event.stopPropagation();
              openReactionPicker(message, actionEl);
            }
          } else if (action === 'more') {
            event.preventDefault();
            event.stopPropagation();
            openMessageMenu(message, actionEl);
          } else if (action === 'reply') {
            event.preventDefault();
            closeMenu();
            startReply(message);
          } else if (action === 'edit') {
            event.preventDefault();
            closeMenu();
            startEdit(message);
          } else if (action === 'delete') {
            event.preventDefault();
            closeMenu();
            deleteMessage(message);
          } else if (action === 'bookmark') {
            event.preventDefault();
            closeMenu();
            toggleBookmark(message);
          } else if (action === 'pin' || action === 'unpin') {
            event.preventDefault();
            closeMenu();
            pinMessageAction(action, message);
          }
        }
        return;
      }
      if (activePicker && !event.target.closest('.reaction-picker')) {
        closePicker();
      }
      if (activeMenu && !event.target.closest('.message-menu')) {
        closeMenu();
      }
    });

    document.addEventListener('click', (event) => {
      if (activePicker && !event.target.closest('.reaction-picker')
        && !event.target.closest('[data-message-action="react"]')) {
        closePicker();
      }
      if (activeMenu && !event.target.closest('.message-menu')
        && !event.target.closest('[data-message-action="more"]')) {
        closeMenu();
      }
      if (stickerPicker && !stickerPicker.hidden
        && !event.target.closest('[data-sticker-picker]')
        && !event.target.closest('[data-toggle-stickers]')) {
        closeStickerPicker();
      }
    });

    pwaNav.onBack(() => {
      if (activePicker) {
        closePicker();
        return true;
      }
      if (activeMenu) {
        closeMenu();
        return true;
      }
      if (stickerPicker && !stickerPicker.hidden) {
        closeStickerPicker();
        return true;
      }
      if (searchPanel && !searchPanel.hidden) {
        closeSearch();
        return true;
      }
      if (editingMessage !== null || replyTarget !== null) {
        resetComposerContext(true);
        return true;
      }
      return false;
    });

    document.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape') {
        return;
      }
      if (activePicker) {
        closePicker();
      } else if (activeMenu) {
        closeMenu();
      } else if (stickerPicker && !stickerPicker.hidden) {
        closeStickerPicker();
      } else if (searchPanel && !searchPanel.hidden) {
        closeSearch();
      }
    });

    if (stickerToggle) {
      stickerToggle.addEventListener('click', () => {
        if (!stickerPicker) {
          return;
        }
        if (stickerPicker.hidden) {
          openStickerPicker();
        } else {
          closeStickerPicker();
        }
      });
    }
    if (stickerPicker) {
      stickerPicker.addEventListener('click', (event) => {
        const option = event.target.closest('[data-sticker-name]');
        if (!option) {
          return;
        }
        event.preventDefault();
        closeStickerPicker();
        sendSticker(option.dataset.stickerName);
      });
    }
    if (pinnedOpen) {
      pinnedOpen.addEventListener('click', () => {
        if (!pinnedMessage) {
          return;
        }
        const row = messagesEl.querySelector('.log-entry[data-message-id="' + pinnedMessage.id + '"]');
        if (row) {
          row.scrollIntoView({ block: 'center' });
          row.classList.add('is-highlighted');
          window.setTimeout(() => row.classList.remove('is-highlighted'), 2600);
        } else {
          const separator = chatUrl.includes('?') ? '&' : '?';
          pwaNav.navigate(chatUrl + separator + 'm=' + encodeURIComponent(String(pinnedMessage.id)));
        }
      });
    }
    if (pinnedRemove) {
      pinnedRemove.addEventListener('click', () => {
        if (pinnedMessage) {
          pinMessageAction('unpin', pinnedMessage);
        }
      });
    }

    if (searchToggle) {
      searchToggle.addEventListener('click', () => {
        closeStickerPicker();
        if (searchPanel && searchPanel.hidden) {
          openSearch();
        } else {
          closeSearch();
        }
      });
    }
    if (closeSearchBtn) {
      closeSearchBtn.addEventListener('click', closeSearch);
    }
    if (searchForm) {
      searchForm.addEventListener('submit', (event) => {
        event.preventDefault();
        window.clearTimeout(searchDebounce);
        runSearch();
      });
    }
    if (searchInput) {
      searchInput.addEventListener('input', () => {
        window.clearTimeout(searchDebounce);
        if (searchInput.value.trim() === '') {
          if (searchResultsEl) {
            searchResultsEl.replaceChildren();
          }
          return;
        }
        searchDebounce = window.setTimeout(runSearch, 350);
      });
    }
    if (composerContextCancel) {
      composerContextCancel.addEventListener('click', () => {
        resetComposerContext(true);
        input.focus();
      });
    }

    // --- Pannello piccione compatto ---------------------------------------

    function actionButton(action, label, className) {
      const button = el('button', className, label);
      button.type = 'button';
      button.dataset.action = action;
      return button;
    }

    function nidoLink() {
      const link = el('a', 'pigeon-nido-link', t('js.nido_link'));
      link.href = nidoUrl;
      return link;
    }

    // --- Volo libero sopra la chat ----------------------------------------

    function randomBetween(min, max) {
      return min + Math.random() * (max - min);
    }

    function pickOne(list) {
      return list[Math.floor(Math.random() * list.length)];
    }

    function chatBirdTransform(pos, facing, scale = 1, rotate = 0) {
      const safeScale = Math.max(0.05, scale);
      return 'translate3d(' + pos.x.toFixed(2) + 'px, ' + pos.y.toFixed(2)
        + 'px, 0) rotate(' + rotate.toFixed(2) + 'deg) scale('
        + (facing * safeScale).toFixed(4) + ', ' + safeScale.toFixed(4) + ')';
    }

    function placeChatBird(bird, pos, facing, scale = 1, rotate = 0) {
      bird.style.transform = chatBirdTransform(pos, facing, scale, rotate);
    }

    function setChatBirdAnimation(bird, animationName, options = {}) {
      bird.classList.remove('is-pecking', 'is-walking', 'is-cooing', 'is-idling');
      if (animationName === 'peck') {
        bird.classList.add('is-pecking');
      } else if (animationName === 'walk') {
        bird.classList.add('is-walking');
      } else if (animationName === 'coo') {
        bird.classList.add('is-cooing');
      } else if (animationName === 'idle') {
        bird.classList.add('is-idling');
      }

      if (pigeonLottieHost(bird)) {
        setPigeonLottieAnimation(bird, animationName, {
          loop: true,
          autoplay: true,
          speed: options.speed || 1,
        });
      }
    }

    function sleepFlight(flight, ms) {
      return new Promise((resolve) => {
        if (flight.cancelled) {
          resolve(false);
          return;
        }
        let settled = false;
        const wake = (ok) => {
          if (settled) {
            return;
          }
          settled = true;
          window.clearTimeout(timer);
          flight.timers.delete(timer);
          flight.wakers.delete(waker);
          resolve(ok);
        };
        const waker = () => wake(false);
        const timer = window.setTimeout(() => wake(true), ms);
        flight.timers.add(timer);
        flight.wakers.add(waker);
      });
    }

    function animateChatBird(flight, bird, keyframes, options) {
      return new Promise((resolve, reject) => {
        if (flight.cancelled) {
          reject(FLIGHT_ABORT);
          return;
        }
        if (typeof bird.animate !== 'function') {
          sleepFlight(flight, options.duration || 600).then((ok) => {
            if (ok) {
              resolve();
            } else {
              reject(FLIGHT_ABORT);
            }
          });
          return;
        }

        let animation;
        try {
          animation = bird.animate(keyframes, options);
        } catch (error) {
          reject(FLIGHT_ABORT);
          return;
        }
        flight.animations.add(animation);

        let settled = false;
        const finish = (aborted) => {
          if (settled) {
            return;
          }
          settled = true;
          flight.animations.delete(animation);
          if (aborted || flight.cancelled) {
            reject(FLIGHT_ABORT);
          } else {
            resolve();
          }
        };
        animation.addEventListener('finish', () => finish(false), { once: true });
        animation.addEventListener('cancel', () => finish(true), { once: true });
      });
    }

    function cancelActiveFlight() {
      const flight = activeFlight;
      if (!flight) {
        return;
      }
      flight.cancelled = true;
      flight.animations.forEach((animation) => {
        try {
          animation.cancel();
        } catch (error) {
          // Ignora animazioni già concluse.
        }
      });
      flight.animations.clear();
      flight.wakers.forEach((wake) => wake());
      flight.wakers.clear();
      flight.timers.forEach((id) => window.clearTimeout(id));
      flight.timers.clear();
      if (flightPigeon) {
        setPigeonLottiePlaying(flightPigeon, false);
      }
    }

    async function turnChatBird(flight, bird, nextFacing, options = {}) {
      if (flight.cancelled) {
        throw FLIGHT_ABORT;
      }
      if (nextFacing === flightFacing) {
        return;
      }

      const pos = options.pos || null;
      const scale = options.scale || 1;
      if (pigeonLottieHost(bird) && window.lottie && !reduceMotion.matches) {
        const turned = await playPigeonTurnOnce(bird, {
          speed: options.speed || randomBetween(2.1, 2.7),
        });
        if (flight.cancelled) {
          throw FLIGHT_ABORT;
        }
        if (!turned) {
          // Se Lottie non era pronto, il cambio di verso resta istantaneo.
        }
      }

      flightFacing = nextFacing;
      if (pos) {
        placeChatBird(bird, pos, flightFacing, scale, 0);
      }
    }

    function getChatFlightArea(bird) {
      const chatRect = root.getBoundingClientRect();
      const size = bird.offsetWidth || 88;
      const messagesRect = messagesEl.getBoundingClientRect();
      const composerRect = form.getBoundingClientRect();

      // Il volo resta dentro la colonna dei messaggi: su desktop esclude il
      // nido laterale, su mobile parte sotto il pannello del piccione.
      const minX = Math.max(0, messagesRect.left - chatRect.left + 4);
      const maxX = Math.max(minX, messagesRect.right - chatRect.left - size - 4);
      const topEdge = messagesRect.top - chatRect.top + 4;
      const bottomEdge = Math.min(
        messagesRect.bottom,
        composerRect.top
      ) - chatRect.top - size - 4;

      const maxY = Math.max(4, bottomEdge);
      let minY = Math.max(0, Math.min(topEdge, maxY));
      if (maxY - minY < 80) {
        minY = Math.max(0, maxY - 80);
      }

      return {
        minX,
        maxX,
        minY,
        maxY,
        width: Math.max(1, maxX - minX),
        height: Math.max(1, maxY - minY),
        size,
      };
    }

    function getChatHomePosition(bird) {
      const home = panelEl.querySelector('.pigeon-strip-dovecote')
        || panelEl.querySelector('[data-pigeon-fly]');
      if (!home) {
        return null;
      }
      const chatRect = root.getBoundingClientRect();
      const homeRect = home.getBoundingClientRect();
      const size = bird.offsetWidth || 88;

      // Appollaiato sul tetto della piccionaia, ben fuori dalla buca.
      return {
        x: homeRect.left - chatRect.left + homeRect.width * 0.62 - size / 2,
        y: homeRect.top - chatRect.top + homeRect.height * 0.12 - size / 2,
      };
    }

    function getChatPerchScale(bird) {
      const home = panelEl.querySelector('.pigeon-strip-dovecote')
        || panelEl.querySelector('[data-pigeon-fly]');
      if (!home) {
        return CHAT_PERCH_SCALE;
      }
      const width = home.getBoundingClientRect().width || 54;
      return Math.max(0.42, Math.min(1, (width / 54) * CHAT_PERCH_SCALE));
    }

    function perchChatBird(bird) {
      if (!bird || !bird.isConnected) {
        return false;
      }
      const home = getChatHomePosition(bird);
      if (!home) {
        return false;
      }

      bird.classList.add('is-flying');
      bird.classList.remove('is-airborne');
      placeChatBird(bird, home, flightFacing, getChatPerchScale(bird), 0);
      setChatBirdAnimation(bird, 'idle', { speed: 1 });
      return true;
    }

    function randomPointInArea(area, options = {}) {
      const from = options.from || null;
      const minDist = options.minDist || 0;
      const low = options.ground ? area.minY + area.height * 0.5 : area.minY;
      const high = Math.max(low, area.maxY);
      let fallback = null;
      let fallbackDist = -1;

      for (let attempt = 0; attempt < 14; attempt += 1) {
        const point = {
          x: randomBetween(area.minX, area.maxX),
          y: randomBetween(low, high),
        };
        if (!from) {
          return point;
        }
        const dist = Math.hypot(point.x - from.x, point.y - from.y);
        if (dist >= minDist) {
          return point;
        }
        if (dist > fallbackDist) {
          fallback = point;
          fallbackDist = dist;
        }
      }

      return fallback || { x: area.maxX, y: high };
    }

    function buildLegKeyframes(from, to, area, options) {
      const dx = to.x - from.x;
      const dy = to.y - from.y;
      const dist = Math.max(1, Math.hypot(dx, dy));
      const nx = -dy / dist;
      const ny = dx / dist;
      const bend = options.bend !== undefined
        ? options.bend
        : randomBetween(-0.26, 0.26);
      const lift = options.lift !== undefined
        ? options.lift
        : -randomBetween(0.04, 0.2) * Math.min(dist, 260);
      const c1 = {
        x: from.x + dx * 0.34 + nx * bend * dist,
        y: from.y + dy * 0.34 + ny * bend * dist + lift,
      };
      const c2 = {
        x: from.x + dx * 0.66 - nx * bend * dist * 0.55,
        y: from.y + dy * 0.66 - ny * bend * dist * 0.55 + lift * 0.75,
      };

      const minX = Math.min(area.minX, from.x, to.x);
      const maxX = Math.max(area.maxX, from.x, to.x);
      const minY = Math.min(area.minY, from.y, to.y);
      const maxY = Math.max(area.maxY, from.y, to.y);
      const pad = 6;
      const steps = options.steps || 6;
      const keyframes = [];

      for (let i = 0; i <= steps; i += 1) {
        const t = i / steps;
        const rest = 1 - t;
        const x = rest * rest * rest * from.x
          + 3 * rest * rest * t * c1.x
          + 3 * rest * t * t * c2.x
          + t * t * t * to.x;
        const y = rest * rest * rest * from.y
          + 3 * rest * rest * t * c1.y
          + 3 * rest * t * t * c2.y
          + t * t * t * to.y;
        const tx = 3 * rest * rest * (c1.x - from.x)
          + 6 * rest * t * (c2.x - c1.x)
          + 3 * t * t * (to.x - c2.x);
        const ty = 3 * rest * rest * (c1.y - from.y)
          + 6 * rest * t * (c2.y - c1.y)
          + 3 * t * t * (to.y - c2.y);
        const clamped = {
          x: Math.max(minX - pad, Math.min(maxX + pad, x)),
          y: Math.max(minY - pad, Math.min(maxY + pad, y)),
        };
        const slope = Math.atan2(ty, Math.max(24, Math.abs(tx))) * (180 / Math.PI);
        const rotate = i === 0 || i === steps
          ? 0
          : Math.max(-14, Math.min(14, slope * 0.5)) * options.facing;
        const scale = options.scaleFrom
          + (options.scaleTo - options.scaleFrom) * t;

        keyframes.push({
          transform: chatBirdTransform(clamped, options.facing, scale, rotate),
          offset: t,
        });
      }

      return keyframes;
    }

    async function launchTo(flight, bird, from, target, area, options = {}) {
      if (flight.cancelled) {
        throw FLIGHT_ABORT;
      }
      const dx = target.x - from.x;
      const facing = Math.abs(dx) > 10 ? (dx < 0 ? -1 : 1) : flightFacing;
      const dist = Math.hypot(dx, target.y - from.y);
      const perchScale = getChatPerchScale(bird);

      if (facing !== flightFacing) {
        await turnChatBird(flight, bird, facing, {
          pos: from,
          scale: perchScale,
          speed: options.turnSpeed || randomBetween(2.1, 2.7),
        });
      }
      if (flight.cancelled) {
        throw FLIGHT_ABORT;
      }

      placeChatBird(bird, from, flightFacing, perchScale, 0);
      bird.classList.add('is-flying', 'is-airborne');
      setChatBirdAnimation(bird, 'fly', {
        speed: options.flySpeed || randomBetween(1, 1.2),
      });

      const duration = options.duration
        || Math.max(900, Math.min(3200, (dist / randomBetween(170, 240)) * 1000));
      const keyframes = buildLegKeyframes(from, target, area, {
        facing: flightFacing,
        scaleFrom: perchScale,
        scaleTo: 1,
        bend: randomBetween(-0.25, 0.25),
        lift: -randomBetween(0.06, 0.24) * Math.min(240, dist),
        steps: options.steps || 6,
      });
      placeChatBird(bird, target, flightFacing, 1, 0);
      await animateChatBird(flight, bird, keyframes, {
        duration,
        easing: 'ease-in-out',
      });
      if (flight.cancelled) {
        throw FLIGHT_ABORT;
      }
      placeChatBird(bird, target, flightFacing, 1, 0);
    }

    async function flyTo(flight, bird, from, target, area, options = {}) {
      if (flight.cancelled) {
        throw FLIGHT_ABORT;
      }
      const dx = target.x - from.x;
      let facing = flightFacing;
      if (Math.abs(dx) > 16) {
        facing = dx < 0 ? -1 : 1;
      }
      if (facing !== flightFacing) {
        await turnChatBird(flight, bird, facing, {
          pos: from,
          scale: options.scaleFrom || 1,
          speed: options.turnSpeed || randomBetween(2.1, 2.7),
        });
      }
      if (flight.cancelled) {
        throw FLIGHT_ABORT;
      }

      bird.classList.add('is-flying', 'is-airborne');
      setChatBirdAnimation(bird, 'fly', {
        speed: options.flySpeed || randomBetween(1, 1.25),
      });
      const dist = Math.hypot(dx, target.y - from.y);
      const pace = options.pace || randomBetween(170, 260);
      const duration = options.duration
        || Math.max(750, Math.min(4600, (dist / pace) * 1000));
      const scaleFrom = options.scaleFrom || 1;
      const scaleTo = options.scaleTo || 1;
      const keyframes = buildLegKeyframes(from, target, area, {
        facing: flightFacing,
        scaleFrom,
        scaleTo,
        bend: options.bend,
        lift: options.lift,
        steps: options.steps || 6,
      });
      placeChatBird(bird, target, flightFacing, scaleTo, 0);
      await animateChatBird(flight, bird, keyframes, {
        duration,
        easing: options.easing || 'ease-in-out',
      });
      if (flight.cancelled) {
        throw FLIGHT_ABORT;
      }
      placeChatBird(bird, target, flightFacing, scaleTo, 0);
    }

    async function walkChatBird(flight, bird, from, area, options = {}) {
      if (flight.cancelled) {
        throw FLIGHT_ABORT;
      }
      bird.classList.remove('is-airborne');

      const distance = randomBetween(
        options.minDistance || 45,
        options.maxDistance || 150
      );
      const preferred = options.direction || (Math.random() < 0.5 ? -1 : 1);
      let facing = preferred;
      let targetX = from.x + distance * facing;
      if (targetX < area.minX + 4 || targetX > area.maxX - 4) {
        facing = -facing;
        targetX = from.x + distance * facing;
      }
      targetX = Math.max(area.minX, Math.min(area.maxX, targetX));

      if (Math.abs(targetX - from.x) < 18) {
        const opposite = from.x - targetX >= 0 ? area.maxX : area.minX;
        targetX = opposite;
        facing = targetX < from.x ? -1 : 1;
      }
      if (Math.abs(targetX - from.x) < 18) {
        setChatBirdAnimation(bird, 'idle', { speed: 1 });
        const ok = await sleepFlight(flight, 900);
        if (!ok) {
          throw FLIGHT_ABORT;
        }
        return from;
      }

      if (facing !== flightFacing) {
        await turnChatBird(flight, bird, facing, {
          pos: from,
          scale: 1,
          speed: randomBetween(2.1, 2.6),
        });
      }
      if (flight.cancelled) {
        throw FLIGHT_ABORT;
      }

      setChatBirdAnimation(bird, 'walk', {
        speed: randomBetween(1.05, 1.35),
      });
      const walkDistance = Math.abs(targetX - from.x);
      const duration = Math.max(700, (walkDistance / randomBetween(60, 88)) * 1000);
      const target = { x: targetX, y: from.y };
      const steps = 5;
      const keyframes = [];
      for (let i = 0; i <= steps; i += 1) {
        const t = i / steps;
        const x = from.x + (targetX - from.x) * t;
        const bob = i === 0 || i === steps
          ? 0
          : Math.abs(Math.sin((i / steps) * Math.PI * 2)) * 1.3;
        const tilt = i === 0 || i === steps
          ? 0
          : Math.sin((i / steps) * Math.PI) * 1.4 * flightFacing;
        keyframes.push({
          transform: chatBirdTransform({ x, y: from.y - bob }, flightFacing, 1, tilt),
          offset: t,
        });
      }
      placeChatBird(bird, target, flightFacing, 1, 0);
      await animateChatBird(flight, bird, keyframes, {
        duration,
        easing: 'linear',
      });
      if (flight.cancelled) {
        throw FLIGHT_ABORT;
      }
      placeChatBird(bird, target, flightFacing, 1, 0);
      return target;
    }

    function groundActionWeights(player) {
      const hunger = Math.max(0, Math.min(100, Number(player && player.hunger) || 0));
      const personality = player && player.personality;
      const weights = {
        peck: 27, walk: 25, idle: 17, coo: 19,
        happy: 6, hop: 6, read: 5, sleep: 4,
        dance: 3, eat: 3, sad: 2, skate: 1,
      };

      if (hunger >= 80) {
        weights.peck += 24;
        weights.sad += 8;
        weights.eat += 3;
        weights.idle -= 6;
      } else if (hunger >= 40) {
        weights.peck += 10;
        weights.eat += 2;
      }

      const accessories = player && player.style && Array.isArray(player.style.accessories)
        ? player.style.accessories
        : [];
      if (accessories.includes('skates')) {
        weights.skate += 18;
      }

      if (personality === 'grumpy') {
        weights.peck += 12;
        weights.coo -= 6;
        weights.happy -= 3;
        weights.sad += 3;
      } else if (personality === 'affectionate') {
        weights.coo += 14;
        weights.peck -= 4;
        weights.happy += 8;
        weights.hop += 4;
      } else if (personality === 'chaotic') {
        weights.walk += 14;
        weights.idle -= 6;
        weights.dance += 9;
        weights.hop += 5;
        weights.sleep -= 3;
      } else if (personality === 'lazy') {
        weights.idle += 16;
        weights.walk -= 6;
        weights.sleep += 10;
        weights.read += 4;
        weights.hop -= 2;
      } else if (personality === 'dramatic') {
        weights.coo += 12;
        weights.peck -= 2;
        weights.sad += 5;
        weights.happy += 4;
      }

      return weights;
    }

    function pickGroundAction(weights, previous) {
      const entries = Object.entries(weights).filter(([name, weight]) => (
        weight > 0 && name !== previous
      ));
      const pool = entries.length > 0
        ? entries
        : Object.entries(weights).filter(([, weight]) => weight > 0);
      const total = pool.reduce((sum, [, weight]) => sum + weight, 0);
      let roll = Math.random() * total;
      for (const [name, weight] of pool) {
        roll -= weight;
        if (roll <= 0) {
          return name;
        }
      }
      return pool.length > 0 ? pool[0][0] : 'idle';
    }

    async function performGroundAction(flight, bird, action, from, area, options = {}) {
      if (flight.cancelled) {
        throw FLIGHT_ABORT;
      }
      bird.classList.remove('is-airborne');

      if (action === 'walk') {
        return walkChatBird(flight, bird, from, area, options);
      }

      if (action === 'peck') {
        setChatBirdAnimation(bird, 'peck', {
          speed: options.speed || randomBetween(1.08, 1.35),
        });
        const ok = await sleepFlight(flight, randomBetween(1600, 2900));
        if (!ok) {
          throw FLIGHT_ABORT;
        }
      } else if (action === 'coo') {
        setChatBirdAnimation(bird, 'coo', { speed: 1 });
        const ok = await sleepFlight(flight, randomBetween(2300, 3200));
        if (!ok) {
          throw FLIGHT_ABORT;
        }
      } else if (['happy', 'hop', 'read', 'sleep', 'dance', 'sad', 'skate', 'eat'].includes(action)) {
        const timings = {
          happy: [2000, 3000, 1],
          hop: [1700, 2600, 1.1],
          read: [2700, 3900, 1],
          sleep: [2800, 4200, 1],
          dance: [2200, 3400, 1],
          sad: [2300, 3300, 1],
          skate: [1900, 3000, 1],
          eat: [2500, 3600, 1],
        };
        const timing = timings[action];
        setChatBirdAnimation(bird, action, { speed: timing[2] });
        const ok = await sleepFlight(flight, randomBetween(timing[0], timing[1]));
        if (!ok) {
          throw FLIGHT_ABORT;
        }
      } else {
        setChatBirdAnimation(bird, 'idle', { speed: 1 });
        const ok = await sleepFlight(flight, randomBetween(1500, 3100));
        if (!ok) {
          throw FLIGHT_ABORT;
        }
      }

      return from;
    }

    async function runGroundSequence(flight, bird, startPos, area, options = {}) {
      let pos = { ...startPos };
      let actions = Array.isArray(options.actions) ? options.actions.slice() : [];

      if (actions.length === 0) {
        const weights = groundActionWeights(lastPigeonData);
        const count = options.count
          || (Math.random() < 0.4 ? 1 : Math.random() < 0.8 ? 2 : 3);
        let previous = '';
        for (let i = 0; i < count; i += 1) {
          const action = pickGroundAction(weights, previous);
          actions.push(action);
          previous = action;
        }
      }

      for (const action of actions) {
        if (flight.cancelled) {
          throw FLIGHT_ABORT;
        }
        pos = await performGroundAction(flight, bird, action, pos, area);
      }

      return pos;
    }

    function chooseFlightPattern() {
      const options = [
        { name: 'roam', weight: 26 },
        { name: 'perch', weight: 32 },
        { name: 'stroll', weight: 24 },
        { name: 'dash', weight: 18 },
      ];
      const available = options.filter((option) => option.name !== lastFlightPattern);
      const pool = available.length > 0 ? available : options;
      const total = pool.reduce((sum, option) => sum + option.weight, 0);
      let roll = Math.random() * total;
      let chosen = pool[pool.length - 1].name;
      for (const option of pool) {
        roll -= option.weight;
        if (roll <= 0) {
          chosen = option.name;
          break;
        }
      }
      lastFlightPattern = chosen;
      return chosen;
    }

    async function runRoamPattern(flight, bird, area, home) {
      const legs = 3 + Math.floor(randomBetween(0, 3));
      let pos = { ...home };
      let target = randomPointInArea(area, { from: pos, minDist: 120 });
      await launchTo(flight, bird, pos, target, area);
      pos = target;

      for (let i = 1; i < legs; i += 1) {
        target = randomPointInArea(area, { from: pos, minDist: 105 });
        await flyTo(flight, bird, pos, target, area, {
          bend: randomBetween(-0.38, 0.38),
          lift: -randomBetween(0.05, 0.3) * Math.min(240, area.height * 0.5),
        });
        pos = target;
      }

      await flyTo(flight, bird, pos, home, area, {
        scaleTo: getChatPerchScale(bird),
        pace: randomBetween(200, 280),
      });
    }

    async function runPerchPattern(flight, bird, area, home) {
      const stops = Math.random() < 0.55 ? 1 : 2;
      let target = randomPointInArea(area, { from: home, minDist: 110, ground: true });
      await launchTo(flight, bird, home, target, area);
      let pos = target;

      for (let stop = 0; stop < stops; stop += 1) {
        if (stop > 0) {
          const next = randomPointInArea(area, {
            from: pos,
            minDist: 90,
            ground: true,
          });
          await flyTo(flight, bird, pos, next, area, {
            duration: randomBetween(1000, 2300),
          });
          pos = next;
        }
        pos = await runGroundSequence(flight, bird, pos, area, {
          count: stop < stops - 1 ? 1 : undefined,
        });
      }

      await flyTo(flight, bird, pos, home, area, {
        scaleTo: getChatPerchScale(bird),
        pace: randomBetween(200, 280),
      });
    }

    async function runStrollPattern(flight, bird, area, home) {
      const target = randomPointInArea(area, {
        from: home,
        minDist: 100,
        ground: true,
      });
      await launchTo(flight, bird, home, target, area);
      let pos = target;

      const opening = Math.random() < 0.55 ? 'peck' : pickGroundAction(
        groundActionWeights(lastPigeonData),
        'walk'
      );
      const startAction = opening === 'walk' ? 'peck' : opening;
      pos = await performGroundAction(flight, bird, startAction, pos, area);

      const firstDirection = -flightFacing;
      await turnChatBird(flight, bird, firstDirection, {
        pos,
        scale: 1,
        speed: randomBetween(2.1, 2.7),
      });
      if (flight.cancelled) {
        throw FLIGHT_ABORT;
      }
      pos = await walkChatBird(flight, bird, pos, area, {
        direction: firstDirection,
        minDistance: 55,
        maxDistance: 140,
      });

      const afterWalk = pickOne(['peck', 'coo', 'idle', 'peck']);
      pos = await performGroundAction(flight, bird, afterWalk, pos, area);

      if (Math.random() < 0.6) {
        const secondDirection = -flightFacing;
        await turnChatBird(flight, bird, secondDirection, {
          pos,
          scale: 1,
          speed: randomBetween(2.1, 2.7),
        });
        if (flight.cancelled) {
          throw FLIGHT_ABORT;
        }
        pos = await walkChatBird(flight, bird, pos, area, {
          direction: secondDirection,
          minDistance: 40,
          maxDistance: 120,
        });
        pos = await performGroundAction(flight, bird, 'peck', pos, area);
      }

      await flyTo(flight, bird, pos, home, area, {
        scaleTo: getChatPerchScale(bird),
        pace: randomBetween(200, 280),
      });
    }

    async function runDashPattern(flight, bird, area, home) {
      const target = randomPointInArea(area, {
        from: home,
        minDist: 80,
        ground: Math.random() < 0.6,
      });
      await launchTo(flight, bird, home, target, area, {
        duration: randomBetween(800, 1800),
      });
      let pos = target;

      if (Math.random() < 0.6) {
        const action = pickOne(['peck', 'peck', 'idle', 'coo']);
        pos = await performGroundAction(flight, bird, action, pos, area);
      }

      await flyTo(flight, bird, pos, home, area, {
        scaleTo: getChatPerchScale(bird),
        pace: randomBetween(220, 320),
      });
    }

    async function runFlightEpisode(flight, bird) {
      const area = getChatFlightArea(bird);
      const home = getChatHomePosition(bird);
      if (!home) {
        throw FLIGHT_ABORT;
      }

      const pattern = chooseFlightPattern();
      if (pattern === 'perch') {
        await runPerchPattern(flight, bird, area, home);
      } else if (pattern === 'stroll') {
        await runStrollPattern(flight, bird, area, home);
      } else if (pattern === 'dash') {
        await runDashPattern(flight, bird, area, home);
      } else {
        await runRoamPattern(flight, bird, area, home);
      }
    }

    function flightKey(pigeon) {
      const hunger = Math.max(0, Math.min(100, Number(pigeon.hunger) || 0));
      const style = pigeon && pigeon.style ? pigeon.style : null;
      return String(pigeon.personality || '') + ':' + pigeonHungerBand(hunger)
        + ':' + JSON.stringify(style);
    }

    function syncFlightPigeon(pigeon) {
      lastPigeonData = pigeon;

      if (!flightLayer) {
        return;
      }

      if (!pigeon || pigeon.status !== 'active') {
        if (flying) {
          return;
        }
        pendingFlightRequest = false;
        flightLayer.replaceChildren();
        flightPigeon = null;
        flightPigeonKey = '';
        return;
      }

      const key = flightKey(pigeon);
      if (flightPigeon && key === flightPigeonKey) {
        return;
      }
      if (flying) {
        // La nuova fame/personalità verrà applicata al rientro.
        return;
      }

      const hunger = Math.max(0, Math.min(100, Number(pigeon.hunger) || 0));
      const bird = buildPigeonLottie('chat-flight-bird', 'idle', {
        personality: pigeon.personality,
        hunger,
        style: pigeon.style || null,
      });
      bird.setAttribute('aria-hidden', 'true');
      flightLayer.replaceChildren(bird);
      flightPigeon = bird;
      flightPigeonKey = key;
      if (!perchChatBird(bird)) {
        placeChatBird(bird, { x: 0, y: 0 }, flightFacing, getChatPerchScale(bird), 0);
        bird.classList.remove('is-flying');
      }
      preloadPigeonLottie(bird, ['fly', 'walk', 'peck']);
      window.setTimeout(() => {
        preloadPigeonLottie(bird, ['turn', 'coo']);
      }, 1600);
      scheduleChatFlight();
    }

    function finishChatFlight() {
      flying = false;
      if (activeFlight) {
        activeFlight = null;
      }
      if (flightPigeon) {
        flightPigeon.classList.remove(
          'is-airborne',
          'is-pecking',
          'is-walking',
          'is-cooing',
          'is-idling'
        );
      }
      syncFlightPigeon(lastPigeonData);
      if (flightPigeon && !perchChatBird(flightPigeon)) {
        flightPigeon.classList.remove('is-flying');
      }
      if (pendingFlightRequest) {
        pendingFlightRequest = false;
        window.setTimeout(() => {
          if (!flying && flightPigeon) {
            flyChatPigeon();
          }
        }, 60);
        return;
      }
      scheduleChatFlight();
    }

    function requestChatFlight() {
      if (!flightPigeon || !lastPigeonData || lastPigeonData.status !== 'active') {
        return;
      }
      if (flying) {
        // Già fuori: interrompi il giro e riparti dal posatoio.
        pendingFlightRequest = true;
        if (activeFlight) {
          cancelActiveFlight();
        }
        return;
      }
      flyChatPigeon();
    }

    function flyChatPigeon() {
      if (flying || !flightPigeon || document.visibilityState === 'hidden') {
        return;
      }
      if (!lastPigeonData || lastPigeonData.status !== 'active') {
        return;
      }

      const home = panelEl.querySelector('.pigeon-strip-dovecote')
        || panelEl.querySelector('[data-pigeon-fly]');
      if (!home) {
        return;
      }

      window.clearTimeout(autoFlightTimer);
      autoFlightTimer = null;

      const bird = flightPigeon;
      const flight = {
        cancelled: false,
        animations: new Set(),
        timers: new Set(),
        wakers: new Set(),
      };
      activeFlight = flight;
      flying = true;

      let finished = false;
      const done = () => {
        if (finished) {
          return;
        }
        finished = true;
        if (activeFlight === flight) {
          activeFlight = null;
        }
        finishChatFlight();
      };

      if (reduceMotion.matches || typeof bird.animate !== 'function') {
        const homePos = getChatHomePosition(bird) || { x: 0, y: 0 };
        const perchScale = getChatPerchScale(bird);
        placeChatBird(bird, homePos, flightFacing, perchScale, 0);
        bird.classList.add('is-flying');

        if (typeof bird.animate !== 'function') {
          sleepFlight(flight, 900).then(done, done);
          return;
        }

        const hopFrames = [
          { transform: chatBirdTransform(homePos, flightFacing, perchScale, 0) },
          {
            transform: chatBirdTransform(
              { x: homePos.x, y: homePos.y - 10 },
              flightFacing,
              perchScale,
              0
            ),
            offset: 0.25,
          },
          {
            transform: chatBirdTransform(
              { x: homePos.x, y: homePos.y - 10 },
              flightFacing,
              perchScale,
              0
            ),
            offset: 0.7,
          },
          { transform: chatBirdTransform(homePos, flightFacing, perchScale, 0) },
        ];
        animateChatBird(flight, bird, hopFrames, {
          duration: 1600,
          easing: 'ease-in-out',
        }).then(done, done);
        return;
      }

      (async () => {
        try {
          await runFlightEpisode(flight, bird);
        } catch (error) {
          // Volo interrotto (scheda nascosta) o imprevisto: il piccione rientra.
        } finally {
          done();
        }
      })();
    }

    function nextFlightDelay() {
      if (autoFlights === 0) {
        return randomBetween(2800, 6000);
      }

      // Il piccione resta appollaiato fuori: le pause sono brevi, con qualche
      // sosta più lunga ogni tanto.
      const mood = Math.random();
      if (mood < 0.58) {
        return randomBetween(3500, 8500);
      }
      if (mood < 0.87) {
        return randomBetween(8500, 16000);
      }

      return randomBetween(16000, 28000);
    }

    function scheduleChatFlight() {
      window.clearTimeout(autoFlightTimer);
      autoFlightTimer = null;
      if (reduceMotion.matches || !flightPigeon) {
        return;
      }
      if (document.visibilityState === 'hidden') {
        return;
      }

      autoFlightTimer = window.setTimeout(() => {
        autoFlightTimer = null;
        autoFlights += 1;
        if (document.visibilityState === 'visible' && flightPigeon && !flying) {
          flyChatPigeon();
        }
        if (!flying) {
          scheduleChatFlight();
        }
      }, nextFlightDelay());
    }

    function refreshPigeonStickerLooks() {
      const style = currentPigeonStyle();
      const signature = JSON.stringify(style);
      if (signature === lastStickerStyleSignature) {
        return;
      }
      lastStickerStyleSignature = signature;

      messagesEl.querySelectorAll('.log-sticker-art [data-pigeon-lottie]').forEach((host) => {
        applyPigeonLookToHost(host, style);
      });

      if (stickerPicker) {
        stickerPicker.querySelectorAll('.sticker-option-art [data-pigeon-lottie]').forEach((host) => {
          applyPigeonLookToHost(host, style);
        });
      }
    }

    function renderPigeon(pigeon) {
      const signature = JSON.stringify(pigeon);
      if (signature === lastPigeonSignature) {
        return;
      }
      lastPigeonSignature = signature;
      syncFlightPigeon(pigeon);
      refreshPigeonStickerLooks();
      panelEl.replaceChildren();

      if (pigeon && pigeon.status === 'active' && pigeon.name) {
        pigeonName = pigeon.name;
        document.querySelectorAll('.log-pigeon .log-author').forEach((author) => {
          author.textContent = pigeonName;
        });
      }

      if (chatStatus !== 'accepted') {
        const strip = el('div', 'pigeon-strip pigeon-strip-pending');
        const main = el('div', 'pigeon-strip-main');
        main.appendChild(buildDovecoteBadge());
        const copy = el('div', 'pigeon-strip-copy');
        copy.appendChild(el('p', 'pigeon-strip-kicker', t('js.nest_locked_kicker')));
        copy.appendChild(el('p', 'pigeon-strip-name', t('js.nest_locked_name')));
        const lockedKey = chatStatus === 'none'
          ? 'js.nest_locked_none'
          : (chatStatus === 'pending'
              ? 'js.nest_locked_pending'
              : (chatStatus === 'declined'
                  ? 'js.nest_locked_declined'
                  : 'js.nest_locked_blocked'));
        copy.appendChild(el('p', 'pigeon-strip-sub muted', t(lockedKey)));
        main.appendChild(copy);
        strip.appendChild(main);
        panelEl.appendChild(strip);
        return;
      }

      if (!pigeon) {
        const strip = el('div', 'pigeon-strip');
        const main = el('div', 'pigeon-strip-main');
        main.appendChild(buildDovecoteBadge());
        const copy = el('div', 'pigeon-strip-copy');
        copy.appendChild(el('p', 'pigeon-strip-kicker', t('js.strip_empty_kicker')));
        copy.appendChild(el('p', 'pigeon-strip-name', t('js.strip_empty_name')));
        copy.appendChild(el('p', 'pigeon-strip-sub muted', t('js.strip_empty_sub')));
        main.appendChild(copy);
        strip.appendChild(main);
        const actions = el('div', 'pigeon-strip-actions');
        actions.appendChild(actionButton('request', t('js.adopt'), 'btn btn-primary btn-small'));
        actions.appendChild(nidoLink());
        strip.appendChild(actions);
        panelEl.appendChild(strip);
        return;
      }

      if (pigeon.status === 'pending') {
        const strip = el('div', 'pigeon-strip pigeon-strip-pending');
        const main = el('div', 'pigeon-strip-main');
        main.appendChild(buildDovecoteBadge());
        const copy = el('div', 'pigeon-strip-copy');
        copy.appendChild(el('p', 'pigeon-strip-kicker', t('js.strip_pending_kicker')));
        copy.appendChild(el('p', 'pigeon-strip-name', pigeon.requested_by_me
          ? t('js.waiting_for', { username: otherUser })
          : t('js.wants_pigeon', { username: otherUser })));
        copy.appendChild(el('p', 'pigeon-strip-sub muted', pigeon.requested_by_me
          ? t('js.pending_waiting_sub')
          : t('js.pending_wants_sub')));
        main.appendChild(copy);
        strip.appendChild(main);

        const actions = el('div', 'pigeon-strip-actions');
        if (pigeon.requested_by_me) {
          actions.appendChild(actionButton('cancel', t('js.cancel'), 'btn btn-ghost btn-small'));
        } else {
          actions.appendChild(actionButton('decline', t('js.decline'), 'btn btn-ghost btn-small'));
          actions.appendChild(actionButton('accept', t('js.accept'), 'btn btn-primary btn-small'));
        }
        actions.appendChild(nidoLink());
        strip.appendChild(actions);
        panelEl.appendChild(strip);
        return;
      }

      const hunger = Math.max(0, Math.min(100, Number(pigeon.hunger) || 0));
      const strip = el('div', 'pigeon-strip pigeon-strip-active');
      const main = el('div', 'pigeon-strip-main');

      const home = el('button', 'pigeon-strip-dovecote');
      home.type = 'button';
      home.dataset.pigeonFly = 'true';
      home.title = t('js.fly');
      home.setAttribute('aria-label', t('js.fly_aria', {
        name: pigeon.name || t('js.fly_default_name'),
      }));
      home.appendChild(buildDovecote());
      main.appendChild(home);

      const copy = el('div', 'pigeon-strip-copy');
      copy.appendChild(el('p', 'pigeon-strip-kicker', t('js.strip_active_kicker')));
      const nameLine = el('p', 'pigeon-strip-name');
      nameLine.appendChild(document.createTextNode(pigeon.name || t('js.pigeon_fallback_name')));
      nameLine.appendChild(el('span', 'pigeon-strip-personality',
        ' · ' + (PERSONALITIES[pigeon.personality] || t('js.unknown_personality'))));
      copy.appendChild(nameLine);

      const hungerRow = el('div', 'pigeon-strip-hunger');
      hungerRow.appendChild(el('span', 'pigeon-strip-hunger-label', t('js.hunger_label', { percent: hunger })));
      const hungerWrap = el('div', 'hunger hunger-compact');
      const track = el('div', 'hunger-track');
      const bar = el('progress', 'hunger-bar '
        + (hunger >= 80 ? 'hunger-high' : hunger >= 40 ? 'hunger-mid' : 'hunger-low'));
      bar.max = 100;
      bar.value = hunger;
      bar.setAttribute('aria-label', t('js.hunger_aria', { percent: hunger }));
      track.appendChild(bar);
      hungerWrap.appendChild(track);
      hungerRow.appendChild(hungerWrap);
      copy.appendChild(hungerRow);
      main.appendChild(copy);
      strip.appendChild(main);

      const actions = el('div', 'pigeon-strip-actions');
      actions.appendChild(actionButton('feed', t('js.feed'), 'btn btn-green btn-small'));
      const flyButton = el('button', 'btn btn-ghost btn-small', t('js.fly'));
      flyButton.type = 'button';
      flyButton.dataset.pigeonFly = 'true';
      actions.appendChild(flyButton);
      actions.appendChild(nidoLink());
      strip.appendChild(actions);
      panelEl.appendChild(strip);

      if (flightPigeon && !flying) {
        perchChatBird(flightPigeon);
      }
    }

    async function performPigeonAction(action, button) {
      const label = button.textContent;
      button.disabled = true;
      button.textContent = '…';

      try {
        const data = await apiRequest(pigeonUrl, {
          body: { with: otherUser, action },
          csrf,
        });
        lastPigeonSignature = '';
        renderPigeon(data.pigeon === undefined ? null : data.pigeon);
        hideNote();
        pollNow();
      } catch (error) {
        if (error.status === 401) {
          goToLogin();
          return;
        }
        showNote(error.message);
        button.disabled = false;
        button.textContent = label;
        pollNow();
      }
    }

    panelEl.addEventListener('click', (event) => {
      const flyTrigger = event.target.closest('[data-pigeon-fly]');
      if (flyTrigger) {
        event.preventDefault();
        requestChatFlight();
        return;
      }

      const button = event.target.closest('[data-action]');
      if (!button || button.disabled) {
        return;
      }
      performPigeonAction(button.dataset.action, button);
    });

    // --- Composer ---------------------------------------------------------

    input.addEventListener('input', () => {
      saveDraft();
      queueTypingFromInput();
    });

    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const content = input.value.trim();
      if (content === '' || !chatCanSend) {
        return;
      }

      const isEditing = editingMessage !== null;
      const replyId = !isEditing && replyTarget ? replyTarget.id : null;
      submitBtn.disabled = true;
      window.clearTimeout(typingStopTimer);
      sendTyping(false, true);
      try {
        if (isEditing) {
          const data = await apiRequest(messagesUrl, {
            body: {
              with: otherUser,
              action: 'edit',
              message_id: editingMessage.id,
              content,
            },
            csrf,
          });
          if (data.message) {
            updateMessage(data.message);
          }
          resetComposerContext(false);
          input.value = '';
          saveDraft();
          hideNote();
          pollNow();
        } else {
          const body = { with: otherUser, content };
          if (replyId) {
            body.reply_to_id = replyId;
          }
          const data = await apiRequest(messagesUrl, { body, csrf });
          const nextStatus = data.chat && data.chat.status
            ? String(data.chat.status)
            : chatStatus;
          if (nextStatus !== chatStatus) {
            window.location.reload();
            return;
          }
          applyChatState(data.chat);
          input.value = '';
          resetComposerContext(false);
          saveDraft();
          hideNote();
          pollNow();
        }
      } catch (error) {
        if (error.status === 401) {
          goToLogin();
          return;
        }
        showNote(error.message);
        pollNow();
      } finally {
        submitBtn.disabled = !chatCanSend;
        input.focus();
      }
    });

    // --- Tastiera mobile e viewport dinamico ------------------------------
    // Su iOS la tastiera riduce il visualViewport ma non il layout: adattiamo
    // l'altezza della chat e, alla chiusura, riallineiamo scroll e piccione.

    const viewport = window.visualViewport || null;
    let viewportHeight = 0;
    let viewportSyncFrame = 0;
    let viewportSettleTimer = 0;
    let keyboardWasOpen = false;
    let keepMessagesAtBottom = true;
    let adjustingMessagesScroll = false;

    function keyboardIsOpen() {
      return Boolean(viewport) && window.innerHeight - viewport.height > 120;
    }

    function pinMessagesToBottomNow() {
      adjustingMessagesScroll = true;
      const previousBehavior = messagesEl.style.scrollBehavior;
      messagesEl.style.scrollBehavior = 'auto';
      messagesEl.scrollTop = messagesEl.scrollHeight;
      messagesEl.style.scrollBehavior = previousBehavior;
      keepMessagesAtBottom = true;
      window.requestAnimationFrame(() => {
        adjustingMessagesScroll = false;
      });
    }

    function settleViewportLayout(wasAtBottom, keyboardClosed) {
      if (keyboardClosed) {
        window.scrollTo(0, 0);
      }
      if (wasAtBottom) {
        pinMessagesToBottomNow();
      }
      if (flightPigeon) {
        if (flying && activeFlight) {
          // Le traiettorie sono calcolate sull'area messaggi: se cambia
          // molto, il piccione rientra e riparte dalle nuove coordinate.
          cancelActiveFlight();
        } else if (!flying) {
          perchChatBird(flightPigeon);
        }
      }
    }

    function handleViewportChange() {
      if (!viewport) {
        return;
      }
      if (Math.abs((viewport.scale || 1) - 1) > 0.01) {
        return;
      }
      const height = Math.round(viewport.height);
      if (height <= 0) {
        return;
      }
      document.documentElement.style.setProperty('--app-height', height + 'px');

      const keyboardOpen = keyboardIsOpen();
      const keyboardClosed = keyboardWasOpen && !keyboardOpen;
      keyboardWasOpen = keyboardOpen;
      // Con la tastiera aperta lo spazio utile crolla: il CSS usa questa
      // classe (e un fallback su max-height) per nascondere testata e
      // pannello del piccione e lasciare leggibili i messaggi.
      document.body.classList.toggle('keyboard-open', keyboardOpen);

      const previousHeight = viewportHeight;
      viewportHeight = height;
      const heightChanged = previousHeight > 0 && Math.abs(height - previousHeight) > 24;
      if (!heightChanged && !keyboardClosed) {
        return;
      }

      if (height > previousHeight || keyboardClosed) {
        // La tastiera si sta chiudendo: annulla subito eventuali scroll
        // residui della pagina prima di ripristinare il layout.
        window.scrollTo(0, 0);
      }

      const wasAtBottom = keepMessagesAtBottom;
      window.clearTimeout(viewportSettleTimer);
      viewportSettleTimer = window.setTimeout(() => {
        viewportSettleTimer = 0;
        settleViewportLayout(wasAtBottom, keyboardClosed);
      }, 90);
    }

    function scheduleViewportChange() {
      if (viewportSyncFrame) {
        return;
      }
      viewportSyncFrame = window.requestAnimationFrame(() => {
        viewportSyncFrame = 0;
        handleViewportChange();
      });
    }

    function resetPageScrollOnKeyboardClose() {
      if (document.activeElement && /^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName)) {
        return;
      }
      window.scrollTo(0, 0);
      scheduleViewportChange();
    }

    if (viewport) {
      document.documentElement.style.setProperty('--app-height', Math.round(viewport.height) + 'px');
      viewportHeight = Math.round(viewport.height);
      keyboardWasOpen = keyboardIsOpen();
      viewport.addEventListener('resize', scheduleViewportChange);
      viewport.addEventListener('scroll', scheduleViewportChange);
    }
    window.addEventListener('resize', scheduleViewportChange);
    window.addEventListener('orientationchange', scheduleViewportChange);
    messagesEl.addEventListener('scroll', () => {
      // Durante il cambio di viewport il browser può aggiustare l'ancoraggio
      // dello scroll: non deve far perdere lo stato "in fondo alla chat".
      if (!adjustingMessagesScroll && !viewportSettleTimer) {
        keepMessagesAtBottom = isNearBottom();
      }
    }, { passive: true });

    // Sticker Lottie e font cambiano altezza dopo il primo render: se
    // l'utente è ancora in fondo, riallinea senza animazione.
    messagesEl.addEventListener('pigeon-lottie-ready', () => {
      if (keepMessagesAtBottom) {
        pinMessagesToBottomNow();
      }
    });
    if (document.fonts && document.fonts.ready) {
      document.fonts.ready.then(() => {
        if (keepMessagesAtBottom) {
          pinMessagesToBottomNow();
        }
      });
    }
    root.addEventListener('focusout', () => {
      window.setTimeout(resetPageScrollOnKeyboardClose, 80);
    });

    // --- Avvio ------------------------------------------------------------

    restoreDraft();

    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'hidden') {
        sendTyping(false, true);
        if (canPollHidden()) {
          startPolling();
        } else {
          stopPolling();
        }
      } else {
        startPolling();
      }
    });

    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'hidden') {
        window.clearTimeout(autoFlightTimer);
        autoFlightTimer = null;
        if (activeFlight) {
          cancelActiveFlight();
        }
      } else if (flightPigeon && !flying) {
        scheduleChatFlight();
      }
    });

    if (document.visibilityState === 'hidden') {
      if (canPollHidden()) {
        startPolling();
      } else {
        paused = true;
      }
    } else {
      startPolling();
    }
  }
})();
