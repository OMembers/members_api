<?php
// /finances routes: overview, history, detail, claims (#17: owner, payer via chief_pay, finance),
// payment update / delete / import (finance policies).

$t = $tokens["e2e"];

// payments 9301-9349 (9399 is created by race.php)
$payment = function (int $id, int $user, int $amount, array $fields = []) {
    $fields += ["id" => $id, "id_users_editor" => BIGFIN, "id_users_user" => $user, "id_zavod" => 9101, "amount" => $amount, "date" => "2026-11-01", "note" => "E2E payment $id"];
    $columns = implode(", ", array_map(fn($c) => "`$c`", array_keys($fields)));
    q("INSERT INTO tst_finance ($columns) VALUES (" . implode(", ", array_fill(0, count($fields), "?")) . ")", ...array_values($fields));
};
$payment(9301, MEMBER, -100);
$payment(9302, OVECKA, -200);                       // CHIEF pays for OVECKA (chief_pay)
$payment(9303, MEMBER, 500, ["storno" => 1]);       // cancelled, not counted
$payment(9304, REGISTRATOR, -50);                   // deleted below
$payment(9305, MEMBER, 300, ["id_zavod" => null]);  // updated below
$payment(9306, CHIEF, -10);
$payment(9307, GROUPIE, -30);                      // CHIEF is chief_id, not chief_pay

$total = fn(int $user) => (int)row("SELECT SUM(amount) AS s FROM tst_finance WHERE id_users_user = ? AND storno IS NULL", $user)["s"];

section("finances: overview and history");
[$status] = http("GET", "/e2e/finances/");
check("overview without token -> 401", $status, 401);
[$status, $json] = http("GET", "/e2e/finances/", $t[MEMBER]);
check("GET /finances/: own total without cancelled payments", [$status, $json], [200, [["user_id" => MEMBER, "sort_name" => "e2e_member", "total" => $total(MEMBER)]]]);
[$status, $json] = http("GET", "/e2e/finances/user", $t[CHIEF]);
$totals = array_column($json ?? [], "total", "user_id");
ksort($totals);
check("GET /finances/user: chief sees paid-for members", [$status, $totals], [200, [CHIEF => -10, OVECKA => -200]]);
[$status, $json] = http("GET", "/e2e/finances/user/" . MEMBER, $t[FIN]);
check("finance reads overview of anyone", [$status, $json[0]["total"] ?? null], [200, $total(MEMBER)]);
[$status] = http("GET", "/e2e/finances/user/" . OVECKA, $t[MEMBER]);
check("member cannot read overview of others", $status, 403);
[$status] = http("GET", "/e2e/finances/user/" . OVECKA, $t[CHIEF]);
check("payer cannot read overview of a paid-for member by id", $status, 403);
[$status, $json] = http("GET", "/e2e/finances/user/" . MEMBER, $t[MEMBER]);
check("member reads own overview by id", [$status, (int)($json[0]["user_id"] ?? 0)], [200, MEMBER]);

[$status, $json] = http("GET", "/e2e/finances/history", $t[MEMBER]);
$history = ids($json, "fin_id");
check("history: own payments, cancelled left out", [$status, in_array(9301, $history, true), in_array(9305, $history, true), in_array(9303, $history, true), in_array(9302, $history, true)],
    [200, true, true, false, false]);
$first = array_values(array_filter($json ?? [], fn($p) => (int)$p["fin_id"] === 9301))[0] ?? [];
check("history row: race and editor", [$first["race_name"] ?? null, $first["editor_user_id"] ?? null, $first["race_date"] ?? null],
    ["E2E race 9101", BIGFIN, (new DateTimeImmutable("today +10 days", $TZ))->format("Y-m-d 00:00:00")]);
[, $json] = http("GET", "/e2e/finances/history", $t[CHIEF]);
check("history: payer sees paid-for payments", array_values(array_intersect(ids($json, "fin_id"), [9302, 9306])), [9306, 9302]);

section("finances: detail");
$detail = fn(int $fin, int $as) => http("GET", "/e2e/finances/$fin", $t[$as]);
[$status, $json] = $detail(9301, MEMBER);
check("owner reads detail", [$status, $json["fin_id"] ?? null, $json["amount"] ?? null, $json["race_id"] ?? null, $json["user_sort_name"] ?? null], [200, 9301, -100, 9101, "e2e_member"]);
[$status, $json] = $detail(9305, MEMBER);
check("payment without race", [$status, array_key_exists("race_id", $json ?? []), $json["race_id"] ?? null, $json["race_date"] ?? null], [200, true, null, null]);
check("payer (chief_pay) reads detail", status($detail(9302, CHIEF)), 200);
check("unrelated member -> 403", status($detail(9302, MEMBER)), 403);
check("chief_id alone is not enough -> 403", status($detail(9307, CHIEF)), 403);
check("ovecka cannot read the payer's payment", status($detail(9306, OVECKA)), 403);
check("big manager without finance -> 403", status($detail(9301, BIG)), 403);
check("finance reads any detail", status($detail(9302, FIN)), 200);
check("unknown payment -> 404", status($detail(9349, MEMBER)), 404);
[$status, $json, $raw] = $detail(9349, FIN);
check("unknown payment for finance -> 404", $status, 404);

section("finances: claims");
$claim = fn(int $fin, int $as, array $body) => http("POST", "/e2e/finances/$fin/claim/message", $t[$as], $body);
$claims = fn(int $fin) => rows("SELECT user_id, text FROM tst_claim WHERE payment_id = ? ORDER BY id", $fin);
$claim_flag = fn(int $fin) => row("SELECT claim FROM tst_finance WHERE id = ?", $fin)["claim"];

check("claim without message -> 400", status($claim(9302, OVECKA, [])), 400);
[$status] = $claim(9302, OVECKA, ["message" => "Proč tolik?"]);
check("owner opens a claim", [$status, $claims(9302), $claim_flag(9302)], [200, [["user_id" => OVECKA, "text" => "Proč tolik?"]], 1]);
[$status] = $claim(9302, OVECKA, ["message" => "Proč tolik? (doplněno)"]);
check("owner's next message edits the last own one", [$status, $claims(9302)], [200, [["user_id" => OVECKA, "text" => "Proč tolik? (doplněno)"]]]);
[$status] = $claim(9302, CHIEF, ["message" => "Platím já."]);
check("payer adds a message", [$status, count($claims(9302))], [200, 2]);
[$status] = $claim(9302, FIN, ["message" => "Opraveno."]);
check("finance adds a message", [$status, count($claims(9302))], [200, 3]);
check("unrelated member cannot claim -> 403", [status($claim(9302, MEMBER, ["message" => "x"])), count($claims(9302))], [403, 3]);
check("claim on unknown payment -> 404", status($claim(9349, MEMBER, ["message" => "x"])), 404);

[$status, $json] = http("GET", "/e2e/finances/9302/claim/history", $t[CHIEF]);
check("payer reads claim history", [$status, count($json ?? []), array_values(array_unique(array_map(fn($c) => (int)$c["payment_id"], $json ?? [])))], [200, 3, [9302]]);
check("owner reads claim history", status(http("GET", "/e2e/finances/9302/claim/history", $t[OVECKA])), 200);
check("finance reads claim history", status(http("GET", "/e2e/finances/9302/claim/history", $t[FIN])), 200);
check("unrelated member -> 403", status(http("GET", "/e2e/finances/9302/claim/history", $t[MEMBER])), 403);

check("unrelated member cannot close -> 403", [status(http("POST", "/e2e/finances/9302/claim/close", $t[MEMBER])), $claim_flag(9302)], [403, 1]);
check("payer closes the claim", [status(http("POST", "/e2e/finances/9302/claim/close", $t[CHIEF])), $claim_flag(9302)], [200, 0]);
$claim(9301, MEMBER, ["message" => "x"]);
check("finance closes a claim", [status(http("POST", "/e2e/finances/9301/claim/close", $t[FIN])), $claim_flag(9301)], [200, 0]);
check("owner closes own claim", [status(http("POST", "/e2e/finances/9302/claim/close", $t[OVECKA])), $claim_flag(9302)], [200, 0]);

section("finances: update, delete, import");
$stored_payment = fn(int $fin) => row("SELECT amount, note, date, storno, storno_by, storno_note, claim FROM tst_finance WHERE id = ?", $fin);
$edit = fn(int $fin, int $as, array $body) => http("POST", "/e2e/finances/$fin", $t[$as], $body);
check("member cannot update -> 403", status($edit(9305, MEMBER, ["amount" => 1])), 403);
check("big manager without finance cannot update -> 403", status($edit(9305, BIG, ["amount" => 1])), 403);
check("invalid amount -> 400", status($edit(9305, FIN, ["amount" => "abc"])), 400);
check("invalid date -> 400", status($edit(9305, FIN, ["date" => "2026-13-45"])), 400);
[$status] = $edit(9305, FIN, ["amount" => 250, "note" => "upraveno", "date" => "2026-11-02", "storno" => false]);
check("finance updates a payment", [$status, $stored_payment(9305)],
    [200, ["amount" => 250, "note" => "upraveno", "date" => "2026-11-02", "storno" => null, "storno_by" => null, "storno_note" => null, "claim" => null]]);
[$status] = $edit(9305, FIN, ["storno" => true, "storno_by" => FIN, "storno_date" => "2026-11-03", "storno_note" => "chyba"]);
check("finance cancels a payment", [$status, $stored_payment(9305)["storno"], $stored_payment(9305)["storno_note"]], [200, 1, "chyba"]);
check("cancelled payment drops out of history", in_array(9305, ids(http("GET", "/e2e/finances/history", $t[MEMBER])[1], "fin_id"), true), false);
check("update is in the modify log", row("SELECT 1 AS ok FROM tst_modify_log WHERE `table` = 'tst_finance' AND `action` = 'edit' AND description LIKE 'id=9305|%' AND author = ? LIMIT 1", FIN), ["ok" => 1]);

check("finance only cannot delete -> 403", [status(http("DELETE", "/e2e/finances/9304", $t[FIN])), $total(REGISTRATOR)], [403, -50]);
check("big manager only cannot delete -> 403", status(http("DELETE", "/e2e/finances/9304", $t[BIG])), 403);
check("big manager + finance deletes", [status(http("DELETE", "/e2e/finances/9304", $t[BIGFIN])), row("SELECT 1 FROM tst_finance WHERE id = 9304")], [200, null]);

$today = (new DateTimeImmutable("today", $TZ))->format("Y-m-d");
$import = [
    ["user_id" => REGISTRATOR, "race_id" => 9101, "amount" => -42, "date" => $today, "note" => "E2E import"],
    ["user_id" => REGISTRATOR, "race_id" => 9101, "amount" => "abc", "date" => $today, "note" => "E2E import bad"],
    ["user_id" => REGISTRATOR, "race_id" => 9101, "amount" => -1, "date" => $today],
];
check("finance only cannot import -> 403", status(http("POST", "/e2e/finances/import", $t[FIN], $import)), 403);
check("big manager only cannot import -> 403", status(http("POST", "/e2e/finances/import", $t[BIG], $import)), 403);
[$status, $json] = http("POST", "/e2e/finances/import", $t[BIGFIN], $import);
check("import: valid payment ok, missing note rejected", [$status, $json[0]["ok"] ?? null, $json[2]["ok"] ?? null], [200, true, false]);
check("import rejects an invalid amount", [$json[1]["ok"] ?? null, row("SELECT amount FROM tst_finance WHERE id = ?", (int)($json[1]["id"] ?? 0))],
    [false, null]);
check("invalid amount error names the key", $json[1]["error"] ?? null, "Invalid value for amount.");
$imported = row("SELECT id_users_editor, id_users_user, id_zavod, amount, note, date FROM tst_finance WHERE id = ?", (int)($json[0]["id"] ?? 0));
check("imported payment stored, editor defaults to caller",
    $imported, ["id_users_editor" => BIGFIN, "id_users_user" => REGISTRATOR, "id_zavod" => 9101, "amount" => -42, "note" => "E2E import", "date" => $today]);

section("finances: types");
[$status] = http("GET", "/e2e/finances/types");
check("types without token -> 401", $status, 401);
[$status, $json] = http("GET", "/e2e/finances/types", $t[MEMBER]);
$fixture = array_values(array_filter($json ?? [], fn($type) => $type["id"] >= 9401 && $type["id"] <= 9499));
check("types: any member, fixture types with exact shape", [$status, $fixture],
    [200, [["id" => 9401, "name" => "E2E type A", "description" => "E2E popis A"], ["id" => 9402, "name" => "E2E type B", "description" => ""]]]);
$type_ids = array_column($json ?? [], "id");
$sorted = $type_ids;
sort($sorted);
check("types ordered by id", $type_ids, $sorted);
[$status, $json] = http("GET", "/e2enofin/finances/types", $tokens["e2enofin"][MEMBER]);
check("types: finances disabled -> empty list", [$status, $json], [200, []]);
