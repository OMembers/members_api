<?php
// End-to-end tests against a running API + database (docker-compose.e2e.yml):
//
//   docker compose -f docker-compose.e2e.yml exec api php tests/e2e/run.php
//
// Creates its own users (ids 9001-9004) and races (ids 9101-9199) in both clubs, relative to
// the current time, and removes them first, so it can be re-run on the same database.
// Club "e2e" has the members >= 3.5.2.678 schema (exact deadlines), "e2elegacy" does not.

if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

$API = rtrim(getenv("E2E_API_URL") ?: "http://127.0.0.1/api/debug/3", "/");
$PASSWORD = "e2e-pass";
$TZ = new DateTimeZone("Europe/Prague");

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(getenv("E2E_DB_HOST") ?: "db", getenv("E2E_DB_USER") ?: "root", getenv("E2E_DB_PASSWORD") ?: "e2e-root", getenv("E2E_DB_NAME") ?: "members_test");
$db->set_charset("utf8mb4");

// ---------------------------------------------------------------- helpers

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
    echo "  FAIL $name: expected " . json_encode($expected) . ", got " . json_encode($actual) . "\n";
}

function http(string $method, string $path, ?string $token = null, ?array $body = null): array {
    global $API;
    $headers = ["Accept: application/json"];
    if ($token !== null) $headers[] = "Authorization: Bearer " . $token;
    if ($body !== null) $headers[] = "Content-Type: application/json";

    $context = stream_context_create(["http" => [
        "method" => $method,
        "header" => implode("\r\n", $headers),
        "content" => $body === null ? "" : json_encode($body),
        "ignore_errors" => true,
        "timeout" => 10,
    ]]);
    $raw = file_get_contents($API . $path, false, $context);
    preg_match("#^HTTP/\S+ (\d+)#", $http_response_header[0] ?? "", $m);

    return [(int)($m[1] ?? 0), json_decode($raw, true), $raw];
}

function q(string $sql, ...$params) {
    global $db;
    return $db->execute_query($sql, $params);
}

function row(string $sql, ...$params): ?array {
    return q($sql, ...$params)->fetch_assoc();
}

// Prague local time -> timestamp
function at(string $value): int {
    global $TZ;
    return (new DateTimeImmutable($value, $TZ))->getTimestamp();
}

function iso(int $timestamp): string {
    global $TZ;
    return (new DateTimeImmutable("@" . $timestamp))->setTimezone($TZ)->format(DATE_ATOM);
}

// ---------------------------------------------------------------- fixtures

const MEMBER = 9001;     // plain member
const CHIEF = 9002;      // small manager of OVECKA
const OVECKA = 9003;     // managed by CHIEF
const REGISTRATOR = 9004;

$users = [
    MEMBER => ["e2e_member", 0, 0, 0],
    CHIEF => ["e2e_chief", 0, 2, 0],
    OVECKA => ["e2e_ovecka", CHIEF, 0, 0],
    REGISTRATOR => ["e2e_regs", 0, 0, 1],
];

// the members dump predates mailinfo.notify_type, the API writes it
q("ALTER TABLE tst_xmailinfo ADD COLUMN IF NOT EXISTS notify_type int(11) UNSIGNED NOT NULL DEFAULT 1");
q("ALTER TABLE lgc_xmailinfo ADD COLUMN IF NOT EXISTS notify_type int(11) UNSIGNED NOT NULL DEFAULT 1");
// club "e2e" has the event type columns (members >= the push defaults release), "e2elegacy" does not
q("ALTER TABLE tst_xmailinfo ADD COLUMN IF NOT EXISTS typ0 int(11) UNSIGNED NOT NULL DEFAULT 63");
q("ALTER TABLE tst_xmailinfo ADD COLUMN IF NOT EXISTS push_defaults tinyint(1) UNSIGNED NOT NULL DEFAULT 0");

q("DELETE FROM tst_zavxus WHERE id_zavod BETWEEN 9101 AND 9199 OR id_user BETWEEN 9001 AND 9004");
q("DELETE FROM lgc_zavxus WHERE id_zavod BETWEEN 9101 AND 9199 OR id_user BETWEEN 9001 AND 9004");
q("DELETE FROM tst_zavod WHERE id BETWEEN 9101 AND 9199");
q("DELETE FROM lgc_zavod WHERE id BETWEEN 9101 AND 9199");
q("DELETE FROM tst_xmailinfo WHERE id_user BETWEEN 9001 AND 9004");
q("DELETE FROM lgc_xmailinfo WHERE id_user BETWEEN 9001 AND 9004");
q("DELETE FROM tokens WHERE user_id BETWEEN 9001 AND 9004");
q("DELETE FROM tst_accounts WHERE id BETWEEN 9001 AND 9004");
q("DELETE FROM tst_users WHERE id BETWEEN 9001 AND 9004");

foreach ($users as $id => [$login, $chief, $mng, $regs]) {
    q("INSERT INTO tst_users (id, prijmeni, jmeno, mesto, psc, rc, sort_name, chief_id, chief_pay) VALUES (?, ?, 'E2E', '', '', '', ?, ?, ?)",
        $id, $login, $login, $chief, $chief ?: null);
    q("INSERT INTO tst_accounts (id, id_users, login, heslo, policy_mng, policy_regs) VALUES (?, ?, ?, ?, ?, ?)",
        $id, $id, $login, password_hash(md5($PASSWORD), PASSWORD_DEFAULT), $mng, $regs);
}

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

// ---------------------------------------------------------------- tests

// tokens are per club (each club signs with its own JWT secret)
$tokens = [];
foreach (["e2e", "e2elegacy", "e2enoflag"] as $club) {
    foreach ($users as $id => [$login]) {
        [$status, $json] = http("POST", "/$club/system/login", null, ["username" => $login, "password" => $PASSWORD]);
        $tokens[$club][$id] = $json["access_token"] ?? null;
        check("login $club $login", [$status, (int)($json["user_id"] ?? 0)], [200, $id]);
    }
}
[$status] = http("POST", "/e2e/system/login", null, ["username" => "e2e_member", "password" => "wrong"]);
check("login wrong password", $status, 403);

$signin = fn(string $club, int $race, int $user, int $as, array $body = []) => http("POST", "/$club/race/$race/signin/$user", $tokens[$club][$as],
    $body + ["category" => "H21", "note" => "", "note_internal" => "", "transport" => false, "accommodation" => false]);
$signout = fn(string $club, int $race, int $user, int $as) => http("POST", "/$club/race/$race/signout/$user", $tokens[$club][$as]);
$stored = fn(string $table, int $race, int $user) => row("SELECT kat, termin, transport, sedadel, ubytovani FROM `$table` WHERE id_zavod = ? AND id_user = ?", $race, $user);

echo "\nexact club: race info\n";
[$status, $race] = http("GET", "/e2e/race/9101");
check("detail 200", $status, 200);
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

echo "\nuser contact (directory)\n";
q("UPDATE tst_users SET email = 'ovecka@example.com', adresa = 'Ulice 1', tel_mobil = '+420777000003', hidden = 0 WHERE id = ?", OVECKA);
q("UPDATE tst_users SET hidden = 1 WHERE id = ?", REGISTRATOR);
[$status, $contact] = http("GET", "/e2e/user/" . OVECKA . "/contact", $tokens["e2e"][MEMBER]);
check("member sees another member's contact", [$status, $contact["email"] ?? null, $contact["address"] ?? null, $contact["phone"] ?? null],
    [200, "ovecka@example.com", "Ulice 1", "+420777000003"]);
check("contact has no birth data", array_intersect(["birth_date", "birth_number", "rc", "datum"], array_keys($contact ?? [])), []);
[$status, $list] = http("GET", "/e2e/user/list", $tokens["e2e"][MEMBER]);
$listed = array_column($list ?? [], "phone", "user_id");
check("list has mobile phone, hides hidden members", [$status, $listed[OVECKA] ?? null, array_key_exists(REGISTRATOR, $listed)], [200, "+420777000003", false]);
[$status] = http("GET", "/e2e/user/" . REGISTRATOR . "/contact", $tokens["e2e"][MEMBER]);
check("hidden member -> 404", $status, 404);
[$status] = http("GET", "/e2e/user/" . OVECKA . "/contact");
check("contact without login -> 401", $status, 401);
q("UPDATE tst_users SET hidden = 0 WHERE id = ?", REGISTRATOR);
[$status] = http("GET", "/e2elegacy/user/" . MEMBER . "/contact", $tokens["e2elegacy"][MEMBER]);
check("club without \$g_app_member_contacts: contact -> 404", $status, 404);
[$status, $list] = http("GET", "/e2elegacy/user/list", $tokens["e2elegacy"][MEMBER]);
check("club without \$g_app_member_contacts: list has no phone", [$status, array_key_exists("phone", $list[0] ?? [])], [200, false]);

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

echo "\nnotify settings: event types\n";
$typeValues = fn(?array $json, string $key) => array_map(fn($i) => [$i["id"], $i["value"]], $json[$key] ?? []);
[$status, $json] = http("GET", "/e2e/user/notify", $tokens["e2e"][MEMBER]);
check("user without mailinfo row: GET shows all 5 sports on", [$status, $typeValues($json, "race_types")], [200, [[1, true], [2, true], [4, true], [8, true], [16, true]]]);
check("notify GET lists 6 event types, all on by default", $typeValues($json, "race_event_types"), [[1, true], [2, true], [4, true], [8, true], [16, true], [32, true]]);
check("event type names come from the enum", array_column($json["race_event_types"] ?? [], "name"), ["Závod", "Trénink", "Soustředění", "Sportovní vyšetření", "Nákup oblečení", "Jiné"]);

[$status] = http("POST", "/e2e/user/notify", $tokens["e2e"][MEMBER], ["race_event_types" => 2]);
check("notify POST stores typ0", [$status, (int)row("SELECT typ0 FROM tst_xmailinfo WHERE id_user = ?", MEMBER)["typ0"]], [200, 2]);
[, $json] = http("GET", "/e2e/user/notify", $tokens["e2e"][MEMBER]);
check("notify GET reflects stored typ0", $typeValues($json, "race_event_types"), [[1, false], [2, true], [4, false], [8, false], [16, false], [32, false]]);
[$status] = http("POST", "/e2e/user/notify", $tokens["e2e"][MEMBER], ["race_event_types" => 127]);
check("notify POST clamps race_event_types to the mask", [$status, (int)row("SELECT typ0 FROM tst_xmailinfo WHERE id_user = ?", MEMBER)["typ0"]], [200, 63]);
[$status] = http("POST", "/e2e/user/notify", $tokens["e2e"][MEMBER], ["race_event_types" => 2]);
[$status] = http("POST", "/e2e/user/notify", $tokens["e2e"][MEMBER], ["send_news" => true]);
check("notify POST without race_event_types keeps typ0", [$status, (int)row("SELECT typ0 FROM tst_xmailinfo WHERE id_user = ?", MEMBER)["typ0"]], [200, 2]);

[$status, $json] = http("GET", "/e2elegacy/user/notify", $tokens["e2elegacy"][MEMBER]);
check("legacy club GET has no race_event_types", [$status, array_key_exists("race_event_types", $json ?? [])], [200, false]);
[$status, $json] = http("POST", "/e2elegacy/user/notify", $tokens["e2elegacy"][MEMBER], ["race_event_types" => 2, "send_news" => true]);
check("legacy club POST ignores race_event_types", [$status, $json["pushed"] ?? null], [200, ["active_news"]]);

echo "\npush defaults on first push enable\n";
$mail = fn(int $user, string $table = "tst_xmailinfo") => row("SELECT * FROM `$table` WHERE id_user = ?", $user);
$enable = fn(string $club, int $user, array $extra = []) => http("POST", "/$club/system/device/fcm_token", $tokens[$club][$user], ["token" => "e2e-fcm-$user"] + $extra);
$pick = fn(?array $r, array $cols) => $r === null ? null : array_map(fn($c) => (int)$r[$c], array_combine($cols, $cols));
$cols = ["notify_type", "active_news", "active_tf", "active_ch", "typ0", "ch_data", "daysbefore", "type", "push_defaults"];
q("DELETE FROM tst_xmailinfo WHERE id_user BETWEEN 9001 AND 9004");

[$status, $json] = $enable("e2e", REGISTRATOR, ["apply_defaults" => true]);
check("first enable without mailinfo row: 200, defaults_applied", [$status, $json["defaults_applied"] ?? null], [200, true]);
check("first enable inserts push-only defaults", $pick($mail(REGISTRATOR), $cols),
    ["notify_type" => 2, "active_news" => 1, "active_tf" => 1, "active_ch" => 1, "typ0" => 22, "ch_data" => 2, "daysbefore" => 3, "type" => 31, "push_defaults" => 1]);
check("token is saved", (bool)row("SELECT 1 FROM tokens WHERE user_id = ? AND fcm_token = ?", REGISTRATOR, "e2e-fcm-" . REGISTRATOR), true);

[, $json] = http("POST", "/e2e/user/notify", $tokens["e2e"][REGISTRATOR], ["race_event_types" => 1]);
[$status, $json] = $enable("e2e", REGISTRATOR, ["apply_defaults" => true]);
check("second enable changes nothing", [$status, $json["defaults_applied"] ?? null, $pick($mail(REGISTRATOR), ["typ0", "push_defaults"])], [200, false, ["typ0" => 1, "push_defaults" => 1]]);

// mail user with race reminders: T|S|N added, daysbefore/type kept, mail bit kept
q("INSERT INTO tst_xmailinfo (id_user, email, daysbefore, type, active_tf, typ0, notify_type) VALUES (?, 'a@b.cz', 7, 3, 1, 1, 1)", CHIEF);
[, $json] = $enable("e2e", CHIEF, ["apply_defaults" => true]);
check("existing race reminders get T|S|N added, not replaced", [$json["defaults_applied"] ?? null, $pick($mail(CHIEF), $cols)],
    [true, ["notify_type" => 3, "active_news" => 1, "active_tf" => 1, "active_ch" => 1, "typ0" => 23, "ch_data" => 2, "daysbefore" => 7, "type" => 3, "push_defaults" => 1]]);

// changes-only user: reminders were off, so they start from defaults, typ0 widened not narrowed
q("INSERT INTO tst_xmailinfo (id_user, email, daysbefore, type, active_tf, active_ch, ch_data, typ0, notify_type) VALUES (?, 'c@d.cz', 9, 1, 0, 1, 4, 16, 1)", OVECKA);
[, $json] = $enable("e2e", OVECKA, ["apply_defaults" => true]);
check("changes-only user: reminders stay off, typ0 T|S|N added, ch_data kept", [$json["defaults_applied"] ?? null, $pick($mail(OVECKA), $cols)],
    [true, ["notify_type" => 3, "active_news" => 1, "active_tf" => 0, "active_ch" => 1, "typ0" => 22, "ch_data" => 6, "daysbefore" => 9, "type" => 1, "push_defaults" => 1]]);

// row producing no mail at all: the mail bit is cleared; any active mail category keeps it
q("DELETE FROM tst_xmailinfo WHERE id_user = ?", MEMBER);
q("INSERT INTO tst_xmailinfo (id_user, email, active_news, active_tf, active_ch, active_fin, active_finf, active_rg, notify_type) VALUES (?, 'e@f.cz', 0, 0, 0, 0, 0, 0, 1)", MEMBER);
$enable("e2e", MEMBER, ["apply_defaults" => true]);
check("existing row with nothing on: mail bit cleared", (int)$mail(MEMBER)["notify_type"], 2);
q("DELETE FROM tst_xmailinfo WHERE id_user = ?", MEMBER);
q("INSERT INTO tst_xmailinfo (id_user, email, active_news, active_tf, active_ch, active_fin, notify_type) VALUES (?, 'e@f.cz', 0, 0, 0, 1, 1)", MEMBER);
$enable("e2e", MEMBER, ["apply_defaults" => true]);
check("existing row with finances on: mail bit kept", (int)$mail(MEMBER)["notify_type"], 3);

// reminders turned on from off also reset the rankings filter
q("DELETE FROM tst_xmailinfo WHERE id_user = ?", MEMBER);
q("INSERT INTO tst_xmailinfo (id_user, email, active_tf, active_ch, sub_type, notify_type) VALUES (?, 'e@f.cz', 0, 0, 8, 1)", MEMBER);
$enable("e2e", MEMBER, ["apply_defaults" => true]);
check("reminders off to on resets sub_type", $pick($mail(MEMBER), ["active_tf", "sub_type", "daysbefore", "type"]), ["active_tf" => 1, "sub_type" => 0, "daysbefore" => 3, "type" => 31]);

// repeated calls never duplicate the mailinfo row (MyISAM: no unique key on id_user)
q("DELETE FROM tst_xmailinfo WHERE id_user = ?", MEMBER);
$enable("e2e", MEMBER, ["apply_defaults" => true]);
$enable("e2e", MEMBER, ["apply_defaults" => true]);
check("two enables create exactly one mailinfo row", (int)row("SELECT COUNT(*) AS c FROM tst_xmailinfo WHERE id_user = ?", MEMBER)["c"], 1);
check("pre-existing row is not duplicated by enable", (int)row("SELECT COUNT(*) AS c FROM tst_xmailinfo WHERE id_user = ?", CHIEF)["c"], 1);

// without apply_defaults (old app) nothing changes
q("DELETE FROM tst_xmailinfo WHERE id_user = ?", MEMBER);
[$status, $json] = $enable("e2e", MEMBER);
check("without apply_defaults nothing changes", [$status, $json["defaults_applied"] ?? null, $mail(MEMBER)], [200, false, null]);
[$status, $json] = $enable("e2e", MEMBER, ["apply_defaults" => false]);
check("apply_defaults=false nothing changes", [$status, $json["defaults_applied"] ?? null, $mail(MEMBER)], [200, false, null]);

// club with the setting off (same tables, columns present)
[$status, $json] = $enable("e2enoflag", MEMBER, ["apply_defaults" => true]);
check("club with g_push_defaults_enabled off: nothing", [$status, $json["defaults_applied"] ?? null, $mail(MEMBER)], [200, false, null]);
check("club with setting off still saves the token", (bool)row("SELECT 1 FROM tokens WHERE user_id = ? AND fcm_token = ?", MEMBER, "e2e-fcm-" . MEMBER), true);

// legacy club: no push_defaults column
q("DELETE FROM lgc_xmailinfo WHERE id_user = ?", MEMBER);
[$status, $json] = $enable("e2elegacy", MEMBER, ["apply_defaults" => true]);
check("legacy club without column: token saved, no error", [$status, $json["defaults_applied"] ?? null, $mail(MEMBER, "lgc_xmailinfo")], [200, false, null]);

[$status] = $enable("e2e", MEMBER, ["apply_defaults" => "maybe"]);
check("invalid apply_defaults is rejected", $status, 400);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
