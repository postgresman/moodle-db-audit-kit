# Database support

All values come from database metadata. The checks do not run `COUNT(*)`, `EXPLAIN ANALYZE` or any query on Moodle
tables. Results cover the whole configured database, not only tables with the Moodle prefix.

| Engine     | Versions | Notes                                                                           |
|------------|----------|---------------------------------------------------------------------------------|
| MySQL      | 8.0+     | MariaDB is detected and reported as unsupported                                 |
| PostgreSQL | 15+      | Compatible products that do not identify themselves as PostgreSQL are `unknown` |

DB-002 reports an unsupported engine or version as `warning`, and the other checks still run. The Moodle version is not
detected.

## Database size (DB-003)

The numbers of the two engines measure different things and must not be compared.

| | MySQL | PostgreSQL |
|---|---|---|
| Source | `information_schema.tables` | `pg_database_size()` |
| Includes | Data and index pages of the tables visible to the account | All files of the database, including system catalogs |
| Split into data and indexes | yes | no |
| Accuracy | Approximate for InnoDB. Cached for up to `information_schema_stats_expiry` seconds (24 hours by default) | Current size on disk |

When MySQL reports no size, the database is empty or the account cannot see its tables. The result is then `unknown`,
not zero.

## Largest tables (DB-004)

| | MySQL | PostgreSQL |
|---|---|---|
| Source | `information_schema.tables` | `pg_stat_user_tables` and the size functions |
| Total size | Data plus indexes | Also includes TOAST data and auxiliary files, so it can exceed data plus indexes |
| Row numbers | `table_rows` | `n_live_tup` |
| Views | Excluded | Not part of the source |

**Row numbers are estimates.** For InnoDB, `table_rows` comes from sampled statistics and can be far from the real
number. In PostgreSQL, `n_live_tup` comes from cumulative statistics, which can be off after a bulk load, a crash or a
statistics reset. Use them for orientation only.

A large table is not necessarily a performance problem.

### Which tables are selected

DB-004 to DB-007 use the same selection: the `audit.top_tables` largest tables, and names in alphabetical order when
sizes are equal.

- **MySQL** only lists tables on which the account has a privilege. Hidden tables cannot be told apart from tables that
  do not exist, so the lists are only complete when the account can read the whole database.
- **PostgreSQL** temporary tables, which can belong to any session, are left out.
- **PostgreSQL partitioned tables** store nothing themselves. Their rows are in their partitions, which count as
  separate tables. A partitioned table is therefore listed with 0 bytes, which does not mean that it is empty. DB-005
  marks these tables.

### Locked tables on PostgreSQL

PostgreSQL waits for exclusive locks when it determines the size of a table, for example during `VACUUM FULL` or a
Moodle upgrade. The audit therefore limits the wait to 2 seconds, or less if a shorter `lock_timeout` is configured for
the server or the account. The limit is set inside the transaction of each query, so it ends with the query and never
stays on the connection. If it cannot be set, no audit is performed. When the time is exceeded, the affected check is
`unknown`, also for the tables that are not locked, and the audit continues.

This is independent of `audit.timeout`, which only limits connecting. It is no general limit for the duration of
queries. MySQL connections are not changed.

When the PostgreSQL connection is lost during the audit, the affected check is `unknown` and the audit stops with exit
code 3. It does not reconnect.

### Connection poolers

A direct connection to the server is recommended. PgBouncer in transaction mode is covered by the integration tests:
other clients that share the server connection keep their settings, and no prepared statements are left behind. Other
poolers and PgBouncer in statement mode, which does not allow transactions, are not tested.

## Table and index sizes (DB-005)

DB-004 is the short overview with row estimates. DB-005 shows how the storage of the same tables is divided, and does
not repeat the row estimates. `audit.top_tables` limits the number of tables in both.

| Value | MySQL | PostgreSQL |
|---|---|---|
| Data size | `DATA_LENGTH`. For InnoDB the clustered index, which holds the rows and the primary key | `pg_relation_size()`: the main table file, including reusable space |
| Index size | `INDEX_LENGTH`. For InnoDB secondary indexes only | `pg_indexes_size()`: all indexes, including the primary key |
| TOAST size | Not applicable | Large values stored outside the main file, with their index |
| Free size | `DATA_FREE`: allocated but unused. **Not** guaranteed to be reclaimable, and for a shared tablespace it is the free space of the whole tablespace | Not reported |
| Total size | Data plus indexes | Everything, including small auxiliary files |

Because of these differences, sizes of the two engines are not directly comparable.

## Index inventory (DB-006)

The inventory covers the indexes of the `audit.top_tables` largest tables. Unusable PostgreSQL indexes are always listed.

| | MySQL | PostgreSQL |
|---|---|---|
| Source | `information_schema.statistics` | `pg_index` and related catalogs |
| Columns | In index order, with prefix length and `DESC` | In index order, with `DESC`, and `NULLS FIRST` or `NULLS LAST` when it is not the default |
| Expressions | In parentheses (MySQL 8.0.13+) | In parentheses |
| Included columns | Not supported by the engine | Listed separately |
| Partial indexes | Not supported by the engine | Condition is shown |
| Cardinality | Estimate, can be outdated | Not available per index |
| State | Visible or invisible | Valid and ready |

- **The inventory does not establish that an index should be dropped.** Usage is not inspected, and similar indexes are
  not judged.
- An invisible MySQL index is ignored by the optimizer by default, but may still be needed.
- An invalid or not ready PostgreSQL index is reported as `warning`. It can be the result of a failed build, or of a
  build that is still running.
- Operator classes and collations are not shown.
- Selected tables without indexes are listed separately. That is not necessarily a problem.
- **Expressions and conditions can contain literal values**, such as an email address or a customer number. The output
  contains a warning when any are shown. Review them before sharing a report. They are not hidden automatically.
- PostgreSQL expressions are put on one line. Quoted text in them is not changed.
- MySQL expressions are shown exactly as the server returns them. They can contain its escaping and character set
  prefixes: `'it''s'` can appear as `_utf8mb4\'it\\\'s\'`.

## Database statistics (DB-007)

**PostgreSQL.** Reads `pg_stat_user_tables`: estimated live and dead rows, changes since the last analyze, and the last
manual and automatic vacuum and analyze runs in UTC.

- `not recorded` means that no run is known since the statistics were last reset. New, small or rarely changed tables
  often have none. It is not proof of a problem, and never raises the severity.
- There are no thresholds for dead rows or age, because no value fits every site.
- A recent run does not prove that the statistics are accurate for every query.
- When `track_counts` is off or cannot be read, the result is `unknown`.

**MySQL.** Reads row estimates and average row sizes from `information_schema.tables`, and the settings
`innodb_stats_persistent`, `innodb_stats_auto_recalc` and `information_schema_stats_expiry`. The result is `info`, and
the maintenance history is `not available`, because this metadata does not show when statistics were last calculated.
The result is only `unknown` when no estimates are available either.

- `UPDATE_TIME` is not a reliable indicator of freshness and is not used. For InnoDB it can be empty, is lost on
  restart, and describes data changes instead of statistics.
- MySQL has no equivalent of the PostgreSQL vacuum and dead row statistics.

## Moodle schema recognition (DB-008)

Looks for seven core table names with the configured prefix: `user`, `course`, `context`, `config`, `course_modules`,
`logstore_standard_log` and `task_scheduled`. Only names are compared. No table content is read.

| Result | Meaning |
|---|---|
| `pass` | All seven names were found |
| `warning` | Some or all names are missing |
| `unknown` | Some or all names are not visible, and may still exist |

- **MySQL** looks in the configured database. It hides tables without privileges, so an absent table is always
  `not visible`, never `missing`. Case is compared like the server does (`lower_case_table_names`).
- **PostgreSQL** looks in the schemas of the account's search path, which is where unqualified names are found. The same
  name in another schema does not count, but that schema is shown. A table in a schema that the account cannot use is
  `not visible`. If Moodle uses another schema, set the search path of the audit account, for example with
  `ALTER ROLE moodle_audit SET search_path = moodle_schema`.
- It does **not** identify the Moodle version, and a match does not prove that the installation is complete, healthy or
  in use. A missing match does not prove that the database does not belong to Moodle.
- Plugin tables are not expected or checked.
