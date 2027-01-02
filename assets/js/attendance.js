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

// Marking the attendance: take a selfie, read the location at the same time, then send both.
document.querySelectorAll("form[data-punch]").forEach((form) => {
  const buttons = [...form.querySelectorAll(".punch-buttons button")];
  const message = form.querySelector("[data-punch-message]");
  const camera = form.querySelector("[data-punch-camera]");
  const [video, canvas, file] = ["video", "canvas", "input[type=file]"].map((name) => camera.querySelector(name));
  const take = camera.querySelector("[data-punch-take]");
  const cancel = camera.querySelector("[data-punch-cancel]");
  const goodAccuracy = 30; // metres; a better location is not waited for
  const longestWait = 12000;
  const photoWidth = 480;
  let stream = null;
  let place = null; // the promise of the location
  let attempt = 0; // what belongs to a cancelled attempt is ignored
  const say = (text, isError = false) => {
    message.textContent = text;
    message.classList.toggle("text-danger", isError);
  };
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
  const stopCamera = () => {
    stream?.getTracks().forEach((track) => track.stop());
    stream = video.srcObject = null;
  };
  const reset = () => {
    attempt++;
    stopCamera();
    camera.hidden = true;
    file.value = "";
    buttons.forEach((button) => { button.disabled = false; });
  };
  const fail = (text) => { reset(); say(text, true); };

  const start = async (kind) => {
    if (!window.isSecureContext || !navigator.geolocation) {
      say("This browser gives no location here. Please open the website with https:// in Chrome or Safari.", true);
      return;
    }
    const current = ++attempt;
    form.elements.kind.value = kind;
    buttons.forEach((button) => { button.disabled = true; });
    place = locate();
    place.catch(() => {}); // it is handled after the selfie
    camera.hidden = false;
    canvas.hidden = true;
    video.hidden = false;
    take.disabled = true;
    say("Starting the camera …");
    try {
      const opened = await navigator.mediaDevices.getUserMedia({ audio: false, video: { facingMode: "user", width: { ideal: 640 } } });
      if (current !== attempt) {
        opened.getTracks().forEach((track) => track.stop());
        return;
      }
      stream = video.srcObject = opened;
      await video.play();
      say("Look into the camera and press the button.");
    } catch {
      if (current !== attempt) return;
      // Some browsers open the camera only as an app of its own.
      stopCamera();
      video.hidden = true;
      say("Press the button to open the camera, and take a photo of your face.");
    }
    take.disabled = false;
  };

  /** Draws the picture in a small size and sends it with the location. */
  const send = async (source, width, height) => {
    const current = attempt;
    take.disabled = true;
    canvas.width = Math.min(photoWidth, width);
    canvas.height = Math.round(canvas.width * height / width);
    canvas.getContext("2d").drawImage(source, 0, 0, canvas.width, canvas.height);
    video.hidden = true;
    canvas.hidden = false;
    stopCamera();
    say("Reading your location. This can take a few seconds …");
    let coords;
    try {
      coords = await place;
    } catch (error) {
      if (current !== attempt) return;
      fail(error.code === 1
        ? "The location is blocked. Please allow the location for this website in the settings of the browser, and try again."
        : "No location was found. Please switch on the location (GPS) of the phone and try again.");
      return;
    }
    const photo = await new Promise((resolve) => { canvas.toBlob(resolve, "image/jpeg", 0.75); });
    if (current !== attempt) return;
    for (const key of ["latitude", "longitude", "accuracy"]) form.elements[key].value = String(coords[key]);
    const data = new FormData(form);
    data.append("selfie", photo, "selfie.jpg");
    cancel.disabled = true;
    say("Saving …");
    try {
      const answer = await fetch(window.location.pathname, { method: "POST", body: data, redirect: "manual" });
      // The server always answers with a redirect to this page, which then shows the result.
      if (answer.type !== "opaqueredirect") throw new Error(String(answer.status));
      window.location.reload();
    } catch {
      cancel.disabled = false;
      fail("It could not be saved. Please check your internet, load this page again and look below whether it is in the list.");
    }
  };

  buttons.forEach((button) => button.addEventListener("click", () => start(button.value)));
  cancel.addEventListener("click", () => { reset(); say("Nothing was saved."); });
  take.addEventListener("click", () => {
    if (stream) send(video, video.videoWidth, video.videoHeight); else file.click();
  });
  file.addEventListener("change", () => {
    if (!file.files.length) return;
    const image = new Image();
    image.onload = () => send(image, image.naturalWidth, image.naturalHeight);
    image.onerror = () => say("This photo could not be read. Please try again.", true);
    const reader = new FileReader();
    reader.onload = () => { image.src = reader.result; };
    reader.readAsDataURL(file.files[0]);
  });
  // The page can come back from the browser's memory with the buttons still off.
  window.addEventListener("pageshow", (event) => { if (event.persisted) window.location.reload(); });
  window.addEventListener("pagehide", stopCamera);
});

// One supervisor for everybody, or for a department. Nobody becomes the own supervisor.
document.querySelectorAll("[data-fill-button]").forEach((button) => button.addEventListener("click", () => {
  const supervisor = button.form.querySelector("[data-fill-supervisor]").value;
  const department = button.form.querySelector("#fill_department").value;
  if (!supervisor) return;
  button.form.querySelectorAll("tr[data-department]").forEach((row) => {
    const list = row.querySelector("select");
    const isPossible = [...list.options].some((option) => option.value === supervisor);
    if (isPossible && (!department || row.dataset.department === department)) list.value = supervisor;
  });
}));
