<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Tests\Unit;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Package\PackageManager;
use PHPdot\Password\Breach\HttpRangeSource;
use PHPdot\Password\Breach\NoRangeSource;
use PHPdot\Password\Contract\RangeSourceInterface;
use PHPdot\Password\PasswordDefinitions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final class PasswordDefinitionsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot_password_definitions_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        unlink($this->dir . '/password.php');
        rmdir($this->dir);
    }

    #[Test]
    public function withoutABreachUrlNothingLeavesTheServer(): void
    {
        self::assertInstanceOf(NoRangeSource::class, $this->container([])->get(RangeSourceInterface::class));
    }

    #[Test]
    public function aBreachUrlTurnsTheLookupOn(): void
    {
        $source = $this->container(['breachUrl' => 'https://ranges.example.com/range/'])->get(RangeSourceInterface::class);

        self::assertInstanceOf(HttpRangeSource::class, $source);
    }

    /**
     * @param array<string, mixed> $password
     */
    private function container(array $password): ContainerInterface
    {
        file_put_contents($this->dir . '/password.php', '<?php return ' . var_export($password, true) . ';');
        $psr17 = new Psr17Factory();

        return new ContainerBuilder()
            ->addDefinitions([
                ...PasswordDefinitions::definitions(new Configuration($this->dir), new PackageManager($this->dir)->loadedManifest()),
                RequestFactoryInterface::class => $psr17,
                ResponseFactoryInterface::class => $psr17,
                StreamFactoryInterface::class => $psr17,
            ])
            ->build();
    }
}
