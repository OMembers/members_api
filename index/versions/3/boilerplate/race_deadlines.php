<?php

namespace Api;

require_once __DIR__ . "/config.php";
require_once __DIR__ . "/timezone.php";

use Core\ApiException;

// Registration and service (transport / accommodation) deadlines, matching the members web app.
//
// Two rule sets exist, because one API serves clubs on different members versions:
//
// - exact (members >= 3.5.2.678, OMembers/members@b52118f): deadlines are absolute timestamps,
//   a term is open while now < deadline, explicit deadlines may fall on the race day, and
//   transport / accommodation may have their own deadlines (`transport_do`, `ubytovani_do`,
//   empty = inherit `prihlasky1`). Detected by the `transport_do` column the upgrade adds.
// - legacy (older members): deadlines are the club-local midnight of the last day, the term
//   stays open until 25 h after it, and nothing is possible on or after the race day.
//
// All functions take a full TBL_RACE row (SELECT *) and an optional "now" for tests.
class RaceDeadlines {
    public static $TRANSPORT = "transport";
    public static $ACCOMMODATION = "accommodation";

    // legacy cutoff: midnight of the deadline day + 25 h (comment in old members: time() is UTC)
    public static $LEGACY_SHIFT = 25 * 3600;

    public static function is_exact(array $race): bool {
        return array_key_exists("transport_do", $race);
    }

    // active registration term 1..5, 0 when registration is closed
    public static function registration_term(array $race, ?int $now = null): int {
        $now = $now ?? time();

        if (!empty($race["cancelled"])) {
            return 0;
        }

        $terms = (int)($race["prihlasky"] ?? 0);

        if (!static::is_exact($race)) {
            if (static::days_to_race($race, $now) <= 0) return 0;
            if ($terms === 0) return 1;
            for ($i = 1; $i <= min($terms, 5); $i++) {
                // term 1 is checked even when prihlasky1 is empty (old behaviour)
                $deadline = (int)($race["prihlasky" . $i] ?? 0);
                if ($i === 1 || $deadline !== 0) {
                    if ($now <= $deadline + static::$LEGACY_SHIFT) return $i;
                }
            }
            return 0;
        }

        // without a deadline the race-day cutoff applies
        if ($terms === 0) {
            return !empty($race["datum"]) && static::days_to_race($race, $now) <= 0 ? 0 : 1;
        }

        for ($i = 1; $i <= min($terms, 5); $i++) {
            $deadline = (int)($race["prihlasky" . $i] ?? 0);
            if ($deadline !== 0 && $now < $deadline) return $i;
        }
        return 0;
    }

    // moment the given term closes (first instant it is closed), 0 when there is none
    public static function registration_close(array $race, int $term): int {
        if ($term < 1 || $term > 5) return 0;

        $deadline = (int)($race["prihlasky" . $term] ?? 0);
        if ($deadline === 0) return 0;

        return static::is_exact($race) ? $deadline : $deadline + static::$LEGACY_SHIFT + 1;
    }

    public static function service_enabled(array $race, string $service): bool {
        $enabled = $service === static::$TRANSPORT ? Config::$g_enable_race_transport : Config::$g_enable_race_accommodation;
        return ($enabled ?? true) && !empty($race[static::service_field($service)]);
    }

    // deadline of a selectable service (exact clubs only), inherits the first registration
    // deadline; 0 = none (legacy club, service off or automatic)
    public static function service_deadline(array $race, string $service): int {
        if (!static::is_exact($race) || !static::service_enabled($race, $service)) return 0;
        if ((int)$race[static::service_field($service)] === 2) return 0;

        $own = $race[$service === static::$TRANSPORT ? "transport_do" : "ubytovani_do"] ?? null;
        if (!empty($own)) return (int)$own;

        return (int)($race["prihlasky1"] ?? 0);
    }

    // a member can book or change the service now
    public static function service_open(array $race, string $service, ?int $now = null): bool {
        $now = $now ?? time();

        if (!static::service_enabled($race, $service) || !empty($race["cancelled"])) return false;

        // automatic services follow the registration and cannot be edited independently
        if ((int)$race[static::service_field($service)] === 2) return false;

        if (static::is_exact($race) && ($deadline = static::service_deadline($race, $service))) {
            return $now < $deadline;
        }

        return static::registration_term($race, $now) !== 0;
    }

    // the entry holds a booking whose service deadline has passed
    public static function has_locked_booking(array $race, ?array $entry, ?int $now = null): bool {
        if ($entry === null || !static::is_exact($race)) return false;

        foreach ([static::$TRANSPORT, static::$ACCOMMODATION] as $service) {
            $field = static::service_field($service);
            if ((int)($race[$field] ?? 0) === 2) continue;
            if (!empty($entry[$field]) && !static::service_open($race, $service, $now)) return true;
        }
        return false;
    }

    // Normalizes requested transport / accommodation for an exact club, like members
    // RaceServiceValues(). $requested: ["transport" => bool, "sedadel" => ?int, "ubytovani" => bool].
    // Closed services keep the stored values; trying to change them raises 409.
    public static function service_values(array $race, ?array $entry, array $requested, bool $staff = false, ?int $now = null): array {
        $values = ["transport" => 0, "sedadel" => null, "ubytovani" => 0];

        foreach ([static::$TRANSPORT, static::$ACCOMMODATION] as $service) {
            $field = static::service_field($service);
            $mode = (int)($race[$field] ?? 0);
            $old = $entry[$field] ?? null;

            if (!static::service_enabled($race, $service)) {
                // disabled service: preserve existing bookings, ignore the request
                $values[$field] = $entry ? $old : 0;
                if ($service === static::$TRANSPORT) $values["sedadel"] = $entry["sedadel"] ?? null;
                continue;
            }

            if ($mode === 2) {
                // automatic participation follows the registration
                $values[$field] = $entry ? $old : 1;
                if ($service === static::$TRANSPORT) $values["sedadel"] = $entry["sedadel"] ?? null;
                continue;
            }

            if (!$staff && !static::service_open($race, $service, $now)) {
                $values[$field] = $entry ? $old : 0;
                if ($service === static::$TRANSPORT) $values["sedadel"] = $entry["sedadel"] ?? null;

                if ($service === static::$TRANSPORT && $mode === 3) {
                    if ((string)($requested["sedadel"] ?? "") !== (string)($entry["sedadel"] ?? "")) {
                        throw new ApiException("The deadline for shared transport has passed.", 409);
                    }
                } else if ((int)(bool)$requested[$field] !== (int)(bool)$old) {
                    throw new ApiException("The deadline for " . $service . " has passed. Contact the registrator.", 409);
                }
                continue;
            }

            if ($service === static::$TRANSPORT && $mode === 3) {
                $seats = $requested["sedadel"] ?? null;
                $values["sedadel"] = $seats ? (int)$seats : null;
                $values[$field] = $seats ? 1 : 0;
            } else {
                $values[$field] = $requested[$field] ? 1 : 0;
            }
        }

        return $values;
    }

    // calendar days until the race in the club timezone, -1 when it is over
    private static function days_to_race(array $race, int $now): int {
        $days = Timezone::daysBetween(Timezone::today($now), (int)($race["datum"] ?? 0));
        return $days < 0 ? -1 : $days;
    }

    private static function service_field(string $service): string {
        return $service === static::$TRANSPORT ? "transport" : "ubytovani";
    }
}
