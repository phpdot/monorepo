<?php

declare(strict_types=1);

/**
 * EntityDTO contract — a DTO standing for one stored record.
 *
 * It classifies: `<X>Entity` is one; `<X>Save` is not, because nothing is
 * stored yet, and neither is `<X>Search` or a value composed from several
 * records.
 *
 * It declares no method, and has no `fromArray()`: a DTO carries data only.
 * The repository that selected the row maps it to the entity (`entity()`),
 * narrowing `mixed` off the driver as it goes — there is no value to judge,
 * because the query decided the shape. Nothing else builds one.
 *
 * A DTO built from something a caller sent is a FilterDTO or a SaveDTO, and
 * the service builds those.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\DTO;

interface EntityDTO extends DTO {}
