<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ResourceReadException;
use Mcp\Server\Handler\ResourceTemplateHandlerInterface;

final class McpResourceTemplateHandler implements ResourceTemplateHandlerInterface
{
    private readonly \Closure $callback;

    /**
     * @param callable(string, array<string, string>, McpContext): string $callback
     */
    public function __construct(
        private readonly McpContext $context,
        callable $callback,
    ) {
        $this->callback = \Closure::fromCallable($callback);
    }

    /**
     * @param array<string, string> $variables
     */
    public function read(string $uri, array $variables, ClientGateway $gateway): mixed
    {
        try {
            return ($this->callback)($uri, $variables, $this->context);
        } catch (McpException $exception) {
            throw new ResourceReadException($exception->getMessage(), $exception->httpStatus, $exception);
        }
    }
}
