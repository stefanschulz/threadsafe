<?php

declare(strict_types=1);

namespace ThreadSafe\Admin;

use ThreadSafe\Auth\RecoveryCodes;
use ThreadSafe\Auth\TwoFactorException;
use ThreadSafe\Web\Throttle;

/**
 * The logged-in user proves once more who they are, before something that a taken-over session must not do: a change of the second factor or
 * the passkeys, an update, a roll-back (docs/PHASE11.md 3.4, docs/PHASE7.md 3.5). Wrong passwords and codes count in the throttle of the login.
 *
 * Each check returns null, or the message and the HTTP status of a refusal.
 */
final class Confirmation
{
    public function __construct(private readonly Services $services)
    {
    }

    /**
     * @param string $place where it was asked, for the log: "on the security page"
     *
     * @return array{string, int}|null
     */
    public function password(Context $context, string $user, string $field, string $place): ?array
    {
        $throttle = $this->throttle('login');
        $wait = $throttle->begin();   // counted before the password is checked: parallel guesses cannot all go through
        if ($wait > 0) {
            return ["Too many wrong attempts. Wait $wait seconds before trying again.", 429];
        }
        if (!$this->services->admin->verify($user, (string) $context->request->post($field))) {
            $throttle->failed($context->request->remoteAddress, 'wrong password ' . $place);
            $this->services->audit->record('security.password.failed', $user, $context->request->remoteAddress);

            return ['The password is wrong.', 403];
        }
        $throttle->reset();

        return null;
    }

    /**
     * The password and a code of the app (or a recovery code), read from the fields `<prefix>password` and `<prefix>code`. A wrong code counts
     * in the throttle of the codes.
     *
     * @return array{string, int}|null
     */
    public function passwordAndCode(Context $context, string $user, string $prefix, string $place): ?array
    {
        $codes = $this->throttle('login-code');
        $wait = $codes->waitSeconds();   // only a look: a wrong password is no wrong code, so it must not use up a try of the codes
        if ($wait > 0) {
            return ["Too many wrong codes. Wait $wait seconds before trying again.", 429];
        }
        $refused = $this->password($context, $user, $prefix . 'password', $place);
        if ($refused !== null) {
            return $refused;
        }
        $wait = $codes->begin();
        if ($wait > 0) {
            return ["Too many wrong codes. Wait $wait seconds before trying again.", 429];
        }

        $typed = trim((string) $context->request->post($prefix . 'code'));
        try {
            $right = RecoveryCodes::looksLike($typed)
                ? $this->services->twoFactor->useRecoveryCode($user, $typed)
                : $this->services->twoFactor->acceptCode($user, $typed, ($this->services->clock)());
        } catch (TwoFactorException $e) {
            return [$e->getMessage(), 500];
        }
        if (!$right) {
            $codes->failed($context->request->remoteAddress, 'wrong code ' . $place);
            $this->services->audit->record('security.code.failed', $user, $context->request->remoteAddress);

            return ['The code is wrong, or it was used a moment ago: wait for the next one from the app. The time here is ' . gmdate('Y-m-d H:i:s', ($this->services->clock)()) . ' UTC.', 403];
        }
        $codes->reset();

        return null;
    }

    private function throttle(string $name): Throttle
    {
        return new Throttle($this->services->throttleDirectory() . '/' . $name . '.json', null, $this->services->clock);
    }
}
