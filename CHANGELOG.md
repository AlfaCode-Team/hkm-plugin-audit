# Changelog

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
