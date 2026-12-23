(() => {
  const storageKey = "chkout:wordpress:appearance";
  const modes = ["light", "dark", "system"];
  let appearance = "system";
  try {
    const stored = localStorage.getItem(storageKey);
    if (modes.includes(stored)) appearance = stored;
  } catch {
    // Blocked storage falls back to the system preference.
  }
  // Runs in the head before the panel paints; all colour rules stay panel-scoped.
  document.documentElement.dataset.chkoutAppearance = appearance;

  const initialise = () => {
    const panel = document.querySelector(".chkout-settings");
    const picker = panel?.querySelector("#chkout_appearance");
    if (picker) {
      picker.value = appearance;
      picker.addEventListener("change", () => {
        appearance = picker.value;
        document.documentElement.dataset.chkoutAppearance = appearance;
        try {
          localStorage.setItem(storageKey, appearance);
        } catch {
          // The selection still works for this visit when storage is blocked.
        }
      });
      picker.disabled = false;
    }

    // Switches save as they change; the Save button stays for no-script visits.
    // The save reloads the page, so focus returns to the switch afterwards.
    const focusKey = "chkout:wordpress:focus";
    try {
      const pending = JSON.parse(sessionStorage.getItem(focusKey) ?? "null");
      sessionStorage.removeItem(focusKey);
      // Only on the save's own return, so a later visit after a failed save
      // is not moved to the switch.
      if (pending && Date.now() - pending.at < 30_000)
        panel?.querySelector(`#${CSS.escape(pending.id)}`)?.focus();
    } catch {
      // Blocked storage only loses the restored focus.
    }
    for (const form of panel?.querySelectorAll("[data-chkout-autosave]") ??
      []) {
      const save = form.querySelector("[data-chkout-autosave-fallback]");
      if (save) save.hidden = true;
      for (const control of form.querySelectorAll('[role="switch"]')) {
        control.addEventListener("change", () => {
          try {
            sessionStorage.setItem(
              focusKey,
              JSON.stringify({ id: control.id, at: Date.now() }),
            );
          } catch {
            // The save still goes ahead.
          }
          form.submit();
        });
      }
    }

    const connect = panel?.querySelector("[data-chkout-connect]");
    const channel = panel?.querySelector("#chkout_channel_id");
    if (!connect || !channel) return;

    const updateHint = () => {
      const url = new URL(connect.href);
      url.searchParams.set("channel_id", channel.value.trim());
      connect.href = url.toString();
    };

    channel.addEventListener("input", updateHint);
    connect.addEventListener("click", updateHint);
    updateHint();
  };

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initialise, { once: true });
  } else {
    initialise();
  }
})();
