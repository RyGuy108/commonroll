/*
 * Donations helpers. The giver box switches between people and families,
 * and the check number box only shows for checks. The server renders the
 * same state, so a form swapped in after a save is already right.
 */
(function () {
  "use strict";

  function giverKind(select, clear) {
    var form = select.form;
    var input = form && form.querySelector("[data-giver-label]");
    if (!input) return;
    var hidden = form.querySelector("[data-giver-id]");
    var kind = select.value;
    input.setAttribute("data-suggest", input.getAttribute("data-suggest-base") + (kind === "family" ? "?kind=family" : ""));
    input.disabled = kind === "anonymous";
    input.placeholder = kind === "family" ? "Start typing a family name" : (kind === "anonymous" ? "No name kept" : "Start typing a name");
    if (clear) {
      input.value = "";
      if (hidden) hidden.value = "";
      var list = document.getElementById(input.getAttribute("list"));
      if (list) list.innerHTML = "";
      if (!input.disabled) input.focus();
    }
  }

  function method(select) {
    var form = select.form;
    var box = form && form.querySelector("[data-check-field]");
    if (box) box.hidden = select.value !== "check";
  }

  document.addEventListener("change", function (ev) {
    var el = ev.target;
    if (el.matches("[data-giver-kind]")) giverKind(el, true);
    if (el.matches("[data-method]")) {
      method(el);
      if (el.value === "check") {
        var input = el.form.querySelector("[data-check-field] input");
        if (input) input.focus();
      }
    }
  });
})();
