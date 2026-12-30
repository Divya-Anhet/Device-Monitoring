<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use DateTimeZone;

final class DashboardTime
{
    public static function zone(): DateTimeZone
    {
        return new DateTimeZone(config('app.dashboard_timezone'));
    }

    public static function format(DateTimeInterface|string|null $time): ?string
    {
        if ($time === null) {
            return null;
        }

        return CarbonImmutable::parse($time, 'UTC')->setTimezone(self::zone())->format('d M Y, h:i:s A T');
    }

    public static function dateBoundary(string $date, bool $nextDay = false): CarbonImmutable
    {
        $start = CarbonImmutable::parse($date, self::zone())->startOfDay();

        return ($nextDay ? $start->addDay() : $start)->utc();
    }
}
