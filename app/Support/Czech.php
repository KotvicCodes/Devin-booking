<?php

namespace App\Support;

use App\Models\Booking;

/** Czech wording shared by e-mails, the public pages and the admin panel. */
final class Czech
{
    /** 1 noc, 2 noci, 5 nocí */
    public static function count(int $number, string $one, string $few, string $many): string
    {
        return $number.' '.match (true) {
            $number === 1 => $one,
            $number >= 2 && $number <= 4 => $few,
            default => $many,
        };
    }

    public static function money(int $crowns): string
    {
        return number_format($crowns, 0, ',', "\u{00A0}")."\u{00A0}Kč";
    }

    public static function stay(Booking $booking): string
    {
        return $booking->start_date->format('j. n. Y').' – '.$booking->end_date->format('j. n. Y')
            .' ('.self::count($booking->nights(), 'noc', 'noci', 'nocí').')';
    }

    public static function guests(Booking $booking): string
    {
        $groups = array_filter([
            $booking->graduate_count ? self::count($booking->graduate_count, 'absolvent', 'absolventi', 'absolventů') : null,
            $booking->student_count ? self::count($booking->student_count, 'student', 'studenti', 'studentů') : null,
            $booking->child_count ? self::count($booking->child_count, 'dítě', 'děti', 'dětí') : null,
            $booking->external_count ? self::count($booking->external_count, 'externista', 'externisté', 'externistů') : null,
            $booking->dog_count ? self::count($booking->dog_count, 'pes', 'psi', 'psů') : null,
        ]);

        return $groups ? implode(', ', $groups) : 'neuvedeno';
    }
}
