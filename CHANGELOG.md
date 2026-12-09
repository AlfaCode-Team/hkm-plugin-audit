# Changelog

## 1.4.0 — 2026-11-30

### Added

- **`audit_log` in the CENTRAL database.** `AuditTrail` takes the REQUEST's
  `DatabasePort` — deliberately, so a tenant-routed request writes that
  tenant's own trail — but this plugin shipped the table in
  `database/tenant-template/` only. A request that is NOT tenant-routed
  therefore wrote a table that no migration created, on every deployment with a
  control plane.

  It is not a corner case: a control plane is where the actions most worth
  auditing happen, and three shipped plugins record on it — Tenancy
  (`MembershipService` pins the central connection through
  `$manager->default()`), User (`Infrastructure/Audit/AuditLogger`), and
  PlatformTasks, which holds no tables of its own, so `requires:
  ["audit.trail"]` is the only record that a task ran at all.

  Nothing showed it, which is why it lasted. `AuditService::record()` is
  best-effort by policy — an audit write must never break the action it records
  — so the `RepositoryException` was caught and the JSON log line stood in. The
  request returned 200 and the error log stayed empty. Measured on a deployment
  with a central plane: every page green, every write green, and
  `select count(*) from audit_log` not answerable, because the table was
  absent. A reader (`AuditLogRepository`, `AuditSearchContract`) is the first
  place it surfaces.

  **The central copy's INDEX NAMES differ from the tenant copy's, and the
  reason is worse than a name clash.** In SQLite an index name is unique per
  DATABASE, not per table, and the tenant copy's `uniq_event_id` is already
  taken centrally by `hkm-plugin-user`'s `user_outbox`. That does not fail:
  `SQLiteGrammar::compileIndexStatements()` emits
  `CREATE UNIQUE INDEX IF NOT EXISTS`, the index on the OTHER table satisfies
  it, the statement is skipped, and the run reports success with the constraint
  absent. Measured, running the tenant copy centrally beside the User plugin:

  ```
  applied: + 2026_06_22_000005_create_audit_log_table      ← green
  .schema audit_log → idx_tenant_time, idx_user_time, idx_action_time
                      and no unique index at all
  insert ('dup','a'); insert ('dup','b'); count where event_id='dup' → 2
  ```

  With the names shipped here, on the same shape of database:

  ```
  insert ('probe-dup','x') → ok
  insert ('probe-dup','y') → UNIQUE constraint failed: audit_log.event_id
  ```

  So the two files are NOT interchangeable, and copying either over the other
  announces nothing — in one direction it removes a uniqueness invariant from
  the central trail while every migration stays green. `MigrationParityTest`
  refuses that copy. No query in this plugin names an index. MySQL scopes index
  names per table and PostgreSQL inlines UNIQUE into CREATE TABLE, so neither
  is affected, which is why this surfaced only on SQLite.

  The central migration is `hasTable`-guarded, so a project that mirrored this
  table in its own `database/migrations/` to close the gap keeps a green deploy
  and can delete the mirror afterwards with no window in which neither creates
  it.

## 1.3.0 — 2026-11-11

### Added

- **A sink for a route's declarative `audit` label.** The kernel can compile an
  `audit` name from a route's declaration and hand it to whatever is bound to
  `Kernel\Routing\Labels\AuditLabelSink`; this plugin now binds one, so a
  route records an audit entry without the handler carrying any code for it.

  `RouteLabelAuditSink` is deliberately thin: it forwards only the action and
  the meta, because `AuditServiceContract::record()` already fills the actor,
  tenant and IP when they are null, and redacts `$meta` before any sink sees
  it. Deriving an actor here would mean re-deriving one the service already
  knows, and getting that wrong misattributes an audit row.

  The binding is PUBLIC (`bind()`, not `bindInternal()`) because the kernel's
  label stage resolves it from outside this module's scope; an internal binding
  reads to the kernel as "nothing bound" and the label would silently record
  nothing. A route using the label must also name `audit.trail` in its
  `requires[]`, or the binding does not exist for that request.

### Changed

- **Requires kernel `^1.21.0`** (was `^1.19.0`), which is where `AuditLabelSink`
  is defined.
- **`exposes[]` entries are now fully-qualified class names.** They were bare
  names (`AuditServiceContract`), and `module.json` is the source of truth the
  kernel reads, so a consumer resolving by class-string had a manifest that
  disagreed with the Provider. This also clears four `ground check --strict`
  warnings; the plugin is now 0 errors, 0 warnings, 0 notes.

## 1.2.0 — 2026-10-16

### Changed

- Requires kernel `^1.19.0` (was `^1.13.1`). Every first-party plugin now
  declares the current kernel release as its floor. No code changed.

## 1.1.0 — 2026-10-13

### Added

- `AuditSearchContract` (published, bound and listed in `exposes`): a filtered,
  counted, offset-paged read of `audit_log`, all in SQL over the whole trail.
  `search()`, `count()`, `countByAction()`, `topActors()`, `countActors()`.
- `AuditSearch` filter object: tenant, actor, exact action list, `since`, a
  meta key/value match (`metaAny`) and a free-text match over action, IP, event
  id, meta key names, and (supplied by the caller, since the trail stores ids
  only) actor ids and meta values. `LIKE` wildcards are escaped, every value is
  bound, meta keys are restricted to `[A-Za-z0-9_]`.
- Opt-in and backward compatible: `AuditReaderContract` is unchanged (a new
  method on it would break other implementers), and a consumer injects the new
  contract as optional, falling back to `recent()` on an older plugin.

No migration: the new filters ride the primary key (`ORDER BY id DESC`) and the
existing `(action|tenant_id|user_id, occurred_at)` indexes; meta matches are a
scan of the filtered rows, as a JSON path cannot be indexed without a
generated column.
