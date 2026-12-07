<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/** Format angka dan tanggal, sama dengan frontend/src/lib/format.js. */
class Format
{
    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    public static function number(float|int $value): string
    {
        $text = number_format(round($value, 2), 2, ',', '.');

        return rtrim(rtrim($text, '0'), ',');
    }

    public static function decimal(float|int $value): string
    {
        return number_format($value, 4, ',', '.');
    }

    public static function date(string $isoDate): string
    {
        $date = CarbonImmutable::parse($isoDate);

        return $date->day.' '.self::MONTHS[$date->month - 1].' '.$date->year;
    }

    public static function week(string $monday): string
    {
        $start = CarbonImmutable::parse($monday);
        $end = $start->addDays(6);
        if ($start->year !== $end->year) {
            return self::date($monday).' sampai '.self::date($end->toDateString());
        }
        $first = $start->month === $end->month ? (string) $start->day : $start->day.' '.self::MONTHS[$start->month - 1];

        return $first.' sampai '.self::date($end->toDateString());
    }

    public static function weekLabel(string $monday): string
    {
        $current = CarbonImmutable::today()->startOfWeek(CarbonImmutable::MONDAY);
        if ($monday === $current->toDateString()) {
            return 'minggu ini ('.self::week($monday).')';
        }
        if ($monday === $current->addDays(7)->toDateString()) {
            return 'minggu depan ('.self::week($monday).')';
        }

        return 'minggu '.self::week($monday);
    }

    public static function mapeLabel(float $mape): string
    {
        return match (true) {
            $mape < 10 => 'sangat baik',
            $mape < 20 => 'baik',
            $mape <= 50 => 'cukup',
            default => 'kurang akurat',
        };
    }
}
