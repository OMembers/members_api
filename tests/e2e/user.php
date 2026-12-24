<?php
// /user routes: detail, managing, races, profile (+update), policies, devices, notify settings,
// push sending (permission checks only), list, statistics.

$t = $tokens["e2e"];

section("user: detail, managing, races, list");
[$status] = http("GET", "/e2e/user/" . OVECKA);
check("detail without token -> 401", $status, 401);
[$status, $json] = http("GET", "/e2e/user/" . OVECKA, $t[MEMBER]);
check("detail of anyone for any member", [$status, $json["user_id"] ?? null, $json["chief_id"] ?? null, $json["chief_pay"] ?? null, $json["sort_name"] ?? null],
    [200, OVECKA, CHIEF, CHIEF, "e2e_ovecka"]);
[$status] = http("GET", "/e2e/user/9019", $t[MEMBER]);
check("detail of unknown user -> 404", $status, 404);

[$status, $json] = http("GET", "/e2e/user/" . CHIEF . "/managing", $t[MEMBER]);
check("managing of a user: self + chief_id members", [$status, sorted_ids($json, "user_id")], [200, [CHIEF, OVECKA, GROUPIE]]);
[$status, $json] = http("GET", "/e2e/user/managing", $t[CHIEF]);
check("my managing", [$status, sorted_ids($json, "user_id")], [200, [CHIEF, OVECKA, GROUPIE]]);
[, $json] = http("GET", "/e2e/user/managing", $t[MEMBER]);
check("my managing of a plain member is only self", ids($json, "user_id"), [MEMBER]);

entry("tst_zavxus", 9101, FIN, ["kat" => "D21"]);
[$status, $json] = http("GET", "/e2e/user/" . FIN . "/races", $t[MEMBER]);
check("races of a user", [$status, $json], [200, [["race_id" => 9101, "name" => "E2E race 9101", "category" => "D21"]]]);

[$status, $json] = http("GET", "/e2e/user/list", $t[MEMBER]);
$listed = ids($json, "user_id");
check("list: visible users, hidden ones left out", [$status, in_array(MEMBER, $listed, true), in_array(HIDDEN, $listed, true)], [200, true, false]);

$list_types = function (string $club, int $as) use ($tokens) {
    [$status, $json] = http("GET", "/$club/user/list", $tokens[$club][$as]);
    $types = [];
    foreach ($json ?? [] as $user) {
        $types[$user["user_id"]] = array_key_exists("finance_type", $user) ? $user["finance_type"] : "missing";
    }
    // array_key_exists, not ??: a null type must not read as "absent"
    return [$status, ...array_map(fn($id) => array_key_exists($id, $types) ? $types[$id] : "absent", [MEMBER, OVECKA, GROUPIE])];
};
check("list finance_type for finance: set / unset / deleted type", $list_types("e2e", FIN), [200, 9401, null, null]);
check("list finance_type for big manager + finance", $list_types("e2e", BIGFIN), [200, 9401, null, null]);
check("list finance_type hidden from a plain member", $list_types("e2e", MEMBER), [200, null, null, null]);
check("list finance_type hidden from big manager without finance", $list_types("e2e", BIG), [200, null, null, null]);
check("list finance_type null when finances disabled", $list_types("e2enofin", FIN), [200, null, null, null]);

section("user: profile");
$profile = fn(int $user, int $as) => http("GET", "/e2e/user/$user/profile", $t[$as]);
[$status, $json] = $profile(MEMBER, MEMBER);
check("own profile", [$status, $json["user_id"] ?? null, $json["email"] ?? null, $json["is_hidden"] ?? null, $json["is_entry_locked"] ?? null],
    [200, MEMBER, "e2e_member@e2e.local", false, false]);
[$status, $json] = http("GET", "/e2e/user/profile", $t[MEMBER]);
check("GET /user/profile", [$status, $json["user_id"] ?? null], [200, MEMBER]);
[, $json] = $profile(MEMBER, MEMBER);
check("own profile has finance_type", $json["finance_type"] ?? "missing", 9401);
[, $json] = $profile(OVECKA, CHIEF);
check("profile finance_type unset -> null", array_key_exists("finance_type", $json ?? []) ? $json["finance_type"] : "missing", null);
[, $json] = $profile(GROUPIE, CHIEF);
check("profile finance_type dangling type -> null (chief reads groupie)", [status($profile(GROUPIE, CHIEF)), array_key_exists("finance_type", $json ?? []) ? $json["finance_type"] : "missing"], [200, null]);
foreach ([BIG => "big manager", SADM => "small admin"] as $who => $label) {
    [, $json] = $profile(MEMBER, $who);
    check("$label reads member profile finance_type", $json["finance_type"] ?? "missing", 9401);
}
[, $json] = http("GET", "/e2enofin/user/profile", $tokens["e2enofin"][MEMBER]);
check("profile finance_type null when finances disabled", array_key_exists("finance_type", $json ?? []) ? $json["finance_type"] : "missing", null);
[$status, $json] = http("GET", "/e2e/user/", $t[MEMBER]);
check("GET /user/ (deprecated)", [$status, $json["user_id"] ?? null], [200, MEMBER]);
check("chief reads ovecka profile", status($profile(OVECKA, CHIEF)), 200);
check("chief cannot read other profiles", status($profile(MEMBER, CHIEF)), 403);
check("member cannot read other profiles", status($profile(OVECKA, MEMBER)), 403);
check("registrator cannot read other profiles", status($profile(MEMBER, REGISTRATOR)), 403);
check("finance cannot read other profiles", status($profile(MEMBER, FIN)), 403);
check("big manager reads any profile", status($profile(MEMBER, BIG)), 200);
check("small admin reads any profile", status($profile(MEMBER, SADM)), 200);
[$status] = $profile(9019, BIG);
check("profile of unknown user -> 404", $status, 404);

$update = fn(int $user, int $as, array $body) => http("POST", "/e2e/user/$user/profile", $t[$as], $body);
$stored_user = fn(int $user) => row("SELECT jmeno, prijmeni, sort_name, mesto, email, hidden FROM tst_users WHERE id = ?", $user);

[$status, $json] = $update(MEMBER, MEMBER, ["name" => "Hacked", "city" => "Brno"]);
check("own update: contact fields only, name silently ignored", [$status, $json["pushed"] ?? null, $stored_user(MEMBER)["jmeno"], $stored_user(MEMBER)["mesto"]],
    [200, ["mesto"], "E2E", "Brno"]);
[$status, $json] = $update(MEMBER, MEMBER, []);
check("empty update pushes nothing", [$status, $json], [200, ["pushed" => []]]);
[$status] = $update(MEMBER, MEMBER, ["email" => "not-an-email"]);
check("invalid email -> 400", $status, 400);
[$status] = $update(MEMBER, MEMBER, ["phone" => "abc"]);
check("invalid phone -> 400", $status, 400);
$stored_psc = fn(int $user) => row("SELECT psc FROM tst_users WHERE id = ?", $user)["psc"];
[$status] = $update(MEMBER, MEMBER, ["postal_code" => "602 00"]);
check("postal code with a space", [$status, $stored_psc(MEMBER)], [200, "602 00"]);
[$status] = $update(MEMBER, MEMBER, ["postal_code" => "60200"]);
check("postal code without a space", [$status, $stored_psc(MEMBER)], [200, "60200"]);
[$status] = $update(MEMBER, MEMBER, ["postal_code" => "602-00"]);
check("invalid postal code -> 400", $status, 400);
[$status, $json] = http("POST", "/e2e/user/profile", $t[MEMBER], ["city" => "Praha"]);
check("POST /user/profile", [$status, $stored_user(MEMBER)["mesto"]], [200, "Praha"]);
[$status, $json] = http("POST", "/e2e/user/", $t[MEMBER], ["city" => "Ostrava"]);
check("POST /user/ (deprecated)", [$status, $stored_user(MEMBER)["mesto"]], [200, "Ostrava"]);
[$status] = $update(OVECKA, CHIEF, ["city" => "Zabovresky"]);
check("chief updates ovecka contact", [$status, $stored_user(OVECKA)["mesto"]], [200, "Zabovresky"]);
[$status] = $update(OVECKA, MEMBER, ["city" => "X"]);
check("member cannot update other profiles", [$status, $stored_user(OVECKA)["mesto"]], [403, "Zabovresky"]);
[$status, $json] = $update(OVECKA, BIG, ["name" => "Ovce", "is_hidden" => true]);
check("big manager renames, sort_name regenerated, is_hidden needs small admin",
    [$status, $json["pushed"] ?? null, $stored_user(OVECKA)],
    [200, ["jmeno", "sort_name"], ["jmeno" => "Ovce", "prijmeni" => "e2e_ovecka", "sort_name" => "Ovce e2e_ovecka", "mesto" => "Zabovresky", "email" => "e2e_ovecka@e2e.local", "hidden" => 0]]);
[$status, $json] = $update(OVECKA, SADM, ["is_hidden" => true]);
check("small admin hides a user", [$status, $json["pushed"] ?? null, $stored_user(OVECKA)["hidden"]], [200, ["hidden"], 1]);
$update(OVECKA, SADM, ["is_hidden" => false]);
check("modify log written", row("SELECT 1 AS ok FROM tst_modify_log WHERE `table` = 'tst_users' AND description LIKE ? AND author = ? ORDER BY id DESC LIMIT 1", "%user_id = " . OVECKA, SADM), ["ok" => 1]);

section("user: policies");
$policies = fn(int $as) => http("GET", "/e2e/user/policies", $t[$as])[1];
check("member policies", $policies(MEMBER), ["policy_adm" => false, "policy_adm_small" => false, "policy_news" => false, "policy_regs" => false, "policy_fin" => false, "policy_mng_big" => false, "policy_mng_small" => false]);
check("small manager", [$policies(CHIEF)["policy_mng_small"] ?? null, $policies(CHIEF)["policy_mng_big"] ?? null], [true, false]);
check("big manager implies small", [$policies(BIG)["policy_mng_small"] ?? null, $policies(BIG)["policy_mng_big"] ?? null], [true, true]);
check("finance", $policies(FIN)["policy_fin"] ?? null, true);
check("registrator", $policies(REGISTRATOR)["policy_regs"] ?? null, true);
check("small admin", [$policies(SADM)["policy_adm_small"] ?? null, $policies(SADM)["policy_adm"] ?? null], [true, false]);
[$status] = http("GET", "/e2e/user/" . MEMBER . "/policies", $t[BIG]);
check("policies of another user: not implemented -> 404", $status, 404);

section("user: devices");
$mine = $devices["e2e"][MEMBER];
[$status, $json] = http("GET", "/e2e/user/devices", $t[MEMBER]);
check("my devices", [$status, in_array($mine, array_column($json ?? [], "device"), true)], [200, true]);
check("own devices by id", status(http("GET", "/e2e/user/" . MEMBER . "/devices", $t[MEMBER])), 200);
check("devices of others -> 403", status(http("GET", "/e2e/user/" . MEMBER . "/devices", $t[CHIEF])), 403);
[$status, $json] = http("GET", "/e2e/user/" . MEMBER . "/devices", $t[BIG]);
check("big manager lists devices of others", [$status, in_array($mine, array_column($json ?? [], "device"), true)], [200, true]);

[$status, $json] = http("GET", "/e2e/user/device/$mine", $t[MEMBER]);
check("own device detail", [$status, $json["device"] ?? null, $json["device_name"] ?? null, (int)($json["fcm_status"] ?? -1)], [200, $mine, "e2e e2e_member", 0]);
check("device of others -> 403", status(http("GET", "/e2e/user/device/$mine", $t[CHIEF])), 403);
check("unknown device -> 403", status(http("GET", "/e2e/user/device/00000000-0000-0000-0000-000000000000", $t[MEMBER])), 403);
check("big manager reads device of others", status(http("GET", "/e2e/user/device/$mine", $t[BIG])), 200);

[, $json] = login("e2e", "e2e_member");
$spare = $json["device"];
check("delete device of others -> 403", [status(http("DELETE", "/e2e/user/device/$spare", $t[CHIEF])), row("SELECT 1 AS ok FROM tokens WHERE device = ?", $spare)], [403, ["ok" => 1]]);
check("delete own device", [status(http("DELETE", "/e2e/user/device/$spare", $t[MEMBER])), row("SELECT 1 FROM tokens WHERE device = ?", $spare)], [200, null]);
[, $json] = login("e2e", "e2e_member");
$spare = $json["device"];
check("big manager deletes device of others", [status(http("DELETE", "/e2e/user/device/$spare", $t[BIG])), row("SELECT 1 FROM tokens WHERE device = ?", $spare)], [200, null]);

section("user: notify settings");
[$status, $json] = http("GET", "/e2e/user/notify", $t[MEMBER]);
check("defaults without a stored row",
    [$status, $json["email"] ?? null, $json["send_news"] ?? null, $json["days_before"] ?? null, $json["notify_type"][0] ?? null, $json["send_finances"] ?? null],
    [200, "e2e_member@e2e.local", false, 3, ["name" => "Upozornění na email", "id" => 1, "value" => true], false]);
check("member: finance-only and registrator-only settings hidden", [array_key_exists("send_member_minus", $json ?? []), $json["send_member_minus"] ?? null, $json["send_internal_entry_expired"] ?? null], [true, null, null]);
[, $json] = http("GET", "/e2e/user/notify", $t[FIN]);
check("finance sees send_member_minus", $json["send_member_minus"] ?? null, false);
[, $json] = http("GET", "/e2e/user/notify", $t[REGISTRATOR]);
check("registrator sees send_internal_entry_expired", $json["send_internal_entry_expired"] ?? null, false);

$mailinfo = fn(int $user) => row("SELECT email, active_news, active_tf, daysbefore, active_rg, active_finf, notify_type FROM tst_xmailinfo WHERE id_user = ?", $user);
[$status, $json] = http("POST", "/e2e/user/notify", $t[MEMBER], ["send_news" => true, "send_races" => true, "days_before" => 99, "send_internal_entry_expired" => true, "send_member_minus" => true]);
check("update creates the row, clamps days_before, drops fields without permission",
    [$status, $json["pushed"] ?? null, $mailinfo(MEMBER)],
    [200, ["active_news", "active_tf", "daysbefore"], ["email" => "e2e_member@e2e.local", "active_news" => 1, "active_tf" => 1, "daysbefore" => 14, "active_rg" => 0, "active_finf" => 0, "notify_type" => 1]]);
[$status, $json] = http("GET", "/e2e/user/notify", $t[MEMBER]);
check("stored settings are returned", [$json["send_news"] ?? null, $json["send_races"] ?? null, $json["days_before"] ?? null], [true, true, 14]);
[$status] = http("POST", "/e2e/user/notify", $t[MEMBER], ["send_races" => false]);
check("disabling races resets days_before", [$status, $mailinfo(MEMBER)["daysbefore"], $mailinfo(MEMBER)["active_tf"]], [200, 3, 0]);
[$status] = http("POST", "/e2e/user/notify", $t[MEMBER], ["email" => "bad"]);
check("invalid email -> 400", $status, 400);
[$status] = http("POST", "/e2e/user/notify", $t[MEMBER], ["notify_type" => 3, "email" => null]);
check("email null: default email, email notifications off", [$status, $mailinfo(MEMBER)["email"], $mailinfo(MEMBER)["notify_type"]], [200, "e2e_member@e2e.local", 2]);
q("UPDATE tst_xmailinfo SET notify_type = 7 WHERE id_user = ?", MEMBER);
[$status] = http("POST", "/e2e/user/notify", $t[MEMBER], ["email" => null]);
check("email null without notify_type: only the email bit off", [$status, (int)$mailinfo(MEMBER)["notify_type"]], [200, 6]);
[$status, $json] = http("POST", "/e2e/user/notify", $t[REGISTRATOR], ["send_internal_entry_expired" => true]);
check("registrator sets send_internal_entry_expired", [$status, $json["pushed"] ?? null, $mailinfo(REGISTRATOR)["active_rg"] ?? null], [200, ["active_rg"], 1]);
[$status, $json] = http("POST", "/e2e/user/notify", $t[FIN], ["send_member_minus" => true]);
check("finance sets send_member_minus", [$status, $json["pushed"] ?? null, $mailinfo(FIN)["active_finf"] ?? null], [200, ["active_finf"], 1]);

section("user: push sending and statistics");
// sending goes to FCM: only permission / validation checks and the no-recipient path are tested
[$status] = http("POST", "/e2e/user/" . MEMBER . "/notify", $t[MEMBER], ["title" => "t", "body" => "b"]);
check("push to a user by member -> 403", $status, 403);
[$status] = http("POST", "/e2e/user/" . MEMBER . "/notify", $t[CHIEF], ["title" => "t", "body" => "b"]);
check("push to a user by small manager -> 403", $status, 403);
[$status] = http("POST", "/e2e/user/" . MEMBER . "/notify", $t[BIG], ["body" => "b"]);
check("push without title -> 400", $status, 400);
[$status] = http("POST", "/e2e/user/" . MEMBER . "/notify", $t[BIG], ["title" => "t", "body" => "b", "device" => "bad"]);
check("push with invalid device -> 400", $status, 400);
[$status, $json] = http("POST", "/e2e/user/" . MEMBER . "/notify", $t[BIG], ["title" => "t", "body" => "b"]);
check("push to a user without FCM tokens sends nothing", [$status, $json], [200, []]);

[$status] = http("GET", "/e2e/user/send_notify?title=t&body=b", $t[MEMBER]);
check("push to everyone by member -> 403", $status, 403);
[$status] = http("GET", "/e2e/user/send_notify?body=b", $t[BIG]);
check("push to everyone without title -> 400", $status, 400);

[$status] = http("GET", "/e2e/user/statistics", $t[MEMBER]);
check("statistics by member -> 403", $status, 403);
[$status, $json] = http("GET", "/e2e/user/statistics", $t[BIG]);
$stats = array_column($json ?? [], null, "user_id");
check("statistics by big manager", [$status, (int)($stats[MEMBER]["device_count"] ?? 0) >= 1, isset($stats[HIDDEN])], [200, true, false]);
