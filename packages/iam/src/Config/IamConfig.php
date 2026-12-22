<?php

declare(strict_types=1);

/**
 * Settings of the HTTP edge of identity, of usernames, and of devices and sessions.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Config;

use InvalidArgumentException;
use PHPdot\Container\Attribute\Config;

#[Config('iam')]
final readonly class IamConfig
{
    /**
     * The policies a project chooses by name: none asks only for the identifying step; new-device asks a device it
     * does not know for a mailed code.
     */
    public const array POLICIES = ['none', 'new-device'];

    /**
     * The sign-in throttles by name: standard counts attempts over phpdot/rate-limit; none only by explicit choice.
     */
    public const array THROTTLES = ['standard', 'none'];

    /**
     * The stages a sign-in may go through, by the factor each proves.
     */
    public const array STAGES = ['password', 'device', 'totp', 'backup', 'passkey', 'provider'];

    /**
     * @param string $signInRoute The name of the sign-in route a remembered browser is sent to when it signs out
     * @param int $usernameShortest The fewest characters a username may have
     * @param int $usernameLongest The most characters a username may have
     * @param string $usernamePrefix What every generated username starts with; a name that starts with it is nobody's to choose
     * @param int $usernameRandomLength How many random characters follow the prefix
     * @param string $deviceCookie The name of the signed device cookie
     * @param int $deviceCookieDays How long the device cookie lives
     * @param string $tablePrefix What the names of iam's own tables start with: `iam_`, `auth.iam_`, or `auth.` alone for `auth.sessions`
     * @param int $sessionLifetimeDays The longest a sign-in lasts, however active it is
     * @param int $sessionTouchSeconds A session's last activity is written at most this often
     * @param string $rememberCookie The name of the cookie that signs a remembered browser back in; it lives as long as a sign-in may
     * @param int $rememberGraceSeconds How long after a remember cookie was spent it may come once more without being taken for a copy
     * @param int $sessionSeconds How long a registered session stands without activity
     * @param int $throttleAccountAttempts Sign-in attempts one address may make at one account in a window
     * @param int $throttleAddressAttempts Sign-in attempts one address may make at all accounts together in a window
     * @param int $throttleSeconds The length of the sign-in throttle's window
     * @param int $backupCodes How many backup codes a batch holds
     * @param int $secondStepAttempts Wrong second-step answers one identity may give in a window, from anywhere
     * @param int $secondStepSeconds The length of that window
     * @param int $signInCodeSeconds How long a mailed sign-in code can be used, and the window its wrong answers are counted in
     * @param int $signInCodeAttempts Answers to sign-in codes one identity may give in that window, from anywhere
     * @param int $signInCodeDailyAttempts And in a day
     * @param int $signInCodeResendSeconds The least time between two codes sent to one identity on one device; the first, at sign-in, counts
     * @param int $signInCodeDailySends The most codes sent to one identity on one device in a day
     * @param int $knownDeviceDays How long a device stays known without being used; it is asked again after that
     * @param int $signInLinkSeconds How long a provider account waits to be connected by the owner of its address
     * @param int $cutoffSeconds How long a sign-in cut-off is kept; longer than any sign-in may wait
     * @param string $signOutRoute The name of the sign-out route; a remembered browser posting to it is not signed back in first. None when empty
     * @param string $homeRoute The name of the route someone already signed in is sent to from a door meant for the guest
     * @param list<string> $discoveryPaths The absolute folders scanned for the declared permissions and policies (each app's
     *                                     Permissions.php), by the permission catalog and by iam:permission:sync
     * @param string $policy What a sign-in asks after the identifying step: none or new-device
     * @param string $throttle How sign-in attempts are counted: standard (phpdot/rate-limit) or none
     * @param list<string> $stages The stages a sign-in may go through, by factor: password, device (the mailed code),
     *                             totp, backup, passkey, provider
     * @param string|null $cutoffStore The phpdot/cache store sign-in cut-offs are kept in; null is the cache's default.
     *                                 Shared by every worker and server, never array
     * @param string $cookieDomain The domain the remember and device cookies are set on (`.example.com`), so one
     *                             sign-in and one device reach every subdomain; empty keeps them on the host alone. A
     *                             `__Host-` name may not carry one, and a site served on an IP cannot
     *
     * @throws InvalidArgumentException When a value cannot be used
     */
    public function __construct(
        public string $signInRoute = 'auth.signin',
        public int $usernameShortest = 3,
        public int $usernameLongest = 39,
        public string $usernamePrefix = 'u-',
        public int $usernameRandomLength = 8,
        public string $deviceCookie = '__Host-device',
        public int $deviceCookieDays = 400,
        public string $tablePrefix = 'iam_',
        public int $sessionLifetimeDays = 30,
        public int $sessionTouchSeconds = 300,
        public string $rememberCookie = '__Host-remember',
        public int $rememberGraceSeconds = 60,
        public string $signOutRoute = '',
        public int $sessionSeconds = 7200,
        public int $throttleAccountAttempts = 5,
        public int $throttleAddressAttempts = 20,
        public int $throttleSeconds = 900,
        public int $backupCodes = 10,
        public int $secondStepAttempts = 5,
        public int $secondStepSeconds = 900,
        public int $cutoffSeconds = 900,
        public int $signInCodeSeconds = 600,
        public int $signInCodeAttempts = 5,
        public int $signInCodeDailyAttempts = 20,
        public int $signInCodeResendSeconds = 300,
        public int $signInCodeDailySends = 3,
        public int $knownDeviceDays = 90,
        public int $signInLinkSeconds = 600,
        public string $homeRoute = 'home',
        public array $discoveryPaths = [],
        public string $policy = 'new-device',
        public string $throttle = 'standard',
        public array $stages = ['password', 'device'],
        public string|null $cutoffStore = null,
        public string $cookieDomain = '',
    ) {
        if ($cookieDomain !== '' && preg_match('/^\.?[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$/D', $cookieDomain) !== 1) {
            throw new InvalidArgumentException('iam: the cookie domain is a host name of at least two labels (.example.com), or empty.');
        }

        if ($cookieDomain !== '' && (str_starts_with($rememberCookie, '__Host-') || str_starts_with($deviceCookie, '__Host-'))) {
            throw new InvalidArgumentException('iam: a __Host- cookie may not carry a domain; name the cookies __Secure- to set them on one.');
        }

        if (!in_array($policy, self::POLICIES, true) || !in_array($throttle, self::THROTTLES, true)) {
            throw new InvalidArgumentException('iam: the policy is one of ' . implode(', ', self::POLICIES) . ', the throttle one of ' . implode(', ', self::THROTTLES) . '.');
        }

        if ($stages === [] || array_diff($stages, self::STAGES) !== []) {
            throw new InvalidArgumentException('iam: the sign-in names at least one stage, each one of ' . implode(', ', self::STAGES) . '.');
        }

        if ($signInLinkSeconds < 1) {
            throw new InvalidArgumentException('iam: a waiting sign-in link is kept for at least a second.');
        }

        if ($signInCodeSeconds < 1 || $signInCodeAttempts < 1 || $signInCodeDailyAttempts < $signInCodeAttempts) {
            throw new InvalidArgumentException('iam: a sign-in code lives at least a second and allows at least one wrong answer, and a day allows no fewer than one window.');
        }

        if ($signInCodeResendSeconds < 0 || $signInCodeDailySends < 1 || $knownDeviceDays < 1) {
            throw new InvalidArgumentException('iam: the time between sign-in codes is not negative, a day allows at least one, and a device stays known at least a day.');
        }

        if ($cutoffSeconds < 1) {
            throw new InvalidArgumentException('iam: a sign-in cut-off is kept for at least a second.');
        }

        if ($backupCodes < 1 || $backupCodes > 100 || $secondStepAttempts < 1 || $secondStepSeconds < 1) {
            throw new InvalidArgumentException('iam: the second step keeps 1 to 100 backup codes and allows at least one wrong answer in a window of at least a second.');
        }

        if ($throttleAccountAttempts < 1 || $throttleAddressAttempts < 1 || $throttleSeconds < 1) {
            throw new InvalidArgumentException('iam: the sign-in throttle allows at least one attempt in a window of at least a second.');
        }

        if ($sessionSeconds < 1) {
            throw new InvalidArgumentException('iam: a session lasts at least a second without activity.');
        }

        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $rememberCookie) !== 1 || $rememberCookie === $deviceCookie || $rememberGraceSeconds < 0) {
            throw new InvalidArgumentException('iam: the remember cookie has a plain name of its own, and its grace is not negative.');
        }

        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $deviceCookie) !== 1 || $deviceCookieDays < 1 || $deviceCookieDays > 400) {
            throw new InvalidArgumentException('iam: the device cookie has a plain name and lives 1 to 400 days.');
        }

        if (preg_match('/^(?:[A-Za-z_][A-Za-z0-9_]*\.(?:[A-Za-z_][A-Za-z0-9_]*)?|[A-Za-z_][A-Za-z0-9_]*)$/D', $tablePrefix) !== 1 || $sessionLifetimeDays < 1 || $sessionTouchSeconds < 0) {
            throw new InvalidArgumentException('iam: the table prefix is a plain name, a schema, or both, a sign-in lasts at least a day, and the touch interval is not negative.');
        }

        if ($usernameShortest < 2 || $usernameLongest < $usernameShortest) {
            throw new InvalidArgumentException('iam: a username is at least 2 characters, and the longest is not shorter than the shortest.');
        }

        if (preg_match('/^[a-z0-9][a-z0-9-]*$/D', $usernamePrefix) !== 1 || $usernameRandomLength < 4) {
            throw new InvalidArgumentException('iam: the username prefix is lower-case letters, digits and hyphens, and at least 4 random characters follow it.');
        }

        $generated = strlen($usernamePrefix) + $usernameRandomLength;

        if ($generated < $usernameShortest || $generated > $usernameLongest) {
            throw new InvalidArgumentException('iam: a generated username must itself be of an allowed length.');
        }
    }

    /**
     * The attributes that scope iam's cookies: the configured domain, when there is one, and the whole site. A
     * cookie is cleared only with the same domain and path it was set with, so setting and clearing both use this.
     */
    public function cookieScope(): string
    {
        return ($this->cookieDomain === '' ? '' : 'Domain=' . $this->cookieDomain . '; ') . 'Path=/';
    }
}
