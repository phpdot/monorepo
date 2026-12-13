<?php

declare(strict_types=1);

/**
 * Which page a production error shows, from config/error-handler.php. Development always shows the detail page, by
 * the configuration's environment.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\ErrorHandler\Config;

use InvalidArgumentException;
use PHPdot\Container\Attribute\Config;

#[Config('error-handler')]
final readonly class ErrorHandlerConfig
{
    /**
     * The production pages an application may name.
     */
    public const array PAGES = ['plain', 'template'];

    /**
     * @param string $page plain: the package's own page; template: phpdot/template's page, from its statusPages
     */
    public function __construct(
        public string $page = 'plain',
    ) {
        if (!in_array($page, self::PAGES, true)) {
            throw new InvalidArgumentException("config/error-handler.php: the page '{$page}' is none of " . implode(', ', self::PAGES) . '.');
        }
    }
}
