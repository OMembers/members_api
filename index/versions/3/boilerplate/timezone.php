<?php

namespace Api;

// Club timezone ($g_timezone in the club's cfg/_cfg.php, default Europe/Prague).
//
// Race dates (`datum`, `datum2`) and entry deadlines are stored as unix timestamps of
// local midnight. The members web app interprets them in $g_timezone (OMembers/members#99),
// so the API must not depend on the server's PHP or MySQL default timezone.
class Timezone {
    public static $default = "Europe/Prague";

    private static $_zone;

    // configured zone; invalid or missing value falls back to the default
    public static function zone(): \DateTimeZone {
        if (static::$_zone === null) {
            static::set(null);
        }
        return static::$_zone;
    }

    public static function set($name): void {
        $name = (is_string($name) && $name !== "") ? $name : static::$default;

        try {
            static::$_zone = new \DateTimeZone($name);
        } catch (\Exception) {
            error_log("members_api: invalid \$g_timezone " . var_export($name, true) . ", using " . static::$default);
            static::$_zone = new \DateTimeZone(static::$default);
        }
    }

    // select club timezone and make it the PHP default, so date() and mktime() follow it
    public static function apply($name): void {
        static::set($name);
        date_default_timezone_set(static::$_zone->getName());
    }

    // midnight of today in the club timezone
    public static function today(?int $now = null): int {
        return static::dayStart($now ?? time());
    }

    // midnight of the calendar day containing $timestamp, in the club timezone
    public static function dayStart(int $timestamp): int {
        return static::local($timestamp)->setTime(0, 0)->getTimestamp();
    }

    // "Y-m-d" (or any local date/time string) in the club timezone -> unix timestamp
    public static function parse(string $value): int {
        return (new \DateTimeImmutable($value, static::zone()))->getTimestamp();
    }

    public static function format(int $timestamp, string $format): string {
        return static::local($timestamp)->format($format);
    }

    // stored day timestamps denote the same calendar day in the club timezone; a value written
    // as midnight in another timezone (e.g. by a server running in UTC) is the same day
    public static function sameDay($a, $b): bool {
        $a = (int)$a;
        $b = (int)$b;
        if ($a === 0 || $b === 0) {
            return $a === $b;
        }
        return static::format($a, "Y-m-d") === static::format($b, "Y-m-d");
    }

    // whole calendar days from $from to $to in the club timezone (negative when $to is earlier)
    public static function daysBetween(int $from, int $to): int {
        $from = new \DateTimeImmutable(static::format($from, "Y-m-d"), new \DateTimeZone("UTC"));
        $to = new \DateTimeImmutable(static::format($to, "Y-m-d"), new \DateTimeZone("UTC"));
        return (int)$from->diff($to)->format("%r%a");
    }

    private static function local(int $timestamp): \DateTimeImmutable {
        return (new \DateTimeImmutable("@" . $timestamp))->setTimezone(static::zone());
    }
}
