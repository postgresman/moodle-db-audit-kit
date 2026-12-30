# Security

## Read-only access must be enforced by the database

Moodle DB Audit Kit is designed to only inspect a database. That is a design goal, not an enforcement
mechanism:

- PDO has no portable read-only mode. A connection can do whatever its account is allowed to do.
- A bug, a compromised dependency or a modified copy of the application could send any statement.
- `connection:test` confirms that a connection works. It does **not** check the account's privileges.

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
credential. The exact minimum privileges will be documented together with the audit checks.

Where possible, run the tool on a trusted network or through a tunnel. The configuration has no TLS options yet.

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
