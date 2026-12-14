<?php
declare(strict_types=1);

namespace Attendance\Services;

use Attendance\Month;
use Attendance\Store;
use MedCare\Branches;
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
        'esic' => 'ESIC list'];
    private const MARGIN = 44;
    private const DARK = '0.12 0.10 0.42';
    private const GREY = '0.35 0.39 0.48';

    private static function sheet(string $title, array $columns, array $rows, ?array $total = null): string
    {
        $writer = new XlsxWriter($title, array_map(
            static fn (array $column): array => ['label' => $column[0], 'kind' => $column[1]], $columns));
        foreach ($rows as $row) {
            $writer->add($row);
        }
        if ($total) {
            $writer->add($total, true, 0, 'Total');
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
                ['Monthly gross', 'money'], ['Paid days', 'number'], ['Days in month', 'number'], ['Basic', 'money'],
                ['HRA', 'money'], ['Special allowance', 'money'], ['Work on days off', 'money'], ['Addition', 'money'],
                ['Addition for', 'text'], ['Total earnings', 'money'], ['PF', 'money'], ['ESIC', 'money'],
                ['Other deduction', 'money'], ['Deduction for', 'text'], ['Total deductions', 'money'],
                ['Net salary', 'money'], ['PF of employer', 'money'], ['ESIC of employer', 'money'],
                ['Cost for the company', 'money']],
                static fn (array $slip): array => [...$start($slip), Payroll::branchLabel($slip),
                    $slip['details']['department'], $slip['details']['designation'], $slip['gross'], days($slip['paid_halves']),
                    days($slip['total_halves']), $slip['basic_pay'], $slip['hra_pay'], $slip['special_pay'],
                    $slip['extra_pay'], $slip['addition'], $slip['addition_note'], $slip['earnings'], $slip['pf'],
                    $slip['esi'], $slip['deduction'], $slip['deduction_note'], $slip['deductions'], $slip['net'],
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
        };
        if ($list === 'pf' || $list === 'esic') {
            $key = $list === 'pf' ? 'pf' : 'esi';
            $slips = array_filter($slips, static fn (array $slip): bool => $slip[$key] > 0);
        }
        $rows = array_map($row, array_values($slips));
        return self::sheet("$title " . Month::name($month), $columns, $rows, self::sums($columns, $rows));
    }

    /** One row per employee and one column per day. */
    public static function attendance(string $month, array $employees, array $days, array $settings): string
    {
        $columns = [['Employee ID', 'text'], ['Name', 'text'], ['Branch', 'text'], ['Department', 'text']];
        for ($day = 1; $day <= Month::days($month); $day++) {
            $columns[] = [(string) $day, 'text'];
        }
        foreach (['Worked days', 'Paid leave', 'Days off', 'Holidays', 'Absent', 'Paid days', 'Late', 'Extra hours'] as $label) {
            $columns[] = [$label, $label === 'Extra hours' ? 'text' : 'number'];
        }
        $rows = [];
        foreach ($employees as $employee) {
            $total = Days::totals($days[$employee['id']], $settings);
            $rows[] = [$employee['code'], $employee['name'], Branches::label($employee['branch']), $employee['department'],
                ...array_column(array_values($days[$employee['id']]), 'status'), days($total['worked']), days($total['leave']),
                days($total['off']), days($total['holidays']), days($total['absent']), days($total['paid']), $total['lates'],
                hours($total['extra'])];
        }
        return self::sheet('Attendance ' . Month::name($month), $columns, $rows);
    }

    /** The staff list that can be filled in and imported. */
    public static function staffSample(): string
    {
        $columns = array_map(static fn (array $names): array => [$names[0], 'text'], array_values(Employees::COLUMNS));
        return self::sheet('Staff list', $columns, [['', '12', 'Example Name (delete this row)', 'Palwal', 'Nursing',
            'Staff nurse', '01/04/2026', '21000', '10500', 'Tuesday', '', 'yes', 'yes', '', '', '', '', '4.5']]);
    }

    /** @param list<array{string, string, string}> $logins ID, name and first password */
    public static function logins(array $logins): string
    {
        return self::sheet('Employee logins', [['Employee ID', 'text'], ['Name', 'text'], ['First password', 'text']], $logins);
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
            . Pdf::line($right, 766, 'Branch: ' . Payroll::branchLabel($slip), 9, false, 'right', self::GREY)
            . Pdf::box(self::MARGIN, 738, $width, 1.4, '0 0.44 0.51')
            . Pdf::line($middle, 714, 'Payslip for ' . Month::name($slip['month']), 13, true, 'center');
        if ($slip['status'] !== 'FINAL') {
            $page .= Pdf::line($middle, 700, 'DRAFT - not final', 9, true, 'center', '0.70 0.15 0.12');
        }

        $days = $details['days'];
        $facts = [
            ['Name', $details['name'], 'Employee ID', $details['code']],
            ['Designation', $details['designation'], 'Department', $details['department']],
            ['Joining date', Clock::displayDate($details['joined_on']), 'UAN', $details['uan']],
            ['Bank account', $details['bank_account'], 'ESIC number', $details['esi_no']],
            ['Paid days', days($slip['paid_halves']) . ' of ' . days($slip['total_halves']), 'Days worked', days($days['worked'])],
            ['Paid leave', days($days['leave']), 'Absent or unpaid', days($days['absent'] + $days['late_cut'])],
            ['Days off', days($days['off']), 'Holidays', days($days['holidays'])],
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
