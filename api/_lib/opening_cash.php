<?php
declare(strict_types=1);

/** null disables the check. Zero carries the previous float without a fixed reserve. */
function opening_cash_reserve(string $storeId, string $name): ?int
{
    $name = trim($name);
    if (preg_match('/^disco[ _-]*[12]$/iD', trim($storeId))
        || preg_match('/^(?:(?:quầy\s+)?disco[ _-]*[12]|bậu|ba\x{0323}\x{0302}u)$/iuD', $name)) {
        return 1_000_000;
    }
    if (preg_match('/^(?:(?:quầy|qua\x{0302}\x{0300}y)\s+)?c(?:à|a\x{0300}?)\s*go$/iuD', $name)) {
        return 500_000;
    }
    if (preg_match('/^(?:(?:quầy|qua\x{0302}\x{0300}y)\s+)?la\s*c(?:à|a\x{0300}?)$/iuD', $name)) {
        return 300_000;
    }
    if (preg_match('/^(?:quầy\s+)?l(?:ó|o\x{0301}?)c\s*c(?:ó|o\x{0301}?)c$/iuD', $name)) {
        return 0;
    }
    return null;
}

function opening_cash_valid($value, bool $takeaway): bool
{
    return is_numeric($value) && is_finite((float)$value) && (float)$value <= 999999999999.99
        && ($takeaway ? (float)$value >= 0 : (float)$value > 0);
}
