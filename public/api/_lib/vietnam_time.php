<?php
declare(strict_types=1);

// Bills and database-generated timestamps are UTC. Shifts, voucher happened_at
// and calendar dates are Vietnam local time and must not be shifted again.
function vn_to_utc(string $local): string
{
    return (new DateTimeImmutable($local, new DateTimeZone('Asia/Ho_Chi_Minh')))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function vn_from_utc(string $utc): string
{
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('Asia/Ho_Chi_Minh'))->format('Y-m-d H:i:s');
}

// KK checks are finalized by PHP in local time. Automatic adjustments and
// reversals (DC-/XN-) use MySQL NOW(), just like other stock movements.
function inventory_check_completed_utc(string $code, ?string $completed): ?string
{
    if (!$completed) return null;
    return str_starts_with($code, 'KK') ? vn_to_utc($completed) : $completed;
}

// Inclusive local dates become a half-open range for indexed UTC columns.
function vn_utc_range(string $from, string $through): array
{
    return [vn_to_utc($from.' 00:00:00'), vn_to_utc($through.' 00:00:00 +1 day')];
}

/** Use only with internal column names for grouping or projection. */
function vn_sql_day(PDO $pdo, string $column): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? "DATE($column, '+7 hours')"
        : "DATE(DATE_ADD($column, INTERVAL 7 HOUR))";
}
