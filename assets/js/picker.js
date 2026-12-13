"use strict";

// Search box with a result list. Works with mouse, arrow keys and Enter.
function createPicker({ input, list, url, describe, onPick }) {
  let results = [];
  let active = 0;
  let latest = 0;

  const close = () => { list.replaceChildren(); results = []; };

  const pick = (index) => {
    const item = results[index];
    if (!item) return;
    input.value = "";
    close();
    onPick(item);
  };

  const render = () => {
    list.replaceChildren(...results.map((item, index) => {
      const { title, detail } = describe(item);
      const button = element("button", `list-group-item list-group-item-action${index === active ? " active" : ""}`);
      button.type = "button";
      button.append(element("div", "", title), element("div", "small", detail));
      button.addEventListener("click", () => pick(index));
      return button;
    }));
  };

  const search = debounce(async () => {
    const text = input.value.trim();
    const request = ++latest;
    if (!text) { close(); return; }
    const found = await requestJson(`${url}?q=${encodeURIComponent(text)}`).catch(() => []);
    if (request !== latest) return; // a newer search is already running
    results = found;
    active = 0;
    render();
    if (!results.length) list.append(element("div", "list-group-item text-secondary", "Nothing found"));
  }, 150);

  input.addEventListener("input", search);
  input.addEventListener("keydown", (event) => {
    if (event.key === "ArrowDown") active = Math.min(active + 1, results.length - 1);
    else if (event.key === "ArrowUp") active = Math.max(active - 1, 0);
    else if (event.key === "Escape") { close(); return; }
    else if (event.key === "Enter") { event.preventDefault(); pick(active); return; }
    else return;
    event.preventDefault();
    render();
  });
  document.addEventListener("click", (event) => {
    if (!list.contains(event.target) && event.target !== input) close();
  });
}

function showErrors(box, errors) {
  box.replaceChildren(...errors.map((text) => element("div", "", text)));
  box.hidden = errors.length === 0;
  if (errors.length) box.scrollIntoView({ block: "nearest" });
}
