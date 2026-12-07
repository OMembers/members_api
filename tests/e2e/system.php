<?php
// Global routes (/clubs, club welcome) and /system: login, device, fcm_token, cron.

section("global routes");
[$status, , $raw] = http("GET", "/");
check("API version root", [$status, str_contains($raw, "API version: 3")], [200, true]);
[$status, $json] = http("GET", "/clubs");
$clubs = array_column($json ?? [], "clubname");
check("GET /clubs lists both e2e clubs", [$status, in_array("e2e", $clubs, true), in_array("e2elegacy", $clubs, true)], [200, true, true]);
[$status, , $raw] = http("GET", "/e2e/");
check("club welcome page", [$status, str_contains($raw, "Welcome")], [200, true]);
known_bug("welcome page names the club", str_contains($raw, "<b>e2e</b>"), true, "the closure gets the first route parameter, i.e. the API version (\"of <b>3</b>\")");
[$status] = http("GET", "/nosuchclub/races");
check("unknown club -> 404", $status, 404);
[$status, , $raw] = http("GET", "/e2e/system/");
check("GET /system/", [$status, str_contains($raw, "System")], [200, true]);

section("system: login");
[$status] = http("POST", "/e2e/system/login", null, ["username" => "e2e_member", "password" => "wrong"]);
check("wrong password -> 403", $status, 403);
[$status] = http("POST", "/e2e/system/login", null, ["username" => "e2e_nobody", "password" => $PASSWORD]);
check("unknown username -> 403", $status, 403);
[$status] = http("POST", "/e2e/system/login", null, ["username" => "e2e_member"]);
check("missing password -> 400", $status, 400);

[$status, $json] = login("e2e", "e2e_member");
$device = $json["device"] ?? "";
$token = $json["access_token"] ?? null;
check("login returns token, device and expiration",
    [$status, is_string($token), (bool)preg_match("/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/", $device), ($json["expiration"] ?? 0) > time() + 89 * 86400],
    [200, true, true, true]);
check("login stores the device", row("SELECT user_id, device_name, app_version, fcm_token, app_last_opened > 0 AS opened FROM tokens WHERE device = ?", $device),
    ["user_id" => MEMBER, "device_name" => "e2e e2e_member", "app_version" => "e2e", "fcm_token" => "", "opened" => 1]);
check("login updates last_visit", (int)row("SELECT last_visit FROM tst_accounts WHERE id = ?", MEMBER)["last_visit"] >= time() - 60, true);

section("system: device");
[$status] = http("POST", "/e2e/system/device/fcm_token", null, ["token" => "x"]);
check("fcm_token without auth -> 401", $status, 401);
[$status] = http("POST", "/e2e/system/device/fcm_token", $tokens["e2elegacy"][MEMBER], ["token" => "x"]);
check("token of another club -> 401", $status, 401);
[$status] = http("POST", "/e2e/system/device/fcm_token", $token, []);
check("fcm_token without token -> 400", $status, 400);
[$status] = http("POST", "/e2e/system/device/fcm_token", $token, ["token" => "e2e-fcm-token"]);
check("fcm_token stored", [$status, row("SELECT fcm_token FROM tokens WHERE device = ?", $device)["fcm_token"] ?? null], [200, "e2e-fcm-token"]);
[$status] = http("DELETE", "/e2e/system/device/fcm_token", $token);
check("fcm_token cleared", [$status, row("SELECT fcm_token FROM tokens WHERE device = ?", $device)["fcm_token"] ?? null], [200, ""]);

[$status] = http("POST", "/e2e/system/device/", $token, ["device_name" => "renamed"]);
check("device update without app_version -> 400", $status, 400);
[$status] = http("POST", "/e2e/system/device/", $token, ["device_name" => "renamed", "app_version" => "9.9.9"]);
check("device update", [$status, row("SELECT device_name, app_version FROM tokens WHERE device = ?", $device)], [200, ["device_name" => "renamed", "app_version" => "9.9.9"]]);
[$status] = http("DELETE", "/e2e/system/device/", $token);
check("device delete removes the token row", [$status, row("SELECT 1 FROM tokens WHERE device = ?", $device)], [200, null]);
[$status] = http("GET", "/e2e/user/profile", $token);
check("removed device -> 401", $status, 401);

section("system: locked account");
q("UPDATE tst_accounts SET locked = 1 WHERE id = ?", LOCKED);
[$status] = login("e2e", "e2e_locked");
check("login of locked account -> 403", $status, 403);
[$status] = http("GET", "/e2e/user/profile", $tokens["e2e"][LOCKED]);
check("token of locked account -> 403", $status, 403);
q("UPDATE tst_accounts SET locked = 0 WHERE id = ?", LOCKED);

section("system: cron");
// the cron run itself mails and pushes (SMTP, FCM): only the secret check is tested
[$status] = http("GET", "/e2e/system/cron");
check("cron without secret -> 400", $status, 400);
[$status] = http("GET", "/e2e/system/cron?secret_key=wrong");
check("cron with wrong secret -> 403", $status, 403);
