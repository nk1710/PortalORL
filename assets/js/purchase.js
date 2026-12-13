"use strict";

(() => {
  const { search, save } = document.currentScript.dataset;
  const byId = (id) => document.getElementById(id);
  const form = byId("purchase-form");
  const lines = byId("lines");
  const pinBox = form.querySelector(".pin-box");

  const updateTotal = () => {
    let total = 0;
    for (const row of lines.rows) {
      const amount = Number(row.fields.quantity.value) * Number(row.fields.purchase_price.value);
      row.amount.textContent = `₹${amount.toFixed(2)}`;
      total += amount;
    }
    byId("total").textContent = `₹${total.toFixed(2)}`;
    byId("no-lines").hidden = lines.rows.length > 0;
  };

  const addLine = (product) => {
    const row = lines.insertRow();
    row.productId = product.id;
    row.fields = {};
    const name = row.insertCell();
    name.append(element("div", "", product.name), element("div", "small text-secondary", product.company));
    const addField = (key, label, attributes) => {
      const input = element("input", "form-control form-control-sm");
      Object.assign(input, { required: true, ariaLabel: label }, attributes);
      row.insertCell().append(input);
      row.fields[key] = input;
    };
    addField("batch_no", "Batch number", { maxLength: Number(lines.dataset.maxBatch) });
    addField("expiry_date", "Expiry date", { type: "date", min: lines.dataset.today });
    addField("quantity", "Quantity", { type: "number", min: 1, step: 1, value: 1 });
    addField("purchase_price", "Purchase price", { type: "number", min: 0.01, step: 0.01, value: product.purchase_price });
    row.amount = row.insertCell();
    row.amount.className = "num";
    const remove = element("button", "btn btn-sm btn-outline-danger", "Remove");
    remove.type = "button";
    remove.addEventListener("click", () => { row.remove(); updateTotal(); });
    row.insertCell().append(remove);
    row.fields.batch_no.focus();
    updateTotal();
  };

  createPicker({
    input: byId("search"), list: byId("results"), url: search, onPick: addLine,
    describe: (item) => ({ title: item.name, detail: `${item.company} ${item.pack_size} · stock ${item.stock}` }),
  });
  lines.addEventListener("input", updateTotal);

  byId("update_prices").addEventListener("change", (event) => {
    pinBox.hidden = !event.target.checked;
    pinBox.querySelectorAll("input").forEach((input) => { input.required = event.target.checked; });
  });

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    byId("save").disabled = true;
    const payload = {
      supplier: byId("supplier").value,
      invoice_no: byId("invoice_no").value,
      purchase_date: byId("purchase_date").value,
      update_prices: byId("update_prices").checked,
      admin_pin: byId("admin_pin").value,
      reason: byId("reason").value,
      lines: [...lines.rows].map((row) => ({
        product_id: row.productId,
        ...Object.fromEntries(Object.entries(row.fields).map(([key, input]) => [key, input.value])),
      })),
    };
    try {
      window.location = (await requestJson(save, payload)).url;
    } catch (error) {
      showErrors(byId("errors"), error.errors || ["The purchase could not be saved."]);
      byId("save").disabled = false;
    }
  });
})();
