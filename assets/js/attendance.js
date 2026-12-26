"use strict";

// The list of usual shifts shows only those of the chosen department.
document.querySelectorAll("select[data-department]").forEach((department) => {
  const shift = document.getElementById("shift_id");
  const update = () => {
    shift.querySelectorAll("option[data-department]").forEach((option) => {
      const fits = option.dataset.department === department.value;
      option.hidden = option.disabled = !fits;
      if (!fits && option.selected) shift.value = "0";
    });
  };
  department.addEventListener("change", update);
  update();
});

// The times are needed only when the times are corrected.
document.querySelectorAll("[data-only]").forEach((input) => {
  const status = input.form.querySelector("[name=status]");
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
