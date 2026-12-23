(() => {
  const header = document.querySelector("header");
  const menu = document.querySelector(".toggle");
  const nav = document.querySelector("#nav");
  const closeMenu = () => menu.setAttribute("aria-expanded", "false");
  if (menu) {
    menu.hidden = false;
    header.classList.add("enhanced");
    menu.addEventListener("click", () =>
      menu.setAttribute("aria-expanded", String(menu.getAttribute("aria-expanded") !== "true")),
    );
    nav.addEventListener("click", closeMenu);
    document.addEventListener("keydown", (e) => {
      if (e.key === "Escape" && menu.getAttribute("aria-expanded") === "true") {
        closeMenu();
        menu.focus();
      }
    });
    for (const event of ["click", "focusin"])
      document.addEventListener(event, (e) => {
        if (!header.contains(e.target)) closeMenu();
      });
    matchMedia("(max-width:66rem)").addEventListener("change", closeMenu);
  }
  const choices = document.querySelector(".choices");
  if (choices) {
    const buttons = [...choices.children];
    const show = (current) =>
      buttons.forEach((button) => {
        button.setAttribute("aria-pressed", String(button === current));
        document.getElementById(button.getAttribute("aria-controls")).hidden = button !== current;
      });
    buttons.forEach((button) => button.addEventListener("click", () => show(button)));
    show(buttons[0]);
    choices.hidden = false;
    choices.parentNode.classList.add("enhanced");
  }

  const form = document.querySelector("#contact-form");
  if (!form) return;
  const fields = form.elements;
  const status = document.getElementById("status");
  const submit = form.querySelector("button");
  const security = document.getElementById("security");
  const select = fields.interest;
  const sync = () => {
    const id = new URL(location.href).searchParams.get("interesse");
    select.value = [...select.options].some((o) => o.value === id) ? id : "gespraech";
  };
  sync();
  window.addEventListener("popstate", sync);
  document.querySelectorAll("[data-interest]").forEach((link) =>
    link.addEventListener("click", (event) => {
      if (event.ctrlKey || event.shiftKey || event.metaKey || event.altKey) return;
      event.preventDefault();
      history.pushState(null, "", link.href);
      sync();
      const target = document.getElementById("contact");
      target.scrollIntoView();
      target.focus({ preventScroll: true });
    }),
  );
  // Nur die unvertrauliche Paket-ID in die URL übernehmen.
  function remember() {
    const url = new URL(location.href);
    url.searchParams.set("interesse", select.value);
    history.replaceState(null, "", url);
  }
  select.addEventListener("change", remember);
  function showMessage(message, ok = false) {
    status.textContent = message;
    status.classList.toggle("success", ok);
    if (message) status.focus();
  }
  function clearField(control) {
    if (!control.name) return;
    control.removeAttribute("aria-invalid");
    document.getElementById("error-" + control.name)?.remove();
    if (control.name === "message") control.setAttribute("aria-describedby", "hint");
    else control.removeAttribute("aria-describedby");
  }
  function errors(messages) {
    let first;
    for (const [name, message] of Object.entries(messages)) {
      const control = fields.namedItem(name);
      if (!control || control.type === "hidden") continue;
      clearField(control);
      const error = document.createElement("span");
      error.className = "error";
      error.id = "error-" + name;
      error.textContent = message;
      control.setAttribute("aria-invalid", "true");
      control.setAttribute("aria-describedby", error.id + (name === "message" ? " hint" : ""));
      control.after(error);
      first ??= control;
    }
    if (first) {
      status.textContent =
        Object.keys(messages).length === 1
          ? "Bitte prüfen Sie das markierte Feld."
          : "Bitte prüfen Sie die markierten Felder.";
      first.focus();
      first.scrollIntoView({ block: "center" });
    }
  }
  form.addEventListener("input", (e) => {
    clearField(e.target);
    showMessage("");
  });
  async function request(url, options = {}) {
    const res = await fetch(url, {
      headers: { Accept: "application/json" },
      cache: "no-store",
      signal: AbortSignal.timeout(12000),
      ...options,
    });
    const result = await res.json();
    return { result, ok: res.ok, code: res.status };
  }
  let loading;
  function refresh() {
    if (loading) return loading;
    fields.challenge.value = "";
    fields.captcha.value = "";
    fields.captcha.required = false;
    security.hidden = true;
    document.getElementById("sum").textContent = "";
    loading = request("kontakt.php?challenge=1")
      .then(({ result, ok }) => {
        if (!ok || !result.token || !result.question) throw Error();
        fields.challenge.value = result.token;
        document.getElementById("sum").textContent = result.question;
        fields.captcha.required = true;
        security.hidden = false;
        document.getElementById("mode").hidden = !result.preview;
        return true;
      })
      .catch(() => {
        security.hidden = true;
        if (!status.classList.contains("success"))
          status.textContent =
            "Die Sicherheitsfrage konnte nicht geladen werden. Bitte erneut versuchen oder per E-Mail Kontakt aufnehmen.";
        return false;
      })
      .finally(() => {
        loading = null;
      });
    return loading;
  }
  if (!("fetch" in window) || !window.AbortSignal?.timeout) return;
  form.noValidate = true;
  // Erst bei Annäherung an das Formular eine Aufgabe beziehen.
  if ("IntersectionObserver" in window) {
    const observer = new IntersectionObserver(
      (entries) => {
        if (entries.some((entry) => entry.isIntersecting)) {
          observer.disconnect();
          if (!fields.challenge.value) refresh();
        }
      },
      { rootMargin: "500px" },
    );
    observer.observe(form);
  } else refresh();
  form.addEventListener(
    "focusin",
    () => {
      if (!fields.challenge.value) refresh();
    },
    { once: true },
  );
  let pending = false;
  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    if (pending) return;
    pending = true;
    const label = submit.querySelector("span");
    const original = label.textContent;
    submit.disabled = true;
    try {
      showMessage("");
      if (!fields.challenge.value && !(await refresh())) {
        status.focus();
        return;
      }
      const invalid = {};
      for (const field of form.querySelectorAll("input:not([type=hidden]),textarea,select")) {
        clearField(field);
        field.value = field.value.trim();
        if (field.required && !field.value) invalid[field.name] = "Bitte füllen Sie dieses Feld aus.";
        else if (field.validity.typeMismatch)
          invalid[field.name] = "Bitte geben Sie eine gültige E-Mail-Adresse ein.";
      }
      if (fields.message.value && fields.message.value.length < 20)
        invalid.message = "Bitte schreiben Sie mindestens 20 Zeichen.";
      if (Object.keys(invalid).length) {
        errors(invalid);
        return;
      }
      label.textContent = "Wird gesendet …";
      const body = new URLSearchParams(new FormData(form));
      const controls = [...form.querySelectorAll("input,textarea,select")];
      controls.forEach((c) => (c.disabled = true));
      let response;
      try {
        response = await request(form.action, { method: "POST", body });
      } finally {
        controls.forEach((c) => (c.disabled = false));
      }
      const { result, ok, code } = response;
      if (ok && result.ok === true) {
        form.reset();
        const url = new URL(location.href);
        url.searchParams.delete("interesse");
        history.replaceState(null, "", url);
        showMessage(result.message, true);
        await refresh();
      } else if (result.errors) errors(result.errors);
      else {
        if (result.renew && !(await refresh())) {
          // Bei einer Doppelanfrage muss die Warnung auch bei Verbindungsabbruch sichtbar bleiben.
          if (code === 409 && result.message) status.textContent = result.message + " " + status.textContent;
          status.focus();
          return;
        }
        showMessage(result.message || "Annahme nicht bestätigt. Bitte versuchen Sie es erneut.");
      }
    } catch {
      showMessage(
        "Keine Bestätigung erhalten. Prüfen Sie Ihre Verbindung und versuchen Sie es erneut. Ihre Eingaben bleiben erhalten.",
      );
    } finally {
      pending = false;
      submit.disabled = false;
      label.textContent = original;
    }
  });
})();
