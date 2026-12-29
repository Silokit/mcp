<?php

declare(strict_types=1);

namespace SiloKit\Mcp;

/** What the endpoint answers: status, headers, and a JSON body (null for 202 and 405). */
final class McpResponse
{
    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $body
     */
    public function __construct(public readonly int $status, public readonly ?array $body, public readonly array $headers = [])
    {
    }

    public function content(): string
    {
        return $this->body === null ? '' : json_encode($this->body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
