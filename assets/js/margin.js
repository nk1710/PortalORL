"use strict";

// Shows the margin while prices are typed, and checks the selling price.
(() => {
  const [mrp, cost, selling] = ["mrp", "purchase_price", "selling_price"].map((id) => document.getElementById(id));
  const output = document.getElementById("margin");
  const update = () => {
    selling.setCustomValidity(mrp.value && Number(selling.value) > Number(mrp.value)
      ? "Selling price must not be higher than MRP." : "");
    const price = selling.value || mrp.value;
    const amount = Number(price) - Number(cost.value);
    output.textContent = price && Number(cost.value) > 0
      ? `Margin: ₹${amount.toFixed(2)} (${(amount / Number(cost.value) * 100).toFixed(2)}%)` : "";
  };
  [mrp, cost, selling].forEach((input) => input.addEventListener("input", update));
  update();
})();
