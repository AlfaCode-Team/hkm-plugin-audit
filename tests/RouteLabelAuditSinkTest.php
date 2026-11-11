<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Audit;

use AlfacodeTeam\PhpServicePlatform\Kernel\Routing\Labels\AuditLabelSink;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\Audit\Application\Services\AuditService;
use Plugins\Audit\Infrastructure\RouteLabelAuditSink;

/**
 * The sink that delivers a route's declarative `audit` label into the trail.
 *
 * Two properties matter here, and neither is obvious from reading the class:
 *
 *  - it goes through {@see AuditService::record()}, so the actor and tenant are
 *    filled by the service rather than re-derived by the kernel (getting that
 *    wrong misattributes an audit row, which is the one thing a trail must
 *    never do); and
 *  - it therefore inherits the service's redaction, so the label path cannot
 *    become a way around it.
 */
#[CoversClass(RouteLabelAuditSink::class)]
final class RouteLabelAuditSinkTest extends TestCase
{
    /** @var list<string> */
    private array $lines = [];

    private function sink(): RouteLabelAuditSink
    {
        return new RouteLabelAuditSink(new AuditService(
            sink: function (string $line): void {
                $this->lines[] = $line;
            },
        ));
    }

    public function test_it_satisfies_the_kernel_contract(): void
    {
        self::assertInstanceOf(AuditLabelSink::class, $this->sink());
    }

    public function test_it_records_the_label_verbatim_as_the_action(): void
    {
        $this->sink()->record('orders.created', [
            'method' => 'POST',
            'route'  => '/api/orders',
            'status' => 201,
        ]);

        self::assertCount(1, $this->lines);

        $entry = json_decode($this->lines[0], true);

        self::assertIsArray($entry);
        self::assertSame('orders.created', $entry['action']);
        self::assertSame('POST', $entry['meta']['method']);
        self::assertSame('/api/orders', $entry['meta']['route']);
        self::assertSame(201, $entry['meta']['status']);
    }

    /**
     * The kernel promises `$meta` holds route identifiers only, but a sink that
     * bypassed redaction would turn any future widening of that promise into a
     * credential in the trail. Going through the service means it cannot.
     */
    public function test_the_label_path_does_not_bypass_meta_redaction(): void
    {
        $this->sink()->record('token.issued', ['password' => 'hunter2']);

        self::assertCount(1, $this->lines);
        self::assertStringNotContainsString(
            'hunter2',
            $this->lines[0],
            'the label path must inherit AuditService redaction, not sidestep it',
        );
    }
}
