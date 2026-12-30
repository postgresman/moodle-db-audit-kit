#!/bin/sh
# Run by the MySQL image when the data volume is first created.
# DEVELOPMENT ONLY: sample tables and a read-only account for the integration tests.
set -eu

MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql --protocol=socket -uroot --database="$MYSQL_DATABASE" <<SQL
CREATE TABLE mdl_config (id BIGINT PRIMARY KEY, name VARCHAR(255), value LONGTEXT);
INSERT INTO mdl_config VALUES (1, 'sample', 'value');

CREATE TABLE mdl_logstore_standard_log (id BIGINT PRIMARY KEY, other LONGTEXT, KEY other_ix (other(100)));
SET SESSION cte_max_recursion_depth = 5000;
INSERT INTO mdl_logstore_standard_log
WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 2000)
SELECT i, REPEAT(MD5(i), 20) FROM n;

CREATE VIEW mdl_sample_view AS SELECT id FROM mdl_config;
ANALYZE TABLE mdl_config, mdl_logstore_standard_log;

CREATE USER 'moodle_audit'@'%' IDENTIFIED BY '$MYSQL_PASSWORD';
GRANT SELECT ON \`$MYSQL_DATABASE\`.* TO 'moodle_audit'@'%';
SQL
