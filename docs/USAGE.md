# Usage

This page describes how to use the bundle in Doctrine migrations. The main entry point for **creating tables and adding missing columns** is **CreateTablesService**: you pass an introspected schema and a definition (MDK format); the service checks whether each table and each column exists and emits only the needed SQL (CREATE TABLE or ALTER TABLE ADD COLUMN).

**Create tables and columns (current scope):**

| Service / util | Use |
|----------------|-----|
| **CreateTablesService** | `apply(Schema $schema, array $definition)` — creates tables that do not exist; for existing tables: renames columns (RENAME), modifies column type/options, adds missing columns; creates indexes/unique (INDEXES) and foreign keys. Uses introspected schema for checks. |
| **SchemaDefinitionParser** | Parses table definitions (MDK) into DBAL Table objects; `getColumnAddArgs(array $col)` and `getColumnOptions(array $col)` for column add/modify. |
| **MigrationDefinitionKeys (MDK)** | Constants: `TABLES`, `COLUMNS`, `PRIMARY_KEY`, `INDEXES`, `FOREIGN_KEYS`, `RENAME`, `DROP`, `DROP_TABLES`, `DROP_COLUMNS`, `DROP_INDEXES`, `DROP_FOREIGN_KEYS`, `DROP_PRIMARY_KEYS`. |

You typically introspect the schema and pass it to the service: `$schema = $this->connection->createSchemaManager()->introspectSchema();` then `foreach ($service->apply($schema, $definition) as $sql) { $this->addSql($sql); }`. See [MIGRATIONS_API.md](MIGRATIONS_API.md) and [DECLARATIVE_SCHEMA.md](DECLARATIVE_SCHEMA.md). **Order of operations:** (1) Drop FKs/indexes, (2) Drop columns/PK/tables, (3) Create tables, rename/modify/add columns, (4) Create indexes, create FKs — see [DECLARATIVE_SCHEMA.md](DECLARATIVE_SCHEMA.md#order-of-operations-apply-execution-order).

**CreateTablesService behaviour:** If the table does not exist → CREATE TABLE with all defined columns and primary key. If the table exists → rename columns (RENAME), modify column type/options, add missing columns; then create indexes (INDEXES) and foreign keys. Column defs with `MDK::DROP => true` are skipped when adding; use `DROP_COLUMNS` to drop columns. Pass the **introspected** schema so it reflects the current database.

## Table of contents

- [SchemaChecker](#schemachecker)
  - [In the migration with `$this->connection`](#in-the-migration-with-this-connection)
  - [Example: full migration using only SchemaChecker](#example-full-migration-using-only-schemachecker)
  - [Example: list columns and add only the missing ones](#example-list-columns-and-add-only-the-missing-ones)
  - [Available methods](#available-methods)
- [MigrationDefinitionKeys (MDK)](#migrationdefinitionkeys-mdk)
- [Recommended: independent, well-ordered migrations](#recommended-independent-well-ordered-migrations)
- [Renaming a column that has an index](#renaming-a-column-that-has-an-index)
- [CreateTablesService (declarative definitions)](#createtablesservice-declarative-definitions)
- [Reusable audit columns (field dictionary)](#reusable-audit-columns-field-dictionary)
- [Collation gate (`nowo:migrations:check-collations`)](#collation-gate-nowomigrationscheck-collations)
- [Identity / access-key gate (`nowo:migrations:check-key-collations`)](#identity--access-key-gate-nowomigrationscheck-key-collations)
  - [Why a positive list, and not a scan](#why-a-positive-list-and-not-a-scan)
  - [Declaring columns (bundle authors)](#declaring-columns-bundle-authors)
  - [The bundle's own CI gate](#the-bundles-own-ci-gate)
  - [The host-side aggregate run](#the-host-side-aggregate-run)
- [Monotonic versions gate (`nowo:migrations:check-versions`)](#monotonic-versions-gate-nowomigrationscheck-versions)
- [Multiple connections](#multiple-connections)
- [Doctrine migrations versions](#doctrine-migrations-versions)
- [Viewing SQL before running migrations](#viewing-sql-before-running-migrations)
  - [Exporting and viewing SQL before applying](#exporting-and-viewing-sql-before-applying)
- [Executing and committing after each migration](#executing-and-committing-after-each-migration)
  - [Transaction already committed (deprecation) when using DDL on MySQL](#transaction-already-committed-deprecation-when-using-ddl-on-mysql)
  - [AbstractAsset::getName() deprecated (DBAL 5)](#abstractassetgetname-deprecated-dbal-5)
- [Using it from a DDD / hexagonal application](#using-it-from-a-ddd--hexagonal-application)
- [See also](#see-also)

## SchemaChecker

Service that checks whether tables, columns, indexes and foreign keys exist. Requires DBAL 3.5+ or 4.x. Only a missing table yields `false` / `[]`; connection and other database errors are rethrown (they no longer read as "table missing").

### In the migration with `$this->connection`

You don't need to inject the service; the migration's connection is enough:

```php
use Doctrine\DBAL\Schema\Schema;
use Nowo\MigrationsKitBundle\Migration\SchemaChecker;

final class Version20250219000001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $checker = new SchemaChecker($this->connection);

        if (!$checker->tableExists('app_settings')) {
            $this->addSql('CREATE TABLE app_settings (...)');
        }

        if (!$checker->columnExists('app_settings', 'key')) {
            $this->addSql('ALTER TABLE app_settings ADD key VARCHAR(64)');
        }

        if (!$checker->indexExists('users', 'idx_users_email')) {
            $this->addSql('CREATE INDEX idx_users_email ON users (email)');
        }

        if (!$checker->foreignKeyExists('orders', 'fk_orders_user')) {
            $this->addSql('ALTER TABLE orders ADD CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users (id)');
        }
    }
}
```

### Example: full migration using only SchemaChecker

Migration that creates a config table and adds a "feature flag" column to an existing table:

```php
<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Nowo\MigrationsKitBundle\Migration\SchemaChecker;

final class Version20250219120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Config table and beta_enabled column on user';
    }

    public function up(Schema $schema): void
    {
        $checker = new SchemaChecker($this->connection);

        if (!$checker->tableExists('config')) {
            $this->addSql('CREATE TABLE config (
                id INT AUTO_INCREMENT NOT NULL,
                key_name VARCHAR(64) NOT NULL,
                value LONGTEXT DEFAULT NULL,
                PRIMARY KEY(id),
                UNIQUE INDEX UNIQ_config_key (key_name)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        }

        if ($checker->tableExists('user') && !$checker->columnExists('user', 'beta_enabled')) {
            $this->addSql('ALTER TABLE user ADD beta_enabled TINYINT(1) DEFAULT 0 NOT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        $checker = new SchemaChecker($this->connection);
        if ($checker->columnExists('user', 'beta_enabled')) {
            $this->addSql('ALTER TABLE user DROP beta_enabled');
        }
        $this->addSql('DROP TABLE IF EXISTS config');
    }
}
```

### Example: list columns and add only the missing ones

Useful when a table may have different versions per environment:

```php
$checker = new SchemaChecker($this->connection);

if (!$checker->tableExists('invoice')) {
    $this->addSql('CREATE TABLE invoice (...)');
    return;
}

$columns = $checker->listTableColumns('invoice');
$wanted = ['tax_amount', 'discount_percent', 'notes'];

foreach ($wanted as $col) {
    if (!in_array($col, $columns, true)) {
        $this->addSql("ALTER TABLE invoice ADD {$col} ...");
    }
}
```

### Available methods

| Method | Description |
|--------|-------------|
| `tableExists(string $tableName): bool` | Whether the table exists |
| `columnExists(string $table, string $column): bool` | Whether the column exists on the table |
| `indexExists(string $table, string $indexName): bool` | Whether the index exists |
| `hasPrimaryKey(string $tableName): bool` | Whether the table has a primary key |
| `foreignKeyExists(string $table, string $fkName): bool` | Whether the foreign key exists |
| `listTableColumns(string $table): array` | List of column names for the table |
| `getConnection(): Connection` | Get the DBAL connection |
| `getSchemaManager(): AbstractSchemaManager` | Get the DBAL schema manager (for introspection) |

Table/column/index names are normalized (quotes stripped), so you can pass names with or without backticks depending on the driver.

---

## MigrationDefinitionKeys (MDK)

Use the **MigrationDefinitionKeys** constants (alias **MDK**) for definition arrays passed to **CreateTablesService::apply()**:

```php
use Nowo\MigrationsKitBundle\Migration\MigrationDefinitionKeys as MDK;

$definition = [
    MDK::TABLES => [
        'users' => [
            MDK::COLUMNS => [
                ['name' => 'id', 'type' => 'integer', 'autoincrement' => true, 'notnull' => true],
                ['name' => 'email', 'type' => 'string', 'length' => 180, 'notnull' => true],
            ],
            MDK::PRIMARY_KEY => [['columns' => ['id']]],
            MDK::INDEXES => [['columns' => ['email'], 'unique' => true]],
        ],
    ],
];
```

**Model:** `columns`, `primary_key`, `indexes`, and `foreign_keys` are **arrays of associative arrays**. Each element has a `name` or `columns` and optional `drop`, `rename`, or type/options. Shortcuts: `drop_columns`, `drop_indexes`, `drop_foreign_keys`, `drop_primary_keys` (arrays of names). See [DECLARATIVE_SCHEMA.md](DECLARATIVE_SCHEMA.md) and the docblock in `MigrationDefinitionKeys.php` for the full structure.

---

## Recommended: independent, well-ordered migrations

**Order is handled by the bundle:** drops are always applied as FK → index → column; adds as columns → primary_key → indexes → foreign_keys. You can mix `drop_columns`, `drop_indexes`, add column + index + FK in one definition and the emitted SQL will be in a safe order.

**Even so, we recommend using separate migrations** when you add a column that will later have an index or foreign key:

1. **Migration 1:** Add the column only (e.g. `user_id`).
2. **Migration 2:** Add the index on that column.
3. **Migration 3:** Add the foreign key on that column.

When **dropping** columns that have indexes, prefer two phases: first migration drop the indexes, second migration drop the columns (same idea: one concern per migration, correct order guaranteed by the bundle if you do both in one).

Benefits:

- **Stable:** Each step is small and clear; fewer ordering or platform quirks.
- **Simple:** One concern per migration; easier to read and review.
- **Clear rollback:** Reverting one migration does one thing (e.g. drop FK only).
- **Less confusion:** No need to remember that “column first, then index, then FK” inside the same definition.

Example (recommended — 3 migrations):

```php
// Migration 1: add column only
$definition = [
    MDK::TABLES => [
        'orders' => [
            MDK::COLUMNS => [
                ['name' => 'user_id', 'type' => 'integer', 'notnull' => false],
            ],
        ],
    ],
];

// Migration 2: add index on user_id
$definition = [
    MDK::TABLES => [
        'orders' => [
            MDK::INDEXES => [
                ['columns' => ['user_id'], 'unique' => false],
            ],
        ],
    ],
];

// Migration 3: add foreign key on user_id
$definition = [
    MDK::TABLES => [
        'orders' => [
            MDK::FOREIGN_KEYS => [
                [
                    'columns' => ['user_id'],
                    'foreign_table' => 'users',
                    'foreign_columns' => ['id'],
                ],
            ],
        ],
    ],
];
```

You can still put column + index + FK in one migration if you prefer; the service will emit the SQL in the right order. The recommendation is for clarity and stability, not a technical limitation.

---

## Renaming a column that has an index

If you rename a column that **is part of an index** (or unique constraint), the index is tied to the old column name. Depending on the database, renaming the column may invalidate the index or the engine may update it automatically. To be **safe and portable**, you should:

1. **Drop the index** on the old column name.
2. **Rename the column** to the new name.
3. **Create the index** on the new column name.

The bundle applies operations in that order: first **drop_indexes** (and other drops), then **columns** (including renames), then **indexes** (adds). So you can do all three steps in **one migration** by listing them in the same definition:

```php
use Nowo\MigrationsKitBundle\Migration\SchemaNameGenerator;

$tableName = 'my_table';
$oldColumn = 'title';
$newColumn = 'name';
$idxName = SchemaNameGenerator::generateIndexName($tableName, [$oldColumn]);

$definition = [
    MDK::TABLES => [
        $tableName => [
            MDK::DROP_INDEXES => [$idxName],                    // 1) drop index on old column
            MDK::COLUMNS => [
                ['name' => $oldColumn, MDK::RENAME => $newColumn], // 2) rename column
            ],
            MDK::INDEXES => [
                ['columns' => [$newColumn], 'unique' => false],   // 3) add index on new column
            ],
        ],
    ],
];
```

**Order applied by the bundle:** Phase 1 runs first (so `drop_indexes` is applied), then column renames (Phase 3a), then new indexes are added (Phase 4a). So the emitted SQL order is correct.

**Alternative (separate migrations):** If you prefer one concern per migration, use three migrations: (1) drop the index, (2) rename the column, (3) add the index on the new name. Same idea when reverting (down): drop the new index, rename back, then add the old index.

**Same logic for unique constraints:** If the column has a unique index, drop that index (by name) before the rename, then add the unique index on the new column name.

---

## CreateTablesService (declarative definitions)

To drive migrations from a **declarative array** (tables, columns, indexes, foreign keys) and emit only the needed SQL, use **CreateTablesService**. You pass an **introspected** schema and a definition array (MDK format). The service uses the schema for all checks (table/column/index/FK existence).

- **Checks:** Use `$schema = $this->connection->createSchemaManager()->introspectSchema()` so the schema reflects the current database; then pass it to `$service->apply($schema, $definition)`.
- **When the table does not exist:** If the definition for that table has **only** column entries with `RENAME` (no full column types), the service does nothing (no CREATE TABLE and no renames). Otherwise it creates the table.
- **Apply order (enforced by the bundle):** Drops: FKs → indexes → columns → PK → tables. Adds: create tables → rename columns → modify columns → add columns → indexes → foreign keys.

- **apply(Schema $schema, array $definition): array**  
  Returns the list of SQL statements. Add each with `$this->addSql($sql)` in a loop.

Build the service with `new CreateTablesService($this->connection, new SchemaDefinitionParser())`.

See [DECLARATIVE_SCHEMA.md](DECLARATIVE_SCHEMA.md) for the definition format, [FLOWCHARTS.md](FLOWCHARTS.md) for flow diagrams (checks and API used), and [EXAMPLE.md](EXAMPLE.md) for minimal migration examples.

---

## Reusable audit columns (field dictionary)

The bundle provides **`Nowo\MigrationsKitBundle\FieldDictionary\IdField`** for the standard primary key column: use **`IdField::column()`** in `MDK::COLUMNS` and **`IdField::primaryKey()`** in `MDK::PRIMARY_KEY`. The demos use it for the `id` column in their migrations.

To avoid repeating the same audit column definitions (timestamps, user references), you can use a **field dictionary** class in your project. The demos ship with **`migrations/FieldDictionary/AuditFields`** (namespace `DoctrineMigrations\FieldDictionary`), which provides:

- **Timestamps:** `AuditFields::createdAt()`, `AuditFields::updatedAt()`, `AuditFields::timestampColumns()` — use in `MDK::COLUMNS`.
- **User references** (created_by / updated_by), in two phases: **Phase 1** — add column only: `AuditFields::createdBy()`, `AuditFields::updatedBy()`, or `AuditFields::userRefColumns()` in `MDK::COLUMNS`. **Phase 2** — add foreign key: `AuditFields::createdByForeignKey($userTableName)`, `AuditFields::updatedByForeignKey($userTableName)`, or `AuditFields::userRefForeignKeys($userTableName)` in `MDK::FOREIGN_KEYS`.

Add to your app: create `migrations/FieldDictionary/AuditFields.php` (or copy from the demo) and register the namespace in `composer.json` autoload: `"DoctrineMigrations\\FieldDictionary\\": "migrations/FieldDictionary/"`. See [demo/README.md](../demo/README.md#field-dictionary-optional) for the full API and usage.

---

## Collation gate (`nowo:migrations:check-collations`)

A table created with the server default (e.g. `utf8mb4_0900_ai_ci` on MySQL 8+) next to `utf8mb4_unicode_ci` tables
breaks joins and comparisons on string columns with MySQL error 1267 *Illegal mix of collations*. The command compares
the database with **one** expected collation and exits non-zero for CI:

```bash
php bin/console nowo:migrations:check-collations                          # configured connection / collation
php bin/console nowo:migrations:check-collations --expected=utf8mb4_unicode_ci
php bin/console nowo:migrations:check-collations --connection=legacy --ignore-table='archive_*'
php bin/console nowo:migrations:check-collations -v                       # also lists the ignored objects
```

```text
  table tasks: collation utf8mb4_0900_ai_ci (expected utf8mb4_unicode_ci)
  column orders.note: collation latin1_swedish_ci (expected utf8mb4_unicode_ci)
FAIL: 2 object(s) not in utf8mb4_unicode_ci on mysql.
```

| Platform | Checked |
|----------|---------|
| MySQL / MariaDB | every base table (`information_schema.TABLES.TABLE_COLLATION`) and, with `check_columns`, every string column (views excluded); with `check_database`, the database default collation and character set |
| PostgreSQL | columns with an explicit `COLLATE` (tables have no collation); with `check_database`, `datcollate` and the encoding (`expected_charset`, e.g. `UTF8`) |
| SQLite and others | nothing: `SKIP` line, exit 0 |

- **Expected collation**: `--expected`, else `collation_check.expected_collation`, else the connection's
  `doctrine.dbal.default_table_options.collation`. None on MySQL / PostgreSQL → exit 2.
- **Ignored objects** (`ignore_tables`, `ignore_columns`, `--ignore-table`; names or `fnmatch()` patterns) *may* differ,
  they are not required to: a stack that already converted them passes too. They are counted as "still to convert" in
  the OK line. Keep the list short — it is meant for large tables waiting for an online schema change, or a column that
  is deliberately `utf8mb4_bin`.
- **Exit codes**: `0` OK or unsupported platform, `1` at least one difference, `2` no expected collation or the
  database cannot be read.

Run it after `doctrine:migrations:migrate` in CI (or in a release phase) against the real database engine:

```yaml
# .github/workflows/ci.yml (fragment, MySQL service)
- run: php bin/console doctrine:migrations:migrate --no-interaction
- run: php bin/console nowo:migrations:check-collations
```

Fix a failing table in a migration, e.g. `ALTER TABLE tasks CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci`
(it rebuilds the table and blocks its writes; use an online schema change for large tables), and create new tables with
the expected options (`default_table_options` in `doctrine.yaml`). Since **2.9** those options also reach the
`CREATE TABLE` statements this bundle generates: `CreateTablesService::apply()` passes everything Doctrine computes
for the connection (charset, collation, `ENGINE`, …) to the `Table` the definition parser builds, so a host that
configured `default_table_options` sees them in its generated migrations. A host that configured nothing gets exactly
the SQL it got before.

## Identity / access-key gate (`nowo:migrations:check-key-collations`)

Since **2.5**. The uniform gate above answers "is everything the same collation?". This one answers a different
question, the one [REQ-SEC-006] asks: **are the columns we compare for equality byte-exact?** A user id, a tenant key,
a token, a share slug or an API key hash is only ever compared with `=`. It must live in a **binary NO PAD** collation:

| Server | Correct collation |
|--------|-------------------|
| MySQL 8.0.17+ and 9.x | `utf8mb4_0900_bin` |
| MariaDB (10.2+) | `utf8mb4_nopad_bin` |
| MySQL 5.7 and MySQL 8.0.0–8.0.16 | `utf8mb4_bin` — the documented fallback; it is binary but **PAD SPACE**, so `'abc' = 'abc   '` |

The server default a column with no `COLLATE` inherits (`utf8mb4_0900_ai_ci` on MySQL 8+) is worse still: it folds
case, accents **and** trailing spaces, so two different users can own the same identity key.

### Why a positive list, and not a scan

A scan for "bad" collations can only find columns somebody already wrote a collation for. **A column nobody ever
thought about produces no hit at all** and silently takes the server default — which is exactly the dangerous case.
So each bundle **declares** the columns it treats as identity or access keys, and the gate fails on any declared
column that is not binary NO PAD. A new identity column is safe only once it is declared, and declaring it is what
forces the collation decision.

### Declaring columns (bundle authors)

Require `nowo-tech/migrations-kit-contracts` (interfaces and value objects only, no dependencies beyond PHP — a
declaring bundle does not need this bundle) and implement `ExactKeyColumnsInterface` on a small service of the bundle
that owns the table. Services implementing it are tagged automatically, so a host that installs the bundle registers
**nothing**:

```bash
composer require nowo-tech/migrations-kit-contracts
```

```php
use Nowo\MigrationsKitContracts\Collation\ExactKeyColumn;
use Nowo\MigrationsKitContracts\Collation\ExactKeyColumnsInterface;

final readonly class WorkflowExactKeyColumns implements ExactKeyColumnsInterface
{
    public function __construct(private string $tablePrefix, private bool $ownerTracking) {}

    public function exactKeyColumns(): array
    {
        return [
            // Resolve the table name the way the schema does: never a literal, or a host with a prefix
            // or a renamed table gets a false failure.
            new ExactKeyColumn($this->tablePrefix . 'instance', 'owner_id', 'nowo-tech/workflow-bundle', 'host user id, compared with ='),
            // A column that only exists in an opt-in mode: declared inactive, reported as skipped, never failed.
            new ExactKeyColumn($this->tablePrefix . 'owner_audit', 'owner_id', 'nowo-tech/workflow-bundle', 'host user id',
                'nowo_workflow.owner_tracking: true', $this->ownerTracking),
        ];
    }
}
```

Rules that matter:

- **Resolve the table name at runtime.** Build the declaration from the same configuration the schema is built from
  (prefix, host-chosen table name). A literal breaks on exactly the hosts that rename things.
- **Declare, do not omit, a column of a mode that is off.** Pass the setting as `$condition` and `false` as
  `$active`. The gate then prints `skipped … nowo_workflow.owner_tracking: true` instead of a failure — while a
  declared **active** column whose table or column is absent *is* a failure, because that is a rename or a drop.
- `exactKeyColumns()` must not touch the database and must be safe to call repeatedly (worker mode, REQ-RUNTIME-002).

### The bundle's own CI gate

This is the point of the declaration: a new identity column left on the host default must fail **the bundle's own**
pipeline, long before any host installs it. Extend `ExactKeyColumnsTestCase` against the bundle's test database:

```php
use Nowo\MigrationsKitBundle\Test\ExactKeyColumnsTestCase;

final class WorkflowExactKeyColumnsTest extends ExactKeyColumnsTestCase
{
    protected function exactKeyColumnProviders(): array
    {
        return [new WorkflowExactKeyColumns('wf_', true)];
    }

    protected function createSchema(\Doctrine\DBAL\Connection $connection): void
    {
        // create or migrate the declared tables on the test database
    }
}
```

It skips cleanly when `DATABASE_URL` is unset or the platform is PostgreSQL / SQLite, so a unit suite with no
database is not broken by extending it. It also fails when the bundle declares nothing, or when *every* declared
column was skipped — a run that checked nothing must not report green.

Since **2.9** it can assert the own default of every table a declared column lives on, as the host-side command
does — **opt-in**: return the collation the bundle's test database uses for ordinary text from `uniformCollation()`
and the assertion runs; the default `null` leaves it off, so extending bundles get no new failure. Off by default
because the damage lives in a host's database and not in a bundle's test DSN, where there are no real identities;
worth switching on because the test schema is built down the same code path as a host's, so it becomes a real check
that that path emits the table options.

### The host-side aggregate run

In an application, the command asserts every installed bundle's declaration against the live schema in one pass:

```bash
php bin/console nowo:migrations:check-key-collations
php bin/console nowo:migrations:check-key-collations -v     # also lists the passing and skipped columns
php bin/console nowo:migrations:check-key-collations --strict  # exit 3 when no column was actually verified
```

```text
  fail     wf_instance.owner_id: utf8mb4_0900_ai_ci (host user id, compared with =) [nowo-tech/workflow-bundle]
  ignored  legal_document.slug: utf8mb4_unicode_ci (ignored by host: legacy slugs are matched case-insensitively) [nowo-tech/legal-kit-bundle]
FAIL: 1 declared identity / access-key column(s) are not binary NO PAD on mysql (expected utf8mb4_0900_bin).
  ALTER TABLE `wf_instance` MODIFY `owner_id` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL;
```

- **Outcomes**: `ok`, `fallback` (binary but PAD SPACE on a server with nothing better — passes, warns), `fail`,
  `missing` (declared, active, not in the schema — fails), `skipped` (mode off — not a failure), `ignored`.
- **Table defaults** (since 2.9): the gate also reads `information_schema.TABLES.TABLE_COLLATION` for every table
  holding a declared, active, not-ignored column, and **fails** when that default is not the host's uniform collation
  — or, when the host has declared none anywhere, when the server answers that the default folds case and accents.
  Correct columns on a table whose own default folds is not a safe schema, only a deferred failure: the first text
  column added later without an explicit `COLLATE` inherits the default, and a join against a declared binary key
  then fails with MySQL error 1267 while a lookup on the new column starts folding look-alike keys. The expected
  value comes from the same chain as the uniformity gate (`collation_check.expected_collation`, else
  `doctrine.dbal.default_table_options.collation`), and the remedy names **that** collation:

  ```text
    fail     wf_instance (table default): utf8mb4_0900_ai_ci (the table default is not this host's uniform collation …)
  FAIL: 1 table(s) holding a declared identity / access-key column have an own default collation that a text column
  added later would inherit on mysql.
    ALTER TABLE `wf_instance` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  ```

  Never `CONVERT TO CHARACTER SET …`, which rewrites every text column of the table — the declared binary keys
  included — and never the binary collation at table level, which would make ordinary text comparisons case- and
  accent-sensitive and fail the uniformity gate on every new table. A `TABLE_COLLATION` that cannot be read is a
  failure naming the missing grant, not a pass, and a server that cannot say whether a collation folds raises
  (exit 2). PostgreSQL and SQLite have no table-level collation and are unaffected.
- **Host overrides**: `key_collation_check.ignore_columns` maps `table.column` (or an `fnmatch()` pattern) to a
  **mandatory reason**. An ignored column is still printed, with its reason — an ignore never makes a column the
  bundle calls an identity key disappear from the output.
- **Server detection**: the available NO PAD collations are read from `information_schema.COLLATIONS`, never guessed
  from a version string. That is what keeps it correct on MySQL 9.x, Percona and forks.
- **No duplicate ignore list**: declared columns are automatically exempt from `nowo:migrations:check-collations`,
  so a host never restates them in `collation_check.ignore_columns` and the two gates cannot drift apart.
- **Exit codes**: `0` nothing failed, or the platform has no such notion (PostgreSQL, SQLite: `SKIP`); `1` at least
  one failure; `2` the database cannot be read.
- **`--strict`** (since 2.8): a run that verified **no** column exits **3** (`CheckKeyCollationsCommand::EXIT_NOTHING_CHECKED`)
  instead of 0 — the platform has no such notion, no installed bundle declares a column, or every declared column is
  `skipped` (mode off) or `ignored` by the host. A run with at least one `ok` or `fallback` column and no failure
  still exits 0; `1` and `2` keep their meaning and win over `3`. Use it where "nothing checked" must not read as green:

  | Code | Without `--strict` | With `--strict` |
  |------|--------------------|-----------------|
  | 0 | nothing failed (including nothing checked) | at least one column verified, nothing failed |
  | 1 | at least one failure | same |
  | 2 | database cannot be read | same |
  | 3 | — | nothing was verified |

```yaml
# .github/workflows/ci.yml (fragment, MySQL service)
- run: php bin/console doctrine:migrations:migrate --no-interaction
- run: php bin/console nowo:migrations:check-key-collations
```

[REQ-SEC-006]: https://github.com/nowo-tech

## Monotonic versions gate (`nowo:migrations:check-versions`)

Since **2.4** (KIT-75). Doctrine runs the migrations of a namespace in the alphabetical order of their class names. If
a release already holds a migration with a future version (`Version20261120170000` on 2026-11-05), a migration
generated today (`Version20261105…`) sorts **before** it: production, which already ran the later one, runs the new one
last, while a fresh install runs it early — schema dependencies break.

The gate compares the migrations added since a git ref (default: the latest tag reachable from `HEAD`) with the
newest migration present at that ref, per directory:

```bash
php bin/console nowo:migrations:check-versions                  # latest tag, configured paths
php bin/console nowo:migrations:check-versions --base=origin/main
php bin/console nowo:migrations:check-versions --path=migrations --path=migrations/tenant
php bin/console nowo:migrations:check-versions --fix            # rename the new out-of-order migrations
php bin/console nowo:migrations:check-versions --strict         # exit 3 when nothing was compared, 4 on ROLLBACK INCOMPLETE
```

Exit **0** when every added migration sorts after the base (or there is no tag yet), **1** on an out-of-order
migration, **2** when git or the base ref cannot be read, when a migrations directory cannot be compared, or when `--fix` cannot finish (it then renames nothing, unless the
error says **ROLLBACK INCOMPLETE**).

With **`--strict`** (since 2.8) the cases that share a code are told apart; the default codes do not change:

| Code | Without `--strict` | With `--strict` |
|------|--------------------|-----------------|
| 0 | every added migration sorts after the base, or there is nothing to compare | every directory compared, all in order (or `--fix` renamed them all) |
| 1 | an out-of-order migration (without `--fix`) | same |
| 2 | git / the base ref cannot be read, a migrations directory cannot be compared, or `--fix` failed and **nothing was changed** | same |
| 3 | — | nothing compared: no base ref (no tag, no `--base`), or a directory with no migration at the base nor in the working tree (printed as `EMPTY <path>`: a misspelt path?) |
| 4 | — (2) | `--fix` failed and its rollback is **incomplete**: the error says ROLLBACK INCOMPLETE and lists the files to look at |

"Git cannot be read" (**2**) includes a directory without repository, a repository without commits or owned by another
user, and git not installed. The error gives git's own message. It also covers a linked worktree mounted alone in a
container: its `.git` is a file that points to the main repository, so mount that one too, at the same path. "No tag"
means that git reads the repository and no tag is reachable from `HEAD`.

A directory that cannot be compared is also **2**, and the PHPUnit helper ends in error (since 2.9.2):

| Migrations directory | Result |
|----------------------|--------|
| relative, or absolute inside the repository | the same check |
| symbolic link to a directory inside the repository | compared with the real directory, and with the place where the path led at the base (the links of the base are followed) |
| outside the repository, or a symbolic link that leads outside | **2**: git has nothing to compare it with |
| exists but cannot be read, or a broken symbolic link | **2** |
| missing in the working tree, with migrations at the base | **2**: if you moved it, give the new path; if you removed it, take it out of the list |
| missing in both | printed as `EMPTY`: 0, or 3 with `--strict` |
| through a directory that does not exist (`var/../migrations` without `var/`, as in a clean checkout) | a path without migrations, also `EMPTY`: 0, or 3 with `--strict`. Write the real path (`migrations`) |

An empty list of directories is **2** too: there is nothing to check.

The gate runs the `git` of the machine and is tested with git 2.18 and later.

**Not covered.** The migrations of the base are looked up at the path of the directory. When the base has none there,
every migration counts as added and none is out of order (exit 0, also with `--strict`). This is right for a new
directory, but it also happens:

- after a move, when you give the new path: until a tag has the new path;
- when the directory is inside a git submodule or another nested repository: run the gate in that repository.

"Added since the base" is per directory: a migration that you move from one directory to another is an added one in the
second, and `--fix` can rename it. Do not use `--fix` on it if it is already applied somewhere.

**`GIT_DIR` and `GIT_WORK_TREE`.** Git sets `GIT_DIR` in the hooks and in `git rebase --exec` of a linked worktree, and
then takes the project directory for the root of the repository. When these variables do not match the repository of the
project, the gate exits **2**: run it with `env -u GIT_DIR -u GIT_WORK_TREE php bin/console …`. If you set both on
purpose, for a repository that git does not find by itself, they are used as they are. `GIT_DIR` alone is refused
when the project is inside another repository. **When git finds no repository by itself (or refuses it because of its
owner), `GIT_DIR` is set alone and the project is in a subdirectory, the gate passes without comparing anything**, also
with `--strict`: always set `GIT_WORK_TREE` too.

`1` and `2` win over `3`. In PHP, `fix()` / `fixAll()` throw `Versions\FixFailedException` (a `RuntimeException`);
its `$rollbackIncomplete` is the same distinction as 2 / 4.

`--fix` is the safe generator step: right after
`make:migration` / `doctrine:migrations:generate`, it renames each **new** out-of-order migration (file and class name)
to the next version after every existing one (`now`, or the newest version + 1 second when that is in the future). It
never touches a migration that the base ref has, neither where the path leads now nor where it led then: if one of them
is out of order (a directory merged into another one through a symbolic link), it exits 2 and renames nothing. Do not
run it on migrations already applied somewhere. It is all or nothing across
files and directories: every renamed copy is written next to its target and checked first, and any failure
leaves every original byte-identical (an incomplete rollback is reported as such, with the files to look at; a source
that cannot be written back keeps its renamed copy, and the rollback removes only the files this run itself staged,
never one with the same name and bytes that a concurrent run published). It
never overwrites an existing file, and a migration that is a symbolic link becomes a regular file.

What `--fix` rewrites inside a migration: the class declaration (matched case-insensitively, like PHP) and, since
2.8, the code references to that class — `Version<old>::class` and other `::` accesses, `new Version<old>`,
`instanceof`, a type, `\<namespace>\Version<old>` and `namespace\Version<old>`. Nothing else is renamed: comments,
docblocks, strings, heredocs and backtick commands (interpolated keys included), `use` imports, members and constants
(`->`, `::`, `const`, `case <old>`; `case <old>::X` is renamed), function names and calls, named arguments and
labels. On a local directory each
staged copy is created owner-only (0600, by `tempnam()`) and gets the source's mode once complete; through a stream
wrapper it is set to 0600 before its first byte. An unexpected error during the run is rolled back from what is on
disk, like any other failure. Two cases are left as they are on purpose: a hidden `.<Version>.php.<random>` can
remain if its name cannot be removed after the copy was
published (it is never loaded; delete it), and on a mount whose `fsync()` fails (some FUSE mounts) `--fix` always
fails with exit 2 and changes nothing — run it on a local checkout.

```yaml
nowo_migrations_kit:
    monotonic_versions:
        paths: [migrations]   # relative to %kernel.project_dir%, one Doctrine namespace each
        base: ~               # git ref; null = latest tag
```

The same check as a PHPUnit assertion (no kernel boot), for a fast CI suite:

```php
use Nowo\MigrationsKitBundle\Test\MonotonicMigrationVersionsTrait;

final class MigrationVersionsTest extends TestCase
{
    use MonotonicMigrationVersionsTrait;

    public function testMigrationsAreMonotonic(): void
    {
        self::assertMigrationVersionsAreMonotonic(dirname(__DIR__, 2), ['migrations']);
    }
}
```

When git cannot read the repository, or a directory cannot be compared, the test ends in error, with the same message as the command.

CI checkouts need the history and the tags (`fetch-depth: 0` with `actions/checkout`), else there is no base and the gate
passes with a note. In a shallow clone the note says so, and `git fetch --unshallow --tags` gets them.

## Multiple connections

For a connection other than the default, instantiate **SchemaChecker** with that connection:

```php
$otherConnection = $this->registry->getConnection('other');
$checker = new SchemaChecker($otherConnection);
```

The bundle registers **SchemaChecker** and **CreateTablesService** as public container services, both bound to the DBAL connection named by **`nowo_migrations_kit.connection`** (default `default`; see [CONFIGURATION.md](CONFIGURATION.md)). In a migration, the default is direct construction with the migration's connection: `new SchemaChecker($this->connection)` (or `new SchemaChecker($otherConnection)`). Take the services from the container in other code (commands, tests, or migrations registered as services through a custom migration factory) only when the configured connection is the one you want; a helper injected into a migration must use that migration's connection.

---

## Doctrine migrations versions

- **3.x:** namespace and paths are configured in `doctrine_migrations.migrations_paths`; default table is `doctrine_migration_versions`.
- **4.x:** same idea; the bundle remains compatible.

The kit uses only the connection available in `AbstractMigration` and the `addSql` method, so it works the same on 3.x and 4.x.

---

## Viewing SQL before running migrations

**We recommend always checking the generated SQL before applying migrations** (e.g. in CI or production). The most direct way is **`--dry-run -vvv`** (or **`make migrate-dry-run`** in the demos): it shows the SQL that would run without applying any changes.

### Exporting and viewing SQL before applying

**1. Export pending SQL to a file (validate before applying)**

Write all SQL that would be executed for pending migrations to a file. No migration is run; the database is unchanged.

```bash
# From your project root (or from demo/symfony8)
php bin/console doctrine:migrations:migrate latest --write-sql=var/migration.sql --no-interaction
```

Then open `var/migration.sql` in an editor to review or diff. In the demos you can use:

```bash
make migrate-write-sql
# SQL is written to var/migration.sql (if there are pending migrations)
```

**2. View SQL in the console (dry-run)**

See the SQL in the terminal without executing it:

```bash
php bin/console doctrine:migrations:migrate --dry-run --no-interaction -vvv
```

- **`-vv`** — migration names and a short summary.
- **`-vvv`** — **debug**: each executed SQL statement is printed (recommended for validation).

In the demos: `make migrate-dry-run` (uses `-vv`; add `-vvv` in the Makefile or run the command above manually for full SQL).

**3. Make console output easy to read**

- **Only the SQL lines:** filter debug output so only the generated statements are shown:

  ```bash
  php bin/console doctrine:migrations:migrate --dry-run --no-interaction -vvv 2>&1 | grep -E '^\[debug\]'
  ```

  Each line will look like `[debug] CREATE TABLE ...`; strip the `[debug]` prefix if you want (e.g. with `sed`).

- **One statement per line in a file:** after exporting to `var/migration.sql`, you can format or inspect with your editor. Doctrine writes one statement per line (or multi-line statements); use your IDE’s SQL formatter if needed.

- **Run and see SQL as it runs:** to see SQL at the moment it is executed (not for validation, but for auditing):

  ```bash
  php bin/console doctrine:migrations:migrate --no-interaction -vvv
  ```
  Or in the demos: `make migrate-verbose`.

| Objective | Command |
|-----------|--------|
| **View SQL without executing** | `doctrine:migrations:migrate --dry-run -vvv` or `make migrate-dry-run` |
| **Save SQL to file** | `doctrine:migrations:migrate latest --write-sql=var/migration.sql --no-interaction` or `make migrate-write-sql` |
| **View SQL while executing** | `doctrine:migrations:migrate -vvv` or `make migrate-verbose` |

Use `--dry-run -vvv` (or `make migrate-dry-run`) to review pending migrations before running them.

---

## Executing and committing after each migration

By default, **Doctrine Migrations runs each migration in its own transaction and commits after that migration**. So when you run `doctrine:migrations:migrate` with several pending migrations, the flow is: run migration 1 → commit → run migration 2 → commit → …

That changes if you use **all-or-nothing**:

- **`all_or_nothing: false`** (default in config) and **no `--all-or-nothing`** on the command → each migration executes and commits separately. This is what you want for “run SQL and commit after each migration”.
- **`all_or_nothing: true`** (config) or **`--all-or-nothing`** on the command → all pending migrations run in a single transaction; the commit happens only after the last one (or everything is rolled back on failure).

So to ensure **SQL is executed and committed after each migration**:

1. **Config** (`config/packages/doctrine_migrations.yaml`): do **not** set `all_or_nothing: true`. Omit it or set it to `false`.
2. **Command**: run migrate **without** `--all-or-nothing`:
   ```bash
   php bin/console doctrine:migrations:migrate --no-interaction
   ```
   and **not**:
   ```bash
   php bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing
   ```

Each migration is still wrapped in a transaction by default (`transactional: true`). So for each migration: run its SQL → commit. With `all_or_nothing` off, those transactions are separate per migration.

### Transaction already committed (deprecation) when using DDL on MySQL

If you run migrations that perform **DDL on MySQL** (CREATE TABLE, ALTER TABLE, DROP TABLE, etc.), you may see this deprecation notice:

```text
User Deprecated: Context: trying to commit a transaction
Problem: the transaction is already committed, relying on silencing is deprecated.
Solution: override `AbstractMigration::isTransactional()` so that it returns false.
Automate that by setting `transactional` to false in the configuration.
```

**What it means:** Doctrine Migrations runs each migration inside a transaction. On MySQL, many DDL operations cause an **implicit commit**. By the time Migrations tries to commit at the end, the transaction is already closed, and the library currently “silences” that case. That behaviour is deprecated.

**What to do:** For migrations that run DDL on MySQL, disable the transaction so the warning goes away and behaviour matches Doctrine’s recommendation:

1. **Global config** — In `config/packages/doctrine_migrations.yaml`, set `transactional: false` so all migrations run without a wrapping transaction, or
2. **Per migration** — Override `isTransactional()` in the migration class so it returns `false` for those migrations that touch the schema:

   ```php
   public function isTransactional(): bool
   {
       return false;
   }
   ```

See [Doctrine’s explanation on implicit commits](https://www.doctrine-project.org/projects/doctrine-migrations/en/stable/explanation/implicit-commits.html) for details.

### AbstractAsset::getName() deprecated (DBAL 5)

Doctrine DBAL 4 deprecates `AbstractAsset::getName()` on schema objects (Table, Column, Index, ForeignKeyConstraint); it will be removed in DBAL 5.

**What it means:** If you call `$table->getName()`, `$column->getName()`, etc. in your migrations or helpers, you may see a deprecation notice. In DBAL 5 that method will no longer exist.

**What this bundle does:** The bundle does not call `getName()` directly on schema assets. It uses the internal helper `SchemaAssetName::get($asset)`, which:

- On **DBAL 3 and 4**: uses `getName()` when present (you may still see the deprecation from DBAL’s own code when it walks the schema to generate SQL).
- On **DBAL 5**: uses the new API (e.g. public property or replacement method) when `getName()` has been removed.

So the bundle is prepared for DBAL 5. If you write custom code that introspects the schema (e.g. looping over `$table->getColumns()` and reading the column name), prefer a DBAL-agnostic approach or the same pattern: try the new API first, fall back to `getName()` only when the method exists.

---

## Using it from a DDD / hexagonal application

**Standard Symfony project (default)** and **DDD / hexagonal project (opt-in)** use the bundle the same way: in
migrations, instantiate the helpers with the migration's connection (works in both host kinds); outside migrations, a
standard project may also take the `SchemaChecker` / `CreateTablesService` services from the container (bound to
`nowo_migrations_kit.connection`, see [Multiple connections](#multiple-connections)). There are no interfaces to
type-hint or aliases to decorate: the helpers are `final readonly` infrastructure tools used only from migrations and
CI, never from domain or application code.

**Layer:** infrastructure (persistence tooling). The bundle works on the Doctrine **DBAL** schema only: it has no
entities, no Doctrine ORM dependency, no event listeners and no runtime code path. Nothing in your domain or
application layer should reference it.

**Where it lives in your project**

- `migrations/` — Doctrine Migrations classes use `SchemaChecker` and `CreateTablesService` to build SQL. Instantiate
  them directly in the migration, so they depend only on the migration's DBAL connection:

  ```php
  $checker = new SchemaChecker($this->connection);
  $service = new CreateTablesService($this->connection, new SchemaDefinitionParser());
  foreach ($service->apply($this->connection->createSchemaManager()->introspectSchema(), $definition) as $sql) {
      $this->addSql($sql);
  }
  ```

- CI — `nowo:migrations:check-collations` and `nowo:migrations:check-versions` are build gates; or use
  `MonotonicMigrationVersionsTrait::assertMigrationVersionsAreMonotonic()` in a PHPUnit test.

**Keeping the domain free of the bundle**

- Your domain mapping (ORM XML/attributes on infrastructure entities, or your own repositories) is independent of the
  migration definitions; the bundle never reads entity metadata.
- Table and column names in migrations are infrastructure details. If you want one source of truth, keep naming
  constants in your infrastructure layer and reference them from both the ORM mapping and the `MDK` definitions.

**Programmatic results (no events)**

The checkers return read-only report objects that you can map into your own tooling:

- `CollationChecker::check(Connection $connection, ?string $expectedCollation = null, array $extraIgnoredTables = [])`
  returns a `CollationReport` (`isOk()`, `failures()`, `ignored()`; each item is a `CollationMismatch`).
- `MonotonicVersionsChecker::check(?array $paths = null, ?string $base = null)` returns a list of
  `MonotonicVersionsReport` (`isValid()`, `added`, `violations`, `baseMax`).

The bundle dispatches no events and exposes no SPI interfaces; none are needed for migration use.

**Known limitations**

- Git access for the versions gate goes through the class `GitMigrationFiles` (runs `git`); there is no interface
  yet to substitute another source of the base release's migrations.
- Schema definitions are plain arrays keyed by `MigrationDefinitionKeys`; there are no typed definition objects.

## See also

- [MIGRATIONS_API.md](MIGRATIONS_API.md) — summary of Symfony Migrations and DBAL API (checks, create, edit, delete; DBAL 3.x / 4.x differences)
- [CONFIGURATION.md](CONFIGURATION.md) — `nowo_migrations_kit.connection`
- [INSTALLATION.md](INSTALLATION.md) — requirements and registration
- [EXAMPLE.md](EXAMPLE.md) — migration examples with apply() and interleaved addSql()
- [DECLARATIVE_SCHEMA.md](DECLARATIVE_SCHEMA.md) — definition format and MDK
- [DEMO_MIGRATIONS_REFERENCE.md](DEMO_MIGRATIONS_REFERENCE.md) — use cases matrix, expected SQL per migration, safety
- [demo/README.md](../demo/README.md) — demos, Make targets, and **field dictionary** (AuditFields)
- [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md) — FrankenPHP worker / `FRANKENPHP_RESET_KERNEL` unset/false
- Demo migrations in `demo/symfony8`
