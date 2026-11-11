<?php

declare(strict_types=1);

namespace Plugins\Audit\Infrastructure;

use AlfacodeTeam\PhpServicePlatform\Kernel\Routing\Labels\AuditLabelSink;
use Plugins\Audit\API\Contracts\AuditServiceContract;

/**
 * Delivers a route's `audit` label into this plugin's trail.
 *
 * The kernel compiles an `audit` name from a route's declaration and hands it to
 * whatever is bound to {@see AuditLabelSink}; it knows no implementation. This is
 * that implementation, and it is deliberately thin: everything that makes an
 * audit row correct already lives in {@see AuditServiceContract::record()}.
 *
 * Why only `$action` and `$meta` are forwarded, when `record()` also accepts a
 * user, a tenant and an IP: the service fills all three from the actor it was
 * built for when they are null, and it redacts `$meta` before any sink sees it.
 * Passing values of our own would mean re-deriving an actor the service already
 * knows, and getting it wrong here would misattribute an audit row — the one
 * thing an audit trail must never do.
 *
 * The kernel only ever puts route identifiers in `$meta` (method, route
 * template, status, correlation id, and `param.<name>` per route parameter), so
 * no credential reaches this path.
 */
final readonly class RouteLabelAuditSink implements AuditLabelSink
{
    public function __construct(private AuditServiceContract $audit) {}

    /** @param array<string, scalar|null> $meta */
    public function record(string $action, array $meta): void
    {
        $this->audit->record($action, meta: $meta);
    }
}
