<?php
// Race cars (/race/{id}/cars, /race/{id}/car/...): transport type 4. Club "e2e" has the tables
// (docker/e2e/db/30-race-cars.sql), club "e2elegacy" does not define them (404).
// Races 9121-9129.

$t = $tokens["e2e"];

race("tst_zavod", 9121, ["datum" => at("today +10 days"), "prihlasky1" => $now + 3 * $d, "transport" => 4]);                    // open
race("tst_zavod", 9122, ["datum" => at("today +10 days"), "prihlasky1" => $now - $h, "transport" => 4, "vedouci" => CHIEF]);  // closed, CHIEF leads
race("tst_zavod", 9123, ["datum" => at("today +10 days"), "prihlasky1" => $now + 3 * $d, "transport" => 4, "cancelled" => 1]);
race("lgc_zavod", 9154, ["datum" => at("today +10 days"), "prihlasky1" => at("today +3 days"), "transport" => 4]);

$list = fn(int $race, int $as) => http("GET", "/e2e/race/$race/cars", $t[$as]);
$add = fn(int $race, int $as, array $body) => http("POST", "/e2e/race/$race/cars", $t[$as], $body);
$car_url = fn(int $race, int $car, string $suffix = "") => "/e2e/race/$race/car/$car" . $suffix;
$car_row = fn(int $car) => row("SELECT id_zavod, id_driver, driver_name, seats, note, depart_place, depart_time, id_created_by FROM tst_race_cars WHERE id = ?", $car);
$people = fn(int $car) => rows("SELECT id_user, name, note, id_added_by FROM tst_race_car_people WHERE id_car = ? ORDER BY id", $car);

section("cars: availability");
[$status] = http("GET", "/e2e/race/9121/cars");
check("cars without token -> 401", $status, 401);
[$status] = http("GET", "/e2elegacy/race/9154/cars", $tokens["e2elegacy"][MEMBER]);
check("club without car tables -> 404", $status, 404);
check("race without car transport -> 400", status($list(9101, MEMBER)), 400);
check("unknown race -> 404", status($list(9199, MEMBER)), 404);
[$status, $json] = $list(9121, MEMBER);
check("empty list of an open race", [$status, $json], [200, ["open" => true, "can_add" => true, "cars" => []]]);

section("cars: add");
check("seats 0 -> 400", status($add(9121, MEMBER, ["seats" => 0])), 400);
check("seats 9 -> 400", status($add(9121, MEMBER, ["seats" => 9])), 400);
check("missing seats -> 400", status($add(9121, MEMBER, [])), 400);
check("driver_user_id and driver_name together -> 400", status($add(9121, MEMBER, ["seats" => 2, "driver_user_id" => MEMBER, "driver_name" => "X"])), 400);
check("blank external driver -> 400", status($add(9121, MEMBER, ["seats" => 2, "driver_name" => "   "])), 400);
check("hidden member as driver -> 404", status($add(9121, MEMBER, ["seats" => 2, "driver_user_id" => HIDDEN])), 404);
check("invalid depart_time -> 400", status($add(9121, MEMBER, ["seats" => 2, "depart_time" => "24.12.2026 6:30"])), 400);

[$status, $json] = $add(9121, MEMBER, ["seats" => 3, "note" => "  od klubovny  ", "depart_place" => "Klubovna", "depart_time" => "2026-12-24T06:30"]);
$member_car = (int)($json["id"] ?? 0);
check("member adds own car", [$status, $car_row($member_car)],
    [200, ["id_zavod" => 9121, "id_driver" => MEMBER, "driver_name" => null, "seats" => 3, "note" => "od klubovny", "depart_place" => "Klubovna", "depart_time" => at("2026-12-24 06:30"), "id_created_by" => MEMBER]]);
check("member already driving -> 409", status($add(9121, MEMBER, ["seats" => 2])), 409);
check("adding a car with that member as driver -> 409", status($add(9121, CHIEF, ["seats" => 2, "driver_user_id" => MEMBER])), 409);
[$status, $json] = $add(9121, CHIEF, ["seats" => 1, "driver_name" => " Externí řidič "]);
$external_car = (int)($json["id"] ?? 0);
check("external driver, trimmed", [$status, $car_row($external_car)["id_driver"], $car_row($external_car)["driver_name"], $car_row($external_car)["id_created_by"]], [200, null, "Externí řidič", CHIEF]);
check("adding to a cancelled race -> 404", status($add(9123, REGISTRATOR, ["seats" => 2])), 404);

section("cars: list");
[$status, $json] = $list(9121, MEMBER);
$cars = array_column($json["cars"] ?? [], null, "id");
check("member sees both cars, can edit own only",
    [$status, count($cars), $cars[$member_car]["can_edit"] ?? null, $cars[$external_car]["can_edit"] ?? null],
    [200, 2, true, false]);
check("car fields", [$cars[$member_car]["driver"] ?? null, $cars[$member_car]["depart_time"] ?? null, $cars[$member_car]["occupied"] ?? null],
    [["user_id" => MEMBER, "name" => "E2E e2e_member"], "2026-12-24T06:30", 0]);
check("external driver name", $cars[$external_car]["driver"] ?? null, ["user_id" => null, "name" => "Externí řidič"]);
[, $json] = $list(9121, REGISTRATOR);
check("race admin (registrator) can edit every car", array_column($json["cars"] ?? [], "can_edit"), [true, true]);

section("cars: edit");
check("other member cannot edit -> 403", status(http("POST", $car_url(9121, $member_car), $t[OVECKA], ["seats" => 4])), 403);
check("edit without seats -> 400", status(http("POST", $car_url(9121, $member_car), $t[MEMBER], ["note" => "x"])), 400);
check("car of another race -> 404", status(http("POST", $car_url(9122, $member_car), $t[REGISTRATOR], ["seats" => 4])), 404);
[$status] = http("POST", $car_url(9121, $member_car), $t[MEMBER], ["seats" => 4, "note" => "nová", "depart_time" => null]);
$car = $car_row($member_car);
check("driver edits seats and note, clears departure time, keeps place", [$status, $car["seats"], $car["note"], $car["depart_time"], $car["depart_place"]], [200, 4, "nová", null, "Klubovna"]);
[$status] = http("POST", $car_url(9121, $member_car), $t[MEMBER], ["seats" => 4]);
check("note left out stays", [$status, $car_row($member_car)["note"]], [200, "nová"]);

section("cars: enrol");
$enrol = fn(int $race, int $car, int $as, array $body = []) => http("POST", "/e2e/race/$race/car/$car/enrol", $t[$as], $body);
[$status, $json] = $enrol(9121, $member_car, OVECKA);
$ovecka_person = (int)($json["id"] ?? 0);
check("member enrols self", [$status, $people($member_car)], [200, [["id_user" => OVECKA, "name" => null, "note" => "", "id_added_by" => OVECKA]]]);
check("already in a car -> 409", status($enrol(9121, $external_car, OVECKA)), 409);
check("driver cannot also ride -> 409", status($enrol(9121, $external_car, MEMBER)), 409);
check("user_id and name together -> 400", status($enrol(9121, $member_car, MEMBER, ["user_id" => REGISTRATOR, "name" => "X"])), 400);
check("hidden member -> 404", status($enrol(9121, $member_car, MEMBER, ["user_id" => HIDDEN])), 404);
check("unknown car -> 404", status($enrol(9121, 999999, MEMBER)), 404);
[$status, $json] = $enrol(9121, $member_car, MEMBER, ["user_id" => REGISTRATOR, "note" => "vzadu"]);
$regs_person = (int)($json["id"] ?? 0);
check("member enrols another member", [$status, $people($member_car)[1] ?? null], [200, ["id_user" => REGISTRATOR, "name" => null, "note" => "vzadu", "id_added_by" => MEMBER]]);
[$status, $json] = $enrol(9121, $external_car, CHIEF, ["name" => "Host"]);
$guest_person = (int)($json["id"] ?? 0);
check("external passenger", [$status, $people($external_car)], [200, [["id_user" => null, "name" => "Host", "note" => "", "id_added_by" => CHIEF]]]);
check("full car -> 409", status($enrol(9121, $external_car, FIN)), 409);
check("seats below passengers -> 409", status(http("POST", $car_url(9121, $member_car), $t[MEMBER], ["seats" => 1])), 409);

[, $json] = $list(9121, OVECKA);
$cars = array_column($json["cars"] ?? [], null, "id");
$removable = array_column($cars[$member_car]["people"] ?? [], "can_remove", "user_id");
check("ovecka can remove self, not others", $removable, [OVECKA => true, REGISTRATOR => false]);
[, $json] = $list(9121, CHIEF);
$cars = array_column($json["cars"] ?? [], null, "id");
$removable = array_column($cars[$member_car]["people"] ?? [], "can_remove", "user_id");
check("small manager can remove own group member", $removable, [OVECKA => true, REGISTRATOR => false]);

section("cars: person edit and remove");
$person = fn(int $car, int $id, int $as, string $suffix = "", array $body = []) => http("POST", "/e2e/race/9121/car/$car/person/$id$suffix", $t[$as], $body);
check("unrelated member cannot edit a person -> 403", status($person($member_car, $regs_person, OVECKA, "", ["note" => "x"])), 403);
[$status] = $person($member_car, $ovecka_person, CHIEF, "", ["note" => "chief note"]);
check("small manager edits own group member's note", [$status, $people($member_car)[0]["note"] ?? null], [200, "chief note"]);
[$status] = $person($member_car, $ovecka_person, OVECKA, "", []);
check("edit without note changes nothing", [$status, $people($member_car)[0]["note"] ?? null], [200, "chief note"]);
check("person of another car -> 404", status($person($external_car, $ovecka_person, REGISTRATOR, "", ["note" => "x"])), 404);
check("unrelated member cannot remove -> 403", [status($person($member_car, $regs_person, OVECKA, "/remove")), count($people($member_car))], [403, 2]);
check("passenger removes self", [status($person($member_car, $ovecka_person, OVECKA, "/remove")), array_column($people($member_car), "id_user")], [200, [REGISTRATOR]]);
check("removed person -> 404", status($person($member_car, $ovecka_person, OVECKA, "/remove")), 404);
check("car creator removes an external passenger", [status($person($external_car, $guest_person, CHIEF, "/remove")), $people($external_car)], [200, []]);

section("cars: closed registration");
[$status, $json] = $list(9122, MEMBER);
check("closed: member cannot add", [$status, $json["open"] ?? null, $json["can_add"] ?? null], [200, false, false]);
check("closed: member add -> 403", status($add(9122, MEMBER, ["seats" => 2])), 403);
[, $json] = $list(9122, CHIEF);
check("closed: race leader can add", $json["can_add"] ?? null, true);
[$status, $json] = $add(9122, CHIEF, ["seats" => 2]);
$closed_car = (int)($json["id"] ?? 0);
check("closed: race leader adds a car", [$status, $car_row($closed_car)["id_driver"] ?? null], [200, CHIEF]);
check("closed: member enrol -> 403", status($enrol(9122, $closed_car, MEMBER)), 403);
check("closed: big manager enrols", status($enrol(9122, $closed_car, BIG)), 200);

section("cars: delete");
check("other member cannot delete -> 403", [status(http("POST", $car_url(9121, $member_car, "/delete"), $t[OVECKA])), $car_row($member_car) !== null], [403, true]);
[$status] = http("POST", $car_url(9121, $member_car, "/delete"), $t[MEMBER]);
check("driver deletes the car with its people", [$status, $car_row($member_car), $people($member_car)], [200, null, []]);
check("finance (race admin) deletes any car", [status(http("POST", $car_url(9122, $closed_car, "/delete"), $t[FIN])), $car_row($closed_car)], [200, null]);
