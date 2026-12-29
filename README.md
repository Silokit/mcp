# silokit/mcp: MCP server runtime

> **Status: 0.1.0-dev, not released.** Built for [D73](https://github.com/Silokit/docs/blob/main/decisions.md#d73) MC1–MC6
> (amendment [v12.1.38](https://github.com/Silokit/contracts/blob/main/docs/amendments/v12.1.38-d73-agent-delegation-and-mcp.md)).

An MCP server an application exposes to outside AI agents acting for a person. It serves **tools only**, over
**Streamable HTTP** at MCP revision **2026-07-28**, the one pinned in contracts `compatibility/manifest.yaml`
(`mcp.protocol_revision`). It is stateless: there is no session and no GET stream, and every POST carries its
version in `params._meta`.

## Tools are the application's handlers

Each tool implements `SiloKit\Mcp\McpTool`: a `SiloKit\Contracts\Mcp\Tool` (contracts `mcp/tool`: name, schemas, the
Policy `action` and `resource_type`, the `scope` it needs, `read` or `write`), and `call()`. That calls the same
application services its screens and API call, so Policy decides there, with `initiated_via: agent`.

At registration, `McpServer` refuses (rule `mcp.tool-registration`):
- a tool whose action is never delegable (AG5);
- a write with no scope;
- a scope the application doesn't declare, or one that doesn't cover the tool's action;
- an input schema using a JSON Schema keyword outside the subset `SchemaValidator` checks.

## Each call (MC4, MC5)

- **Public reads** (`scope: null`) answer without a token.
- **Scoped tools** need the agent's context, which the bundle's `Http\AgentAccessPrincipal` builds from an agent token:
  - with no token, or a person's own session, the answer is `401`, with `WWW-Authenticate: Bearer resource_metadata="…", scope="…"`;
  - with a delegation that lacks the scope, it is `403` with `error="insufficient_scope"`, naming the scope.
- **Arguments** are checked against the input schema before the handler runs.
- **Write tools** take a required `request_id`, which the handler receives as an `IdempotencyKey` and passes to the service.
- **Audit:** every call made with a context is recorded with the tool and its arguments (Core's audit redacts never-log fields).
- **Errors:** a SiloKit error becomes a tool result with `isError`, its code and its message, never a trace.

## Use

```php
$server = new McpServer($tools, $agentDelegations->scopes(), 'https://shop.example/.well-known/oauth-protected-resource',
    $auditWriter, ['https://claude.ai'], 'shop', '1.0.0');
$response = $server->handle(new McpRequest($method, $headers, $body, $siloContextOrNull));
```

symfony-bundle mounts it at one endpoint.
