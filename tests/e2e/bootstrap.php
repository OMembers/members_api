<?php
// Shared helpers and fixture users for the e2e suite (included by run.php, not run alone).
//
// Fixture id ranges (all removed first, so the suite can be re-run on the same database):
//   users / accounts 9001-9019, races 9101-9199, payments 9301-9399, finance types 9401-9499.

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
$known = [];

function section(string $title): void {
    echo "\n$title\n";
}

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

// A check documenting a known bug in the API: it reports the bug instead of failing the suite.
// When the bug gets fixed the check passes and says so, then turn it into a plain check().
function known_bug(string $name, $actual, $expected, string $bug): void {
    global $passed, $known;
    if ($actual === $expected) {
        $passed++;
        echo "  ok   $name (known bug fixed, use check(): $bug)\n";
        return;
    }
    $known[] = "$name: $bug";
    echo "  BUG  $name: expected " . json_encode($expected, JSON_UNESCAPED_UNICODE) . ", got " . json_encode($actual, JSON_UNESCAPED_UNICODE) . " ($bug)\n";
}

// returns [status, decoded json, raw body, response headers]
function http(string $method, string $path, ?string $token = null, ?array $body = null, bool $follow = true): array {
    global $API;
    $headers = ["Accept: application/json"];
    if ($token !== null) $headers[] = "Authorization: Bearer " . $token;
    if ($body !== null) $headers[] = "Content-Type: application/json";

    $context = stream_context_create(["http" => [
        "method" => $method,
        "header" => implode("\r\n", $headers),
        "content" => $body === null ? "" : json_encode($body),
        "ignore_errors" => true,
        "follow_location" => $follow ? 1 : 0,
        "timeout" => 10,
    ]]);
    $raw = file_get_contents($API . $path, false, $context);
    preg_match("#^HTTP/\S+ (\d+)#", $http_response_header[0] ?? "", $m);

    return [(int)($m[1] ?? 0), json_decode($raw, true), $raw, $http_response_header ?? []];
}

function q(string $sql, ...$params) {
    global $db;
    return $db->execute_query($sql, $params);
}

function row(string $sql, ...$params): ?array {
    return q($sql, ...$params)->fetch_assoc();
}

function rows(string $sql, ...$params): array {
    return q($sql, ...$params)->fetch_all(MYSQLI_ASSOC);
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

// values of one key of a JSON list, as ints (ids)
function ids(?array $list, string $key): array {
    return array_map(fn($item) => (int)$item[$key], $list ?? []);
}

function sorted_ids(?array $list, string $key): array {
    $ids = ids($list, $key);
    sort($ids);
    return $ids;
}

// [status, decoded json] -> status only, for short checks
function status(array $response): int {
    return $response[0];
}

// ---------------------------------------------------------------- fixtures

const MEMBER = 9001;      // plain member
const CHIEF = 9002;       // small manager of OVECKA (chief_id), pays for OVECKA (chief_pay)
const OVECKA = 9003;      // managed by CHIEF
const REGISTRATOR = 9004; // policy_regs
const FIN = 9005;         // policy_fin
const BIG = 9006;         // big manager (policy_mng = 4)
const SADM = 9007;        // small admin (policy_adm)
const BIGFIN = 9008;      // big manager + finance
const LOCKED = 9009;      // account locked after login
const ENTRY_LOCKED = 9010; // tst_users.entry_locked
const HIDDEN = 9011;      // tst_users.hidden, no account
const GROUPIE = 9012;     // in CHIEF's group (chief_id) but pays alone (chief_pay null), no account

// id => [login, chief_id, policy_mng, policy_regs, policy_fin, policy_adm, extra tst_users columns]
$users = [
    MEMBER => ["e2e_member", 0, 0, 0, 0, 0, ["finance_type" => 9401]],
    CHIEF => ["e2e_chief", 0, 2, 0, 0, 0, []],
    OVECKA => ["e2e_ovecka", CHIEF, 0, 0, 0, 0, []],
    REGISTRATOR => ["e2e_regs", 0, 0, 1, 0, 0, []],
    FIN => ["e2e_fin", 0, 0, 0, 1, 0, []],
    BIG => ["e2e_big", 0, 4, 0, 0, 0, []],
    SADM => ["e2e_sadm", 0, 0, 0, 0, 1, []],
    BIGFIN => ["e2e_bigfin", 0, 4, 0, 1, 0, []],
    LOCKED => ["e2e_locked", 0, 0, 0, 0, 0, []],
    ENTRY_LOCKED => ["e2e_entrylocked", 0, 0, 0, 0, 0, ["entry_locked" => 1]],
    HIDDEN => [null, 0, 0, 0, 0, 0, ["hidden" => 1]],
    GROUPIE => [null, CHIEF, 0, 0, 0, 0, ["chief_pay" => null, "finance_type" => 9499]],
];

$cars = row("SHOW TABLES LIKE 'tst_race_cars'") !== null;
if ($cars) {
    q("DELETE p FROM tst_race_car_people p JOIN tst_race_cars c ON c.id = p.id_car WHERE c.id_zavod BETWEEN 9101 AND 9199");
    q("DELETE FROM tst_race_cars WHERE id_zavod BETWEEN 9101 AND 9199");
}
q("DELETE FROM tst_zavxus WHERE id_zavod BETWEEN 9101 AND 9199 OR id_user BETWEEN 9001 AND 9019");
q("DELETE FROM lgc_zavxus WHERE id_zavod BETWEEN 9101 AND 9199 OR id_user BETWEEN 9001 AND 9019");
q("DELETE FROM tst_zavod WHERE id BETWEEN 9101 AND 9199");
q("DELETE FROM lgc_zavod WHERE id BETWEEN 9101 AND 9199");
q("DELETE FROM tst_claim WHERE payment_id BETWEEN 9301 AND 9399 OR user_id BETWEEN 9001 AND 9019");
q("DELETE FROM tst_finance WHERE id BETWEEN 9301 AND 9399 OR id_users_user BETWEEN 9001 AND 9019");
q("DELETE FROM tst_finance_types WHERE id BETWEEN 9401 AND 9499");
q("DELETE FROM tst_xmailinfo WHERE id_user BETWEEN 9001 AND 9019");
q("DELETE FROM tokens WHERE user_id BETWEEN 9001 AND 9019");
q("DELETE FROM tst_accounts WHERE id BETWEEN 9001 AND 9019");
q("DELETE FROM tst_users WHERE id BETWEEN 9001 AND 9019");

foreach ($users as $id => [$login, $chief, $mng, $regs, $fin, $adm, $extra]) {
    $name = $login ?? "e2e_user$id";
    $fields = $extra + [
        "id" => $id, "prijmeni" => $name, "jmeno" => "E2E", "mesto" => "", "psc" => "", "rc" => "",
        "sort_name" => $name, "chief_id" => $chief, "chief_pay" => $chief ?: null, "email" => "$name@e2e.local",
    ];
    $columns = implode(", ", array_map(fn($c) => "`$c`", array_keys($fields)));
    q("INSERT INTO tst_users ($columns) VALUES (" . implode(", ", array_fill(0, count($fields), "?")) . ")", ...array_values($fields));

    if ($login !== null) {
        q("INSERT INTO tst_accounts (id, id_users, login, heslo, policy_mng, policy_regs, policy_fin, policy_adm) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            $id, $id, $login, password_hash(md5($PASSWORD), PASSWORD_DEFAULT), $mng, $regs, $fin, $adm);
    }
}

q("INSERT INTO tst_finance_types (id, nazev, popis) VALUES (9401, 'E2E type A', 'E2E popis A'), (9402, 'E2E type B', '')");

// tokens are per club (each club signs with its own JWT secret); $devices[club][user] = device uuid
$tokens = [];
$devices = [];
function login(string $club, string $login): array {
    global $PASSWORD;
    return http("POST", "/$club/system/login", null, ["username" => $login, "password" => $PASSWORD, "device_name" => "e2e $login", "app_version" => "e2e"]);
}

section("login (fixture users)");
foreach (["e2e", "e2elegacy", "e2enofin"] as $club) {
    foreach ($users as $id => [$login]) {
        if ($login === null) continue;
        [$status, $json] = login($club, $login);
        $tokens[$club][$id] = $json["access_token"] ?? null;
        $devices[$club][$id] = $json["device"] ?? null;
        check("login $club $login", [$status, (int)($json["user_id"] ?? 0)], [200, $id]);
    }
}
