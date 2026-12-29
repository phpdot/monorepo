<?php

declare(strict_types=1);

/**
 * A single stack frame with file, line, call info, and code snippet.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\ErrorHandler\Context;

use Closure;

final class Frame
{
    /**
     * The code lines around the error. Read when they are first asked for: an exception that is only logged and
     * answered needs no source file, and reading one for each frame costs more than the answer itself.
     *
     * @var list<CodeLine>
     */
    public array $codeSnippet {
        get => $this->read ??= $this->code instanceof Closure ? ($this->code)() : $this->code;
    }

    /**
     * @var list<CodeLine>|null
     */
    private array|null $read = null;

    /**
     * @var list<CodeLine>|Closure(): list<CodeLine>
     */
    private readonly array|Closure $code;

    /**
     * One stack frame with its file, line, call info, and code snippet.
     *
     * @param string $file Absolute file path
     * @param int $line Line number
     * @param string|null $class Class name (null for functions)
     * @param string|null $function Function/method name
     * @param list<CodeLine>|Closure(): list<CodeLine> $codeSnippet Code lines around the error, or what reads them
     * @param bool $isApplication True if application code, false if vendor
     */
    public function __construct(
        public readonly string $file,
        public readonly int $line,
        public readonly null|string $class,
        public readonly null|string $function,
        array|Closure $codeSnippet,
        public readonly bool $isApplication,
    ) {
        $this->code = $codeSnippet;
    }
}
