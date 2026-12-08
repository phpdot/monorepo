<?php

declare(strict_types=1);

/**
 * English text for why a sign-in attempt failed, by reason.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

return [
    'errors' => [
        'code_expired' => 'That code has expired. Ask for a new one.',
        'code_wrong' => 'That code is not right.',
        'factor_failed' => 'That did not work. Try again.',
        'factor_identity_mismatch' => 'Signing in could not go on. Start again.',
        'identification_failed' => 'The sign-in details are not right.',
        'inconsistent_pending' => 'Signing in could not go on. Start again.',
        'invalid_credentials' => 'The sign-in details are not right.',
        'invalid_credentials_type' => 'Signing in could not go on. Start again.',
        'no_supporting_stage' => 'Signing in could not go on. Start again.',
        'nothing_pending' => 'No sign-in is waiting. Start again.',
        'passkey_failed' => 'The passkey did not work. Try again, or sign in another way.',
        'pending_cut_off' => 'This sign-in was ended. Start again.',
        'pending_expired' => 'That took too long. Start signing in again.',
        'provider_refused' => 'That account cannot sign in.',
        'provider_unknown' => 'No account is connected to that sign-in.',
        'second_step_closed' => 'Too many wrong answers. Wait a while and try again.',
        'second_step_wrong' => 'That code is not right.',
        'throttled' => 'Too many attempts. Wait a while and try again.',
        'unexpected_factor' => 'Signing in could not go on. Start again.',
        'unsatisfiable_requirement' => 'Signing in could not go on. Start again.',
    ],
];
