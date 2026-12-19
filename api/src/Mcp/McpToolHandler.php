<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\ToolHandlerInterface;
use Throwable;

final class McpToolHandler implements ToolHandlerInterface
{
    private readonly \Closure $callback;

    /**
     * @param callable(array<string, mixed>, McpContext): mixed $callback
     */
    public function __construct(
        private readonly string $name,
        private readonly McpContext $context,
        callable $callback,
    ) {
        $this->callback = \Closure::fromCallable($callback);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function execute(array $arguments, ClientGateway $gateway): mixed
    {
        $started = hrtime(true);
        $outcome = 'success';
        $errorCode = null;
        try {
            $result = ($this->callback)($arguments, $this->context);
            if ($result instanceof CallToolResult && $result->isError) {
                $outcome = 'error';
                $errorCode = self::errorCodeFromResult($result);
            }

            return $result;
        } catch (McpException $exception) {
            $outcome = in_array($exception->httpStatus, [408, 504], true) || $exception->errorCode === 'timeout'
                ? 'timeout'
                : 'error';
            $errorCode = $exception->errorCode;

            return McpResponder::error(
                $exception->errorCode,
                $exception->getMessage(),
                $exception->httpStatus,
                $exception->retryable,
                $exception->details,
            );
        } catch (Throwable) {
            $outcome = 'error';
            $errorCode = 'internal_error';

            return McpResponder::error('internal_error', 'Internal server error.', 500, false);
        } finally {
            $durationMs = (int) ((hrtime(true) - $started) / 1_000_000);
            $this->context->auditTool($this->name, $arguments, $outcome, $durationMs, $errorCode);
        }
    }

    private static function errorCodeFromResult(CallToolResult $result): ?string
    {
        $content = $result->structuredContent;
        if (is_array($content) && is_array($content['error'] ?? null)) {
            $code = $content['error']['code'] ?? null;

            return is_string($code) ? $code : null;
        }

        return null;
    }
}
