-- Full time or part time. The hours per day are those that were agreed with somebody who works part time.
ALTER TABLE employees ADD COLUMN employment TEXT NOT NULL DEFAULT 'FULL' CHECK (employment IN ('FULL', 'PART'));
ALTER TABLE employees ADD COLUMN daily_minutes INTEGER CHECK (daily_minutes > 0);

-- Holidays of one employee in a month, in halves, instead of those in the list of holidays.
ALTER TABLE month_numbers ADD COLUMN holidays INTEGER;

-- Absences, in halves, that the salary of the month has paid from the leave balance.
ALTER TABLE payslips ADD COLUMN auto_leave INTEGER NOT NULL DEFAULT 0;
