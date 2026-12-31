<?php

declare(strict_types=1);

namespace ThreadSafe\Admin;

use ThreadSafe\App\Detection;
use ThreadSafe\App\BackupService;
use ThreadSafe\App\Overview;
use ThreadSafe\App\ProfileService;
use ThreadSafe\Backup\Filters;
use ThreadSafe\Core\Exception\GuardFailed;
use ThreadSafe\Core\Paths;
use ThreadSafe\Database\DatabaseSettings;
use ThreadSafe\Engine\RunStore;
use ThreadSafe\Plugin\PluginRegistry;
use ThreadSafe\Profile\ProfileException;
use ThreadSafe\Profile\ProfileStore;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Profile\TestReport;
use ThreadSafe\Storage\SpaceCheck;
use ThreadSafe\Web\Html;
use ThreadSafe\Web\Response;

/**
 * The pages for the site profiles (docs/PHASE4.md 3.5): list, create, edit, look at, test, remove. Everything that touches a
 * profile goes through {@see ProfileService}, which the command `profile` uses as well.
 */
final class ProfileController
{
    /** The choice of the website type that asks the directory (`ProfileService::autodetect()`). */
    private const string AUTO = 'auto';

    /** The sections of the page of a profile: id => name. The first is the one that opens without `?tab=`. */
    private const array TABS = ['backups' => 'Backups', 'retention' => 'Retention', 'settings' => 'Settings'];

    private ?ProfileService $profiles;

    /**
     * @param ProfileService|null $profiles for tests; by default the service on the profiles of the data directory
     */
    public function __construct(private readonly Services $services, ?ProfileService $profiles = null)
    {
        $this->profiles = $profiles;
    }

    /**
     * The list of the profiles is the dashboard; an old address and a bookmark lead there.
     *
     * @param array<string, string> $params
     */
    public function index(Context $context, array $params = []): Response
    {
        return Response::redirect($context->urls->to('/'));
    }

    /**
     * The cards for the profile files that cannot be read, for the dashboard: the name of the file and what is wrong with it.
     */
    public function damagedCards(): string
    {
        $cards = '';
        foreach ($this->service()->listing()['damaged'] as $id) {
            $cards .= '<article class="card profile problem"><header><div class="card-title"><h2>' . Html::e($id) . '</h2></div></header>'
                . '<p class="flash error">The file of this profile is damaged: ' . Html::e($this->damage($id)) . '</p></article>';
        }

        return $cards;
    }

    /** A path as HTML that may break after a slash, so that a long one wraps between its parts and not in the middle of a name. */
    private static function breakable(string $path): string
    {
        return str_replace('/', '/<wbr>', Html::e($path));
    }

    /**
     * @param array<string, string> $params
     */
    public function show(Context $context, array $params): Response
    {
        $profile = $this->find($params['id'] ?? '');
        if ($profile === null) {
            return $this->missing($context);
        }

        $database = $profile->database === null
            ? 'read from the site\'s own configuration (or none)'
            : sprintf('%s@%s:%d/%s, prefix "%s", PHP interface %s, password hidden', $profile->database->user, $profile->database->host, $profile->database->port, $profile->database->name, $profile->database->prefix, $profile->database->driver);
        $rows = $profile->remote !== null ? [
            'Agent' => $profile->remote->url . ', fingerprint of the secret ' . implode('-', str_split($profile->remote->fingerprint(), 4)) . ($profile->remote->plainHttp ? ', plain http accepted' : ''),
            'On the site' => 'what is backed up, the database, what is left out and the keys are set there (the page "The agent" of the tool)',
            'Note' => $profile->note === '' ? '-' : $profile->note,
        ] : [
            'Database' => $database,
            'Filters' => ($profile->useDefaultFilters ? 'the defaults of the type' : 'no defaults')
                . ($profile->excludePaths === [] ? '' : ', also leaving out ' . implode(', ', $profile->excludePaths))
                . ($profile->prefixTablesOnly ? '; only the tables with the table prefix' : ''),
            'Structure only' => $profile->structureOnlyTables === [] ? '-' : implode(', ', $profile->structureOnlyTables),
            'Encryption' => $profile->encryption === null ? 'none' : 'for ' . count($profile->encryption->recipients) . ' public key' . (count($profile->encryption->recipients) === 1 ? '' : 's') . ' (' . implode(', ', array_map(static fn (string $key): string => substr($key, 0, 12) . '...' . substr($key, -6), $profile->encryption->recipients)) . ')',
            'Archives' => 'compression ' . $profile->compression . ($profile->partSize === null ? ', one archive' : ', parts of ' . round($profile->partSize / 1048576) . ' MB'),
            'Note' => $profile->note === '' ? '-' : $profile->note,
        ];
        $id = $profile->id;
        $card = $this->overview()->forProfile($profile);
        $level = (string) $card['level'];

        // the head, always there: the type and the state, the paths and what needs a look
        $warnings = '';
        if ($card['warnings'] !== []) {
            $warnings = '<ul class="warnings">';
            foreach ($card['warnings'] as $warning) {
                $warnings .= '<li class="' . Html::e((string) $warning['level']) . '"><strong>' . ($warning['level'] === Overview::PROBLEM ? 'Problem' : 'Warning') . '</strong> ' . Html::e((string) $warning['text']) . '</li>';
            }
            $warnings .= '</ul>';
        }
        $summary = '<section class="card profile-summary ' . Html::e($profile->inactive ? 'inactive' : $level) . '"><div class="badges"><span class="badge">' . Html::e(TypeFilter::title(PluginRegistry::load(), $profile->type)) . '</span>'
            . ($profile->inactive
                ? '<span class="badge inactive">Inactive</span></div>'
                : '<span class="badge ' . Html::e($level) . '">' . Html::e(Overview::label($level)) . '</span></div>')
            . '<dl class="facts">' . self::siteFact($profile) . self::fact('Backups', '<code class="path">' . self::breakable($profile->storage) . '</code>') . '</dl>'
            . $warnings . '</section>';

        // the one main action: back up now, or follow the run that is going
        /** @var \ThreadSafe\Engine\Run|null $run */
        $run = $card['run'] ?? null;
        $state = $card['runState'] ?? null;
        $backUp = $run !== null && ($state === 'active' || $state === 'interrupted')
            ? '<a class="button" href="' . Html::e($context->urls->to('/runs/' . $run->id)) . '">' . ($state === 'active' ? 'Follow the backup' : 'Continue the backup') . '</a>'
            : View::form($context, "/profiles/$id/backup", '<button type="submit">Back up now</button>', 'inline');
        $pencil = '<a class="icon-button" href="' . Html::e($context->urls->to("/profiles/$id/edit")) . '" title="Edit profile" aria-label="Edit profile ' . Html::e($profile->name) . '">' . Icons::svg('edit') . '</a>';

        $tab = Tabs::current($context, self::TABS);
        $backups = new BackupController($this->services);
        $catalog = new CatalogController($this->services);
        if ($tab === 'retention') {
            $content = (new RetentionController($this->services))->box($context, $profile);
        } elseif ($tab === 'settings') {
            $facts = '';
            foreach ($rows as $label => $value) {
                $facts .= self::fact($label, Html::e($value));
            }
            $content = '<section class="block"><h2>Settings</h2><dl class="facts roomy">' . $facts . '</dl>'
                . '<div class="actions"><a class="button secondary" href="' . Html::e($context->urls->to("/profiles/$id/edit")) . '">Edit</a> '
                . View::form($context, "/profiles/$id/test", '<button type="submit" class="secondary">Test the connection</button>', 'inline') . ' '
                . View::form($context, "/profiles/$id/active", '<input type="hidden" name="active" value="' . ($profile->inactive ? '1' : '0') . '"><button type="submit" class="secondary">' . ($profile->inactive ? 'Make active' : 'Make inactive') . '</button>', 'inline')
                . ($profile->remote === null ? ' <a class="button secondary" href="' . Html::e($context->urls->to("/profiles/$id/keys")) . '">Keys</a>' : '') . '</div></section>'
                . '<section class="block"><h2>Remove</h2><p class="hint">Takes the profile out of ThreadSafe; its backups stay on disk (the next page asks what to do with them).</p>'
                . '<p><a class="button danger" href="' . Html::e($context->urls->to("/profiles/$id/delete")) . '">Remove the profile</a></p></section>';
        } else {
            $content = $backups->runsBox($context, $id) . $catalog->checksBox($context, $id)
                . '<details class="form-section start-options"><summary><h2>Back up with options</h2><span class="summary-value">a passphrase for this backup, skip the check of the room</span></summary><div class="form-section-body">' . $backups->startForm($context, $id) . '</div></details>'
                . '<h2>Backups</h2>' . $catalog->table($context, $id);
        }

        return View::page($context, $profile->name, $summary . Tabs::render($context, "/profiles/$id", self::TABS, $tab, 'Sections of the profile') . $content, '/', 200, $backUp, $pencil);
    }

    /** Where the site is: its directory, or, for a site that an agent backs up, the address of the agent. */
    private static function siteFact(SiteProfile $profile): string
    {
        return $profile->remote === null
            ? self::fact('Site', '<code class="path">' . self::breakable($profile->path) . '</code>')
            : self::fact('Agent', '<code class="path">' . self::breakable($profile->remote->url) . '</code>');
    }

    /** A label and its value in one line (the facts of a card and of the head of a profile). */
    private static function fact(string $label, string $value): string
    {
        return '<div class="fact wide"><dt>' . Html::e($label) . '</dt><dd>' . $value . '</dd></div>';
    }

    private function overview(): Overview
    {
        $data = $this->services->data;
        $store = new ProfileStore($data . '/profiles');
        $runs = new RunStore($data . '/runs');

        return new Overview($store, $runs, new BackupService($store, PluginRegistry::load(), $runs, $data, $this->services->budgets, $this->services->clock), (int) $this->services->config->get('dashboard.warnAfterDays'), $this->services->clock);
    }

    /**
     * @param array<string, string> $params
     */
    public function newForm(Context $context, array $params = []): Response
    {
        return $this->form($context, null, ProfileForm::defaults(self::AUTO));
    }

    /**
     * @param array<string, string> $params
     */
    public function create(Context $context, array $params = []): Response
    {
        return $this->submit($context, null);
    }

    /**
     * @param array<string, string> $params
     */
    public function editForm(Context $context, array $params): Response
    {
        $profile = $this->find($params['id'] ?? '');
        if ($profile?->isRemote()) {
            return (new RemoteProfileController($this->services, $this->profiles))->edit($context, $profile);
        }

        return $profile === null ? $this->missing($context) : $this->form($context, $profile, ProfileForm::fromProfile($profile));
    }

    /**
     * @param array<string, string> $params
     */
    public function update(Context $context, array $params): Response
    {
        $profile = $this->find($params['id'] ?? '');
        if ($profile?->isRemote()) {
            return (new RemoteProfileController($this->services, $this->profiles))->update($context, $profile);
        }

        return $profile === null ? $this->missing($context) : $this->submit($context, $profile);
    }

    /**
     * @param array<string, string> $params
     */
    public function test(Context $context, array $params): Response
    {
        $profile = $this->find($params['id'] ?? '');
        if ($profile === null) {
            return $this->missing($context);
        }
        $report = $this->service()->test($profile);
        $this->services->audit->record('profile.tested', $context->user() ?? '-', $context->request->remoteAddress, ['profile' => $profile->id, 'passed' => $report->passed()]);

        return View::page($context, 'Test of ' . $profile->name, View::report($report) . '<p><a href="' . Html::e($context->urls->to('/profiles/' . $profile->id)) . '">Back to the profile</a></p>', '/');
    }

    /**
     * Switches a site off or on (the field `active`: `1` or `0`). The profile is stored without a connection test: the site of a finished project
     * may well not be reachable.
     *
     * @param array<string, string> $params
     */
    public function activate(Context $context, array $params): Response
    {
        $profile = $this->find($params['id'] ?? '');
        if ($profile === null) {
            return $this->missing($context);
        }
        $active = $context->request->post('active') === '1';
        $result = $this->service()->store($profile->with(['inactive' => !$active]), test: false);
        if ($result->stored) {
            $this->services->audit->record($active ? 'profile.activated' : 'profile.deactivated', $context->user() ?? '-', $context->request->remoteAddress, ['profile' => $profile->id]);
        }

        return Response::redirect($context->urls->to('/profiles/' . $profile->id . '?tab=settings'));
    }

    /**
     * Adds the ticked directories, which a backup could not read, to the exclusions of the profile (the table below the warnings of a backup).
     *
     * @param array<string, string> $params
     */
    public function exclude(Context $context, array $params): Response
    {
        $profile = $this->find($params['id'] ?? '');
        if ($profile === null) {
            return $this->missing($context);
        }
        $filters = new Filters($profile->excludePaths);
        $patterns = [];
        foreach (array_keys($context->request->post) as $name) {
            if (str_starts_with((string) $name, UnreadableDirectories::TICK)) {
                $path = UnreadableDirectories::excludable((string) $context->request->post((string) $name));
                if ($path !== null && !$filters->excludes($path, true)) {
                    $patterns[] = '/' . $path;   // the leading slash anchors it at the site root, also a single name
                }
            }
        }
        if ($patterns === []) {
            $context->flash('warning', 'Tick at least one directory first.');
        } elseif (!$profile->isRemote()) {
            $result = $this->service()->store($profile->with(['excludePaths' => [...$profile->excludePaths, ...$patterns]]), test: false);
            if ($result->stored) {
                $this->services->audit->record('profile.excluded', $context->user() ?? '-', $context->request->remoteAddress, ['profile' => $profile->id, 'paths' => implode(', ', $patterns)]);
            }
        }

        // back to where the button was; nothing but a run or a backup of this profile
        $from = (string) $context->request->post('from');
        $back = '/profiles/' . $profile->id . '?tab=settings';
        if (preg_match('/^(run|backup):([A-Za-z0-9_-][A-Za-z0-9._-]*)$/D', $from, $m) === 1) {
            $back = $m[1] === 'run' ? '/runs/' . $m[2] : '/profiles/' . $profile->id . '/backups/' . $m[2];
        }

        return Response::redirect($context->urls->to($back));
    }

    /**
     * @param array<string, string> $params
     */
    public function confirmRemove(Context $context, array $params): Response
    {
        $profile = $this->find($params['id'] ?? '');
        if ($profile === null) {
            return $this->missing($context);
        }

        $unreadable = false;
        try {
            $entries = (new CatalogController($this->services))->service()->backups($profile->id);
        } catch (\Throwable) {
            $entries = [];   // the storage cannot be read: the profile can still be removed, its backups stay
            $unreadable = true;
        }
        $bytes = 0;
        foreach ($entries as $entry) {
            $bytes += $entry->sidecar?->size() ?? 0;
        }
        $choice = $entries === []
            ? ''
            : '<div class="field check"><label><input type="checkbox" name="delete_backups" value="1"> Also delete its ' . count($entries) . ' backup' . (count($entries) === 1 ? '' : 's') . ' (' . Html::e(SpaceCheck::format($bytes)) . ')</label>'
                . '<p class="hint">This cannot be undone. Without the tick the backups stay where they are.</p></div>';

        $body = '<p>Remove the profile <strong>' . Html::e($profile->name) . '</strong>?</p>'
            . '<p>' . ($profile->remote === null ? 'The site <code>' . Html::e($profile->path) . '</code>' : 'The site and its agent') . ' is not touched. ' . match (true) {
                $entries !== [] => 'Its backups in <code>' . Html::e($profile->storage) . '</code> stay where they are unless you tick <em>Also delete its ' . count($entries) . ' backup' . (count($entries) === 1 ? '' : 's') . '</em> below.',
                $unreadable => 'The storage <code>' . Html::e($profile->storage) . '</code> cannot be read from here, so there is nothing to choose: whatever is in it stays where it is.',
                default => 'ThreadSafe finds no backups of this profile in <code>' . Html::e($profile->storage) . '</code>, so there is no box to tick; a file that is in it anyway stays where it is.',
            } . '</p>'
            . View::form($context, '/profiles/' . $profile->id . '/delete', $choice . '<button type="submit" class="danger">Remove the profile</button> <a href="' . Html::e($context->urls->to('/profiles/' . $profile->id)) . '">Cancel</a>');

        return View::page($context, 'Remove ' . $profile->name, $body, '/');
    }

    /**
     * @param array<string, string> $params
     */
    public function remove(Context $context, array $params): Response
    {
        $profile = $this->find($params['id'] ?? '');
        if ($profile === null) {
            return $this->missing($context);
        }
        $deleted = null;
        if ($context->request->post('delete_backups') === '1') {
            try {
                $deleted = (new CatalogController($this->services))->service()->deleteAll($profile->id);
            } catch (GuardFailed $e) {
                $context->flash('error', $e->getMessage());

                return Response::redirect($context->urls->to('/profiles/' . $profile->id . '/delete'));
            }
        }
        $this->service()->remove($profile->id);
        $this->services->audit->record('profile.removed', $context->user() ?? '-', $context->request->remoteAddress, ['profile' => $profile->id, 'backupsDeleted' => $deleted]);
        $context->flash('ok', 'The profile "' . $profile->name . '" was removed. ' . ($deleted === null ? 'Its backups stay where they are.' : ($deleted . ' backup' . ($deleted === 1 ? '' : 's') . ' deleted.')));

        return Response::redirect($context->urls->to('/'));
    }

    // ------------------------------------------------------------------------------------------------- the form

    /**
     * The three buttons of the form: look at the site, test, save.
     */
    private function submit(Context $context, ?SiteProfile $current): Response
    {
        $request = $context->request;
        $values = ProfileForm::fromRequest($request);
        $action = (string) $request->post('action');
        $password = (string) $request->post('db_password');

        $detection = null;
        $report = null;
        $messages = [];

        // "Detect from the site": the type is the first specific one that recognises the directory, else any website
        if ($values['type'] === self::AUTO) {
            if (trim($values['path']) === '') {
                return $this->form($context, $current, $values, ['Enter the directory of the site: the website type is detected from it.'], null, null, 400);
            }
            try {
                [$values['type'], $detection] = $this->service()->autodetect(trim($values['path']));
            } catch (ProfileException $e) {
                return $this->form($context, $current, $values, [$e->getMessage()], null, null, 400);
            }
        }

        if ($action === 'detect') {
            try {
                $detection ??= $this->service()->detect($values['type'], trim($values['path']));
                $values = $this->proposals($values, $detection, $current);
            } catch (ProfileException $e) {
                $messages[] = $e->getMessage();
            }

            return $this->form($context, $current, $values, $messages, $detection, null, $messages === [] ? 200 : 400);
        }

        ['data' => $data, 'errors' => $errors] = ProfileForm::toData($values, $password, $current, $this->storageBase());
        $profile = null;
        if ($errors === []) {
            try {
                if ($current === null) {
                    $this->service()->assertFreeId((string) $data['id']);
                }
                $profile = SiteProfile::fromArray($data);
            } catch (ProfileException $e) {
                $errors[] = $e->getMessage();
            }
        }
        if ($profile === null) {
            return $this->form($context, $current, $values, $errors, null, null, 400);
        }

        if ($action === 'test') {
            return $this->form($context, $current, $values, [], null, $this->service()->test($profile));
        }

        $skip = $request->post('skip_test') === '1';
        $result = $this->service()->store($profile, test: !$skip);
        $report = $result->report;
        if ($result->rejectedByTest()) {
            return $this->form($context, $current, $values, ['The profile was not stored because it cannot be backed up as it is. Fix the problems below, or tick "Save without testing" to store it anyway.'], null, $report, 400);
        }
        if ($result->error !== null) {
            return $this->form($context, $current, $values, [$result->error], null, $report, 500);
        }

        $this->services->audit->record($current === null ? 'profile.created' : 'profile.changed', $context->user() ?? '-', $request->remoteAddress, ['profile' => $profile->id, 'type' => $profile->type, 'tested' => !$skip]);
        $context->flash('ok', 'The profile "' . $profile->name . '" was ' . ($current === null ? 'created' : 'saved') . '.');

        return Response::redirect($context->urls->to('/profiles/' . $profile->id));
    }

    /**
     * Suggestions after a look at the site: an id and a name from the directory name, if the person has not chosen any.
     *
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    private function proposals(array $values, Detection $detection, ?SiteProfile $current): array
    {
        if ($current === null && trim($values['id']) === '') {
            $slug = trim((string) preg_replace('/[^a-z0-9_-]+/', '-', strtolower(basename($detection->root))), '-_');
            $values['id'] = substr($slug === '' ? 'site' : $slug, 0, 40);
        }

        return $values;
    }

    /**
     * @param array<string, string> $values
     * @param list<string>          $messages
     */
    private function form(Context $context, ?SiteProfile $current, array $values, array $messages = [], ?Detection $detection = null, ?TestReport $report = null, int $status = 200): Response
    {
        $creating = $current === null;
        $types = ($creating ? [self::AUTO => 'Detect from the site (recommended)'] : []) + $this->service()->types();
        $currentId = $current === null ? '' : $current->id;
        $currentName = $current === null ? '' : $current->name;

        $inner = '';
        foreach ($messages as $message) {
            $inner .= '<p class="flash error" role="alert">' . Html::e($message) . '</p>';
        }
        if ($detection !== null) {
            $inner .= $this->detectionBox($detection);
        }
        if ($report !== null) {
            $inner .= '<h2>Test</h2>' . View::report($report);
        }

        // an error shows every section, so that nothing that may have caused it stays folded
        $open = $messages !== [];
        $summary = self::summaries($values);
        // the fields of the database are active only while the access is entered here (the script switches them; without script they are all there)
        $manual = ['data-active-when' => 'db_mode=manual'];
        $manualRequired = $manual + ['data-required-when-active' => '1', 'mark' => '1'];
        $inner .= '<p class="hint required-note">Fields marked <span class="req" aria-hidden="true">*</span><span class="visually-hidden">with a star</span> are required.</p>'
            . '<section class="form-section"><h2>Site</h2>'
            . ($creating ? View::field('id', 'Id', 'text', $values['id'], ['mark' => '1', 'required' => 'required', 'maxlength' => '40', 'autocapitalize' => 'none', 'spellcheck' => 'false'], 'Lower-case letters, digits, hyphens and underscores; part of the names of the backup files. It cannot be changed later.')
                : '<p>Id: <code>' . Html::e($currentId) . '</code></p>')
            . View::field('name', 'Name', 'text', $values['name'], [], 'Shown in the lists; the id if left empty.')
            . View::select('type', 'Website type', $types, $values['type'], '"Detect from the site" looks at the directory and takes PrestaShop 9, Joomla or WordPress if it is one, else any website. PrestaShop 9, Joomla (5 and 6) and WordPress know their own files and read their database from their configuration. Other website is any site: the files of its directory and, if you enter one, a database.')
            . View::field('path', 'Site directory', 'text', $values['path'], ['mark' => '1', 'required' => 'required', 'spellcheck' => 'false'], 'The absolute path of the application on this server.')
            . '<p><button type="submit" name="action" value="detect" class="secondary" formnovalidate>Look at the site</button></p>'
            . View::field('note', 'Note', 'text', $values['note'])
            . '</section><section class="form-section"><h2>Storage</h2>'
            . View::field('storage', 'Storage directory', 'text', $values['storage'], ['placeholder' => $this->storageSuggestion($values['id'] !== '' ? $values['id'] : $currentId), 'spellcheck' => 'false'],
                'Where the backups of this site are kept: an absolute path, best outside the web root. Leave it empty to use the suggestion in grey: the directory of this site in ' . $this->storageBase() . '. A directory in the home of ThreadSafe is removed with it.')
            . View::field('compression', 'Compression', 'text', $values['compression'], ['inputmode' => 'numeric', 'maxlength' => '1'], '0 (store) to 9; 6 is a good balance.')
            . View::field('part_size', 'Part size', 'text', $values['part_size'], ['spellcheck' => 'false'], 'Split archives into parts of this size, e.g. 500M or 2G. Empty = one archive.')
            . '</section>' . self::fold('Database', $summary['database'], $open)
            . View::select('db_mode', 'Access', ['site' => 'Read it from the site\'s own configuration (or the site has none)', 'manual' => 'Enter it here'], $values['db_mode'], 'PrestaShop keeps its database access in app/config/parameters.php, Joomla in configuration.php and WordPress in wp-config.php; reading it from there means no second copy of the password. Types without such a file need the entries below.')
            . View::field('db_host', 'Host', 'text', $values['db_host'], ['spellcheck' => 'false'] + $manual)
            . View::field('db_port', 'Port', 'text', $values['db_port'], ['inputmode' => 'numeric'] + $manual)
            . View::field('db_name', 'Database', 'text', $values['db_name'], ['spellcheck' => 'false'] + $manualRequired)
            . View::field('db_user', 'User', 'text', $values['db_user'], ['autocomplete' => 'off', 'spellcheck' => 'false'] + $manualRequired)
            . View::field('db_password', 'Password', 'password', '', ['autocomplete' => 'new-password'] + $manual, $current?->database !== null ? 'Leave empty to keep the stored password. It is never shown.' : 'Stored in the profile file (mode 0600).')
            . View::field('db_prefix', 'Table prefix', 'text', $values['db_prefix'], ['spellcheck' => 'false'] + $manual)
            . View::select('db_driver', 'PHP interface', array_combine(DatabaseSettings::DRIVERS, DatabaseSettings::DRIVERS), $values['db_driver'], '', $manual)
            . '</div></details>' . self::fold('What to back up', $summary['filters'], $open)
            . View::checkbox('default_filters', 'Use the filters of the website type', $values['default_filters'] === '1', 'The type knows what a backup does not need: caches, logs, temporary files and the tables of statistics. With the tick these are left out; without it nothing is left out except what you list below, and the backup gets larger.')
            . View::textarea('exclude', 'Leave out also', $values['exclude'], 4, 'Paths and patterns relative to the site directory, one per line, e.g. var/cache or *.log. They are left out on top of the filters of the type when the box above is ticked, and on their own when it is not.')
            . View::textarea('structure_only', 'Tables of which only the structure is kept', $values['structure_only'], 3, 'The table is made again empty by a restore: its rows are not backed up. One per line, with or without the table prefix. Like the paths above: on top of the type\'s own list when the box is ticked, on their own when it is not.')
            . View::checkbox('prefix_only', 'Back up only the tables with the table prefix', $values['prefix_only'] === '1', 'Without the tick every table of the database is backed up, also those of another application that shares it; a restore refuses to overwrite one that is there. With the tick, tables, views and triggers without the prefix are left out: check that no module of the site keeps its data in one ("Test" names them).')
            . View::help('How the filters work', '<p>A backup contains everything in the site directory and every table of the database, <strong>minus what is filtered</strong>. There are two lists, and each is the sum of two parts:</p>'
                . '<table><thead><tr><th>Box "Use the filters of the website type"</th><th>Left out of the files</th><th>Only the structure of these tables</th></tr></thead><tbody>'
                . '<tr><td>ticked</td><td>the type\'s paths <strong>and</strong> "Leave out also"</td><td>the type\'s tables <strong>and</strong> yours</td></tr>'
                . '<tr><td>not ticked</td><td>only "Leave out also"</td><td>only yours</td></tr></tbody></table>'
                . '<p>So your own lists always count; the box decides only whether the type\'s lists are added. The type\'s lists are not shown here; "Look at the site" (above) says how many paths and tables they hold. Other website has no lists of its own, so there the box makes no difference. The storage directory is always left out of the files.</p>'
                . '<p><strong>Patterns</strong> for paths: <code>var/cache</code> is that directory and everything below it, <code>*.log</code> a file name at any depth, <code>**/</code> before a pattern any depth, <code>*</code> within one name, <code>**</code> across directories, a trailing <code>/</code> directories only. No <code>..</code>, no absolute paths.</p>')
            . '</div></details>' . self::fold('Automation', $summary['automation'], $open)
            . '<h3>Schedule</h3>'
            . '<p class="hint">Times are read in the time zone ' . Html::e($this->services->config->scheduleZone()->getName()) . ' (System page). Something must call the trigger, see the System page. All schedules together are on the <a href="' . Html::e($context->urls->to('/schedule')) . '">Schedule page</a>.</p>'
            . ScheduleFields::render($values)
            . '<h3>Retention</h3><p class="hint">What is kept in the storage. The newest usable backup and pinned backups are never deleted. Every rule is optional.</p>'
            . View::field('keep', 'Keep at most this many backups', 'text', $values['keep'] ?? '', ['inputmode' => 'numeric'])
            . View::field('max_age_days', 'Delete backups older than this many days', 'text', $values['max_age_days'] ?? '', ['inputmode' => 'numeric'])
            . View::field('max_size', 'Keep the backups under this size together', 'text', $values['max_size'] ?? '', ['spellcheck' => 'false'], 'For example 20G or 500M. The oldest ones are deleted first.')
            . '</div></details>' . self::fold('Encryption', $summary['encryption'], $open)
            . View::textarea('recipients', 'Public keys', $values['recipients'] ?? '', 3, 'Optional. A public key is one line that starts with age1. Backups are encrypted for the keys listed, one per line; only the matching secret keys open them, and this server does not have them. Empty: backups are not encrypted.')
            . ($creating ? '' : '<p><a href="' . Html::e($context->urls->to('/profiles/' . $currentId . '/keys')) . '">Make a key pair</a> (the secret key is shown once; the profile is not saved by following this link)</p>')
            . View::help('Which keys? How do I get them?', $this->keysHelp($creating, $currentId, $context))
            . '</div></details>'
            . '<div class="form-bar"><button type="submit" name="action" value="save">' . ($creating ? 'Test and create' : 'Test and save') . '</button> '
            . '<button type="submit" name="action" value="test" class="secondary">Only test</button> '
            . '<a href="' . Html::e($context->urls->to($creating ? '/' : '/profiles/' . $currentId)) . '">Cancel</a>'
            . '<label class="inline-check" title="A profile that fails its test is not stored, unless you tick this."><input type="checkbox" name="skip_test" value="1"> Save without testing</label></div>';

        $route = $creating ? '/profiles' : '/profiles/' . $currentId;

        return View::page($context, $creating ? 'New profile' : 'Edit ' . $currentName, View::form($context, $route, $inner, 'wide'), '/', $status);
    }

    /**
     * A section of the form that is folded: its name and, in the same line, what it is set to now (so that one sees what is set without
     * opening it). It is closed by `</div></details>`. An error opens it.
     */
    private static function fold(string $title, string $summary, bool $open): string
    {
        return '<details class="form-section"' . ($open ? ' open' : '') . '><summary><h2>' . Html::e($title) . '</h2><span class="summary-value">' . Html::e($summary) . '</span></summary><div class="form-section-body">';
    }

    /**
     * What the folded sections are set to, in a few words, from the values of the form.
     *
     * @param array<string, string> $values
     *
     * @return array{database: string, filters: string, automation: string, encryption: string}
     */
    private static function summaries(array $values): array
    {
        $lines = static fn (string $text): int => count(array_filter(array_map('trim', explode("\n", $text)), static fn (string $line): bool => $line !== ''));

        $database = ($values['db_mode'] ?? 'site') === 'manual'
            ? 'Entered here' . (trim($values['db_name'] ?? '') !== '' ? ': ' . trim($values['db_name']) : '')
            : 'Read from the site';

        $filters = [($values['default_filters'] ?? '1') === '1' ? 'defaults of the type' : 'no defaults'];
        if ($lines($values['exclude'] ?? '') > 0) {
            $filters[] = $lines($values['exclude']) . ' more left out';
        }
        if ($lines($values['structure_only'] ?? '') > 0) {
            $filters[] = $lines($values['structure_only']) . ' tables structure only';
        }
        if (($values['prefix_only'] ?? '0') === '1') {
            $filters[] = 'only the tables with the prefix';
        }

        $automation = ProfileForm::automationSummary($values);

        $keys = $lines($values['recipients'] ?? '');

        return [
            'database' => $database,
            'filters' => implode(', ', $filters),
            'automation' => $automation,
            'encryption' => $keys === 0 ? 'off' : 'for ' . $keys . ' public key' . ($keys === 1 ? '' : 's'),
        ];
    }

    private function detectionBox(Detection $detection): string
    {
        $database = $detection->database === null
            ? 'The type finds no database access in the site; enter it below if the site has a database.'
            : sprintf('The database access is read from the site: "%s" on %s:%d, prefix "%s" (password not shown).', $detection->database->name, $detection->database->host, $detection->database->port, $detection->database->prefix);
        $admin = $detection->site->detail('adminDirectory');

        return '<div class="box"><p><strong>' . Html::e($detection->site->describe()) . '</strong> found in <code>' . Html::e($detection->root) . '</code>'
            . ($admin !== null ? '; back office folder <code>' . Html::e($admin) . '</code>' : '') . '.</p>'
            . '<p>' . Html::e($database) . '</p>'
            . '<p>The type leaves out ' . $detection->excludedPaths . ' paths and keeps only the structure of ' . $detection->structureOnlyTables . ' tables by default.</p></div>';
    }

    // ------------------------------------------------------------------------------------------------- helpers

    /**
     * The help for the public keys: what a key pair is, the ways to get one, and what to do with the two halves. The text of docs/ENCRYPTION.md section 3,
     * in short.
     */
    private function keysHelp(bool $creating, string $profileId, Context $context): string
    {
        $make = $creating
            ? '<li><strong>In this program, after saving.</strong> Save the profile without a key first. Then open the profile, <em>Keys</em>, <em>Make a key pair</em>: the page shows the secret key once, with buttons to copy, save and print it, and puts the public key into the profile when you confirm that the secret key is stored elsewhere.</li>'
            : '<li><strong>In this program.</strong> <a href="' . Html::e($context->urls->to('/profiles/' . $profileId . '/keys')) . '">Make a key pair</a> on the page <em>Keys</em> of this profile: it shows the secret key once, with buttons to copy, save and print it, and puts the public key into the profile when you confirm that the secret key is stored elsewhere.</li>';

        return '<p>Encryption uses a <strong>key pair</strong> of two lines of text:</p>'
            . '<ul><li>the <strong>public key</strong>, <code>age1...</code>. It is not secret. <strong>This is what goes into the field above.</strong> It lets this server encrypt a backup, not open one.</li>'
            . '<li>the <strong>secret key</strong>, <code>AGE-SECRET-KEY-1...</code>. It opens the backups. <strong>Keep it away from this server</strong> (a password manager, a printout in a safe, another computer). If it is lost, the encrypted backups are lost: nobody can open them.</li></ul>'
            . '<p>Ways to make a pair:</p><ol>' . $make
            . '<li><strong>On your own computer</strong> with the tool <code>age-keygen</code> (age-encryption.org): the secret key never touches this server, and you paste only the public key here.</li>'
            . '<li><strong>On the command line</strong> of this server: <code>threadsafe keys generate --output=FILE</code> writes the key file (mode 0600) that you then take away.</li></ol>'
            . '<p>You can enter <strong>several public keys</strong>, one per line: every backup is encrypted for all of them, and any one of the secret keys opens it (a second person, a spare key kept elsewhere). A new key applies to the <em>next</em> backup; earlier backups stay readable only for the keys they were made for. A mistyped key is refused when you save.</p>'
            . '<p>Backups of encrypted profiles are checked and restored with the secret key: see the pages <em>Restore</em> of a backup.</p>';
    }

    /** Below this directory the storage of a profile is suggested: `backups` in the home of the installation. */
    private function storageBase(): string
    {
        return ProfileForm::storageBase(Paths::home(), $this->services->data);
    }

    /** The suggestion shown in the empty storage field; the id is written as "id" until one is typed. */
    private function storageSuggestion(string $id): string
    {
        return $this->storageBase() . '/' . ($id !== '' ? $id : 'id');
    }

    private function service(): ProfileService
    {
        return $this->profiles ??= new ProfileService(new ProfileStore($this->services->data . '/profiles'), PluginRegistry::load(), $this->services->data);
    }

    private function find(string $id): ?SiteProfile
    {
        try {
            return $this->service()->load($id);
        } catch (ProfileException) {
            return null;
        }
    }

    private function damage(string $id): string
    {
        try {
            $this->service()->load($id);
        } catch (ProfileException $e) {
            return $e->getMessage();
        }

        return 'unknown reason';
    }

    private function missing(Context $context): Response
    {
        return View::page($context, 'Not found', '<p>There is no such profile. <a href="' . Html::e($context->urls->to('/')) . '">Back to the dashboard</a>.</p>', '/', 404);
    }
}
