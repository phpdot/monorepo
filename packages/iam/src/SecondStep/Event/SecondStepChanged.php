<?php

declare(strict_types=1);

/**
 * An identity's second step changed: turned on or off, its backup codes made again, or one
 * of them used.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SecondStep\Event;

final readonly class SecondStepChanged
{
    public const string ON = 'on';

    public const string OFF = 'off';

    public const string NEW_CODES = 'new_codes';

    public const string CODE_USED = 'code_used';

    public const string PASSKEY_ADDED = 'passkey_added';

    public const string PASSKEY_REMOVED = 'passkey_removed';

    public function __construct(
        public string $identityId,
        public string $identityType,
        public string $what,
        public int $codesLeft,
    ) {}
}
