/* One order panel for WooCommerce and Shopify. No dependencies, no markup from the server:
   the container's data-config says which flow to run, and every word is a locale string. */
(() => {
  'use strict';

  // The English fallback, key for key with TradeGear_Orders::strings('en') and with the
  // Shopify locale files. Written as JSON so a test can compare key sets directly. Each
  // platform's config carries its own words and overrides these.
  const DEFAULTS = {
    "open_button": "Your orders",
    "sign_in_prompt": "Sign in to your account to see your orders.",
    "sign_in": "Sign in",
    "no_orders": "No orders in the last 60 days.",
    "order_heading": "Order %s",
    "placed": "Placed",
    "placed_lower": "placed",
    "payment": "Payment",
    "delivery": "Delivery",
    "expected": "Expected",
    "checked": "Checked %s",
    "refresh": "Refresh",
    "back": "Back to your orders",
    "track": "Track",
    "no_tracking": "No tracking number yet.",
    "label_separator": ": ",
    "separator": " · ",
    "not_available": "That order is not available.",
    "too_many": "Too many tries. Please wait a few minutes and try again.",
    "trouble": "Order help is having trouble just now. Try again.",
    "payment_paid": "Paid",
    "payment_pending": "Payment pending",
    "payment_authorized": "Payment authorised",
    "payment_partially_paid": "Partly paid",
    "payment_partially_refunded": "Partly refunded",
    "payment_refunded": "Refunded",
    "payment_voided": "Payment cancelled",
    "payment_expired": "Payment expired",
    "payment_cancelled": "Order cancelled",
    "delivery_unfulfilled": "Not shipped yet",
    "delivery_processing": "Being prepared",
    "delivery_partly_dispatched": "Partly shipped",
    "delivery_dispatched": "On its way",
    "delivery_delivered": "Delivered",
    "delivery_closed": "Closed",
    "delivery_unknown": "Not known yet",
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
    "case_title": "Talk to a person about this order",
    "case_note": "The shop's team will read your message in their language and reply here in yours. Your order is shared only if you agree.",
    "contact": "Contact email",
    "consent": "I agree to share this order with the shop's team",
    "open_case": "Send to the team",
    "message": "Add a message",
    "send_message": "Send message",
    "close": "Close order help",
    "unavailable": "Order help is temporarily unavailable.",
    "expired_session": "The code or this chat session has expired. Reopen the chat and try again.",
    "verify_again": "Verify the order again to continue.",
    "active_action": "A change is already being checked for this order. Wait for its result before trying another.",
    "order_changed": "The order changed while you were looking. Refresh the status and review it again.",
    "step_expired": "This step has expired. Start again.",
    "unavailable_shortly": "Order help is temporarily unavailable. Try again shortly.",
    "step_failed": "That order step could not be completed. Check the details and try again.",
    "carrier": "Carrier",
    "shipping_address": "Shipping address: %s",
    "unknown": "unknown",
    "confirm_title": "Confirm this exact change",
    "field": "Field",
    "now": "Now",
    "after": "After",
    "confirm_note": "This change is not made until you confirm it. The shop checks the order again before writing.",
    "confirm_button": "Confirm address correction",
    "case_heading": "Sent to the team",
    "handling_team": "with the shop team",
    "handling_assistant": "with the assistant",
    "from_you": "You",
    "from_shop": "Shop",
    "case_reviewing": "Waiting for the team. They'll reply here.",
    "sent_notice": "If those details match an order, we sent a code to the email on it.",
    "change_required": "Change at least one address field first.",
    "saved_ok": "The address correction was saved by the shop.",
    "not_made": "The shop did not make the change. Nothing was altered.",
    "checking": "The shop is checking whether the change was saved. Do not repeat the edit; reopen this panel for the result.",
    "case_contact_required": "Enter your email and agree to share this order.",
    "the_order": "the order",
    "opening": "Opening your order…",
    "link_expired": "This link has expired. Enter your order details to get a code.",
    "link_failed": "This link could not be used. Enter your order details to get a code.",
    "case_status_open": "Waiting for the team",
    "case_status_closed": "The team replied",
    "case_status_resolved": "The team replied",
    "payment_on_hold": "On hold",
    "payment_failed": "Payment failed"
  };

  const text = value => (value == null ? '' : String(value));
  const PAYMENT_FROM = {
    'pending': 'pending', 'on-hold': 'on_hold', 'processing': 'paid', 'completed': 'paid',
    'cancelled': 'cancelled', 'refunded': 'refunded', 'failed': 'failed',
  };

  // Fills the %s placeholders of a translated string left to right.
  function format(value, ...values) {
    let index = 0;
    return text(value).replace(/%s/g, () => (index < values.length ? text(values[index++]) : ''));
  }

  /** The payment vocabulary both platforms share; Woo's store statuses fold into it. */
  function paymentCode(order) {
    const value = text(order && order.status).toLowerCase();
    return Object.prototype.hasOwnProperty.call(PAYMENT_FROM, value) ? PAYMENT_FROM[value] : value;
  }

  /** The delivery vocabulary both platforms share; Woo's `fulfilled` is `dispatched`. */
  function deliveryCode(order) {
    const value = text(order && order.fulfilment).toLowerCase();
    return value === 'fulfilled' ? 'dispatched' : value;
  }

  /** A date (or date and time) in the visitor's language, or '' when there is nothing to show. */
  function formatDate(value, language, withTime) {
    if (!value) return '';
    const when = new Date(value);
    if (!Number.isFinite(when.valueOf())) return '';
    const options = withTime ? { dateStyle: 'medium', timeStyle: 'short' } : { dateStyle: 'medium' };
    try {
      return new Intl.DateTimeFormat(text(language) || 'en', options).format(when);
    } catch (_) {
      return '';
    }
  }

  /** Only an http(s) address is a tracking link; anything else is never made clickable. */
  function trackingUrl(value) {
    const candidate = text(value).trim();
    if (!/^https?:\/\//i.test(candidate)) return '';
    try {
      const url = new URL(candidate);
      return url.protocol === 'http:' || url.protocol === 'https:' ? url.href : '';
    } catch (_) {
      return '';
    }
  }

  /* The emailed "ask about this order" link carries its token in the fragment:
     #tradegear-order=v1.<id>.<expires>.<mac>. */
  function linkTokenFromHash(hash) {
    const prefix = '#tradegear-order=';
    const pattern = /^v1\.[A-Za-z0-9_-]{1,270}\.[0-9]{1,12}\.[0-9a-f]{64}$/;
    if (typeof hash !== 'string' || hash.slice(0, prefix.length) !== prefix) return null;
    let value;
    try { value = decodeURIComponent(hash.slice(prefix.length)); } catch (_) { return null; }
    const match = pattern.exec(value);
    return match && match[0] === value ? value : null;
  }

  /* Only fields the customer actually changed are sent. A populated but unchanged optional
     field must not make the proposal fail; an emptied optional field is a change. */
  function changedFields(current, values) {
    const fields = {};
    ['address1', 'address2', 'city', 'state', 'postcode'].forEach(name => {
      const value = text(values && values[name]).trim();
      const before = text(current && current[name]).trim();
      if (value !== before) fields[name] = value;
    });
    return fields;
  }

  function element(tag, props, ...children) {
    const node = document.createElement(tag);
    if (props) Object.entries(props).forEach(([key, value]) => {
      if (value == null) return;
      if (key === 'text') node.textContent = text(value);
      else if (key === 'className') node.className = text(value);
      else node.setAttribute(key, text(value));
    });
    children.forEach(child => { if (child != null) node.append(child); });
    return node;
  }

  function sameOrigin(value) {
    const raw = text(value).trim();
    if (!raw) return null;
    let url;
    try { url = new URL(raw, location.origin); } catch (_) { return null; }
    if (url.origin !== location.origin) return null;
    if (url.protocol !== 'http:' && url.protocol !== 'https:') return null;
    return url;
  }

  function failure(status, body) {
    const error = new Error('order-help');
    error.status = status || 0;
    error.code = body && body.code;
    return error;
  }

  function start() {
    const container = document.getElementById('sd-order-help');
    if (!container) return;
    let config;
    try { config = JSON.parse(container.dataset.config || '{}'); } catch (_) { return; }
    if (!config || typeof config !== 'object') return;
    const mode = config.mode;
    if (mode !== 'guest' && mode !== 'account') return;
    const sessionUrl = sameOrigin(config.sessionUrl);
    const baseUrl = sameOrigin(config.base);
    if (!sessionUrl || !baseUrl) return;
    if (baseUrl.pathname.slice(-1) !== '/') baseUrl.pathname += '/';
    const account = sameOrigin(config.loginUrl);
    const loginUrl = account ? account.href : '';

    const S = Object.assign({}, DEFAULTS,
      config.strings && typeof config.strings === 'object' ? config.strings : {});
    const language = text(config.language) || 'en';
    // Plain-permalink WordPress REST URLs carry the route in ?rest_route=, so the endpoint is
    // the base with the name appended, never a URL resolution that would replace the path.
    const endpoint = name => baseUrl.href + name;

    let csrf = '';
    async function session() {
      if (csrf) return csrf;
      const response = await fetch(sessionUrl.href, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
        headers: { 'Content-Type': 'application/json', 'X-SD-Assistant': '1' }, body: '{}',
      });
      const body = await response.json().catch(() => null);
      if (!response.ok) throw failure(response.status, body);
      if (!body || typeof body.csrf !== 'string' || !body.csrf) throw failure(0, body);
      csrf = body.csrf;
      return csrf;
    }

    async function post(name, payload) {
      const token = await session();
      const response = await fetch(endpoint(name), {
        method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
        headers: {
          'Content-Type': 'application/json', 'X-SD-Assistant': '1',
          'X-SD-Assistant-CSRF': token,
        },
        body: JSON.stringify(payload),
      });
      const body = await response.json().catch(() => null);
      if (!response.ok) throw failure(response.status, body);
      if (!body || typeof body !== 'object') throw failure(0, body);
      return body;
    }

    function paymentPhrase(code) {
      return S['payment_' + code] || code.replace(/[_-]/g, ' ');
    }

    function deliveryPhrase(code) {
      return S['delivery_' + code] || S.delivery_unknown;
    }

    /** The one order card both modes draw; a line appears only when its data is there. */
    function card(order) {
      order = order && typeof order === 'object' ? order : {};
      const nodes = [
        element('h3', { className: 'sd-order-help-heading', text: format(S.order_heading, order.reference) }),
      ];
      const placed = formatDate(order.createdAt, language, false);
      if (placed) nodes.push(element('p', { className: 'sd-order-help-placed', text: S.placed + ' ' + placed }));

      const payment = paymentCode(order);
      if (payment) {
        nodes.push(element('p', {
          className: 'sd-order-help-payment',
          text: S.payment + S.label_separator + paymentPhrase(payment),
        }));
      }
      nodes.push(element('p', {
        className: 'sd-order-help-delivery',
        text: S.delivery + S.label_separator + deliveryPhrase(deliveryCode(order)),
      }));

      const expected = formatDate(order.estimatedDelivery, language, false);
      if (expected) nodes.push(element('p', { className: 'sd-order-help-expected', text: S.expected + ' ' + expected }));

      const items = (Array.isArray(order.items) ? order.items : []).filter(item => item && typeof item === 'object');
      if (items.length) {
        nodes.push(element('ul', { className: 'sd-order-help-items' }, ...items.map(item => {
          const quantity = Number(item.quantity);
          const amount = Number.isFinite(quantity) ? quantity : text(item.quantity);
          return element('li', { text: amount + ' × ' + text(item.name) });
        })));
      }

      const address = order.shippingAddress && typeof order.shippingAddress === 'object'
        ? order.shippingAddress : {};
      const place = [address.address1, address.city, address.postcode].filter(Boolean).join(', ');
      if (place) nodes.push(element('p', { className: 'sd-order-help-note', text: format(S.shipping_address, place) }));

      const tracking = (Array.isArray(order.tracking) ? order.tracking : []).filter(entry => entry && typeof entry === 'object');
      const lines = [];
      tracking.forEach(entry => {
        const carrier = text(entry.carrier);
        const number = text(entry.number);
        const href = trackingUrl(entry.url);
        if (!carrier && !number && !href) return;
        const line = element('li', {});
        if (carrier) line.append(element('strong', { text: carrier }));
        if (carrier && number) line.append(document.createTextNode(' '));
        if (number) line.append(element('span', { text: number }));
        if (href) {
          if (carrier || number) line.append(document.createTextNode(' '));
          line.append(element('a', {
            className: 'sd-order-help-track', href, target: '_blank', rel: 'noopener noreferrer',
            text: S.track,
          }));
        }
        lines.push(line);
      });
      if (lines.length) nodes.push(element('ul', { className: 'sd-order-help-tracking' }, ...lines));
      else nodes.push(element('p', { className: 'sd-order-help-note', text: S.no_tracking }));

      const checked = formatDate(order.checkedAt, language, true);
      if (checked) nodes.push(element('p', { className: 'sd-order-help-note', text: format(S.checked, checked) }));
      return nodes;
    }

    if (mode === 'guest') guestMode(); else accountMode();

    // ---- guest flow: reference + email, emailed code or emailed link, summary, cases ------
    function guestMode() {
      container.classList.add('sd-order-guest');
      const toggle = element('button', {
        id: 'sd-order-open', type: 'button', className: 'sd-order-open', 'aria-expanded': 'false',
      }, S.open_button);
      const cardNode = element('section', { id: 'sd-order-card', className: 'sd-order-card', 'aria-live': 'polite' });
      cardNode.hidden = true;

      const field = (label, props) => element('label', {}, label, element('input', props));
      const startForm = element('form', { id: 'sd-order-start', className: 'sd-order-form' },
        field(S.order_reference, { type: 'text', name: 'locator', autocomplete: 'off', maxlength: '120', required: '' }),
        field(S.email, { type: 'email', name: 'email', autocomplete: 'email', maxlength: '254', required: '' }),
        element('button', { type: 'submit', className: 'sd-order-primary' }, S.send_code));
      const codeForm = element('form', { id: 'sd-order-code', className: 'sd-order-form' },
        field(S.code, { type: 'text', name: 'code', inputmode: 'numeric', autocomplete: 'one-time-code', maxlength: '10', required: '' }),
        element('button', { type: 'submit', className: 'sd-order-primary' }, S.verify));
      codeForm.hidden = true;
      const summary = element('div', { id: 'sd-order-summary', className: 'sd-order-summary' });
      summary.hidden = true;
      const amendForm = element('form', { id: 'sd-order-amend', className: 'sd-order-form' },
        element('h3', {}, S.amend_title),
        element('p', { className: 'sd-order-note' }, S.amend_note),
        field(S.address1, { type: 'text', name: 'address1', maxlength: '240' }),
        field(S.address2, { type: 'text', name: 'address2', maxlength: '240' }),
        field(S.city, { type: 'text', name: 'city', maxlength: '240' }),
        field(S.state, { type: 'text', name: 'state', maxlength: '240' }),
        field(S.postcode, { type: 'text', name: 'postcode', maxlength: '240' }),
        element('button', { type: 'submit', className: 'sd-order-primary' }, S.show_change));
      amendForm.hidden = true;
      const preview = element('div', { id: 'sd-order-preview', className: 'sd-order-preview' });
      preview.hidden = true;
      const caseStatus = element('div', { id: 'sd-order-case-status', className: 'sd-order-case-status' });
      caseStatus.hidden = true;
      const caseMessageForm = element('form', { id: 'sd-order-case-message', className: 'sd-order-form' },
        element('label', {}, S.message, element('textarea', { name: 'message', maxlength: '8000', rows: '3' })),
        element('button', { type: 'submit', className: 'sd-order-primary' }, S.send_message));
      caseMessageForm.hidden = true;
      const caseBox = element('div', { id: 'sd-order-case', className: 'sd-order-case' },
        element('h3', {}, S.case_title),
        element('p', { className: 'sd-order-note' }, S.case_note),
        element('label', {}, S.contact, element('input', { id: 'sd-order-contact', type: 'email', maxlength: '254', autocomplete: 'email' })),
        element('label', { className: 'sd-order-check' },
          element('input', { id: 'sd-order-consent', type: 'checkbox' }), ' ', S.consent),
        element('button', { id: 'sd-order-case-open', type: 'button', className: 'sd-order-primary' }, S.open_case),
        caseStatus, caseMessageForm);
      caseBox.hidden = true;
      const errorLine = element('p', { id: 'sd-order-error', className: 'sd-order-error', role: 'status' });
      errorLine.hidden = true;
      const close = element('button', { id: 'sd-order-close', type: 'button', className: 'sd-order-link' }, S.close);

      cardNode.append(element('h2', { className: 'sd-order-title' }, S.title), startForm, codeForm, summary,
        amendForm, preview, caseBox, errorLine, close);
      container.replaceChildren(toggle, cardNode);

      let challenge = null, grant = null, orderId = null, proposal = null, caseGrant = null;
      let currentAddress = {};
      let actions = null;

      const show = (node, visible) => { if (node) node.hidden = !visible; };
      function say(value, failed) {
        errorLine.hidden = !value;
        errorLine.textContent = failed ? '' : value;
        errorLine.dataset.error = failed ? 'true' : 'false';
        if (failed) errorLine.textContent = value;
      }
      function label(prefix, code) {
        const value = text(code);
        if (!value) return S.unknown;
        return S[prefix + value.replace(/-/g, '_')] || value;
      }
      function friendly(error) {
        if (!error) return S.unavailable;
        if (error.status === 403) return S.expired_session;
        if (error.status === 404) return S.verify_again;
        if (error.status === 409) return error.code === 'active_action' ? S.active_action : S.order_changed;
        if (error.status === 410) return S.step_expired;
        if (error.status === 429) return S.too_many;
        if (error.status === 503) return S.unavailable_shortly;
        return S.step_failed;
      }

      function renderSummary(order) {
        summary.dataset.reference = order.reference || '';
        summary.replaceChildren(...card(order));
        show(summary, true);
        const canAmend = Array.isArray(actions) ? actions.includes('address_correction') : config.amendments;
        if (canAmend) {
          const address = order.shippingAddress || {};
          currentAddress = address;
          ['address1', 'address2', 'city', 'state', 'postcode'].forEach(name => {
            const input = amendForm.elements.namedItem(name);
            if (input && address[name] != null) input.value = address[name];
          });
          show(amendForm, true);
        }
        show(caseBox, true);
      }

      function renderPreview(value) {
        const rows = Object.keys(value.after || {}).filter(key => (value.before || {})[key] !== value.after[key]);
        preview.replaceChildren(
          element('h3', { text: S.confirm_title }),
          element('table', { className: 'sd-order-diff' },
            element('thead', {}, element('tr', {}, element('th', { text: S.field }), element('th', { text: S.now }), element('th', { text: S.after }))),
            element('tbody', {}, ...rows.map(key => element('tr', {},
              element('td', { text: key }), element('td', { text: (value.before || {})[key] || '' }), element('td', { text: value.after[key] || '' }))))),
          element('p', { className: 'sd-order-note', text: S.confirm_note }),
          element('button', { type: 'button', className: 'sd-order-primary', id: 'sd-order-confirm' }, S.confirm_button));
        show(preview, true);
        document.getElementById('sd-order-confirm')?.addEventListener('click', confirmAmendment);
      }

      // The shopper sees one of two states, in their language: waiting for the team, or the
      // team replied. The service's own next-step sentence is English only, so it is not shown.
      // The conversation copied in at hand-over ends with the assistant's turns (author
      // "assistant"); only a person from the team counts as a reply.
      function teamReplied(ticket, messages) {
        if (['waiting_customer', 'resolved', 'spam'].includes(ticket.status)) return true;
        const people = (Array.isArray(messages) ? messages : [])
          .filter(message => message && typeof message.fromCustomer === 'boolean' && message.author !== 'assistant');
        return people.length > 0 && people[people.length - 1].fromCustomer === false;
      }

      function renderCase(value) {
        const replied = teamReplied(value.ticket || {}, value.messages);
        caseStatus.replaceChildren(
          element('h4', { text: format(S.case_heading) }),
          element('p', { className: 'sd-order-status', text: replied ? S.case_status_resolved : S.case_reviewing }),
          element('ol', { className: 'sd-order-messages' }, ...(value.messages || []).map(message =>
            element('li', {}, element('strong', { text: message.fromCustomer ? S.from_you : S.from_shop }), ' ', message.body))));
        show(caseStatus, true);
        show(caseMessageForm, true);
      }

      function openPanel() {
        cardNode.hidden = false;
        toggle.setAttribute('aria-expanded', 'true');
        show(startForm, true); show(codeForm, false); show(summary, false);
        show(amendForm, false); show(preview, false); show(caseBox, false); say('', false);
      }
      function closePanel() {
        cardNode.hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
      }

      toggle.addEventListener('click', () => {
        if (cardNode.hidden) {
          openPanel();
          startForm.elements.namedItem('locator')?.focus();
        } else {
          closePanel();
        }
      });
      close.addEventListener('click', () => { closePanel(); toggle.focus(); });

      startForm.addEventListener('submit', async event => {
        event.preventDefault(); say('', false);
        const button = startForm.querySelector('button'); if (button) button.disabled = true;
        try {
          const answer = await post('start', {
            locator: startForm.elements.namedItem('locator').value.trim(),
            email: startForm.elements.namedItem('email').value.trim(),
            language,
          });
          challenge = answer.challenge;
          show(codeForm, true); show(startForm, false);
          say(answer.notice || S.sent_notice, false);
          codeForm.elements.namedItem('code')?.focus();
        } catch (error) { say(friendly(error), true); }
        finally { if (button) button.disabled = false; }
      });

      codeForm.addEventListener('submit', async event => {
        event.preventDefault(); say('', false);
        const button = codeForm.querySelector('button'); if (button) button.disabled = true;
        try {
          const answer = await post('verify', { challenge, code: codeForm.elements.namedItem('code').value.trim() });
          grant = answer.id; orderId = answer.orderId;
          actions = Array.isArray(answer.actions) ? answer.actions : null;
          show(codeForm, false);
          const order = await post('summary', { grant, orderId });
          renderSummary(order);
        } catch (error) { say(friendly(error), true); }
        finally { if (button) button.disabled = false; }
      });

      amendForm.addEventListener('submit', async event => {
        event.preventDefault(); say('', false);
        const values = {};
        ['address1', 'address2', 'city', 'state', 'postcode'].forEach(name => {
          values[name] = amendForm.elements.namedItem(name)?.value ?? '';
        });
        const fields = changedFields(currentAddress, values);
        if (!Object.keys(fields).length) { say(S.change_required, true); return; }
        const button = amendForm.querySelector('button'); if (button) button.disabled = true;
        try {
          proposal = await post('amend', { grant, orderId, fields });
          renderPreview(proposal);
        } catch (error) { say(friendly(error), true); }
        finally { if (button) button.disabled = false; }
      });

      async function confirmAmendment() {
        say('', false);
        const button = document.getElementById('sd-order-confirm');
        if (button) button.disabled = true;
        try {
          const answer = await post('confirm', {
            proposal: proposal.id, confirmation: proposal.confirmationToken,
            idempotencyKey: (globalThis.crypto?.randomUUID?.() || String(Date.now())),
          });
          show(preview, false);
          const status = answer.status || 'outcome_unknown';
          if (status === 'succeeded') say(S.saved_ok, false);
          else if (status === 'failed' || status === 'rejected') say(S.not_made, true);
          else say(S.checking, false);
          if (orderId) post('summary', { grant, orderId }).then(renderSummary).catch(() => {});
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
            // The shop's team reads the case, so its subject and issue stay in English.
            const reference = summary.dataset.reference
              ? format(DEFAULTS.order_heading, summary.dataset.reference)
              : DEFAULTS.the_order;
            const offer = await post('case-offer', {
              subject: 'Order help: ' + reference,
              issue: 'The customer needs help with ' + reference + '.',
              language, transcript: [], grant: grant || undefined, orderReference: reference,
            });
            const accepted = await post('case-accept', {
              offer: offer.id, contact, consent: true,
              idempotencyKey: (globalThis.crypto?.randomUUID?.() || String(Date.now())),
            });
            caseGrant = accepted.caseGrant;
            renderCase({ ticket: { id: accepted.ticket?.id, status: accepted.ticket?.status, handling: 'assistant',
              nextStep: S.case_reviewing }, messages: [] });
          }
          const status = await post('case-status', { grant: caseGrant });
          renderCase(status);
        } catch (error) { say(friendly(error), true); }
      });

      caseMessageForm.addEventListener('submit', async event => {
        event.preventDefault(); say('', false);
        const message = caseMessageForm.elements.namedItem('message')?.value.trim();
        if (!message) return;
        try {
          const value = await post('case-message', {
            grant: caseGrant, message,
            idempotencyKey: (globalThis.crypto?.randomUUID?.() || String(Date.now())),
          });
          caseMessageForm.reset();
          renderCase(value);
        } catch (error) { say(friendly(error), true); }
      });

      // The token is removed from the address bar before it is used.
      async function openLinked(token) {
        openPanel();
        show(startForm, false);
        say(S.opening, false);
        try {
          const answer = await post('link', { token, language });
          grant = answer.id;
          orderId = answer.orderId == null ? '' : String(answer.orderId);
          actions = Array.isArray(answer.actions) ? answer.actions : null;
          const order = await post('summary', { grant, orderId });
          renderSummary(order);
          say('', false);
        } catch (error) {
          show(startForm, true);
          say(error.status === 410 ? S.link_expired : S.link_failed, true);
        }
      }

      const linkedToken = linkTokenFromHash(location.hash);
      if (linkedToken) {
        history.replaceState(null, '', location.pathname + location.search);
        openLinked(linkedToken);
      }
    }

    // ---- account flow: the signed-in shopper's own list, one order at a time -------------
    function accountMode() {
      const panel = document.getElementById('sd-assistant-panel');
      if (!panel) return;
      container.classList.add('sd-order-account');
      const toggle = element('button', {
        id: 'sd-order-open', type: 'button', className: 'sd-order-open sd-order-help-toggle', 'aria-expanded': 'false',
      }, S.open_button);
      const body = element('div', { id: 'sd-order-help-body', className: 'sd-order-help-body' });
      body.hidden = true;
      container.replaceChildren(element('div', { className: 'sd-order-help-bar' }, toggle), body);

      const state = { loaded: false, signedIn: false, orders: [], busy: false, grants: Object.create(null) };

      function close() {
        body.hidden = true;
        container.classList.remove('sd-order-help-open');
        toggle.setAttribute('aria-expanded', 'false');
      }
      function open() {
        body.hidden = false;
        container.classList.add('sd-order-help-open');
        toggle.setAttribute('aria-expanded', 'true');
        showOrders();
      }
      function hide() {
        container.hidden = true;
        container.replaceChildren();
        body.hidden = true;
        panel.classList.remove('sd-order-help-available');
      }

      async function load() {
        if (state.loaded) return;
        state.loaded = true;
        let answer;
        try { answer = await post('orders', {}); } catch (_) { hide(); return; }
        if (!answer.available) { hide(); return; }
        state.signedIn = answer.signedIn === true;
        state.orders = Array.isArray(answer.orders) ? answer.orders : [];
        container.hidden = false;
        panel.classList.add('sd-order-help-available');
      }

      function backButton() {
        const back = element('button', { type: 'button', className: 'sd-order-help-back', text: S.back });
        back.addEventListener('click', showOrders);
        return back;
      }
      function message(value, withBack) {
        const line = element('p', { className: 'sd-order-help-message', role: 'status', text: value });
        if (!withBack) { body.replaceChildren(line); return; }
        body.replaceChildren(line, element('div', { className: 'sd-order-help-actions' }, backButton()));
      }
      function renderSignIn() {
        const prompt = element('p', { className: 'sd-order-help-message', role: 'status', text: S.sign_in_prompt });
        if (!loginUrl) { body.replaceChildren(prompt); return; }
        const link = element('a', { className: 'sd-order-help-signin', href: loginUrl, text: S.sign_in });
        body.replaceChildren(prompt, element('p', {}, link));
      }
      function orderRow(order) {
        const parts = [format(S.order_heading, order.reference)];
        const created = formatDate(order.createdAt, language, false);
        if (created) parts.push(S.placed_lower + ' ' + created);
        parts.push(deliveryPhrase(deliveryCode(order)));
        return parts.join(S.separator);
      }
      function showOrders() {
        if (!state.loaded) return;
        if (!state.signedIn) { renderSignIn(); return; }
        if (!state.orders.length) { message(S.no_orders, false); return; }
        const list = element('ul', { className: 'sd-order-help-list' });
        state.orders.forEach(order => {
          if (!order || typeof order !== 'object') return;
          const orderId = text(order.orderId);
          if (!orderId) return;
          const button = element('button', {
            type: 'button', className: 'sd-order-help-order', 'data-order-id': orderId, text: orderRow(order),
          });
          button.addEventListener('click', () => { openOrder(orderId); });
          list.append(element('li', {}, button));
        });
        body.replaceChildren(list);
      }
      function orderPayload(orderId) {
        const payload = { orderId, language };
        if (state.grants[orderId]) payload.grant = state.grants[orderId];
        return payload;
      }
      async function openOrder(orderId) {
        if (!orderId || state.busy) return;
        state.busy = true;
        body.replaceChildren(element('p', { className: 'sd-order-help-message', role: 'status', text: '' }));
        try {
          const answer = await post('order', orderPayload(orderId));
          if (answer.available === false) { hide(); return; }
          if (!answer.order || typeof answer.order !== 'object') throw failure(0, answer);
          if (typeof answer.grant === 'string' && answer.grant) state.grants[orderId] = answer.grant;
          renderOrder(answer.order, orderId);
        } catch (error) {
          if (error && error.status === 401) renderSignIn();
          else if (error && error.status === 404) message(S.not_available, true);
          else if (error && error.status === 429) message(S.too_many, true);
          else message(S.trouble, true);
        } finally {
          state.busy = false;
        }
      }
      function renderOrder(order, orderId) {
        const nodes = card(order);
        const refresh = element('button', { type: 'button', className: 'sd-order-help-refresh', text: S.refresh });
        refresh.addEventListener('click', () => { openOrder(orderId); });
        nodes.push(element('div', { className: 'sd-order-help-actions' }, refresh, backButton()));
        body.replaceChildren(...nodes);
      }

      toggle.addEventListener('click', () => { if (body.hidden) open(); else close(); });

      // The panel is assistant.js's to open: watch it rather than asking the chat frame.
      const whenPanelOpens = () => { if (!panel.hidden) load(); };
      if (typeof MutationObserver === 'function') {
        try { new MutationObserver(whenPanelOpens).observe(panel, { attributes: true, attributeFilter: ['hidden'] }); } catch (_) {}
      }
      document.addEventListener('click', whenPanelOpens);
      whenPanelOpens();
    }
  }

  const orderHelp = {
    paymentCode, deliveryCode, formatDate, trackingUrl,
    linkToken: linkTokenFromHash, changedFields, FALLBACK: DEFAULTS,
  };
  if (typeof globalThis !== 'undefined') globalThis.sdOrderHelp = Object.assign(globalThis.sdOrderHelp || {}, orderHelp);
  if (typeof document !== 'undefined') start();
})();
