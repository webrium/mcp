# Changelog

All notable changes to `webrium/mcp` are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-12-28

### Added

- `McpServer`: fluent configuration of an MCP server on top of the official PHP SDK (`mcp/sdk` 0.10), with attribute discovery, manual tools, resources, resource templates and prompts, and direct access to the SDK builder.
- Streamable HTTP serving through `McpServer::handle()` and `respond()`, with DNS rebinding protection (allowed hosts), CORS (allowed origins) and a request body size limit.
- `McpRoute::register()` to serve the endpoint, and the OAuth protected resource metadata route when needed, from Webrium's router.
- `ServerRequestFactory`, which builds PSR-7 requests from the superglobals and restores an `Authorization` header stripped by the web server.
- `ResponseEmitter`, which sends PSR-7 responses and streams Server-Sent Events without buffering.
- File sessions with per-session locking via `withSessions()`, or any SDK session store.
- Bearer-token authorization via `withAuthorization()`, with `JwtTokenValidator` (Webrium `Jwt`), `CallbackTokenValidator` (API keys) and SDK scope policies.
- `McpServer::hideForbiddenTools()`: optionally list only the tools the access token may call, based on the scope policy.
- stdio serving via `serveStdio()`.
- `Inspector` to list and call capabilities in-process.
- Console commands: `mcp:install`, `make:mcp-tool`, `mcp:list` and `mcp:serve`, registered automatically by `webrium/console` through `extra.webrium.commands`.
