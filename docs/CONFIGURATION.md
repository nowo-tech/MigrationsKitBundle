# Configuration

The bundle is configured under the root key `nowo_migrations_kit`. **`connection`** defines which Doctrine DBAL connection the **CreateTablesService** and **SchemaChecker** services use when it is injected as a service (e.g. from the container). In migrations you typically instantiate `new CreateTablesService($this->connection, ...)` with the migration’s connection, so this config is only relevant if you use the service from the container. **`collation_check`** configures the `nowo:migrations:check-collations` CI gate.

## Table of contents

- [Options](#options)
- [Runtime settings (REQ-RUNTIME-004)](#runtime-settings-req-runtime-004)
- [Example](#example)
- [Collation check](#collation-check)
- [Identity / access-key check](#identity--access-key-check)
- [Using another connection in a migration](#using-another-connection-in-a-migration)
- [Loading configuration](#loading-configuration)

## Options

| Option       | Type     | Default   | Description                                                                 |
|-------------|----------|-----------|-----------------------------------------------------------------------------|
| `connection` | `string` | `default` | Doctrine connection name injected into the `CreateTablesService` and `SchemaChecker` services (`doctrine.dbal.<connection>_connection`) when they are taken from the container. |
| `collation_check.connection` | `string\|null` | `null` | Connection checked by `nowo:migrations:check-collations`; `null` = `connection`. `--connection` overrides it. |
| `collation_check.expected_collation` | `string\|null` | `null` | Expected collation (`utf8mb4_unicode_ci`; on PostgreSQL e.g. `en_US.utf8` or `C`). `null` = the connection's `default_table_options.collation`. `--expected` overrides it. |
| `collation_check.expected_charset` | `string\|null` | `null` | Expected database character set / encoding, compared with `check_database` only. `null` = `default_table_options.charset`, else on MySQL the collation prefix (`utf8mb4`). |
| `collation_check.check_columns` | `bool` | `true` | Also compare string columns (MySQL / MariaDB: all; PostgreSQL: those with an explicit `COLLATE`). |
| `collation_check.check_database` | `bool` | `false` | Also compare the database default (what a table created without options gets). |
| `collation_check.ignore_tables` | `list<string>` | `[]` | Table names or `fnmatch()` patterns allowed to differ (their columns too); counted as still to convert. |
| `collation_check.ignore_columns` | `list<string>` | `[]` | `table.column` names or patterns allowed to differ (e.g. a deliberate `utf8mb4_bin` token column). |
| `key_collation_check.connection` | `string\|null` | `null` | (2.5) Connection checked by `nowo:migrations:check-key-collations`; `null` = `connection`. |
| `key_collation_check.ignore_columns` | `map<string, string>` | `{}` | (2.5) `table.column` (or `fnmatch()` pattern) => why the host deliberately put that declared identity column on another collation. The reason is mandatory and the column stays visible in the report as `ignored`. |
| `monotonic_versions.paths` | `list<string>` | `['migrations']` | (2.4) Migrations directories checked by `nowo:migrations:check-versions`, relative to `%kernel.project_dir%`. `--path` overrides it. |
| `monotonic_versions.base` | `string\|null` | `null` | (2.4) Git ref compared with; `null` = the latest tag reachable from `HEAD`. `--base` overrides it. |

## Runtime settings (REQ-RUNTIME-004)

Runtime settings: none DB-capable; all env-only because every option configures a console CI gate
(`nowo:migrations:check-collations`, `check-key-collations`, `check-versions`) or the connection a schema helper uses when it
is taken from the container. None of them is read by a web request, so a value stored in the database could not change
behaviour at runtime, and a CI gate must not depend on a database row it is checking (a gate whose threshold lives in
the database it audits could be loosened by the data under test). The bundle therefore ships no settings port, reads no
`nowo-tech/runtime-setting-contract` source and owns no secret or outbound URL.

| Key | Type | Default | Class | DB-capable | Why |
|-----|------|---------|-------|------------|-----|
| `connection` | string | `default` | bootstrap | no | Chooses which DBAL service is wired at container build |
| `collation_check.*` | mixed | see Options | CI gate | no | Console gate, security-relevant threshold (REQ-SEC-006) |
| `key_collation_check.*` | mixed | see Options | CI gate | no | Console gate, security control |
| `monotonic_versions.*` | mixed | see Options | CI gate | no | Console gate, reads the git history of the checkout |

## Example

```yaml
# config/packages/nowo_migrations_kit.yaml
nowo_migrations_kit:
    connection: default
```

For a non-default connection (e.g. `legacy`):

```yaml
nowo_migrations_kit:
    connection: legacy
```

If you omit the config file, the bundle uses `connection: default`.

## Collation check

```yaml
# config/packages/nowo_migrations_kit.yaml
nowo_migrations_kit:
    collation_check:
        expected_collation: utf8mb4_unicode_ci   # or rely on doctrine.dbal default_table_options.collation
        ignore_tables: [uptime_check_aggregate, uptime_check_result]   # large tables still to convert
        # ignore_columns: [api_token.token]
        # check_database: true
```

See [USAGE — Collation gate](USAGE.md#collation-gate-nowomigrationscheck-collations).

## Identity / access-key check

Nothing to configure in the common case: every installed bundle declares its own identity and access-key columns and
`nowo:migrations:check-key-collations` discovers them. Configure only a deliberate exception:

```yaml
# config/packages/nowo_migrations_kit.yaml
nowo_migrations_kit:
    key_collation_check:
        ignore_columns:
            # Each entry needs a reason; the column is still listed in the report as "ignored by host".
            legal_document.slug: 'legacy slugs are matched case-insensitively on purpose'
```

Declared columns are automatically exempt from `collation_check`, so do **not** repeat them in
`collation_check.ignore_columns`.

See [USAGE — Identity / access-key gate](USAGE.md#identity--access-key-gate-nowomigrationscheck-key-collations).

## Using another connection in a migration

You do not need to change this config to use a different connection inside a migration. Use the migration’s `$this->connection` when instantiating **CreateTablesService** or **SchemaChecker**:

```php
$service = new CreateTablesService($this->connection, new SchemaDefinitionParser());
// or, for another connection (e.g. from a migration factory):
$otherConnection = $registry->getConnection('other');
$checker = new SchemaChecker($otherConnection);
```

## Loading configuration

Symfony loads configuration from:

- `config/packages/nowo_migrations_kit.yaml` (all environments)
- `config/packages/{env}/nowo_migrations_kit.yaml` (per environment)
