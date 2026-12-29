<?php

declare(strict_types=1);

namespace SiloKit\Mcp\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Audit\AuditWriter;
use SiloKit\Contracts\Authentication\AgentClientStatus;
use SiloKit\Contracts\Authentication\DelegationScope;
use SiloKit\Contracts\Context\AuthenticationAssurance;
use SiloKit\Contracts\Context\Principal;
use SiloKit\Contracts\Context\RiskLevel;
use SiloKit\Contracts\Context\SecurityContext;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identifier\SiloId;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Mcp\Tool;
use SiloKit\Contracts\Mcp\ToolEffect;
use SiloKit\Contracts\Policy\Effect;
use SiloKit\Contracts\Policy\PolicyDelegation;
use SiloKit\Mcp\McpRequest;
use SiloKit\Mcp\McpServer;
use SiloKit\Mcp\McpTool;

/** D73 MC2–MC5 over MCP 2026-07-28: discovery, listing, calls, authorization by the delegation, audit and errors. */
final class McpServerTest extends TestCase
{
    private const META = 'https://shop.example/.well-known/oauth-protected-resource';

    /** @var list<array{0: string, 1: ?SiloContext, 2: array<string, mixed>, 3: ?IdempotencyKey}> */
    public array $calls = [];
    /** @var list<string> */
    public array $audited = [];
    public SiloKitException|\SiloKit\Mcp\ToolRefused|\RuntimeException|null $refuse = null;

    private static function scopes(): array
    {
        return [new DelegationScope('shop:orders.write', 'Order for you to pay', [['action' => 'CREATE', 'resource_type' => 'order']]),
            new DelegationScope('shop:orders.read', 'See your orders', [['action' => 'READ', 'resource_type' => 'order']])];
    }

    private function tool(string $name, string $action, ?string $scope, ToolEffect $effect, array $properties = [], array $required = []): McpTool
    {
        $tool = new Tool($name, ucfirst($name), "The {$name} tool.", ['type' => 'object', 'properties' => $properties, 'required' => $required,
            'additionalProperties' => false], ['type' => 'object'], $action, $name === 'ranks' ? 'rank' : 'order', $scope, $effect);

        return new class($tool, $this) implements McpTool {
            public function __construct(private readonly Tool $tool, private readonly McpServerTest $test)
            {
            }

            public function tool(): Tool
            {
                return $this->tool;
            }

            public function call(?SiloContext $context, array $arguments, ?IdempotencyKey $key): array
            {
                $this->test->calls[] = [$this->tool->name, $context, $arguments, $key];
                if ($this->test->refuse !== null) {
                    throw $this->test->refuse;
                }

                return ['ok' => true, 'name' => $this->tool->name];
            }
        };
    }

    private function server(): McpServer
    {
        $audit = new class($this) implements AuditWriter {
            public function __construct(private readonly McpServerTest $test)
            {
            }

            public function record(SiloContext $context, string $action, string $resourceType, ?string $resourceId, AuditResult $result,
                ?string $reason = null, ?array $before = null, ?array $after = null, ?Effect $decision = null, ?string $policyVersion = null): string
            {
                $this->test->audited[] = "{$action}:{$resourceType}:{$result->value}:{$reason}:" . json_encode($after);

                return 'aud_x';
            }
        };

        return new McpServer([
            $this->tool('ranks', 'READ', null, ToolEffect::Read, ['city' => ['type' => 'string', 'maxLength' => 40]]),
            $this->tool('order_food', 'CREATE', 'shop:orders.write', ToolEffect::Write,
                ['request_id' => ['type' => 'string'], 'items' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string']]], ['request_id', 'items']),
        ], self::scopes(), self::META, $audit, ['https://claude.ai'], 'shop', '1.2.3');
    }

    private static function agent(array $scopes = ['shop:orders.write']): SiloContext
    {
        $d = new PolicyDelegation(Id::generate(IdType::AgentClient), Id::generate(IdType::Delegation), AgentClientStatus::Verified, $scopes,
            [['action' => 'CREATE', 'resource_type' => 'order']]);

        return self::person()->forAgent($d);
    }

    private static function person(): SiloContext
    {
        return new SiloContext(SiloId::of('SILO-SHOP'), Principal::persona(Id::generate(IdType::Person), Id::generate(IdType::Persona)), Id::generate(IdType::Request),
            Id::generate(IdType::Correlation), new SecurityContext('192.0.2.1', null, AuthenticationAssurance::SingleFactor, RiskLevel::Low), ['client'],
            'silo_shop', new \DateTimeImmutable());
    }

    /** @param array<string, mixed> $params */
    private function post(string $method, array $params = [], ?SiloContext $context = null, array $headers = [], mixed $id = 1): array
    {
        $params['_meta'] = ($params['_meta'] ?? []) + ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => []];
        $headers += ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method] + ($method === 'tools/call' ? ['Mcp-Name' => $params['name'] ?? ''] : []);
        $r = $this->server()->handle(new McpRequest('POST', $headers, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]), $context));

        return [$r->status, json_decode($r->content(), true), $r->headers];
    }

    public function testDiscoveryAndTheToolListAreStatelessAndDeterministic(): void
    {
        [$status, $body] = $this->post('server/discover');
        self::assertSame(200, $status);
        self::assertSame(['complete', ['2026-07-28'], ['shop', '1.2.3']], [$body['result']['resultType'], $body['result']['supportedVersions'],
            array_values($body['result']['_meta']['io.modelcontextprotocol/serverInfo'])]);
        self::assertArrayHasKey('tools', $body['result']['capabilities']);

        [, $list] = $this->post('tools/list');
        self::assertSame(['order_food', 'ranks'], array_column($list['result']['tools'], 'name'));
        self::assertSame([false, true], array_map(static fn ($t) => $t['annotations']['readOnlyHint'], $list['result']['tools']));
        self::assertSame('shop:orders.write', $list['result']['tools'][0]['_meta']['io.silokit/scope']);
    }

    public function testTheTransportRefusesWhatTheRevisionRefuses(): void
    {
        self::assertSame(405, $this->server()->handle(new McpRequest('GET', [], ''))->status);
        self::assertSame([400, -32020], self::code($this->post('tools/list', headers: ['Mcp-Method' => 'tools/call'])));
        self::assertSame([400, -32020], self::code($this->post('tools/call', ['name' => 'ranks', 'arguments' => []], headers: ['Mcp-Name' => 'other'])));
        self::assertSame(200, $this->post('tools/call', ['name' => 'ranks', 'arguments' => []], headers: ['Mcp-Name' => '=?base64?' . base64_encode('ranks') . '?='])[0]);
        self::assertSame([400, -32022], self::code($this->post('tools/list', ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2025-11-25']],
            headers: ['MCP-Protocol-Version' => '2025-11-25'])));
        self::assertSame([404, -32601], self::code($this->post('ping')));
        self::assertSame([403, -32600], self::code($this->post('tools/list', headers: ['Origin' => 'https://evil.example'])));
        self::assertSame(200, $this->post('tools/list', headers: ['Origin' => 'https://claude.ai'])[0]);
        self::assertSame(202, $this->server()->handle(new McpRequest('POST', [], json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/x'])))->status);
        self::assertSame([200, -32602], self::code($this->post('tools/call', ['name' => 'nope'])), 'an unknown tool is a protocol error');
    }

    public function testAPublicReadAnswersWithoutATokenAndChecksItsArguments(): void
    {
        [$status, $body] = $this->post('tools/call', ['name' => 'ranks', 'arguments' => ['city' => 'Harare']]);
        self::assertSame([200, false, ['ok' => true, 'name' => 'ranks']], [$status, $body['result']['isError'], $body['result']['structuredContent']]);
        self::assertNull($this->calls[0][1], 'no context');
        self::assertSame([], $this->audited, 'nothing to audit without a Silo');

        [, $bad] = $this->post('tools/call', ['name' => 'ranks', 'arguments' => ['city' => str_repeat('x', 41)]]);
        self::assertTrue($bad['result']['isError']);
        self::assertSame('VALIDATION_FAILED', $bad['result']['structuredContent']['error']['code']);
        [, $extra] = $this->post('tools/call', ['name' => 'ranks', 'arguments' => ['town' => 'x']]);
        self::assertSame('VALIDATION_FAILED', $extra['result']['structuredContent']['error']['code'], 'no arguments it does not declare');
        self::assertCount(1, $this->calls, 'the handler never sees bad arguments');
    }

    public function testAScopedToolNeedsTheAgentsDelegationAndNamesTheScopeItLacks(): void
    {
        $args = ['name' => 'order_food', 'arguments' => ['request_id' => str_repeat('r', 20), 'items' => ['kota']]];
        [$status, , $headers] = $this->post('tools/call', $args);
        self::assertSame([401, 'Bearer resource_metadata="' . self::META . '", scope="shop:orders.write"'], [$status, $headers['WWW-Authenticate']]);
        self::assertSame(401, $this->post('tools/call', $args, self::person())[0], "a person's own session is not an agent");
        [$status, , $headers] = $this->post('tools/call', $args, self::agent(['shop:orders.read']));
        self::assertSame(403, $status);
        self::assertStringContainsString('error="insufficient_scope", scope="shop:orders.write"', $headers['WWW-Authenticate']);
        self::assertSame([], $this->calls);

        $agent = self::agent();
        [$status, $body] = $this->post('tools/call', $args, $agent);
        self::assertSame([200, false], [$status, $body['result']['isError']]);
        [, $context, , $key] = $this->calls[0];
        self::assertSame([$agent, str_repeat('r', 20)], [$context, $key->value], 'the request_id is the idempotency key');
        self::assertSame(['CREATE:order:success:mcp:order_food:{"mcp_tool":"order_food","arguments":{"request_id":"' . str_repeat('r', 20) . '","items":["kota"]}}'],
            $this->audited);
    }

    public function testErrorsAreToolResultsWithTheCodeNeverATrace(): void
    {
        $args = ['name' => 'order_food', 'arguments' => ['request_id' => str_repeat('r', 20), 'items' => ['kota']]];
        $this->refuse = new SiloKitException(ErrorCode::ScopeNotGranted, 'The person has not allowed this agent to do that.');
        [$status, $body] = $this->post('tools/call', $args, self::agent());
        self::assertSame([200, true, 'SCOPE_NOT_GRANTED'], [$status, $body['result']['isError'], $body['result']['structuredContent']['error']['code']]);
        self::assertStringStartsWith('CREATE:order:denied:SCOPE_NOT_GRANTED', $this->audited[0]);

        [, $short] = $this->post('tools/call', ['name' => 'order_food', 'arguments' => ['request_id' => 'short', 'items' => ['kota']]], self::agent());
        self::assertSame('VALIDATION_FAILED', $short['result']['structuredContent']['error']['code'], 'a request_id is an idempotency key');

        $this->refuse = new \SiloKit\Mcp\ToolRefused('LIMIT_REACHED', 'That is over the person\'s daily limit for food.');
        [$status, $limit] = $this->post('tools/call', $args, self::agent());
        self::assertSame([200, true, 'LIMIT_REACHED', 'That is over the person\'s daily limit for food.'], [$status, $limit['result']['isError'],
            $limit['result']['structuredContent']['error']['code'], $limit['result']['structuredContent']['error']['message']], 'the application\'s own reason');
        self::assertStringStartsWith('CREATE:order:failed:LIMIT_REACHED', (string) end($this->audited));

        $this->refuse = new \RuntimeException('SQLSTATE[42P01] at /srv/app/src/Secret.php:12');
        [, $crash] = $this->post('tools/call', $args, self::agent());
        self::assertSame(['INTERNAL_ERROR', 'Something went wrong. Try again later.'], [$crash['result']['structuredContent']['error']['code'],
            $crash['result']['structuredContent']['error']['message']], 'anything else: never a trace');
        $this->expectException(\InvalidArgumentException::class);
        new \SiloKit\Mcp\ToolRefused('limit reached', 'x');
    }

    public function testToolsThatCouldNeverBeCalledSafelyAreRefusedAtRegistration(): void
    {
        foreach ([['refund', 'REFUND', 'shop:orders.write', ToolEffect::Write, ['request_id' => ['type' => 'string']], ['request_id']],
            ['public_write', 'CREATE', null, ToolEffect::Write, ['request_id' => ['type' => 'string']], ['request_id']],
            ['undeclared', 'READ', 'shop:other', ToolEffect::Read, [], []],
            ['loose', 'READ', 'shop:orders.read', ToolEffect::Read, ['q' => ['type' => 'string', 'oneOf' => []]], []]] as $t) {
            try {
                new McpServer([$this->tool(...$t)], self::scopes(), self::META);
                self::fail("{$t[0]} registered");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /** @param array{0: int, 1: array<string, mixed>} $r @return array{int, int} */
    private static function code(array $r): array
    {
        return [$r[0], $r[1]['error']['code'] ?? 0];
    }
}
