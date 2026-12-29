# Changelog

## Unreleased (0.1.0-dev)

- **`ToolRefused`.** A tool refuses with the application's own code (UPPER_SNAKE_CASE) and message, which become a
  tool result with `isError`, audited as failed with that code. Other throwables stay `INTERNAL_ERROR`. 6/6 unit.

- **The MCP server runtime (D73 MC2–MC5, contracts `dbb00ae`).** `McpServer` serves MCP 2026-07-28 over Streamable
  HTTP: `server/discover`, `tools/list`, `tools/call`. Headers are checked against the body (-32020), the version
  against the pin (-32022), and the Origin against an allow list. Tools are `McpTool` handlers, checked at
  registration (rule `mcp.tool-registration`). A scoped tool needs an agent's delegation that grants its scope (401 or
  403 `insufficient_scope`, with the RFC 9728 metadata URL). Arguments are checked by `SchemaValidator`, a closed
  subset of JSON Schema. A write tool's `request_id` is its `IdempotencyKey`. Calls are audited with the tool and its
  arguments, and errors are tool results with `isError`. 7/7.
