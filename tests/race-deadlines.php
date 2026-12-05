<?php
// Plain PHP check of registration / service deadlines (#8), exact (members >= 3.5.2.678)
// and legacy rules, with the server running in UTC.
//
//   php tests/race-deadlines.php

namespace Core {
    if (PHP_SAPI !== "cli") {
        http_response_code(404);
        exit;
    }

    // minimal stand-in, the real one needs the router and logging
    class ApiException extends \Exception {}
}

namespace Api {
    require __DIR__ . "/../index/versions/3/boilerplate/race_deadlines.php";

    date_default_timezone_set("UTC");
    Timezone::apply("Europe/Prague");
    Config::$g_enable_race_transport = true;
    Config::$g_enable_race_accommodation = true;

    $at = fn($value) => Timezone::parse($value); // Prague local time
    $D = RaceDeadlines::class;

    // race on Sat 2026-07-11, first deadline Wed 2026-07-01 23:59:59, second Sun 2026-07-05 23:59:59
    $exact = [
        "datum" => $at("2026-07-11"), "cancelled" => 0, "prihlasky" => 2,
        "prihlasky1" => $at("2026-07-01 23:59:59"), "prihlasky2" => $at("2026-07-05 23:59:59"),
        "prihlasky3" => 0, "prihlasky4" => 0, "prihlasky5" => 0,
        "transport" => 1, "transport_do" => null, "ubytovani" => 1, "ubytovani_do" => $at("2026-06-28 20:00:00"),
    ];
    // same race on a club that did not upgrade: deadlines are local midnights of the last day
    $legacy = $exact;
    unset($legacy["transport_do"], $legacy["ubytovani_do"]);
    $legacy["prihlasky1"] = $at("2026-07-01");
    $legacy["prihlasky2"] = $at("2026-07-05");

    $entry = ["termin" => 1, "transport" => 1, "sedadel" => null, "ubytovani" => 1];

    $throws = function (callable $fn) {
        try {
            $fn();
            return false;
        } catch (\Core\ApiException $e) {
            return $e->getCode();
        }
    };

    $cases = [
        "exact detected" => [$D::is_exact($exact), true],
        "legacy detected" => [$D::is_exact($legacy), false],

        // exact: closed at the deadline instant
        "exact term 1 before" => [$D::registration_term($exact, $at("2026-07-01 23:59:58")), 1],
        "exact term 2 at deadline 1" => [$D::registration_term($exact, $at("2026-07-01 23:59:59")), 2],
        "exact closed at deadline 2" => [$D::registration_term($exact, $at("2026-07-05 23:59:59")), 0],
        "exact close moment" => [$D::registration_close($exact, 1), $at("2026-07-01 23:59:59")],

        // legacy: open until midnight + 25 h (inclusive), i.e. 01:00 on the next day
        "legacy term 1 next day 01:00" => [$D::registration_term($legacy, $at("2026-07-02 01:00:00")), 1],
        "legacy term 2 next day 01:00:01" => [$D::registration_term($legacy, $at("2026-07-02 01:00:01")), 2],
        "legacy closed" => [$D::registration_term($legacy, $at("2026-07-06 01:00:01")), 0],
        "legacy close moment" => [$D::registration_close($legacy, 1), $at("2026-07-02 01:00:01")],

        // race-day cutoff: legacy always, exact only without deadlines
        "legacy race day closed" => [$D::registration_term(["prihlasky1" => $at("2026-07-11")] + $legacy, $at("2026-07-11 08:00")), 0],
        "exact deadline on race day" => [$D::registration_term(["prihlasky" => 1, "prihlasky1" => $at("2026-07-11 09:00")] + $exact, $at("2026-07-11 08:00")), 1],
        "exact no deadline, day before" => [$D::registration_term(["prihlasky" => 0] + $exact, $at("2026-07-10 23:00")), 1],
        "exact no deadline, race day" => [$D::registration_term(["prihlasky" => 0] + $exact, $at("2026-07-11 00:00")), 0],
        "cancelled closed" => [$D::registration_term(["cancelled" => 1] + $exact, $at("2026-06-01")), 0],

        // service deadlines: own (accommodation) or inherited from prihlasky1 (transport)
        "transport deadline inherited" => [$D::service_deadline($exact, "transport"), $at("2026-07-01 23:59:59")],
        "accommodation own deadline" => [$D::service_deadline($exact, "accommodation"), $at("2026-06-28 20:00:00")],
        "accommodation closed" => [$D::service_open($exact, "accommodation", $at("2026-06-28 20:00:00")), false],
        "transport open" => [$D::service_open($exact, "transport", $at("2026-06-30")), true],
        "transport closed in term 2" => [$D::service_open($exact, "transport", $at("2026-07-03")), false],
        "auto service not editable" => [$D::service_open(["ubytovani" => 2] + $exact, "accommodation", $at("2026-06-01")), false],
        "auto service no deadline" => [$D::service_deadline(["ubytovani" => 2] + $exact, "accommodation"), 0],
        "legacy no service deadline" => [$D::service_deadline($legacy, "transport"), 0],
        "legacy service follows term" => [$D::service_open($legacy, "transport", $at("2026-07-03")), true],

        "locked booking" => [$D::has_locked_booking($exact, $entry, $at("2026-06-29")), true],
        "no locked booking before" => [$D::has_locked_booking($exact, $entry, $at("2026-06-27")), false],
        "no booking, nothing locked" => [$D::has_locked_booking($exact, ["ubytovani" => 0, "transport" => 0] + $entry, $at("2026-06-29")), false],
        "legacy never locked" => [$D::has_locked_booking($legacy, $entry, $at("2026-07-03")), false],

        // service values
        "open services follow request" => [
            $D::service_values($exact, null, ["transport" => false, "sedadel" => null, "ubytovani" => true], false, $at("2026-06-27")),
            ["transport" => 0, "sedadel" => null, "ubytovani" => 1],
        ],
        "closed service kept" => [
            $D::service_values($exact, $entry, ["transport" => false, "sedadel" => null, "ubytovani" => true], false, $at("2026-06-30")),
            ["transport" => 0, "sedadel" => null, "ubytovani" => 1],
        ],
        "closed service change rejected" => [
            $throws(fn() => $D::service_values($exact, $entry, ["transport" => true, "sedadel" => null, "ubytovani" => false], false, $at("2026-06-30"))),
            409,
        ],
        "staff may change closed service" => [
            $D::service_values($exact, $entry, ["transport" => true, "sedadel" => null, "ubytovani" => false], true, $at("2026-06-30")),
            ["transport" => 1, "sedadel" => null, "ubytovani" => 0],
        ],
        "shared transport seats" => [
            $D::service_values(["transport" => 3] + $exact, null, ["transport" => true, "sedadel" => 3, "ubytovani" => false], false, $at("2026-06-27")),
            ["transport" => 1, "sedadel" => 3, "ubytovani" => 0],
        ],
        "shared transport closed seats change rejected" => [
            $throws(fn() => $D::service_values(["transport" => 3] + $exact, ["sedadel" => 2] + $entry, ["transport" => true, "sedadel" => 3, "ubytovani" => true], false, $at("2026-07-03"))),
            409,
        ],
        "auto service on new entry" => [
            $D::service_values(["transport" => 2] + $exact, null, ["transport" => false, "sedadel" => null, "ubytovani" => false], false, $at("2026-06-27")),
            ["transport" => 1, "sedadel" => null, "ubytovani" => 0],
        ],
    ];

    Config::$g_enable_race_accommodation = false;
    $cases["disabled service ignores request"] = [
        $D::service_values($exact, $entry, ["transport" => true, "sedadel" => null, "ubytovani" => false], false, $at("2026-06-30")),
        ["transport" => 1, "sedadel" => null, "ubytovani" => 1],
    ];
    $cases["disabled service not open"] = [$D::service_open($exact, "accommodation", $at("2026-06-01")), false];

    $failed = 0;
    foreach ($cases as $name => [$actual, $expected]) {
        if ($actual !== $expected) {
            $failed++;
            echo "FAIL $name: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n";
        }
    }

    if ($failed) {
        exit(1);
    }
    echo count($cases) . " deadline cases passed\n";
}
