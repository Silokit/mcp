<?php

declare(strict_types=1);

namespace SiloKit\Mcp;

use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Mcp\Tool;

/**
 * One tool an application offers agents (D73 MC1, MC2): its contract and its handler. The handler calls the
 * application's own services (the ones its screens and API call), so Policy decides there, with
 * `initiated_via: agent`, as for any request.
 */
interface McpTool
{
    public function tool(): Tool;

    /**
     * @param SiloContext|null $context the agent's context, null only for a public read (scope null)
     * @param array<string, mixed> $arguments already checked against the tool's input schema
     * @param IdempotencyKey|null $key a write tool's request_id (MC5): pass it to the service, as the API passes Idempotency-Key
     * @return array<string, mixed> the structured result, matching the tool's output schema
     * @throws \SiloKit\Contracts\Error\SiloKitException becomes a tool result with isError, its code and message
     */
    public function call(?SiloContext $context, array $arguments, ?IdempotencyKey $key): array;
}
