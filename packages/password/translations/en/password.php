<?php

declare(strict_types=1);

/**
 * English text for what the policy finds wrong with a password, by problem.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

return [
    'errors' => [
        'too_short' => 'That password is too short.',
        'too_long' => 'That password is too long.',
        'weak' => 'That password is too easy to guess. Choose a different one.',
        'common' => 'That password is too common. Choose a different one.',
        'personal' => 'Do not use your name, your e-mail address, your username or the name of this site in your password.',
        'breached' => 'That password has appeared in a data breach, so others may already have it. Choose a different one.',
    ],
];
