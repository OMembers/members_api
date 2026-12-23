<?php
// Race routes: /races, /race/{id}, redirect, relations, signin/signout (deadlines), notify, payments.
// Races 9101-9119 (club "e2e", exact deadlines) and 9151-9159 (club "e2elegacy", legacy deadlines).

function race(string $table, int $id, array $fields): void {
    $fields += [
        "id" => $id, "nazev" => "E2E race $id", "typ" => "ob", "kategorie" => "H21;D21", "poznamka" => "",
        "vedouci" => 0, "poslano" => 0, "modify_flag" => 0, "oddil" => "E2E",
        "prihlasky" => 1, "transport" => 0, "ubytovani" => 0, "cancelled" => 0,
    ];
    $columns = implode(", ", array_map(fn($c) => "`$c`", array_keys($fields)));
    $marks = implode(", ", array_fill(0, count($fields), "?"));
    q("INSERT INTO `$table` ($columns) VALUES ($marks)", ...array_values($fields));
}

function entry(string $table, int $race, int $user, array $fields = []): void {
    $fields += ["id_zavod" => $race, "id_user" => $user, "kat" => "H21", "termin" => 1, "transport" => 0, "ubytovani" => 0];
    $columns = implode(", ", array_map(fn($c) => "`$c`", array_keys($fields)));
    $marks = implode(", ", array_fill(0, count($fields), "?"));
    q("INSERT INTO `$table` ($columns) VALUES ($marks)", ...array_values($fields));
}

$now = time();
$today = at("today");
$h = 3600;
$d = 86400;

// exact club (tst_zavod)
race("tst_zavod", 9101, ["datum" => at("today +10 days"), "prihlasky1" => $now + 3 * $d,
    "transport" => 1, "ubytovani" => 1, "ubytovani_do" => $now - $h]);          // open, accommodation closed
race("tst_zavod", 9102, ["datum" => at("today +10 days"), "prihlasky1" => $now - $h,
    "transport" => 1, "transport_do" => $now + 2 * $d]);                          // closed, transport open
race("tst_zavod", 9103, ["datum" => at("today +10 days"), "prihlasky" => 2,
    "prihlasky1" => $now - $h, "prihlasky2" => $now + 3 * $d]);                   // second term
race("tst_zavod", 9104, ["datum" => $today, "prihlasky" => 0]);                   // race today, no deadline
race("tst_zavod", 9105, ["datum" => $today, "prihlasky1" => $now + $h]);          // deadline later on race day
race("tst_zavod", 9106, ["datum" => at("today +10 days"), "prihlasky1" => $now + 3 * $d, "cancelled" => 1]);
race("tst_zavod", 9107, ["datum" => at("today +10 days"), "prihlasky1" => $now + 3 * $d,
    "transport" => 3]);                                                           // shared transport

// legacy club (lgc_zavod): deadlines are local midnights, open until +25 h
race("lgc_zavod", 9151, ["datum" => at("today +10 days"), "prihlasky1" => $today]);          // last day today
race("lgc_zavod", 9152, ["datum" => at("today +10 days"), "prihlasky1" => at("today -2 days")]);
race("lgc_zavod", 9153, ["datum" => $today, "prihlasky" => 0]);                              // race today

$signin = fn(string $club, int $race, int $user, int $as, array $body = []) => http("POST", "/$club/race/$race/signin/$user", $tokens[$club][$as],
    $body + ["category" => "H21", "note" => "", "note_internal" => "", "transport" => false, "accommodation" => false]);
$signout = fn(string $club, int $race, int $user, int $as) => http("POST", "/$club/race/$race/signout/$user", $tokens[$club][$as]);
$stored = fn(string $table, int $race, int $user) => row("SELECT kat, termin, transport, sedadel, ubytovani FROM `$table` WHERE id_zavod = ? AND id_user = ?", $race, $user);

echo "\nexact club: race info\n";
[$status, $race] = http("GET", "/e2e/race/9101");
check("detail 200", $status, 200);
check("sport from typ", $race["sport"] ?? null, "OB");
check("entry_term open", $race["entry_term"] ?? null, 1);
check("entry_deadlines exact", $race["entry_deadlines"] ?? null, [iso($now + 3 * $d)]);
check("transport open, inherits prihlasky1", [$race["transport_open"] ?? null, $race["transport_deadline"] ?? null], [true, iso($now + 3 * $d)]);
check("accommodation closed, own deadline", [$race["accommodation_open"] ?? null, $race["accommodation_deadline"] ?? null], [false, iso($now - $h)]);
[, $race] = http("GET", "/e2e/race/9102");
check("closed registration, transport open", [$race["entry_term"] ?? null, $race["transport_open"] ?? null], [0, true]);

echo "\nexact club: sign in\n";
[$status] = $signin("e2e", 9101, MEMBER, MEMBER, ["transport" => true]);
check("member signs in", $status, 200);
check("stored entry", $stored("tst_zavxus", 9101, MEMBER), ["kat" => "H21", "termin" => 1, "transport" => 1, "sedadel" => null, "ubytovani" => 0]);
[$status] = $signin("e2e", 9101, MEMBER, MEMBER, ["transport" => true, "accommodation" => true]);
check("closed accommodation change -> 409", $status, 409);
// registrators (like everyone) act only for themselves and their ovečky (require_managing_this_user)
[$status] = $signin("e2e", 9101, MEMBER, REGISTRATOR);
check("registrator cannot sign in other members", $status, 403);
[$status] = $signin("e2e", 9101, REGISTRATOR, REGISTRATOR, ["accommodation" => true]);
check("registrator books closed accommodation", [$status, $stored("tst_zavxus", 9101, REGISTRATOR)["ubytovani"] ?? null], [200, 1]);

[$status] = $signin("e2e", 9102, MEMBER, MEMBER);
check("new entry after deadline -> 404", $status, 404);
entry("tst_zavxus", 9102, MEMBER);
[$status] = $signin("e2e", 9102, MEMBER, MEMBER, ["category" => "D21", "transport" => true]);
check("after deadline: open transport changes", $status, 200);
check("after deadline: category kept", $stored("tst_zavxus", 9102, MEMBER), ["kat" => "H21", "termin" => 1, "transport" => 1, "sedadel" => null, "ubytovani" => 0]);

entry("tst_zavxus", 9103, MEMBER, ["termin" => 1]);
[$status] = $signin("e2e", 9103, MEMBER, MEMBER, ["category" => "D21"]);
check("own entry from closed term 1 not editable", $status, 404);
entry("tst_zavxus", 9103, OVECKA, ["termin" => 1]);
[$status] = $signin("e2e", 9103, OVECKA, CHIEF, ["category" => "D21"]);
check("chief edits ovecka entry, moves to term 2", [$status, $stored("tst_zavxus", 9103, OVECKA)["termin"] ?? null], [200, 2]);
[$status] = $signin("e2e", 9103, OVECKA, MEMBER);
check("member cannot sign in someone else", $status, 403);

[$status] = $signin("e2e", 9104, MEMBER, MEMBER);
check("race today without deadline -> 404", $status, 404);
[$status] = $signin("e2e", 9105, MEMBER, MEMBER);
check("deadline later on race day -> open", $status, 200);
[$status] = $signin("e2e", 9106, MEMBER, MEMBER);
check("cancelled race -> 404", $status, 404);

[$status] = $signin("e2e", 9107, MEMBER, MEMBER, ["transport" => true, "transport_shared" => 3]);
check("shared transport seats", [$status, $stored("tst_zavxus", 9107, MEMBER)], [200, ["kat" => "H21", "termin" => 1, "transport" => 1, "sedadel" => 3, "ubytovani" => 0]]);

echo "\nexact club: sign out\n";
[$status] = $signout("e2e", 9103, MEMBER, MEMBER);
check("own entry from closed term -> 409", $status, 409);
entry("tst_zavxus", 9101, OVECKA, ["ubytovani" => 1]);
[$status] = $signout("e2e", 9101, OVECKA, CHIEF);
check("booking past its deadline -> 409", $status, 409);
[$status] = $signout("e2e", 9101, REGISTRATOR, REGISTRATOR);
check("registrator signs out despite booking", [$status, $stored("tst_zavxus", 9101, REGISTRATOR)], [200, null]);
[$status] = $signout("e2e", 9105, MEMBER, MEMBER);
check("member signs out in open term", [$status, $stored("tst_zavxus", 9105, MEMBER)], [200, null]);
[$status] = $signout("e2e", 9105, MEMBER, MEMBER);
check("signing out again does nothing", $status, 200);

echo "\nlegacy club\n";
[, $race] = http("GET", "/e2elegacy/race/9151");
check("legacy closes at +25 h", [$race["entry_term"] ?? null, $race["entry_deadlines"] ?? null], [1, [iso($today + 25 * $h + 1)]]);
check("legacy has no service deadline", [array_key_exists("transport_deadline", $race ?? []), $race["transport_deadline"] ?? null, $race["accommodation_deadline"] ?? null], [true, null, null]);
[$status] = $signin("e2elegacy", 9151, MEMBER, MEMBER);
check("legacy sign in on the last day", [$status, $stored("lgc_zavxus", 9151, MEMBER)["termin"] ?? null], [200, 1]);
[$status] = $signin("e2elegacy", 9152, MEMBER, MEMBER);
check("legacy closed -> 404", $status, 404);
[$status] = $signin("e2elegacy", 9153, MEMBER, MEMBER);
check("legacy race day -> 404", $status, 404);
entry("lgc_zavxus", 9152, OVECKA);
[$status] = $signout("e2elegacy", 9152, OVECKA, CHIEF);
check("legacy sign out after deadline -> 409", $status, 409);
[$status] = $signout("e2elegacy", 9151, MEMBER, MEMBER);
check("legacy sign out in term", $status, 200);

echo "\ntimezone (API server in " . date_default_timezone_get() . ", club Europe/Prague)\n";
$todayIso = (new DateTimeImmutable("today", $TZ))->format("Y-m-d");
[, $race] = http("GET", "/e2e/race/9105");
check("race day is the Prague date", $race["dates"] ?? null, [$todayIso]);
[, $races] = http("GET", "/e2e/races?from_date=" . $todayIso);
$ids = array_map(fn($r) => (int)$r["race_id"], $races ?? []);
check("from_date includes today's race", in_array(9105, $ids, true), true);
[, $races] = http("GET", "/e2e/races?from_date=" . (new DateTimeImmutable("tomorrow", $TZ))->format("Y-m-d"));
$ids = array_map(fn($r) => (int)$r["race_id"], $races ?? []);
check("from_date tomorrow excludes it", in_array(9105, $ids, true), false);


section("race: routes and permissions");
race("tst_zavod", 9108, ["datum" => at("today +20 days"), "prihlasky1" => $now + 5 * $d, "vedouci" => CHIEF, "odkaz" => "example.org/race"]);
entry("tst_zavxus", 9108, MEMBER, ["kat" => "D21"]);
entry("tst_zavxus", 9108, OVECKA);

[$status, $json] = http("GET", "/e2e/race/");
check("GET /race/ without id -> 404", $status, 404);
[$status] = http("GET", "/e2e/race/9199");
check("unknown race -> 404", $status, 404);
[$status, $race] = http("GET", "/e2e/race/9108");
check("detail: leader, link with protocol, categories",
    [$status, $race["leader"]["user_id"] ?? null, $race["link"] ?? null, $race["categories"] ?? null],
    [200, CHIEF, "http://example.org/race", ["H21", "D21"]]);
$everyone = array_column($race["everyone"] ?? [], "category", "user_id");
check("detail: everyone lists entries", [$everyone[MEMBER] ?? null, $everyone[OVECKA] ?? null, count($everyone)], ["D21", "H21", 2]);

[$status, , , $headers] = http("GET", "/e2e/race/9108/redirect", null, null, false);
$location = implode("\n", array_filter($headers, fn($h) => stripos($h, "Location:") === 0));
check("redirect -> 302 to the members race page", [$status, str_contains($location, "race_info_show.php?id_zav=9108")], [302, true]);

[$status] = http("GET", "/e2e/race/9108/relations");
check("relations without token -> 401", $status, 401);
[$status] = http("GET", "/e2e/race/9108/relations", "not-a-jwt");
check("relations with a broken token -> 401", $status, 401);
[$status, $json] = http("GET", "/e2e/race/9108/relations", $tokens["e2e"][CHIEF]);
$relations = array_column($json ?? [], "is_signed_in", "user_id");
ksort($relations);
check("relations: self and paid-for members (chief_pay), signed-in flag", [$status, array_map("intval", $relations)], [200, [CHIEF => 0, OVECKA => 1]]);
[, $json] = http("GET", "/e2e/race/9108/relations", $tokens["e2e"][MEMBER]);
check("relations: member sees only self", [ids($json, "user_id"), $json[0]["category"] ?? null], [[MEMBER], "D21"]);

[$status, $json] = $signin("e2e", 9108, MEMBER, MEMBER, ["category" => ""]);
check("signin with empty category -> 404", $status, 404);
[$status] = http("POST", "/e2e/race/9108/signin/" . MEMBER, $tokens["e2e"][MEMBER], ["category" => "H21"]);
check("signin without required keys -> 400", $status, 400);
[$status] = $signin("e2e", 9199, MEMBER, MEMBER);
check("signin to unknown race -> 404", $status, 404);
[$status] = $signin("e2e", 9108, ENTRY_LOCKED, ENTRY_LOCKED);
check("signin of entry-locked member -> 403", [$status, $stored("tst_zavxus", 9108, ENTRY_LOCKED)], [403, null]);
[$status] = $signout("e2e", 9108, ENTRY_LOCKED, ENTRY_LOCKED);
check("signout of entry-locked member -> 403", $status, 403);
[$status] = $signout("e2e", 9106, MEMBER, MEMBER);
check("signout from cancelled race -> 404", $status, 404);
[$status] = $signin("e2e", 9108, OVECKA, BIG);
check("big manager cannot sign in members it does not manage", $status, 403);

// notify sends a push through FCM: only the checks before any network call are tested
[$status] = http("POST", "/e2e/race/9108/notify", $tokens["e2e"][MEMBER], ["title" => "t", "body" => "b"]);
check("race notify by member -> 403", $status, 403);
[$status] = http("POST", "/e2e/race/9108/notify", $tokens["e2e"][CHIEF], ["title" => "t", "body" => "b"]);
check("race notify by small manager -> 403", $status, 403);
[$status] = http("POST", "/e2e/race/9108/notify", $tokens["e2e"][BIG], ["body" => "b"]);
check("race notify by big manager without title -> 400", $status, 400);
[$status] = http("POST", "/e2e/race/9108/notify", $tokens["e2e"][BIG], ["title" => "t", "body" => "b", "image" => "not a url"]);
check("race notify with invalid image -> 400", $status, 400);

q("INSERT INTO tst_finance (id, id_users_editor, id_users_user, id_zavod, amount, date, note) VALUES (9399, ?, ?, 9108, -150, CURDATE(), 'E2E race payment')", BIGFIN, MEMBER);
[$status] = http("GET", "/e2e/race/9108/payments", $tokens["e2e"][FIN]);
check("race payments: finance only -> 403", $status, 403);
[$status] = http("GET", "/e2e/race/9108/payments", $tokens["e2e"][BIG]);
check("race payments: big manager only -> 403", $status, 403);
[$status, $json] = http("GET", "/e2e/race/9108/payments", $tokens["e2e"][BIGFIN]);
check("race payments: big manager + finance", [$status, ids($json, "fin_id"), (int)($json[0]["amount"] ?? 0), (int)($json[0]["user_id"] ?? 0)], [200, [9399], -150, MEMBER]);
