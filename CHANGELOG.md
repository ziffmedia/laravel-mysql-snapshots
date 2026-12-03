# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [1.3.0] - Unreleased

See [Upgrading from 1.2.x to 1.3.0](README.md#upgrading-from-12x-to-130) for migration steps.

### Breaking Changes

- `mysql-snapshots:delete` now honors the plan's `environment_locks.create` setting, the same lock that governs creating and pruning snapshots. With the default config (`'create' => 'production'`), deleting is only allowed in production. To delete from another environment, add that environment to the plan's create lock.
- `mysql-snapshots:delete` now asks for confirmation before deleting. Scripts and scheduled tasks must pass `--force`, or the delete is cancelled.
- `mysql-snapshots:load` now asks for confirmation when the application environment is `production`. Scripts and scheduled tasks that load in production must pass `--force`, or the load is cancelled before any tables are dropped.
- `SnapshotPlan::dropLocalTables()` and `Snapshot::load()` now throw a `RuntimeException` when the plan's `environment_locks.load` setting does not allow the current environment. `PlanGroup::dropTables()` throws when any plan in the group is locked. Code that called these directly in a locked environment used to succeed and will now fail.
- `mysql-snapshots:delete` now exits with code `1` on errors (unknown plan, environment lock, missing snapshot, cancelled confirmation) instead of `0`. `mysql-snapshots:load` for a single plan now exits with code `1` when refused by its environment lock or when the confirmation is cancelled. `mysql-snapshots:create` now exits with code `1` when a single plan is refused by its environment lock, or when every plan in a group is locked and nothing is created.

### Fixed

- `mysql-snapshots:create <group> --cleanup` no longer prunes archived snapshots for plans that were skipped by their create lock.
