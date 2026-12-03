<?php
// Plain PHP check of the club timezone helpers (#6): race days are interpreted in the club's
// $g_timezone (default Europe/Prague) regardless of the server default timezone.
//
//   php tests/timezone.php

namespace Api;

if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

require __DIR__ . "/../index/versions/3/boilerplate/timezone.php";

date_default_timezone_set("UTC"); // a server running in UTC must not shift race days
Timezone::apply(null);

$utc = new \DateTimeZone("UTC");
$prague = new \DateTimeZone("Europe/Prague");
$ts = fn($value, $zone) => (new \DateTimeImmutable($value, $zone))->getTimestamp();

$now = $ts("2026-07-01 00:30:00", $prague); // 2026-06-30 22:30 UTC: already 1.7. in Prague
$pragueToday = $ts("2026-07-01", $prague);
$utcToday = $ts("2026-07-01", $utc);

$cases = [
    "apply sets php default" => [date_default_timezone_get(), "Europe/Prague"],
    "today is prague midnight" => [Timezone::today($now), $pragueToday],
    "parse iso date" => [Timezone::parse("2026-07-01"), $pragueToday],
    "format prague" => [Timezone::format($pragueToday, "Y-m-d H:i:s"), "2026-07-01 00:00:00"],
    "format utc midnight" => [Timezone::format($utcToday, "j.n.Y"), "1.7.2026"],
    "same day utc vs prague" => [Timezone::sameDay($utcToday, $pragueToday), true],
    "same day winter" => [Timezone::sameDay($ts("2026-01-15", $utc), $ts("2026-01-15", $prague)), true],
    "next day differs" => [Timezone::sameDay($utcToday, $ts("2026-07-02", $prague)), false],
    "zero vs zero" => [Timezone::sameDay(0, "0"), true],
    "zero vs date" => [Timezone::sameDay(0, $pragueToday), false],
    "days same day (utc stored)" => [Timezone::daysBetween($pragueToday, $utcToday), 0],
    "days tomorrow (utc stored)" => [Timezone::daysBetween($pragueToday, $ts("2026-07-02", $utc)), 1],
    "days yesterday (utc stored)" => [Timezone::daysBetween($pragueToday, $ts("2026-06-30", $utc)), -1],
    "days across spring dst" => [Timezone::daysBetween($ts("2026-03-28", $prague), $ts("2026-03-30", $prague)), 2],
    "days across autumn dst" => [Timezone::daysBetween($ts("2026-10-24", $prague), $ts("2026-10-26", $prague)), 2],
];

Timezone::apply("UTC");
$cases["configured utc"] = [Timezone::parse("2026-07-01"), $utcToday];
Timezone::apply("Bad/Zone"); // invalid config falls back to Europe/Prague (logged)
$cases["invalid zone falls back"] = [Timezone::parse("2026-07-01"), $pragueToday];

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
echo count($cases) . " timezone cases passed\n";
