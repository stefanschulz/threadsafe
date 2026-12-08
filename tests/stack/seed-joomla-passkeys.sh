#!/usr/bin/env bash
# Gives the seeded Joomla 6 of the stack (seed-joomla.sh) the accounts of the passkey proof (docs/PHASE18.md 5, work package 4), idempotent:
# "pk-totp" with a passkey and TOTP, "pk-codes" with a passkey and only its emergency codes, both Super Users with the password below, and
# one passkey of the passwordless login. The records are saved through Joomla's own MfaTable inside the container
# (seed-joomla-passkeys-inside.php). The password and the TOTP key are throw-away values of this test site; JoomlaPasskeyStackTest uses them.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

PASSKEY_PASSWORD="${PASSKEY_PASSWORD:-Passkey-Pass-12345}"
PASSKEY_TOTP="${PASSKEY_TOTP:-JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP}"

if dc exec -T joomla6 test -f /var/www/html/.threadsafe-passkeys-seeded >/dev/null 2>&1; then
    log "joomla6 already has the accounts of the passkey proof"
    exit 0
fi

log "Saving the multi-factor records of the passkey proof in joomla6"
dc exec -T -e PASSKEY_PASSWORD="$PASSKEY_PASSWORD" -e PASSKEY_TOTP="$PASSKEY_TOTP" -e HTTP_HOST=joomla6 \
    -e SCRIPT_NAME=/administrator/index.php -e REQUEST_URI=/administrator/index.php \
    joomla6 php < "$REPO_ROOT/tests/stack/seed-joomla-passkeys-inside.php" || die "The records of the passkey proof are not saved"
dc exec -T joomla6 touch /var/www/html/.threadsafe-passkeys-seeded
