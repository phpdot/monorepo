<?php

declare(strict_types=1);

namespace PHPdot\ErrorHandler\Tests\Unit;

use PHPdot\Container\Context\ArrayContextProvider;
use PHPdot\Contracts\Logs\WriterInterface;
use PHPdot\ErrorHandler\Context\ErrorContext;
use PHPdot\ErrorHandler\Contract\ContextProviderInterface;
use PHPdot\ErrorHandler\Contract\RendererInterface;
use PHPdot\ErrorHandler\Contract\SolutionProviderInterface;
use PHPdot\ErrorHandler\ExceptionHandler;
use PHPdot\ErrorHandler\Renderer\HtmlDevRenderer;
use PHPdot\ErrorHandler\Renderer\HtmlProdRenderer;
use PHPdot\ErrorHandler\Renderer\JsonRenderer;
use PHPdot\ErrorHandler\Solution\Solution;
use PHPdot\ErrorHandler\Tests\Unit\Fixture\CapturingWriter;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Logs\CoreTracer;
use PHPdot\Logs\ScopeManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

final class ExceptionHandlerTest extends TestCase
{
    #[Test]
    public function handleReturnsRenderedOutput(): void
    {
        $handler = $this->makeHandler(environment: 'development');

        $output = $handler->handle(new \RuntimeException('Something broke'));

        self::assertNotEmpty($output);
    }

    #[Test]
    public function handleUsesDevRendererInDevelopment(): void
    {
        $devRenderer = $this->createRendererReturning('DEV_OUTPUT');
        $prodRenderer = $this->createRendererReturning('PROD_OUTPUT');

        $handler = new ExceptionHandler(
            environment: 'development',
            devRenderer: $devRenderer,
            prodRenderer: $prodRenderer,
            jsonRenderer: new JsonRenderer(),
        );

        $output = $handler->handle(new \RuntimeException('test'));

        self::assertSame('DEV_OUTPUT', $output);
    }

    #[Test]
    public function handleUsesProdRendererInProduction(): void
    {
        $devRenderer = $this->createRendererReturning('DEV_OUTPUT');
        $prodRenderer = $this->createRendererReturning('PROD_OUTPUT');

        $handler = new ExceptionHandler(
            environment: 'production',
            devRenderer: $devRenderer,
            prodRenderer: $prodRenderer,
            jsonRenderer: new JsonRenderer(),
        );

        $output = $handler->handle(new \RuntimeException('test'));

        self::assertSame('PROD_OUTPUT', $output);
    }

    #[Test]
    public function handleUsesJsonRendererWhenAcceptJson(): void
    {
        $jsonRenderer = $this->createRendererReturning('JSON_OUTPUT');

        $handler = new ExceptionHandler(
            environment: 'development',
            devRenderer: $this->createRendererReturning('DEV'),
            prodRenderer: $this->createRendererReturning('PROD'),
            jsonRenderer: $jsonRenderer,
        );

        $request = new ServerRequest('GET', '/test', ['Accept' => 'application/json']);
        $output = $handler->handle(new \RuntimeException('test'), $request);

        self::assertSame('JSON_OUTPUT', $output);
    }

    #[Test]
    public function aVendorJsonTypeInAnyCaseIsAnsweredInJsonAsStatusPagesDo(): void
    {
        $handler = new ExceptionHandler(
            environment: 'production',
            devRenderer: $this->createRendererReturning('DEV'),
            prodRenderer: $this->createRendererReturning('PROD'),
            jsonRenderer: $this->createRendererReturning('JSON_OUTPUT'),
        );

        $request = new ServerRequest('GET', '/test', ['Accept' => 'Application/VND.API+JSON']);

        self::assertSame('JSON_OUTPUT', $handler->handle(new \RuntimeException('test'), $request));
    }

    #[Test]
    public function handleUsesJsonRendererWhenAcceptProblemJson(): void
    {
        $jsonRenderer = $this->createRendererReturning('JSON_OUTPUT');

        $handler = new ExceptionHandler(
            environment: 'production',
            devRenderer: $this->createRendererReturning('DEV'),
            prodRenderer: $this->createRendererReturning('PROD'),
            jsonRenderer: $jsonRenderer,
        );

        $request = new ServerRequest('GET', '/api', ['Accept' => 'application/problem+json']);
        $output = $handler->handle(new \RuntimeException('test'), $request);

        self::assertSame('JSON_OUTPUT', $output);
    }

    #[Test]
    public function handleUsesHtmlRendererWhenAcceptHtml(): void
    {
        $handler = new ExceptionHandler(
            environment: 'development',
            devRenderer: $this->createRendererReturning('DEV'),
            prodRenderer: $this->createRendererReturning('PROD'),
            jsonRenderer: $this->createRendererReturning('JSON'),
        );

        $request = new ServerRequest('GET', '/test', ['Accept' => 'text/html']);
        $output = $handler->handle(new \RuntimeException('test'), $request);

        self::assertSame('DEV', $output);
    }

    #[Test]
    public function handleUsesHtmlRendererWhenNoRequest(): void
    {
        $handler = new ExceptionHandler(
            environment: 'development',
            devRenderer: $this->createRendererReturning('DEV'),
            prodRenderer: $this->createRendererReturning('PROD'),
            jsonRenderer: $this->createRendererReturning('JSON'),
        );

        $output = $handler->handle(new \RuntimeException('test'));

        self::assertSame('DEV', $output);
    }

    #[Test]
    public function getStatusCodeReturns500ForRuntimeException(): void
    {
        $handler = $this->makeHandler();

        self::assertSame(500, $handler->getStatusCode(new \RuntimeException('test')));
    }

    #[Test]
    public function getStatusCodeReturns400ForInvalidArgumentException(): void
    {
        $handler = $this->makeHandler();

        self::assertSame(400, $handler->getStatusCode(new \InvalidArgumentException('bad')));
    }

    #[Test]
    public function getStatusCodeReturns422ForDomainException(): void
    {
        $handler = $this->makeHandler();

        self::assertSame(422, $handler->getStatusCode(new \DomainException('invalid')));
    }

    #[Test]
    public function getStatusCodeReturns500ForLogicException(): void
    {
        $handler = $this->makeHandler();

        self::assertSame(500, $handler->getStatusCode(new \LogicException('logic')));
    }

    #[Test]
    public function getStatusCodeReturns500ForTypeError(): void
    {
        $handler = $this->makeHandler();

        self::assertSame(500, $handler->getStatusCode(new \TypeError('type')));
    }

    #[Test]
    public function getStatusCodeReturns500ForGenericException(): void
    {
        $handler = $this->makeHandler();

        self::assertSame(500, $handler->getStatusCode(new \Exception('generic')));
    }

    #[Test]
    public function getStatusCodeUsesGetStatusCodeMethod(): void
    {
        $handler = $this->makeHandler();

        $exception = new class ('not found') extends \RuntimeException {
            public function getStatusCode(): int
            {
                return 404;
            }
        };

        self::assertSame(404, $handler->getStatusCode($exception));
    }

    #[Test]
    public function getStatusCodeIgnoresInvalidStatusCodeFromMethod(): void
    {
        $handler = $this->makeHandler();

        $exception = new class ('bad') extends \RuntimeException {
            public function getStatusCode(): int
            {
                return 999;
            }
        };

        // 999 is out of range (100-599), falls back to match
        self::assertSame(500, $handler->getStatusCode($exception));
    }

    #[Test]
    public function getStatusCodeIgnoresStatusCodeBelow100(): void
    {
        $handler = $this->makeHandler();

        $exception = new class ('bad') extends \RuntimeException {
            public function getStatusCode(): int
            {
                return 50;
            }
        };

        self::assertSame(500, $handler->getStatusCode($exception));
    }

    #[Test]
    public function getStatusCodeAcceptsStatusCode100(): void
    {
        $handler = $this->makeHandler();

        $exception = new class ('continue') extends \RuntimeException {
            public function getStatusCode(): int
            {
                return 100;
            }
        };

        self::assertSame(100, $handler->getStatusCode($exception));
    }

    #[Test]
    public function getStatusCodeAcceptsStatusCode599(): void
    {
        $handler = $this->makeHandler();

        $exception = new class ('edge') extends \RuntimeException {
            public function getStatusCode(): int
            {
                return 599;
            }
        };

        self::assertSame(599, $handler->getStatusCode($exception));
    }

    #[Test]
    public function getEnvironmentReturnsDevelopment(): void
    {
        $handler = $this->makeHandler(environment: 'development');

        self::assertSame('development', $handler->getEnvironment());
    }

    #[Test]
    public function getEnvironmentReturnsProduction(): void
    {
        $handler = $this->makeHandler(environment: 'production');

        self::assertSame('production', $handler->getEnvironment());
    }

    #[Test]
    public function sensitiveKeysAreMasked(): void
    {
        $handler = $this->makeHandler(environment: 'development');

        // Set $_SERVER values for testing
        $original = $_SERVER;
        $_SERVER['APP_PASSWORD'] = 'secret123';
        $_SERVER['APP_NAME'] = 'TestApp';
        $_SERVER['API_KEY'] = 'key123';
        $_SERVER['SAFE_VALUE'] = 'visible';

        try {
            $capturedContext = null;
            $renderer = new class ($capturedContext) implements RendererInterface {
                /** @param ErrorContext|null &$ref */
                public function __construct(public mixed &$ref) {}
                public function render(ErrorContext $context): string
                {
                    $this->ref = $context;
                    return '';
                }
            };
            $handler->setDevRenderer($renderer);
            $handler->handle(new \RuntimeException('test'));

            self::assertNotNull($capturedContext);
            self::assertSame('********', $capturedContext->environment['APP_PASSWORD']);
            self::assertSame('********', $capturedContext->environment['API_KEY']);
            self::assertSame('TestApp', $capturedContext->environment['APP_NAME']);
            self::assertSame('visible', $capturedContext->environment['SAFE_VALUE']);
        } finally {
            $_SERVER = $original;
        }
    }

    #[Test]
    public function customSensitiveKeysAreMasked(): void
    {
        $handler = $this->makeHandler(environment: 'development');
        $handler->setSensitiveKeys(['CUSTOM_SECRET']);

        $original = $_SERVER;
        $_SERVER['CUSTOM_SECRET'] = 'hidden';
        $_SERVER['PASSWORD'] = 'nowvisible'; // not in custom list

        try {
            $capturedContext = null;
            $renderer = new class ($capturedContext) implements RendererInterface {
                /** @param ErrorContext|null &$ref */
                public function __construct(public mixed &$ref) {}
                public function render(ErrorContext $context): string
                {
                    $this->ref = $context;
                    return '';
                }
            };
            $handler->setDevRenderer($renderer);
            $handler->handle(new \RuntimeException('test'));

            self::assertNotNull($capturedContext);
            self::assertSame('********', $capturedContext->environment['CUSTOM_SECRET']);
            // PASSWORD is not in the custom list, so it should be visible
            self::assertSame('nowvisible', $capturedContext->environment['PASSWORD']);
        } finally {
            $_SERVER = $original;
        }
    }

    #[Test]
    public function contextProvidersAreCalled(): void
    {
        $handler = $this->makeHandler(environment: 'development');

        $provider = new class implements ContextProviderInterface {
            public function getLabel(): string
            {
                return 'TestTab';
            }
            public function collect(\Throwable $exception, null|ServerRequestInterface $request): array
            {
                return ['key' => 'value'];
            }
        };

        $handler->addContextProvider($provider);

        $capturedContext = null;
        $renderer = new class ($capturedContext) implements RendererInterface {
            /** @param ErrorContext|null &$ref */
            public function __construct(public mixed &$ref) {}
            public function render(ErrorContext $context): string
            {
                $this->ref = $context;
                return '';
            }
        };
        $handler->setDevRenderer($renderer);
        $handler->handle(new \RuntimeException('test'));

        self::assertNotNull($capturedContext);
        self::assertCount(1, $capturedContext->context);
        self::assertSame('TestTab', $capturedContext->context[0]->label);
        self::assertSame(['key' => 'value'], $capturedContext->context[0]->data);
    }

    #[Test]
    public function contextProviderReturningEmptyArrayIsSkipped(): void
    {
        $handler = $this->makeHandler(environment: 'development');

        $provider = new class implements ContextProviderInterface {
            public function getLabel(): string
            {
                return 'Empty';
            }
            public function collect(\Throwable $exception, null|ServerRequestInterface $request): array
            {
                return [];
            }
        };

        $handler->addContextProvider($provider);

        $capturedContext = null;
        $renderer = new class ($capturedContext) implements RendererInterface {
            /** @param ErrorContext|null &$ref */
            public function __construct(public mixed &$ref) {}
            public function render(ErrorContext $context): string
            {
                $this->ref = $context;
                return '';
            }
        };
        $handler->setDevRenderer($renderer);
        $handler->handle(new \RuntimeException('test'));

        self::assertNotNull($capturedContext);
        self::assertCount(0, $capturedContext->context);
    }

    #[Test]
    public function disabledContextProviderDoesNotCrash(): void
    {
        $handler = $this->makeHandler(environment: 'development');

        $provider = new class implements ContextProviderInterface {
            public function getLabel(): string
            {
                return 'Broken';
            }
            public function collect(\Throwable $exception, null|ServerRequestInterface $request): array
            {
                throw new \RuntimeException('Provider crashed');
            }
        };

        $handler->addContextProvider($provider);

        // Should not throw
        $output = $handler->handle(new \RuntimeException('test'));

        self::assertNotEmpty($output);
    }

    #[Test]
    public function solutionProvidersAreCalled(): void
    {
        $handler = $this->makeHandler(environment: 'development');

        $provider = new class implements SolutionProviderInterface {
            public function canSolve(\Throwable $exception): bool
            {
                return true;
            }
            public function getSolutions(\Throwable $exception): array
            {
                return [new Solution(title: 'Fix this', description: 'Do that')];
            }
        };

        $handler->addSolutionProvider($provider);

        $capturedContext = null;
        $renderer = new class ($capturedContext) implements RendererInterface {
            /** @param ErrorContext|null &$ref */
            public function __construct(public mixed &$ref) {}
            public function render(ErrorContext $context): string
            {
                $this->ref = $context;
                return '';
            }
        };
        $handler->setDevRenderer($renderer);
        $handler->handle(new \RuntimeException('test'));

        self::assertNotNull($capturedContext);
        self::assertCount(1, $capturedContext->solutions);
        self::assertSame('Fix this', $capturedContext->solutions[0]->title);
    }

    #[Test]
    public function solutionProviderThatCannotSolveIsSkipped(): void
    {
        $handler = $this->makeHandler(environment: 'development');

        $provider = new class implements SolutionProviderInterface {
            public function canSolve(\Throwable $exception): bool
            {
                return false;
            }
            public function getSolutions(\Throwable $exception): array
            {
                return [new Solution(title: 'Unreachable', description: 'Never')];
            }
        };

        $handler->addSolutionProvider($provider);

        $capturedContext = null;
        $renderer = new class ($capturedContext) implements RendererInterface {
            /** @param ErrorContext|null &$ref */
            public function __construct(public mixed &$ref) {}
            public function render(ErrorContext $context): string
            {
                $this->ref = $context;
                return '';
            }
        };
        $handler->setDevRenderer($renderer);
        $handler->handle(new \RuntimeException('test'));

        self::assertNotNull($capturedContext);
        self::assertCount(0, $capturedContext->solutions);
    }

    #[Test]
    public function brokenSolutionProviderDoesNotCrash(): void
    {
        $handler = $this->makeHandler(environment: 'development');

        $provider = new class implements SolutionProviderInterface {
            public function canSolve(\Throwable $exception): bool
            {
                throw new \RuntimeException('boom');
            }
            public function getSolutions(\Throwable $exception): array
            {
                return [];
            }
        };

        $handler->addSolutionProvider($provider);

        $output = $handler->handle(new \RuntimeException('test'));
        self::assertNotEmpty($output);
    }

    #[Test]
    public function logsThroughTheTracerWithErrorLevelFor500(): void
    {
        [$tracer, $writer] = $this->tracer();

        $handler = $this->makeHandler();
        $handler->setTracer($tracer);
        $handler->handle(new \RuntimeException('Server error'));

        $log = $this->singleLog($writer);
        self::assertSame('error', $log['level']);
        self::assertSame('request.failed', $log['message']);
        self::assertIsArray($log['context']);
        self::assertSame(500, $log['context']['status_code']);
        self::assertIsArray($log['context']['exception']);
        self::assertSame(\RuntimeException::class, $log['context']['exception']['class']);
        self::assertSame('Server error', $log['context']['exception']['message']);
        self::assertArrayHasKey('file', $log['context']['exception']);
        self::assertArrayHasKey('line', $log['context']['exception']);
    }

    #[Test]
    public function logsThroughTheTracerWithWarningLevelFor400(): void
    {
        [$tracer, $writer] = $this->tracer();

        $handler = $this->makeHandler();
        $handler->setTracer($tracer);
        $handler->handle(new \InvalidArgumentException('Bad input'));

        $log = $this->singleLog($writer);
        self::assertSame('warning', $log['level']);
        self::assertSame('request.failed', $log['message']);
        self::assertIsArray($log['context']);
        self::assertSame(400, $log['context']['status_code']);
    }

    #[Test]
    public function logsThroughTheTracerWithWarningLevelFor422(): void
    {
        [$tracer, $writer] = $this->tracer();

        $handler = $this->makeHandler();
        $handler->setTracer($tracer);
        $handler->handle(new \DomainException('Invalid domain'));

        $log = $this->singleLog($writer);
        self::assertSame('warning', $log['level']);
        self::assertSame('request.failed', $log['message']);
    }

    #[Test]
    public function logsThroughTheTracerWithNoticeLevelForRoutine404(): void
    {
        [$tracer, $writer] = $this->tracer();

        $handler = $this->makeHandler();
        $handler->setTracer($tracer);
        $handler->handle(new class ('Page not found') extends \RuntimeException {
            public function getStatusCode(): int
            {
                return 404;
            }
        });

        $log = $this->singleLog($writer);
        self::assertSame('notice', $log['level']);
        self::assertSame('request.failed', $log['message']);
    }

    #[Test]
    public function aHandledExceptionMarksTheActiveSpanError(): void
    {
        // The converted throwable never crosses the trace boundary, so without
        // this stamp a rendered 500 and a healthy response export the identical
        // span status.
        $writer = new class implements WriterInterface {
            /** @var list<array<string, mixed>> */
            public array $records = [];

            public function write(array $record): void
            {
                $this->records[] = $record;
            }
        };

        $scope  = new ScopeManager(new ArrayContextProvider());
        $tracer = new CoreTracer($scope, $writer);

        $handler = new ExceptionHandler(
            environment: 'production',
            devRenderer: new HtmlDevRenderer(),
            prodRenderer: new HtmlProdRenderer(),
            jsonRenderer: new JsonRenderer(),
            tracer: $tracer,
        );

        $span = $tracer->span('GET /orders', 'server');

        $handler->handle(new \RuntimeException('order service down'));
        $span->end();

        $spans = array_values(array_filter(
            $writer->records,
            static fn(array $record): bool => ($record['type'] ?? null) === 'span',
        ));
        self::assertCount(1, $spans);
        self::assertSame('error', $spans[0]['status']);
        self::assertSame('order service down', $spans[0]['status_message']);
    }

    #[Test]
    public function withoutATracerNothingIsMarkedAndHandlingStillWorks(): void
    {
        $handler = $this->makeHandler();

        $output = $handler->handle(new \RuntimeException('no tracer wired'));

        self::assertNotSame('', $output);
    }

    #[Test]
    public function doesNotLogWithoutATracer(): void
    {
        $handler = $this->makeHandler();

        // Should not throw
        $output = $handler->handle(new \RuntimeException('test'));

        self::assertNotEmpty($output);
    }

    #[Test]
    public function setDevRendererReplacesRenderer(): void
    {
        $handler = $this->makeHandler(environment: 'development');
        $handler->setDevRenderer($this->createRendererReturning('CUSTOM_DEV'));

        $output = $handler->handle(new \RuntimeException('test'));

        self::assertSame('CUSTOM_DEV', $output);
    }

    #[Test]
    public function setProdRendererReplacesRenderer(): void
    {
        $handler = $this->makeHandler(environment: 'production');
        $handler->setProdRenderer($this->createRendererReturning('CUSTOM_PROD'));

        $output = $handler->handle(new \RuntimeException('test'));

        self::assertSame('CUSTOM_PROD', $output);
    }

    #[Test]
    public function setJsonRendererReplacesRenderer(): void
    {
        $handler = $this->makeHandler(environment: 'production');
        $handler->setJsonRenderer($this->createRendererReturning('CUSTOM_JSON'));

        $request = new ServerRequest('GET', '/api', ['Accept' => 'application/json']);
        $output = $handler->handle(new \RuntimeException('test'), $request);

        self::assertSame('CUSTOM_JSON', $output);
    }

    #[Test]
    public function multipleSolutionProvidersAggregated(): void
    {
        $handler = $this->makeHandler(environment: 'development');

        $provider1 = new class implements SolutionProviderInterface {
            public function canSolve(\Throwable $exception): bool
            {
                return true;
            }
            public function getSolutions(\Throwable $exception): array
            {
                return [new Solution(title: 'Solution 1', description: 'First')];
            }
        };

        $provider2 = new class implements SolutionProviderInterface {
            public function canSolve(\Throwable $exception): bool
            {
                return true;
            }
            public function getSolutions(\Throwable $exception): array
            {
                return [
                    new Solution(title: 'Solution 2', description: 'Second'),
                    new Solution(title: 'Solution 3', description: 'Third'),
                ];
            }
        };

        $handler->addSolutionProvider($provider1);
        $handler->addSolutionProvider($provider2);

        $capturedContext = null;
        $renderer = new class ($capturedContext) implements RendererInterface {
            /** @param ErrorContext|null &$ref */
            public function __construct(public mixed &$ref) {}
            public function render(ErrorContext $context): string
            {
                $this->ref = $context;
                return '';
            }
        };
        $handler->setDevRenderer($renderer);
        $handler->handle(new \RuntimeException('test'));

        self::assertNotNull($capturedContext);
        self::assertCount(3, $capturedContext->solutions);
    }

    #[Test]
    public function multipleContextProviders(): void
    {
        $handler = $this->makeHandler(environment: 'development');

        $provider1 = new class implements ContextProviderInterface {
            public function getLabel(): string
            {
                return 'Tab1';
            }
            public function collect(\Throwable $e, null|ServerRequestInterface $r): array
            {
                return ['a' => 1];
            }
        };

        $provider2 = new class implements ContextProviderInterface {
            public function getLabel(): string
            {
                return 'Tab2';
            }
            public function collect(\Throwable $e, null|ServerRequestInterface $r): array
            {
                return ['b' => 2];
            }
        };

        $handler->addContextProvider($provider1);
        $handler->addContextProvider($provider2);

        $capturedContext = null;
        $renderer = new class ($capturedContext) implements RendererInterface {
            /** @param ErrorContext|null &$ref */
            public function __construct(public mixed &$ref) {}
            public function render(ErrorContext $context): string
            {
                $this->ref = $context;
                return '';
            }
        };
        $handler->setDevRenderer($renderer);
        $handler->handle(new \RuntimeException('test'));

        self::assertNotNull($capturedContext);
        self::assertCount(2, $capturedContext->context);
    }

    #[Test]
    public function jsonTakesPriorityOverEnvironment(): void
    {
        $handler = new ExceptionHandler(
            environment: 'production',
            devRenderer: $this->createRendererReturning('DEV'),
            prodRenderer: $this->createRendererReturning('PROD'),
            jsonRenderer: $this->createRendererReturning('JSON'),
        );

        $request = new ServerRequest('GET', '/', ['Accept' => 'application/json']);
        $output = $handler->handle(new \RuntimeException('test'), $request);

        self::assertSame('JSON', $output);
    }

    #[Test]
    public function jsonTakesPriorityInDevelopment(): void
    {
        $handler = new ExceptionHandler(
            environment: 'development',
            devRenderer: $this->createRendererReturning('DEV'),
            prodRenderer: $this->createRendererReturning('PROD'),
            jsonRenderer: $this->createRendererReturning('JSON'),
        );

        $request = new ServerRequest('GET', '/', ['Accept' => 'application/json']);
        $output = $handler->handle(new \RuntimeException('test'), $request);

        self::assertSame('JSON', $output);
    }

    #[Test]
    public function contextIsDevelopmentTrueInDevMode(): void
    {
        $handler = $this->makeHandler(environment: 'development');

        $capturedContext = null;
        $renderer = new class ($capturedContext) implements RendererInterface {
            /** @param ErrorContext|null &$ref */
            public function __construct(public mixed &$ref) {}
            public function render(ErrorContext $context): string
            {
                $this->ref = $context;
                return '';
            }
        };
        $handler->setDevRenderer($renderer);
        $handler->handle(new \RuntimeException('test'));

        self::assertNotNull($capturedContext);
        self::assertTrue($capturedContext->isDevelopment);
    }

    #[Test]
    public function contextIsDevelopmentFalseInProdMode(): void
    {
        $handler = $this->makeHandler(environment: 'production');

        $capturedContext = null;
        $renderer = new class ($capturedContext) implements RendererInterface {
            /** @param ErrorContext|null &$ref */
            public function __construct(public mixed &$ref) {}
            public function render(ErrorContext $context): string
            {
                $this->ref = $context;
                return '';
            }
        };
        $handler->setProdRenderer($renderer);
        $handler->handle(new \RuntimeException('test'));

        self::assertNotNull($capturedContext);
        self::assertFalse($capturedContext->isDevelopment);
    }

    #[Test]
    public function logsExceptionMessageVerbatimThroughTheTracer(): void
    {
        [$tracer, $writer] = $this->tracer();

        $handler = $this->makeHandler();
        $handler->setTracer($tracer);
        $handler->handle(new \RuntimeException('Exact error message here'));

        $log = $this->singleLog($writer);
        self::assertSame('request.failed', $log['message']);
        self::assertIsArray($log['context']);
        self::assertIsArray($log['context']['exception']);
        self::assertSame('Exact error message here', $log['context']['exception']['message']);
    }

    #[Test]
    public function sensitiveKeyMatchingIsCaseInsensitive(): void
    {
        $handler = $this->makeHandler(environment: 'development');

        $original = $_SERVER;
        $_SERVER['app_password'] = 'secret';
        $_SERVER['App_Secret'] = 'hidden';

        try {
            $capturedContext = null;
            $renderer = new class ($capturedContext) implements RendererInterface {
                /** @param ErrorContext|null &$ref */
                public function __construct(public mixed &$ref) {}
                public function render(ErrorContext $context): string
                {
                    $this->ref = $context;
                    return '';
                }
            };
            $handler->setDevRenderer($renderer);
            $handler->handle(new \RuntimeException('test'));

            self::assertNotNull($capturedContext);
            self::assertSame('********', $capturedContext->environment['app_password']);
            self::assertSame('********', $capturedContext->environment['App_Secret']);
        } finally {
            $_SERVER = $original;
        }
    }

    #[Test]
    public function nonStringServerValuesAreSkipped(): void
    {
        $handler = $this->makeHandler(environment: 'development');

        $original = $_SERVER;
        $_SERVER['ARRAY_VALUE'] = ['not', 'a', 'string'];
        $_SERVER['SAFE_SETTING'] = 'visible';

        try {
            $capturedContext = null;
            $renderer = new class ($capturedContext) implements RendererInterface {
                /** @param ErrorContext|null &$ref */
                public function __construct(public mixed &$ref) {}
                public function render(ErrorContext $context): string
                {
                    $this->ref = $context;
                    return '';
                }
            };
            $handler->setDevRenderer($renderer);
            $handler->handle(new \RuntimeException('test'));

            self::assertNotNull($capturedContext);
            self::assertArrayNotHasKey('ARRAY_VALUE', $capturedContext->environment);
            self::assertSame('visible', $capturedContext->environment['SAFE_SETTING']);
        } finally {
            $_SERVER = $original;
        }
    }


    /**
     * A real engine pair: the tracer the handler logs through, and the writer
     * that captures what it emitted.
     *
     * @return array{CoreTracer, CapturingWriter}
     */
    private function tracer(): array
    {
        $writer = new CapturingWriter();

        return [new CoreTracer(new ScopeManager(new ArrayContextProvider()), $writer), $writer];
    }

    /**
     * The single log record the handler emitted through the tracer.
     *
     * @param CapturingWriter $writer The capturing writer from tracer().
     *
     * @return array<string, mixed>
     */
    private function singleLog(CapturingWriter $writer): array
    {
        $logs = array_values(array_filter(
            $writer->records,
            static fn(array $record): bool => ($record['type'] ?? null) === 'log',
        ));

        self::assertCount(1, $logs);

        return $logs[0];
    }

    private function makeHandler(string $environment = 'development'): ExceptionHandler
    {
        return new ExceptionHandler(
            environment: $environment,
            devRenderer: new HtmlDevRenderer(),
            prodRenderer: new HtmlProdRenderer(),
            jsonRenderer: new JsonRenderer(),
        );
    }

    private function createRendererReturning(string $output): RendererInterface
    {
        return new class ($output) implements RendererInterface {
            public function __construct(private readonly string $output) {}
            public function render(ErrorContext $context): string
            {
                return $this->output;
            }
        };
    }
}
