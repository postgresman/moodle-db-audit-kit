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
