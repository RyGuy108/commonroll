/*
 * Group page helpers.
 * - Picking a name in the Add people box moves it into a list of chips, so
 *   several people are added with one press of Add.
 * - Changing a member's role saves it straight away.
 */
(function () {
  "use strict";
  document.documentElement.classList.add("js");

  document.addEventListener("change", function (ev) {
    var hidden = ev.target;
    var into = hidden.getAttribute && hidden.getAttribute("data-pick-into");
    if (into && hidden.value) {
      var list = document.querySelector(into);
      var input = document.querySelector('[data-target="#' + hidden.id + '"]');
      var id = hidden.value;
      if (!list.querySelector('input[value="' + id + '"]')) {
        var li = document.createElement("li");
        var name = document.createElement("span");
        name.textContent = input.value.replace(/\s*·\s*#\d+\s*$/, "");
        var keep = document.createElement("input");
        keep.type = "hidden"; keep.name = "person"; keep.value = id;
        var drop = document.createElement("button");
        drop.type = "button"; drop.className = "btn-small"; drop.textContent = "Remove";
        drop.setAttribute("aria-label", "Remove " + name.textContent);
        drop.addEventListener("click", function () { li.remove(); input.focus(); });
        li.appendChild(name); li.appendChild(keep); li.appendChild(drop);
        list.appendChild(li);
      }
      hidden.value = "";
      input.value = "";
      input.focus();
      return;
    }
    if (ev.target.hasAttribute && ev.target.hasAttribute("data-autosubmit") && ev.target.form) {
      ev.target.form.requestSubmit();
    }
  });
})();
