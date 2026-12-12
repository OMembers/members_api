<?php

namespace Api;

use Pecee\SimpleRouter\SimpleRouter as Router;

require_once __DIR__ . "/../boilerplate/middlewares.php";
require_once __DIR__ . "/../boilerplate/session.php";
require_once __DIR__ . "/../boilerplate/utils.php";
require_once __DIR__ . "/../boilerplate/database.php";
require_once __DIR__ . "/../boilerplate/endpoint.php";
require_once __DIR__ . "/../boilerplate/config.php";
require_once __DIR__ . "/../boilerplate/input.php";

use Core\ApiException;

// Per-race cars (race transport type 4). Rules are ported from the members web
// (www/common_race_cars.inc.php, www/race_cars_exc.php), without km and finance.
// Departure time is a unix timestamp in the DB, exposed as local "YYYY-MM-DDTHH:MM".
class Cars implements Endpoint {
    // transport value of a race which uses cars
    public static int $TRANSPORT_CARS = 4;

    public static int $MAX_SEATS = 8;
    public static int $MAX_NAME_LENGTH = 100;
    public static int $MAX_NOTE_LENGTH = 255;
    public static int $MAX_PLACE_LENGTH = 100;

    // Input treats string filters as regex, so a closure is needed
    public static $FILTER_STRING;

    public static function init(): void {
        static::$FILTER_STRING = fn($value) => is_string($value);

        Router::partialGroup("/race", function () {
            $race_id = ["race_id" => "[0-9]+"];
            $car_id = ["car_id" => "[0-9]+"];
            $person_id = ["person_id" => "[0-9]+"];

            Router::group(["middleware" => AuthRequired::class], function () use ($race_id, $car_id, $person_id) {
                Router::get("/{race_id}/cars", [static::class, "cars"])->where($race_id);
                Router::post("/{race_id}/cars", [static::class, "car_add"])->where($race_id);
                Router::post("/{race_id}/car/{car_id}", [static::class, "car_edit"])->where($race_id + $car_id);
                Router::post("/{race_id}/car/{car_id}/delete", [static::class, "car_delete"])->where($race_id + $car_id);
                Router::post("/{race_id}/car/{car_id}/enrol", [static::class, "enrol"])->where($race_id + $car_id);
                Router::post("/{race_id}/car/{car_id}/person/{person_id}", [static::class, "person_edit"])->where($race_id + $car_id + $person_id);
                Router::post("/{race_id}/car/{car_id}/person/{person_id}/remove", [static::class, "person_remove"])->where($race_id + $car_id + $person_id);
            });
        });
    }

    public static function cars($race_id) {
        static::require_available();
        $race = static::require_race($race_id);

        $is_open = static::is_open($race);
        $is_admin = static::is_admin($race);
        $can_write = static::can_write($race, $is_open, $is_admin);

        $cars = static::load_cars($race_id);

        $result = [];
        foreach ($cars as $car) {
            $people = [];
            foreach ($car["people"] as $person) {
                $people[] = [
                    "id" => $person["id"],
                    "user_id" => $person["user_id"],
                    "name" => $person["name"],
                    "added_by" => $person["added_by"],
                    "note" => $person["note"],
                    "can_remove" => $can_write && static::can_remove_person($car, $person, $is_open, $is_admin),
                ];
            }

            $result[] = [
                "id" => $car["id"],
                "driver" => [
                    "user_id" => $car["driver_user_id"],
                    "name" => $car["driver_name"],
                ],
                "seats" => $car["seats"],
                "occupied" => count($car["people"]),
                "note" => $car["note"],
                "depart_place" => $car["depart_place"],
                "depart_time" => $car["depart_time"] !== null ? date("Y-m-d\\TH:i", $car["depart_time"]) : null,
                "created_by" => $car["created_by"],
                "can_edit" => $can_write && static::can_edit_car($car, $is_open, $is_admin),
                "people" => $people,
            ];
        }

        response()->json([
            "open" => $is_open,
            "can_add" => $can_write,
            "cars" => $result,
        ]);
    }

    public static function car_add($race_id) {
        static::require_available();
        $race = static::require_race($race_id);
        static::require_write($race);

        if (Input::exists("driver_user_id") && Input::exists("driver_name")) {
            throw new ApiException("Provide either 'driver_user_id' or 'driver_name', not both.", 400);
        }

        if (Input::exists("driver_user_id")) {
            $who = static::resolve_member(Input::key("driver_user_id", filter: Input::$FILTER_UINT));
        } else if (Input::exists("driver_name")) {
            $who = static::resolve_external(Input::key("driver_name", filter: static::$FILTER_STRING));
        } else {
            $who = [Session::$user_id, null];
        }

        $seats = static::read_seats();
        $note = static::read_note() ?? "";
        $depart = static::read_depart();

        if ($who[0] !== null && static::member_in_race($race_id, $who[0])) {
            throw new ApiException("This member already is in a car of this race.", 409);
        }

        Database::insert(Tables::$TBL_RACE_CARS, $depart + [
            "id_zavod" => $race_id,
            "id_driver" => $who[0],
            "driver_name" => $who[1],
            "seats" => $seats,
            "note" => $note,
            "id_created_by" => Session::$user_id,
        ]);

        response()->json([
            "id" => Database::mysqli()->insert_id,
        ]);
    }

    public static function car_edit($race_id, $car_id) {
        static::require_available();
        $race = static::require_race($race_id);
        static::require_write($race);

        $car = static::require_car($race_id, $car_id);
        static::require_can_edit_car($race, $car);

        $seats = static::read_seats();
        $note = static::read_note();

        if ($seats < count($car["people"])) {
            throw new ApiException("The number of seats cannot be lower than the number of people in the car.", 409);
        }

        $update = ["seats" => $seats] + static::read_depart();
        if ($note !== null) {
            $update["note"] = $note;
        }

        Database::update(Tables::$TBL_RACE_CARS, $update, "WHERE id = ?", $car["id"]);
    }

    public static function car_delete($race_id, $car_id) {
        static::require_available();
        $race = static::require_race($race_id);
        static::require_write($race);

        $car = static::require_car($race_id, $car_id);
        static::require_can_edit_car($race, $car);

        Database::query("DELETE FROM `" . Tables::$TBL_RACE_CAR_PEOPLE . "` WHERE id_car = ?", $car["id"]);
        Database::query("DELETE FROM `" . Tables::$TBL_RACE_CARS . "` WHERE id = ?", $car["id"]);
    }

    public static function enrol($race_id, $car_id) {
        static::require_available();
        $race = static::require_race($race_id);
        static::require_write($race);

        $car = static::require_car($race_id, $car_id);

        if (Input::exists("user_id") && Input::exists("name")) {
            throw new ApiException("Provide either 'user_id' or 'name', not both.", 400);
        }

        if (Input::exists("user_id")) {
            $who = static::resolve_member(Input::key("user_id", filter: Input::$FILTER_UINT));
        } else if (Input::exists("name")) {
            $who = static::resolve_external(Input::key("name", filter: static::$FILTER_STRING));
        } else {
            $who = [Session::$user_id, null];
        }

        if (count($car["people"]) >= $car["seats"]) {
            throw new ApiException("The car is full.", 409);
        }

        if ($who[0] !== null && static::member_in_race($race_id, $who[0])) {
            throw new ApiException("This member already is in a car of this race.", 409);
        }

        Database::insert(Tables::$TBL_RACE_CAR_PEOPLE, [
            "id_car" => $car["id"],
            "id_user" => $who[0],
            "name" => $who[1],
            "note" => static::read_note() ?? "",
            "id_added_by" => Session::$user_id,
        ]);

        response()->json([
            "id" => Database::mysqli()->insert_id,
        ]);
    }

    public static function person_edit($race_id, $car_id, $person_id) {
        static::require_available();
        $race = static::require_race($race_id);
        static::require_write($race);

        $car = static::require_car($race_id, $car_id);
        $person = static::require_person($car, $person_id);

        if (!static::can_remove_person($car, $person, static::is_open($race), static::is_admin($race))) {
            throw new ApiException("You are not allowed to change this person.", 403);
        }

        $note = static::read_note();
        if ($note !== null) {
            Database::update(Tables::$TBL_RACE_CAR_PEOPLE, ["note" => $note], "WHERE id = ?", $person["id"]);
        }
    }

    public static function person_remove($race_id, $car_id, $person_id) {
        static::require_available();
        $race = static::require_race($race_id);
        static::require_write($race);

        $car = static::require_car($race_id, $car_id);
        $person = static::require_person($car, $person_id);

        if (!static::can_remove_person($car, $person, static::is_open($race), static::is_admin($race))) {
            throw new ApiException("You are not allowed to remove this person.", 403);
        }

        Database::query("DELETE FROM `" . Tables::$TBL_RACE_CAR_PEOPLE . "` WHERE id = ?", $person["id"]);
    }

    // ------------------------------------------------------------------------
    // helpers

    private static function require_available() {
        // clubs which did not upgrade members yet do not define the tables
        if (Tables::$TBL_RACE_CARS === null || Tables::$TBL_RACE_CAR_PEOPLE === null) {
            throw new ApiException("Race cars are not available for this club.", 404);
        }
    }

    private static function require_race($race_id) {
        $race = Database::fetch_assoc("SELECT `id`, `transport`, `vedouci`, `cancelled`, `datum`, `prihlasky`, `prihlasky1`, `prihlasky2`, `prihlasky3`, `prihlasky4`, `prihlasky5` FROM `" . Tables::$TBL_RACE . "` WHERE `id` = ?", $race_id);

        if ($race === null) {
            throw new ApiException("The race you are looking for does not exists.", 404);
        }

        if (!Config::$g_enable_race_transport || $race["transport"] != static::$TRANSPORT_CARS) {
            throw new ApiException("This race does not use cars for transport.", 400);
        }

        return $race;
    }

    private static function require_write($race) {
        RaceUtils::require_race_is_not_cancelled($race["id"]);

        if (!static::is_open($race) && !static::is_admin($race)) {
            throw new ApiException("The registration is closed, only race managers can change cars.", 403);
        }
    }

    private static function require_can_edit_car($race, $car) {
        if (!static::can_edit_car($car, static::is_open($race), static::is_admin($race))) {
            throw new ApiException("You are not allowed to change this car.", 403);
        }
    }

    private static function require_car($race_id, $car_id) {
        foreach (static::load_cars($race_id, $car_id) as $car) {
            return $car;
        }

        throw new ApiException("The car does not exist in this race.", 404);
    }

    private static function require_person($car, $person_id) {
        foreach ($car["people"] as $person) {
            if ($person["id"] === (int)$person_id) {
                return $person;
            }
        }

        throw new ApiException("The person is not in this car.", 404);
    }

    private static function is_open($race) {
        return RaceUtils::get_time_to_registration($race["id"]) != 0;
    }

    private static function is_admin($race) {
        return Session::$policy_adm || Session::$policy_regs || Session::$policy_fin || Session::$policy_mng_big
            || ((int)$race["vedouci"] > 0 && (int)$race["vedouci"] === Session::$user_id);
    }

    private static function can_write($race, $is_open, $is_admin) {
        return $race["cancelled"] != 1 && ($is_open || $is_admin);
    }

    private static function can_edit_car($car, $is_open, $is_admin) {
        if ($is_admin) {
            return true;
        }

        if (!$is_open) {
            return false;
        }

        return (int)$car["driver_user_id"] === Session::$user_id || (int)$car["created_by"] === Session::$user_id;
    }

    private static function can_remove_person($car, $person, $is_open, $is_admin) {
        if ($is_admin) {
            return true;
        }

        if (!$is_open) {
            return false;
        }

        if (Session::$policy_mng_small && $person["user_id"] !== null && (int)$person["chief_id"] === Session::$user_id) {
            return true;
        }

        $me = Session::$user_id;
        return $person["user_id"] === $me || $person["added_by"] === $me
            || $car["driver_user_id"] === $me || $car["created_by"] === $me;
    }

    private static function member_in_race($race_id, $user_id) {
        return Database::fetch_assoc("
            SELECT 1 FROM `" . Tables::$TBL_RACE_CARS . "` WHERE id_zavod = ? AND id_driver = ?
            UNION
            SELECT 1 FROM `" . Tables::$TBL_RACE_CAR_PEOPLE . "` AS p
            JOIN `" . Tables::$TBL_RACE_CARS . "` AS c ON c.id = p.id_car
            WHERE c.id_zavod = ? AND p.id_user = ?
            LIMIT 1
        ", $race_id, $user_id, $race_id, $user_id) !== null;
    }

    private static function resolve_member($user_id) {
        $user_id = (int)$user_id;

        if ($user_id <= 0 || Database::fetch_assoc("SELECT 1 FROM `" . Tables::$TBL_USER . "` WHERE id = ? AND hidden = 0 LIMIT 1", $user_id) === null) {
            throw new ApiException("The member does not exist.", 404);
        }

        return [$user_id, null];
    }

    private static function resolve_external($name) {
        $name = trim($name);

        if ($name === "") {
            throw new ApiException("Please enter a name.", 400);
        }

        return [null, mb_substr($name, 0, static::$MAX_NAME_LENGTH)];
    }

    private static function read_seats() {
        $seats = (int)Input::key("seats", filter: Input::$FILTER_INT);

        if ($seats < 1 || $seats > static::$MAX_SEATS) {
            throw new ApiException("The number of seats must be between 1 and " . static::$MAX_SEATS . ".", 400);
        }

        return $seats;
    }

    private static function read_note() {
        // returns null when note was not sent
        $note = Input::key("note", required: false, filter: static::$FILTER_STRING, nullable: true);

        if ($note === null) {
            return Input::exists("note") ? "" : null;
        }

        return mb_substr(trim($note), 0, static::$MAX_NOTE_LENGTH);
    }

    private static function read_depart() {
        // returns DB columns to set: only the departure fields which were sent (null = clear)
        $result = [];

        if (Input::exists("depart_place")) {
            $place = Input::key("depart_place", required: false, filter: static::$FILTER_STRING, nullable: true);
            $place = $place === null ? "" : mb_substr(trim($place), 0, static::$MAX_PLACE_LENGTH);
            $result["depart_place"] = $place === "" ? null : $place;
        }

        if (Input::exists("depart_time")) {
            $time = Input::key("depart_time", required: false, filter: static::$FILTER_STRING, nullable: true);

            if ($time === null || trim($time) === "") {
                $result["depart_time"] = null;
            } else {
                // local server time, e.g. 2026-03-14T06:30
                $parsed = \DateTime::createFromFormat("!Y-m-d\\TH:i", trim($time));
                if ($parsed === false || $parsed->format("Y-m-d\\TH:i") !== trim($time)) {
                    throw new ApiException("'depart_time' must be in the format YYYY-MM-DDTHH:MM.", 400);
                }
                $result["depart_time"] = $parsed->getTimestamp();
            }
        }

        return $result;
    }

    private static function load_cars($race_id, $car_id = null) {
        // returns cars of the race (optionally only one car), each with its people
        $query = "
            SELECT
                car.id,
                car.id_driver,
                car.driver_name,
                car.seats,
                car.note,
                car.depart_place,
                car.depart_time,
                car.id_created_by,
                CONCAT(driver.jmeno, ' ', driver.prijmeni) AS driver_full_name
            FROM `" . Tables::$TBL_RACE_CARS . "` AS car
            LEFT JOIN `" . Tables::$TBL_USER . "` AS driver ON driver.id = car.id_driver
            WHERE car.id_zavod = ?";
        $params = [$race_id];

        if ($car_id !== null) {
            $query .= " AND car.id = ?";
            $params[] = $car_id;
        }

        $cars = [];
        foreach (Database::fetch_assoc_all($query . " ORDER BY car.id ASC", ...$params) as $row) {
            $driver_user_id = ($row["id_driver"] !== null && (int)$row["id_driver"] > 0) ? (int)$row["id_driver"] : null;

            $cars[(int)$row["id"]] = [
                "id" => (int)$row["id"],
                "driver_user_id" => $driver_user_id,
                "driver_name" => (string)($driver_user_id !== null ? $row["driver_full_name"] : $row["driver_name"]),
                "seats" => (int)$row["seats"],
                "note" => (string)($row["note"] ?? ""),
                "depart_place" => $row["depart_place"] !== null && $row["depart_place"] !== "" ? (string)$row["depart_place"] : null,
                "depart_time" => $row["depart_time"] !== null ? (int)$row["depart_time"] : null,
                "created_by" => (int)$row["id_created_by"],
                "people" => [],
            ];
        }

        if (!$cars) {
            return [];
        }

        $ids = array_keys($cars);
        $placeholders = join(", ", array_fill(0, count($ids), "?"));

        $people = Database::fetch_assoc_all("
            SELECT
                person.id,
                person.id_car,
                person.id_user,
                person.name,
                person.id_added_by,
                person.note,
                CONCAT(user.jmeno, ' ', user.prijmeni) AS full_name,
                user.chief_id
            FROM `" . Tables::$TBL_RACE_CAR_PEOPLE . "` AS person
            LEFT JOIN `" . Tables::$TBL_USER . "` AS user ON user.id = person.id_user
            WHERE person.id_car IN ($placeholders)
            ORDER BY person.id ASC
        ", ...$ids);

        foreach ($people as $row) {
            $user_id = ($row["id_user"] !== null && (int)$row["id_user"] > 0) ? (int)$row["id_user"] : null;

            $cars[(int)$row["id_car"]]["people"][] = [
                "id" => (int)$row["id"],
                "user_id" => $user_id,
                "name" => (string)($user_id !== null ? $row["full_name"] : $row["name"]),
                "added_by" => (int)$row["id_added_by"],
                "note" => (string)($row["note"] ?? ""),
                "chief_id" => $user_id !== null ? (int)$row["chief_id"] : 0,
            ];
        }

        return array_values($cars);
    }
};
