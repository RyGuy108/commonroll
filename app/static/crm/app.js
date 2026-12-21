/*
 * Small helpers, no framework.
 *
 * <form data-inline="#target">: posts with fetch and puts the returned HTML
 * into #target (or replaces the form's [data-inline-swap] parent) without
 * reloading the page. The server sends a fragment when it sees the
 * X-Inline header. Used for check-in and fast donation entry.
 *
 * <input data-suggest="/people/suggest/" data-target="#field">: type-ahead
 * that fills a hidden id field.
 */
(function () {
  "use strict";

  function csrf() {
    var m = document.cookie.match(/(?:^|; )csrftoken=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : "";
  }

  function run(root) {
    root.querySelectorAll("[autofocus-after]").forEach(function (el) { el.focus(); });
  }

  document.addEventListener("submit", function (ev) {
    var form = ev.target;
    var sel = form.getAttribute("data-inline");
    if (!sel) return;
    ev.preventDefault();
    var target = document.querySelector(sel);
    var button = ev.submitter;
    var data = new FormData(form);
    if (button && button.name) data.append(button.name, button.value);
    if (button) button.disabled = true;
    fetch(form.action || window.location.href, {
      method: (form.method || "post").toUpperCase(),
      body: data,
      headers: { "X-Inline": "1", "X-CSRFToken": csrf() },
      credentials: "same-origin",
    })
      .then(function (r) {
        if (r.status === 403) throw new Error("You don't have access to do that.");
        if (!r.ok && r.status !== 400) throw new Error("Something went wrong (" + r.status + "). Nothing was saved.");
        return r.text();
      })
      .then(function (html) {
        if (target) {
          target.innerHTML = html;
          target.classList.remove("flash");
          void target.offsetWidth;
          target.classList.add("flash");
          run(target);
        }
        if (form.hasAttribute("data-reset")) {
          form.querySelectorAll("[data-clear]").forEach(function (el) { el.value = ""; });
          var first = form.querySelector("[data-focus]");
          if (first) first.focus();
        }
      })
      .catch(function (err) { alert(err.message); })
      .finally(function () { if (button) button.disabled = false; });
  });

  // Type-ahead person / family picker.
  var timer;
  document.addEventListener("input", function (ev) {
    var input = ev.target;
    var url = input.getAttribute("data-suggest");
    if (!url) return;
    var list = document.getElementById(input.getAttribute("list"));
    var hidden = document.querySelector(input.getAttribute("data-target"));
    if (hidden) {
      // Picking from the list sets the hidden id; typing anything else clears it.
      var opt = list && Array.prototype.find.call(list.options, function (o) { return o.value === input.value; });
      hidden.value = opt ? opt.getAttribute("data-id") : "";
      if (opt) { hidden.dispatchEvent(new Event("change", { bubbles: true })); return; }
    }
    clearTimeout(timer);
    var q = input.value.trim();
    if (q.length < 2 || !list) return;
    timer = setTimeout(function () {
      fetch(url + (url.indexOf("?") >= 0 ? "&" : "?") + "q=" + encodeURIComponent(q), { credentials: "same-origin" })
        .then(function (r) { return r.ok ? r.json() : { results: [] }; })
        .then(function (data) {
          list.innerHTML = "";
          data.results.forEach(function (item) {
            var o = document.createElement("option");
            o.value = item.label;
            o.setAttribute("data-id", item.id);
            list.appendChild(o);
          });
        });
    }, 150);
  });

  // Confirm before destructive buttons.
  document.addEventListener("click", function (ev) {
    var el = ev.target.closest("[data-confirm]");
    if (el && !window.confirm(el.getAttribute("data-confirm"))) ev.preventDefault();
  });
})();
