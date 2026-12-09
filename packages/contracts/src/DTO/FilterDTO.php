<?php

declare(strict_types=1);

/**
 * FilterDTO contract — a DTO describing what to SELECT, never what to change.
 *
 * Carries match, sort and page together: a page number is part of the question
 * being asked. A write input is not a filter — it changes state; a result is
 * not — the filter is the question, the result is the answer.
 *
 * It carries data only: no named constructor, no `fromArray()`, no rule. The
 * service narrows a plain array into it (`filter(array $input)`), one method
 * every door uses, and that narrowing WHITELISTS, clamps and DEGRADES rather
 * than rejecting — an unrecognised sort key becomes no sort, a page of
 * "nonsense" becomes page 1. Failing there would mean a stale bookmark
 * returning an error instead of a sane page, which no screen wants.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\DTO;

interface FilterDTO extends DTO {}
