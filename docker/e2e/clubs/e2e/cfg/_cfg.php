<?php

// members_api e2e club "e2e" (docker-compose.e2e.yml). Local only, never deploy.

$g_dbserver = getenv("E2E_DB_HOST") ?: "db";
$g_dbport = 3306;
$g_dbuser = getenv("E2E_DB_USER") ?: "root";
$g_dbpass = getenv("E2E_DB_PASSWORD") ?: "e2e-root";
$g_dbname = getenv("E2E_DB_NAME") ?: "members_test";

$g_jwt_secret_key = "E2E+ONLY+NOT+A+SECRET+e2e+0000000000000000000000000000000000000000==";
$g_enable_notify = false;

$g_shortcut = "E2E";
$g_fullname = "members_api e2e (e2e)";
$g_www_title = $g_shortcut . " :: " . $g_fullname;
$g_www_name = $g_shortcut . " - " . $g_fullname;
$g_www_meta_description = "";
$g_www_meta_keyword = "";
$g_baseadr = "http://localhost/members/";
$g_mainwww = "http://localhost/";
$g_emailadr = "e2e@members.local";
$g_log_loginfailed = false;
$g_is_release = false;

$g_mail_reply_to = "";
$g_mail_from = "e2e@members.local";
$g_mail_smtp_host = "";
$g_mail_smtp_user = "";
$g_mail_smtp_pswd = "";
$g_mail_smtp_port = 25;
$g_mail_smtp_auth = false;
$g_mail_smtp_secure = "";
$g_mail_in_public_directory = true;
$g_app_member_contacts = true; // e2elegacy leaves it unset (disabled)

$g_enable_race_boss = true;
$g_club_logo = ["FileN" => "logo.png", "SizeH" => 60, "SizeW" => 156];
$g_enable_mailinfo = true;
$g_mailinfo_minimal_daysbefore = 1;
$g_mailinfo_maximal_daysbefore = 14;
$g_color_profile = "_colors_black_blue.php";

$g_enable_finances = true;
$g_enable_finances_claim = true;
$g_finances_race_list_sort_old = false;

$g_enable_race_transport = true;
$g_race_transport_default = 1;
$g_enable_race_accommodation = true;
$g_race_accommodation_default = 1;

$g_custom_entry_list_text = "";

$g_timezone = "Europe/Prague";

// club opted in to the push defaults on first push enable (club "e2enoflag" has the same tables but not this)
$g_push_defaults_enabled = true;
