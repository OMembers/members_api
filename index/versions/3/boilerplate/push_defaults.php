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

        // mailinfo is MyISAM without a unique key on id_user in production: transactions and
        // FOR UPDATE do not serialize anything there, so concurrent calls for the same user
        // are serialized with an engine independent named lock instead
        $lock = Database::fetch_assoc("SELECT GET_LOCK(CONCAT(DATABASE(), '.push_defaults.', ?), 5) AS locked", $user_id);
        if ((int)($lock["locked"] ?? 0) !== 1) {
            return false;
        }

        $mysqli = Database::mysqli();

        try {
            // the transaction only makes the update atomic on InnoDB; harmless on MyISAM
            $mysqli->begin_transaction();

            $row = Database::fetch_assoc("SELECT * FROM `" . Tables::$TBL_MAILINFO . "` WHERE `id_user` = ? LIMIT 1", $user_id);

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

            $tf_before = (int)$row["active_tf"] === 1;
            $ch_before = (int)$row["active_ch"] === 1;
            // a row that produced no mail at all: the mail bit (set by the legacy defaults) is cleared
            $nothing_active = !(int)$row["active_news"] && !$tf_before && !$ch_before
                && !(int)$row["active_fin"] && !(int)$row["active_finf"] && !(int)$row["active_rg"];
            $notify_type = (int)$row["notify_type"] | static::NOTIFY_TYPE_PUSH;
            if ($nothing_active) {
                $notify_type &= ~1;
            }

            $update = [
                "active_ch" => 1,
                "ch_data" => (int)$row["ch_data"] | static::CH_DATA_RACE_ADDED,
                "active_news" => 1,
                "notify_type" => $notify_type,
                "push_defaults" => 1,
            ];

            // changes-only user (reminders off, changes on) does not get race reminders switched on
            if ($tf_before || !$ch_before) {
                $update["active_tf"] = 1;
                if (!$tf_before) {
                    // race reminders were off: start from the defaults, all sports, no rankings
                    $defaults = User::__default_notify_values($user_id);
                    $update["daysbefore"] = $defaults["daysbefore"];
                    $update["type"] = $defaults["type"];
                    $update["sub_type"] = $defaults["sub_type"];
                }
            }

            if (Utils::mailinfo_has_column("typ0")) {
                // typ0 is shared by reminders and changes: never narrow it
                $flags = Utils::racetype0_flags();
                // trainings, camps and clubwear orders
                $mask = ($flags["T"] ?? 0) | ($flags["S"] ?? 0) | ($flags["N"] ?? 0);
                $none_active = !(int)$row["active_tf"] && !(int)$row["active_ch"];
                $update["typ0"] = $none_active ? $mask : ((int)$row["typ0"] | $mask);
            }

            Database::update(Tables::$TBL_MAILINFO, $update, "WHERE id_user = ?", $user_id);

            $mysqli->commit();
            return true;
        } catch (\Throwable $e) {
            $mysqli->rollback();
            throw $e;
        } finally {
            Database::query("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '.push_defaults.', ?))", $user_id);
        }
    }
}
