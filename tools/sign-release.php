<?php

/**
 * Signs a release and publishes it (docs/PHASE20.md 3.5). The workflow leaves it as a draft; this is the step that makes it visible.
 *
 *   php tools/sign-release.php <file of the private key> X.Y.Z [--dry-run]
 *
 * It downloads threadsafe-X.Y.Z.zip of the release with gh, builds the same package from the local tag vX.Y.Z in the tools container, and
 * signs only if the two are byte for byte the same. Then it attaches threadsafe-X.Y.Z.zip.sig and publishes the release. It needs git,
 * gh and Docker. With --dry-run nothing is sent to GitHub: the signature stays in dist/sign/.
 */
declare(strict_types=1);

use ThreadSafe\Build\SigningKey;
use ThreadSafe\Core\Version;
use ThreadSafe\Update\ReleaseKeys;
use ThreadSafe\Update\Signature;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/lib-passphrase.php';

$fail = static function (string $message): never {
    fwrite(STDERR, "error: $message\n");
    exit(1);
};

$arguments = array_values(array_diff(array_slice($argv, 1), ['--dry-run']));
$dryRun = in_array('--dry-run', $argv, true);
[$keyFile, $version] = [$arguments[0] ?? '', ltrim($arguments[1] ?? '', 'v')];
if (count($arguments) !== 2 || !is_file($keyFile) || !Version::isValid($version)) {
    $fail('usage: php tools/sign-release.php <file of the private key> X.Y.Z [--dry-run]');
}

$root = dirname(__DIR__);
chdir($root);
$run = static function (array $command) use ($fail): void {
    $process = proc_open($command, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
    if ($process === false || proc_close($process) !== 0) {
        $fail($command[0] . ' failed (' . implode(' ', array_slice($command, 0, 3)) . ' ...); nothing was signed.');
    }
};
$remove = static function (string $path) use (&$remove): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $remove("$path/$entry");
        }
        rmdir($path);
    } elseif (file_exists($path)) {
        unlink($path);
    }
};

// the key first: a wrong passphrase must not cost a download and a build
try {
    $secretKey = SigningKey::open((string) file_get_contents($keyFile), passphrase('Passphrase'));
} catch (RuntimeException $e) {
    $fail($e->getMessage());
}
$public = base64_encode(sodium_crypto_sign_publickey_from_secretkey($secretKey));
if (!in_array($public, ReleaseKeys::PUBLIC_KEYS, true)) {
    if (!$dryRun) {
        $fail('this key is not one of src/Update/ReleaseKeys.php; no installation would accept the signature.');
    }
    fwrite(STDERR, "warning: this key is not one of src/Update/ReleaseKeys.php.\n");
}

$name = "threadsafe-$version.zip";
$remove("$root/dist/sign");
mkdir("$root/dist/sign/source", 0777, true);

echo "Downloading $name of the release v$version ...\n";
$run(['gh', 'release', 'download', "v$version", '--pattern', $name, '--dir', 'dist/sign/published']);

echo "Building v$version from the local tag ...\n";
$epoch = trim((string) shell_exec('git log -1 --format=%ct ' . escapeshellarg("v$version")));
if (!ctype_digit($epoch)) {
    $fail("there is no tag v$version here.");
}
$run(['git', 'archive', '--output=dist/sign/source.tar', "v$version"]);
$run(['docker', 'compose', '-f', '.docker/docker-compose.yml', '--profile', 'tools', 'run', '--rm', '-T', '--no-deps', '-e', "SOURCE_DATE_EPOCH=$epoch", 'tools', 'sh', '-c',
    'tar -x -f dist/sign/source.tar -C dist/sign/source && cd dist/sign/source && composer install --no-dev --no-interaction --no-progress -q'
    . " && php tools/build-release.php --version=$version --output=../built"]);

$published = "$root/dist/sign/published/$name";
$built = "$root/dist/sign/built/$name";
if (!is_file($published) || !is_file($built)) {
    $fail('one of the two packages is missing; nothing was signed.');
}
$sha256 = (string) hash_file('sha256', $published);
if (!hash_equals((string) hash_file('sha256', $built), $sha256)) {
    $fail("the package of the release is not what v$version builds here; nothing was signed. Both are in dist/sign/ (published/ and built/). "
        . 'If only the tools differ (Composer, zlib), bring the image of the tools container up to date: docker compose build --pull tools.');
}

file_put_contents("$published.sig", Signature::sign($sha256, $secretKey));
echo "The two packages are the same: $sha256\n";
if ($dryRun) {
    echo "Dry run: the signature is in dist/sign/published/$name.sig; nothing was sent to GitHub.\n";
    exit(0);
}
$run(['gh', 'release', 'upload', "v$version", "dist/sign/published/$name.sig", '--clobber']);
$run(['gh', 'release', 'edit', "v$version", '--draft=false']);
echo "Signed: $name.sig is attached, and the release v$version is published.\n";
