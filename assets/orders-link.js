/* Pure order-link fragment helper, loaded before orders.js and unit-testable in Node. */
(function (global) {
  'use strict';
  const PREFIX = '#tradegear-order=';
  const TOKEN = /^v1\.[A-Za-z0-9_-]{1,270}\.[0-9]{1,12}\.[0-9a-f]{64}$/;
  function tokenFromHash(hash) {
    if (typeof hash !== 'string' || hash.slice(0, PREFIX.length) !== PREFIX) return null;
    let value;
    try { value = decodeURIComponent(hash.slice(PREFIX.length)); } catch (_) { return null; }
    // Match the whole decoded value: a pattern that only matched a prefix is not a token.
    const match = TOKEN.exec(value);
    return match && match[0] === value ? value : null;
  }
  global.sdOrderLinkToken = tokenFromHash;
})(typeof window !== 'undefined' ? window : globalThis);
