<?php

namespace Api;

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

// this is the magic that solves output already started error
ob_start();
register_shutdown_function("ob_end_flush");

require_once __DIR__ . "/boilerplate/middlewares.php";
require_once __DIR__ . "/boilerplate/input.php";

require_once __DIR__ . "/endpoints/user.php";
require_once __DIR__ . "/endpoints/race.php";
require_once __DIR__ . "/endpoints/system.php";
require_once __DIR__ . "/endpoints/finances.php";
require_once __DIR__ . "/endpoints/cars.php";

use Pecee\SimpleRouter\SimpleRouter as Router;

Router::form("/", function () {
    return "<h1>API version: 3</h1>";
});

Router::get("/clubs", function () {
    response()->json(Clubs::list());
})->setPreflightRequestsEnabled(true);

Router::partialGroup("/{clubname}", function ($clubname) {
    // should only be used for middlewares
    request()->clubname = $clubname;

    Router::group(["middleware" => ConfigLoader::class], function () {
        Router::form("/", function () {
            $clubname = request()->clubname;
            // put this into ConfigLoader, so request()->debug is set correctly
            return "<h1>Welcome, traveler!</h1><p>You have just landed on the REST APIv3 of <b>" . $clubname . "</b>.</p>\n<pre>request()->debug = " . (request()->debug ? "true" : "false") . "</pre>";
        });

        User::init();
        Race::init();
        System::init();
        Finances::init();
        Cars::init();
    });

    // clubname must not be "clubs" to allow /clubs route
})->where(["clubname" => "(?!clubs)\w+"])->setPreflightRequestsEnabled(true);
