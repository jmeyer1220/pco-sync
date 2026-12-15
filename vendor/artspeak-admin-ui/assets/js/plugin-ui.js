(function () {
  const filter = document.getElementById("asp-rules-filter");
  if (!filter) {
    return;
  }

  filter.addEventListener("input", function () {
    const q = filter.value.toLowerCase();
    document.querySelectorAll(".asp-rule[data-label]").forEach(function (row) {
      const label = row.getAttribute("data-label") || "";
      row.hidden = Boolean(q) && label.indexOf(q) === -1;
    });
    document.querySelectorAll(".asp-section").forEach(function (section) {
      const rows = section.querySelectorAll(".asp-rule[data-label]");
      if (!rows.length) {
        return;
      }
      let visible = 0;
      rows.forEach(function (row) {
        if (!row.hidden) {
          visible += 1;
        }
      });
      section.hidden = visible === 0;
    });
  });
})();

// Invoker commands fallback (command / commandfor on <button>, Baseline only since Dec 2025).
// Native support needs nothing; older browsers get show-modal, close and request-close for <dialog>.
(function () {
  if ("commandForElement" in HTMLButtonElement.prototype) {
    return;
  }
  document.addEventListener("click", function (event) {
    const button = event.target instanceof Element ? event.target.closest("button[commandfor][command]") : null;
    if (!button) {
      return;
    }
    const target = document.getElementById(button.getAttribute("commandfor") || "");
    if (!(target instanceof HTMLDialogElement)) {
      return;
    }
    const command = button.getAttribute("command");
    if (command === "show-modal" && !target.open) {
      event.preventDefault();
      target.showModal();
    } else if (command === "close" && target.open) {
      event.preventDefault();
      target.close(button.value || "");
    } else if (command === "request-close" && target.open) {
      event.preventDefault();
      if (typeof target.requestClose === "function") {
        target.requestClose(button.value || "");
      } else if (target.dispatchEvent(new Event("cancel", { cancelable: true }))) {
        target.close(button.value || "");
      }
    }
  });
})();
