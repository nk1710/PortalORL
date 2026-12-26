"use strict";

// Ask before destructive actions and block double submits.
document.addEventListener("submit", (event) => {
  const form = event.target;
  const question = form.dataset.confirm;
  if (question && !window.confirm(question)) {
    event.preventDefault();
    return;
  }
  if (form.method === "post") {
    form.querySelectorAll("button[type=submit], button:not([type])").forEach((button) => {
      // Disable after the browser has collected the form data.
      setTimeout(() => { button.disabled = true; button.dataset.sent = ""; }, 0);
    });
  }
});

// The firewall of the hosting refuses uploads with a name such as "Oct'26.xlsx", so the file is sent with a plain name.
document.addEventListener("formdata", (event) => {
  const files = new Map();
  for (const [field, value] of event.formData) {
    if (value instanceof File && value.name) files.set(field, [...(files.get(field) || []), value]);
  }
  // A field can have several files, so all of them are taken out before they are added again.
  files.forEach((list, field) => {
    event.formData.delete(field);
    list.forEach((file) => event.formData.append(field, file, file.name.replace(/[^A-Za-z0-9 ._()-]/g, "-")));
  });
});

// The "Back" button can show the page as it was left, with its buttons disabled.
window.addEventListener("pageshow", (event) => {
  if (event.persisted) document.querySelectorAll("button[data-sent]").forEach((button) => { button.disabled = false; });
});

document.querySelectorAll("[data-print]").forEach((button) => button.addEventListener("click", () => window.print()));
document.querySelectorAll("select[data-submit]").forEach((select) =>
  select.addEventListener("change", () => select.form.requestSubmit()));

// Opens WhatsApp with the message ready to send. A number of 10 digits is an Indian one.
document.querySelectorAll("form[data-whatsapp]").forEach((form) => form.addEventListener("submit", (event) => {
  event.preventDefault();
  const digits = form.querySelector("input").value.replace(/\D/g, "").replace(/^0+/, "");
  const number = digits.length === 10 ? `91${digits}` : digits;
  window.open(`https://wa.me/${number}?text=${encodeURIComponent(form.dataset.whatsapp)}`, "_blank", "noopener");
}));

// Both fields of a pair such as password and repeated password must match.
document.querySelectorAll("[data-match]").forEach((input) => {
  const other = document.getElementById(input.dataset.match);
  const check = () => input.setCustomValidity(
    input.value === other.value ? "" : "The two values are not the same.");
  input.addEventListener("input", check);
  other.addEventListener("input", check);
});

// Show the PIN box only when a protected field differs from its saved value.
document.querySelectorAll("form[data-protected]").forEach((form) => {
  const box = form.querySelector(".pin-box");
  const fields = [...form.querySelectorAll("[data-original]")];
  const update = () => {
    const changed = fields.some((field) => (field.value === "") !== (field.dataset.original === "")
      || Number(field.value) !== Number(field.dataset.original));
    box.hidden = !changed;
    box.querySelectorAll("input").forEach((input) => { input.required = changed; });
  };
  form.addEventListener("input", update);
  update();
});

// Calls a JSON endpoint. Rejects with an Error that has an "errors" list.
async function requestJson(url, payload) {
  const options = { headers: { Accept: "application/json" } };
  if (payload !== undefined) {
    options.method = "POST";
    options.headers["Content-Type"] = "application/json";
    options.headers["X-CSRF-Token"] = document.querySelector("meta[name=csrf-token]").content;
    options.body = JSON.stringify(payload);
  }
  const response = await fetch(url, options);
  const data = await response.json();
  if (!response.ok) {
    const error = new Error("Request failed");
    Object.assign(error, data);
    error.errors = data.errors || ["Something went wrong."];
    throw error;
  }
  return data;
}

function debounce(callback, delay) {
  let timer;
  return (...args) => {
    clearTimeout(timer);
    timer = setTimeout(() => callback(...args), delay);
  };
}

// Builds an element; text is always set as text, never as HTML.
function element(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined) node.textContent = text;
  return node;
}
