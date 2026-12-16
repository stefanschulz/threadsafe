<?php

declare(strict_types=1);

namespace ThreadSafe\Admin;

use ThreadSafe\Auth\PasskeyException;
use ThreadSafe\Auth\TwoFactorException;

/**
 * What `web.requireTwoFactor` makes of a session (docs/PHASE11.md 3.7, docs/PHASE14.md 3.5).
 *
 * The first factor is set up after a login with the password. Where a passkey is registered, the login is the one with the passkey.
 */
final class SecondFactorRule
{
    /** Nothing is in the way: the requirement is off, or this session has its second factor. */
    public const string MET = 'met';

    /** No factor is on yet (or the session has shown one that is off by now): the pages that set one up are open, nothing else is. */
    public const string SET_UP = 'set-up';

    /** A passkey is registered and this session has shown no second factor: nothing is open but the explanation and the way out. */
    public const string USE_THE_PASSKEY = 'use-the-passkey';

    public static function of(Services $services, Context $context): string
    {
        if (!$services->config->requireTwoFactor()) {
            return self::MET;
        }
        $shown = $context->session['mfa'] ?? '';
        // a login with a passkey (or the first passkey, made in this session) is two factors in one step
        if ($shown === 'passkey') {
            return self::MET;
        }
        try {
            if ($services->twoFactor->isOn($context->user() ?? '')) {
                return self::MET;
            }
        } catch (TwoFactorException) {
            return self::MET; // a file of the factor that cannot be read does not block here (the login refuses it already)
        }
        if ($shown === 'totp' || $shown === 'recovery') {
            return self::SET_UP;
        }
        try {
            return $services->passkeys->credentials() === [] ? self::SET_UP : self::USE_THE_PASSKEY;
        } catch (PasskeyException) {
            return self::USE_THE_PASSKEY; // whether there is one cannot be told
        }
    }
}
