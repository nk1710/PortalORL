-- Advances on the salary. They are deducted from the payslips from from_month on: "monthly" of each, or without it all at once.
CREATE TABLE advances (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    employee_id INTEGER NOT NULL REFERENCES employees (id),
    day         TEXT NOT NULL,
    amount      INTEGER NOT NULL CHECK (amount > 0),
    monthly     INTEGER CHECK (monthly > 0),
    from_month  TEXT NOT NULL,
    reason      TEXT NOT NULL,
    username    TEXT NOT NULL,
    created_at  TEXT NOT NULL
);
CREATE INDEX idx_advances ON advances (employee_id);

-- What a payslip deducts for advances, and the amount that an admin has entered for this month instead of the usual one.
ALTER TABLE payslips ADD COLUMN advance INTEGER NOT NULL DEFAULT 0;
ALTER TABLE payslips ADD COLUMN advance_manual INTEGER CHECK (advance_manual >= 0);
