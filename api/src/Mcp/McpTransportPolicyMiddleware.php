<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

use Mcp\Schema\JsonRpc\Error;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Narrow transport policy layered through the SDK's documented PSR-15
 * middleware hook. The SDK protocol kernel still performs JSON-RPC parsing,
 * header validation and all supported method dispatch; this policy only
 * rejects the long-lived subscriptions/listen method so v1.7 cannot emit SSE
 * or server-initiated messages. The request body is bounded and restored for
 * every other method.
 */
final class McpTransportPolicyMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly int $maxBodyBytes,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $handler->handle($request);
        }

        $declared = trim($request->getHeaderLine('Content-Length'));
        if ($declared !== '' && preg_match('/^\d+\z/', $declared) === 1 && (int) $declared > $this->maxBodyBytes) {
            return $this->jsonError(Error::forBodyTooLarge($this->maxBodyBytes), 413);
        }

        $stream = $request->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $raw = '';
        $total = 0;
        while (!$stream->eof()) {
            $remaining = $this->maxBodyBytes + 1 - $total;
            $chunk = $stream->read(min(8192, max(1, $remaining)));
            if ($chunk === '') {
                break;
            }
            $total += strlen($chunk);
            if ($total > $this->maxBodyBytes) {
                return $this->jsonError(Error::forBodyTooLarge($this->maxBodyBytes), 413);
            }
            $raw .= $chunk;
        }

        $restored = $request->withBody($this->streamFactory->createStream($raw));
        $decoded = json_decode($raw, true);
        if (is_array($decoded)
            && ($decoded['method'] ?? null) === 'subscriptions/listen'
        ) {
            $id = $decoded['id'] ?? null;
            $requestId = is_string($id) || is_int($id) ? $id : null;
            return $this->jsonError(
                Error::forMethodNotFound(
                    'Method "subscriptions/listen" is not supported; this TeraLab MCP server does not expose subscriptions or server-initiated messages.',
                    $requestId,
                ),
                404,
            );
        }

        return $handler->handle($restored);
    }

    private function jsonError(Error $error, int $status): ResponseInterface
    {
        return $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streamFactory->createStream(
                json_encode($error, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ));
    }
}
