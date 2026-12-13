<?php

declare(strict_types=1);

/**
 * RFC 9457 Problem Details JSON renderer.
 *
 * In development: includes exception class, message, file, line, and full trace.
 * In production: returns safe, generic error messages.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\ErrorHandler\Renderer;

use PHPdot\ErrorHandler\Context\ErrorContext;
use PHPdot\ErrorHandler\Contract\RendererInterface;

final class JsonRenderer implements RendererInterface
{
    /**
     * The production body for a status no exception carries (a route that does not exist, a method the path does not
     * take), so a JSON client reads one shape whatever answered it.
     *
     * @param int $statusCode The response's status
     * @param string|null $traceId The request's trace id, shown as the reference
     *
     * @return string
     */
    public static function forStatus(int $statusCode, null|string $traceId): string
    {
        $detail = self::getSafeMessage($statusCode);
        $body = [
            'type' => 'about:blank',
            'title' => self::getTitle($statusCode),
            'status' => $statusCode,
            'detail' => $detail,
            'errors' => [['code' => self::codeFor($statusCode), 'description' => $detail]],
        ];

        if ($traceId !== null) {
            $body['trace_id'] = $traceId;
        }

        return json_encode($body, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    public function render(ErrorContext $context): string
    {
        $body = [
            'type' => 'about:blank',
            'title' => self::getTitle($context->statusCode),
            'status' => $context->statusCode,
            'detail' => $context->isDevelopment
                ? $context->exception->getMessage()
                : self::getSafeMessage($context->statusCode),
        ];

        $body['errors'] = [[
            'code' => self::getCode($context),
            'description' => $body['detail'],
        ]];

        if ($context->traceId !== null) {
            $body['trace_id'] = $context->traceId;
        }

        if ($context->isDevelopment) {
            $body['exception'] = [
                'class' => $context->exception::class,
                'message' => $context->exception->getMessage(),
                'file' => $context->exception->getFile(),
                'line' => $context->exception->getLine(),
                'trace' => array_map(static fn($f): array => [
                    'file' => $f->file,
                    'line' => $f->line,
                    'class' => $f->class,
                    'function' => $f->function,
                ], $context->stackTrace->frames),
            ];

            if ($context->solutions !== []) {
                $body['solutions'] = array_map(static fn($s): array => [
                    'title' => $s->title,
                    'description' => $s->description,
                ], $context->solutions);
            }
        }

        return json_encode($body, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Map an HTTP status code to its short problem title.
     *
     * @param int $statusCode HTTP status code
     *
     * @return string
     */
    private static function getTitle(int $statusCode): string
    {
        return match ($statusCode) {
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            409 => 'Conflict',
            422 => 'Unprocessable Entity',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
            default => 'Error',
        };
    }

    /**
     * Return a generic, internals-free detail message for a status code.
     *
     * @param int $statusCode HTTP status code
     *
     * @return string
     */
    private static function getSafeMessage(int $statusCode): string
    {
        return match ($statusCode) {
            400 => 'The request could not be understood.',
            401 => 'Authentication is required.',
            403 => 'You do not have permission to access this resource.',
            404 => 'The requested resource was not found.',
            405 => 'The request method is not supported.',
            422 => 'The request data is invalid.',
            429 => 'Too many requests. Please try again later.',
            500 => 'An unexpected error occurred.',
            503 => 'The service is temporarily unavailable.',
            default => 'An error occurred.',
        };
    }

    /**
     * The machine-readable code of the error: the exception's own when it names one through
     * getErrorCode(), else one that follows from the status.
     *
     * @param ErrorContext $context
     *
     * @return string
     */
    private static function getCode(ErrorContext $context): string
    {
        if (method_exists($context->exception, 'getErrorCode')) {
            $code = $context->exception->getErrorCode();

            if (is_string($code) && preg_match('/^[a-z0-9][a-z0-9_.:-]*$/D', $code) === 1) {
                return $code;
            }
        }

        return self::codeFor($context->statusCode);
    }

    private static function codeFor(int $statusCode): string
    {
        return match ($statusCode) {
            400 => 'bad_request',
            401 => 'unauthorized',
            403 => 'forbidden',
            404 => 'not_found',
            405 => 'method_not_allowed',
            409 => 'conflict',
            422 => 'unprocessable',
            429 => 'too_many_requests',
            500 => 'server_error',
            502 => 'bad_gateway',
            503 => 'unavailable',
            default => 'error',
        };
    }
}
