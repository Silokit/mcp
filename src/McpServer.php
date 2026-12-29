<?php

declare(strict_types=1);

namespace SiloKit\Mcp;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Audit\AuditWriter;
use SiloKit\Contracts\Authentication\DelegationScope;
use SiloKit\Contracts\Context\InitiatedVia;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Mcp\ToolEffect;

/**
 * SiloKit's MCP server (D73 MC2–MC5): Streamable HTTP, revision 2026-07-28 (MC3, pinned), tools only. Stateless: each
 * POST carries its version and capabilities in `params._meta`; there is no session and no GET stream.
 *
 * Authorization is the delegation (MC4). A tool with a scope needs the agent's context (Http\AgentAccessPrincipal in
 * the bundle) and a delegation that grants that scope; without a token the answer is 401 with the RFC 9728 metadata
 * URL, and with a token that lacks the scope it is 403 `insufficient_scope` naming the scope (AG4). A person's own
 * session is not an agent and gets 401 here. A public read (scope null) answers without a token.
 *
 * Each call (MC5): the tool's handler calls the application's services, where Policy decides with
 * `initiated_via: agent`; audit records the tool and its arguments (Core's audit redacts never-log fields); a write
 * tool's `request_id` is its idempotency key. A SiloKit error is a tool result with `isError`, its code and message,
 * never a trace.
 */
final class McpServer
{
    public const PROTOCOL = '2026-07-28';
    private const META = 'io.modelcontextprotocol/';
    private const TTL_MS = 300000;

    /** @var array<string, McpTool> */
    private array $tools = [];

    /**
     * @param iterable<McpTool> $tools
     * @param list<DelegationScope> $scopes the application's declared scopes (AgentDelegations::scopes())
     * @param string $resourceMetadata the RFC 9728 metadata URL, for WWW-Authenticate
     * @param list<string> $origins allowed Origin values; a request with another Origin is refused (403)
     */
    public function __construct(
        iterable $tools,
        array $scopes,
        private readonly string $resourceMetadata,
        private readonly ?AuditWriter $audit = null,
        private readonly array $origins = [],
        private readonly string $name = 'silokit',
        private readonly string $version = '0.1.0',
        private readonly ?string $instructions = null,
    ) {
        foreach ($tools as $t) {
            $tool = $t->tool();
            if (!$tool->registrable($scopes)) { // rule mcp.tool-registration: at registration, not at the first call
                throw new \InvalidArgumentException("Tool {$tool->name} can't be registered: never delegable, a public write, or its scope doesn't cover {$tool->action} on {$tool->resourceType}.");
            }
            if (isset($this->tools[$tool->name])) {
                throw new \InvalidArgumentException("Tool {$tool->name} is registered twice.");
            }
            SchemaValidator::supported($tool->inputSchema, $tool->name);
            $this->tools[$tool->name] = $t;
        }
        ksort($this->tools); // deterministic order
    }

    public function handle(McpRequest $request): McpResponse
    {
        if ($request->method !== 'POST') {
            return new McpResponse(405, null, ['Allow' => 'POST']);
        }
        $origin = $request->header('Origin');
        if ($origin !== null && !\in_array($origin, $this->origins, true)) {
            return self::error(403, null, -32600, 'This Origin may not call this server.');
        }
        $message = json_decode($request->body, true);
        if (!\is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0' || !\is_string($message['method'] ?? null)) {
            return self::error(400, null, -32700, 'The body is one JSON-RPC 2.0 message.');
        }
        $id = $message['id'] ?? null;
        if (!\array_key_exists('id', $message)) {
            return new McpResponse(202, null); // a notification: nothing to answer
        }
        $method = $message['method'];
        $params = \is_array($message['params'] ?? null) ? $message['params'] : [];
        $meta = \is_array($params['_meta'] ?? null) ? $params['_meta'] : [];

        // Headers mirror the body (2026-07-28 transport): a missing or different value is HeaderMismatch.
        $version = $request->header('MCP-Protocol-Version');
        if ($version === null || $request->header('Mcp-Method') !== $method || ($meta[self::META . 'protocolVersion'] ?? null) !== $version
            || ($method === 'tools/call' && self::decoded($request->header('Mcp-Name')) !== ($params['name'] ?? null))) {
            return self::error(400, $id, -32020, 'The MCP headers do not match the request.');
        }
        if ($version !== self::PROTOCOL) {
            return self::error(400, $id, -32022, 'Unsupported protocol version.', ['supported' => [self::PROTOCOL], 'requested' => $version]);
        }
        if (!\is_array($meta[self::META . 'clientCapabilities'] ?? null)) {
            return self::error(400, $id, -32602, 'params._meta names the client capabilities.');
        }

        return match ($method) {
            'server/discover' => $this->result($id, ['supportedVersions' => [self::PROTOCOL], 'capabilities' => ['tools' => (object) []]]
                + ($this->instructions === null ? [] : ['instructions' => $this->instructions]) + ['ttlMs' => self::TTL_MS, 'cacheScope' => 'public']),
            'tools/list' => $this->result($id, ['tools' => array_values(array_map(self::describe(...), $this->tools)), 'ttlMs' => self::TTL_MS, 'cacheScope' => 'public']),
            'tools/call' => $this->call($request, $id, $params),
            default => self::error(404, $id, -32601, "Method not found: {$method}."),
        };
    }

    /** @param array<string, mixed> $params */
    private function call(McpRequest $request, mixed $id, array $params): McpResponse
    {
        $name = \is_string($params['name'] ?? null) ? $params['name'] : '';
        $entry = $this->tools[$name] ?? null;
        if ($entry === null) {
            return self::error(200, $id, -32602, "Unknown tool: {$name}.");
        }
        $tool = $entry->tool();
        $context = $request->context;
        if ($tool->scope !== null) {
            if ($context === null || $context->security->initiatedVia !== InitiatedVia::Agent || $context->delegation === null) {
                return new McpResponse(401, ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32001, 'message' => 'This tool needs an agent token.']],
                    ['WWW-Authenticate' => \sprintf('Bearer resource_metadata="%s", scope="%s"', $this->resourceMetadata, $tool->scope)]);
            }
            if (!\in_array($tool->scope, $context->delegation->scopes, true)) {
                return new McpResponse(403, ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32001, 'message' => "The person has not allowed {$tool->scope}."]],
                    ['WWW-Authenticate' => \sprintf('Bearer error="insufficient_scope", scope="%s", resource_metadata="%s"', $tool->scope, $this->resourceMetadata)]);
            }
        }
        $arguments = $params['arguments'] ?? [];
        if (!\is_array($arguments)) {
            return $this->toolError($id, ErrorCode::ValidationFailed->value, 'arguments is an object.');
        }
        if (($why = SchemaValidator::check($tool->inputSchema, $arguments)) !== null) {
            return $this->toolError($id, ErrorCode::ValidationFailed->value, $why);
        }
        try {
            $key = $tool->effect === ToolEffect::Write ? IdempotencyKey::of(\is_string($arguments['request_id'] ?? null) ? $arguments['request_id'] : null) : null;
            $out = $entry->call($context, $arguments, $key);
        } catch (SiloKitException $e) {
            $this->record($context, $tool->action, $tool->resourceType, $name, $arguments, $e->errorCode === ErrorCode::PolicyDenied || $e->errorCode === ErrorCode::ScopeNotGranted
                ? AuditResult::Denied : AuditResult::Failed, $e->errorCode->value);

            return $this->toolError($id, $e->errorCode->value, $e->getMessage());
        } catch (ToolRefused $e) {
            $this->record($context, $tool->action, $tool->resourceType, $name, $arguments, AuditResult::Failed, $e->refusal);

            return $this->toolError($id, $e->refusal, $e->getMessage());
        } catch (\Throwable) {
            $this->record($context, $tool->action, $tool->resourceType, $name, $arguments, AuditResult::Failed, ErrorCode::InternalError->value);

            return $this->toolError($id, ErrorCode::InternalError->value, 'Something went wrong. Try again later.');
        }
        $this->record($context, $tool->action, $tool->resourceType, $name, $arguments, AuditResult::Success, null);

        return $this->result($id, ['content' => [['type' => 'text', 'text' => json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]],
            'structuredContent' => (object) $out, 'isError' => false]);
    }

    /** @param array<string, mixed> $arguments */
    private function record(?\SiloKit\Contracts\Context\SiloContext $context, string $action, string $resourceType, string $tool, array $arguments,
        AuditResult $result, ?string $reason): void
    {
        if ($context === null || $this->audit === null) {
            return; // a public read has no Silo context to audit in
        }
        try {
            $this->audit->record($context, $action, $resourceType, null, $result, $reason ?? "mcp:{$tool}", after: ['mcp_tool' => $tool, 'arguments' => $arguments]);
        } catch (\Throwable) {
            // The application's own services audit what they change; this record of the call never turns an answer into another.
        }
    }

    /** @return array<string, mixed> an MCP Tool */
    private static function describe(McpTool $t): array
    {
        $tool = $t->tool();

        return ['name' => $tool->name, 'title' => $tool->title, 'description' => $tool->description, 'inputSchema' => $tool->inputSchema,
            'outputSchema' => $tool->outputSchema, 'annotations' => ['readOnlyHint' => $tool->effect === ToolEffect::Read, 'idempotentHint' => true,
                'destructiveHint' => false], '_meta' => ['io.silokit/scope' => $tool->scope]];
    }

    private function toolError(mixed $id, string $code, string $message): McpResponse
    {
        return $this->result($id, ['content' => [['type' => 'text', 'text' => "{$code}: {$message}"]],
            'structuredContent' => ['error' => ['code' => $code, 'message' => $message]], 'isError' => true]);
    }

    /** @param array<string, mixed> $result */
    private function result(mixed $id, array $result): McpResponse
    {
        return new McpResponse(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['resultType' => 'complete'] + $result
            + ['_meta' => [self::META . 'serverInfo' => ['name' => $this->name, 'version' => $this->version]]]], ['Cache-Control' => 'no-store']);
    }

    /** @param array<string, mixed>|null $data */
    private static function error(int $status, mixed $id, int $code, string $message, ?array $data = null): McpResponse
    {
        return new McpResponse($status, ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message] + ($data === null ? [] : ['data' => $data])]);
    }

    /** `=?base64?…?=` header values are decoded before they are compared with the body. */
    private static function decoded(?string $value): ?string
    {
        if ($value !== null && preg_match('/^=\?base64\?([A-Za-z0-9+\/=]*)\?=$/D', $value, $m) === 1) {
            $decoded = base64_decode($m[1], true);

            return $decoded === false ? null : $decoded;
        }

        return $value;
    }
}
