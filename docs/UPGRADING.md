# Upgrade Guide

## Table of contents

- [Unreleased](#unreleased)
- [To 2.9.2](#to-292)
  - [`check-versions` fails when git cannot read the repository (new failure possible)](#check-versions-fails-when-git-cannot-read-the-repository-new-failure-possible)
  - [`check-versions` fails when a migrations directory cannot be compared (new failure possible)](#check-versions-fails-when-a-migrations-directory-cannot-be-compared-new-failure-possible)
- [To 2.9.1](#to-291)
- [To 2.9.0](#to-290)
  - [The key-collation gate now checks the own default of the tables too (new failure possible)](#the-key-collation-gate-now-checks-the-own-default-of-the-tables-too-new-failure-possible)
  - [Generated migrations now carry the host's default table options (fixed in 2.9)](#generated-migrations-now-carry-the-hosts-default-table-options-fixed-in-29)
- [To 2.8.0](#to-280)
  - [To 2.8.0](#to-280-1)
- [To 2.7.0](#to-270)
- [To 2.6.0](#to-260)
- [To 2.5.0](#to-250)
- [To 2.4.0](#to-240)
- [To 2.3.0](#to-230)
- [To 2.2.1](#to-221)
- [To 2.2.0](#to-220)
- [To 2.0.25](#to-2025)
- [To 2.0.24](#to-2024)
- [To 2.0.23](#to-2023)
- [General upgrade process](#general-upgrade-process)
- [From 2.0.21 to 2.0.22](#from-2021-to-2022)
- [Upgrading to 2.0.20](#upgrading-to-2020)
- [Upgrading to 2.0.19](#upgrading-to-2019)
- [Upgrading to 2.0.18](#upgrading-to-2018)
- [Upgrading to 2.0.17](#upgrading-to-2017)
- [Upgrading to 2.0.16](#upgrading-to-2016)
- [Upgrading to 2.0.15](#upgrading-to-2015)
- [Upgrading to 2.0.14](#upgrading-to-2014)
- [Upgrading to 2.0.13](#upgrading-to-2013)
- [Upgrading to 2.0.12](#upgrading-to-2012)
- [Upgrading to 2.0.11](#upgrading-to-2011)
- [Upgrading to 2.0.10](#upgrading-to-2010)
- [Upgrading to 2.0.9](#upgrading-to-209)
- [Upgrading to 2.0.8](#upgrading-to-208)
- [Upgrading to 2.0.7](#upgrading-to-207)
- [Upgrading to 2.0.6](#upgrading-to-206)
- [Upgrading to 2.0.5](#upgrading-to-205)
- [Upgrading to 2.0.4](#upgrading-to-204)
- [Upgrading to 2.0.3](#upgrading-to-203)
- [Upgrading to 2.0.2](#upgrading-to-202)
- [Upgrading to 2.0.1](#upgrading-to-201)
- [Upgrading to 2.0.0](#upgrading-to-200)
  - [What was removed](#what-was-removed)
  - [What stays the same](#what-stays-the-same)
  - [Upgrade steps](#upgrade-steps)
- [Upgrading to 1.2.1](#upgrading-to-121)
- [Upgrading to 1.2.0](#upgrading-to-120)
- [Upgrading to 1.1.0](#upgrading-to-110)
- [Upgrading to 1.0.0](#upgrading-to-100)

## Unreleased

## To 2.9.2

From **2.9.1**:

```bash
composer update nowo-tech/migrations-kit-bundle
```

### `check-versions` fails when git cannot read the repository (new failure possible)

`nowo:migrations:check-versions` without `--base` used to exit 0 when git could not read the repository. It now exits
**2**, with and without `--strict`. The PHPUnit helper `MonotonicMigrationVersionsTrait` used to pass in the same
cases; the test now ends in error.

**So a pipeline without a readable repository used to pass and now fails.** It was not checking anything before. Read
the error, which includes git's message, and fix the cause:

| Cause | What to do |
|-------|------------|
| The directory has no repository (for example `.git` is not copied into the image) | Run the gate where the checkout is, or mount `.git` too |
| Only a linked worktree is mounted in the container | Mount the main repository too, at the path written in the worktree's `.git` file |
| "dubious ownership" | Run as the owner of the files, or `git config --global --add safe.directory <path>` |
| git is not installed | Install git in the image that runs the gate |
| The repository has no commit | Make the first commit, or do not run the gate yet |

If the gate cannot have a repository in some environment, do not run it there: remove the step, or skip the test in
your own code before you call the helper.

Nothing changes when the repository is readable and has no tag: exit 0 with a note (3 with `--strict`). If the note says
that the clone is shallow, fetch the tags (`git fetch --unshallow --tags`, or `fetch-depth: 0` with
`actions/checkout`): until then the gate compares nothing.

### `check-versions` fails when a migrations directory cannot be compared (new failure possible)

These cases used to pass without a real comparison, in the command and in the PHPUnit helper:

| Case | Now | What to do |
|------|-----|------------|
| Non-ASCII path, symbolic link inside the repository, or absolute path outside the project but inside the repository | compared; **1** if a migration is out of order | Rename the migration (`--fix` if it is not applied anywhere yet) |
| Directory outside the repository, directly or through a symbolic link | **2** | Run the gate in the repository that holds the migrations, and take the path out here |
| Directory without read permission, or broken symbolic link in the path | **2** | Fix the permissions or the link |
| `GIT_DIR` / `GIT_WORK_TREE` that do not match the repository of the project, for example in a hook of a linked worktree | **2** | Run the gate with `env -u GIT_DIR -u GIT_WORK_TREE` |
| `GIT_DIR` alone, set on purpose for a separate repository, when the project is inside another repository. **This worked in 2.9.1** | **2** | Set `GIT_WORK_TREE` too |
| `--fix` with an out-of-order migration that the base already has in the directory where the path leads now (a directory merged into another one through a symbolic link) | **2**, nothing renamed | Check by hand what the databases have run |
| Empty list of directories (`paths: []`) | **2** | List the directories, or remove the step |
| Directory missing, but the base (latest tag or `--base`) has migrations in it | **2** | See below |

**You moved or removed the directory on purpose?** Give the new path in `nowo_migrations_kit.monotonic_versions.paths`,
`--path` or the helper's `$paths`, or take the old one out of the list. The gate does not look at a path that is not
listed. If a branch is older than `--base` and does not have the directory yet, update the branch.

**The project or its migrations directory is a symbolic link, and its target changed since the tag?** The check can fail
although no migration changed, and `--fix` refuses to rename. Check what the databases have run; then use
`--base=<commit after the change>` until the next tag.

**Sparse checkout:** a migrations directory that the checkout leaves out is missing in the working tree, so the gate
exits 2. Add it to the sparse checkout (`git sparse-checkout add <directory>`; `sparse-checkout` in `actions/checkout`).

## To 2.9.1

From **2.9.0**:

```bash
composer update nowo-tech/migrations-kit-bundle
```

## To 2.9.0

From **2.8.0**:

```bash
composer update nowo-tech/migrations-kit-bundle
```

### The key-collation gate now checks the own default of the tables too (new failure possible)

`nowo:migrations:check-key-collations` used to read only `information_schema.COLUMNS`. It now also reads
`information_schema.TABLES.TABLE_COLLATION` for every table that holds a declared identity / access-key column, and
**fails (exit 1) when that table default is not the collation this host uses for ordinary text** — or, when the host
has declared no such collation anywhere, when the server answers that the table default folds case and accents
(`utf8mb4_0900_ai_ci` and the like).

**So a host whose tables have a case-insensitive default will see a new failure on an existing database, with nothing
having changed in that database.** That is the point: the damage is not in the table as it stands today, it is in the
first text column anyone adds to it tomorrow without an explicit `COLLATE`. That column inherits the table default,
and then either a join against a declared binary key fails with MySQL error 1267, or a lookup on the new column
starts folding values REQ-SEC-006 exists to keep distinct. By the time that happens, the commit that created the
table is months old. The commit that creates it is the only moment at which this costs nothing to fix, so it is a
failure of the gate and not a warning beside it.

#### Check it before you upgrade

```sql
SELECT t.TABLE_NAME, t.TABLE_COLLATION
FROM information_schema.TABLES t
WHERE t.TABLE_SCHEMA = DATABASE()
  AND t.TABLE_TYPE = 'BASE TABLE'
ORDER BY t.TABLE_NAME;
```

#### Repair one table

```sql
ALTER TABLE `the_table` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Use **the collation your host uses for ordinary text** (whatever `doctrine.dbal.default_table_options.collation` or
`nowo_migrations_kit.collation_check.expected_collation` says), not the binary `utf8mb4_0900_bin` /
`utf8mb4_nopad_bin` of the key columns. The key columns are binary precisely *because* the table default is not; a
binary table default would make every ordinary text comparison case- and accent-sensitive (a user-visible change),
fail the uniformity gate on every new table, and leave the declared columns indistinguishable from the rest.

`DEFAULT CHARACTER SET … COLLATE …` changes only what future columns inherit. **Never `CONVERT TO CHARACTER SET …`**:
that rewrites every existing text column of the table, the declared identity / access-key columns included, out of
their binary collation and straight into folding the look-alike keys they exist to keep apart.

And the real fix is not the `ALTER`: **configuring `doctrine.dbal.default_table_options` once** is what stops new
tables landing on the server default at all.

```yaml
doctrine:
    dbal:
        default_table_options:
            charset: utf8mb4
            collation: utf8mb4_unicode_ci
```

Exit codes are unchanged: `0` clean, `1` any failure (a column or a table default), `2` the database could not be
read, `3` with `--strict` when nothing was verified. A `TABLE_COLLATION` that cannot be read is **not** a pass: an
empty one is a failure naming the missing grant, and a server that cannot answer whether a collation folds raises,
which the command reports as exit 2.

#### In a bundle's own gate it is opt-in (no new failure)

`ExactKeyColumnsTestCase` can make the same assertion against a bundle's own test database, but it is **off by
default**, so extending bundles see **no new failure** on this upgrade. Switch it on in one line:

```php
protected function uniformCollation(): ?string
{
    return 'utf8mb4_unicode_ci';   // the collation this bundle's test database uses for ordinary text
}
```

It is mandatory in the command and opt-in here because the damage this gate chases lives in **a host's database**,
not in a bundle's test DSN: a test schema holds no real identities, and nobody's data is at risk because a throwaway
table has an insensitive default. The command runs against the real database, which is where the first text column
someone adds tomorrow without a `COLLATE` does the harm, so that is where the check is not negotiable.

It is worth switching on all the same: **a bundle's test schema is built down the same code path as a host's**, so
the assertion turns the bundle's own suite into a real check that that path emits the table options — the very thing
the parser fix below restores.

### Generated migrations now carry the host's default table options (fixed in 2.9)

`SchemaDefinitionParser::parseTable()` built a bare `new Table($name)` with no options, so every `CREATE TABLE`
generated through `CreateTablesService::apply()` omitted the charset and collation the host had configured in
`doctrine.dbal.default_table_options` — **the host did its part and this bundle silently skipped it**. That is worse
than not having configured anything at all, because the host believes it is covered. Fixed in **2.9**: the parser is
given the options Doctrine already computes for the connection, so a configured host now sees them in the generated
SQL, and a host that configured nothing gets byte-identical SQL to before, unless the connection declares a charset (then `DEFAULT CHARACTER SET` is added, as DBAL does); no new keys.

Measured on a real host: of 311 `CREATE TABLE` statements dumped from the schema, 305 carried
`COLLATE utf8mb4_unicode_ci` after `default_table_options` was configured, and 6 carried **no table option at all** —
no `DEFAULT CHARACTER SET` and no `ENGINE`:

```
http_log_daily, http_log_event_seen, mail_kit_tracking_send,
nowo_short_link_click, nowo_short_link_click_daily, nowo_short_link_rollup_day
```

The missing `ENGINE` is why the fix passes **everything** Doctrine computes rather than adding a collation key by
hand: a collation-only patch would have left `ENGINE` missing for the next person to notice.

#### Which hosts this actually affected

In that host's live database those six tables were **correct**, in `utf8mb4_unicode_ci`, because its hand-written
migrations had set the collation themselves. The defect is therefore **invisible to a host that migrates, and only
bites one that creates the schema from metadata** — a fresh install, or a `sync-schema`. That is the worst possible
split: silent where it is dangerous, absent where someone would have noticed it.

So: if you have been migrating by hand for years, your tables are probably already right and there is nothing to do
beyond upgrading. If you install from scratch or use `sync-schema`, the tables you created before 2.9 have no table
options at all. Check which case you are in with the query above rather than assuming — a row whose
`TABLE_COLLATION` is not your uniform collation is one of them.

## To 2.8.0

From **2.7.0**:

```bash
composer update nowo-tech/migrations-kit-bundle
```

### To 2.8.0

From **2.7.0**:

```bash
composer update nowo-tech/migrations-kit-bundle
```

Target 2.8.0. No code change is required; the default exit codes are unchanged.

- New opt-in `--strict` on `nowo:migrations:check-key-collations` and `nowo:migrations:check-versions`: **3** when
  nothing was checked (no declared column verified; no base ref or a directory without any migration), and, for
  `check-versions --fix`, **4** when the rollback is incomplete. A CI step that wants "nothing checked" to be red adds
  `--strict` and fails on any non-zero code; one that wants to tell the cases apart reads 1 / 2 / 3 / 4.
- `fix()` / `fixAll()` now throw `Versions\FixFailedException`, a subclass of `RuntimeException`: existing
  `catch (RuntimeException)` blocks still catch it. Its `$rollbackIncomplete` says whether files need attention.
- `--fix` now also renames code references to the class (`Version<old>::class` and other `::` accesses, `new`,
  `instanceof`, types, `\<namespace>\Version<old>`, `namespace\Version<old>`) and accepts a declaration in another
  case. Nothing else is renamed: comments, strings, heredocs (interpolated keys included), `use` imports, members,
  function names and calls, named arguments. Review those after a rename if they name the old version.
- `--path=migrations --path=./migrations` is refused up front ("listed more than once"), as a symbolic link to the
  same directory is; nothing is changed either way.
- `check-versions` prints `EMPTY <path>` for a directory with no migration at all (exit 0 without `--strict`): a
  misspelt `--path` or `monotonic_versions.paths` entry now shows up in the output.
- On a local directory, the hidden staged copy is now created 0600 by `tempnam()` and named
  `.<Version>.php.<6 random characters>` (it was `.<Version>.php.<16 hex>.tmp`); a `.gitignore` rule for the old name
  should be widened (`.Version*.php.*`). Through a stream wrapper the old name and the old 0600-before-the-first-byte
  behaviour remain. The final file gets the source's mode; nothing to do.
- A failed `--fix` is undone from what is on disk: a missing source is written back before its renamed copy is
  removed, and only the file this run staged (same inode) is ever removed — a file with the same name and bytes
  published by a concurrent `--fix` is kept. If a source cannot be written back, its renamed copy is kept.
- Known and kept: a hidden `.<Version>.php.<random>` can remain if the temporary name cannot be removed after
  publishing (delete it; it is never loaded), and on a mount whose `fsync()` fails `--fix` always fails with exit 2
  and changes nothing (run it on a local checkout).

## To 2.7.0

From **2.6.0**:

```bash
composer update nowo-tech/migrations-kit-bundle
```

Target 2.7.0. No code change is required.

- `nowo:migrations:check-versions --fix` that cannot finish now exits **2** (it used to end with an uncaught
  exception, exit **1**, the same code as "out-of-order migration") and renames nothing, unless its own rollback
  fails: the error then says **ROLLBACK INCOMPLETE** and lists the files to look at (a migration that could not be
  written back keeps its renamed copy). A CI step that treated
  exit 1 of `--fix` as a failure still fails; one that tells the two codes apart now sees the documented 2.
- `--fix` refuses a migration whose class name differs from its file name instead of renaming the file alone.
- `--fix` over several `--path` directories is one operation: a failure in one directory renames nothing in the
  others (same rollback caveat). The "Renamed" lines are printed after every directory is done.
- The renamed file keeps the source's permissions, and its group when the process may set it; the owner is the user
  running the command. A source edited while `--fix` runs is not removed: the run is rolled back instead.
- A migration that is a symbolic link becomes a regular file under the new name (the link is not kept and its
  target file is left as it was).
- `--fix` publishes with hard links. On a filesystem without them it takes a lock file,
  `.nowo-migrations-fix.lock`, in the migrations directory for the run and removes it afterwards; a second `--fix`
  on the same directory at the same time then fails (exit 2) instead of racing.
- `ext-tokenizer` is now required. It ships with most PHP builds; on Alpine install `php8x-tokenizer`.
- While it runs, `--fix` writes hidden temporary files (`.<Version>.php.<random>.tmp`) next to the migrations; they
  are removed on success and on failure. A process killed mid-run can leave one behind: it is not a migration, delete
  it.

## To 2.6.0

From **2.5.0**:

```bash
composer update nowo-tech/migrations-kit-bundle
```

## To 2.5.0

From **2.4.0**:

```bash
composer update nowo-tech/migrations-kit-bundle
```

**Delete your `collation_check.ignore_columns` entries for identity and access-key columns.** From 2.5.0 a column a
bundle declares through `ExactKeyColumnsInterface` is **automatically exempt** from the uniform collation gate
(`nowo:migrations:check-key-collations` asserts it is binary NO PAD instead), so a host no longer has to restate it:

```yaml
# config/packages/nowo_migrations_kit.yaml
nowo_migrations_kit:
  collation_check:
    ignore_columns:
      # Delete every entry that exists only because the column is an identity or access key:
      # it is now exempt by construction, and the two lists cannot disagree if there is only one.
      - audit_entry.actor_id   # <- no longer needed
```

This is worth doing on the day you upgrade, not later. A hand-kept ignore list is a second copy of the same decision:
it drifts (SYMFONY-BEACON's list had 45 entries for 42 unique columns — one was listed twice), and a column dropped
from a bundle's declaration stays silently excused by the leftover entry, so neither gate asks about it again. On that
host the list went from **45 entries to 5** after the upgrade; the five that remain are real host overrides with a
reason. If your suite extends `Test\ExactKeyColumnsTestCase`, override `uniformCollationIgnoreColumns()` with the list
you keep and the gate will fail on any entry that restates a declared column.

## To 2.4.0

From **2.3.0**:

```bash
composer update nowo-tech/migrations-kit-bundle
```

No breaking change. To use the new gate, run `nowo:migrations:check-versions` (or the PHPUnit trait) in CI with the
tags fetched; set `nowo_migrations_kit.monotonic_versions.paths` when migrations are not in `migrations/`.

## To 2.3.0

From **2.2.1**:

```bash
composer update nowo-tech/migrations-kit-bundle
```

## To 2.2.1

From **2.2.0**:

```bash
composer update nowo-tech/migrations-kit-bundle
```

## To 2.2.0

From **2.0.25** — services registered with the configured connection; schema checks no longer hide errors; DBAL >=3.5; Symfony >=7.4. (2.1.0 was never published: its CI failed on DBAL 3 and its changes ship in 2.2.0.)

```bash
composer update nowo-tech/migrations-kit-bundle
```

- **Symfony requirement raised to `^7.4 || ^8.0`.** Symfony 6.x and 7.0–7.3 were allowed by `composer.json` but never tested in CI; they are no longer installable. Upgrade the host app to Symfony 7.4 LTS or 8.x before updating the bundle. On older Symfony, Composer keeps resolving 2.0.x. No configuration or API changes.
- `SchemaChecker` now throws on connection/permission errors instead of returning false or `[]`.
- DBAL 2.x and DBAL < 3.5 are no longer installable (they never worked with this code).
- `CreateTablesService` and `SchemaChecker` are now services bound to the configured `connection`.

## To 2.0.25

From **2.0.24** — dependency refresh and repository maintenance.

```bash
composer update nowo-tech/migrations-kit-bundle
```

- No breaking changes. No application upgrade steps.

## To 2.0.24

From **2.0.23** — dependency refresh only.

```bash
composer update nowo-tech/migrations-kit-bundle
```

- No breaking changes. No application upgrade steps.

## To 2.0.23

From **2.0.22** — REQ-CS-008 Igor FrankenPHP worker audit (igor-php require-dev, igor.json, make igor).

```bash
composer update nowo-tech/migrations-kit-bundle
php bin/console cache:clear
```

- No application upgrade steps for require-dev Igor tooling (REQ-CS-008). Consumers do not pull `igor-php/igor-php` transitively.

This guide explains how to upgrade Migrations Kit Bundle between versions. For a list of changes in each version, see [CHANGELOG.md](CHANGELOG.md).

**Current API:** The bundle provides **SchemaChecker** (table/column/index/FK checks, `listTableColumns`, `getConnection`, `getSchemaManager`) and **CreateTablesService** (declarative definitions in MDK format). Use **introspected** schema: `$schema = $this->connection->createSchemaManager()->introspectSchema()`, then call `$service->apply($schema, $definition)` and add each returned SQL with `$this->addSql($sql)` in a loop. Build the service with `new CreateTablesService($this->connection, new SchemaDefinitionParser())`. Supporting classes: **MigrationDefinitionKeys** (MDK constants), **SchemaDefinitionParser**. See [USAGE.md](USAGE.md) and [DECLARATIVE_SCHEMA.md](DECLARATIVE_SCHEMA.md).

## General upgrade process

1. **Back up configuration**  
   Back up `config/packages/nowo_migrations_kit.yaml` (or wherever you configure the bundle) before upgrading.

2. **Check the changelog**  
   Review [CHANGELOG.md](CHANGELOG.md) for the target version to see new features, changes, and breaking changes.

3. **Update the package**  
   Run:
   ```bash
   composer update nowo-tech/migrations-kit-bundle
   ```

4. **Apply configuration and code changes**  
   If the new version introduces or changes config options or namespaces, update your config and PHP code (see version-specific sections below).

5. **Clear cache**  
   ```bash
   php bin/console cache:clear
   ```

6. **Test**  
   Run your migrations (e.g. in a test environment) to verify everything still works.

---

## From 2.0.21 to 2.0.22

- **No breaking changes.** Runtime behaviour, migration SQL, and the public API are unchanged.
- **FrankenPHP** — Documented as Compatible with worker kernel reuse (`FRANKENPHP_RESET_KERNEL` unset or `0`). See [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md). No application action required.
- **Upgrade:** Run `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.20

No application upgrade steps.

```bash
composer update nowo-tech/migrations-kit-bundle
```

## Upgrading to 2.0.19

No application upgrade steps. **Demos only:** Hot Reload Bundle `^1.4` (FrankenPHP Mercure/`hot_reload`, `dev`/`test`). Continue requiring `nowo-tech/migrations-kit-bundle` as before.

## Upgrading to 2.0.18

- **No migration SQL or config changes.** Runtime helpers behave the same.
- **Minor API hardening** — `NowoMigrationsKitBundle` and `MigrationsKitExtension` are now `final`. If you subclassed either (unusual), switch to composition or decorating the container services instead.
- **Contributors** — Demo uses FrankenPHP **PHP 8.5** and `FRANKENPHP_MODE` (`classic`/`worker`). Prefer `make demo-smoke` for a quick HTTP healthcheck. PHPStan may load FrankenPHP rulesets from `nowo-tech/phpstan-frankenphp` (dev dependency).
- **Upgrade:** Run `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.17

- **No breaking changes.** Runtime behaviour, migration SQL, and the public API are unchanged.
- **CI / contributors** — Fixes a fatal error when running the PHPUnit suite against Doctrine DBAL 3 (typed FK stubs from 2.0.16 were incompatible with DBAL 3’s untyped `Table::addForeignKeyConstraint`). No action required for package consumers.
- **Upgrade:** Run `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.16

- **No breaking changes.** Runtime behaviour, migration SQL, and the public API are unchanged.
- **Contributors / maintainers** — The Symfony 7 demo (`demo/symfony7`) has been removed. Use `demo/symfony8` (`make demo-up-symfony8`, `make up-symfony8`). Make targets and docs that mentioned Symfony 7 demos now refer only to Symfony 8.
- **Package consumers** — No action required; demos are not shipped in the Composer package.
- **Upgrade:** Run `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.15

- **No breaking changes.** Runtime behaviour, migration SQL, and the public API are unchanged.
- **Contributors** — Install local hooks once per clone: `make setup-hooks`. Do not add Cursor co-author trailers to commits (REQ-GIT-001). See [GITHUB_CI.md](GITHUB_CI.md) and [CONTRIBUTING.md](CONTRIBUTING.md).
- **CI** — New `git-hygiene` job and a wider Symfony matrix (`7.0`, `7.4`, `8.0`, `8.1`). No action required for package consumers.
- **Upgrade:** Run `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.14

- **No breaking changes.** Runtime behaviour, migration SQL, and the public API are unchanged.
- **Maintainers** — GitHub Spec Kit baseline is documented in [SPEC-KIT.md](SPEC-KIT.md) and [SPEC-DRIVEN-DEVELOPMENT.md](SPEC-DRIVEN-DEVELOPMENT.md). When you change production code under `src/`, keep `specs/001-baseline/` in sync.
- **Upgrade:** Run `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.13

- **No breaking changes.** Runtime behaviour, migration SQL, and the public API are unchanged.
- **Contributors** — From the bundle root you can run `make update-deps` to refresh Composer lock files in the bundle container and in both Symfony demos (REQ-MAKE-008). Existing targets `make update` and `make composer-sync` are unchanged.
- **Upgrade:** Run `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.12

- **No breaking changes.** This release fixes DBAL 3 CI jobs only (PHPUnit stub signatures); runtime behaviour and migration SQL are unchanged.
- **Upgrade:** Run `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.11

- **No breaking changes** for typical usage (`SchemaChecker`, `CreateTablesService`, MDK definitions). Generated migration SQL is unchanged.
- **Internal** — `TableSchemaHelper` is no longer declared `final`; you do not need to change migrations or config. This helper is not part of the documented public API.
- **Quality** — PHPStan level 8 clean; higher test coverage. Run `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.10

- **No breaking changes.** This release improves CI coverage (DBAL 3|4 × Symfony 7|8) and fixes PHPUnit compatibility with DBAL 3 in test stubs and MySQL drop-column assertions.
- **Upgrade:** Run `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed. No migration or config changes required.

---

## Upgrading to 2.0.9

- **No breaking changes.** This release removes **DBAL 4 deprecation notices** when the bundle sets primary keys or builds schema comparators during migration SQL generation.
- **Behaviour** — Generated SQL is unchanged; only internal calls were updated (`Table::addPrimaryKeyConstraint()` when available, `ComparatorConfig::withReportModifiedIndexes(false)` for comparators). Shared logic lives in the internal **TableSchemaHelper** class; you do not need to reference it in your migrations.
- **Upgrade:** Run `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed. If you run migrations with `-vvv` on DBAL 4, you should see fewer deprecation warnings from this bundle.

---

## Upgrading to 2.0.8

- **No breaking changes** for typical Symfony 7 / 8 and PHP 8.2+ projects.
- **Composer constraints** — The package now officially supports **PHP >= 8.1** and **Symfony 6** (`symfony/*` `^6.0 || ^7.0 || ^8.0`). If you are already on PHP 8.2+ and Symfony 7 or 8, behaviour is unchanged; you can adopt Symfony 6 or PHP 8.1 only if your stack requires it.
- **CreateTablesService** — When adding **foreign keys on new columns** in one `apply()`, errors on **non-SQLite** databases are no longer swallowed: only SQLite keeps the previous “skip quietly” behaviour for unsupported same-run FK creation. If you relied on silent failure on MySQL/PostgreSQL (unlikely), review migration logs.
- **Docs & recipe** — README, USAGE, DEMO-FRANKENPHP, and the Flex recipe comment align with **CreateTablesService** vs **SchemaChecker** and `nowo_migrations_kit.connection`.
- Upgrade with `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.7

- **No breaking changes.** This release focuses on internal quality (more tests and higher coverage, 0 PHPStan errors) and makes support for **Doctrine DBAL 3 and 4** explicit via dedicated CI jobs.
- **Demos:** The Symfony 7 demo adjusts migration `Version20250223100013` to skip the PK change on SQLite, avoiding driver errors in that environment.
- **Upgrade:** Run `composer update nowo-tech/migrations-kit-bundle` and validate with your own `make test` / `make test-coverage`.

---

## Upgrading to 2.0.6

- **No breaking changes.** This release fixes ON DELETE/ON UPDATE for **new tables** (CREATE TABLE with FKs) and avoids duplicate DROP COLUMN in generated SQL.
- **SchemaDefinitionParser:** When you define a table that **does not exist yet** with `MDK::FOREIGN_KEYS` and `onDelete`/`onUpdate`, the generated CREATE TABLE SQL now includes `ON DELETE` and `ON UPDATE` (previously only FKs added to existing tables via Phase 4 had options applied).
- **CreateTablesService:** If the platform/comparator returned the same DROP COLUMN (or other alter) statement twice in Phase 2a, the bundle now emits it only once.
- Upgrade with `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.5

- **No breaking changes.** This release standardises DROP FOREIGN KEY output and adds a demo target for generating MySQL SQL without executing.
- **CreateTablesService:** DROP FOREIGN KEY statements are now always generated in canonical form (no backticks), e.g. `ALTER TABLE customers DROP FOREIGN KEY FK_xxx`. If you compared or parsed generated SQL by string, the format is now consistent.
- **Demos:** New Make target `test-mysql-write-sql` writes migration SQL to `var/migration_mysql.sql` without running it (useful to inspect MySQL output). Run from `demo/symfony7` or `demo/symfony8`.
- Upgrade with `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.4

- **No breaking changes.** This release fixes foreign key options (onDelete/onUpdate) in generated SQL, avoids duplicate DROP FOREIGN KEY statements, and improves compatibility with Doctrine deprecations.
- **CreateTablesService:** FKs defined with `onDelete` and/or `onUpdate` in `MDK::FOREIGN_KEYS` now produce SQL that includes `ON DELETE` and `ON UPDATE` on MySQL/MariaDB and other supporting platforms. If you relied on default (e.g. RESTRICT) and did not specify these keys, behaviour is unchanged.
- **CreateTablesService:** When a table has both `DROP_FOREIGN_KEYS` and `DROP_COLUMNS` (the column being dropped is referenced by that FK), the generated SQL now contains a single `DROP FOREIGN KEY` for that constraint instead of two identical statements (the second would fail on MySQL).
- **Deprecations:** SchemaAssetName now uses reflection to read the asset name where possible, reducing the "AbstractAsset::getName is deprecated" notice. Drop-column logic normalizes column names so "Dropping columns referenced by constraints is deprecated" is avoided when dropping columns that have FKs.
- Upgrade with `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.3

- **No breaking changes.** This release adds documentation for Doctrine deprecations and prepares the bundle for DBAL 5.
- **Documentation:** USAGE.md now explains (1) the *"transaction already committed"* deprecation when running DDL on MySQL and how to fix it (`transactional: false` or `isTransactional() => false`), and (2) the `AbstractAsset::getName()` deprecation in DBAL 4/5 and that the bundle uses **SchemaAssetName::get()** for compatibility. DEMO_MIGRATIONS_REFERENCE and MIGRATIONS_API reference these sections.
- **Internal:** SchemaAssetName helper and tests were adjusted so the bundle is ready for DBAL 5 when `getName()` is removed.
- Upgrade with `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.2

- **No breaking changes.** New behaviour: when you add new columns and define indexes and/or foreign keys on those columns in the same MDK definition, **CreateTablesService::apply()** now emits ADD COLUMN, index and FK SQL in one run (no manual `addSql` for index/FK needed). See [DEMO_MIGRATIONS_REFERENCE.md](DEMO_MIGRATIONS_REFERENCE.md) and [CHANGELOG.md](CHANGELOG.md#202---2025-02-25).
- Upgrade with `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.1

- **No breaking changes.** Only documentation and release-process updates (RELEASE.md).
- Upgrade with `composer update nowo-tech/migrations-kit-bundle` and clear cache if needed.

---

## Upgrading to 2.0.0

**2.0.0 is a major release and is not backward compatible with 1.x.** If you rely on **MigrationDefinitionRunner**, **SchemaSync**, **StandardColumns**, **MigrationDefinition**, **data steps**, or **SchemaChecker::rowExists()**, you must migrate to the new API before upgrading.

### What was removed

| Removed | Replacement in 2.0 |
|--------|---------------------|
| `MigrationDefinitionRunner` and `run()` (tables, columns, indexes, data, ensureTable, ensureColumn, ensureIndex, etc.) | **CreateTablesService::apply($schema, $definition)** with an MDK-format array. Build the service with `new CreateTablesService($this->connection, new SchemaDefinitionParser())`. Loop over returned SQL and call `$this->addSql($sql)`. |
| `SchemaSync` (declarative sync from array) | Same: **CreateTablesService::apply($schema, $definition)**. Pass your migration’s `Schema` and the definition; the service returns the SQL to run. |
| `StandardColumns` (audit columns, timestamps, user refs) | Define columns directly in your MDK definition (e.g. under `MDK::COLUMNS` with `name`, `type`, `notnull`, etc.). No bundled helper class. |
| `MigrationDefinition` (typed value object) | Use plain PHP arrays and **MigrationDefinitionKeys (MDK)** constants. See [USAGE.md](USAGE.md) and [DECLARATIVE_SCHEMA.md](DECLARATIVE_SCHEMA.md). |
| Data steps (`data` key, `only_if_not_exists`, `only_if_exists`) | Use raw `$this->addSql()` for INSERT/UPDATE, or implement your own checks (e.g. with `SchemaChecker::getConnection()` and a SELECT). |
| `SchemaChecker::rowExists()` | Run a SELECT via `$checker->getConnection()` or your repository when you need to check row existence. |
| Runner methods: `modifyColumn()`, `dropColumn()`, `dropIndex()`, `ensureForeignKey()` | Use MDK definition keys: `columns` (with `drop` or `rename`), `drop_columns`, `indexes` (with `drop`), `drop_indexes`, `foreign_keys` (with `drop`), `drop_foreign_keys`. See [DECLARATIVE_SCHEMA.md](DECLARATIVE_SCHEMA.md). |

### What stays the same

- **SchemaChecker** — `tableExists()`, `columnExists()`, `indexExists()`, `hasPrimaryKey()`, `foreignKeyExists()`, `listTableColumns()`, `getConnection()`, `getSchemaManager()`. Same usage: `new SchemaChecker($this->connection)` in migrations.
- **Configuration** — `nowo_migrations_kit.connection` (optional, default `default`). No change.
- **Bundle registration** — `NowoMigrationsKitBundle` in `config/bundles.php`. No change.

### Upgrade steps

1. **Replace MigrationDefinitionRunner / SchemaSync usage**  
   Convert each migration that used `MigrationDefinitionRunner::run()` or SchemaSync to use **CreateTablesService::apply()** with an MDK definition. Example:

   ```php
   use Nowo\MigrationsKitBundle\Migration\CreateTablesService;
   use Nowo\MigrationsKitBundle\Migration\MigrationDefinitionKeys as MDK;
   use Nowo\MigrationsKitBundle\Schema\Definition\SchemaDefinitionParser;

   $schema = $this->connection->createSchemaManager()->introspectSchema();
   $service = new CreateTablesService($this->connection, new SchemaDefinitionParser());
   $def = [ MDK::TABLES => [ 'my_table' => [ MDK::COLUMNS => [ ... ], MDK::PRIMARY_KEY => [ ... ] ] ] ];
   foreach ($service->apply($schema, $def) as $sql) {
       $this->addSql($sql);
   }
   ```

2. **Replace data steps**  
   Migrations that used the `data` key must be rewritten to use `$this->addSql()` (and optional checks with `getConnection()` or a query).

3. **Replace StandardColumns**  
   Inline the column definitions (e.g. `created_at`, `updated_at`) in your MDK `columns` arrays.

4. **Update Composer and clear cache**

   ```bash
   composer update nowo-tech/migrations-kit-bundle
   php bin/console cache:clear
   ```

5. **Run tests and migrations** (e.g. in a test environment) to confirm everything works.

---

## Upgrading to 1.2.1

- **Fixes:** DBAL 4 compatibility in SchemaSync (type names, altered tables, drop tables) and SchemaDefinitionParser; MigrationDefinitionRunner MDK import fix. No API or config changes.
- **Docs:** Documentation and in-code comments are now in English.
- **No breaking changes.** Upgrade with `composer update nowo-tech/migrations-kit-bundle` and clear cache.

---

## Upgrading to 1.2.0

- **New features:** Extended `MigrationDefinitionRunner::run()` with `indexes`, `rename_columns`, `modify_columns`, `drop_indexes`, `drop_columns`; new methods `modifyColumn()`, `dropColumn()`, `dropIndex()`, `ensureForeignKey()`; **SchemaCheckerInterface** for testing; **MigrationDefinition** typed value object. See [CHANGELOG.md](CHANGELOG.md#120---2026-02-20).
- **DI:** If you type-hint `SchemaCheckerInterface` in your code (e.g. custom migration factory), it resolves to the same `SchemaChecker` service. No config change needed.
- **No breaking changes.** Existing migrations using the array format or `SchemaChecker` continue to work. Upgrade with `composer update nowo-tech/migrations-kit-bundle` and clear cache.

---

## Upgrading to 1.1.0

- **New features:** Data steps in `MigrationDefinitionRunner::run()` (insert/update with `only_if_not_exists` / `only_if_exists`), `SchemaChecker::rowExists()` and `getConnection()`, and the **StandardColumns** class for audit fields. See [CHANGELOG.md](CHANGELOG.md#110---2026-02-20).
- **SchemaSync:** Fix for PostgreSQL when syncing against an empty database; no config or code changes required.
- **No breaking changes.** Upgrade with `composer update nowo-tech/migrations-kit-bundle` and clear cache.

---

## Upgrading to 1.0.0

This is the first release of `nowo-tech/migrations-kit-bundle`.

- **Package:** `nowo-tech/migrations-kit-bundle`
- **Config root:** `nowo_migrations_kit` with optional `connection` (default: `default`).
- **Bundle class:** `Nowo\MigrationsKitBundle\NowoMigrationsKitBundle`; register it in `config/bundles.php`.

If you were using the bundle from a dev or fork version, ensure you use the config key `nowo_migrations_kit` and the namespace `Nowo\MigrationsKitBundle`. See [CONFIGURATION.md](CONFIGURATION.md) and [INSTALLATION.md](INSTALLATION.md).

No upgrade steps are required when moving from a previous dev version that already used this namespace and config.
