"use strict";

// Colours are related to the logo and checked for colour blindness and contrast.
(() => {
  const data = JSON.parse(document.getElementById("chart").dataset.values);
  const money = new Intl.NumberFormat("en-IN", { style: "currency", currency: "INR" });
  const series = (label, values, color) => ({
    label, data: values, backgroundColor: color, borderRadius: 4, maxBarThickness: 28,
    // Keeps the two bars of a period together when there are only a few periods.
    categoryPercentage: Math.min(0.8, 0.07 * data.labels.length),
    borderWidth: { left: 1, right: 1 }, borderColor: "#fff",
  });
  Chart.defaults.font.family = '"Segoe UI", system-ui, sans-serif';
  Chart.defaults.color = "#5a637a";
  new Chart(document.getElementById("chart"), {
    type: "bar",
    data: {
      labels: data.labels,
      datasets: [series("Net sales", data.net_sales, "#0091a5"), series("Profit", data.profit, "#3f3bb0")],
    },
    options: {
      maintainAspectRatio: false,
      animation: false,
      interaction: { mode: "index", intersect: false },
      plugins: {
        legend: { align: "start", labels: { boxWidth: 12, boxHeight: 12 } },
        tooltip: { callbacks: { label: (item) => `${item.dataset.label}: ${money.format(item.raw)}` } },
      },
      scales: {
        x: { grid: { display: false } },
        y: { beginAtZero: true, border: { display: false }, grid: { color: "#e8ebf1" }, ticks: { maxTicksLimit: 6 } },
      },
    },
  });
})();
