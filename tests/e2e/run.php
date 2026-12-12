<?php
// End-to-end tests against a running API + database (docker-compose.e2e.yml):
//
//   docker compose -f docker-compose.e2e.yml exec api php tests/e2e/run.php
//
// Runs every suite below; exits non-zero when a check fails. Fixtures (users 9001-9019,
// races 9101-9199, payments 9301-9399) are created relative to the current time and removed
// first, so the suite can be re-run on the same database. Club "e2e" has the members
// >= 3.5.2.678 schema (exact deadlines) and race cars, "e2elegacy" has neither.
//
// known_bug() checks document API bugs found by the suite: they are reported as BUG lines
// and do not fail the run.

require __DIR__ . "/bootstrap.php";

foreach (["system", "race", "user", "finances", "cars"] as $suite) {
    require __DIR__ . "/$suite.php";
}

echo "\n$passed passed, $failed failed" . ($known ? ", " . count($known) . " known bugs" : "") . "\n";
foreach ($known as $bug) {
    echo "  known bug: $bug\n";
}
exit($failed ? 1 : 0);
