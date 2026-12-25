<?php

declare(strict_types=1);

namespace ThreadSafe\Admin;

use Closure;
use Throwable;
use ThreadSafe\Auth\TwoFactorException;
use ThreadSafe\Core\Home;
use ThreadSafe\Core\Paths;
use ThreadSafe\Core\Version;
use ThreadSafe\Engine\Budget;
use ThreadSafe\Engine\EngineException;
use ThreadSafe\Engine\Executor;
use ThreadSafe\Engine\Run;
use ThreadSafe\Engine\RunStatus;
use ThreadSafe\Engine\RunStore;
use ThreadSafe\Storage\SpaceCheck;
use ThreadSafe\Update\Busy;
use ThreadSafe\Install\InstallException;
use ThreadSafe\Install\InstallPackage;
use ThreadSafe\Update\Diagnosis;
use ThreadSafe\Update\Fetch;
use ThreadSafe\Update\HealthResult;
use ThreadSafe\Update\HttpHealthCheck;
use ThreadSafe\Update\NewestRelease;
use ThreadSafe\Update\ReleaseKeys;
use ThreadSafe\Update\Releases;
use ThreadSafe\Update\Rollback;
use ThreadSafe\Update\Signature;
use ThreadSafe\Update\UpdateException;
use ThreadSafe\Update\UpdateRun;
use ThreadSafe\Web\Html;
use ThreadSafe\Web\Response;

/**
 * The section "Update" of the System page (docs/PHASE7.md 3.5): the installed version and the layout, the upload of a package with the
 * checksum from the release page (or a package put into `data/updates/` by FTP), the update in steps with its progress, the result - an
 * update that was taken back says why - and the roll-back to the previous release. An update and a roll-back ask for the password again, and for the code where the second factor is on (Confirmation). It makes no request to anyone but the installation's
 * own address (the health check), and nothing on its own.
 */
final class UpdateController
{
    public const int UPLOAD_LIMIT = 33554432;

    private const int SIGNATURE_LIMIT = 1000;

    /** @var Closure(string, string): bool moves an uploaded file to where it is kept */
    private readonly Closure $move;

    /** @var list<string> the keys that a package must be signed with; none: the SHA-256 is asked for instead */
    private readonly array $publicKeys;

    /**
     * @param string|null                 $home    the home of the installation; default: the one the program runs in (null in a clone)
     * @param Closure(string, string): bool|null $move for tests: moves an uploaded file; default: move_uploaded_file
     * @param (Closure(string, string, string): HealthResult)|null $health for tests: the health check; default: the request to the own address
     * @param list<string>|null $publicKeys for tests: default: the keys of the program
     */
    public function __construct(private readonly Services $services, private readonly ?string $home = null, ?Closure $move = null, private readonly ?Closure $health = null, ?array $publicKeys = null, private readonly ?Fetch $fetch = null)
    {
        $this->move = $move ?? move_uploaded_file(...);
        $this->publicKeys = $publicKeys ?? ReleaseKeys::PUBLIC_KEYS;
    }

    private function home(): ?string
    {
        return $this->home ?? Paths::home();
    }

    private function updates(): string
    {
        return $this->services->data . '/updates';
    }

    private function store(): RunStore
    {
        return new RunStore($this->services->data . '/runs');
    }

    // ------------------------------------------------------------------------------------------------- the section

    public function section(Context $context): string
    {
        $home = $this->home();
        if ($home === null) {
            return '<p>This ThreadSafe is installed from a clone of the repository (version <code>' . Html::e(Version::CURRENT) . '</code>). Update it with <code>git pull</code> and <code>composer install</code>; the update from a package is for an installation from a release.</p>';
        }
        $pointer = Home::readPointer($home);
        $html = '<p>Installed: version <strong>' . Html::e($pointer['release'] ?? Version::CURRENT) . '</strong>, home <code>' . Html::e($home) . '</code>.'
            . ($pointer !== null && $pointer['previous'] !== null ? ' The previous release <strong>' . Html::e($pointer['previous']) . '</strong> is kept for a roll-back.' : '') . '</p>';

        $run = $this->latest();
        if ($run !== null) {
            return $html . $this->runPanel($context, $run);
        }
        if (!is_writable($home) || !is_writable($home . '/releases')) {
            return $html . '<p class="flash error" role="alert">PHP cannot write in <code>' . Html::e($home) . '</code>. For an update the web server\'s user must be able to write there; until then use the command <code>php ' . Html::e($home) . '/bin/threadsafe update</code>, or unpack the package by hand.</p>';
        }
        if (($busy = Busy::reason($this->services->data)) !== null) {
            $html .= '<p class="flash warning">' . Html::e($busy) . ' An update waits until nothing runs.</p>';
        }

        $html .= $this->newestBlock($context);
        $signed = $this->publicKeys !== [];
        $html .= '<section class="block"><h3>Update from a package</h3><p>' . ($signed
                ? 'Download <code>threadsafe-X.Y.Z.zip</code> and its signature <code>threadsafe-X.Y.Z.zip.sig</code> from the release page. ThreadSafe installs nothing that its maintainer has not signed.'
                : 'Download <code>threadsafe-X.Y.Z.zip</code> and note its SHA-256 from the release page (<code>SHA256SUMS</code>). ThreadSafe installs nothing unless the checksum you give is the one of the file.')
            . ' It changes nothing before the package is checked, and goes back by itself if the new version does not start.</p>'
            . '<form method="post" enctype="multipart/form-data" action="' . Html::e($context->urls->to('/system/update/upload')) . '"><input type="hidden" name="' . Csrf::FIELD . '" value="' . Html::e($context->csrf()) . '">'
            . '<input type="hidden" name="MAX_FILE_SIZE" value="' . self::UPLOAD_LIMIT . '">'
            . View::field('package', 'Package (threadsafe-X.Y.Z.zip)', 'file', '', ['required' => 'required', 'accept' => '.zip'])
            . ($signed
                ? View::field('signature', 'Its signature (threadsafe-X.Y.Z.zip.sig)', 'file', '', ['required' => 'required', 'accept' => '.sig'])
                : View::field('sha256', 'SHA-256 of the package', 'text', '', ['required' => 'required', 'autocomplete' => 'off', 'spellcheck' => 'false', 'pattern' => '[0-9A-Fa-f]{64}'], 'The 64 characters from the release page.'))
            . $this->options()
            . $this->confirmationFields($context, 'upload_')
            . '<button type="submit">Upload and check</button></form></section>';

        $waiting = glob($this->updates() . '/*.zip') ?: [];
        if ($waiting !== []) {
            $html .= '<section class="block"><h3>A package that is on the server already</h3><p>For a package larger than the upload limit of the host, or put there by FTP: <code>' . Html::e($this->updates()) . '</code>.' . ($signed ? ' Put its <code>.sig</code> file beside it.' : '') . '</p>'
                . View::form($context, '/system/update/start', View::select('file', 'File', array_combine(array_map('basename', $waiting), array_map(static fn (string $p): string => basename($p) . ' (' . SpaceCheck::format((int) filesize($p)) . ')', $waiting)), basename($waiting[0]))
                    . ($signed ? '' : View::field('sha256', 'SHA-256 of the package', 'text', '', ['required' => 'required', 'autocomplete' => 'off', 'spellcheck' => 'false']))
                    . $this->options() . $this->confirmationFields($context, 'start_') . '<button type="submit">Check and update</button>') . '</section>';
        } else {
            $html .= '<p class="hint">A package larger than the upload limit of this host (' . Html::e((string) ini_get('upload_max_filesize')) . ') can be put into <code>' . Html::e($this->updates()) . '</code> by FTP; it is then offered here.</p>';
        }
        if ($pointer !== null && $pointer['previous'] !== null && Releases::usable($home, $pointer['previous'])) {
            $html .= '<section class="block"><h3>Go back</h3><p>Makes version ' . Html::e($pointer['previous']) . ' the active one again. The data stays as it is.</p>'
                . ($this->services->twoFactor->fileExists() ? '<p class="flash warning">The second factor is on. A version from before it knows nothing of the file <code>two-factor.json</code>: after going back, the login asks for the password only. The file stays, so the second factor is on again as soon as a version that knows it is active.</p>' : '')
                . View::form($context, '/system/update/rollback', $this->confirmationFields($context, 'back_') . '<button type="submit" class="danger">Go back to ' . Html::e($pointer['previous']) . '</button>') . '</section>';
        }

        return $html;
    }

    /** The password, and the code where the second factor is on: asked before an update and a roll-back. */
    private function confirmationFields(Context $context, string $prefix): string
    {
        $fields = View::field($prefix . 'password', 'Your password', 'password', '', ['required' => 'required', 'autocomplete' => 'current-password']);

        return $this->asksForTheCode($context->user() ?? '')
            ? $fields . View::field($prefix . 'code', 'Code of the app, or a recovery code', 'text', '', ['required' => 'required', 'autocomplete' => 'one-time-code', 'spellcheck' => 'false'])
            : $fields;
    }

    private function asksForTheCode(string $user): bool
    {
        try {
            return $this->services->twoFactor->isOn($user);
        } catch (TwoFactorException) {
            return true;   // a damaged file does not open the way: the check says what is wrong
        }
    }

    /** The refusal of an update or a roll-back that is not confirmed, or null. */
    private function unconfirmed(Context $context, string $prefix): ?Response
    {
        $user = $context->user() ?? '';
        $check = new Confirmation($this->services);
        $refused = $this->asksForTheCode($user)
            ? $check->passwordAndCode($context, $user, $prefix, 'before an update')
            : $check->password($context, $user, $prefix . 'password', 'before an update');

        return $refused === null ? null : $this->back($context, 'error', $refused[0]);
    }

    /** The two choices of an update: an older version, and no request to the own address to check the new one. */
    private function options(): string
    {
        return '<div class="field check"><label><input type="checkbox" name="downgrade" value="1"> Allow an older version than the installed one</label></div>'
            . '<div class="field check"><label><input type="checkbox" name="skipcheck" value="1"> Do not start the new version to check it</label>'
            . '<p class="hint">Normally the new version is asked once, through this site\'s own address, and the update is taken back if it does not answer. Tick this on a host that cannot reach its own address (the update then reports "no answer"). Nothing is taken back by itself afterwards: if this page does not open, go back with <code>php bin/threadsafe update --rollback</code> or by writing the previous release into <code>current.php</code>.</p></div>';
    }

    private function runPanel(Context $context, Run $run): string
    {
        $state = $run->state;
        if ($run->status === RunStatus::Running) {
            return '<div id="run" data-tick-url="' . Html::e($context->urls->to('/system/update/tick')) . '">'
                . '<p>Updating to version <strong>' . Html::e((string) ($state['version'] ?: '?')) . '</strong>. Keep this page open; the update works in steps. Nothing is switched before the package is unpacked and checked.</p>'
                . '<progress id="run-progress" max="100" value="' . $this->percent($run) . '">' . $this->percent($run) . ' %</progress>'
                . '<p id="run-label" class="hint" aria-live="polite">' . Html::e((string) $run->progress) . '</p><p id="run-note" class="hint"></p>'
                . '<div class="actions" id="run-actions">' . View::form($context, '/system/update/tick', '<button type="submit">Do the next step</button>', 'inline') . '</div></div>';
        }
        if ($run->status === RunStatus::Failed) {
            return '<p class="flash error" role="alert">The update did not go on: ' . Html::e((string) $run->error) . '</p>'
                . '<p>The installation is as it was. Fix the cause, and try again or give it up.</p><div class="actions">'
                . View::form($context, '/system/update/retry', '<button type="submit">Try again</button>', 'inline') . ' '
                . View::form($context, '/system/update/discard', '<button type="submit" class="secondary">Give it up</button>', 'inline') . '</div>';
        }
        $result = (array) ($state['result'] ?? []);
        $body = ($result['rolledBack'] ?? false)
            ? $this->takenBack($result)
            : '<p class="flash ok">Updated from <strong>' . Html::e((string) ($result['from'] ?? '?')) . '</strong> to <strong>' . Html::e((string) ($result['to'] ?? '?')) . '</strong>.</p><p>' . Html::e((string) ($result['message'] ?? '')) . '</p>'
                . (($result['health'] ?? '') === HealthResult::SKIPPED ? '<p class="flash warning">The new version could not be started to check it. If this page does not open after you leave it, go back with <code>php bin/threadsafe update --rollback</code>, or write the previous release into <code>current.php</code>.</p>' : '')
                . '<p>The previous release is kept for a roll-back. If you use threadsafe-restore.php, make a new one from the page "Restore".</p>';

        return $body . '<div class="actions">' . View::form($context, '/system/update/discard', '<button type="submit" class="secondary">Close</button>', 'inline') . '</div>';
    }

    /**
     * An update that was taken back, as one card: what happened and that nothing is lost, what the check reported (set apart, as it was said), the cause in
     * plain words, and the way on in a part that opens on request.
     *
     * @param array<string, mixed> $result
     */
    private function takenBack(array $result): string
    {
        $message = (string) ($result['message'] ?? '');
        $diagnosis = Diagnosis::explain($message);
        $steps = '';
        foreach ($diagnosis['steps'] as $step) {
            $steps .= '<li>' . self::rich($step) . '</li>';
        }

        return '<section class="failure" role="alert"><div class="failure-head">' . Html::symbol('error') . '<div>'
            . '<h3>Version <strong>' . Html::e((string) ($result['to'] ?? '?')) . '</strong> did not start, so it was taken back</h3>'
            . '<p>Version <strong>' . Html::e((string) ($result['from'] ?? '?')) . '</strong> is active again, with the state files as they were. Nothing is lost.</p></div></div>'
            . '<div class="failure-reason"><span class="failure-label">What the check reported</span><code>' . Html::e($message) . '</code></div>'
            . '<p class="failure-cause">' . Html::e($diagnosis['cause']) . '</p>'
            . '<details class="failure-help"><summary>What you can do</summary><ol>' . $steps . '</ol></details></section>';
    }

    /** Text of the diagnosis as HTML: escaped, with `code` and **bold** from their marks. */
    private static function rich(string $text): string
    {
        $html = Html::e($text);
        $html = (string) preg_replace('/`([^`]+)`/', '<code>$1</code>', $html);

        return (string) preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $html);
    }

    /** What is known about a newer release, and the button that asks now. */
    private function newestBlock(Context $context): string
    {
        $newest = new NewestRelease($this->services->data);
        $newer = $newest->newer();
        $home = $this->home();
        $text = '<section class="block"><h3>A newer release</h3>';
        $text .= $newer !== null
            ? '<p class="flash warning"><strong>ThreadSafe ' . Html::e($newer) . ' is available.</strong> <a href="' . Html::e(NewestRelease::notes($newer)) . '" rel="noreferrer" target="_blank">What is new</a></p>'
            : '<p class="hint">No newer release is known.</p>';
        // the button only where what it fetches could be checked and installed
        if ($newer !== null && $home !== null && $this->publicKeys !== [] && Signature::available() && NewestRelease::possible() && $this->latest() === null && is_writable($home)) {
            $text .= View::form($context, '/system/update/fetch', '<p>ThreadSafe downloads the release from GitHub and uses it only if its signature fits.</p>'
                . $this->confirmationFields($context, 'fetch_') . '<button type="submit">Get ' . Html::e($newer) . ' and check it</button>');
        }
        if (!NewestRelease::possible()) {
            return $text . '<p class="hint">This PHP may not open addresses (allow_url_fopen is off), so ThreadSafe cannot look for a newer version.</p></section>';
        }

        return $text . '<div class="actions">' . View::form($context, '/system/update/check', '<button type="submit" class="secondary">Check for a newer version</button>', 'inline') . '</div></section>';
    }

    // ------------------------------------------------------------------------------------------------- actions

    /**
     * Downloads the newest release that is known, with its signature, and starts the update with it.
     *
     * @param array<string, string> $params
     */
    public function fetch(Context $context, array $params = []): Response
    {
        if (($refused = $this->unconfirmed($context, 'fetch_')) !== null) {
            return $refused;
        }
        $version = (new NewestRelease($this->services->data))->newer();
        if ($version === null || $this->publicKeys === []) {
            return $this->back($context, 'error', 'There is nothing to fetch.');
        }
        if ($this->latest() !== null) {
            return $this->back($context, 'error', 'An update is open already. Finish or give it up first.');
        }
        try {
            $release = ($this->fetch ?? new Fetch())->release($version);
        } catch (UpdateException $e) {
            return $this->back($context, 'error', $e->getMessage());
        }
        if (!is_dir($this->updates()) && !@mkdir($this->updates(), 0700, true) && !is_dir($this->updates())) {
            return $this->back($context, 'error', 'Cannot create the directory ' . $this->updates() . '.');
        }
        $target = $this->updates() . '/upload-' . bin2hex(random_bytes(6)) . '.zip';
        if (file_put_contents($target, $release['package']) !== strlen($release['package'])) {
            @unlink($target);

            return $this->back($context, 'error', 'The package cannot be stored in ' . $this->updates() . '.');
        }
        @chmod($target, 0600);
        // an older release is signed too: what arrived must be the version that was asked for
        try {
            $arrived = InstallPackage::open($target)->manifest->version;
        } catch (InstallException) {
            $arrived = null;
        }
        if ($arrived !== $version) {
            @unlink($target);

            return $this->back($context, 'error', 'What GitHub delivered is not version ' . $version . '. It was not used.');
        }
        $this->audit($context, 'update.fetched', ['version' => $version]);

        return $this->begin($context, $target, substr($release['signature'], 0, self::SIGNATURE_LIMIT), true);
    }

    /**
     * Asks GitHub now.
     *
     * @param array<string, string> $params
     */
    public function check(Context $context, array $params = []): Response
    {
        $newest = new NewestRelease($this->services->data);
        if (!$newest->ask(time())) {
            return $this->back($context, 'error', 'GitHub gave no answer that says which release is the newest.');
        }
        $newer = $newest->newer();

        return $this->back($context, 'success', $newer === null ? 'There is no newer version.' : "ThreadSafe $newer is available.");
    }

    /**
     * @param array<string, string> $params
     */
    public function upload(Context $context, array $params = []): Response
    {
        if (($refused = $this->unconfirmed($context, 'upload_')) !== null) {
            return $refused;
        }
        $file = $context->request->files['package'] ?? null;
        if ($file === null || $file['error'] !== UPLOAD_ERR_OK) {
            return $this->back($context, 'error', $file === null ? 'No file arrived.' : $this->uploadError($file['error']));
        }
        if ($file['size'] > self::UPLOAD_LIMIT) {
            return $this->back($context, 'error', 'The file is larger than ' . SpaceCheck::format(self::UPLOAD_LIMIT) . '; put it into ' . $this->updates() . ' by FTP.');
        }
        $signature = null;
        if ($this->publicKeys !== []) {
            $sig = $context->request->files['signature'] ?? null;
            if ($sig === null || $sig['error'] !== UPLOAD_ERR_OK) {
                return $this->back($context, 'error', 'The signature is missing: the file of the release whose name ends in .zip.sig.');
            }
            $signature = (string) @file_get_contents($sig['tmp_name'], false, null, 0, self::SIGNATURE_LIMIT);
        }
        if (!is_dir($this->updates()) && !@mkdir($this->updates(), 0700, true) && !is_dir($this->updates())) {
            return $this->back($context, 'error', 'Cannot create the directory ' . $this->updates() . '.');
        }
        $target = $this->updates() . '/upload-' . bin2hex(random_bytes(6)) . '.zip';
        if (!($this->move)($file['tmp_name'], $target)) {
            return $this->back($context, 'error', 'The uploaded file cannot be stored in ' . $this->updates() . '.');
        }
        @chmod($target, 0600);

        return $this->begin($context, $target, $signature, true);
    }

    /**
     * @param array<string, string> $params
     */
    public function start(Context $context, array $params = []): Response
    {
        if (($refused = $this->unconfirmed($context, 'start_')) !== null) {
            return $refused;
        }
        $name = basename((string) $context->request->post('file'));
        $path = $this->updates() . '/' . $name;
        if (preg_match('/^[A-Za-z0-9._-]+\.zip$/', $name) !== 1 || !is_file($path)) {
            return $this->back($context, 'error', 'Choose one of the packages in ' . $this->updates() . '.');
        }

        return $this->begin($context, $path);
    }

    /**
     * @param string|null $signature what was uploaded with the package; null: the `.sig` file beside it
     * @param bool $remove whether a package that is refused here is removed again
     */
    private function begin(Context $context, string $path, ?string $signature = null, bool $remove = false): Response
    {
        $home = $this->home();
        if ($home === null) {
            return $this->back($context, 'error', 'This installation is not from a release; there is nothing to update from a package.');
        }
        if ($this->latest() !== null) {
            return $this->back($context, 'error', 'An update is open already. Finish or give it up first.');
        }
        $request = $context->request;
        if ($this->publicKeys === []) {
            $sha256 = (string) $request->post('sha256');
        } else {
            $sha256 = (string) hash_file('sha256', $path);
            $signature ??= (string) @file_get_contents("$path.sig", false, null, 0, self::SIGNATURE_LIMIT);
            $refused = match (true) {
                !Signature::available() => 'This PHP has no sodium extension and cannot check a signature. Use the command threadsafe update.',
                $signature === '' => 'The signature is missing: put the file ' . basename($path) . '.sig beside the package.',
                !Signature::fits($sha256, $signature, $this->publicKeys) => 'The signature does not fit this package. It was not used; nothing was changed.',
                default => null,
            };
            if ($refused !== null) {
                if ($remove) {
                    @unlink($path);
                }

                return $this->back($context, 'error', $refused);
            }
        }
        // the run hashes the file again and compares: what is unpacked is what was checked here
        $task = new UpdateRun();
        try {
            $run = $this->store()->create($task->id(), $task->initialState([
                'file' => $path,
                'sha256' => $sha256,
                'home' => $home,
                'data' => $this->services->data,
                'allowDowngrade' => $request->post('downgrade') === '1',
                'skipHealthCheck' => $request->post('skipcheck') === '1',
            ]));
        } catch (Throwable $e) {
            return $this->back($context, 'error', $e->getMessage());
        }
        $this->audit($context, 'update.started', ['run' => $run->id, 'file' => basename($path)]);

        return Response::redirect($context->urls->to('/system', ['tab' => 'update']));
    }

    /**
     * One tick for the script of the page, as JSON.
     *
     * @param array<string, string> $params
     */
    public function tick(Context $context, array $params = []): Response
    {
        $run = $this->latest();
        $json = $context->request->post('format') === 'json' || $context->request->header('x-csrf-token') !== null;
        if ($run === null || $run->status !== RunStatus::Running) {
            return $json ? Response::json(['status' => 'finished']) : Response::redirect($context->urls->to('/system', ['tab' => 'update']));
        }
        $answer = ['status' => 'running'];
        try {
            $run = $this->executor($context)->execute($run->id, 1);
        } catch (EngineException $e) {
            $answer = $e->isBusy() ? ['status' => 'busy', 'label' => 'Another request is working on the update; waiting.'] : ['status' => 'failed', 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            $this->audit($context, 'update.failed', ['run' => $run->id, 'reason' => $e->getMessage()]);
            $answer = ['status' => 'failed', 'error' => $e->getMessage()];
        }
        $run = $this->store()->load($run->id);
        if ($run->status === RunStatus::Finished) {
            $result = (array) ($run->state['result'] ?? []);
            $this->audit($context, ($result['rolledBack'] ?? false) ? 'update.rolled_back' : 'update.applied', ['from' => (string) ($result['from'] ?? ''), 'to' => (string) ($result['to'] ?? ''), 'health' => (string) ($result['health'] ?? '')]);
            $answer = ['status' => 'finished'];
        }
        $answer += ['percent' => $this->percent($run), 'label' => (string) $run->progress];

        return $json ? Response::json($answer) : Response::redirect($context->urls->to('/system', ['tab' => 'update']));
    }

    /**
     * @param array<string, string> $params
     */
    public function retry(Context $context, array $params = []): Response
    {
        $run = $this->latest();
        if ($run !== null && $run->status === RunStatus::Failed) {
            $this->executor($context)->retry($run->id);
        }

        return Response::redirect($context->urls->to('/system', ['tab' => 'update']));
    }

    /**
     * @param array<string, string> $params
     */
    public function discard(Context $context, array $params = []): Response
    {
        $run = $this->latest();
        $home = $this->home();
        if ($run !== null && $run->status !== RunStatus::Running) {
            $this->store()->delete($run->id);
            if ($home !== null && $run->status === RunStatus::Failed) {
                foreach (Releases::all($home) as $name) {
                    if (str_ends_with($name, '.partial')) {
                        Releases::remove($home, $name);
                    }
                }
            }
            if (is_string($run->state['file'] ?? null) && $run->status === RunStatus::Failed && str_starts_with((string) $run->state['file'], $this->updates() . '/upload-')) {
                @unlink((string) $run->state['file']);
            }
        }

        return Response::redirect($context->urls->to('/system', ['tab' => 'update']));
    }

    /**
     * @param array<string, string> $params
     */
    public function rollback(Context $context, array $params = []): Response
    {
        $home = $this->home();
        if ($home === null) {
            return $this->back($context, 'error', 'This installation is not from a release.');
        }
        if (($refused = $this->unconfirmed($context, 'back_')) !== null) {
            return $refused;
        }
        try {
            $done = Rollback::run($home, $this->services->data);
        } catch (UpdateException $e) {
            return $this->back($context, 'error', $e->getMessage());
        }
        $this->audit($context, 'update.rolled_back', ['from' => $done['from'], 'to' => $done['to'], 'by' => 'hand']);

        return $this->back($context, 'ok', 'Version ' . $done['to'] . ' is active again.');
    }

    // ------------------------------------------------------------------------------------------------- helpers

    private function executor(Context $context): Executor
    {
        $request = $context->request;
        $host = $request->header('host') ?? '';
        $address = ($request->https ? 'https' : 'http') . '://' . $host . $context->urls->base;
        $health = $this->health ?? static function (string $home, string $data, string $version) use ($address, $host): HealthResult {
            return $host === '' ? HealthResult::skipped('The address of this site is not known.') : (new HttpHealthCheck($address, $host))->check($data, $version);
        };

        return new Executor($this->store(), new UpdateRun($health, $this->services->clock), $this->services->budgets ?? Budget::forThisProcess(...));
    }

    private function latest(): ?Run
    {
        $runs = $this->store()->all('update');

        return $runs === [] ? null : $runs[array_key_last($runs)];
    }

    private function percent(Run $run): int
    {
        if ($run->status === RunStatus::Finished) {
            return 100;
        }
        $state = $run->state;
        $ratio = (int) ($state['expected'] ?? 0) > 0 ? min(1.0, (int) ($state['files'] ?? 0) / (int) $state['expected']) : 0.0;

        return match ($state['phase'] ?? 'verify') {
            'extract' => (int) round(5 + 85 * $ratio),
            'switch' => 95,
            default => 2,
        };
    }

    private function uploadError(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than the host allows to upload (' . ini_get('upload_max_filesize') . '). Put it into ' . $this->updates() . ' by FTP.',
            UPLOAD_ERR_NO_FILE => 'No file was chosen.',
            UPLOAD_ERR_PARTIAL => 'The file arrived only in part; try again.',
            default => 'The upload failed (PHP error ' . $code . ').',
        };
    }

    private function back(Context $context, string $type, string $message): Response
    {
        $context->flash($type, $message);

        return Response::redirect($context->urls->to('/system', ['tab' => 'update']));
    }

    /**
     * @param array<string, string> $details
     */
    private function audit(Context $context, string $event, array $details): void
    {
        $this->services->audit->record($event, $context->user() ?? '-', $context->request->remoteAddress, $details);
    }
}
