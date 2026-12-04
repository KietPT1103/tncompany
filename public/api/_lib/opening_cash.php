<?php
declare(strict_types=1);

function opening_cash_valid($value, bool $takeaway): bool
{
    return is_numeric($value) && is_finite((float)$value) && (float)$value <= 999999999999.99
        && ($takeaway ? (float)$value >= 0 : (float)$value > 0);
}
