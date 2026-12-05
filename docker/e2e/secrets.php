<?php

// Local / e2e secrets (docker-compose.e2e.yml). Also an example for .secrets/secrets.php.
class Secrets {
    // password_hash("e2e:e2e", PASSWORD_DEFAULT) - log viewer login e2e / e2e
    public static string $logging_password_hash = '$2y$12$6Q2MiUrN.nOE8JLpPpIeRu1Huzj17lEAudJnY6i1H7Y4sBU5KE9EG';

    public static string $cron_secret_key = "e2e-cron-secret";
}
