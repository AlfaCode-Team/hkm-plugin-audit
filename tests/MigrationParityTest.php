<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Audit;

use PHPUnit\Framework\TestCase;

/**
 * `audit_log` is one of the few tables that must exist in BOTH databases, and
 * the two copies are deliberately NOT identical.
 *
 *   database/tenant-template/  → every tenant database. A tenant-routed request
 *                                writes that tenant's own trail, because
 *                                AuditTrail takes the REQUEST's DatabasePort.
 *   database/migrations/       → the central database. A request that is not
 *                                tenant-routed — a platform console, a support
 *                                action, a CLI task — writes there, and before
 *                                the central copy existed those rows were
 *                                dropped silently (AuditService swallows a
 *                                write failure by policy).
 *
 * The one difference is the INDEX NAMES, and it is load-bearing rather than
 * cosmetic. In SQLite an index name is unique per DATABASE, not per table, so
 * the tenant copy's `uniq_event_id` meets `hkm-plugin-user`'s `user_outbox`,
 * which already holds that name — and it does NOT fail. The grammar emits
 * `CREATE UNIQUE INDEX IF NOT EXISTS`, the index on the other table satisfies
 * it, the statement is skipped, and the run reports success with the
 * constraint absent. Measured: two `audit_log` rows with the same `event_id`
 * accepted.
 *
 * So the failure this pins is both plausible and silent: someone finds two
 * near-identical migrations, assumes drift, and copies one over the other. In
 * one direction every central install with the User plugin loses the
 * uniqueness of `event_id` with all migrations green; in the other a tenant
 * index is renamed. Neither shows up in a unit test of the service, and
 * neither shows up in a migration run.
 */
final class MigrationParityTest extends TestCase
{
    private const ROOT = __DIR__ . '/../database';

    private const CENTRAL = '2026_11_30_000001_create_central_audit_log_table.php';
    private const TENANT  = '2026_06_22_000005_create_audit_log_table.php';

    /** @return list<string> */
    private function names(string $dir): array
    {
        return array_map('basename', glob(self::ROOT . '/' . $dir . '/*.php') ?: []);
    }

    private function source(string $dir, string $file): string
    {
        $path = self::ROOT . '/' . $dir . '/' . $file;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** @return list<string> every quoted index name passed to unique()/index() */
    private function indexNames(string $sql): array
    {
        preg_match_all("/->(?:unique|index)\(\[[^\]]*\],\s*'([a-z0-9_]+)'\)/i", $sql, $m);

        return $m[1];
    }

    public function test_both_planes_ship_exactly_one_audit_log_migration(): void
    {
        self::assertSame([self::CENTRAL], $this->names('migrations'));
        self::assertSame([self::TENANT], $this->names('tenant-template'));
    }

    public function test_both_copies_create_the_same_table_with_the_same_columns(): void
    {
        $central = $this->source('migrations', self::CENTRAL);
        $tenant  = $this->source('tenant-template', self::TENANT);

        foreach (
            [
                "\$t->char('event_id', 31);",
                "\$t->char('user_id', 31)->nullable();",
                "\$t->char('tenant_id', 31)->nullable();",
                "\$t->string('ip', 45)->nullable();",
                "\$t->json('meta')->nullable();",
                "\$t->timestamp('occurred_at')->default('CURRENT_TIMESTAMP');",
            ] as $column
        ) {
            self::assertStringContainsString($column, $central, 'central copy lost a column');
            self::assertStringContainsString($column, $tenant, 'tenant copy lost a column');
        }

        self::assertStringContainsString("create('audit_log'", $central);
        self::assertStringContainsString("create('audit_log'", $tenant);
    }

    /**
     * THE REGRESSION GUARD. Not one index name may appear in both files: on
     * SQLite a shared name makes the central CREATE a silent no-op next to the
     * User plugin, so the constraint is dropped and the run still passes.
     */
    public function test_the_two_copies_share_no_index_name(): void
    {
        $central = $this->indexNames($this->source('migrations', self::CENTRAL));
        $tenant  = $this->indexNames($this->source('tenant-template', self::TENANT));

        self::assertCount(4, $central, 'the central copy should name 4 indexes');
        self::assertCount(4, $tenant, 'the tenant copy should name 4 indexes');

        self::assertSame(
            [],
            array_values(array_intersect($central, $tenant)),
            'An index name used on both planes is SKIPPED by the central CREATE in '
            . 'SQLite, where index names are unique per database and the grammar '
            . 'emits IF NOT EXISTS — so the constraint is silently absent and the '
            . "migration still reports success (uniq_event_id is already taken there "
            . "by hkm-plugin-user's user_outbox).",
        );
    }

    /**
     * A project that mirrored this table in its own `database/migrations/`
     * before the plugin shipped one must not fail its next deploy, and must be
     * able to delete the mirror afterwards without a gap.
     */
    public function test_the_central_copy_is_guarded(): void
    {
        self::assertStringContainsString(
            "if (\$schema->hasTable('audit_log')) {",
            $this->source('migrations', self::CENTRAL),
        );
    }
}
