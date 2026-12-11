/*
 * Opens the TLY Pay consent page in a popup and returns the result to this tab.
 *
 * The Connect form posts to the public connect script. When a popup can be opened the form is
 * submitted into it; otherwise the form submits in this tab and the full-page flow runs. The app
 * window is cross-origin and severs its opener, so the callback page (same origin as this tab)
 * relays the result through BroadcastChannel and localStorage instead. The same
 * Cross-Origin-Opener-Policy hides the popup state (`popup.closed` turns true while it is still
 * open), so this tab only waits for the relayed result.
 */
(function () {
  "use strict";
  var config = window.tlypayFOSSBillingConnect;
  if (!config) return;

  var deadline;
  var activeAttempt = "";
  function resultUrl(result, retry) {
    var url = new URL(config.settingsUrl, window.location.href);
    url.searchParams.set("tly_result", result);
    url.searchParams.set("tly_retry", retry || "");
    return url.href;
  }

  function handle(message) {
    if (!activeAttempt || !message || message.attempt !== activeAttempt ||
        message.type !== config.resultType || typeof message.result !== "string") return;
    activeAttempt = "";
    window.clearTimeout(deadline);
    window.location.assign(resultUrl(message.result, typeof message.retry === "string" ? message.retry : ""));
  }

  if ("BroadcastChannel" in window) {
    new window.BroadcastChannel(config.channel).onmessage = function (event) { handle(event.data); };
  }
  window.addEventListener("storage", function (event) {
    if (event.key !== config.storageKey || !event.newValue) return;
    try { handle(JSON.parse(event.newValue)); } catch (_) { /* Foreign storage value. */ }
  });

  function bind(form) {
    var status = form.querySelector("[data-tlypay-connect-status]");
    var expiredStatus = form.querySelector("[data-tlypay-connect-expired]");
    var popupField = form.querySelector("input[name=popup]");
    var attemptField = form.querySelector("input[name=attempt]");
    form.addEventListener("submit", function () {
      // Opened synchronously from the submit handler; a blocked popup keeps the normal submission.
      activeAttempt = "";
      status.hidden = true;
      expiredStatus.hidden = true;
      var attempt = window.crypto?.randomUUID?.();
      var name = config.windowName + "-" + attempt;
      var popup = attempt && window.open("", name, config.features);
      if (!popup) {
        form.target = "_self";
        attemptField.value = "";
        if (popupField) popupField.value = "0";
        return;
      }
      activeAttempt = attemptField.value = attempt;
      form.target = name;
      if (popupField) popupField.value = "1";
      status.hidden = false;
      popup.focus();
      deadline = window.setTimeout(function () {
        try { popup.close(); } catch (_) { /* The consent page may isolate its window. */ }
        if (activeAttempt !== attempt) return;
        activeAttempt = "";
        status.hidden = true;
        expiredStatus.hidden = false;
        window.location.assign(resultUrl("connection_expired", ""));
      }, config.ttl * 1000);
    });
  }

  function start() {
    Array.prototype.forEach.call(document.querySelectorAll("[data-tlypay-connect-form]"), bind);
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start, { once: true });
  else start();
})();
