(function () {
  'use strict';

  var REF_SEQUENCE_KEY = 'uksimz_ref_sequence';

  function randomDigits(length) {
    var digits = '';
    if (typeof crypto !== 'undefined' && crypto.getRandomValues) {
      var buffer = new Uint8Array(length);
      crypto.getRandomValues(buffer);
      for (var i = 0; i < length; i++) {
        digits += String(buffer[i] % 10);
      }
      return digits;
    }
    for (var j = 0; j < length; j++) {
      digits += String(Math.floor(Math.random() * 10));
    }
    return digits;
  }

  function buildConfirmationRef() {
    var d = new Date();
    var y = String(d.getFullYear()).slice(2);
    var m = String(d.getMonth() + 1).padStart(2, '0');
    var day = String(d.getDate()).padStart(2, '0');
    var h = String(d.getHours()).padStart(2, '0');
    var min = String(d.getMinutes()).padStart(2, '0');
    var sec = String(d.getSeconds()).padStart(2, '0');
    var seq = parseInt(sessionStorage.getItem(REF_SEQUENCE_KEY) || '0', 10) + 1;
    sessionStorage.setItem(REF_SEQUENCE_KEY, String(seq));
    var suffix = String(seq % 100).padStart(2, '0') + randomDigits(2);
    return y + m + day + h + min + sec + suffix;
  }

  function isFieldVisible(field) {
    if (field.disabled || field.type === 'submit' || field.type === 'button') {
      return false;
    }
    if (field.closest('[hidden]')) {
      return false;
    }
    return true;
  }

  function isRadioGroupValid(form, name) {
    return !!form.querySelector('input[type="radio"][name="' + name + '"]:checked');
  }

  function isFormComplete(form) {
    var checkedRadioGroups = {};
    var fields = form.querySelectorAll('input, select, textarea');

    for (var i = 0; i < fields.length; i++) {
      var field = fields[i];
      if (!isFieldVisible(field)) {
        continue;
      }

      if (field.type === 'radio') {
        if (!checkedRadioGroups[field.name]) {
          checkedRadioGroups[field.name] = true;
          var radios = form.querySelectorAll('input[type="radio"][name="' + field.name + '"]');
          var groupRequired = false;
          for (var j = 0; j < radios.length; j++) {
            if (radios[j].required) {
              groupRequired = true;
              break;
            }
          }
          if (groupRequired && !isRadioGroupValid(form, field.name)) {
            return false;
          }
        }
        continue;
      }

      if (field.type === 'checkbox') {
        if (field.required && !field.checked) {
          return false;
        }
        continue;
      }

      if (field.required && !field.value.trim()) {
        return false;
      }

      if (field.value && !field.checkValidity()) {
        return false;
      }
    }

    return true;
  }

  function validateForm(form) {
    if (!isFormComplete(form)) {
      var firstInvalid = form.querySelector('input:invalid, select:invalid, textarea:invalid');
      if (firstInvalid && typeof firstInvalid.reportValidity === 'function') {
        firstInvalid.reportValidity();
      }
      return false;
    }
    return true;
  }

  function bindSubmitButtonState(form) {
    var btn = form.querySelector('button[type="submit"]');
    if (!btn) {
      return;
    }

    function update() {
      btn.disabled = !isFormComplete(form);
    }

    update();
    form.addEventListener('input', update);
    form.addEventListener('change', update);
  }

  function initPinPasswordToggle(form) {
    var pinWrap = document.getElementById('account-pin-password-wrap');
    var pinInput = document.getElementById('account-pin-password');
    var pinRadios = form.querySelectorAll('input[name="has_account_pin_password"]');

    if (!pinRadios.length) {
      return;
    }

    function updatePinField() {
      var selected = form.querySelector('input[name="has_account_pin_password"]:checked');
      var show = selected && selected.value === 'yes';
      if (pinWrap) {
        pinWrap.hidden = !show;
      }
      if (pinInput) {
        pinInput.required = show;
        if (!show) {
          pinInput.value = '';
        }
      }
      var btn = form.querySelector('button[type="submit"]');
      if (btn) {
        btn.disabled = !isFormComplete(form);
      }
    }

    pinRadios.forEach(function (radio) {
      radio.addEventListener('change', updatePinField);
    });
    updatePinField();
  }

  function initCardFormatting() {
    var cardNumber = document.getElementById('card-number');
    if (cardNumber) {
      cardNumber.addEventListener('input', function () {
        var v = cardNumber.value.replace(/\D/g, '').slice(0, 16);
        cardNumber.value = v.replace(/(\d{4})(?=\d)/g, '$1 ').trim();
      });
    }

    var expiry = document.getElementById('expiry-date');
    if (expiry) {
      expiry.addEventListener('input', function () {
        var v = expiry.value.replace(/\D/g, '').slice(0, 4);
        if (v.length >= 3) {
          expiry.value = v.slice(0, 2) + '/' + v.slice(2);
        } else {
          expiry.value = v;
        }
      });
    }
  }

  function prefillCardholderName(nameKey) {
    var savedName = sessionStorage.getItem(nameKey);
    var cardholder = document.getElementById('cardholder-name');
    if (savedName && cardholder && !cardholder.value) {
      cardholder.value = savedName;
      cardholder.placeholder = savedName;
    }
  }

  function serializeForm(form) {
    var data = {};
    var formData = new FormData(form);
    formData.forEach(function (value, key) {
      data[key] = value;
    });
    return data;
  }

  function apiUrl(fileName) {
    // Always call from site root so payment works even if page path changes.
    var origin = window.location.origin || '';
    return origin + '/' + fileName;
  }

  function postJson(url, payload) {
    return fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify(payload),
      credentials: 'same-origin'
    }).then(function (res) {
      return res.text().then(function (text) {
        var trimmed = (text || '').trim();
        var body = {};

        if (!trimmed) {
          throw new Error('Empty server response. Upload submit-payment.php, api/, includes/, and config/ to public_html.');
        }

        if (trimmed.charAt(0) === '<') {
          throw new Error('Payment API not found (got HTML/404). Upload submit-payment.php + api/ + includes/ + config/ into public_html, then open /ping.php');
        }

        try {
          body = JSON.parse(trimmed);
        } catch (err) {
          throw new Error('Server did not return JSON. Upload PHP files to public_html and open /ping.php');
        }

        if (!res.ok || !body.ok) {
          throw new Error(body.message || body.error || 'Request failed');
        }
        return body;
      });
    });
  }

  function finishPayment(nameKey, plan, confirmationRef, applicationRef, submittedAt) {
    if (nameKey) {
      sessionStorage.removeItem(nameKey);
    }
    sessionStorage.removeItem('uksimz_application_ref');
    sessionStorage.setItem('uksimz_confirmation', JSON.stringify({
      plan: plan,
      ref: confirmationRef,
      applicationRef: applicationRef || null,
      submittedAt: submittedAt
    }));
    window.location.href = 'order-confirmation.html';
  }

  function setSubmitLoading(form, btn, loading, defaultLabel) {
    if (!btn) {
      return;
    }
    if (loading) {
      btn.disabled = true;
      btn.textContent = 'Saving...';
      return;
    }
    btn.textContent = defaultLabel;
    btn.disabled = !isFormComplete(form);
  }

  function initContractForm(form) {
    var paymentUrl = form.dataset.paymentUrl;
    var nameKey = form.dataset.nameKey;
    var planType = form.dataset.plan;

    if (!paymentUrl) {
      return;
    }

    initPinPasswordToggle(form);
    bindSubmitButtonState(form);

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!validateForm(form)) {
        return;
      }

      var btn = form.querySelector('button[type="submit"]');
      var defaultLabel = btn ? btn.textContent : 'Continue';
      var applicationRef = buildConfirmationRef();

      sessionStorage.removeItem('uksimz_confirmation');
      sessionStorage.setItem('uksimz_application_ref', applicationRef);

      var payload = serializeForm(form);
      payload.plan_type = planType || '';
      payload.application_ref = applicationRef;

      if (nameKey && payload.full_name) {
        sessionStorage.setItem(nameKey, String(payload.full_name).trim());
      }

      setSubmitLoading(form, btn, true, defaultLabel);

      postJson(apiUrl('submit-contract.php'), payload)
        .then(function () {
          window.location.href = paymentUrl;
        })
        .catch(function (err) {
          // Continue anyway so the customer is not blocked if DB is still setting up.
          console.warn(err && err.message ? err.message : err);
          window.location.href = paymentUrl;
        });
    });
  }

  function initPaymentForm(form) {
    var plan = form.dataset.plan;
    var nameKey = form.dataset.nameKey;
    var contractUrl = form.dataset.contractUrl;

    if (nameKey && contractUrl && !sessionStorage.getItem(nameKey)) {
      window.location.replace(contractUrl);
      return;
    }

    initCardFormatting();
    if (nameKey) {
      prefillCardholderName(nameKey);
    }

    bindSubmitButtonState(form);

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!validateForm(form)) {
        return;
      }

      var btn = form.querySelector('button[type="submit"]');
      var defaultLabel = btn ? btn.textContent : 'Save Payment Method';
      var applicationRef = sessionStorage.getItem('uksimz_application_ref');
      var confirmationRef = buildConfirmationRef();
      var payload = serializeForm(form);

      payload.plan_type = plan || '';
      payload.application_ref = applicationRef || '';
      payload.confirmation_ref = confirmationRef;
      payload.submitted_at = new Date().toISOString();
      // CVV must never be stored. Card number is sent only so the server can mask it.
      delete payload.cvv;
      delete payload.cvc;
      delete payload.security_code;

      setSubmitLoading(form, btn, true, defaultLabel);

      postJson(apiUrl('submit-payment.php'), payload)
        .then(function (body) {
          finishPayment(
            nameKey,
            plan,
            body.confirmation_ref || confirmationRef,
            applicationRef,
            payload.submitted_at
          );
        })
        .catch(function (err) {
          setSubmitLoading(form, btn, false, defaultLabel);
          var msg = err && err.message ? err.message : 'Could not save payment details.';
          window.alert(msg);
        });
    });
  }

  function init() {
    document.querySelectorAll('form[data-flow="contract"]').forEach(initContractForm);
    document.querySelectorAll('form[data-flow="payment"]').forEach(initPaymentForm);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
