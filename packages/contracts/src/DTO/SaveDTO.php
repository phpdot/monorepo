<?php

declare(strict_types=1);

/**
 * SaveDTO contract — a DTO carrying a create or update intent.
 *
 * It classifies rather than constrains. It is the write counterpart of
 * FilterDTO, and unlike EntityDTO nothing it describes is stored yet — a
 * uniqueness or state rule may still reject it. Audit reads this
 * classification to know a change was attempted.
 *
 * It carries data only: no named constructor, no `fromArray()`, no validation.
 * The service narrows a plain array into it (`submitted(array $input)`), one
 * method every door uses, and the service judges it when it saves: a wrong
 * write is answered with an error there, never turned into a default here. A
 * SaveDTO holds what was sent, as sent, so a refused form can be shown again.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\DTO;

interface SaveDTO extends DTO {}
