-- Customers, bills and bill items.

CREATE TABLE customers (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    name       TEXT NOT NULL COLLATE NOCASE,
    phone      TEXT UNIQUE,
    address    TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL
);
CREATE INDEX idx_customers_name ON customers (name);

-- customer_id is empty for anonymous walk-in customers.
-- subtotal is the sum of line amounts before discount. All amounts include GST,
-- and gst_total is the GST contained in total.
-- request_token stops a double click from saving the same bill twice.
CREATE TABLE bills (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    bill_no          TEXT NOT NULL UNIQUE,
    request_token    TEXT NOT NULL UNIQUE,
    customer_id      INTEGER REFERENCES customers (id),
    bill_date        TEXT NOT NULL,
    subtotal         INTEGER NOT NULL CHECK (subtotal >= 0),
    discount         INTEGER NOT NULL CHECK (discount BETWEEN 0 AND subtotal),
    gst_total        INTEGER NOT NULL CHECK (gst_total >= 0),
    total            INTEGER NOT NULL,
    payment_mode     TEXT NOT NULL CHECK (payment_mode IN ('CASH', 'UPI', 'CARD')),
    doctor_name      TEXT NOT NULL DEFAULT '',
    prescription_ref TEXT NOT NULL DEFAULT '',
    created_by       INTEGER NOT NULL REFERENCES users (id),
    CHECK (total = subtotal - discount)
);
CREATE INDEX idx_bills_date ON bills (bill_date);
CREATE INDEX idx_bills_customer ON bills (customer_id);

-- Names and prices are copied, so a saved bill never changes.
-- amount is what the customer pays for the line after its share of the discount.
-- purchase_price is the cost of the batch at the time of sale.
CREATE TABLE bill_items (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    bill_id        INTEGER NOT NULL REFERENCES bills (id),
    batch_id       INTEGER NOT NULL REFERENCES batches (id),
    product_name   TEXT NOT NULL,
    quantity       INTEGER NOT NULL CHECK (quantity > 0),
    mrp            INTEGER NOT NULL,
    rate           INTEGER NOT NULL,
    discount       INTEGER NOT NULL CHECK (discount >= 0),
    gst_rate       INTEGER NOT NULL,
    taxable_amount INTEGER NOT NULL,
    gst_amount     INTEGER NOT NULL,
    amount         INTEGER NOT NULL CHECK (amount >= 0),
    purchase_price INTEGER NOT NULL,
    CHECK (amount = quantity * rate - discount),
    CHECK (amount = taxable_amount + gst_amount)
);
CREATE INDEX idx_bill_items_bill ON bill_items (bill_id);
CREATE INDEX idx_bill_items_batch ON bill_items (batch_id);
