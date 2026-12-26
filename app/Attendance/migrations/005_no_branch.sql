-- The branch of an employee is optional now. Everybody was imported as "Palwal" without being asked,
-- so this is emptied, also on payslips that are not final. An admin enters the branch where it is needed.
UPDATE employees SET branch = '' WHERE branch = 'palwal';
UPDATE payslips SET details = replace(details, '"branch":"palwal"', '"branch":""')
    WHERE month IN (SELECT month FROM pay_months WHERE status = 'DRAFT');
