# Changelog

## [Unreleased]

### Added

- CLI application with the `list`, `version`, `connection:test` and `audit` commands.
- Audit checks DB-001 (connection), DB-002 (engine and version), DB-003 (database size) and DB-004 (largest
  tables), printed to the terminal by the `audit` command.
- Audit checks DB-005 (table and index sizes), DB-006 (index inventory), DB-007 (database statistics) and DB-008
  (Moodle schema recognition).
- A lock timeout of at most 2 seconds for each audit query on PostgreSQL, so that locked tables do not block the audit.
- ACC-001, a metadata-based inspection of the account's write privileges.
- Optional TLS settings (`database.tls`) with certificate verification by default.
- MySQL and PostgreSQL metadata adapters.
- Sample data, a read-only account and TLS certificates in the Docker development environment.
- YAML configuration loading and validation, with the password read from an environment variable.
- Core contracts and DTOs: `Severity`, `AuditFinding`, `AuditContext`, `AuditCheckInterface`.
- `CheckRegistry` for registering audit checks.
- PDO connection factory for MySQL and PostgreSQL.
- Docker Compose development environment with PHP 8.2, MySQL 8.0 and PostgreSQL 15.
- Unit tests, connection integration tests, PHPStan, PHP-CS-Fixer and a GitHub Actions workflow.
- README, security and database support documentation, and MIT license.
