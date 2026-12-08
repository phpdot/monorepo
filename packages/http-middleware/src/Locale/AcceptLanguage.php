<?php

declare(strict_types=1);

/**
 * Reads the language a browser asks for from the Accept-Language header.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Locale;

use PHPdot\Contracts\I18n\LocaleResolverInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class AcceptLanguage implements LocaleResolverInterface
{
    /**
     * The tag the browser likes most, whether or not it is supported.
     */
    public function resolve(ServerRequestInterface $request): string|null
    {
        foreach ($this->wanted($request->getHeaderLine('Accept-Language')) as $tag) {
            if ($tag !== '*') {
                return $tag;
            }
        }

        return null;
    }

    /**
     * The supported language the browser likes most. A regional tag falls back to its language
     * (ar-JO accepts ar); * accepts the first supported language the header does not name.
     *
     * @param list<string> $supported
     */
    public function preferred(ServerRequestInterface $request, array $supported): string|null
    {
        $header = $request->getHeaderLine('Accept-Language');
        $named = array_map(self::language(...), $this->ranges($header));

        foreach ($this->wanted($header) as $tag) {
            foreach ($supported as $language) {
                if ($tag === '*' ? !in_array(self::language($language), $named, true) : self::language($language) === self::language($tag)) {
                    return $language;
                }
            }
        }

        return null;
    }

    private static function language(string $tag): string
    {
        return strtolower(preg_split('/[-_]/', $tag, 2)[0] ?? $tag);
    }

    /**
     * The acceptable tags, most wanted first; ties keep the order they were written in.
     *
     * @return list<string>
     */
    private function wanted(string $header): array
    {
        $weights = array_filter($this->weights($header), static fn(float $weight): bool => $weight > 0.0);
        arsort($weights);

        return array_map(strval(...), array_keys($weights));
    }

    /**
     * Every tag the header names, refused ones included.
     *
     * @return list<string>
     */
    private function ranges(string $header): array
    {
        return array_map(strval(...), array_keys($this->weights($header)));
    }

    /**
     * @return array<string, float> Tag to quality, in the order written; a malformed entry is left out
     */
    private function weights(string $header): array
    {
        $weights = [];

        foreach (explode(',', $header) as $entry) {
            $matched = preg_match('/^\s*(\*|[A-Za-z]{1,8}(?:-[A-Za-z0-9]{1,8})*)\s*(?:;\s*[qQ]=(0(?:\.\d{0,3})?|1(?:\.0{0,3})?))?\s*$/', $entry, $parts);

            if ($matched === 1 && !isset($weights[$parts[1]])) {
                $weights[$parts[1]] = (float) ($parts[2] ?? '1');
            }
        }

        return $weights;
    }
}
