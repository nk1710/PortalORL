"use strict";

// Shows the first value of the chosen column beside every field.
(() => {
  const table = document.getElementById("mapping");
  const firstRow = JSON.parse(table.dataset.firstRow);
  table.querySelectorAll("select").forEach((select) => {
    const show = () => {
      select.closest("tr").lastElementChild.textContent = select.value === "" ? "" : firstRow[Number(select.value)] || "";
    };
    select.addEventListener("change", show);
    show();
  });
})();
