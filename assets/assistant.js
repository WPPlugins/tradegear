(() => {
  'use strict';
  const root = document.getElementById('sd-assistant');
  if (!root) return;
  let config, page;
  try { config = JSON.parse(root.dataset.config); page = new URL(config.pageUrl); } catch (_) { return; }
  const launcher = document.getElementById('sd-assistant-launcher');
  const panel = document.getElementById('sd-assistant-panel');
  const frame = document.getElementById('sd-assistant-frame');
  if (!['http:', 'https:'].includes(page.protocol) || config.origin !== location.origin) return;
  page.search = new URLSearchParams({parent_origin:location.origin,lang:config.language}).toString();
  let channel, readyTimer;
  let available = !config.statusUrl;
  let session = null, busy = false, initializing = false, initialized = false, loading = false;
  const labels = {
    en:['Connecting to the shop…','The chat could not connect. Please try again.','Try again'],
    fr:['Connexion à la boutique…','La connexion au chat a échoué. Veuillez réessayer.','Réessayer'],
    es:['Conectando con la tienda…','No se pudo conectar el chat. Inténtalo de nuevo.','Reintentar'],
    de:['Verbindung zum Shop…','Der Chat konnte keine Verbindung herstellen. Bitte erneut versuchen.','Erneut versuchen'],
    it:['Connessione al negozio…','Impossibile connettere la chat. Riprova.','Riprova']
  };
  const copy = labels[String(config.language).split('-')[0]] || config.fallbackLabels || labels.en;
  // Shopify's theme embed and the merchant's consent are separate switches. Liquid cannot
  // read that consent: keep its launcher hidden until the signed proxy confirms it. The
  // WordPress widget has no statusUrl because PHP already checks its settings before render.
  async function availability() {
    launcher.hidden = true;
    const setup = document.getElementById('sd-assistant-setup');
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 10000);
    try {
      if (new URL(config.statusUrl).origin !== location.origin) return;
      const response = await fetch(config.statusUrl, {credentials:'same-origin',cache:'no-store',redirect:'error',signal:controller.signal});
      available = response.ok && (await response.json()).enabled === true;
      launcher.hidden = !available;
      if (setup) setup.hidden = available;
    } catch (_) { /* The editor keeps its setup instructions; visitors see no broken chat. */ }
    finally { clearTimeout(timeout); }
  }
  if (config.statusUrl) availability();
  // Owned by the parent: it still works if TLS, CSP or an origin-changing
  // redirect prevents the iframe from running any JavaScript at all.
  const connection = document.createElement('div');
  connection.id = 'sd-assistant-connection'; connection.hidden = true;
  const status = document.createElement('p'); status.setAttribute('role','status');
  const retry = document.createElement('button'); retry.type = 'button'; retry.textContent = copy[2];
  connection.append(status, retry); panel.append(connection);
  function showConnection(failed) {
    connection.hidden = false; status.textContent = copy[failed ? 1 : 0]; retry.hidden = !failed;
    if (failed) loading = false;
  }
  function loadFrame() {
    clearTimeout(readyTimer);
    channel = Array.from(crypto.getRandomValues(new Uint8Array(24)), byte => byte.toString(16).padStart(2,'0')).join('');
    page.hash = new URLSearchParams({channel}).toString();
    session = null; initializing = false; initialized = false; busy = false; loading = true;
    showConnection(false);
    readyTimer = setTimeout(() => showConnection(true), 20000);
    frame.src = page.href;
  }
  retry.addEventListener('click', loadFrame);
  const post = data => frame.contentWindow.postMessage({protocol:'sd-assistant-v1',channel,...data}, page.origin);
  function close(restoreFocus = true) { panel.hidden = true; launcher.setAttribute('aria-expanded','false'); if (restoreFocus) launcher.focus(); }
  async function api(url, payload, csrf, timeoutMs = 62000) {
    if (new URL(url).origin !== location.origin) throw new Error('Invalid bridge origin');
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), timeoutMs);
    try {
      const response = await fetch(url, {method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:controller.signal,
        headers:{'Content-Type':'application/json','X-SD-Assistant':'1',...(csrf ? {'X-SD-Assistant-CSRF':csrf} : {})},body:JSON.stringify(payload)});
      if (!response.ok) {
        const error = new Error('Assistant unavailable'); error.status = response.status;
        error.code = await response.json().then(body => body && body.code, () => undefined);
        throw error;
      }
      return await response.json();
    } finally { clearTimeout(timeout); }
  }
  launcher.addEventListener('click', () => {
    if (!available) return;
    if (!panel.hidden) { close(); return; }
    panel.hidden = false; launcher.setAttribute('aria-expanded','true');
    if (!frame.hasAttribute('src') || (!initialized && !loading)) loadFrame();
    frame.focus();
  });
  document.addEventListener('keydown', event => { if (event.key === 'Escape' && !panel.hidden) close(); });
  // Let the language menu take focus and remain visible beside the chat launcher.
  document.addEventListener('click', event => {
    if (event.target instanceof Element && event.target.closest('.sd-switch-btn') && !panel.hidden) close(false);
  });
  window.addEventListener('message', async event => {
    const data = event.data;
    if (event.origin !== page.origin || event.source !== frame.contentWindow || !data || data.protocol !== 'sd-assistant-v1' || data.channel !== channel) return;
    const activeChannel = channel;
    if (data.type === 'ready') {
      if (initializing || initialized) return;
      clearTimeout(readyTimer);
      initializing = true;
      loading = true; showConnection(false);
      try {
        const result = await api(config.sessionUrl, {}, null, 15000);
        if (channel !== activeChannel) return;
        session = result;
        post({type:'init',shopName:session.shopName,conversation:session.conversation}); initialized = true;
        connection.hidden = true;
      } catch (_) {
        if (channel === activeChannel) { showConnection(true); post({type:'error'}); }
      }
      finally { if (channel === activeChannel) { initializing = false; loading = false; } }
    } else if (data.type === 'close') close();
    else if (data.type === 'chat' && session && !busy) {
      if (typeof data.message !== 'string' || !data.message.trim() || data.message.length > 4000
          || typeof data.requestId !== 'string' || !/^[a-zA-Z0-9_-]{16,80}$/.test(data.requestId)) return;
      // A validated intent hint, not a model tool call: the order card is an ordinary form
      // the visitor chooses to use, and the model still answers the chat message normally.
      // The order panel draws its own button (order-panel.js); no button, no order help here.
      const orderButton = document.getElementById('sd-order-open');
      if (orderButton && /\b(where.*(order|parcel|delivery)|track(ing)?|shipment|dispatch)\b/i.test(data.message))
        orderButton.classList.add('sd-order-suggested');
      busy = true;
      try {
        const reply = await api(config.chatUrl, {message:data.message,requestId:data.requestId,language:config.language}, session.csrf);
        if (channel !== activeChannel) return;
        post({type:'result',requestId:data.requestId,reply:reply.reply,sources:reply.sources,supportOffer:reply.supportOffer});
      } catch (error) {
        // Two answers no retry can change, which the chat says instead of retrying: 402, the shop's
        // plan no longer covers replies; and a language the assistant does not answer in.
        const closed = !error ? {} : error.status === 402 ? {closed:true}
          : error.status === 400 && error.code === 'language' ? {closed:true,reason:'language'} : {};
        if (channel === activeChannel) post({type:'error',requestId:data.requestId,...closed});
      }
      finally { if (channel === activeChannel) busy = false; }
    } else if (data.type === 'support' && session && typeof data.operationId === 'string'
        && ['accept','status','message'].includes(data.action) && data.body && typeof data.body === 'object') {
      let status = 200, result;
      try {
        result = await api(config.supportUrl, {...data.body,action:data.action}, session.csrf, 12000);
      } catch (error) {
        status = error?.status || 503;
      }
      if (channel === activeChannel) post({type:'support-result',operationId:data.operationId,status,result});
    } else if (data.type === 'navigate' && typeof data.url === 'string') {
      try {
        const target = new URL(data.url);
        if (target.origin !== location.origin || target.username || target.password) return;
        if (/\/(wp-admin|wp-login\.php|wp-json)(\/|$)/i.test(target.pathname)) return;
        // Preserve TradeGear's actual matched prefix, not guessed language URLs.
        const parts = target.pathname.split('/');
        if (Object.values(config.prefixMap).includes(parts[1])) parts.splice(1,1);
        target.pathname = (config.prefix ? '/' + config.prefix : '') + parts.join('/');
        location.assign(target.href);
      } catch (_) {}
    }
  });
})();
