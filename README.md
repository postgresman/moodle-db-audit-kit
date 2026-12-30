# Moodle DB Audit Kit

A standalone PHP command-line application for read-only auditing of Moodle database metadata. It is not a Moodle
plugin and does not need a Moodle installation.

## Status

**Early development (Milestone 1). Audit checks are not implemented yet.** The application can load and validate
its configuration and test the database connection. The `audit` command performs no audit and generates no report.

## Requirements

- PHP 8.2 or newer with the PDO extension
- `pdo_mysql` for MySQL, `pdo_pgsql` for PostgreSQL
- Composer 2

Supported databases:

| Database   | Versions | `driver` |
|------------|----------|----------|
| MySQL      | 8.0+     | `mysql`  |
| PostgreSQL | 15+      | `pgsql`  |

The server version is not checked yet.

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

All keys are required:

| Key                     | Description                                                                       |
|-------------------------|-----------------------------------------------------------------------------------|
| `database.driver`       | `mysql` or `pgsql`                                                                |
| `database.host`         | Host name or IP address. With MySQL, `localhost` uses a socket; `127.0.0.1` uses TCP |
| `database.port`         | 1-65535                                                                           |
| `database.database`     | Database name: letters, digits, `_`, `$`, `.`, `-`                                |
| `database.username`     | Database account, preferably a dedicated read-only one                            |
| `database.password_env` | Name of the variable holding the password: uppercase letters, digits, `_`         |
| `database.prefix`       | Moodle table prefix: lowercase letters, digits, `_`; at most 32 characters. Use `''` for none |
| `audit.profile`         | `free`                                                                            |
| `audit.timeout`         | Seconds, 1-300. Currently used as the connection timeout                          |
| `audit.top_tables`      | 1-1000. Not used yet                                                              |
| `report.format`         | `html`. Not used yet                                                              |
| `report.output`         | Report path. Not used yet                                                         |

## Commands

```bash
php bin/audit list
php bin/audit version
php bin/audit connection:test --config=config/audit.yaml
php bin/audit audit --config=config/audit.yaml   # validates the configuration only
```

| Exit code | Meaning                                                     |
|-----------|-------------------------------------------------------------|
| 0         | Success                                                     |
| 1         | Unexpected error                                            |
| 2         | Missing or invalid configuration                            |
| 3         | Database connection failed                                  |
| 4         | Not implemented yet (always returned by `audit` for a valid configuration) |

## Docker development environment

It provides PHP 8.2, MySQL 8.0 and PostgreSQL 15, with development-only credentials and empty databases.

```bash
cp .env.example .env          # on Linux, also set HOST_UID and HOST_GID
docker compose up -d --build --wait
docker compose exec php composer install
docker compose exec php composer test
docker compose exec php composer test:integration
```

From the `php` container, the database hosts are `mysql` (port 3306) and `postgres` (port 5432). From the host, use
127.0.0.1 with the ports set in `.env` (33306 and 35432 by default).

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
