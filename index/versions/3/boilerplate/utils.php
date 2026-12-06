<?php

namespace Api;

require_once __DIR__ . "/database.php";
require_once __DIR__ . "/timezone.php";
require_once __DIR__ . "/race_deadlines.php";

use Core\ApiException;

class Utils {
    // bits of the race/event types (`typ0`) in mailinfo.typ0; same as $g_racetype0_flag in members race_enums.php
    const DEFAULT_RACETYPE0_FLAG = ["Z" => 1, "T" => 2, "S" => 4, "V" => 8, "N" => 16, "J" => 32];

    private static array $mailinfo_columns = [];

    public static function racetype0_flags(): array {
        // the club cfg may lack $g_racetype0_flag (older members), fall back to the default map
        return Enums::$g_racetype0_flag ?: static::DEFAULT_RACETYPE0_FLAG;
    }

    public static function racetype0_mask(): int {
        // all event types on
        return array_reduce(static::racetype0_flags(), fn($mask, $bit) => $mask | $bit, 0);
    }

    public static function mailinfo_has_column(string $column): bool {
        // one request serves one club, the table name still keys the cache
        $key = Tables::$TBL_MAILINFO . "." . $column;
        if (!isset(static::$mailinfo_columns[$key])) {
            static::$mailinfo_columns[$key] = (bool)Database::fetch_assoc("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?", Tables::$TBL_MAILINFO, $column);
        }

        return static::$mailinfo_columns[$key];
    }

    public static function getCurrentDate() {
        // midnight of today in the club timezone
        return Timezone::today();
    }

    public static function dateToISO($date) {
        return Timezone::format((int)$date, "Y-m-d");
    }

    public static function Date2String($date, $long = false) {
        return $date == 0 ? "" : Timezone::format((int)$date, $long ? "d.m.Y" : "j.n.Y");
    }

    public static function getTimeToRace($race_date) {
        // calendar days until the race in the club timezone, -1 when it is over;
        // a race date stored as midnight in another timezone still counts as its day
        $diff = Timezone::daysBetween(static::getCurrentDate(), (int)$race_date);

        return $diff < 0 ? -1 : $diff;
    }

    public static function secondsToDays($seconds) {
        // 86400 = 24 * 60 * 60
        return floor($seconds / 86400);
    }

    public static function formatTimestamps(int ...$stamps) {
        // Examples:
        // formatTimestamps(1724596850, 1724683300) === "25.8.2024 - 26.8.2024"
        // formatTimestamps(1724596850, 0) === "25.8.2024 - ?"
        return join(" - ", array_map(function ($stamp) {
            return $stamp === 0 ? "?" : Timezone::format($stamp, "j.n.Y");
        }, $stamps));
    }
}

class SessionUtils {
    public static function require_entry_is_not_locked($user_id) {
        if (Database::fetch_assoc("SELECT `entry_locked` FROM `" . Tables::$TBL_USER . "` WHERE `id` = ?", $user_id)["entry_locked"]) {
            throw new ApiException("Entry was locked for this user.", 403);
            return;
        }
    }

    public static function require_managing_this_user($user_id) {
        // raises error if current user is is not managing user

        if (Session::$user_id == $user_id) { // use == operator to accept str == int
            // the chief has obviously access to itself
            return true;
        }

        if (!Session::$policy_mng_small) {
            throw new ApiException("You must be at least a small manager.", 403);
            return;
        }

        if (Database::fetch_assoc("SELECT 1 FROM `" . Tables::$TBL_USER . "` WHERE `id` = ? AND `chief_id` = ? LIMIT 1", $user_id, Session::$user_id) === null) {
            throw new ApiException("The user you are trying to sign in has to be associated with you.", 403);
            return;
        }
    }

    public static function is_managing_this_user($user_id) {
        try {
            self::require_managing_this_user($user_id);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}


class RaceUtils {
    public static function require_race_is_not_cancelled($race_id) {
        if (Database::fetch_assoc("SELECT `cancelled` FROM `" . Tables::$TBL_RACE . "` WHERE `id` = ?", $race_id)["cancelled"] == 1) {
            throw new ApiException("This race was cancelled.", 404);
            return;
        }
    }

    public static function get_race_info($race_id) {
        $result = Database::fetch_assoc("SELECT * FROM `" . Tables::$TBL_RACE . "` WHERE `id` = ?", $race_id);

        if ($result === null) {
            throw new ApiException("The race you are looking for does not exists.", 404);
            return;
        }

        $dates = [Utils::dateToISO($result["datum"])]; // always provide date
        if ($result["vicedenni"]) $dates[] = Utils::dateToISO($result["datum2"]); // add second date if exists

        // entries: deadline days; entry_deadlines: the exact moments those terms close
        $entries = [Utils::dateToISO($result["prihlasky1"])]; // always provide entry
        $entry_deadlines = [static::iso_moment(RaceDeadlines::registration_close($result, 1))];
        for ($i = 2; $i <= 5; $i++) {
            if ($result["prihlasky" . $i] != 0 && $result["prihlasky"] >= $i) {
                $entries[] = Utils::dateToISO($result["prihlasky" . $i]);
                $entry_deadlines[] = static::iso_moment(RaceDeadlines::registration_close($result, $i));
            }
        }

        $zebricek = [];
        for ($i = 0; $i < Enums::$g_zebricek_cnt; $i++) {
            if (Enums::$g_zebricek[$i]["id"] & $result["zebricek"]) {
                $zebricek[] = Enums::$g_zebricek[$i]["nm"];
            }
        }

        $sport = null;
        for ($i = 0; $i < Enums::$g_racetype_cnt; $i++) {
            if (Enums::$g_racetype[$i]["enum"] == $result["typ0"]) {
                $sport = Enums::$g_racetype[$i]["nm"];
                break;
            }
        }

        $link = $result["odkaz"];
        // https://stackoverflow.com/a/14701491/14900791
        if ($link && parse_url(ltrim($link, "/"), PHP_URL_SCHEME) === null) {
            // guess protocol
            $link = "http://" . $link;
        }

        $leader = null;
        if (Config::$g_enable_race_boss && $result["vedouci"] != 0) {
            $leader = Database::fetch_assoc("SELECT `id` AS `user_id`, `jmeno` AS `name`, `prijmeni` AS `surname` FROM `" . Tables::$TBL_USER . "` WHERE `id` = ?", $result["vedouci"]);
        }

        return [
            "race_id" => $result["id"],

            "dates" => $dates,
            "entries" => $entries,
            "name" => $result["nazev"],

            // not sure cancelled is string, use weak comparision
            "cancelled" => $result["cancelled"] == 1,
            "club" => $result["oddil"],
            "link" => $link,
            "place" => $result["misto"],
            "type" => Enums::$g_racetype0[$result["typ0"]],
            "sport" => $sport,
            "rankings" => $zebricek,
            "rank21" => $result["ranking"],
            "note" => $result["poznamka"],

            // 0 = No; 1 = Yes; 2 = Auto Yes; 3 = Shared; 4 = Cars;
            "transport" => Config::$g_enable_race_transport ? $result["transport"] : 0,

            // 0 = No; 1 = Yes; 2 = Auto Yes; 3 = Shared;
            "accommodation" => Config::$g_enable_race_accommodation ? $result["ubytovani"] : 0,

            // registration term open now (1..5), 0 when closed
            "entry_term" => RaceDeadlines::registration_term($result),
            "entry_deadlines" => $entry_deadlines,

            // members can book / change the service now; own deadline (null = follows registration)
            "transport_open" => RaceDeadlines::service_open($result, RaceDeadlines::$TRANSPORT),
            "transport_deadline" => static::iso_moment(RaceDeadlines::service_deadline($result, RaceDeadlines::$TRANSPORT)),
            "accommodation_open" => RaceDeadlines::service_open($result, RaceDeadlines::$ACCOMMODATION),
            "accommodation_deadline" => static::iso_moment(RaceDeadlines::service_deadline($result, RaceDeadlines::$ACCOMMODATION)),

            // explode returns [""] on empty list
            "categories" => $result["kategorie"] == "" ? [] : explode(";", $result["kategorie"]),

            // race leader (vedouci), null when not set
            "leader" => $leader,
        ];
    }

    // unix timestamp -> ISO 8601 with offset in the club timezone, null for 0
    private static function iso_moment(int $timestamp) {
        return $timestamp === 0 ? null : Timezone::format($timestamp, DATE_ATOM);
    }

    public static function get_time_to_registration($race_id) {
        // returns the active registration term
        // 1 .. 5 - active term
        // 0 - no active term / cannot process
        $race = Database::fetch_assoc("SELECT * FROM `" . Tables::$TBL_RACE . "` WHERE `id` = ?", $race_id);

        return $race === null ? 0 : RaceDeadlines::registration_term($race);
    }
}
