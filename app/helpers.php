<?php
/** Short functions for the views. Every value goes through e() before it is shown. */
declare(strict_types=1);

use MedCare\Branches;
use MedCare\Clock;
use MedCare\Units;
use MedCare\Web;

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Renders app/views/<name>.php with the given variables. */
function view(string $name, array $data = []): string
{
    $render = static function (string $__file, array $__data): string {
        extract($__data, EXTR_SKIP);
        ob_start();
        try {
            require $__file;
            return (string) ob_get_clean();
        } catch (Throwable $error) {
            ob_end_clean();
            throw $error;
        }
    };
    return $render(__DIR__ . "/views/$name.php", $data);
}

/** Address of a file in /assets. It changes with the file, so browsers load new versions. */
function asset(string $path): string
{
    $file = PORTAL_ROOT . "/assets/$path";
    return "/assets/$path?v=" . (is_file($file) ? dechex((int) filemtime($file)) : '0');
}

/** Address of a MedCare page in the current branch. Empty parameters are left out. */
function url(string $path, array $query = []): string
{
    $query = array_filter($query, static fn ($value): bool => $value !== null && $value !== '');
    return '/medcare/' . Branches::current() . ($path === '/' ? '' : $path)
        . ($query ? '?' . http_build_query($query) : '');
}

/** Address of a MedCare page in a specific branch. */
function branch_url(string $branch, string $path = '/'): string
{
    return '/medcare/' . $branch . ($path === '/' ? '' : $path);
}

/** Address of a page of the attendance module. */
function hr_url(string $path, array $query = []): string
{
    $query = array_filter($query, static fn ($value): bool => $value !== null && $value !== '');
    return '/attendance' . ($path === '/' ? '' : $path) . ($query ? '?' . http_build_query($query) : '');
}

/** Half days as days: 3 becomes "1.5". */
function days(int $halves): string
{
    return ($halves < 0 ? '-' : '') . intdiv(abs($halves), 2) . ($halves % 2 ? '.5' : '');
}

/** Minutes as "7:05", or a dash. */
function hours(int $minutes): string
{
    return $minutes > 0 ? sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60) : '–';
}

/** A label with a list. $options is value => text. */
function choice(string $name, string $label, array $options, int|string|null $value = '', string $width = 'col-md-4',
                string $help = ''): string
{
    $html = '';
    foreach ($options as $key => $text) {
        $html .= '<option value="' . e($key) . '"' . selected((string) $key === (string) $value) . '>' . e($text) . '</option>';
    }
    return '<div class="' . e($width) . '"><label class="form-label" for="' . e($name) . '">' . e($label) . '</label>'
        . '<select class="form-select" id="' . e($name) . '" name="' . e($name) . '">' . $html . '</select>'
        . ($help ? '<div class="form-text">' . e($help) . '</div>' : '') . '</div>';
}

function money(?int $paise): string
{
    return e(Units::formatMoney($paise));
}

/** An amount, or a dash when it is not known or zero. */
function money_or_dash(?int $paise): string
{
    return $paise ? money($paise) : '–';
}

function rupees(?int $paise): string
{
    return e(Units::rupees($paise));
}

function rate(?int $rate): string
{
    return e(Units::formatRate($rate));
}

function show_date(?string $value): string
{
    return e(Clock::displayDate($value));
}

function show_datetime(?string $value): string
{
    return e(Clock::displayDatetime($value));
}

/** "EXPIRY_WRITE_OFF" becomes "Expiry write off". */
function words(string $value): string
{
    return e(ucfirst(strtolower(str_replace('_', ' ', $value))));
}

function attributes(array $attributes): string
{
    $html = '';
    foreach ($attributes as $name => $value) {
        if ($value === true) {
            $html .= " $name";
        } elseif ($value !== null && $value !== false) {
            $html .= " $name=\"" . e($value) . '"';
        }
    }
    return $html;
}

function csrf(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(Web::csrfToken()) . '">';
}

/** A label with an input. Options: type, required, width, help and any HTML attribute. */
function field(string $name, string $label, mixed $value = '', array $options = []): string
{
    $options += ['type' => 'text', 'required' => false, 'width' => 'col-md-4', 'help' => ''];
    $extra = array_diff_key($options, ['width' => 1, 'help' => 1]);
    return '<div class="' . e($options['width']) . '">'
        . '<label class="form-label' . ($options['required'] ? ' required' : '') . '" for="' . e($name) . '">'
        . e($label) . '</label>'
        . '<input class="form-control"'
        . attributes(['id' => $name, 'name' => $name, 'value' => (string) $value] + $extra) . '>'
        . ($options['help'] ? '<div class="form-text">' . e($options['help']) . '</div>' : '') . '</div>';
}

/**
 * PIN and reason. Hidden ones are shown by the scripts when a protected value changes.
 * Without $withPin it asks only for the reason, because somebody else enters the PIN later.
 */
function pin_fields(bool $hidden = false, bool $withPin = true): string
{
    return '<div class="pin-box"' . ($hidden ? ' hidden' : '') . '><div class="row g-3">'
        . ($withPin ? field('admin_pin', 'Admin PIN', '', ['type' => 'password', 'required' => !$hidden,
            'inputmode' => 'numeric', 'pattern' => '[0-9]{4,8}', 'title' => '4 to 8 digits', 'autocomplete' => 'off']) : '')
        . field('reason', 'Reason for this change', Portal\Request::form('reason'), ['required' => !$hidden,
            'width' => 'col-md-8', 'minlength' => 3, 'maxlength' => 300])
        . '</div></div>';
}

function checked(bool $on): string
{
    return $on ? ' checked' : '';
}

function selected(bool $on): string
{
    return $on ? ' selected' : '';
}
