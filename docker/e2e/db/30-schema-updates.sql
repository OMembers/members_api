-- Schema the API needs but the members autotest dump may lack; IF NOT EXISTS keeps newer
-- dumps working.
USE members_test;

-- members www/_SQL/zmeny_3.4.1.646.sql.php (push notifications), used by /user/notify and cron
ALTER TABLE `tst_xmailinfo` ADD COLUMN IF NOT EXISTS `notify_type` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1;

-- race cars for club "e2e" (members feature "auta na akci", transport type 4);
-- club "e2elegacy" does not define TBL_RACE_CARS, so its cars routes answer 404

CREATE TABLE IF NOT EXISTS `tst_race_cars` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `id_zavod` int(10) UNSIGNED NOT NULL,
  `id_driver` smallint(5) UNSIGNED DEFAULT NULL,
  `driver_name` varchar(100) DEFAULT NULL,
  `seats` tinyint(3) UNSIGNED NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `km` int(11) DEFAULT NULL,
  `depart_place` varchar(100) DEFAULT NULL,
  `depart_time` int(11) DEFAULT NULL,
  `id_created_by` smallint(5) UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  KEY `id_zavod` (`id_zavod`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_czech_ci COMMENT='auta na akci';

CREATE TABLE IF NOT EXISTS `tst_race_car_people` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `id_car` int(10) UNSIGNED NOT NULL,
  `id_user` smallint(5) UNSIGNED DEFAULT NULL,
  `name` varchar(100) DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `id_added_by` smallint(5) UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  KEY `id_car` (`id_car`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_czech_ci COMMENT='lide v autech na akci';
