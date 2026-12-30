# Security

## Read-only access must be enforced by the database

Moodle DB Audit Kit is designed to only inspect a database. That is a design goal, not an enforcement
mechanism:

- PDO has no portable read-only mode. A connection can do whatever its account is allowed to do.
- A bug, a compromised dependency or a modified copy of the application could send any statement.
- `connection:test` confirms that a connection works. It does **not** check the account's privileges.
- `audit` inspects the privileges (ACC-001), but cannot prove that an account is read-only. See below.

Only the privileges of the database account can guarantee that nothing is modified. Always use a dedicated
account with read-only privileges, never the account Moodle itself uses.

A database administrator can create one as follows. Adjust the names, host and password. The application never
runs these statements.

MySQL:

```sql
CREATE USER 'moodle_audit'@'audit-host' IDENTIFIED BY '<strong password>';
GRANT SELECT ON moodle.* TO 'moodle_audit'@'audit-host';
```

PostgreSQL, connected to the Moodle database (assuming the `public` schema):

```sql
CREATE ROLE moodle_audit LOGIN PASSWORD '<strong password>';
GRANT CONNECT ON DATABASE moodle TO moodle_audit;
GRANT USAGE ON SCHEMA public TO moodle_audit;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO moodle_audit;
```

`SELECT` also gives access to Moodle's personal data, so protect this account like any other sensitive
credential. The current checks never read the content of Moodle tables. MySQL, however, only shows metadata of
tables on which the account has a privilege, so `SELECT` is what makes them visible. On PostgreSQL the current checks
need `CONNECT`, and `USAGE` on the Moodle schema for DB-008; the other grants above are not needed yet.

No check needs more than that: no access to the `mysql` or `performance_schema` databases, no `PROCESS` privilege, and
no additional PostgreSQL role. Metadata that the account cannot read is reported as `unknown`, never as "no problems
found":

- If the server refuses a query, the finding is `unknown` and contains only the SQLSTATE code.
- If MySQL hides all tables, DB-003 to DB-007 are `unknown`. If it hides only some, they are missing from the results
  without notice, because MySQL does not say that it hides them.
- DB-008 shows a table as `not visible` when it may exist but the account cannot see or use it.

**Review reports before sharing them.** Index expressions and conditions (DB-006) can contain literal values that are
sensitive or personal, for example `WHERE email = 'jane@example.com'`. They are shown unchanged. The output contains a
warning when there are any.

## What the privilege inspection verifies

ACC-001 reads privilege metadata. It never tries to write, not even in a transaction that is rolled back.

| Result    | Meaning                                                                            |
|-----------|------------------------------------------------------------------------------------|
| `warning` | The metadata shows at least one privilege that allows changes                      |
| `unknown` | None was found, but something could not be inspected or interpreted                |
| `info`    | None was found in the inspected metadata. This is **not** a guarantee              |

It never returns `pass`.

**MySQL.** The output of `SHOW GRANTS` for the current account is inspected, at global, schema, table and column
level. The privileges of active roles are included. The result is `unknown` when the account has any role (its other
privileges are not inspected), partial revokes that limit all of its global write privileges, or privileges whose effect depends on their use (such as `EXECUTE`, `FILE`, `SUPER`, `GRANT OPTION` or dynamic
privileges), unless a definite write privilege is found as well.

**PostgreSQL.** Role attributes and effective privileges, including inherited and `PUBLIC` ones, are inspected in the
current database: tables, views, columns, triggers, sequences, schemas, the predefined write roles, and ownership of
the database, schemas, tables, views and functions. The result is `unknown` when the account belongs to roles it does
not inherit from, can execute `SECURITY DEFINER` functions, or holds `REFERENCES` or write privileges in schemas it
cannot currently use, unless a definite write privilege is found as well.

**Not inspected:** views and routines that run with another account's privileges, other PostgreSQL databases on the
same server, extensions and foreign servers that can reach other systems, and temporary tables and large objects, which
PostgreSQL lets most accounts create by default.

**Read-only flags are not privileges.** Values such as `read_only` in MySQL or `transaction_read_only` in PostgreSQL
are listed as evidence, or as `unknown` when the server does not report them, but never change the result. They describe the current server or session, can often be changed,
and say nothing about what the account may do otherwise.

## TLS

Without a `database.tls` section the drivers keep their default behavior: MySQL connections are **not encrypted**, and
PostgreSQL uses TLS when the server offers it, but does not verify the server. Configure TLS whenever the connection
leaves the machine or a trusted network.

- The default mode is `verify-full`, which checks the certificate chain and the host name. It needs a CA file.
  For a publicly trusted certificate, use the CA bundle of the operating system.
- `require` encrypts but does not verify the server, so it does not protect against an active attacker. It must be
  chosen explicitly.
- There is no fallback. When TLS is configured and cannot be established as requested, the connection fails.
  For MySQL, the tool also asks the server whether the session is really encrypted, because the PHP driver does not
  guarantee it.
- `verify-ca` is not available for MySQL, because the PHP driver cannot verify the chain without the host name. The
  certificates that MySQL generates automatically do not contain the host name and fail with `verify-full`.
- Client certificates are optional. The integration tests check with both servers that a trusted one is accepted and an
  untrusted one is refused. Accounts that *require* a certificate are not part of the automated tests.
- PostgreSQL refuses a client key that other users can read. Use `chmod 600`.
- Errors do not contain the certificate and key paths.

## Credentials and environment variables

- The configuration file holds the *name* of an environment variable (`password_env`), never the password. A
  `password` key is rejected.
- A missing or empty variable is an error. There are no default credentials.
- Error messages do not contain the password. Validation errors name the field but do not repeat the rejected
  value, and the password is masked in database driver messages.
- Error messages do contain the host, port, database name and possibly the username. Review them before
  sharing.

Environment variables keep the password out of files and out of the command line, but they are not a vault: they
can be visible to other processes of the same user and to administrators. Set the variable only for the session
that needs it, avoid leaving it in the shell history, and prefer a secret manager for automated runs.

## Never commit production credentials

Git history is permanent and widely copied: a secret that was committed once must be considered public, even if a
later commit removes it. If this happens, change the password first, then clean up the history.

`.env` and `config/*.yaml` (except the example) are ignored by git. The values in `.env.example` are for the
local Docker environment only and must not be used anywhere else.
