<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * `audit_log` in the CENTRAL (control-plane) database.
 *
 * WHY THIS PLUGIN SHIPS THE SAME TABLE TWICE.
 * `AuditTrail` takes the REQUEST's `DatabasePort`, deliberately, so a
 * tenant-routed request writes that tenant's own trail — that is the design and
 * it is why `database/tenant-template/` has this table. The consequence had
 * been missed: a request that is NOT tenant-routed writes the CENTRAL
 * connection, and until this file existed no migration created `audit_log`
 * there. So on every control-plane host the trail had nowhere to go.
 *
 * It is not a corner case. A control plane is where the actions most worth
 * auditing happen — a tenant suspended, a staff seat granted, a support grant
 * opened, a platform task run — and three shipped plugins record on it:
 * Tenancy (`MembershipService` reads the central connection explicitly, via
 * `$manager->default()`), User (`Infrastructure/Audit/AuditLogger`), and
 * PlatformTasks (which holds no tables of its own, so `requires:
 * ["audit.trail"]` is the only record that a task ran at all).
 *
 * WHY NOBODY NOTICED, and the reason this is worth a long comment rather than a
 * one-liner: `AuditService::record()` is best-effort BY POLICY — "an audit
 * write must never break the action it records" — so it catches the
 * `RepositoryException` and keeps the JSON log line as the durable sink. The
 * request still returns 200 and nothing reaches the error log. Measured on a
 * deployment with a central plane: every page green, every write green, and
 * `select count(*) from audit_log` not even answerable, because the table was
 * absent. A reader asking for the trail (`AuditLogRepository`,
 * `AuditSearchContract`) is where it finally surfaces.
 *
 * THE INDEX NAMES DIFFER FROM THE TENANT COPY ON PURPOSE, and the reason is
 * worse than a name clash. In SQLite an index name is unique per DATABASE, not
 * per table, so the tenant copy's `uniq_event_id` meets
 * `hkm-plugin-user`'s `user_outbox`, which already holds that name. The
 * migration does NOT fail: `SQLiteGrammar::compileIndexStatements()` emits
 * `CREATE UNIQUE INDEX IF NOT EXISTS`, the index on the OTHER table satisfies
 * it, the statement is skipped, and the run reports success with the
 * constraint simply absent. Measured, the tenant copy run centrally beside the
 * User plugin:
 *
 *     applied: + 2026_06_22_000005_create_audit_log_table     ← green
 *     .schema audit_log → idx_tenant_time, idx_user_time, idx_action_time
 *                         and NO unique index at all
 *     insert ('dup','a'); insert ('dup','b'); count where event_id='dup' → 2
 *
 * With the names below, verified on the same shape of database:
 *
 *     insert ('probe-dup','x') → ok
 *     insert ('probe-dup','y') → UNIQUE constraint failed: audit_log.event_id
 *
 * So the two files are NOT interchangeable, and copying either over the other
 * does not announce itself — in one direction it removes a uniqueness
 * invariant from the central trail while every migration stays green.
 * `MigrationParityTest` is what refuses that copy. No query in this plugin
 * names an index, so nothing above the schema depends on the difference.
 *
 * (MySQL scopes index names per table and PostgreSQL inlines UNIQUE into
 * CREATE TABLE, so neither is affected — which is why this surfaced only on
 * the driver a laptop uses.)
 *
 * GUARDED. A project that already mirrored this table in its own
 * `database/migrations/` (the only way to close the gap before this file
 * existed) must not fail its next deploy, and its mirror has to be removable
 * afterwards without a window in which neither creates the table.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        if ($schema->hasTable('audit_log')) {
            return;
        }

        $schema->create('audit_log', static function ($t) {
            $t->id();
            $t->char('event_id', 31);
            $t->char('user_id', 31)->nullable();
            $t->char('tenant_id', 31)->nullable();
            $t->string('action', 64)->comment('login|tenant.switch|tenant.create|member.invite|...');
            $t->string('ip', 45)->nullable();
            $t->json('meta')->nullable();
            $t->timestamp('occurred_at')->default('CURRENT_TIMESTAMP');

            // NOT the tenant copy's names — see the note above.
            $t->unique(['event_id'], 'uniq_audit_event_id');
            $t->index(['tenant_id', 'occurred_at'], 'idx_audit_tenant_time');
            $t->index(['user_id', 'occurred_at'], 'idx_audit_user_time');
            $t->index(['action', 'occurred_at'], 'idx_audit_action_time');

            $t->engine('InnoDB');
            $t->charset('utf8mb4');
            $t->rowFormat('DYNAMIC');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('audit_log');
    }
};
