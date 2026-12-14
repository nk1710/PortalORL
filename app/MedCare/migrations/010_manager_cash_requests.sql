-- The role MANAGER, requests to correct bills, cancelled bills, expenses and cash taken to the bank.

-- SQLite cannot change a CHECK, so the table is rebuilt.
CREATE TABLE users_new (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    username      TEXT NOT NULL UNIQUE COLLATE NOCASE,
    password_hash TEXT NOT NULL,
    role          TEXT NOT NULL CHECK (role IN ('STAFF', 'MANAGER', 'ADMIN')),
    active        INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    created_at    TEXT NOT NULL
);
INSERT INTO users_new (id, username, password_hash, role, active, created_at)
SELECT id, username, password_hash, role, active, created_at FROM users;
DROP TABLE users;
ALTER TABLE users_new RENAME TO users;

-- A cancelled bill keeps its number. Its items are recorded as returned, so stock and reports are right.
ALTER TABLE bills ADD COLUMN cancelled_at TEXT;
-- How the money of cash_refund was given back.
ALTER TABLE returns ADD COLUMN refund_mode TEXT NOT NULL DEFAULT 'CASH'
    CHECK (refund_mode IN ('CASH', 'UPI', 'CARD'));
ALTER TABLE returns ADD COLUMN is_cancel INTEGER NOT NULL DEFAULT 0 CHECK (is_cancel IN (0, 1));

-- data is JSON: the changed details, or the returned quantities.
CREATE TABLE bill_requests (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    bill_id     INTEGER NOT NULL REFERENCES bills (id),
    kind        TEXT NOT NULL CHECK (kind IN ('DETAILS', 'RETURN', 'CANCEL')),
    data        TEXT NOT NULL,
    reason      TEXT NOT NULL,
    status      TEXT NOT NULL CHECK (status IN ('PENDING', 'APPROVED', 'REJECTED')),
    created_at  TEXT NOT NULL,
    created_by  INTEGER NOT NULL REFERENCES users (id),
    decided_at  TEXT,
    decided_by  INTEGER REFERENCES users (id),
    answer      TEXT NOT NULL DEFAULT ''
);
CREATE INDEX idx_bill_requests_bill ON bill_requests (bill_id);
CREATE UNIQUE INDEX idx_bill_requests_pending ON bill_requests (bill_id) WHERE status = 'PENDING';

-- proof is the name of an uploaded file. Wrong entries are cancelled, never deleted.
CREATE TABLE expenses (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    entry_date    TEXT NOT NULL,
    category      TEXT NOT NULL,
    description   TEXT NOT NULL,
    paid_to       TEXT NOT NULL DEFAULT '',
    payment_mode  TEXT NOT NULL CHECK (payment_mode IN ('CASH', 'UPI', 'CARD')),
    amount        INTEGER NOT NULL CHECK (amount > 0),
    proof         TEXT NOT NULL DEFAULT '',
    created_at    TEXT NOT NULL,
    created_by    INTEGER NOT NULL REFERENCES users (id),
    cancelled_at  TEXT,
    cancelled_by  INTEGER REFERENCES users (id),
    cancel_reason TEXT NOT NULL DEFAULT ''
);
CREATE INDEX idx_expenses_date ON expenses (entry_date);

CREATE TABLE bank_deposits (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    entry_date    TEXT NOT NULL,
    bank          TEXT NOT NULL DEFAULT '',
    reference     TEXT NOT NULL DEFAULT '',
    amount        INTEGER NOT NULL CHECK (amount > 0),
    proof         TEXT NOT NULL DEFAULT '',
    created_at    TEXT NOT NULL,
    created_by    INTEGER NOT NULL REFERENCES users (id),
    cancelled_at  TEXT,
    cancelled_by  INTEGER REFERENCES users (id),
    cancel_reason TEXT NOT NULL DEFAULT ''
);
CREATE INDEX idx_bank_deposits_date ON bank_deposits (entry_date);

CREATE INDEX idx_payments_created ON payments (created_at);

-- Money that came in (positive) and was given back (negative), each on the day it happened.
CREATE VIEW money_lines AS
SELECT created_at AS happened_at, bill_id, payment_mode, amount, created_by FROM payments
UNION ALL
SELECT created_at, bill_id, refund_mode, -cash_refund, created_by FROM returns WHERE cash_refund > 0;
