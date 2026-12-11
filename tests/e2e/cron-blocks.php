<?php
// Cron push content against the e2e database (run inside the api container, after run.php):
//   docker compose -f docker-compose.e2e.yml exec api php tests/e2e/cron-blocks.php
// Checks which races a subscriber is reminded about and the push texts, without sending anything.

if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

require __DIR__ . "/../../manifest.php";
require \Manifest::$libraries_directory . "/autoload_Pecee.php";
require \Manifest::$core_directory . "/exceptions.php";
require __DIR__ . "/../../index/versions/3/boilerplate/session.php";
require __DIR__ . "/../../index/versions/3/boilerplate/clubs.php";
require __DIR__ . "/../../index/versions/3/boilerplate/cron/blocks.php";

use Api\ContentNewsBlock;
use Api\ContentRacesBlock;
use Api\Database;
use Api\Tables;
use Api\Timezone;

Api\Clubs::import("e2e");

$failed = 0;
$passed = 0;
function check(string $name, $actual, $expected): void {
    global $failed, $passed;
    if ($actual === $expected) {
        $passed++;
        echo "  ok   $name\n";
        return;
    }
    $failed++;
    echo "  FAIL $name: expected " . json_encode($expected, JSON_UNESCAPED_UNICODE) . ", got " . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n";
}

$tz = new DateTimeZone("Europe/Prague");
$at = fn($v) => (new DateTimeImmutable($v, $tz))->getTimestamp();

Database::query("DELETE FROM `" . Tables::$TBL_RACE . "` WHERE id BETWEEN 9201 AND 9203");
Database::query("DELETE FROM `" . Tables::$TBL_NEWS . "` WHERE id BETWEEN 9201 AND 9202");
foreach ([9201 => "today +3 days 23:59:59", 9202 => "today +4 days 23:59:59", 9203 => "today +2 days 23:59:59"] as $id => $deadline) {
    Database::query("INSERT INTO `" . Tables::$TBL_RACE . "` (id, nazev, typ, kategorie, poznamka, vedouci, poslano, oddil, modify_flag, prihlasky, prihlasky1, datum)
        VALUES (?, ?, 'ob', 'H21', '', 0, 0, 'E2E', 0, 1, ?, ?)", $id, "E2E cron $id", $at($deadline), $at("today +10 days"));
}
Database::query("INSERT INTO `" . Tables::$TBL_NEWS . "` (id, datum, nadpis, text, internal, modify_flag) VALUES
    (9201, ?, 'Trénink', '<p>Sraz <b>v 17:00</b>&nbsp;u&nbsp;tramvaje.</p><p>Vezměte si čelovky &amp; buzoly.</p>', 0, 1),
    (9202, ?, 'Výbor', '<p>tajné</p>', 1, 1)", time(), time());

$subscriber = [
    "id_user" => 9001, "active_news" => 1, "active_tf" => 1, "active_rg" => 0, "active_ch" => 0,
    "active_fin" => 0, "active_finf" => 0, "daysbefore" => 3, "type" => 0xFFFF, "sub_type" => 0, "ch_data" => 0, "fin_type" => 0, "fin_limit" => 0,
];

echo "\ndeadline reminder (daysbefore = 3, like the members web mail)\n";
$races = new ContentRacesBlock($subscriber);
$ids = array_map(fn($r) => (int)$r["id"], array_filter($races->select_reminder_registration, fn($r) => $r["id"] >= 9201 && $r["id"] <= 9203));
check("only the race 3 calendar days ahead", array_values($ids), [9201]);
$push = array_values(array_filter($races->export_notify(), fn($c) => str_contains($c->content["message"]["notification"]["title"], "E2E cron 9201")));
check("one race push", count($push), 1);

echo "\nevent type filter (typ0)\n";
// race 9201 is a normal race (typ0 Z), 9204 a training (typ0 T), 9205 has an empty typ0
$typ0_ok = (bool)Database::fetch_assoc_all("SHOW COLUMNS FROM `" . Tables::$TBL_RACE . "` LIKE 'typ0'");
check("race table has typ0 column", $typ0_ok, true);
Database::query("DELETE FROM `" . Tables::$TBL_RACE . "` WHERE id BETWEEN 9204 AND 9206");
foreach ([9204 => "T", 9205 => "", 9206 => "Z"] as $id => $typ0) {
    Database::query("INSERT INTO `" . Tables::$TBL_RACE . "` (id, nazev, typ, typ0, kategorie, poznamka, vedouci, poslano, oddil, modify_flag, prihlasky, prihlasky1, datum)
        VALUES (?, ?, 'ob', ?, 'H21', '', 0, 0, 'E2E', ?, 1, ?, ?)", $id, "E2E cron $id", $typ0, $id === 9206 ? 2 : 0, $at("today +3 days 23:59:59"), $at("today +10 days"));
}
ContentRacesBlock::$data = null; // reload with the new rows
$tf = function (array $override) use ($subscriber) {
    $races = new ContentRacesBlock(array_merge($subscriber, $override));
    return array_values(array_filter(array_map(fn($r) => (int)$r["id"], $races->select_reminder_registration), fn($id) => $id >= 9201 && $id <= 9206));
};
$ch = function (array $override) use ($subscriber) {
    $races = new ContentRacesBlock(array_merge($subscriber, ["active_tf" => 0, "active_ch" => 1, "ch_data" => 0xFF], $override));
    return array_values(array_filter(array_map(fn($r) => (int)$r["id"], $races->select_changes), fn($id) => $id >= 9201 && $id <= 9206));
};
check("typ0 mask keeps training, drops race", $tf(["typ0" => 2]), [9204]);
check("empty typ0 counts as race", $tf(["typ0" => 1]), [9201, 9205, 9206]);
check("typ0 = all keeps everything", $tf(["typ0" => 63]), [9201, 9204, 9205, 9206]);
check("typ0 = 0 keeps nothing", $tf(["typ0" => 0]), []);
check("subscriber row without typ0 column is not filtered", $tf([]), [9201, 9204, 9205, 9206]);
check("added race filtered by typ0", $ch(["typ0" => 1]), [9206]);
check("added race dropped by typ0 mask for trainings", $ch(["typ0" => 2]), []);
check("changes: row without typ0 not filtered", $ch([]), [9206]);
check("matchRaceType0 null mask", ContentRacesBlock::matchRaceType0("T", null), true);
check("matchRaceType0 unknown value is race", ContentRacesBlock::matchRaceType0("X", 1), true);
check("matchRaceType0 null race typ0 is race", ContentRacesBlock::matchRaceType0(null, 2), false);
Database::query("DELETE FROM `" . Tables::$TBL_RACE . "` WHERE id BETWEEN 9204 AND 9206");

echo "\nnews push\n";
$news = new ContentNewsBlock($subscriber);
$texts = [];
foreach ($news->export_notify() as $content) {
    $texts[$content->content["message"]["notification"]["title"]] = $content->content["message"]["notification"]["body"];
}
check("plain text body", $texts["Novinka: Trénink"] ?? null, "Sraz v 17:00 u tramvaje. Vezměte si čelovky & buzoly.");
check("internal news hidden", $texts["Novinka: Výbor"] ?? null, "Interní novinka, přečti si ji v přihláškovém systému.");
check("long text shortened", mb_strlen(Api\notify_plain_text(str_repeat("slovo ", 100))), 180);

Database::query("DELETE FROM `" . Tables::$TBL_RACE . "` WHERE id BETWEEN 9201 AND 9203");
Database::query("DELETE FROM `" . Tables::$TBL_NEWS . "` WHERE id BETWEEN 9201 AND 9202");

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
