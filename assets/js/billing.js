"use strict";

// All amounts come from the server, so the screen and the saved bill always agree.
(() => {
  const urls = document.currentScript.dataset;
  const byId = (id) => document.getElementById(id);
  const form = byId("bill-form");
  const cart = []; // { product, strips, tablets, units, unitsTouched, tabletRate, batches, amount }
  let customerId = null;
  let nameConfirmed = false;
  let quoted = null; // last valid calculation, or null
  let latest = 0;

  const cartPayload = () => ({
    lines: cart.map((line) => {
      const payload = { product_id: line.product.id, quantity: line.strips.value, loose: line.tablets.value };
      // A suggested number counts only once it is used or the user has typed it.
      if (line.units && (line.unitsTouched || Number(line.tablets.value) > 0)) payload.units_per_pack = line.units.value;
      return payload;
    }),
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
        element("div", "small", `${item.batch_no}, ${item.expiry_date}${items.length > 1 || item.is_loose ? ` × ${item.quantity}${item.is_loose ? " loose" : ""}` : ""}`)));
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

  const stockText = (packs, loose) => (loose ? (packs ? `${packs} + ${loose} loose` : `${loose} loose`) : `${packs}`);

  /** The number of tablets in a strip: saved, or what the user filled in, or null. */
  const unitsOf = (line) => line.product.units_per_pack || (line.units ? Number(line.units.value) || null : null);

  const showUnits = (line) => {
    const units = unitsOf(line);
    const price = Number(line.product.price);
    line.tabletRate.textContent = units > 1 && price ? `₹${(price / units).toFixed(2)} / tablet` : "";
    // Without the number the box stays open, so that the server can ask for it.
    line.tablets.disabled = units === 1;
    if (units === 1) line.tablets.value = "";
    if (line.units) line.units.classList.toggle("is-missing", !units);
  };

  const quantityInput = (label, name, value) => {
    const input = element("input", "form-control form-control-sm");
    Object.assign(input, { type: "number", min: 0, step: 1, value, placeholder: "0", ariaLabel: `${label} of ${name}` });
    input.addEventListener("input", changed);
    // Enter returns to the search box instead of saving the bill.
    input.addEventListener("keydown", (event) => {
      if (event.key === "Enter") { event.preventDefault(); byId("search").focus(); }
    });
    const box = element("label", "quantity-input");
    box.append(element("span", "small text-secondary", label), input);
    return [box, input];
  };

  const addMedicine = (product, copied = null) => {
    const existing = cart.find((line) => line.product.id === product.id);
    if (existing) {
      existing.strips.value = Number(existing.strips.value) + 1;
      existing.strips.select();
      changed();
      return;
    }
    const row = byId("lines").insertRow();
    const name = row.insertCell();
    name.append(element("div", "", product.name), element("div", "small text-secondary", `${product.company} ${product.pack_size}`));
    let units = null;
    if (product.units_per_pack) {
      name.append(element("div", "small", product.units_per_pack === 1 ? "Whole pack only" : `1 strip = ${product.units_per_pack} tablets`));
    } else {
      units = element("input", "form-control form-control-sm");
      Object.assign(units, { type: "number", min: 1, max: 1000, step: 1, value: product.units_guess || "", ariaLabel: `Tablets in 1 strip of ${product.name}` });
      const question = element("label", "pack-question small");
      question.append(element("span", "", "Tablets in 1 strip?"), units);
      name.append(question, element("div", "small text-secondary", "Please check on the strip. Syrup or injection: 1"));
    }
    const batches = row.insertCell();
    const rate = row.insertCell();
    rate.className = "num";
    const tabletRate = element("div", "small text-secondary");
    rate.append(element("div", "", product.price ? `₹${product.price}` : "–"), tabletRate);
    // With only loose tablets left, a strip cannot be sold.
    const [stripsBox, strips] = quantityInput("Strips", product.name, copied ? copied.strips : product.stock > 0 || !product.stock_loose ? 1 : 0);
    const [tabletsBox, tablets] = quantityInput("Tablets", product.name, copied && copied.tablets ? copied.tablets : "");
    strips.max = product.stock;
    row.insertCell().append(stripsBox, tabletsBox);
    const amount = row.insertCell();
    amount.className = "num";
    const line = { product, strips, tablets, units, unitsTouched: false, tabletRate, batches, amount };
    if (units) {
      units.addEventListener("input", () => { line.unitsTouched = true; showUnits(line); changed(); });
      units.addEventListener("keydown", (event) => {
        if (event.key === "Enter") { event.preventDefault(); tablets.focus(); }
      });
    }
    showUnits(line);
    const remove = element("button", "btn btn-sm btn-outline-danger", "Remove");
    remove.type = "button";
    remove.addEventListener("click", () => { cart.splice(cart.indexOf(line), 1); row.remove(); changed(); });
    row.insertCell().append(remove);
    cart.push(line);
    if (!copied) {
      strips.focus();
      strips.select();
    }
    changed();
  };

  createPicker({
    input: byId("search"), list: byId("results"), url: urls.medicines, onPick: (product) => addMedicine(product),
    describe: (item) => ({
      title: item.name + (item.schedule_type ? ` (Schedule ${item.schedule_type})` : ""),
      detail: `${item.company} ${item.pack_size} · ${item.price ? `₹${item.price}` : "no price yet"} · stock ${stockText(item.stock, item.stock_loose)}`,
    }),
  });
  createPicker({
    input: byId("customer_search"), list: byId("customer_results"), url: urls.customers,
    describe: (item) => ({ title: item.name, detail: item.phone || "No phone" }),
    onPick: (item) => chooseCustomer(item),
  });
  const chooseCustomer = (item) => {
    customerId = item.id;
    byId("chosen").textContent = `Chosen: ${item.name} ${item.phone || ""}`;
  };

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

  // The sale of another day needs a reason.
  const isOtherDate = () => byId("bill_date").value !== byId("bill_date").defaultValue;
  byId("bill_date").addEventListener("input", () => {
    byId("other_date").hidden = !isOtherDate();
    byId("date_reason").disabled = !isOtherDate();
  });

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
        bill_date: isOtherDate() ? byId("bill_date").value : "",
        date_reason: byId("date_reason").value,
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
  // The corrected bill starts with everything of the cancelled one.
  if (form.dataset.copy) {
    const copy = JSON.parse(form.dataset.copy);
    for (const [id, value] of Object.entries(copy.fields)) byId(id).value = value;
    if (copy.customer) {
      byId("customer_type").value = "existing";
      chooseCustomer(copy.customer);
    }
    for (const line of copy.lines) addMedicine(line.product, line);
  }
  showCustomerType();
})();
