"use strict";

// All amounts come from the server, so the screen and the saved bill always agree.
(() => {
  const urls = document.currentScript.dataset;
  const byId = (id) => document.getElementById(id);
  const form = byId("bill-form");
  const cart = []; // { product, input, batches, amount }
  let customerId = null;
  let nameConfirmed = false;
  let quoted = null; // last valid calculation, or null
  let latest = 0;

  const cartPayload = () => ({
    lines: cart.map((line) => ({ product_id: line.product.id, quantity: line.input.value })),
    discount: byId("discount").value,
    discount_type: byId("discount_type").value,
  });

  const setPrescription = (needed) => {
    byId("prescription").hidden = !needed;
    byId("doctor_name").required = needed;
    byId("prescription").querySelectorAll("input").forEach((input) => { input.disabled = !needed; });
  };

  const showQuote = (quote) => {
    quoted = quote;
    byId("save").disabled = !quote;
    byId("no-lines").hidden = cart.length > 0;
    for (const [id, key] of [["subtotal", "subtotal"], ["discount_total", "discount"], ["gst_total", "gst_total"], ["round_off", "round_off"], ["total", "total"]]) {
      byId(id).textContent = quote ? `₹${quote[key]}` : "–";
    }
    for (const line of cart) {
      const items = quote ? quote.items.filter((item) => item.product_id === line.product.id) : [];
      line.batches.replaceChildren(...items.map((item) =>
        element("div", "small", `${item.batch_no}, ${item.expiry_date}${items.length > 1 ? ` × ${item.quantity}` : ""}`)));
      const paise = items.reduce((sum, item) => sum + Math.round(Number(item.amount) * 100), 0);
      line.amount.textContent = quote ? `₹${(paise / 100).toFixed(2)}` : "–";
    }
    if (quote) setPrescription(quote.needs_prescription);
  };

  const refresh = async () => {
    const request = ++latest;
    showQuote(null);
    if (!cart.length) { showErrors(byId("errors"), []); setPrescription(false); return; }
    try {
      const quote = await requestJson(urls.quote, cartPayload());
      if (request !== latest) return;
      showErrors(byId("errors"), []);
      showQuote(quote);
    } catch (error) {
      if (request === latest) showErrors(byId("errors"), error.errors || ["The total could not be calculated."]);
    }
  };
  const refreshSoon = debounce(refresh, 200);
  const changed = () => { latest += 1; quoted = null; byId("save").disabled = true; refreshSoon(); };

  const addMedicine = (product) => {
    const existing = cart.find((line) => line.product.id === product.id);
    if (existing) {
      existing.input.value = Number(existing.input.value) + 1;
      existing.input.select();
      changed();
      return;
    }
    const row = byId("lines").insertRow();
    const name = row.insertCell();
    name.append(element("div", "", product.name), element("div", "small text-secondary", `${product.company} ${product.pack_size}`));
    const batches = row.insertCell();
    const rate = row.insertCell();
    rate.className = "num";
    rate.textContent = product.price ? `₹${product.price}` : "–";
    const input = element("input", "form-control form-control-sm");
    Object.assign(input, { type: "number", min: 1, step: 1, max: product.stock, value: 1, required: true, ariaLabel: "Quantity" });
    input.addEventListener("input", changed);
    // Enter returns to the search box instead of saving the bill.
    input.addEventListener("keydown", (event) => {
      if (event.key === "Enter") { event.preventDefault(); byId("search").focus(); }
    });
    row.insertCell().append(input);
    const amount = row.insertCell();
    amount.className = "num";
    const line = { product, input, batches, amount };
    const remove = element("button", "btn btn-sm btn-outline-danger", "Remove");
    remove.type = "button";
    remove.addEventListener("click", () => { cart.splice(cart.indexOf(line), 1); row.remove(); changed(); });
    row.insertCell().append(remove);
    cart.push(line);
    input.focus();
    input.select();
    changed();
  };

  createPicker({
    input: byId("search"), list: byId("results"), url: urls.medicines, onPick: addMedicine,
    describe: (item) => ({
      title: item.name + (item.schedule_type ? ` (Schedule ${item.schedule_type})` : ""),
      detail: `${item.company} ${item.pack_size} · ${item.price ? `₹${item.price}` : "no price yet"} · stock ${item.stock}`,
    }),
  });
  createPicker({
    input: byId("customer_search"), list: byId("customer_results"), url: urls.customers,
    describe: (item) => ({ title: item.name, detail: item.phone || "No phone" }),
    onPick: (item) => { customerId = item.id; byId("chosen").textContent = `Chosen: ${item.name} ${item.phone}`; },
  });

  const showCustomerType = () => {
    for (const type of ["existing", "new"]) {
      const visible = byId("customer_type").value === type;
      byId(type).hidden = !visible;
      byId(type).querySelectorAll("input").forEach((input) => { input.disabled = !visible; });
    }
  };
  byId("customer_type").addEventListener("change", showCustomerType);
  byId("new").addEventListener("input", () => { nameConfirmed = false; byId("save").textContent = "Save bill"; });
  byId("discount").addEventListener("input", changed);
  byId("discount_type").addEventListener("change", changed);

  const customerPayload = () => {
    const type = byId("customer_type").value;
    if (type === "walkin") return null;
    if (type === "existing") return { id: customerId };
    return {
      name: byId("customer_name").value, phone: byId("customer_phone").value,
      address: byId("customer_address").value, confirmed: nameConfirmed,
    };
  };

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (!quoted) return;
    if (byId("customer_type").value === "existing" && customerId === null) {
      showErrors(byId("errors"), ["Please choose a customer, or select Walk-in."]);
      return;
    }
    byId("save").disabled = true;
    try {
      const result = await requestJson(urls.save, {
        ...cartPayload(),
        request_token: form.dataset.token,
        expected_total: quoted.total,
        payment_mode: byId("payment_mode").value,
        bill_type: byId("bill_type").value,
        patient_no: byId("patient_no").value,
        doctor_name: byId("doctor_name").value,
        prescription_ref: byId("prescription_ref").value,
        customer: customerPayload(),
      });
      window.location = result.url;
    } catch (error) {
      if (error.needs_confirmation) {
        nameConfirmed = true;
        byId("save").textContent = "Save anyway";
      } else {
        await refresh();
      }
      showErrors(byId("errors"), error.errors || ["The bill could not be saved. Please try again."]);
      byId("save").disabled = !quoted;
    }
  });

  setPrescription(false);
  showCustomerType();
})();
