<?php
declare(strict_types=1);

namespace Attendance\Services;

use Attendance\Month;
use Attendance\Store;
use Attendance\Branches;
use MedCare\Clock;
use MedCare\Db;
use MedCare\NotFoundError;
use MedCare\Spreadsheet\XlsxWriter;
use MedCare\Units;
use Portal\Pdf;

/** Excel lists and payslips as PDF. Every function returns the path of a temporary file. */
final class Files
{
    /** Lists of a month: name in the address => title */
    public const LISTS = ['salary' => 'Salary register', 'bank' => 'Bank transfer list', 'pf' => 'PF list',
        'esic' => 'ESIC list', 'sheet' => 'Salary sheet'];
    private const MARGIN = 44;
    private const DARK = '0.12 0.10 0.42';
    private const GREY = '0.35 0.39 0.48';

    private static function sheet(string $title, array $columns, array $rows, ?array $total = null, array $notes = []): string
    {
        $writer = new XlsxWriter($title, array_map(
            static fn (array $column): array => ['label' => $column[0], 'kind' => $column[1]], $columns));
        foreach ($rows as $row) {
            $writer->add($row);
        }
        if ($total) {
            $writer->add($total, true, 0, 'Total');
        }
        foreach ($notes as $note) {
            $writer->note($note);
        }
        $file = Store::temporaryFile('xlsx');
        $writer->save($file);
        return $file;
    }

    /** Adds up the money columns of some rows. */
    private static function sums(array $columns, array $rows): ?array
    {
        $total = [];
        foreach ($columns as $index => [, $kind]) {
            $total[] = $kind === 'money' ? array_sum(array_column($rows, $index)) : null;
        }
        return $rows ? $total : null;
    }

    public static function salaryList(Db $db, string $month, string $list, string $branch): string
    {
        $title = self::LISTS[$list] ?? throw new NotFoundError('This list does not exist.');
        $slips = Payroll::slips($db, $month, $branch);
        $start = static fn (array $slip): array => [$slip['details']['code'], $slip['details']['name']];
        $id = [['Employee ID', 'text'], ['Name', 'text']];
        [$columns, $row] = match ($list) {
            'salary' => [[...$id, ['Branch', 'text'], ['Department', 'text'], ['Designation', 'text'],
                ['Days in month', 'number'], ['Present days', 'number'], ['Week off', 'number'], ['Holidays', 'number'],
                ['Paid leave', 'number'], ['Overtime days used', 'number'], ['Absent or unpaid', 'number'],
                ['Paid days', 'number'], ['Monthly gross', 'money'], ['Basic', 'money'],
                ['HRA', 'money'], ['Special allowance', 'money'], ['Work on days off', 'money'], ['Addition', 'money'],
                ['Addition for', 'text'], ['Total earnings', 'money'], ['PF', 'money'], ['ESIC', 'money'],
                ['Advance', 'money'], ['Advance for', 'text'], ['Other deduction', 'money'], ['Deduction for', 'text'],
                ['Total deductions', 'money'],
                ['Net salary', 'money'], ['PF of employer', 'money'], ['ESIC of employer', 'money'],
                ['Cost for the company', 'money']],
                static fn (array $slip): array => [...$start($slip), Payroll::branchLabel($slip),
                    $slip['details']['department'], $slip['details']['designation'], ...self::dayNumbers($slip),
                    $slip['gross'], $slip['basic_pay'], $slip['hra_pay'], $slip['special_pay'],
                    $slip['extra_pay'], $slip['addition'], $slip['addition_note'], $slip['earnings'], $slip['pf'],
                    $slip['esi'], $slip['advance'], $slip['advance'] ? $slip['details']['advance']['for'] ?? '' : '',
                    $slip['deduction'], $slip['deduction_note'], $slip['deductions'], $slip['net'],
                    $slip['employer_pf'], $slip['employer_esi'],
                    $slip['earnings'] + $slip['employer_pf'] + $slip['employer_esi']]],
            'bank' => [[...$id, ['Branch', 'text'], ['Bank account', 'text'], ['IFSC', 'text'], ['Net salary', 'money']],
                static fn (array $slip): array => [...$start($slip), Payroll::branchLabel($slip),
                    $slip['details']['bank_account'], $slip['details']['bank_ifsc'], $slip['net']]],
            'pf' => [[...$id, ['UAN', 'text'], ['Gross earned', 'money'], ['Basic earned', 'money'],
                ['PF of employee', 'money'], ['PF of employer', 'money'], ['Total', 'money']],
                static fn (array $slip): array => [...$start($slip), $slip['details']['uan'],
                    $slip['earnings'] - $slip['addition'], $slip['basic_pay'], $slip['pf'], $slip['employer_pf'],
                    $slip['pf'] + $slip['employer_pf']]],
            'esic' => [[...$id, ['ESIC number', 'text'], ['Paid days', 'number'], ['Gross earned', 'money'],
                ['ESIC of employee', 'money'], ['ESIC of employer', 'money'], ['Total', 'money']],
                static fn (array $slip): array => [...$start($slip), $slip['details']['esi_no'], days($slip['paid_halves']),
                    $slip['earnings'] - $slip['addition'], $slip['esi'], $slip['employer_esi'],
                    $slip['esi'] + $slip['employer_esi']]],
            // The format of the hospital. It can be changed in Excel and imported again.
            'sheet' => self::hospitalSheet($db, $month),
        };
        if ($list === 'pf' || $list === 'esic') {
            $key = $list === 'pf' ? 'pf' : 'esi';
            $slips = array_filter($slips, static fn (array $slip): bool => $slip[$key] > 0);
        }
        $rows = array_map($row, array_values($slips));
        return self::sheet("$title " . Month::name($month), $columns, $rows,
            $list === 'sheet' ? null : self::sums($columns, $rows), // a total would be read as an employee
            $list === 'salary' ? ['', self::holidayText($db, $month, $branch)] : []);
    }

    /** Days of a payslip: in the month, present, off, holidays, paid leave, overtime, unpaid, and paid altogether. */
    private static function dayNumbers(array $slip): array
    {
        $days = $slip['details']['days'];
        $overtime = (json_decode($slip['sheet'], true) ?: [])['ot_adjusted'] ?? 0;
        return array_map(days(...), [$slip['total_halves'], $days['worked'], $days['off'], $days['holidays'], $days['leave'],
            $overtime, $days['absent'] + $days['late_cut'], $slip['paid_halves']]);
    }

    /** "Holidays in November 2026: 08-Nov-2026 Diwali" */
    public static function holidayText(Db $db, string $month, string $branch = ''): string
    {
        $holidays = array_map(static fn (array $holiday): string => Clock::displayDate($holiday['day']) . ' ' . $holiday['name']
            . ($holiday['branch'] === '' ? '' : ' (' . Branches::label($holiday['branch']) . ')'),
            Holidays::between($db, Month::first($month), Month::last($month), $branch === '' ? null : $branch));
        return 'Holidays in ' . Month::name($month) . ': ' . ($holidays ? implode(', ', $holidays) : 'none');
    }

    /** @return array{list<array>, callable} columns, and the function that makes the row of a payslip */
    private static function hospitalSheet(Db $db, string $month): array
    {
        $hraRate = Settings::all($db)['hra_rate'];
        $basics = [];
        foreach ($db->all('SELECT id FROM employees') as ['id' => $id]) {
            $basics[$id] = Employees::salary($db, $id, $month)['basic'] ?? 0;
        }
        $columns = [['SR. NO.', 'number'], ['Employee ID', 'text'], ['EMPLOYEE NAME', 'text'], ['Designation', 'text'],
            ['DOJ', 'text'], ['SALARY/MONTH', 'money'], ['Basic', 'money'], ['HRA', 'money'], ['DA', 'money'],
            ['Special Allowance', 'money'], ['Total Earning', 'money'], ['WORKING DAY', 'number'], ['WO', 'number'],
            ['GH', 'number'], ['No.of Worked Day', 'number'], ['SALARY /DAY', 'money'], ['PAID LEAVE', 'number'],
            ['LWP', 'number'], ['CURRENT TOTAL OT (IN DAYS)', 'number'], ['PREVIOUS MONTH OT', 'number'],
            ['OT ADJUSTED', 'number'], ['OT CARRY FORWARD', 'number'], ['PAYABLE DAYS', 'number'], ['PF', 'money'],
            ['ESIC', 'money'], ['ADVANCE', 'money'], ['DEDUCTION', 'money'], ['JUSTIFICATION', 'text'], ['FINAL SALARY', 'money']];
        $number = 0;
        return [$columns, static function (array $slip) use (&$number, $basics, $hraRate, $month): array {
            $kept = json_decode($slip['sheet'], true) ?: [];
            $days = $slip['details']['days'];
            $all = Month::days($month) * 2;
            $basic = min($slip['gross'], $basics[$slip['employee_id']]);
            $hra = min($slip['gross'] - $basic, Units::divideHalfUp($basic * $hraRate, Units::RATE_SCALE));
            $da = min($slip['gross'] - $basic - $hra, $kept['da'] ?? 0);
            $overtime = ['now' => $kept['ot_now'] ?? 0, 'before' => $kept['ot_before'] ?? 0, 'adjusted' => $kept['ot_adjusted'] ?? 0];
            return [++$number, $slip['details']['code'], $slip['details']['name'], $slip['details']['designation'],
                Clock::displayDate($slip['details']['joined_on']), $slip['gross'], $basic, $hra, $da,
                $slip['gross'] - $basic - $hra - $da, $slip['earnings'],
                days(max(0, $all - $days['off'] - $days['holidays'])), days($days['off']),
                days($days['holidays']), days($days['worked']), Units::divideHalfUp($slip['gross'] * 2, $all),
                days($days['leave']), days(max(0, $slip['total_halves'] - $slip['paid_halves'])), days($overtime['now']),
                days($overtime['before']), days($overtime['adjusted']),
                days(max(0, $overtime['now'] + $overtime['before'] - $overtime['adjusted'])), days($slip['paid_halves']),
                $slip['pf'], $slip['esi'], $slip['advance'], $slip['deduction'], $slip['deduction_note'], $slip['net']];
        }];
    }

    /**
     * One row per employee and one column per day.
     *
     * @param array<int, array> $totals result of Days::monthTotals()
     */
    public static function attendance(string $month, array $employees, array $days, array $totals): string
    {
        $columns = [['Employee ID', 'text'], ['Name', 'text'], ['Branch', 'text'], ['Department', 'text']];
        for ($day = 1; $day <= Month::days($month); $day++) {
            $columns[] = [(string) $day, 'text'];
        }
        foreach (['Worked days', 'Paid leave', 'Days off', 'Holidays', 'Absent', 'Paid days', 'Late', 'Extra hours',
            'Days below the shift', 'Hours below the shift'] as $label) {
            $columns[] = [$label, in_array($label, ['Extra hours', 'Hours below the shift'], true) ? 'text' : 'number'];
        }
        $rows = [];
        foreach ($employees as $employee) {
            $total = $totals[$employee['id']];
            $rows[] = [$employee['code'], $employee['name'], Branches::label($employee['branch']), $employee['department'],
                ...array_column(array_values($days[$employee['id']]), 'status'), days($total['worked']), days($total['leave']),
                days($total['off']), days($total['holidays']), days($total['absent']), days($total['paid']), $total['lates'],
                hours($total['extra']), $total['shorts'], hours($total['short'])];
        }
        return self::sheet('Attendance ' . Month::name($month), $columns, $rows);
    }

    /** @param list<array> $advances result of Advances::all() */
    public static function advances(array $advances): string
    {
        $columns = [['Employee ID', 'text'], ['Name', 'text'], ['Department', 'text'], ['Date', 'date'], ['Advance', 'money'],
            ['Reason', 'text'], ['Deduct per month', 'money'], ['Deduct from', 'month'], ['Deducted', 'money'], ['Left', 'money'],
            ['Entered by', 'text']];
        $rows = array_map(static fn (array $row): array => [$row['code'], $row['name'], $row['department'], $row['day'],
            $row['amount'], $row['reason'], $row['monthly'], "{$row['from_month']}-01", $row['deducted'], $row['left'], $row['username']],
            $advances);
        $total = self::sums($columns, $rows);
        if ($total) {
            $total[6] = null; // amounts per month of different advances
        }
        return self::sheet('Advance register', $columns, $rows, $total);
    }

    /** The leave register of a year in the format of the hospital. It can be changed in Excel and imported again. */
    public static function leaveRegister(int $year, array $rows): string
    {
        $columns = [['Employee ID', 'text'], ['Name', 'text'], ['DOJ', 'date']];
        for ($number = 1; $number <= 12; $number++) {
            array_push($columns, [date('M', mktime(0, 0, 0, $number, 1)), 'number'], ['Taken', 'number']);
        }
        array_push($columns, ['Total leave', 'number'], ['Total taken', 'number'], ['Left', 'number']);
        $lines = [];
        foreach ($rows as ['employee' => $employee, 'months' => $months, 'total' => $total, 'taken' => $taken, 'left' => $left]) {
            $line = [$employee['code'], $employee['name'], $employee['joined_on']];
            foreach ($months as $month) {
                array_push($line, $month['has'] === null ? null : days($month['has']), $month['taken'] ? days($month['taken']) : null);
            }
            $lines[] = [...$line, $total === null ? null : days($total), days($taken), $left === null ? null : days($left)];
        }
        return self::sheet("Leave register $year", $columns, $lines);
    }

    /** All data of the employees with the headings of the hospital. It can be changed in Excel and imported again. */
    public static function masterData(array $employees): string
    {
        $rows = [];
        foreach (array_values($employees) as $index => $employee) {
            $rows[] = array_values(MasterData::row($employee, $index + 1));
        }
        return self::sheet('Master data', array_map(
            static fn (array $column): array => [$column['label'], $column['kind']], array_values(MasterData::COLUMNS)), $rows);
    }

    /** The staff list that can be filled in and imported. */
    public static function staffSample(): string
    {
        $columns = array_map(static fn (array $names): array => [$names[0], 'text'], array_values(Employees::COLUMNS));
        return self::sheet('Staff list', $columns, [['', '12', 'Example Name (delete this row)', '', 'Nursing',
            'Staff nurse', '01/04/2026', '21000', '10500', 'Tuesday', '', 'yes', 'yes', '', '', '', '', '4.5']]);
    }

    /** @param list<array> $punches result of MobilePunches::all() */
    public static function mobilePunches(array $punches): string
    {
        return self::sheet('Phone attendance', [['Employee ID', 'text'], ['Name', 'text'], ['Department', 'text'], ['Date', 'date'],
            ['Time', 'text'], ['In/Out', 'text'], ['Place', 'text'], ['Nearest office', 'text'], ['Distance (m)', 'number'], ['Accuracy (m)', 'number'],
            ['Status', 'text'], ['Decided by', 'text'], ['Note', 'text'], ['Latitude', 'text'], ['Longitude', 'text']],
            array_map(static fn (array $punch): array => [$punch['code'], $punch['name'], $punch['department'],
                substr($punch['at'], 0, 10), substr($punch['at'], 11), MobilePunches::KINDS[$punch['kind']],
                MobilePunches::PLACES[$punch['place']], $punch['office'], $punch['distance'], $punch['accuracy'], ucfirst(strtolower($punch['status'])),
                $punch['decided_by'], $punch['note'], (string) $punch['latitude'], (string) $punch['longitude']], $punches));
    }

    /** @param list<array{string, string, string, string}> $logins ID, name, mobile number and first password */
    public static function logins(array $logins): string
    {
        return self::sheet('Employee logins', [['Employee ID', 'text'], ['Name', 'text'], ['Mobile', 'text'], ['First password', 'text']], $logins);
    }

    // --- Payslip ----------------------------------------------------------------------

    /** @param list<array> $slips one page each */
    public static function payslips(array $slips): string
    {
        $file = Store::temporaryFile('pdf');
        Pdf::write(array_map(self::page(...), $slips), ['logo' => PORTAL_ROOT . '/assets/img/logo.jpg'], $file);
        return $file;
    }

    private static function page(array $slip): string
    {
        $details = $slip['details'];
        $right = Pdf::WIDTH - self::MARGIN;
        $middle = Pdf::WIDTH / 2;
        $width = Pdf::WIDTH - 2 * self::MARGIN;
        $money = static fn (int $paise): string => ltrim(Units::formatMoney($paise), '₹');
        $page = Pdf::image('logo', self::MARGIN, 748, 138, 54)
            . Pdf::line($right, 782, $details['company'], 14, true, 'right', self::DARK)
            . (Payroll::branchLabel($slip) === '' ? ''
                : Pdf::line($right, 766, 'Branch: ' . Payroll::branchLabel($slip), 9, false, 'right', self::GREY))
            . Pdf::box(self::MARGIN, 738, $width, 1.4, '0 0.44 0.51')
            . Pdf::line($middle, 714, 'Payslip for ' . Month::name($slip['month']), 13, true, 'center');
        if ($slip['status'] !== 'FINAL') {
            $page .= Pdf::line($middle, 700, 'DRAFT - not final', 9, true, 'center', '0.70 0.15 0.12');
        }

        $days = $details['days'];
        $facts = [
            ['Name', $details['name'], 'Employee ID', $details['code']],
            ['Designation', $details['designation'], 'Department', $details['department']],
            ['Joining date', Clock::displayDate($details['joined_on']), 'Employment', Employees::employmentLabel($details)],
            ['UAN', $details['uan'], 'ESIC number', $details['esi_no']],
            ['Bank account', $details['bank_account'], 'Paid days', days($slip['paid_halves']) . ' of ' . days($slip['total_halves'])],
            ['Days worked', days($days['worked']), 'Absent or unpaid', days($days['absent'] + $days['late_cut'])],
            ['Days off', days($days['off']), 'Holidays', days($days['holidays'])],
            ['Paid leave', days($days['leave']), 'Leave for absences', days($days['auto_leave'] ?? 0)],
        ];
        $y = 686;
        $page .= Pdf::box(self::MARGIN, $y - 17 * count($facts) - 4, $width, 17 * count($facts) + 8, '0.97 0.98 0.99', '0.85 0.88 0.91');
        foreach ($facts as [$label, $value, $label2, $value2]) {
            $y -= 17;
            $page .= Pdf::line(self::MARGIN + 8, $y + 4, $label, 9, false, 'left', self::GREY)
                . Pdf::line(self::MARGIN + 92, $y + 4, $value === '' ? '-' : $value, 9, true)
                . Pdf::line($middle + 8, $y + 4, $label2, 9, false, 'left', self::GREY)
                . Pdf::line($middle + 108, $y + 4, $value2 === '' ? '-' : $value2, 9, true);
        }

        [$earnings, $deductions] = Payroll::lines($slip);
        $y -= 24;
        $half = $width / 2;
        $columns = [[self::MARGIN, 'Earnings', $earnings, 'Total earnings', $slip['earnings']],
            [self::MARGIN + $half, 'Deductions', $deductions, 'Total deductions', $slip['deductions']]];
        $height = 20 * (max(count($earnings), count($deductions)) + 2);
        foreach ($columns as [$x, $title, $lines, $totalLabel, $total]) {
            $end = $x + $half - 8;
            $page .= Pdf::box($x, $y - 20, $half, 20, '0.91 0.97 0.96', '0.78 0.88 0.88')
                . Pdf::line($x + 8, $y - 14, $title, 9, true, 'left', self::DARK)
                . Pdf::line($end, $y - 14, 'Amount (Rs.)', 9, true, 'right', self::DARK)
                . Pdf::box($x, $y - $height, $half, $height - 20, '', '0.85 0.88 0.91');
            $lineY = $y - 34;
            foreach ($lines as $label => $amount) {
                $page .= Pdf::line($x + 8, $lineY, Pdf::wrap((string) $label, $half - 90, 9)[0], 9)
                    . Pdf::line($end, $lineY, $money($amount), 9, false, 'right');
                $lineY -= 20;
            }
            $page .= Pdf::box($x, $y - $height, $half, 20, '0.97 0.98 0.99', '0.85 0.88 0.91')
                . Pdf::line($x + 8, $y - $height + 7, $totalLabel, 9, true)
                . Pdf::line($end, $y - $height + 7, $money($total), 9, true, 'right');
        }
        $y -= $height + 34;
        $page .= Pdf::box(self::MARGIN, $y - 8, $width, 28, self::DARK)
            . Pdf::line(self::MARGIN + 10, $y + 2, 'Net salary', 12, true, 'left', '1 1 1')
            . Pdf::line($right - 10, $y + 2, 'Rs. ' . $money($slip['net']), 12, true, 'right', '1 1 1')
            . Pdf::line(self::MARGIN, $y - 24, 'In words: ' . self::words(intdiv($slip['net'], 100)), 9)
            . Pdf::line(self::MARGIN, $y - 42, 'Paid by the company in addition: PF ' . $money($slip['employer_pf'])
                . ', ESIC ' . $money($slip['employer_esi']), 8, false, 'left', self::GREY)
            . (($details['advance']['left'] ?? 0) ? Pdf::line(self::MARGIN, $y - 58, 'Advance that is left after this month: Rs. '
                . $money($details['advance']['left']), 9) : '')
            . Pdf::line($middle, 40, 'This payslip was made by a computer and is valid without a signature.', 8, false,
                'center', self::GREY);
        return $page;
    }

    /** Whole rupees in words, with lakh and crore. */
    public static function words(int $rupees): string
    {
        $small = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve',
            'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
        $tens = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];
        $say = static function (int $number) use (&$say, $small, $tens): string {
            foreach ([10_000_000 => 'crore', 100_000 => 'lakh', 1000 => 'thousand', 100 => 'hundred'] as $size => $name) {
                if ($number >= $size) {
                    return trim($say(intdiv($number, $size)) . " $name " . $say($number % $size));
                }
            }
            return $number < 20 ? $small[$number] : trim($tens[intdiv($number, 10)] . ' ' . $small[$number % 10]);
        };
        return $rupees <= 0 ? 'Zero rupees only' : 'Rupees ' . $say($rupees) . ' only';
    }
}
