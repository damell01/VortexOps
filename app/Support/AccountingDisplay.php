<?php
namespace App\Support;

final class AccountingDisplay
{
    public static function money(mixed $value): string
    {
        if ($value === null || $value === '' || !is_numeric($value)) return '—';
        $amount = round((float)$value, 2);
        return ($amount < 0 ? '-$' : '$').number_format(abs($amount), 2);
    }
}
