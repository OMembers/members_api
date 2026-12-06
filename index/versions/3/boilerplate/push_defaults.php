<?php

namespace Api;

require_once __DIR__ . "/database.php";
require_once __DIR__ . "/config.php";
require_once __DIR__ . "/utils.php";
require_once __DIR__ . "/../endpoints/user.php";

class PushDefaults {
    // bit of "akce přidána" in mailinfo.ch_data
    const CH_DATA_RACE_ADDED = 2;
    // bit of push in mailinfo.notify_type
    const NOTIFY_TYPE_PUSH = 2;

    /**
     * Turns on the default push notifications for the user, once per user (mailinfo.push_defaults).
     * Returns whether anything was changed.
     */
    public static function apply(int $user_id): bool {
        if (!Config::$g_push_defaults_enabled || !Utils::mailinfo_has_column("push_defaults")) {
            return false;
        }

        $mysqli = Database::mysqli();
        $mysqli->begin_transaction();

        try {
            $row = Database::fetch_assoc("SELECT * FROM `" . Tables::$TBL_MAILINFO . "` WHERE `id_user` = ? FOR UPDATE", $user_id);

            if ($row === null) {
                // new row is push only, the mail bit stays off
                $row = User::__default_notify_values($user_id);
                $row["notify_type"] = static::NOTIFY_TYPE_PUSH;
                $row["id_user"] = $user_id;
                $row["push_defaults"] = 0;

                Database::insert(Tables::$TBL_MAILINFO, array_diff_key($row, ["push_defaults" => 0]));
            }

            if ((int)$row["push_defaults"] === 1) {
                $mysqli->commit();
                return false;
            }

            $update = [
                "active_tf" => 1,
                "active_ch" => 1,
                "ch_data" => (int)$row["ch_data"] | static::CH_DATA_RACE_ADDED,
                "active_news" => 1,
                "notify_type" => (int)$row["notify_type"] | static::NOTIFY_TYPE_PUSH,
                "push_defaults" => 1,
            ];

            if (!(int)$row["active_tf"]) {
                // race reminders were off: start from the defaults, all sports
                $defaults = User::__default_notify_values($user_id);
                $update["daysbefore"] = $defaults["daysbefore"];
                $update["type"] = $defaults["type"];
            }

            if (Utils::mailinfo_has_column("typ0")) {
                // typ0 is shared by reminders and changes: never narrow it
                $flags = Utils::racetype0_flags();
                $mask = ($flags["T"] ?? 0) | ($flags["S"] ?? 0);
                $none_active = !(int)$row["active_tf"] && !(int)$row["active_ch"];
                $update["typ0"] = $none_active ? $mask : ((int)$row["typ0"] | $mask);
            }

            Database::update(Tables::$TBL_MAILINFO, $update, "WHERE id_user = ?", $user_id);

            $mysqli->commit();
            return true;
        } catch (\Throwable $e) {
            $mysqli->rollback();
            throw $e;
        }
    }
}
