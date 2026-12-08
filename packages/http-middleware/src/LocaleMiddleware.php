<?php

declare(strict_types=1);

/**
 * Sets the language of the request: the first resolver that finds a supported language wins.
 * When none does, the language is left as it is.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware;

use PHPdot\Contracts\I18n\LocaleAwareInterface;
use PHPdot\Contracts\I18n\LocaleResolverInterface;
use PHPdot\HttpMiddleware\Locale\AcceptLanguage;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class LocaleMiddleware implements MiddlewareInterface
{
    /**
     * @param LocaleAwareInterface $translator Told the language once, when one is found
     * @param list<LocaleResolverInterface> $resolvers Asked in this order
     */
    public function __construct(
        private LocaleAwareInterface $translator,
        private array $resolvers,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $supported = $this->translator->getSupported();

        foreach ($this->resolvers as $resolver) {
            if ($resolver instanceof AcceptLanguage) {
                $language = $resolver->preferred($request, $supported);
            } else {
                $found = $resolver->resolve($request);
                $language = $found === null ? null : $this->supported($found, $supported);
            }

            if ($language !== null) {
                $this->translator->setLocale($language);

                break;
            }
        }

        return $handler->handle($request);
    }

    /**
     * The supported language a finding names, whatever its region or spelling (ar-JO, ar_JO, AR → ar).
     *
     * @param list<string> $supported
     */
    private function supported(string $found, array $supported): string|null
    {
        if (preg_match('/^[A-Za-z]{1,8}(?:[-_][A-Za-z0-9]{1,8})*$/', $found) !== 1) {
            return null;
        }

        $language = strtolower(preg_split('/[-_]/', $found, 2)[0] ?? $found);

        foreach ($supported as $candidate) {
            if (strtolower(preg_split('/[-_]/', $candidate, 2)[0] ?? $candidate) === $language) {
                return $candidate;
            }
        }

        return null;
    }
}
