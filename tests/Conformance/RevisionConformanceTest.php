<?php

declare(strict_types=1);

namespace SiloKit\Mcp\Tests\Conformance;

use PHPUnit\Framework\TestCase;
use SiloKit\Mcp\McpServer;

/** D73 MC3: the server speaks exactly the MCP revision the contracts pin. Fails (not skips) without the contracts. */
final class RevisionConformanceTest extends TestCase
{
    public function testTheServerSpeaksThePinnedRevision(): void
    {
        $dir = getenv('SILOKIT_CONTRACTS_DIR') ?: \dirname(__DIR__, 2) . '/.contracts';
        $manifest = @file_get_contents($dir . '/compatibility/manifest.yaml');
        self::assertIsString($manifest, "Contracts not found at {$dir}: set SILOKIT_CONTRACTS_DIR.");
        $lock = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/contracts.lock.json'), true, flags: JSON_THROW_ON_ERROR);
        if (is_dir($dir . '/.git')) {
            self::assertSame($lock['commit'], trim((string) shell_exec('git -C ' . escapeshellarg($dir) . ' rev-parse HEAD 2>/dev/null')), 'Contracts checkout is not the pinned commit.');
        }
        self::assertSame(1, preg_match('/^  mcp:\n(?:    .*\n)*?    protocol_revision: "([0-9-]+)"/m', $manifest, $m), 'mcp.protocol_revision is pinned');
        self::assertSame($m[1], McpServer::PROTOCOL);
    }
}
