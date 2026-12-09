(() => {
  'use strict';
  const root = document.getElementById('sd-assistant');
  if (!root) return;
  let config;
  try { config = JSON.parse(root.dataset.config); } catch (_) { return; }
  if (!config.orders) return;
  // The panel's words, in the language the page is in. Server-side they come from
  // TradeGear_Orders::strings(); this object is the English fallback for the same keys, kept
  // word for word and key for key with that table (tests/wordpress/orders_integration.php
  // compares the two). Written as JSON so that comparison can read it directly.
  const DEFAULTS = {
    "open_button": "Track an order",
    "title": "Order help",
    "order_reference": "Order reference",
    "email": "Email used for the order",
    "send_code": "Send verification code",
    "code": "Verification code",
    "verify": "Verify order",
    "amend_title": "Correct the shipping address",
    "amend_note": "Only the address you confirm is changed. The order must not have been handed to fulfilment.",
    "address1": "Address line 1",
    "address2": "Address line 2",
    "city": "City",
    "state": "State / region",
    "postcode": "Postcode",
    "show_change": "Show exact change",
    "case_title": "Ask the shop for help",
    "case_note": "A person can review this case. Your order will be linked only after you agree.",
    "contact": "Contact email",
    "consent": "I agree to open a support case for this order",
    "open_case": "Open a case",
    "message": "Add a message",
    "send_message": "Send message",
    "close": "Close order help",
    "unavailable": "Order help is temporarily unavailable.",
    "expired_session": "The code or this chat session has expired. Reopen the chat and try again.",
    "verify_again": "Verify the order again to continue.",
    "active_action": "A change is already being checked for this order. Wait for its result before trying another.",
    "order_changed": "The order changed while you were looking. Refresh the status and review it again.",
    "step_expired": "This step has expired. Start again.",
    "too_many": "Please wait a minute before trying again.",
    "unavailable_shortly": "Order help is temporarily unavailable. Try again shortly.",
    "step_failed": "That order step could not be completed. Check the details and try again.",
    "order_heading": "Order %s",
    "status_line": "Status: %s · %s",
    "checked": "Checked %s",
    "carrier": "Carrier",
    "track": "Track",
    "no_tracking": "The shop has not published a tracking number yet.",
    "shipping_address": "Shipping address: %s",
    "unknown": "unknown",
    "confirm_title": "Confirm this exact change",
    "field": "Field",
    "now": "Now",
    "after": "After",
    "confirm_note": "This change is not made until you confirm it. The shop checks the order again before writing.",
    "confirm_button": "Confirm address correction",
    "case_heading": "Case %s",
    "handling_team": "with the shop team",
    "handling_assistant": "with the assistant",
    "from_you": "You",
    "from_shop": "Shop",
    "case_reviewing": "The shop assistant is reviewing the case and will post the next step here.",
    "sent_notice": "If those details match an order, we sent a code to the email on it.",
    "change_required": "Change at least one address field first.",
    "saved_ok": "The address correction was saved by the shop.",
    "not_made": "The shop did not make the change. Nothing was altered.",
    "checking": "The shop is checking whether the change was saved. Do not repeat the edit; reopen this panel for the result.",
    "case_contact_required": "Enter a contact email and agree to open a case.",
    "the_order": "the order",
    "opening": "Opening your order…",
    "link_expired": "This link has expired. Enter your order details to get a code.",
    "link_failed": "This link could not be used. Enter your order details to get a code.",
    "status_pending": "Payment pending",
    "status_on_hold": "On hold",
    "status_processing": "Paid",
    "status_completed": "Completed",
    "status_cancelled": "Order cancelled",
    "status_refunded": "Refunded",
    "status_failed": "Payment failed",
    "fulfilment_unfulfilled": "Not shipped yet",
    "fulfilment_processing": "Being prepared",
    "fulfilment_fulfilled": "Shipped",
    "fulfilment_dispatched": "On its way",
    "fulfilment_closed": "Closed",
    "fulfilment_unknown": "Not known yet",
    "case_status_open": "Open",
    "case_status_closed": "Closed",
    "case_status_resolved": "Resolved"
  };
  // public_config() is the "orders" part of the chat's data-config, so the panel's words are
  // nested there; a top-level copy is accepted too, for a page that builds its own config.
  const S = Object.assign({}, DEFAULTS, config.orders.strings || config.strings || {});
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
  // Fills the %s placeholders of a translated string left to right; a missing value is empty
  // rather than the word "undefined".
  function format(text, ...values) {
    let index = 0;
    return String(text ?? '').replace(/%s/g, () => index < values.length ? String(values[index++] ?? '') : '');
  }
  // A status or handling code in words: "on-hold" reads S.status_on_hold. A code the panel
  // has no phrase for is shown as it came; an empty one is the panel's "unknown".
  function label(prefix, code) {
    const value = code == null ? '' : String(code);
    if (!value) return S.unknown;
    return S[prefix + value.replace(/-/g, '_')] || value;
  }
  function say(text, failed) {
    errorLine.hidden = !text; errorLine.textContent = failed ? '' : text;
    errorLine.dataset.error = failed ? 'true' : 'false';
    if (failed) errorLine.textContent = text;
  }
  function friendly(error) {
    if (!error) return S.unavailable;
    if (error.status === 403) return S.expired_session;
    if (error.status === 404) return S.verify_again;
    if (error.status === 409) return error.code === 'active_action'
      ? S.active_action
      : S.order_changed;
    if (error.status === 410) return S.step_expired;
    if (error.status === 429) return S.too_many;
    if (error.status === 503) return S.unavailable_shortly;
    return S.step_failed;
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
    // The raw reference, for the case the panel opens: that subject is English on purpose.
    summary.dataset.reference = order.reference || '';
    summary.replaceChildren(
      el('h3', {text: format(S.order_heading, order.reference || '')}),
      el('p', {className: 'sd-order-status', text: format(S.status_line, label('status_', order.status), label('fulfilment_', order.fulfilment))}),
      el('p', {className: 'sd-order-note', text: format(S.checked, date(order.checkedAt))}),
      order.tracking && order.tracking.length
        ? el('ul', {className: 'sd-order-tracking'}, ...order.tracking.map(item => el('li', {},
            el('strong', {text: item.carrier || S.carrier}), ' ', item.number || '',
            item.url ? el('a', {href: item.url, target: '_blank', rel: 'noopener noreferrer'}, ' ' + S.track) : null)))
        : el('p', {className: 'sd-order-note', text: S.no_tracking}),
      el('p', {className: 'sd-order-note', text: format(S.shipping_address, [order.shippingAddress?.address1, order.shippingAddress?.city, order.shippingAddress?.postcode].filter(Boolean).join(', '))}));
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
      el('h3', {text: S.confirm_title}),
      el('table', {className: 'sd-order-diff'},
        el('thead', {}, el('tr', {}, el('th', {text: S.field}), el('th', {text: S.now}), el('th', {text: S.after}))),
        el('tbody', {}, ...rows.map(key => el('tr', {},
          el('td', {text: key}), el('td', {text: (value.before || {})[key] || ''}), el('td', {text: value.after[key] || ''}))))),
      el('p', {className: 'sd-order-note', text: S.confirm_note}),
      el('button', {type: 'button', className: 'sd-order-primary', id: 'sd-order-confirm'}, S.confirm_button));
    show(preview, true);
    document.getElementById('sd-order-confirm')?.addEventListener('click', confirmAmendment);
  }
  function renderCase(value) {
    caseStatus.replaceChildren(
      el('h4', {text: format(S.case_heading, String(value.ticket?.id || '').slice(0, 8))}),
      el('p', {className: 'sd-order-status', text: format(S.status_line, label('case_status_', value.ticket?.status || 'open'), value.ticket?.handling === 'team' ? S.handling_team : S.handling_assistant)}),
      el('p', {className: 'sd-order-note', text: value.ticket?.nextStep || ''}),
      el('ol', {className: 'sd-order-messages'}, ...(value.messages || []).map(message =>
        el('li', {}, el('strong', {text: message.fromCustomer ? S.from_you : S.from_shop}), ' ', message.body))));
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
      say(answer.notice || S.sent_notice, false);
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
    if (!Object.keys(fields).length) { say(S.change_required, true); return; }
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
      if (status === 'succeeded') say(S.saved_ok, false);
      else if (status === 'failed' || status === 'rejected') say(S.not_made, true);
      else say(S.checking, false);
      if (orderId) api('summary', {grant, orderId}).then(renderSummary).catch(() => {});
    } catch (error) { say(friendly(error), true); }
    finally { if (button) button.disabled = false; }
  }
  document.getElementById('sd-order-case-open')?.addEventListener('click', async () => {
    say('', false);
    const contact = document.getElementById('sd-order-contact')?.value.trim();
    const consent = document.getElementById('sd-order-consent')?.checked === true;
    if (!contact || !consent) { say(S.case_contact_required, true); return; }
    try {
      if (!caseGrant) {
        // The case is read by the shop's team, so its subject and issue stay in English: the
        // reference is the raw one renderSummary kept, not the translated heading.
        const ref = summary.dataset.reference;
        const reference = ref ? format(DEFAULTS.order_heading, ref) : DEFAULTS.the_order;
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
          nextStep: S.case_reviewing}, messages: []});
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
    say(S.opening, false);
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
        ? S.link_expired
        : S.link_failed, true);
    }
  }
  const linkedToken = globalThis.sdOrderLinkToken?.(location.hash);
  if (linkedToken) {
    history.replaceState(null, '', location.pathname + location.search);
    openLinked(linkedToken);
  }
})();
