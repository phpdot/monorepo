<?php

declare(strict_types=1);

/**
 * Window paginator: one unbroken stretch of an ordered list, and whether the list goes on past each end of it.
 *
 * A CARRIER with public properties and nothing else: json_encode() reads it
 * as-is, so the property names ARE the wire names. Storage-agnostic:
 * `phpdot/database` and `phpdot/mongodb` both fill it from `windowPaginate()`.
 *
 * A window is walked from a row the reader already holds, never from a page
 * number: `before` a row, `after` a row, or `around` one. `items` are always in
 * the list's reading order, however the stretch was walked, and hold AT MOST
 * `per_page` rows — fewer at an end of the list or under a filter. Only the two
 * flags say whether more exists each way; a short page does not mean the end,
 * and a full one does not mean more. A flag on the side the window was walked
 * FROM is true without a read, because the cursor row lies there; in the one
 * case where that row no longer exists (a list ordered by its key, walked from
 * a deleted row) the flag can be true and the next read that way come back empty.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Pagination;

/**
 * The second docblock is not an oversight. This file's prose sits above the
 * namespace, as every file here does, but `@template` only binds when it is
 * attached to the class declaration itself — above the namespace it is a file
 * annotation and the class stays non-generic.
 *
 * @template T
 */
final readonly class WindowPaginator
{
    /**
     * Assemble a window over one stretch of items.
     *
     * @param list<T> $items The stretch, in the list's reading order
     * @param int $per_page The most items one window holds
     * @param bool $more_before Whether the list goes on before the first item
     * @param bool $more_after Whether the list goes on after the last item
     */
    public function __construct(
        public array $items,
        public int $per_page,
        public bool $more_before,
        public bool $more_after,
    ) {}
}
