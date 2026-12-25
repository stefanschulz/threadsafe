<?php

/**
 * Makes the two key pairs of the releases (docs/PHASE20.md 3.1), once:
 *
 *   php tools/signing-key.php <file for the key in use> <file for the spare key>
 *
 * Both files must be outside the repository. Each key gets a passphrase of its own. The public keys are written to
 * src/Update/ReleaseKeys.php; commit that file. Keep the spare key apart from the other one and offline.
 */
declare(strict_types=1);

use ThreadSafe\Build\SigningKey;
use ThreadSafe\Update\ReleaseKeys;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/lib-passphrase.php';

$fail = static function (string $message): never {
    fwrite(STDERR, "error: $message\n");
    exit(1);
};

$root = str_replace('\\', '/', (string) realpath(dirname(__DIR__)));
$targets = array_slice($argv, 1);
if (count($targets) !== 2) {
    $fail('usage: php tools/signing-key.php <file for the key in use> <file for the spare key>');
}
foreach ($targets as $target) {
    $folder = realpath(dirname($target));
    if ($folder === false) {
        $fail("the folder of $target does not exist.");
    }
    if (str_starts_with(strtolower(str_replace('\\', '/', $folder) . '/'), strtolower("$root/"))) {
        $fail("$target is inside the repository.");
    }
    if (file_exists($target)) {
        $fail("$target exists already; nothing is overwritten.");
    }
}
if ($targets[0] === $targets[1]) {
    $fail('give two different files.');
}
if (ReleaseKeys::PUBLIC_KEYS !== []) {
    $fail('src/Update/ReleaseKeys.php has keys already; nothing was changed.');
}

$keys = [];
foreach (['key in use', 'spare key'] as $i => $name) {
    $first = passphrase("Passphrase for the $name (at least " . SigningKey::SHORTEST_PASSPHRASE . ' characters)');
    if (passphrase('The same again') !== $first) {
        $fail('the two passphrases differ; nothing was written.');
    }
    try {
        $keys[$i] = SigningKey::generate($first);
    } catch (RuntimeException $e) {
        $fail($e->getMessage() . ' Nothing was written.');
    }
}

$list = $root . '/src/Update/ReleaseKeys.php';
$lines = implode('', array_map(static fn (array $key): string => "        '{$key['public']}',\n", $keys));
$source = str_replace('PUBLIC_KEYS = [];', "PUBLIC_KEYS = [\n$lines    ];", (string) file_get_contents($list), $count);
if ($count !== 1) {
    $fail('src/Update/ReleaseKeys.php does not look as expected; nothing was written.');
}
foreach ($targets as $i => $target) {
    if (file_put_contents($target, $keys[$i]['file']) === false) {
        $fail("cannot write $target.");
    }
    @chmod($target, 0600);
}
file_put_contents($list, $source);

echo "Key in use: {$targets[0]}\nSpare key:  {$targets[1]}\nPublic keys: src/Update/ReleaseKeys.php - commit it.\n"
    . "Keep a copy of each private key and its passphrase somewhere safe, and the spare apart from the other one, offline.\n";
