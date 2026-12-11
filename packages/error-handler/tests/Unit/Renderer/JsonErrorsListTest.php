<?php

declare(strict_types=1);

/**
 * The JSON error body lists the error with a machine-readable code, the same list shape applications answer with.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\ErrorHandler\Tests\Unit\Renderer;

use PHPdot\ErrorHandler\Context\ErrorContext;
use PHPdot\ErrorHandler\Context\StackTrace;
use PHPdot\ErrorHandler\Renderer\JsonRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class JsonErrorsListTest extends TestCase
{
    #[Test]
    public function anExceptionThatNamesItsCodeIsListedUnderIt(): void
    {
        $body = $this->render($this->coded('csrf_token_mismatch'), 403);

        self::assertSame(
            [['code' => 'csrf_token_mismatch', 'description' => 'You do not have permission to access this resource.']],
            $body['errors'],
        );
        self::assertSame(403, $body['status']);
    }

    /**
     * @return array<int|string, array{int, string}>
     */
    public static function statuses(): array
    {
        return [
            '400' => [400, 'bad_request'],
            '401' => [401, 'unauthorized'],
            '403' => [403, 'forbidden'],
            '404' => [404, 'not_found'],
            '405' => [405, 'method_not_allowed'],
            '409' => [409, 'conflict'],
            '422' => [422, 'unprocessable'],
            '429' => [429, 'too_many_requests'],
            '500' => [500, 'server_error'],
            '502' => [502, 'bad_gateway'],
            '503' => [503, 'unavailable'],
            'anything else' => [418, 'error'],
        ];
    }

    #[Test]
    #[DataProvider('statuses')]
    public function withoutACodeOfItsOwnTheStatusNamesIt(int $status, string $code): void
    {
        self::assertSame($code, $this->firstError($this->render(new RuntimeException('Secret detail'), $status))['code']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unusableCodes(): array
    {
        return [
            'empty' => [''],
            'not a string' => [42],
            'markup' => ['<b>x</b>'],
            'upper case and spaces' => ['Some Error'],
        ];
    }

    #[Test]
    #[DataProvider('unusableCodes')]
    public function aCodeThatIsNotAPlainCodeIsIgnored(mixed $code): void
    {
        self::assertSame('forbidden', $this->firstError($this->render($this->coded($code), 403))['code']);
    }

    #[Test]
    public function inProductionTheDescriptionNeverCarriesTheExceptionsMessage(): void
    {
        $body = $this->render(new RuntimeException('Secret detail'), 500);

        self::assertSame('An unexpected error occurred.', $this->firstError($body)['description']);
        self::assertStringNotContainsString('Secret', (string) json_encode($body));
    }

    #[Test]
    public function inDevelopmentTheDescriptionIsTheExceptionsMessage(): void
    {
        self::assertSame('Secret detail', $this->firstError($this->render(new RuntimeException('Secret detail'), 500, true))['description']);
    }

    #[Test]
    public function theTraceIdStaysBesideTheList(): void
    {
        $body = $this->render(new RuntimeException('x'), 500, false, '4bf92f3577b34da6a3ce929d0e0e4736');

        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $body['trace_id']);
        self::assertIsArray($body['errors']);
        self::assertCount(1, $body['errors']);
    }

    private function coded(mixed $code): Throwable
    {
        return new class ($code) extends RuntimeException {
            public function __construct(private readonly mixed $errorCode)
            {
                parent::__construct('Refused');
            }

            public function getErrorCode(): mixed
            {
                return $this->errorCode;
            }
        };
    }

    /**
     * @param array<mixed> $body
     *
     * @return array<mixed>
     */
    private function firstError(array $body): array
    {
        self::assertIsArray($body['errors']);
        self::assertIsArray($body['errors'][0]);

        return $body['errors'][0];
    }

    /**
     * @return array<mixed>
     */
    private function render(Throwable $exception, int $status, bool $development = false, string|null $traceId = null): array
    {
        $json = new JsonRenderer()->render(new ErrorContext(
            exception: $exception,
            stackTrace: new StackTrace(frames: []),
            statusCode: $status,
            request: null,
            environment: [],
            context: [],
            solutions: [],
            isDevelopment: $development,
            traceId: $traceId,
        ));
        $body = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($body);

        return $body;
    }
}
