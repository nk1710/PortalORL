"use strict";

// The list of usual shifts shows only those of the chosen department, and a new department needs a name.
document.querySelectorAll("select[data-department]").forEach((department) => {
  const shift = document.getElementById("shift_id");
  const name = document.getElementById("new_department");
  const update = () => {
    name.required = department.value === "new";
    name.hidden = !name.required;
    shift.querySelectorAll("option[data-department]").forEach((option) => {
      const fits = option.dataset.department === department.value;
      option.hidden = option.disabled = !fits;
      if (!fits && option.selected) shift.value = "0";
    });
  };
  department.addEventListener("change", update);
  update();
});

// What is left of the leave follows while somebody types. An empty field counts as its grey number.
document.querySelectorAll("tr[data-leave]").forEach((row) => {
  const [has, taken] = row.querySelectorAll("input");
  const number = (input) => parseFloat((input.value.trim() || input.placeholder).replace(",", "."));
  row.addEventListener("input", () => {
    const left = number(has) - number(taken);
    row.querySelector("[data-left]").textContent = Number.isFinite(left) ? String(left) : "–";
  });
});

// The times are needed only when the times are corrected, and the hours per day only for part time.
document.querySelectorAll("[data-only]").forEach((input) => {
  const status = input.form.querySelector(`[name=${input.dataset.of || "status"}]`);
  const update = () => {
    const isNeeded = status.value === input.dataset.only;
    input.disabled = !isNeeded;
    input.required = isNeeded;
  };
  status.addEventListener("change", update);
  update();
});

// A box such as "PF for all" ticks or unticks the boxes of everybody in the same form.
for (const all of document.querySelectorAll("[data-tick-all]")) {
  const boxes = [...all.form.elements].filter((box) => box.name === all.dataset.tickAll);
  const show = () => {
    const ticked = boxes.filter((box) => box.checked).length;
    all.checked = ticked === boxes.length;
    all.indeterminate = ticked > 0 && ticked < boxes.length;
  };
  all.addEventListener("change", () => boxes.forEach((box) => { box.checked = all.checked; }));
  boxes.forEach((box) => box.addEventListener("change", show));
  show();
}

// Marking the attendance: read the location when a button is pressed, then send the form.
document.querySelectorAll("form[data-punch]").forEach((form) => {
  const buttons = [...form.querySelectorAll("button[value]")];
  const message = form.querySelector("[data-punch-message]");
  const say = (text, isError = false) => {
    message.textContent = text;
    message.classList.toggle("text-danger", isError);
  };
  const goodAccuracy = 30; // metres; a better location is not waited for
  const longestWait = 12000;
  let isBusy = false;
  const locate = () => new Promise((resolve, reject) => {
    let best = null;
    let watch = null;
    const end = (error) => {
      navigator.geolocation.clearWatch(watch);
      clearTimeout(timer);
      if (best) resolve(best); else reject(error);
    };
    const timer = setTimeout(() => end({ code: 3 }), longestWait);
    watch = navigator.geolocation.watchPosition((position) => {
      if (!best || position.coords.accuracy < best.accuracy) best = position.coords;
      if (best.accuracy <= goodAccuracy) end();
    }, (error) => { if (error.code === 1) end(error); }, { enableHighAccuracy: true, maximumAge: 0, timeout: longestWait });
  });
  buttons.forEach((button) => button.addEventListener("click", async () => {
    if (isBusy) return;
    if (!window.isSecureContext || !navigator.geolocation) {
      say("This browser gives no location here. Please open the website with https:// in Chrome or Safari.", true);
      return;
    }
    isBusy = true;
    buttons.forEach((other) => { other.disabled = true; });
    say("Reading your location. This can take a few seconds …");
    try {
      const place = await locate();
      form.elements.kind.value = button.value;
      for (const key of ["latitude", "longitude", "accuracy"]) form.elements[key].value = String(place[key]);
      say("Saving …");
      form.submit();
    } catch (error) {
      say(error.code === 1
        ? "The location is blocked. Please allow the location for this website in the settings of the browser, and try again."
        : "No location was found. Please switch on the location (GPS) of the phone and try again.", true);
      isBusy = false;
      buttons.forEach((other) => { other.disabled = false; });
    }
  }));
  // The page can come back from the browser's memory with the buttons still off.
  window.addEventListener("pageshow", (event) => { if (event.persisted) window.location.reload(); });
});
