<?php

declare(strict_types=1);

namespace Webrium\Mcp;

use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use Mcp\Server\Server;
use Mcp\Server\Session\FileSessionLock;
use Mcp\Server\Session\FileSessionStore;
use Mcp\Server\Session\SessionLockInterface;
use Mcp\Server\Session\SessionStoreInterface;
use Mcp\Server\Transport\Http\Middleware\AuthorizationMiddleware;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\Http\Middleware\ProtectedResourceMetadataMiddleware;
use Mcp\Server\Transport\Http\OAuth\AuthorizationTokenValidatorInterface;
use Mcp\Server\Transport\Http\OAuth\ProtectedResourceMetadata;
use Mcp\Server\Transport\Http\OAuth\ScopePolicy;
use Mcp\Server\Transport\StdioTransport;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Webrium\Mcp\Exception\ConfigurationException;
use Webrium\Mcp\Handler\AllowedToolsHandler;
use Webrium\Mcp\Http\ResponseEmitter;
use Webrium\Mcp\Http\ServerRequestFactory;

/**
 * A Model Context Protocol server for Webrium applications.
 *
 * Wraps the official PHP MCP SDK ({@see Builder}) with a fluent configuration
 * API and serves it over Streamable HTTP (from a Webrium route) or stdio (from
 * the console). Configuration is collected until the server is first used;
 * after that it is locked and further changes throw a {@see ConfigurationException}.
 *
 * ```php
 * $mcp = McpServer::create('My App', '1.0.0')
 *     ->discover(app_path('Mcp'))
 *     ->withSessions(storage_path('mcp/sessions'))
 *     ->allowHosts('example.com');
 * ```
 */
final class McpServer
{
    /**
     * Hosts allowed by default, matching the SDK's DNS rebinding protection defaults.
     */
    public const DEFAULT_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    private readonly Builder $builder;

    private readonly Psr17Factory $httpFactory;

    private ?string $description = null;

    private ?string $websiteUrl = null;

    private ?string $title = null;

    /** @var list<string> */
    private array $allowedHosts = self::DEFAULT_HOSTS;

    /** @var list<string> */
    private array $allowedOrigins = [];

    private LoggerInterface $logger;

    private int $maxBodyBytes = StreamableHttpTransport::DEFAULT_MAX_BODY_BYTES;

    private ?AuthorizationTokenValidatorInterface $tokenValidator = null;

    private ?ProtectedResourceMetadata $resourceMetadata = null;

    private ?ScopePolicy $scopePolicy = null;

    /** Page size of the filtered tool list, null when every tool is listed */
    private ?int $allowedToolsPageSize = null;

    private bool $sessions = false;

    private ?Server $server = null;

    private function __construct(
        private readonly string $name,
        private readonly string $version,
    ) {
        if (trim($name) === '') {
            throw new ConfigurationException('The MCP server name must not be empty.');
        }

        if (trim($version) === '') {
            throw new ConfigurationException('The MCP server version must not be empty.');
        }

        $this->builder = Server::builder();
        $this->httpFactory = new Psr17Factory();
        $this->logger = new NullLogger();
    }

    /**
     * Create a new server with the identity it reports to clients.
     *
     * @param string $name    Machine-readable server name
     * @param string $version Server version, e.g. "1.0.0"
     */
    public static function create(string $name, string $version = '1.0.0'): self
    {
        return new self($name, $version);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    // -------------------------------------------------------------------------
    // Identity
    // -------------------------------------------------------------------------

    /**
     * Set a human-readable title shown by clients instead of the name.
     */
    public function title(string $title): self
    {
        $this->assertNotBuilt();
        $this->title = $title;

        return $this;
    }

    /**
     * Set a short description of what the server offers.
     */
    public function description(string $description): self
    {
        $this->assertNotBuilt();
        $this->description = $description;

        return $this;
    }

    /**
     * Set the URL of the website behind the server.
     */
    public function website(string $url): self
    {
        $this->assertNotBuilt();
        $this->websiteUrl = $url;

        return $this;
    }

    /**
     * Set instructions sent to the client on initialization, describing how
     * the model should use this server's tools.
     */
    public function instructions(string $instructions): self
    {
        $this->assertNotBuilt();
        $this->builder->setInstructions($instructions);

        return $this;
    }

    // -------------------------------------------------------------------------
    // Capabilities
    // -------------------------------------------------------------------------

    /**
     * Discover tools, resources and prompts declared with the SDK attributes
     * (#[McpTool], #[McpResource], #[McpResourceTemplate], #[McpPrompt]).
     *
     * @param string       $basePath    Directory the scan directories are relative to
     * @param list<string> $scanDirs    Directories to scan, relative to $basePath
     * @param list<string> $excludeDirs Directory names to skip
     *
     * To cache discovery results, call setDiscovery() with a PSR-6 or PSR-16
     * cache through {@see self::configure()} instead.
     */
    public function discover(string $basePath, array $scanDirs = ['.'], array $excludeDirs = []): self
    {
        $this->assertNotBuilt();

        if (!is_dir($basePath)) {
            throw new ConfigurationException(sprintf('The discovery directory "%s" does not exist.', $basePath));
        }

        $this->builder->setDiscovery($basePath, $scanDirs, $excludeDirs);

        return $this;
    }

    /**
     * Register a tool. Without an explicit input schema, the schema is derived
     * from the handler's parameter types and doc block.
     *
     * @param \Closure|array{0: class-string|object, 1: string}|class-string $handler
     * @param array<string, mixed>|null $inputSchema
     */
    public function tool(
        \Closure|array|string $handler,
        ?string $name = null,
        ?string $description = null,
        ?ToolAnnotations $annotations = null,
        ?array $inputSchema = null,
        ?string $title = null,
    ): self {
        $this->assertNotBuilt();
        $this->builder->addTool(
            handler: $handler,
            name: $name,
            title: $title,
            description: $description,
            annotations: $annotations,
            inputSchema: $inputSchema,
        );

        return $this;
    }

    /**
     * Register a static resource identified by a URI.
     *
     * @param \Closure|array{0: class-string|object, 1: string}|class-string $handler
     */
    public function resource(
        \Closure|array|string $handler,
        string $uri,
        ?string $name = null,
        ?string $description = null,
        ?string $mimeType = null,
        ?string $title = null,
    ): self {
        $this->assertNotBuilt();
        $this->builder->addResource(
            handler: $handler,
            uri: $uri,
            name: $name,
            title: $title,
            description: $description,
            mimeType: $mimeType,
        );

        return $this;
    }

    /**
     * Register a resource template, e.g. "bots://{id}/settings".
     *
     * @param \Closure|array{0: class-string|object, 1: string}|class-string $handler
     */
    public function resourceTemplate(
        \Closure|array|string $handler,
        string $uriTemplate,
        ?string $name = null,
        ?string $description = null,
        ?string $mimeType = null,
        ?string $title = null,
    ): self {
        $this->assertNotBuilt();
        $this->builder->addResourceTemplate(
            handler: $handler,
            uriTemplate: $uriTemplate,
            name: $name,
            title: $title,
            description: $description,
            mimeType: $mimeType,
        );

        return $this;
    }

    /**
     * Register a prompt template.
     *
     * @param \Closure|array{0: class-string|object, 1: string}|class-string $handler
     */
    public function prompt(
        \Closure|array|string $handler,
        ?string $name = null,
        ?string $description = null,
        ?string $title = null,
    ): self {
        $this->assertNotBuilt();
        $this->builder->addPrompt(
            handler: $handler,
            name: $name,
            title: $title,
            description: $description,
        );

        return $this;
    }

    /**
     * Configure the underlying SDK builder directly, for options this class
     * does not wrap (pagination, extensions, custom handlers, ...).
     *
     * @param callable(Builder): mixed $callback
     */
    public function configure(callable $callback): self
    {
        $this->assertNotBuilt();
        $callback($this->builder);

        return $this;
    }

    // -------------------------------------------------------------------------
    // Runtime
    // -------------------------------------------------------------------------

    /**
     * Keep per-client sessions between HTTP requests.
     *
     * Without sessions, the server still answers tool calls, but features that
     * need state across requests (subscriptions, server-to-client requests)
     * are unavailable. Pass a directory to store sessions in files, or a custom
     * store (e.g. Psr16SessionStore) for multi-server deployments.
     *
     * @param string|SessionStoreInterface $store Session directory or a store instance
     * @param int                          $ttl   Session lifetime in seconds (file store only)
     * @param SessionLockInterface|null    $lock  Lock serializing a session's concurrent requests;
     *                                            defaults to a file lock for a directory store
     */
    public function withSessions(
        string|SessionStoreInterface $store,
        int $ttl = 3600,
        ?SessionLockInterface $lock = null,
    ): self {
        $this->assertNotBuilt();

        if (is_string($store)) {
            if (trim($store) === '') {
                throw new ConfigurationException('The session directory must not be empty.');
            }

            if ($ttl < 1) {
                throw new ConfigurationException('The session TTL must be at least one second.');
            }

            $directory = rtrim($store, '/\\');
            $lock ??= new FileSessionLock($directory . DIRECTORY_SEPARATOR . 'locks', logger: $this->logger);
            $store = new FileSessionStore($directory, $ttl, logger: $this->logger);
        }

        $this->builder->setSession($store);

        if ($lock !== null) {
            $this->builder->setSessionLock($lock);
        }

        $this->sessions = true;

        return $this;
    }

    /**
     * Require a bearer token on every HTTP request (OAuth 2.1 resource server).
     *
     * Protected resource metadata (RFC 9728) is served at
     * /.well-known/oauth-protected-resource followed by the resource path,
     * and the resource's host is added to the allowed hosts.
     *
     * @param AuthorizationTokenValidatorInterface $validator            Validates the bearer token
     * @param string                               $resource             Canonical URL of the MCP endpoint, e.g. https://example.com/mcp
     * @param list<string>                         $authorizationServers Issuers that grant tokens; defaults to the resource's origin
     * @param list<string>|null                    $scopes               Scopes advertised to clients
     * @param ScopePolicy|null                     $scopePolicy          Scopes required per request, enforced before handlers run
     */
    public function withAuthorization(
        AuthorizationTokenValidatorInterface $validator,
        string $resource,
        array $authorizationServers = [],
        ?array $scopes = null,
        ?ScopePolicy $scopePolicy = null,
        ?string $resourceName = null,
        ?string $documentation = null,
    ): self {
        $this->assertNotBuilt();

        $host = parse_url($resource, PHP_URL_HOST);
        $scheme = parse_url($resource, PHP_URL_SCHEME);

        if (!is_string($host) || $host === '' || !is_string($scheme)) {
            throw new ConfigurationException(sprintf('The resource "%s" must be an absolute URL.', $resource));
        }

        if ($authorizationServers === []) {
            $port = parse_url($resource, PHP_URL_PORT);
            $authorizationServers = [$scheme . '://' . $host . (is_int($port) ? ':' . $port : '')];
        }

        try {
            $this->resourceMetadata = new ProtectedResourceMetadata(
                $resource,
                $authorizationServers,
                $scopes,
                $resourceName,
                $documentation,
            );
        } catch (\InvalidArgumentException $e) {
            throw new ConfigurationException($e->getMessage(), 0, $e);
        }

        $this->tokenValidator = $validator;
        $this->scopePolicy = $scopePolicy;
        $this->addHosts([$host]);

        return $this;
    }

    /**
     * List only the tools the access token may call, according to the scope
     * policy passed to {@see self::withAuthorization()}.
     *
     * Without this, every tool is listed and a call without the required scope
     * is refused. Such calls are refused either way: this changes what a client
     * sees, not what it may do.
     *
     * @param int $pageSize Tools per page; replaces the SDK's pagination limit for the tool list
     */
    public function hideForbiddenTools(int $pageSize = 50): self
    {
        $this->assertNotBuilt();

        if ($pageSize < 1) {
            throw new ConfigurationException('The page size must be at least one.');
        }

        $this->allowedToolsPageSize = $pageSize;

        return $this;
    }

    /**
     * Allow requests whose Host header matches one of these hostnames
     * (without port). Localhost is always allowed. Use "*" to allow any host.
     *
     * The HTTP endpoint rejects other hosts with 403, which protects local
     * servers against DNS rebinding attacks.
     */
    public function allowHosts(string ...$hosts): self
    {
        $this->assertNotBuilt();
        $this->addHosts($hosts);

        return $this;
    }

    /**
     * Allow cross-origin (browser) requests from these origins,
     * e.g. "https://app.example.com". Use "*" to allow any origin.
     */
    public function allowOrigins(string ...$origins): self
    {
        $this->assertNotBuilt();

        foreach ($origins as $origin) {
            $origin = rtrim(trim($origin), '/');

            if ($origin !== '' && !in_array($origin, $this->allowedOrigins, true)) {
                $this->allowedOrigins[] = $origin;
            }
        }

        return $this;
    }

    /**
     * Limit the size of a request body in bytes (default 4 MiB).
     */
    public function maxBodySize(int $bytes): self
    {
        $this->assertNotBuilt();

        if ($bytes < 1) {
            throw new ConfigurationException('The maximum body size must be at least one byte.');
        }

        $this->maxBodyBytes = $bytes;

        return $this;
    }

    /**
     * Log server activity to a PSR-3 logger. On stdio, the logger must not
     * write to STDOUT, which carries the protocol.
     */
    public function withLogger(LoggerInterface $logger): self
    {
        $this->assertNotBuilt();
        $this->logger = $logger;
        $this->builder->setLogger($logger);

        return $this;
    }

    /**
     * Resolve class-based handlers (e.g. [BotTools::class, 'create']) from a
     * PSR-11 container instead of instantiating them directly.
     */
    public function withContainer(ContainerInterface $container): self
    {
        $this->assertNotBuilt();
        $this->builder->setContainer($container);

        return $this;
    }

    // -------------------------------------------------------------------------
    // Introspection
    // -------------------------------------------------------------------------

    /**
     * @return list<string>
     */
    public function getAllowedHosts(): array
    {
        return $this->allowedHosts;
    }

    /**
     * @return list<string>
     */
    public function getAllowedOrigins(): array
    {
        return $this->allowedOrigins;
    }

    public function hasSessions(): bool
    {
        return $this->sessions;
    }

    public function requiresAuthorization(): bool
    {
        return $this->tokenValidator !== null;
    }

    public function getResourceMetadata(): ?ProtectedResourceMetadata
    {
        return $this->resourceMetadata;
    }

    // -------------------------------------------------------------------------
    // Serving
    // -------------------------------------------------------------------------

    /**
     * Build (once) and return the underlying SDK server. Locks the configuration.
     */
    public function server(): Server
    {
        if ($this->server !== null) {
            return $this->server;
        }

        $this->builder->setServerInfo(
            $this->name,
            $this->version,
            $this->description,
            websiteUrl: $this->websiteUrl,
            title: $this->title,
        );

        if ($this->allowedToolsPageSize !== null) {
            if ($this->scopePolicy === null) {
                throw new ConfigurationException('hideForbiddenTools() needs a scope policy; pass one to withAuthorization().');
            }

            $handler = new AllowedToolsHandler($this->scopePolicy, $this->allowedToolsPageSize);
            $this->builder->addRequestHandler($handler)->addLoader($handler)->setLazyLoading(false);
        }

        return $this->server = $this->builder->build();
    }

    /**
     * Handle one Streamable HTTP request and return the response.
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $transport = new StreamableHttpTransport(
            $request,
            $this->httpFactory,
            $this->httpFactory,
            $this->logger,
            $this->middleware(),
            $this->maxBodyBytes,
        );

        return $this->server()->run($transport);
    }

    /**
     * Handle the current PHP request (from the superglobals) and return the response.
     */
    public function handleGlobals(): ResponseInterface
    {
        return $this->handle(ServerRequestFactory::fromGlobals());
    }

    /**
     * Handle the current PHP request and send the response to the client.
     */
    public function respond(?ResponseEmitter $emitter = null): void
    {
        ($emitter ?? new ResponseEmitter())->emit($this->handleGlobals());
    }

    /**
     * Serve the protocol over stdio until the input closes, for clients that
     * launch the server as a local process. Returns the process exit code.
     *
     * @param resource $input
     * @param resource $output
     */
    public function serveStdio($input = STDIN, $output = STDOUT): int
    {
        return $this->server()->run(new StdioTransport($input, $output, $this->logger));
    }

    /**
     * The PSR-15 middleware stack wrapped around the HTTP transport, outermost first.
     *
     * @return list<MiddlewareInterface>
     */
    public function middleware(): array
    {
        $middleware = [
            new CorsMiddleware($this->allowedOrigins),
            new DnsRebindingProtectionMiddleware(
                $this->allowedHosts,
                $this->allowedOrigins,
                $this->httpFactory,
                $this->httpFactory,
            ),
        ];

        if ($this->tokenValidator !== null && $this->resourceMetadata !== null) {
            $middleware[] = new ProtectedResourceMetadataMiddleware(
                $this->resourceMetadata,
                $this->httpFactory,
                $this->httpFactory,
            );
            $middleware[] = new AuthorizationMiddleware(
                $this->tokenValidator,
                $this->resourceMetadata,
                $this->scopePolicy,
                $this->httpFactory,
                $this->httpFactory,
                $this->maxBodyBytes,
                $this->logger,
            );
        }

        return $middleware;
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    /**
     * @param iterable<string> $hosts
     */
    private function addHosts(iterable $hosts): void
    {
        foreach ($hosts as $host) {
            $host = strtolower(trim($host));

            if ($host !== '' && !in_array($host, $this->allowedHosts, true)) {
                $this->allowedHosts[] = $host;
            }
        }
    }

    private function assertNotBuilt(): void
    {
        if ($this->server !== null) {
            throw new ConfigurationException('The MCP server is already built; configure it before serving requests.');
        }
    }
}
