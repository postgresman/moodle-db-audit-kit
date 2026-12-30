#!/bin/sh
# Run by the PostgreSQL image when the data volume is first created.
# DEVELOPMENT ONLY: sample tables and a read-only account for the integration tests.
set -eu

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<SQL
CREATE TABLE mdl_config (id BIGINT PRIMARY KEY, name VARCHAR(255), value TEXT);
INSERT INTO mdl_config VALUES (1, 'sample', 'value');

CREATE TABLE mdl_logstore_standard_log (id BIGSERIAL PRIMARY KEY, other TEXT);
INSERT INTO mdl_logstore_standard_log (other) SELECT repeat(md5(i::text), 20) FROM generate_series(1, 2000) i;
CREATE INDEX mdl_log_other_ix ON mdl_logstore_standard_log (left(other, 100));
ANALYZE;

CREATE ROLE moodle_audit LOGIN PASSWORD '$POSTGRES_PASSWORD';
GRANT CONNECT ON DATABASE "$POSTGRES_DB" TO moodle_audit;
GRANT USAGE ON SCHEMA public TO moodle_audit;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO moodle_audit;
SQL
