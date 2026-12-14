-- Attendance, leave and salary. Times are "2026-12-31 20:05", days "2026-12-31", months "2026-12".
-- Money is in paise, rates in hundredths of a percent, and days of leave or pay in halves (1 day = 2).

CREATE TABLE admins (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    username      TEXT NOT NULL UNIQUE COLLATE NOCASE,
    password_hash TEXT NOT NULL,
    active        INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    created_at    TEXT NOT NULL
);

CREATE TABLE settings (
    key   TEXT PRIMARY KEY,
    value TEXT NOT NULL
);

CREATE TABLE departments (
    id   INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE COLLATE NOCASE
);

-- A shift that ends before or when it starts ends on the next day.
CREATE TABLE shifts (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    department_id INTEGER NOT NULL REFERENCES departments (id),
    name          TEXT NOT NULL,
    starts_at     TEXT NOT NULL,
    ends_at       TEXT NOT NULL,
    active        INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1))
);

-- week_off: 0 is Sunday, 6 is Saturday, 7 is any one day of the week.
-- shift_id: the usual shift, or NULL to choose the shift by the time of the first punch.
CREATE TABLE employees (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    code            TEXT NOT NULL UNIQUE COLLATE NOCASE,
    device_code     TEXT NOT NULL DEFAULT '',
    name            TEXT NOT NULL,
    branch          TEXT NOT NULL,
    department_id   INTEGER NOT NULL REFERENCES departments (id),
    designation     TEXT NOT NULL DEFAULT '',
    shift_id        INTEGER REFERENCES shifts (id),
    week_off        INTEGER NOT NULL DEFAULT 7 CHECK (week_off BETWEEN 0 AND 7),
    joined_on       TEXT NOT NULL,
    left_on         TEXT,
    phone           TEXT NOT NULL DEFAULT '',
    has_pf          INTEGER NOT NULL DEFAULT 1 CHECK (has_pf IN (0, 1)),
    has_esi         INTEGER NOT NULL DEFAULT 1 CHECK (has_esi IN (0, 1)),
    uan             TEXT NOT NULL DEFAULT '',
    esi_no          TEXT NOT NULL DEFAULT '',
    bank_account    TEXT NOT NULL DEFAULT '',
    bank_ifsc       TEXT NOT NULL DEFAULT '',
    leave_opening   INTEGER,
    leave_opening_month TEXT,
    password_hash   TEXT,
    must_change_password INTEGER NOT NULL DEFAULT 1 CHECK (must_change_password IN (0, 1)),
    login_active    INTEGER NOT NULL DEFAULT 1 CHECK (login_active IN (0, 1)),
    created_at      TEXT NOT NULL
);
CREATE UNIQUE INDEX idx_employee_device ON employees (device_code COLLATE NOCASE) WHERE device_code <> '';

-- Every salary is valid from its month until the next one.
CREATE TABLE salaries (
    employee_id INTEGER NOT NULL REFERENCES employees (id),
    from_month  TEXT NOT NULL,
    gross       INTEGER NOT NULL CHECK (gross > 0),
    basic       INTEGER NOT NULL CHECK (basic > 0 AND basic <= gross),
    PRIMARY KEY (employee_id, from_month)
);

CREATE TABLE punch_imports (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    file_name  TEXT NOT NULL,
    username   TEXT NOT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE punches (
    employee_id INTEGER NOT NULL REFERENCES employees (id),
    at          TEXT NOT NULL,
    import_id   INTEGER NOT NULL REFERENCES punch_imports (id),
    PRIMARY KEY (employee_id, at)
);
CREATE INDEX idx_punches_at ON punches (at);
CREATE INDEX idx_punches_import ON punches (import_id);

-- The planned shift of one day, or NULL for a day off.
CREATE TABLE roster (
    employee_id INTEGER NOT NULL REFERENCES employees (id),
    day         TEXT NOT NULL,
    shift_id    INTEGER REFERENCES shifts (id),
    PRIMARY KEY (employee_id, day)
);

-- What an admin has entered or approved for a day. It replaces the punches of that day.
CREATE TABLE corrections (
    employee_id INTEGER NOT NULL REFERENCES employees (id),
    day         TEXT NOT NULL,
    status      TEXT NOT NULL CHECK (status IN ('TIMES', 'P', 'HD', 'A', 'WO')),
    in_time     TEXT,
    out_time    TEXT,
    reason      TEXT NOT NULL,
    username    TEXT NOT NULL,
    created_at  TEXT NOT NULL,
    PRIMARY KEY (employee_id, day),
    CHECK (status <> 'TIMES' OR (in_time IS NOT NULL AND out_time IS NOT NULL))
);

CREATE TABLE regularizations (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    employee_id INTEGER NOT NULL REFERENCES employees (id),
    day         TEXT NOT NULL,
    in_time     TEXT NOT NULL,
    out_time    TEXT NOT NULL,
    reason      TEXT NOT NULL,
    status      TEXT NOT NULL DEFAULT 'PENDING' CHECK (status IN ('PENDING', 'APPROVED', 'REJECTED', 'CANCELLED')),
    decided_by  TEXT NOT NULL DEFAULT '',
    note        TEXT NOT NULL DEFAULT '',
    decided_at  TEXT,
    created_at  TEXT NOT NULL
);
CREATE INDEX idx_regularizations ON regularizations (employee_id, day);

CREATE TABLE leave_requests (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    employee_id INTEGER NOT NULL REFERENCES employees (id),
    kind        TEXT NOT NULL CHECK (kind IN ('PAID', 'UNPAID')),
    from_day    TEXT NOT NULL,
    to_day      TEXT NOT NULL,
    half_day    INTEGER NOT NULL DEFAULT 0 CHECK (half_day IN (0, 1)),
    reason      TEXT NOT NULL,
    status      TEXT NOT NULL DEFAULT 'PENDING' CHECK (status IN ('PENDING', 'APPROVED', 'REJECTED', 'CANCELLED')),
    decided_by  TEXT NOT NULL DEFAULT '',
    note        TEXT NOT NULL DEFAULT '',
    decided_at  TEXT,
    created_at  TEXT NOT NULL
);
CREATE INDEX idx_leave_requests ON leave_requests (employee_id, from_day);

-- The working days of a request. Days off and holidays do not use up leave.
CREATE TABLE leave_days (
    request_id  INTEGER NOT NULL REFERENCES leave_requests (id),
    employee_id INTEGER NOT NULL REFERENCES employees (id),
    day         TEXT NOT NULL,
    halves      INTEGER NOT NULL CHECK (halves IN (1, 2)),
    PRIMARY KEY (request_id, day)
);
CREATE INDEX idx_leave_days ON leave_days (employee_id, day);

-- branch is empty when the holiday is for everybody.
CREATE TABLE holidays (
    id     INTEGER PRIMARY KEY AUTOINCREMENT,
    day    TEXT NOT NULL,
    name   TEXT NOT NULL,
    branch TEXT NOT NULL DEFAULT '',
    UNIQUE (day, branch)
);

CREATE TABLE pay_months (
    month        TEXT PRIMARY KEY,
    status       TEXT NOT NULL CHECK (status IN ('DRAFT', 'FINAL')),
    calculated_at TEXT NOT NULL,
    finalized_by TEXT NOT NULL DEFAULT '',
    finalized_at TEXT
);

-- All values are copies, so a payslip never changes when the employee or a setting changes later.
CREATE TABLE payslips (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    month           TEXT NOT NULL REFERENCES pay_months (month),
    employee_id     INTEGER NOT NULL REFERENCES employees (id),
    details         TEXT NOT NULL,
    gross           INTEGER NOT NULL,
    total_halves    INTEGER NOT NULL,
    paid_halves     INTEGER NOT NULL,
    basic_pay       INTEGER NOT NULL,
    hra_pay         INTEGER NOT NULL,
    special_pay     INTEGER NOT NULL,
    extra_pay       INTEGER NOT NULL DEFAULT 0,
    addition        INTEGER NOT NULL DEFAULT 0 CHECK (addition >= 0),
    addition_note   TEXT NOT NULL DEFAULT '',
    pf              INTEGER NOT NULL DEFAULT 0,
    esi             INTEGER NOT NULL DEFAULT 0,
    deduction       INTEGER NOT NULL DEFAULT 0 CHECK (deduction >= 0),
    deduction_note  TEXT NOT NULL DEFAULT '',
    employer_pf     INTEGER NOT NULL DEFAULT 0,
    employer_esi    INTEGER NOT NULL DEFAULT 0,
    net             INTEGER NOT NULL,
    UNIQUE (month, employee_id)
);

CREATE TABLE audit_log (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id    INTEGER,
    username   TEXT NOT NULL,
    action     TEXT NOT NULL,
    entity     TEXT NOT NULL,
    entity_id  TEXT,
    old_value  TEXT,
    new_value  TEXT,
    reason     TEXT,
    created_at TEXT NOT NULL
);

CREATE TRIGGER audit_log_no_update BEFORE UPDATE ON audit_log
BEGIN SELECT RAISE(ABORT, 'audit log entries cannot be changed'); END;

CREATE TRIGGER audit_log_no_delete BEFORE DELETE ON audit_log
BEGIN SELECT RAISE(ABORT, 'audit log entries cannot be deleted'); END;

INSERT INTO departments (name) VALUES ('Nursing'), ('RMO'), ('Front office'), ('Pharmacy'), ('Housekeeping'),
    ('Security guard'), ('Accounts'), ('HR'), ('Supervisor'), ('OT staff');

INSERT INTO shifts (department_id, name, starts_at, ends_at)
SELECT d.id, s.column2, s.column3, s.column4 FROM departments d JOIN (VALUES
    ('Nursing', 'Morning', '08:00', '14:00'), ('Nursing', 'Evening', '14:00', '20:00'), ('Nursing', 'Night', '20:00', '08:00'),
    ('RMO', 'Morning', '08:00', '14:00'), ('RMO', 'Evening', '14:00', '20:00'), ('RMO', 'Night', '20:00', '08:00'),
    ('Front office', 'Morning', '08:00', '16:00'), ('Front office', 'Evening', '12:00', '20:00'), ('Front office', 'Night', '20:00', '08:00'),
    ('Pharmacy', 'Morning', '08:00', '16:00'), ('Pharmacy', 'Evening', '12:00', '20:00'), ('Pharmacy', 'Night', '20:00', '08:00'),
    ('Housekeeping', 'Day', '08:00', '20:00'), ('Housekeeping', 'Night', '20:00', '08:00'),
    ('Security guard', 'Day', '08:00', '20:00'), ('Security guard', 'Night', '20:00', '08:00'),
    ('Accounts', 'General', '09:30', '17:30'), ('HR', 'General', '09:30', '17:30'),
    ('Supervisor', 'General', '08:00', '18:00'), ('OT staff', 'General', '08:00', '16:00')) s ON s.column1 = d.name;
