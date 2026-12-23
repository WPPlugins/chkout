/* WordPress's common ready handler places admin notices before this runs. */
jQuery(() => {
  const panel = document.querySelector("[data-chkout-update]");
  const wrap = panel?.closest(".wrap");
  if (!wrap) return;

  const title = panel.querySelector("#chkout-update-title");
  const heading = wrap.querySelector(":scope > h1");
  if (heading) {
    heading.textContent = title.textContent;
    heading.id = title.id;
    title.replaceWith(heading);
  }

  const details = panel.querySelector(".chkout-update-details");
  const log = panel.querySelector("[data-chkout-update-log]");
  // Keep WordPress feedback, links and reactivation frames intact. Notices stay visible.
  for (const child of [...wrap.children]) {
    if (child.tagName === "P") log.append(child);
  }
  details.hidden = log.children.length === 0;
  wrap.prepend(panel);
  wrap.classList.add("chkout-update-screen");
  panel.classList.add("is-ready");
});
