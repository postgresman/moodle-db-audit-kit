# Moodle DB Audit Kit

A standalone PHP command-line application for read-only auditing of Moodle database metadata. It is not a Moodle
plugin and does not need a Moodle installation.

## Status

**Early development (Milestone 3).** The checks listed below are implemented and print their findings to the
terminal. This is not a complete audit. Report files are not generated yet: the `report` settings are validated but
not used.

The tool provides evidence and recommendations from database metadata. It cannot find every performance problem.
It is an independent project and not an official Moodle product.

## Requirements

- PHP 8.2 or newer with the PDO extension
- `pdo_mysql` for MySQL, `pdo_pgsql` for PostgreSQL
- Composer 2

Supported databases:

| Database   | Versions | `driver` |
|------------|----------|----------|
| MySQL      | 8.0+     | `mysql`  |
| PostgreSQL | 15+      | `pgsql`  |

See [docs/databases.md](docs/databases.md) for what each engine reports.

## Installation

From the project directory:

```bash
composer install
```

## Configuration

```bash
cp config/audit.example.yaml config/audit.yaml
```

Edit `config/audit.yaml`, then set the environment variable named by `password_env`. This prompts for the
password, so that it does not end up in the shell history:

```bash
read -rs MOODLE_DB_PASSWORD && export MOODLE_DB_PASSWORD
```

All keys are required, except `database.tls`:

| Key                     | Description                                                                       |
|-------------------------|-----------------------------------------------------------------------------------|
| `database.driver`       | `mysql` or `pgsql`                                                                |
| `database.host`         | Host name or IP address. With MySQL, `localhost` uses a socket; `127.0.0.1` uses TCP |
| `database.port`         | 1-65535                                                                           |
| `database.database`     | Database name: letters, digits, `_`, `$`, `.`, `-`                                |
| `database.username`     | Database account, preferably a dedicated read-only one                            |
| `database.password_env` | Name of the variable holding the password: uppercase letters, digits, `_`         |
| `database.prefix`       | Moodle table prefix: lowercase letters, digits, `_`; at most 32 characters. Use `''` for none |
| `database.tls`          | Optional, see [TLS](#tls)                                                         |
| `audit.profile`         | `free`                                                                            |
| `audit.timeout`         | Seconds, 1-300. Limits connecting only, **not** the duration of queries. On PostgreSQL, waiting for locks is [limited separately](docs/databases.md#locked-tables-on-postgresql) |
| `audit.top_tables`      | Number of tables covered by DB-004 to DB-007, 1-1000                              |
| `report.format`         | `html`. Not used yet                                                              |
| `report.output`         | Report path. Not used yet                                                         |

### TLS

```yaml
database:
  # ...
  tls:
    mode: verify-full        # default
    ca: /path/to/ca.pem
    cert: /path/to/client.pem   # optional client certificate, together with key
    key: /path/to/client.key
```

| `mode`        | Encrypted | Certificate chain verified | Host name verified | MySQL | PostgreSQL |
|---------------|-----------|----------------------------|--------------------|-------|------------|
| `verify-full` | yes       | yes                        | yes                | yes   | yes        |
| `verify-ca`   | yes       | yes                        | no                 | no    | yes        |
| `require`     | yes       | no                         | no                 | yes   | yes        |

`ca` is required, except with `require`, where it is not allowed. Paths must not contain spaces, quotes, backslashes,
`;` or `=`. See [docs/security.md](docs/security.md#tls) for details.

## Commands

```bash
php bin/audit list
php bin/audit version
php bin/audit connection:test --config=config/audit.yaml
php bin/audit audit --config=config/audit.yaml
```

| Exit code | Meaning                                                     |
|-----------|-------------------------------------------------------------|
| 0         | Success                                                     |
| 1         | Unexpected error                                            |
| 2         | Missing or invalid configuration                            |
| 3         | Database connection failed, or was lost during the audit    |
| 4         | No audit was performed, although the connection works       |

`audit` returns 0 when it ran, **whatever it found**. Read the findings: 0 does not mean that there are no problems.

## Checks

| Code    | Reports                                                                                     |
|---------|---------------------------------------------------------------------------------------------|
| DB-001  | Whether the connection is usable                                                            |
| DB-002  | Database engine and server version, and whether this tool supports them                     |
| DB-003  | Database size                                                                               |
| DB-004  | Largest tables, with **estimated** row numbers. `audit.top_tables` sets how many are listed |
| DB-005  | Data and index sizes of the largest tables, with engine-specific storage details            |
| DB-006  | Indexes of the largest tables: columns, uniqueness, type and state, and tables without any   |
| DB-007  | Row estimates and, on PostgreSQL, the recorded vacuum and analyze runs                       |
| DB-008  | Whether seven selected Moodle core table names exist for the configured prefix              |
| ACC-001 | Write privileges of the account. Conservative: finding none is not proof of read-only access |

Severities: `critical`, `warning`, `info`, `pass`, and `unknown` when something could not be determined.
For ACC-001, `warning` means that write privileges were found, `unknown` that the inspection was inconclusive, and
`info` that none were found. See [docs/security.md](docs/security.md#what-the-privilege-inspection-verifies).

Some limits to keep in mind, explained in [docs/databases.md](docs/databases.md):

- Row numbers, dead rows and cardinalities are estimates, never exact counts.
- DB-006 is an inventory. It does not show that an index is unused, redundant or safe to drop. The only `warning` is
  for PostgreSQL indexes that the server marks as invalid or not ready.
- Index expressions and conditions in DB-006 can contain sensitive or personal values. Review them before sharing a
  report.
- DB-007 has no maintenance history on MySQL, because its regular metadata does not show when statistics were last
  maintained.
- MySQL only shows tables on which the account has a privilege. Others are missing from the results without notice.
- On PostgreSQL, a direct connection is recommended. PgBouncer in transaction mode is
  [tested as well](docs/databases.md#connection-poolers), other poolers are not.
- DB-008 compares table names only. It neither identifies the Moodle version nor proves that a database is, or is not,
  a working Moodle database.

The checks only read metadata. They do not count rows or scan Moodle tables.

## Docker development environment

It provides PHP 8.2, MySQL 8.0 and PostgreSQL 15 with development-only credentials, a few sample tables, a read-only
account (`moodle_audit`), generated TLS certificates, and PgBouncer for the integration tests.

```bash
cp .env.example .env          # on Linux, also set HOST_UID and HOST_GID
docker compose up -d --build --wait php
docker compose exec php composer install
docker compose exec php composer test
```

This starts PHP and the databases it needs, without building or starting PgBouncer. The integration tests need
PgBouncer as well, so start all services first:

```bash
docker compose up -d --build --wait
docker compose exec php composer test:integration
```

From the `php` container, the database hosts are `mysql` (port 3306) and `postgres` (port 5432). From the host, use
127.0.0.1 with the ports set in `.env` (33306 and 35432 by default).

The CA certificate is `/certs/ca.pem` in the `php` container, and a client certificate is `/certs/client.pem` with
`/certs/client.key`. The server certificates are only valid for the host
names `mysql` and `postgres`.

The sample data and the read-only account are created with the database volumes. If your volumes are older than
Milestone 2, recreate them with `docker compose down -v`, which deletes their content.

```bash
docker compose down           # stop
docker compose down -v        # stop and delete the development databases
```

## Development

```bash
composer test                 # unit tests, no database needed
composer test:integration     # skipped unless the AUDIT_TEST_* variables are set
composer analyse              # PHPStan
composer format:check
composer format
```

## Security

Use a dedicated database account with read-only privileges. The application is designed for inspection only, but
only the database can enforce read-only access. Never commit credentials. See [docs/security.md](docs/security.md).

## License

[MIT](LICENSE)
