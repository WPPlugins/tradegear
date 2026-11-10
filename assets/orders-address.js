/* Pure address-diff helper, loaded before orders.js and unit-testable in Node. */
(function (global) {
  'use strict';
  function changedFields(current, values) {
    const fields = {};
    ['address1', 'address2', 'city', 'state', 'postcode'].forEach(field => {
      const value = String(values[field] == null ? '' : values[field]).trim();
      const before = String(current[field] == null ? '' : current[field]).trim();
      // Include a cleared optional field, but never a populated field the customer did not
      // change: the merchant may not have allowed that field at all.
      if (value !== before) fields[field] = value;
    });
    return fields;
  }
  global.sdOrderChangedFields = changedFields;
})(typeof window !== 'undefined' ? window : globalThis);
