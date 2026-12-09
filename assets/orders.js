(() => {
  'use strict';
  const root = document.getElementById('sd-assistant');
  if (!root) return;
  let config;
  try { config = JSON.parse(root.dataset.config); } catch (_) { return; }
  if (!config.orders) return;
  const panel = document.getElementById('sd-order-card');
  const open = document.getElementById('sd-order-open');
  const close = document.getElementById('sd-order-close');
  const errorLine = document.getElementById('sd-order-error');
  if (!panel || !open || !close || !errorLine) return;

  const base = config.orders.base;
  const startForm = document.getElementById('sd-order-start');
  const codeForm = document.getElementById('sd-order-code');
  const amendForm = document.getElementById('sd-order-amend');
  const summary = document.getElementById('sd-order-summary');
  const preview = document.getElementById('sd-order-preview');
  const caseBox = document.getElementById('sd-order-case');
  const caseStatus = document.getElementById('sd-order-case-status');
  const caseMessageForm = document.getElementById('sd-order-case-message');
  let csrf = null, challenge = null, grant = null, orderId = null, proposal = null, caseGrant = null;
  let currentAddress = {};
  // What the grant behind the visible summary allows. Null means the answer did not say, and
  // the site setting decides, exactly as before.
  let actions = null;

  function show(node, visible) { if (node) node.hidden = !visible; }
  function say(text, failed) {
    errorLine.hidden = !text; errorLine.textContent = failed ? '' : text;
    errorLine.dataset.error = failed ? 'true' : 'false';
    if (failed) errorLine.textContent = text;
  }
  function friendly(error) {
    if (!error) return 'Order help is temporarily unavailable.';
    if (error.status === 403) return 'The code or this chat session has expired. Reopen the chat and try again.';
    if (error.status === 404) return 'Verify the order again to continue.';
    if (error.status === 409) return error.code === 'active_action'
      ? 'A change is already being checked for this order. Wait for its result before trying another.'
      : 'The order changed while you were looking. Refresh the status and review it again.';
    if (error.status === 410) return 'This step has expired. Start again.';
    if (error.status === 429) return 'Please wait a minute before trying again.';
    if (error.status === 503) return 'Order help is temporarily unavailable. Try again shortly.';
    return 'That order step could not be completed. Check the details and try again.';
  }
  async function session() {
    if (csrf) return csrf;
    const response = await fetch(config.sessionUrl, {method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: {'Content-Type': 'application/json', 'X-SD-Assistant': '1'}, body: '{}'});
    if (!response.ok) throw Object.assign(new Error('session'), {status: response.status});
    const body = await response.json();
    csrf = body.csrf;
    return csrf;
  }
  async function api(path, payload) {
    const token = await session();
    const response = await fetch(base + path, {method: 'POST', credentials: 'same-origin', cache: 'no-store',
      redirect: 'error', headers: {'Content-Type': 'application/json', 'X-SD-Assistant': '1',
        'X-SD-Assistant-CSRF': token}, body: JSON.stringify(payload)});
    const body = await response.json().catch(() => ({}));
    if (!response.ok) {
      const error = new Error('order-help');
      error.status = response.status;
      error.code = body && body.code;
      throw error;
    }
    return body;
  }
  function el(tag, props, ...children) {
    const node = document.createElement(tag);
    if (props) Object.entries(props).forEach(([key, value]) => {
      if (key === 'text') node.textContent = value;
      else if (key === 'className') node.className = value;
      else node.setAttribute(key, value);
    });
    children.filter(Boolean).forEach(child => node.append(child));
    return node;
  }
  function date(value) {
    if (!value) return '';
    const parsed = new Date(value);
    return Number.isNaN(parsed.valueOf()) ? '' : parsed.toLocaleString(config.language || 'en', {dateStyle: 'medium', timeStyle: 'short'});
  }
  function renderSummary(order) {
    summary.replaceChildren(
      el('h3', {text: 'Order ' + (order.reference || '')}),
      el('p', {className: 'sd-order-status', text: 'Status: ' + (order.status || 'unknown') + ' · ' + (order.fulfilment || 'unknown')}),
      el('p', {className: 'sd-order-note', text: 'Checked ' + date(order.checkedAt)}),
      order.tracking && order.tracking.length
        ? el('ul', {className: 'sd-order-tracking'}, ...order.tracking.map(item => el('li', {},
            el('strong', {text: item.carrier || 'Carrier'}), ' ', item.number || '',
            item.url ? el('a', {href: item.url, target: '_blank', rel: 'noopener noreferrer'}, ' Track') : null)))
        : el('p', {className: 'sd-order-note', text: 'The shop has not published a tracking number yet.'}),
      el('p', {className: 'sd-order-note', text: 'Shipping address: ' + [order.shippingAddress?.address1, order.shippingAddress?.city, order.shippingAddress?.postcode].filter(Boolean).join(', ')}));
    show(summary, true);
    const canAmend = Array.isArray(actions)
      ? actions.includes('address_correction')
      : config.orders.amendments;
    if (canAmend) {
      const address = order.shippingAddress || {};
      currentAddress = address;
      ['address1', 'address2', 'city', 'state', 'postcode'].forEach(field => {
        const input = amendForm?.elements?.namedItem(field);
        if (input && address[field] != null) input.value = address[field];
      });
      show(amendForm, true);
    }
    show(caseBox, true);
  }
  function renderPreview(value) {
    const rows = Object.keys(value.after || {}).filter(key => (value.before || {})[key] !== value.after[key]);
    preview.replaceChildren(
      el('h3', {text: 'Confirm this exact change'}),
      el('table', {className: 'sd-order-diff'},
        el('thead', {}, el('tr', {}, el('th', {text: 'Field'}), el('th', {text: 'Now'}), el('th', {text: 'After'}))),
        el('tbody', {}, ...rows.map(key => el('tr', {},
          el('td', {text: key}), el('td', {text: (value.before || {})[key] || ''}), el('td', {text: value.after[key] || ''}))))),
      el('p', {className: 'sd-order-note', text: 'This change is not made until you confirm it. The shop checks the order again before writing.'}),
      el('button', {type: 'button', className: 'sd-order-primary', id: 'sd-order-confirm'}, 'Confirm address correction'));
    show(preview, true);
    document.getElementById('sd-order-confirm')?.addEventListener('click', confirmAmendment);
  }
  function renderCase(value) {
    caseStatus.replaceChildren(
      el('h4', {text: 'Case ' + String(value.ticket?.id || '').slice(0, 8)}),
      el('p', {className: 'sd-order-status', text: 'Status: ' + (value.ticket?.status || 'open') + ' · ' + (value.ticket?.handling === 'team' ? 'with the shop team' : 'with the assistant')}),
      el('p', {className: 'sd-order-note', text: value.ticket?.nextStep || ''}),
      el('ol', {className: 'sd-order-messages'}, ...(value.messages || []).map(message =>
        el('li', {}, el('strong', {text: message.fromCustomer ? 'You' : 'Shop'}), ' ', message.body))));
    show(caseStatus, true);
    show(caseMessageForm, true);
  }

  function openPanel() {
    panel.hidden = false; show(startForm, true); show(codeForm, false); show(summary, false);
    show(amendForm, false); show(preview, false); show(caseBox, false); say('', false);
  }
  open.addEventListener('click', () => {
    openPanel();
    startForm.elements.namedItem('locator')?.focus();
  });
  close.addEventListener('click', () => { panel.hidden = true; open.focus(); });
  startForm.addEventListener('submit', async event => {
    event.preventDefault(); say('', false);
    const button = startForm.querySelector('button'); button.disabled = true;
    try {
      const answer = await api('start', {
        locator: startForm.elements.namedItem('locator').value.trim(),
        email: startForm.elements.namedItem('email').value.trim(),
        language: config.language || 'en',
      });
      challenge = answer.challenge;
      show(codeForm, true); show(startForm, false);
      say(answer.notice || 'If those details match an order, we sent a code to the email on it.', false);
      codeForm.elements.namedItem('code')?.focus();
    } catch (error) { say(friendly(error), true); }
    finally { button.disabled = false; }
  });
  codeForm.addEventListener('submit', async event => {
    event.preventDefault(); say('', false);
    const button = codeForm.querySelector('button'); button.disabled = true;
    try {
      const answer = await api('verify', {challenge, code: codeForm.elements.namedItem('code').value.trim()});
      grant = answer.id; orderId = answer.orderId;
      actions = Array.isArray(answer.actions) ? answer.actions : null;
      show(codeForm, false);
      const order = await api('summary', {grant, orderId});
      renderSummary(order);
    } catch (error) { say(friendly(error), true); }
    finally { button.disabled = false; }
  });
  amendForm.addEventListener('submit', async event => {
    event.preventDefault(); say('', false);
    const values = {};
    ['address1', 'address2', 'city', 'state', 'postcode'].forEach(field => {
      values[field] = amendForm.elements.namedItem(field)?.value ?? '';
    });
    // Send only fields the customer actually changed. A populated but unchanged optional
    // field (an apartment or state the merchant did not allow) must not make the proposal
    // fail. An emptied optional field is a change and is sent so it can be cleared.
    const fields = globalThis.sdOrderChangedFields
      ? globalThis.sdOrderChangedFields(currentAddress, values)
      : Object.fromEntries(Object.entries(values).filter(([field, value]) =>
          String(value).trim() !== String(currentAddress[field] ?? '').trim())
        .map(([field, value]) => [field, String(value).trim()]));
    if (!Object.keys(fields).length) { say('Change at least one address field first.', true); return; }
    const button = amendForm.querySelector('button'); button.disabled = true;
    try {
      proposal = await api('amend', {grant, orderId, fields});
      renderPreview(proposal);
    } catch (error) { say(friendly(error), true); }
    finally { button.disabled = false; }
  });
  async function confirmAmendment() {
    say('', false);
    const button = document.getElementById('sd-order-confirm');
    if (button) button.disabled = true;
    try {
      const answer = await api('confirm', {proposal: proposal.id, confirmation: proposal.confirmationToken,
        idempotencyKey: (globalThis.crypto?.randomUUID?.() || String(Date.now()))});
      show(preview, false);
      const status = answer.status || 'outcome_unknown';
      if (status === 'succeeded') say('The address correction was saved by the shop.', false);
      else if (status === 'failed' || status === 'rejected') say('The shop did not make the change. Nothing was altered.', true);
      else say('The shop is checking whether the change was saved. Do not repeat the edit; reopen this panel for the result.', false);
      if (orderId) api('summary', {grant, orderId}).then(renderSummary).catch(() => {});
    } catch (error) { say(friendly(error), true); }
    finally { if (button) button.disabled = false; }
  }
  document.getElementById('sd-order-case-open')?.addEventListener('click', async () => {
    say('', false);
    const contact = document.getElementById('sd-order-contact')?.value.trim();
    const consent = document.getElementById('sd-order-consent')?.checked === true;
    if (!contact || !consent) { say('Enter a contact email and agree to open a case.', true); return; }
    try {
      if (!caseGrant) {
        const reference = summary.querySelector('h3')?.textContent || 'the order';
        const offer = await api('case-offer', {
          subject: 'Order help: ' + reference,
          issue: 'The customer needs help with ' + reference + '.',
          language: config.language || 'en',
          transcript: [],
          grant: grant || undefined,
          orderReference: reference,
        });
        const accepted = await api('case-accept', {offer: offer.id, contact, consent: true,
          idempotencyKey: (globalThis.crypto?.randomUUID?.() || String(Date.now()))});
        caseGrant = accepted.caseGrant;
        renderCase({ticket: {id: accepted.ticket?.id, status: accepted.ticket?.status, handling: 'assistant',
          nextStep: 'The shop assistant is reviewing the case and will post the next step here.'}, messages: []});
      }
      const status = await api('case-status', {grant: caseGrant});
      renderCase(status);
    } catch (error) { say(friendly(error), true); }
  });
  caseMessageForm.addEventListener('submit', async event => {
    event.preventDefault(); say('', false);
    const message = caseMessageForm.elements.namedItem('message')?.value.trim();
    if (!message) return;
    try {
      const value = await api('case-message', {grant: caseGrant, message,
        idempotencyKey: (globalThis.crypto?.randomUUID?.() || String(Date.now()))});
      caseMessageForm.reset();
      renderCase(value);
    } catch (error) { say(friendly(error), true); }
  });

  // An emailed "ask about this order" link carries its token in the fragment: this page, not
  // the web server or a link scanner, is the first to see it. The token is removed from the
  // address bar before it is used.
  async function openLinked(token) {
    openPanel();
    show(startForm, false);
    say('Opening your order…', false);
    try {
      const answer = await api('link', {token, language: config.language || 'en'});
      grant = answer.id;
      orderId = answer.orderId == null ? '' : String(answer.orderId);
      actions = Array.isArray(answer.actions) ? answer.actions : null;
      const order = await api('summary', {grant, orderId});
      renderSummary(order);
      say('', false);
    } catch (error) {
      show(startForm, true);
      say(error.status === 410
        ? 'This link has expired. Enter your order details to get a code.'
        : 'This link could not be used. Enter your order details to get a code.', true);
    }
  }
  const linkedToken = globalThis.sdOrderLinkToken?.(location.hash);
  if (linkedToken) {
    history.replaceState(null, '', location.pathname + location.search);
    openLinked(linkedToken);
  }
})();
