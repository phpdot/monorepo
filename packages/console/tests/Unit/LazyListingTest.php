<?php

declare(strict_types=1);

namespace PHPdot\Console\Tests\Unit;

use PHPdot\Console\Application;
use PHPdot\Console\ContainerCommandLoader;
use PHPdot\Console\Tests\Fixtures\GreetCommand;
use PHPdot\Console\Tests\Fixtures\SecretCommand;
use PHPdot\Console\Tests\Fixtures\UnwiredCommand;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Listing describes every command from its #[AsCommand] and builds none; a command is built only
 * when it runs, and one that cannot be built fails alone with the container's message.
 */
final class LazyListingTest extends TestCase
{
    #[Test]
    public function listShowsEveryCommandWithoutBuildingOneEvenWhenADependencyIsUnbound(): void
    {
        $container = self::container();
        [$exit, $shown] = self::console(self::application($container), ['command' => 'list']);

        self::assertSame(0, $exit, $shown);
        self::assertStringContainsString('unwired:run', $shown);
        self::assertStringContainsString('[unwired]', $shown, 'its alias is shown beside it');
        self::assertStringContainsString('Needs what nobody bound', $shown);
        self::assertStringContainsString('Greet someone', $shown);
        self::assertStringNotContainsString('secret:run', $shown, 'a hidden command is not listed');
        self::assertSame([], $container->built, 'listing builds nothing');
    }

    #[Test]
    public function aCommandThatCannotBeBuiltFailsAloneNamingWhatIsMissing(): void
    {
        $container = self::container();
        $application = self::application($container);

        [$exit, $shown] = self::console($application, ['command' => 'unwired:run']);

        self::assertSame(1, $exit);
        self::assertStringContainsString('No binding for PHPdot\\Console\\Tests\\Fixtures\\UnboundDependency', $shown, 'the container\'s own message');

        [$exit, $shown] = self::console($application, ['command' => 'greet', 'name' => 'Omar']);

        self::assertSame([0, 'Hello, Omar!'], [$exit, trim($shown)]);
        self::assertSame(0, self::console($application, ['command' => 'secret:run'])[0], 'a hidden command still runs');
        self::assertSame([UnwiredCommand::class, GreetCommand::class, SecretCommand::class], $container->built, 'each command is built only when it runs');
    }

    #[Test]
    public function theLoaderDescribesACommandAsDeclaredAndBuildsItOnlyWhenAsked(): void
    {
        $container = self::container();
        $loader = new ContainerCommandLoader($container, ['secret:run' => SecretCommand::class, 'unwired' => UnwiredCommand::class], ['secret:run' => ['description' => 'Overridden']]);

        $secret = $loader->get('secret:run');
        $unwired = $loader->get('unwired');

        self::assertInstanceOf(LazyCommand::class, $secret);
        self::assertSame(['secret:run', 'Overridden', true], [$secret->getName(), $secret->getDescription(), $secret->isHidden()]);
        self::assertSame(['unwired:run', ['unwired']], [$unwired->getName(), $unwired->getAliases()], 'an alias in the map still names the command');
        self::assertSame([], $container->built);
        self::assertInstanceOf(SecretCommand::class, $secret->getCommand());
        self::assertSame([SecretCommand::class], $container->built);
    }

    #[Test]
    public function anAliasAddedByTheApplicationRunsTheSameCommand(): void
    {
        $container = self::container();
        $application = self::application($container)->alias('greet', 'hi');
        $output = new BufferedOutput();

        self::assertSame(0, $application->call('hi', ['name' => 'Ada'], $output));
        self::assertSame('Hello, Ada!', trim($output->fetch()));
        [$exit, $shown] = self::console($application, ['command' => 'unwired']);

        self::assertSame(1, $exit);
        self::assertStringContainsString('No binding for', $shown, 'a declared alias reaches the same command');
    }

    /**
     * @param array<string, string> $input
     *
     * @return array{int, string}
     */
    private static function console(Application $application, array $input): array
    {
        $output = new BufferedOutput();

        return [$application->run(new ArrayInput($input), $output), $output->fetch()];
    }

    private static function application(ContainerInterface $container): Application
    {
        $application = new Application(container: $container);
        $application->getSymfonyApplication()->setAutoExit(false);

        return $application->register([GreetCommand::class, UnwiredCommand::class, SecretCommand::class]);
    }

    /**
     * @return ContainerInterface&object{built: list<string>}
     */
    private static function container(): ContainerInterface
    {
        return new class implements ContainerInterface {
            /**
             * @var list<string>
             */
            public array $built = [];

            public function get(string $id): mixed
            {
                $this->built[] = $id;

                if ($id === UnwiredCommand::class) {
                    throw new RuntimeException('No binding for PHPdot\\Console\\Tests\\Fixtures\\UnboundDependency, which UnwiredCommand needs.');
                }

                return new $id();
            }

            public function has(string $id): bool
            {
                return is_subclass_of($id, SymfonyCommand::class);
            }
        };
    }
}
