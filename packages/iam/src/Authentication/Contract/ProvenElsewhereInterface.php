<?php

declare(strict_types=1);

/**
 * Credentials another party has already proven, such as an account an identity provider
 * signed for. Nothing in them can be guessed, so the engine does not throttle the attempt;
 * the steps that follow it are throttled as always.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication\Contract;

interface ProvenElsewhereInterface {}
