<?php

declare(strict_types=1);

namespace SiloKit\Mcp;

use SiloKit\Contracts\Context\SiloContext;

/** An HTTP request to the MCP endpoint, as the framework adapter (the bundle's McpController) received it. */
final class McpRequest
{
    /** @var array<string, string> lowercase header name => value */
    public readonly array $headers;

    /**
     * @param array<string, string> $headers
     * @param SiloContext|null $context resolved from the Bearer token before the call; null when anonymous
     */
    public function __construct(
        public readonly string $method,
        array $headers,
        public readonly string $body,
        public readonly ?SiloContext $context = null,
    ) {
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
