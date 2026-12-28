<?php

declare(strict_types=1);

namespace Webrium\Mcp\Handler;

use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\ListToolsRequest;
use Mcp\Schema\Result\ListToolsResult;
use Mcp\Schema\Tool;
use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Capability\Registry\Loader\LoaderInterface;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\Exception\InvalidCursorException;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;
use Mcp\Server\Transport\Http\OAuth\ScopePolicy;
use Webrium\Mcp\Exception\ConfigurationException;

/**
 * Answers tools/list with the tools the access token may call.
 *
 * It asks the {@see ScopePolicy} that also guards tools/call, so the list and
 * the enforcement cannot disagree. A request without a token (stdio or the
 * {@see \Webrium\Mcp\Inspector}) is not restricted when calling tools, so it
 * sees all of them.
 *
 * The SDK builder does not expose its registry. It does hand it to every
 * loader, so this class is registered as a loader too, only to receive it.
 *
 * @internal Use {@see \Webrium\Mcp\McpServer::hideForbiddenTools()}.
 *
 * @implements RequestHandlerInterface<ListToolsResult>
 */
final class AllowedToolsHandler implements RequestHandlerInterface, LoaderInterface
{
    private ?RegistryInterface $registry = null;

    public function __construct(
        private readonly ScopePolicy $policy,
        private readonly int $pageSize,
    ) {
    }

    public function load(RegistryInterface $registry): void
    {
        $this->registry = $registry;
    }

    public function supports(Request $request): bool
    {
        return $request instanceof ListToolsRequest;
    }

    /**
     * @return Response<ListToolsResult>
     */
    public function handle(Request $request, SessionInterface $session): Response
    {
        \assert($request instanceof ListToolsRequest);

        if ($this->registry === null) {
            throw new ConfigurationException('The tool registry is not loaded.');
        }

        /** @var array<Tool> $tools */
        $tools = $this->registry->getTools()->references;
        $token = $session->get(AccessToken::class);

        if ($token instanceof AccessToken) {
            $tools = array_filter($tools, fn (Tool $tool): bool => $this->allows($token, $tool->name));
        }

        // Paginated after filtering, so pages stay full and reveal no gaps.
        $offset = $this->offset($request->cursor, count($tools));
        $next = $offset + $this->pageSize;

        return new Response($request->getId(), new ListToolsResult(
            array_slice(array_values($tools), $offset, $this->pageSize),
            $next < count($tools) ? base64_encode((string) $next) : null,
        ));
    }

    private function allows(AccessToken $token, string $tool): bool
    {
        $required = $this->policy->requiredFor(['method' => 'tools/call', 'params' => ['name' => $tool]]);

        return array_diff($required, $this->policy->expand($token->getScopes())) === [];
    }

    private function offset(?string $cursor, int $total): int
    {
        if ($cursor === null) {
            return 0;
        }

        $offset = base64_decode($cursor, true);

        if ($offset === false || !ctype_digit($offset) || (int) $offset > $total) {
            throw new InvalidCursorException($cursor);
        }

        return (int) $offset;
    }
}
