"use strict";

// Asks for news every half minute and shows it in a corner until the user has seen it.
(() => {
  const box = document.getElementById("alerts");
  const pending = document.getElementById("pending");
  const title = document.title;
  const EVERY = 30000;

  const show = (news) => {
    box.hidden = news.items.length === 0;
    document.title = news.count ? `(${news.count}) ${title}` : title;
    if (box.hidden) return;
    const head = element("div", "alerts-head");
    const button = element("button", "btn btn-sm btn-primary", "OK, seen");
    button.type = "button";
    button.addEventListener("click", async () => {
      box.hidden = true;
      document.title = title;
      await requestJson(`${box.dataset.url}/seen`, { seen: news.seen }).catch(() => {});
    });
    head.append(element("strong", "", news.count === 1 ? "1 new message" : `${news.count} new messages`), button);
    box.replaceChildren(head, ...news.items.map((item) => {
      const entry = element("div", "alert-item");
      const heading = element(item.url ? "a" : "span", "fw-semibold", item.title);
      if (item.url) heading.href = item.url;
      entry.append(heading, element("div", "small text-secondary", item.who), element("div", "", item.text));
      if (item.reason) entry.append(element("div", "", `Reason: ${item.reason}`));
      return entry;
    }));
    if (news.count > news.items.length) {
      box.append(element("div", "alert-item text-secondary", `and ${news.count - news.items.length} more`));
    }
  };

  const ask = async () => {
    if (document.hidden) return;
    try {
      const news = await requestJson(box.dataset.url);
      show(news);
      pending.textContent = news.pending;
      pending.hidden = !news.pending;
    } catch {
      // No connection, or logged out. The next page or the next try shows it.
    }
  };
  ask();
  setInterval(ask, EVERY);
  document.addEventListener("visibilitychange", ask);
})();
