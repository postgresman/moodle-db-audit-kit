# Moodle DB Audit Kit — Milestone 1 Implementation Prompt

You are working as a Senior PHP Architect and Senior Backend Developer inside the existing Moodle DB Audit Kit repository.

Your task is to implement **Milestone 1 only**. Make actual changes to the repository, run the available checks, fix problems, and report the results.

Do not implement audit checks DB-001 through DB-008 yet. Do not start Milestone 2.

---

## 1. Product context

**Product:** Moodle DB Audit Kit  
**Type:** Standalone PHP CLI application  
**Purpose:** Read-only auditing of Moodle database metadata.  
**Supported databases:** MySQL 8.0+ and PostgreSQL 15+.  
**PHP:** 8.2+  
**Free Edition:** Public GitHub repository, MIT license.  
**PRO Edition:** Separate commercial ZIP distribution, out of scope for this milestone.

This is not a Moodle plugin and must not depend on a Moodle installation.

The application will eventually use Symfony Console, PDO, YAML configuration, PHPUnit and PHPStan.

---

## 2. Milestone 1 scope

Implement only:

1. Repository inspection and initial project setup.
2. Composer configuration and autoloading.
3. Basic CLI application skeleton using Symfony Console.
4. YAML configuration loading and validation.
5. Core DTOs and contracts.
6. Audit check registry.
7. Database connection factory skeleton supporting MySQL and PostgreSQL PDO drivers.
8. Docker Compose development/test environment with PHP CLI, MySQL 8 and PostgreSQL 15+.
9. Initial unit tests.
10. Basic project documentation and MIT license.

Do not implement database audit SQL or any of the eight audit checks yet.

---

## 3. First inspect the repository

Before changing files:

- Inspect the current directory and existing files.
- Identify whether this is an empty repository or an existing project.
- Inspect any existing `composer.json`, source code, Docker files, tests and documentation.
- Do not overwrite or delete existing work without a clear reason.
- If the repository already contains relevant code, preserve it and adapt the implementation.

Briefly summarize the repository state before making substantial changes.

---

## 4. Recommended project structure

Use this structure unless the existing repository or a clear technical reason suggests a better one:

```text
moodle-db-audit-kit/
├── bin/
│   └── audit
├── config/
│   └── audit.example.yaml
├── src/
│   ├── Command/
│   ├── Contracts/
│   ├── DTO/
│   ├── Database/
│   │   └── ConnectionFactory.php
│   ├── Configuration/
│   └── Support/
├── tests/
│   ├── Unit/
│   └── Integration/
├── docker/
├── .github/
│   └── workflows/
│       └── tests.yml
├── .env.example
├── .gitignore
├── composer.json
├── composer.lock
├── phpunit.xml
├── phpstan.neon
├── LICENSE
├── README.md
└── CHANGELOG.md
```

Use the namespace `MoodleDbAuditKit\` unless the existing project already has an established namespace.

---

## 5. Composer and dependencies

Configure Composer with:

- PHP `^8.2`.
- `symfony/console`.
- A maintained YAML parser, preferably `symfony/yaml`.
- PHPUnit compatible with PHP 8.2.
- PHPStan.
- A code formatter, preferably PHP-CS-Fixer or Laravel Pint.

Use PSR-4 autoloading.

Add useful Composer scripts, for example:

```bash
composer test
composer analyse
composer format:check
composer format
```

Make sure the scripts actually work. Do not add scripts that reference tools or configuration that do not exist.

Commit `composer.lock` to the repository.

---

## 6. CLI skeleton

Create an executable `bin/audit` entry point.

Use Symfony Console.

Implement only these commands:

```bash
php bin/audit list
php bin/audit version
php bin/audit connection:test --config=config/audit.yaml
php bin/audit audit --config=config/audit.yaml
```

For this milestone:

- `list` must display registered commands.
- `version` must display the application version.
- `connection:test` must load and validate configuration, then attempt a database connection.
- `audit` may display a clear “audit checks are not implemented yet” message or a suitable not-yet-available result. Do not pretend an audit was performed.

Use clear error messages and appropriate exit codes.

Do not expose passwords, complete credential-bearing DSNs or secrets in error output.

---

## 7. Configuration

Implement a configuration loader using YAML.

Example `config/audit.example.yaml`:

```yaml
database:
  driver: mysql
  host: 127.0.0.1
  port: 3306
  database: moodle
  username: moodle_audit
  password_env: MOODLE_DB_PASSWORD
  prefix: mdl_

audit:
  profile: free
  timeout: 5
  top_tables: 20

report:
  format: html
  output: ./reports/audit.html
```

Requirements:

- Support `mysql` and `pgsql` drivers only.
- Validate required fields and types.
- Validate port and timeout ranges.
- Validate the table prefix format before it can be used later in SQL.
- Read the password from the environment variable named by `password_env`.
- Never put a real password in the YAML file.
- Do not silently use default database credentials.
- Provide actionable validation errors.
- Do not print the password in validation or connection errors.
- Keep configuration loading separate from database connection logic.

The example configuration must be safe to commit.

Add the real configuration file path to `.gitignore` if appropriate.

---

## 8. Core DTOs and contracts

Create the following components.

### 8.1 Severity

Represent the supported finding severities in one place:

- `critical`
- `warning`
- `info`
- `pass`
- `unknown`

Use a PHP enum if compatible with the project's PHP version.

### 8.2 AuditFinding

Create a readonly DTO with:

- `code: string`
- `severity`
- `title: string`
- `description: string`
- `evidence: array`
- `recommendation: ?string`

Validate required values where appropriate.

### 8.3 AuditContext

Create a DTO containing the dependencies and metadata that checks will eventually need, including:

- PDO connection.
- Database driver/platform.
- Validated configuration.
- Database version, nullable until detected.
- Moodle table prefix.

Avoid global state and service locators.

If some fields cannot yet be populated, model that explicitly rather than inventing values.

### 8.4 AuditCheckInterface

Define:

```php
interface AuditCheckInterface
{
    public function getName(): string;

    public function supports(AuditContext $context): bool;

    /**
     * @return list<AuditFinding>
     */
    public function run(AuditContext $context): array;
}
```

Do not create fake audit checks in this milestone.

### 8.5 CheckRegistry

Implement a small registry that:

- Registers check implementations.
- Prevents duplicate check identifiers/names.
- Returns registered checks.
- Supports lookup by identifier or name if useful.
- Does not execute checks yet.

Keep it simple and testable.

---

## 9. Database connection factory

Create a `ConnectionFactory` using PDO.

Support:

- MySQL PDO driver.
- PostgreSQL PDO driver.

Requirements:

- Build DSNs safely from validated configuration.
- Use PDO exception mode.
- Disable emulated prepares where supported.
- Set a connection timeout where supported.
- Do not log credentials.
- Do not include passwords in thrown exception messages.
- Do not execute mutation queries.
- Do not claim that the connection is read-only merely because PDO is used.

The application is designed for read-only inspection, but database-level read-only permissions are required for enforcement. Document this distinction.

Check whether the relevant PDO drivers are installed and return a clear error if one is missing.

Do not add database-specific audit SQL in this milestone.

---

## 10. Docker development environment

Create a Docker Compose environment with:

- PHP CLI 8.2 or newer.
- MySQL 8.
- PostgreSQL 15 or newer.

Requirements:

- Include health checks for database services.
- Use clearly identified development-only credentials.
- Do not use production secrets.
- Mount the project source into the PHP container.
- Make it possible to run Composer and PHPUnit from the PHP container.
- Enable the required PDO MySQL and PDO PostgreSQL extensions.
- Keep the setup straightforward.

Add `.env.example` with development-only values.

Document startup and shutdown commands.

If Docker is unavailable in the execution environment, still create and validate the configuration as far as possible, and clearly report that runtime verification was not performed.

---

## 11. Initial tests

Use PHPUnit.

Write meaningful unit tests for:

1. Configuration loads a valid MySQL configuration.
2. Configuration loads a valid PostgreSQL configuration.
3. Missing required configuration is rejected.
4. Invalid driver is rejected.
5. Invalid port or timeout is rejected.
6. Missing password environment variable is handled safely.
7. Table prefix validation works.
8. Severity values are valid.
9. AuditFinding stores its data correctly.
10. CheckRegistry registers and retrieves checks.
11. CheckRegistry rejects duplicate registrations.
12. ConnectionFactory rejects unsupported drivers before attempting a connection.
13. Error messages do not expose configured passwords.

Use test doubles where appropriate.

Do not require a running database for unit tests.

Add integration-test scaffolding for MySQL and PostgreSQL, but do not claim integration tests passed unless they were actually run.

---

## 12. Code quality

Apply:

- `declare(strict_types=1);`
- PSR-12 formatting.
- Typed properties and return types.
- Constructor dependency injection.
- Readonly DTOs where appropriate.
- Explicit exception handling.
- Clear naming.
- PHPStan configuration.

Avoid:

- Laravel or another full framework.
- Unnecessary abstractions.
- Static global service locators.
- God classes.
- Duplicate configuration parsing.
- Hardcoded credentials.
- Suppressed exceptions without a reason.
- Fake implementations presented as completed functionality.

---

## 13. Documentation

Create or update:

### README.md

Include:

- Product description.
- Current development status.
- Requirements.
- Installation.
- Docker setup.
- Configuration instructions.
- CLI commands currently available.
- Security notes.
- Supported database drivers.
- MIT license information.

Clearly state that audit checks are not implemented yet in Milestone 1.

### docs/security.md

Document:

- Read-only database account recommendation.
- Credential handling.
- Environment variables.
- Why application design alone does not enforce read-only access.
- Why production credentials must never be committed.

### CHANGELOG.md

Add an initial unreleased entry describing Milestone 1.

### LICENSE

Add the standard MIT license.

Do not invent a copyright holder or year if it is not known. Use a clearly marked placeholder for the owner if necessary.

---

## 14. Acceptance criteria

Milestone 1 is complete only when:

- [ ] Existing repository content has been inspected and preserved.
- [ ] Composer dependencies install successfully, or any environment limitation is clearly reported.
- [ ] PSR-4 autoloading works.
- [ ] `php bin/audit list` works.
- [ ] `php bin/audit version` works.
- [ ] Configuration loading and validation work.
- [ ] MySQL and PostgreSQL connection paths are implemented.
- [ ] Secrets are not exposed in errors or logs.
- [ ] Core DTOs and contracts exist.
- [ ] CheckRegistry works and is tested.
- [ ] Docker Compose configuration is created.
- [ ] PHPUnit unit tests pass.
- [ ] PHPStan runs without errors at the configured level.
- [ ] Formatting check passes.
- [ ] README, security documentation, CHANGELOG and MIT license exist.
- [ ] No audit check is falsely presented as implemented.
- [ ] No database mutation SQL has been introduced.

---

## 15. Execution instructions

Work directly in the repository.

Follow this order:

1. Inspect the repository and summarize its current state.
2. Explain any necessary structure adjustments briefly.
3. Implement Composer and project skeleton.
4. Implement configuration loading and validation.
5. Implement DTOs, contracts and CheckRegistry.
6. Implement the PDO ConnectionFactory.
7. Add Docker Compose and development configuration.
8. Add tests and quality-tool configuration.
9. Add documentation and MIT license.
10. Run all feasible checks.
11. Fix failures.
12. Review the final diff for secrets, unfinished placeholders and accidental scope expansion.

Do not stop after producing a plan. Implement the milestone.

Do not proceed to Milestone 2.

At the end, provide a concise report containing:

- Summary of implemented functionality.
- Important architectural decisions.
- Files created or changed.
- Exact commands executed.
- Actual test results.
- PHPStan and formatting results.
- Docker verification status.
- Known limitations.
- Any remaining work required before Milestone 2.

Never claim that a command or test passed unless you actually executed it and observed the result.

**Start by inspecting the repository, then implement Milestone 1.**
