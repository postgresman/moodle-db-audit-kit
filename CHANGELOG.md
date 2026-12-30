# Changelog

## [Unreleased]

### Added

- CLI application with the `list`, `version`, `connection:test` and `audit` commands.
  `audit` only validates the configuration: no audit checks are implemented yet.
- YAML configuration loading and validation, with the password read from an environment variable.
- Core contracts and DTOs: `Severity`, `AuditFinding`, `AuditContext`, `AuditCheckInterface`.
- `CheckRegistry` for registering audit checks.
- PDO connection factory for MySQL and PostgreSQL.
- Docker Compose development environment with PHP 8.2, MySQL 8.0 and PostgreSQL 15.
- Unit tests, connection integration tests, PHPStan, PHP-CS-Fixer and a GitHub Actions workflow.
- README, security documentation and MIT license.
