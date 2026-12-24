<?php

namespace App\Portal;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Carbon;

/** Tage in der Zeitzone der Schule. In der Oberfläche heisst «bis» immer «bis und mit»; gespeichert ist das Ende in UTC, exklusiv. */
final class PortalDates
{
    public const ZONE = 'Europe/Zurich';

    public static function from(?string $day): DateTimeImmutable
    {
        $now = Carbon::now();
        if ($day === null || $day === '' || $day === $now->copy()->setTimezone(self::ZONE)->toDateString()) {
            return $now->toDateTimeImmutable()->setTimezone(new \DateTimeZone('UTC'));   // ab heute heisst ab sofort
        }

        return self::day($day)->utc()->toDateTimeImmutable();
    }

    public static function until(?string $day): ?DateTimeImmutable
    {
        return $day === null || $day === '' ? null : self::day($day)->addDay()->utc()->toDateTimeImmutable();
    }

    /** Letzter Tag, an dem etwas gilt (Ende exklusiv → Tag davor). */
    public static function lastDay(?DateTimeInterface $end): ?string
    {
        return $end === null ? null : CarbonImmutable::instance($end)->subSecond()->setTimezone(self::ZONE)->toDateString();
    }

    public static function show(?DateTimeInterface $at): ?string
    {
        return $at === null ? null : CarbonImmutable::instance($at)->setTimezone(self::ZONE)->toDateString();
    }

    private static function day(string $day): CarbonImmutable
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $day, self::ZONE) : null;
        if (! $date instanceof CarbonImmutable || $date->toDateString() !== $day) {
            throw new ProblemException(422, 'invalid_date', 'Das Datum ist ungültig.');
        }

        return $date;
    }
}
