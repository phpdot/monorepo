<?php

declare(strict_types=1);

/**
 * The words a password must not be built on: the site's own, and the pieces of what is known
 * about the person — an email's local part, a name, a username. Text is folded first, so
 * full-width letters, another case, dots and dashes hide nothing.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Policy;

use Normalizer;
use SensitiveParameter;

final class PersonalWords
{
    public const int PIECE = 4;

    /**
     * Whether the password contains one of the words. Bytes that are not UTF-8 cannot be
     * folded, so such a password is treated as containing one.
     *
     * @param list<string> $words Already folded
     */
    public static function in(#[SensitiveParameter] string $password, array $words): bool
    {
        if (!mb_check_encoding($password, 'UTF-8')) {
            return true;
        }

        $typed = self::fold($password);

        foreach ($words as $word) {
            if ($word !== '' && str_contains($typed, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The folded words: every site word, and every piece of four characters or more of what is
     * said about the person. An email gives its local part.
     *
     * @param list<string> $siteWords
     * @param list<string> $about
     *
     * @return list<string>
     */
    public static function of(array $siteWords, array $about): array
    {
        $words = [];

        foreach ($siteWords as $word) {
            $words[] = self::fold($word);
        }

        foreach ($about as $said) {
            $said = mb_strtolower($said);
            $local = str_contains($said, '@') ? substr($said, 0, (int) strrpos($said, '@')) : $said;
            $pieces = preg_split('/[^\p{L}\p{N}]+/u', $local);

            foreach ([$local, ...($pieces === false ? [] : $pieces)] as $piece) {
                $piece = self::fold($piece);

                if (mb_strlen($piece) >= self::PIECE) {
                    $words[] = $piece;
                }
            }
        }

        return array_values(array_unique(array_filter($words, static fn(string $word): bool => $word !== '')));
    }

    /**
     * Lower-cased, compatibility-folded, letters and digits only.
     */
    public static function fold(string $text): string
    {
        $folded = Normalizer::normalize($text, Normalizer::FORM_KC);

        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(is_string($folded) ? $folded : $text));
    }
}
