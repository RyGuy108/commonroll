/*
 * Events helpers, no framework.
 *
 * Check-in page:
 * - [data-checkin-search] lists matches as you type (one request per pause).
 * - After a check-in or undo replaces #board, the counts at the top update,
 *   the search box clears and gets focus again for the next person.
 * - A walk-in that was added asks #board to reload.
 *
 * Event form: picking a type and a date fills the usual start and end time.
 */
(function () {
  "use strict";
  document.documentElement.classList.add("js");

  var search = document.querySelector("[data-checkin-search]");
  var board = document.getElementById("board");
  var walkin = document.getElementById("walkin");

  if (search) {
    var results = document.querySelector(search.getAttribute("data-results"));
    var url = search.getAttribute("data-url");
    var timer;
    var seq = 0;
    var lookup = function () {
      var q = search.value.trim();
      var mine = ++seq;
      if (q.length < 2) { results.innerHTML = ""; return; }
      fetch(url + "?q=" + encodeURIComponent(q), { credentials: "same-origin", headers: { "X-Inline": "1" } })
        .then(function (r) { return r.ok ? r.text() : ""; })
        .then(function (html) { if (mine === seq) results.innerHTML = html; });
    };
    search.addEventListener("input", function () { clearTimeout(timer); timer = setTimeout(lookup, 120); });
    search.form.addEventListener("submit", function (ev) { ev.preventDefault(); clearTimeout(timer); lookup(); });

    var reset = function () {
      seq++;
      clearTimeout(timer);
      search.value = "";
      results.innerHTML = "";
      search.focus();
    };

    if (board) {
      new MutationObserver(function () {
        var counts = board.querySelector("[data-counts]");
        var top = document.getElementById("counts");
        if (counts && top) top.innerHTML = counts.innerHTML;
        reset();
      }).observe(board, { childList: true });
    }
  }

  if (walkin && board) {
    new MutationObserver(function () {
      if (!walkin.querySelector("[data-refresh-board]")) return;
      fetch(board.getAttribute("data-board-url"), { credentials: "same-origin", headers: { "X-Inline": "1" } })
        .then(function (r) { return r.ok ? r.text() : null; })
        .then(function (html) { if (html !== null) board.innerHTML = html; });
    }).observe(walkin, { childList: true });
  }

  // Event form: fill times from the type.
  var form = document.querySelector("[data-event-form]");
  var defaultsEl = document.getElementById("type-defaults");
  if (form && defaultsEl) {
    var defaults = JSON.parse(defaultsEl.textContent);
    var type = form.querySelector("[name=event_type]");
    var start = form.querySelector("[name=start_time]");
    var end = form.querySelector("[name=end_time]");
    var title = form.querySelector("[name=title]");
    var addMinutes = function (hhmm, minutes) {
      var parts = hhmm.split(":");
      var total = (parseInt(parts[0], 10) * 60 + parseInt(parts[1], 10) + minutes) % 1440;
      var h = Math.floor(total / 60), m = total % 60;
      return (h < 10 ? "0" : "") + h + ":" + (m < 10 ? "0" : "") + m;
    };
    // Only overwrite a time the form filled itself, never one typed by hand.
    var fill = function (el, value) {
      if (!el.value || el.value === el.getAttribute("data-auto")) {
        el.value = value;
        el.setAttribute("data-auto", value);
      }
    };
    var apply = function () {
      var d = defaults[type.value];
      title.placeholder = d ? d.name : "";
      if (!d) return;
      if (d.start) fill(start, d.start);
      if (start.value) fill(end, addMinutes(start.value, d.minutes || 120));
    };
    type.addEventListener("change", apply);
    form.querySelector("[name=date]").addEventListener("change", apply);
    start.addEventListener("change", function () {
      var d = defaults[type.value];
      if (d && start.value) fill(end, addMinutes(start.value, d.minutes || 120));
    });
    if (!start.value && !end.value) apply();
    else if (defaults[type.value]) title.placeholder = defaults[type.value].name;
  }
})();
