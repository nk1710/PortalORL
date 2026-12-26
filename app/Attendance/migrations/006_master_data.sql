-- Master data and documents of the employees, and numbers of a month that an admin enters by hand.

-- The other columns of the master data sheet of the hospital. Its "Unit" is the branch and its "DOL" is left_on.
ALTER TABLE employees ADD COLUMN gender TEXT NOT NULL DEFAULT '';
ALTER TABLE employees ADD COLUMN born_on TEXT;
ALTER TABLE employees ADD COLUMN email TEXT NOT NULL DEFAULT '';
ALTER TABLE employees ADD COLUMN father_name TEXT NOT NULL DEFAULT '';
ALTER TABLE employees ADD COLUMN spouse_name TEXT NOT NULL DEFAULT '';
ALTER TABLE employees ADD COLUMN pan TEXT NOT NULL DEFAULT '';
ALTER TABLE employees ADD COLUMN aadhaar TEXT NOT NULL DEFAULT '';
ALTER TABLE employees ADD COLUMN permanent_address TEXT NOT NULL DEFAULT '';
ALTER TABLE employees ADD COLUMN permanent_pin TEXT NOT NULL DEFAULT '';
ALTER TABLE employees ADD COLUMN current_address TEXT NOT NULL DEFAULT '';
ALTER TABLE employees ADD COLUMN current_pin TEXT NOT NULL DEFAULT '';
ALTER TABLE employees ADD COLUMN bank_name TEXT NOT NULL DEFAULT '';
ALTER TABLE employees ADD COLUMN payroll_status TEXT NOT NULL DEFAULT '';
ALTER TABLE employees ADD COLUMN assets TEXT NOT NULL DEFAULT '';
ALTER TABLE employees ADD COLUMN remarks TEXT NOT NULL DEFAULT '';

-- How many days off somebody has in a week.
ALTER TABLE employees ADD COLUMN weekly_offs INTEGER NOT NULL DEFAULT 1 CHECK (weekly_offs BETWEEN 0 AND 6);

-- The files are in the folder attendance/documents of the data, each with a random name.
CREATE TABLE documents (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    employee_id INTEGER NOT NULL REFERENCES employees (id),
    kind        TEXT NOT NULL,
    note        TEXT NOT NULL DEFAULT '',
    file        TEXT NOT NULL UNIQUE,
    size        INTEGER NOT NULL,
    username    TEXT NOT NULL,
    created_at  TEXT NOT NULL
);
CREATE INDEX idx_documents ON documents (employee_id);

-- Numbers of one month, in halves. NULL means that nobody has entered one.
-- days_off: days off of the month, instead of those that follow from the attendance.
-- undated_leave: paid leave that is not in the approved requests, because only the number is known.
-- leave_balance: leave that somebody has in this month, with the leave added in it, before any is taken.
CREATE TABLE month_numbers (
    employee_id   INTEGER NOT NULL REFERENCES employees (id),
    month         TEXT NOT NULL,
    days_off      INTEGER,
    undated_leave INTEGER,
    leave_balance INTEGER,
    PRIMARY KEY (employee_id, month)
);

-- The last entry of the audit log that a calculation has seen. Later ones can mean that the salary is out of date.
ALTER TABLE pay_months ADD COLUMN calculated_after INTEGER NOT NULL DEFAULT 0;

-- Every day with a punch is a full day now, as in the salary sheet of the hospital. An admin who has changed the
-- shares of the shift wants the time to count, so there it stays that way.
INSERT INTO settings (key, value) SELECT 'count_days', 'TIME'
    WHERE EXISTS (SELECT 1 FROM settings WHERE key IN ('full_day_percent', 'half_day_percent'));

-- The opening balances are in the new table now. The old columns stay, but nothing reads them any more.
INSERT INTO month_numbers (employee_id, month, leave_balance)
    SELECT id, leave_opening_month, leave_opening FROM employees
    WHERE leave_opening IS NOT NULL AND leave_opening_month IS NOT NULL;

-- Days off and paid leave of the salary sheets that were imported so far, from texts such as {"off":8,"leave":4}.
INSERT INTO month_numbers (employee_id, month, days_off)
    SELECT employee_id, month, CAST(substr(sheet, instr(sheet, '"off":') + 6, 6) AS INTEGER) FROM payslips
    WHERE instr(sheet, '"off":') > 0
    ON CONFLICT (employee_id, month) DO UPDATE SET days_off = excluded.days_off;
INSERT INTO month_numbers (employee_id, month, undated_leave)
    SELECT employee_id, month, halves FROM (
        SELECT p.employee_id, p.month, CAST(substr(p.sheet, instr(p.sheet, '"leave":') + 8, 6) AS INTEGER)
            - COALESCE((SELECT SUM(d.halves) FROM leave_days d JOIN leave_requests r ON r.id = d.request_id
                WHERE d.employee_id = p.employee_id AND substr(d.day, 1, 7) = p.month
                AND r.kind = 'PAID' AND r.status = 'APPROVED'), 0) AS halves
        FROM payslips p WHERE instr(p.sheet, '"leave":') > 0) AS sheets
    WHERE halves > 0
    ON CONFLICT (employee_id, month) DO UPDATE SET undated_leave = excluded.undated_leave;
