<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

use Closure;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\ServerCapabilities;
use Mcp\Server\Server;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\StatelessHttpTransport;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use Slim\App as SlimApp;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\StreamFactory;
use TeraLab\Api\Auth\AuditLogger;
use TeraLab\Api\Auth\RateLimiter;
use TeraLab\Api\Auth\TokenService;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Http\RequestIp;

final class McpEndpoint
{
    /** @param Closure(): (SlimApp<\DI\Container>|SlimApp<\Psr\Container\ContainerInterface|null>) $kernelFactory */
    public function __construct(
        private readonly Config $config,
        private readonly TokenService $tokens,
        private readonly AuditLogger $audit,
        private readonly RateLimiter $rateLimiter,
        private readonly Closure $kernelFactory,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->dispatch($request, null);
    }

    /**
     * Explicit server-only entry point for the built-in in-process MCP client.
     *
     * The synthetic request never crosses a network socket, so public network
     * transport checks (HTTPS, Host, Origin) do not apply. Token protocol auth,
     * scopes, rate limiting, audit attribution and inner REST RBAC still run
     * exactly as for the public endpoint.
     */
    public function handleInternal(
        ServerRequestInterface $request,
        InternalMcpInvocation $invocation,
    ): ResponseInterface {
        return $this->dispatch($request, $invocation);
    }

    private function dispatch(
        ServerRequestInterface $request,
        ?InternalMcpInvocation $internal,
    ): ResponseInterface {
        $method = strtoupper($request->getMethod());
        $responseFactory = new ResponseFactory();
        $streamFactory = new StreamFactory();

        if ($internal === null && $method === 'OPTIONS') {
            return $this->preflight($request, $responseFactory);
        }

        if ($method !== 'POST') {
            $error = Error::forInvalidRequest(sprintf('The modern lifecycle accepts POST only, got %s.', $method));

            return $responseFactory->createResponse(405)
                ->withHeader('Allow', 'POST, OPTIONS')
                ->withHeader('Content-Type', 'application/json')
                ->withBody($streamFactory->createStream(json_encode($error, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)));
        }

        if ($internal === null) {
            $clientIp = RequestIp::resolve($request->getServerParams(), $this->config->trustedProxies);
            $secure = Config::requestIsHttps($request->getServerParams(), $this->config->trustedProxies);
            if (!$secure && !in_array($clientIp, ['127.0.0.1', '::1'], true)) {
                return $this->reject($responseFactory, $streamFactory, 403, 'MCP requires HTTPS except on loopback development addresses.');
            }

            $originError = $this->checkOrigin($request);
            if ($originError !== null) {
                return $this->reject($responseFactory, $streamFactory, 403, $originError);
            }
            $hostError = $this->checkHost($request);
            if ($hostError !== null) {
                return $this->reject($responseFactory, $streamFactory, 403, $hostError);
            }
        } else {
            $clientIp = $internal->clientIp;
        }

        $authorization = $request->getHeader('Authorization');
        if (count($authorization) !== 1 || preg_match('/^Bearer\s+([^\s]+)\z/i', trim($authorization[0]), $matches) !== 1) {
            $response = $this->reject($responseFactory, $streamFactory, 401, 'A bearer API token is required.');
            return $response->withHeader('WWW-Authenticate', 'Bearer');
        }
        $bearer = trim($matches[1]);
        try {
            $context = $this->tokens->authenticate(
                $bearer,
                $internal !== null && $internal->allowInternalBuiltinCredential,
            );
        } catch (HttpException $exception) {
            $response = $this->reject($responseFactory, $streamFactory, $exception->status, $exception->getMessage());
            return $response->withHeader('WWW-Authenticate', 'Bearer');
        }
        if ($context === null) {
            $response = $this->reject($responseFactory, $streamFactory, 401, 'Invalid or expired API token.');
            return $response->withHeader('WWW-Authenticate', 'Bearer');
        }

        $caller = new McpCaller($context['user'], $context['scopes'], $context['token_id']);
        $requestId = $internal !== null ? $internal->requestId : null;
        if (!is_string($requestId) || $requestId === '') {
            $requestId = $request->getAttribute('request_id');
        }
        $requestId = is_string($requestId) && $requestId !== '' ? $requestId : bin2hex(random_bytes(8));
        $gateway = new InternalRestGateway(
            $this->kernelFactory,
            $bearer,
            $clientIp,
        );
        $mcpContext = new McpContext(
            $this->config,
            $caller,
            $gateway,
            $this->audit,
            $requestId,
            $clientIp,
        );

        $rateKey = 'mcp:' . $caller->userId() . ':' . $caller->tokenId;
        try {
            $this->rateLimiter->reserve(
                $rateKey,
                $clientIp,
                $this->config->mcpRateLimitMax,
                $this->config->mcpRateLimitWindow,
                'Too many MCP requests. Try again later.',
            );
        } catch (HttpException $exception) {
            $mcpContext->auditRateLimit();
            $response = $this->reject($responseFactory, $streamFactory, $exception->status, $exception->getMessage());
            return $response->withHeader('Retry-After', (string) max(1, $this->config->mcpRateLimitWindow));
        }

        $builder = Server::builder()
            ->setServerInfo(
                'TeraLab',
                $this->config->version(),
                description: 'TeraLab remote lab control server',
                title: 'TeraLab',
            )
            ->setLogger(new NullLogger());
        $counts = McpCatalog::configure($builder, $mcpContext);
        $builder->setCapabilities(new ServerCapabilities(
            tools: $counts['tools'] > 0,
            toolsListChanged: false,
            resources: $counts['resources'] > 0,
            resourcesListChanged: false,
            resourcesSubscribe: false,
            prompts: false,
            promptsListChanged: false,
            logging: false,
            completions: false,
        ));
        $protocol = $builder->buildStateless([ProtocolVersion::V2026_07_28]);
        $allowedOrigins = $this->allowedOrigins();
        $middleware = [
            new CorsMiddleware(
                allowedOrigins: $allowedOrigins,
                allowedMethods: ['POST', 'OPTIONS'],
            ),
            new McpTransportPolicyMiddleware(
                $responseFactory,
                $streamFactory,
                $this->config->mcpMaxBodyBytes,
            ),
        ];
        $transport = new StatelessHttpTransport(
            protocol: $protocol,
            responseFactory: $responseFactory,
            streamFactory: $streamFactory,
            logger: new NullLogger(),
            maxBodyBytes: $this->config->mcpMaxBodyBytes,
            middleware: $middleware,
        );

        return $transport->handle($request);
    }

    private function preflight(ServerRequestInterface $request, ResponseFactory $responseFactory): ResponseInterface
    {
        $originError = $this->checkOrigin($request) ?? $this->checkHost($request);
        if ($originError !== null) {
            return $this->reject($responseFactory, new StreamFactory(), 403, $originError);
        }
        $response = $responseFactory->createResponse(204)
            ->withHeader('Allow', 'POST, OPTIONS')
            ->withHeader('Access-Control-Allow-Methods', 'POST, OPTIONS')
            ->withHeader('Access-Control-Allow-Headers', 'Accept, Authorization, Content-Type, MCP-Protocol-Version, Mcp-Method, Mcp-Name, Mcp-Param-*');
        $origin = $request->getHeaderLine('Origin');
        if ($origin !== '') {
            $response = $response
                ->withHeader('Access-Control-Allow-Origin', trim($origin))
                ->withHeader('Vary', 'Origin');
        }

        return $response;
    }

    private function checkHost(ServerRequestInterface $request): ?string
    {
        $host = trim($request->getHeaderLine('Host'));
        if ($host === '') {
            $host = trim($request->getUri()->getHost());
        }
        if ($host === '') {
            // HTTP/1.1 servers require Host; PSR-7 unit requests may omit it.
            return null;
        }
        $lower = strtolower($host);
        if (str_starts_with($lower, '[')) {
            $end = strpos($lower, ']');
            $hostname = $end !== false ? substr($lower, 0, $end + 1) : $lower;
        } else {
            $hostname = preg_replace('/:\d+$/', '', $lower) ?? $lower;
        }
        if (!in_array($hostname, $this->allowedHosts(), true)) {
            return 'The Host is not allowed for MCP requests.';
        }

        return null;
    }

    private function checkOrigin(ServerRequestInterface $request): ?string
    {
        $origins = $request->getHeader('Origin');
        if ($origins === []) {
            return null;
        }
        if (count($origins) !== 1 || trim($origins[0]) === '') {
            return 'Invalid Origin header.';
        }
        $origin = $this->normalizeOrigin($origins[0]);
        if ($origin === null || !in_array($origin, $this->allowedOrigins(), true)) {
            return 'The Origin is not allowed for MCP requests.';
        }

        return null;
    }

    /** @return list<string> */
    private function allowedOrigins(): array
    {
        $origins = [];
        foreach ($this->config->mcpAllowedOrigins as $origin) {
            if (trim($origin) === '*' || trim($origin) === '') {
                continue;
            }
            $normalized = $this->normalizeOrigin($origin);
            if ($normalized !== null && !in_array($normalized, $origins, true)) {
                $origins[] = $normalized;
            }
        }

        return $origins;
    }

    /** @return list<string> */
    private function allowedHosts(): array
    {
        $hosts = [];
        foreach ($this->config->mcpAllowedHosts as $host) {
            $host = strtolower(trim($host));
            if ($host !== '' && $host !== '*' && !in_array($host, $hosts, true)) {
                $hosts[] = $host;
            }
        }

        return $hosts !== [] ? $hosts : ['localhost', '127.0.0.1', '[::1]'];
    }

    private function normalizeOrigin(string $origin): ?string
    {
        $origin = strtolower(rtrim(trim($origin), '/'));
        if ($origin === 'null' || preg_match('#^https?://[^\s/]+$#', $origin) !== 1) {
            return null;
        }

        return $origin;
    }

    private function reject(ResponseFactory $responseFactory, StreamFactory $streamFactory, int $status, string $message): ResponseInterface
    {
        $payload = json_encode([
            'code' => $status,
            'status' => 'error',
            'message' => $message,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return $responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($streamFactory->createStream($payload));
    }
}
