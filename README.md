# Webrium MCP

[![Tests](https://github.com/webrium/mcp/actions/workflows/tests.yml/badge.svg)](https://github.com/webrium/mcp/actions/workflows/tests.yml)

Expose your [Webrium](https://github.com/webrium/core) application to AI assistants through the
[Model Context Protocol](https://modelcontextprotocol.io) (MCP).

This package connects the official [PHP MCP SDK](https://github.com/modelcontextprotocol/php-sdk)
to Webrium. The SDK implements the protocol. This package adds what a Webrium application needs on
top of it:

- A fluent `McpServer` configuration API.
- A `McpRoute` helper that serves the endpoint from Webrium's router.
- PSR-7 request creation and response emitting, with Server-Sent Events streaming.
- Bearer-token authorization using Webrium's `Jwt` or your own API keys.
- File-based sessions that work on shared hosting.
- Console commands to scaffold, inspect and serve the server.

## Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Quick start](#quick-start)
- [Defining tools, resources and prompts](#defining-tools-resources-and-prompts)
- [Serving over HTTP](#serving-over-http)
- [Authorization](#authorization)
- [Serving over stdio](#serving-over-stdio)
- [Console commands](#console-commands)
- [Connecting a client](#connecting-a-client)
- [Testing your tools](#testing-your-tools)
- [Security checklist](#security-checklist)
- [Versioning](#versioning)

## Requirements

- PHP 8.2 or newer
- `webrium/core` 5.2 or newer
- `webrium/console`, for the console commands only (`composer require webrium/console`)

## Installation

```bash
composer require webrium/mcp
```

## Quick start

**1. Create the server definition** in `app/Mcp/server.php`, together with the `app/Mcp/Tools` directory:

```bash
php webrium mcp:install --name="My App" --host=example.com
```

The tool classes must be autoloadable: with the default settings they live in the `App\Mcp\Tools`
namespace, so `app/` needs to be mapped to `App\` in your Composer autoload.

**2. Create a tool:**

```bash
php webrium make:mcp-tool CreateBot
```

```php
// app/Mcp/Tools/CreateBot.php
namespace App\Mcp\Tools;

use Mcp\Server\Capability\Attribute\McpTool;

final class CreateBot
{
    /**
     * Create a new bot for the current user.
     *
     * @param string $name     Display name of the bot
     * @param string $language Language code, e.g. "en"
     */
    #[McpTool(name: 'create_bot')]
    public function handle(string $name, string $language = 'en'): array
    {
        $bot = BotService::create($name, $language);

        return ['id' => $bot->id, 'name' => $bot->name];
    }
}
```

**3. Register the endpoint** in your routes:

```php
use Webrium\Mcp\McpRoute;

McpRoute::register('/mcp', fn () => require app_path('Mcp/server.php'));
```

**4. Check what the server offers:**

```bash
php webrium mcp:list
```

Your application now serves MCP at `https://example.com/mcp`.

## Defining tools, resources and prompts

### With attributes

Classes in the discovered directories are scanned for the SDK attributes:

| Attribute | Purpose |
|-----------|---------|
| `#[McpTool]` | An action the model can call |
| `#[McpResource(uri: 'app://config')]` | Read-only data with a fixed URI |
| `#[McpResourceTemplate(uriTemplate: 'bots://{id}')]` | Read-only data addressed by parameters |
| `#[McpPrompt]` | A reusable prompt template |

The tool description comes from the method's doc block. The input schema comes from the parameter
types and their `@param` descriptions, so write both with the model in mind.

```php
$server->discover(app_path('Mcp'), ['Tools', 'Resources']);
```

### Manually

```php
$server
    ->tool(fn (int $a, int $b): int => $a + $b, 'add', 'Add two integers')
    ->tool([BotTools::class, 'delete'], 'delete_bot', 'Delete a bot',
        annotations: new ToolAnnotations(destructiveHint: true))
    ->resource(fn (): string => file_get_contents(resource_path('terms.md')), 'app://terms', 'terms', 'Terms of service', 'text/markdown')
    ->resourceTemplate(fn (string $id): array => Bot::find($id)->toArray(), 'bots://{id}', 'bot', 'A bot by id')
    ->prompt(fn (string $topic): array => [['role' => 'user', 'content' => "Explain $topic"]], 'explain');
```

For options this class does not wrap, use the SDK builder directly:

```php
$server->configure(fn (\Mcp\Server\Builder $builder) => $builder->setPaginationLimit(100));
```

### Return values and errors

- **Strings and numbers** are returned as text.
- **Arrays and objects** are returned both as JSON text and as `structuredContent`.
- **`ToolCallException`:** throw `Mcp\Server\Exception\ToolCallException` to report a failure the
  model should see, for example "Bot limit reached". Its message is sent to the client.
- **Any other exception** is hidden behind a generic error, so internal details do not leak.

### Who is calling?

Type-hint `Mcp\Server\RequestContext` to receive the request context. With authorization enabled,
it holds the validated access token:

```php
#[McpTool(name: 'list_bots')]
public function handle(RequestContext $context): array
{
    $userId = (int) $context->getAccessToken()?->getSubject();

    return BotService::listFor($userId);
}
```

## Serving over HTTP

`McpRoute::register()` serves the endpoint for every HTTP method it needs: `POST`, `GET`, `DELETE`
and the `OPTIONS` preflight. Pass a closure, as in the quick start, to build the server only when the
endpoint is requested. Other pages then do not pay for tool discovery.

Without the router, call the server yourself:

```php
$server->respond();                         // handle the current request and send the response
$response = $server->handle($psrRequest);   // or work with PSR-7 objects directly
```

### Allowed hosts and origins

The endpoint rejects requests whose `Host` header is not allowed, which protects against DNS
rebinding. Localhost is always allowed. Add the hostnames you serve the endpoint under:

```php
$server->allowHosts('example.com', 'www.example.com');
```

Browser clients also need their origin allowed. CORS headers are then added for it:

```php
$server->allowOrigins('https://app.example.com');
```

If your application already handles CORS preflight requests globally, for example with
`App::enableCors()`, make sure it does not answer `OPTIONS /mcp` with conflicting headers.

### Sessions

Without sessions, every request is handled on its own. That is enough for listing and calling tools.
Sessions keep per-client state between requests, which features such as resource subscriptions and
server-to-client requests need:

```php
$server->withSessions(storage_path('mcp/sessions'));          // files, with a per-session lock
$server->withSessions(new Psr16SessionStore($cache));         // shared store for several servers
```

### Shared hosting (cPanel)

The HTTP transport handles each request on its own, so a regular PHP-FPM or CGI setup works. No
long-running process or extra port is needed. Things to check on shared hosting:

- **`Authorization` header:** some Apache setups strip it. Add this rule to `.htaccess`:
  ```apache
  RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
  ```
  The request factory also reads `REDIRECT_HTTP_AUTHORIZATION`.
- **Streamed responses:** a streamed (SSE) response is flushed chunk by chunk and sends
  `X-Accel-Buffering: no`. Some hosts still buffer output or stop long requests. Keep tools fast.
- **Session directory:** the session directory must be writable.

## Authorization

Pass a token validator and the public URL of the endpoint:

```php
use Webrium\Mcp\Auth\JwtTokenValidator;

$server->withAuthorization(
    JwtTokenValidator::fromSecret(env('MCP_JWT_SECRET'), issuer: 'https://example.com'),
    'https://example.com/mcp',
    scopes: ['bots:read', 'bots:write'],
);
```

With authorization enabled:

- Every request must carry `Authorization: Bearer <token>`.
- A missing or invalid token is answered with `401` and a `WWW-Authenticate` challenge.
- The OAuth protected resource metadata (RFC 9728) is served at
  `/.well-known/oauth-protected-resource/mcp`. `McpRoute::register()` registers that route as well.
  Register the endpoint outside route groups that add a prefix, because the metadata path must start
  at the domain root.
- MCP sessions are bound to the token's principal (`iss`, `client_id`, `sub`). One user cannot reuse
  another user's session.

### Tokens signed by your application

`JwtTokenValidator` verifies tokens signed with `Webrium\Jwt` (HS256, HS384 or HS512) and checks
these claims:

- **Signature and time claims:** the signature, `exp`, `nbf` and `iat`.
- **Issuer and audience:** the optional `iss` and `aud`.
- **Scopes:** read from the `scope` claim, as a space-separated string or a list.

The `verify` callback runs last, which is the place to reject revoked tokens:

```php
JwtTokenValidator::fromSecret(
    $secret,
    verify: fn (array $claims): bool => ApiKey::isActive($claims['jti'] ?? ''),
    requireExpiration: false,   // allow long-lived keys the user created on purpose
);
```

### Opaque API keys

Look the key up yourself and return its claims. Return `null` to reject it:

```php
use Webrium\Mcp\Auth\CallbackTokenValidator;

new CallbackTokenValidator(function (string $token): ?array {
    $key = ApiKey::where('hash', hash('sha256', $token))->where('revoked', false)->first();

    return $key ? ['sub' => (string) $key->user_id, 'scope' => $key->scopes] : null;
});
```

### Required scopes

Enforce scopes per method or per tool before any handler runs. A token without them gets
`403 insufficient_scope`:

```php
use Mcp\Server\Transport\Http\OAuth\ScopePolicy;

$server->withAuthorization($validator, 'https://example.com/mcp', scopePolicy: new ScopePolicy(
    default: ['bots:read'],
    tools: ['create_bot' => ['bots:write'], 'delete_bot' => ['bots:write']],
));
```

### Hiding tools a token may not call

By default, `tools/list` shows every tool to every valid token, and a call without the required scope is
refused. The assistant can then tell the user that a tool exists but the token does not allow it. To show
each token only the tools it may call, add `hideForbiddenTools()`:

```php
$server
    ->withAuthorization($validator, 'https://example.com/mcp', scopePolicy: $policy)
    ->hideForbiddenTools();
```

- The list follows the same scope policy that guards the calls, including implied scopes. The policy is
  required.
- A tool without a scope in the policy can be called by every valid token, so it is always listed.
- Only the list changes. Calls are checked with or without this option, and a caller who guesses the name of
  a hidden tool still gets `403 insufficient_scope`, which shows that the tool exists.
- Resources and prompts are not filtered.
- The filtered list has its own page size, 50 by default: `hideForbiddenTools(pageSize: 100)`.
- If you set a `CachePolicy` on the SDK builder, keep `tools/list` private, because the answer now depends on
  the token.
- stdio and the `Inspector` have no token and list every tool.

### External OAuth authorization servers

If the tokens come from an OAuth or OpenID Connect provider, use the SDK's validator. It fetches the
provider's JWKS and caches it in a PSR-6 cache:

```php
use Mcp\Server\Transport\Http\OAuth\JwtTokenValidator as OAuthJwtValidator;

$server->withAuthorization(
    OAuthJwtValidator::fromIssuer(
        issuer: 'https://auth.example.com',
        audience: 'https://example.com/mcp',
        cache: $psr6Cache,
    ),
    'https://example.com/mcp',
    authorizationServers: ['https://auth.example.com'],
);
```

## Serving over stdio

Desktop clients can launch the server as a local process. STDOUT then carries the protocol, so a
logger passed to `withLogger()` must write somewhere else, for example a file or STDERR.

```bash
php webrium mcp:serve
```

```json
{
  "mcpServers": {
    "my-app": {
      "command": "php",
      "args": ["/path/to/project/webrium", "mcp:serve"]
    }
  }
}
```

## Console commands

The package announces its commands in `composer.json` (`extra.webrium.commands`), so they are
available in `php webrium` right after `composer require`. This needs a `webrium/console` version
with package command discovery. If `php webrium list` does not show the commands, update the
`webrium` script in your project from `webrium/console`, or register them by hand:

```php
foreach (\Webrium\Mcp\Console\Commands::commands() as $command) {
    $application->add($command);
}
```

| Command | Description |
|---------|-------------|
| `mcp:install [--name=] [--host=]...` | Create `app/Mcp/server.php` and `app/Mcp/Tools` |
| `make:mcp-tool CreateBot [--tool=] [--path=] [--namespace=]` | Create a tool class |
| `mcp:list [--json]` | List tools, resources, resource templates and prompts |
| `mcp:serve` | Serve the server over stdio |

Every command except `make:mcp-tool` accepts `--server=path/to/server.php`. That file returns an
`McpServer`, or a closure returning one.

## Connecting a client

Claude Code, over HTTP with an API key:

```bash
claude mcp add --transport http my-app https://example.com/mcp --header "Authorization: Bearer <token>"
```

Any MCP client that supports Streamable HTTP works the same way.

## Testing your tools

`Inspector` talks to a server in-process, without HTTP or authorization:

```php
use Webrium\Mcp\Inspector;

$inspector = new Inspector(require app_path('Mcp/server.php'));

$tools  = $inspector->tools();                                   // definitions with input schemas
$result = $inspector->callTool('create_bot', ['name' => 'Helper']);
$result['content'][0]['text'];
```

## Security checklist

- **Authorization:** enable it for any endpoint that is not strictly local. Tools act with the
  caller's permissions.
- **Scope:** give each tool the smallest useful scope, and require write scopes for tools that change
  data.
- **Annotations:** mark destructive tools with `ToolAnnotations(destructiveHint: true)`, so clients
  can ask the user before calling them.
- **Hosts:** keep the allowed hosts list explicit instead of using `'*'`.
- **Input:** validate tool input as you would any request input. The model may pass anything the
  schema allows.

## Versioning

The official SDK is still before 1.0, and its minor versions may break compatibility. This package
pins it to a tested minor version (`~0.10.0`) and follows the SDK in its own minor releases.

## License

MIT. See [LICENSE](LICENSE).
