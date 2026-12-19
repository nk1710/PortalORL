-- Let an admin set the paid days of a payslip by hand (in halves). NULL means use the attendance.
ALTER TABLE payslips ADD COLUMN manual_halves INTEGER;
