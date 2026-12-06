-- Club "e2elegacy": a members install older than 3.5.2.678, i.e. race table without the
-- transport_do / ubytovani_do columns. Users, accounts and the rest are shared with "e2e".
USE members_test;

CREATE TABLE lgc_zavod LIKE tst_zavod;
ALTER TABLE lgc_zavod DROP COLUMN transport_do, DROP COLUMN ubytovani_do;

CREATE TABLE lgc_zavxus LIKE tst_zavxus;

-- legacy mailinfo: no typ0 / push_defaults columns (added to tst_xmailinfo by tests/e2e/run.php)
CREATE TABLE lgc_xmailinfo LIKE tst_xmailinfo;
