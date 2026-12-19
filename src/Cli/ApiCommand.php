<?php

declare(strict_types=1);

namespace ThreadSafe\Cli;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use ThreadSafe\Admin\AuditLog;
use ThreadSafe\Admin\Config;
use ThreadSafe\Admin\ConfigException;
use ThreadSafe\Api\ApiClientStore;
use ThreadSafe\Api\ApiException;
use ThreadSafe\Api\ApiHolding;
use ThreadSafe\Api\ApiPairing;
use ThreadSafe\Core\Exception\GuardFailed;
use ThreadSafe\Core\ExitCode;
use ThreadSafe\Core\Paths;
use ThreadSafe\Profile\ProfileStore;
use ThreadSafe\Web\AgentPairing;
use ThreadSafe\Web\StateDirectory;

/**
 * `threadsafe api client add | set | list | remove`: the programs that may ask this ThreadSafe for a backup (docs/PHASE19.md 3.1).
 */
final class ApiCommand implements Command
{
    /**
     * @param string|null $dataDirectory default: the data directory of the program
     */
    public function __construct(private readonly ?string $dataDirectory = null)
    {
    }

    public function name(): string
    {
        return 'api';
    }

    public function summary(): string
    {
        return 'The programs that may ask for a backup: add, change, list or remove a client';
    }

    public function usage(): string
    {
        return 'api client add NAME --profile=ID [--profile=ID ...] --url=ADDRESS | client set NAME --profile=ID [--profile=ID ...] | client list [--json] | client remove NAME';
    }

    public function options(): array
    {
        return [
            new OptionSpec('profile', 'client add and set: a profile the client may ask about (repeat for several; set takes the whole new list)', takesValue: true, valueName: 'ID', repeatable: true),
            new OptionSpec('url', 'client add: the address of this web interface as the client reaches it (https://host/path/)', takesValue: true, valueName: 'ADDRESS'),
            new OptionSpec('json', 'client list: output as JSON'),
        ];
    }

    public function run(Input $input, Output $output): ExitCode
    {
        if ($input->argument(0) !== 'client') {
            throw new UsageError('Say what to do: api client add, set, list or remove.');
        }
        $action = $input->argument(1) ?? throw new UsageError('api client needs add, set, list or remove.');
        $allowed = $action === 'list' ? 2 : 3;
        if (count($input->arguments()) > $allowed) {
            throw new UsageError('Unexpected argument "' . $input->arguments()[$allowed] . '".');
        }
        if ($action !== 'add' && $action !== 'set' && $input->has('profile')) {
            throw new UsageError('--profile belongs to "api client add" and "api client set".');
        }
        if ($action !== 'add' && $input->has('url')) {
            throw new UsageError('--url belongs to "api client add".');
        }
        if ($action !== 'list' && $input->has('json')) {
            throw new UsageError('--json belongs to "api client list".');
        }
        $data = $this->dataDirectory ?? Paths::data();

        try {
            return match ($action) {
                'add' => $this->add($data, $input, $output),
                'set' => $this->set($data, $input, $output),
                'list' => $this->list($data, $input, $output),
                'remove' => $this->remove($data, $input, $output),
                default => throw new UsageError("Unknown action \"$action\" (api client add, set, list, remove)."),
            };
        } catch (ApiException | ConfigException $e) {
            throw new GuardFailed($e->getMessage(), 0, $e);
        }
    }

    private function add(string $data, Input $input, Output $output): ExitCode
    {
        $name = $input->argument(2) ?? throw new UsageError('api client add needs a name, e.g. threadcare.');
        $profiles = $this->wanted($input);
        $url = $input->value('url') ?? throw new UsageError('Say where the client reaches this web interface: --url=https://host/path/.');
        try {
            AgentPairing::checkAddress($url);
        } catch (InvalidArgumentException) {
            throw new UsageError("--url is not a web address (https://host/path/): \"$url\".");
        }
        if (parse_url($url, PHP_URL_QUERY) !== null) {
            throw new UsageError('--url is the address of the web interface, without "?...".');
        }
        $url = rtrim($url, '/') . '/';

        $this->assertProfiles($data, $profiles);
        StateDirectory::prepare($data);
        $audit = $this->audit($data);
        $client = (new ApiClientStore($data . '/api-clients.json'))->add($name, $profiles, (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'), str_starts_with($url, 'http://'));
        $audit->record('api.client.added', '-', '', ['source' => 'command line', 'client' => $client->name, 'profiles' => implode(', ', $client->profiles)]);

        $output->writeln("The client \"{$client->name}\" is made. Fingerprint: " . AgentPairing::readable(AgentPairing::fingerprint($client->secret)));
        $output->writeln('Its pairing string, shown this once (it is as secret as a password):');
        $output->writeln('');
        $output->writeln(ApiPairing::encode($url, $client));
        if (str_starts_with($url, 'http://')) {
            $output->writeln('');
            $output->writeln('The address is not https: the calls of this client are answered unencrypted. They are signed, but what they answer travels readable.');
        }

        return ExitCode::Ok;
    }

    private function set(string $data, Input $input, Output $output): ExitCode
    {
        $name = $input->argument(2) ?? throw new UsageError('api client set needs a name ("api client list" shows them).');
        $profiles = $this->wanted($input);
        $this->assertProfiles($data, $profiles);
        $audit = $this->audit($data);
        $client = (new ApiClientStore($data . '/api-clients.json'))->changeProfiles($name, $profiles);
        // what it held of a profile that it lost is released: it cannot do that itself any more
        (new ApiHolding($data, new ProfileStore($data . '/profiles')))->releaseAll($client, $client->profiles);
        $audit->record('api.client.changed', '-', '', ['source' => 'command line', 'client' => $name, 'profiles' => implode(', ', $client->profiles)]);
        $output->writeln("The client \"$name\" may now ask about: " . implode(', ', $client->profiles) . '.');
        $output->writeln('Its pairing stays. Let the client read the list of profiles again.');

        return ExitCode::Ok;
    }

    /**
     * @return list<string>
     */
    private function wanted(Input $input): array
    {
        $profiles = array_values(array_unique($input->values('profile')));
        if ($profiles === []) {
            throw new UsageError('Say which profiles the client may ask about: --profile=ID.');
        }

        return $profiles;
    }

    /**
     * @param list<string> $profiles
     */
    private function assertProfiles(string $data, array $profiles): void
    {
        $store = new ProfileStore($data . '/profiles');
        foreach ($profiles as $id) {
            if (!ProfileStore::validId($id) || !$store->exists($id)) {
                throw new GuardFailed("There is no profile \"$id\".");
            }
        }
    }

    private function list(string $data, Input $input, Output $output): ExitCode
    {
        $store = new ProfileStore($data . '/profiles');
        $clients = (new ApiClientStore($data . '/api-clients.json'))->all();
        if ($input->has('json')) {
            $rows = [];
            foreach ($clients as $client) {
                $rows[] = ['name' => $client->name, 'profiles' => $client->profiles, 'created' => $client->created, 'fingerprint' => AgentPairing::fingerprint($client->secret)];
            }
            $output->writeln((string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return ExitCode::Ok;
        }
        if ($clients === []) {
            $output->writeln('There is no client: nobody can ask for a backup over the API.');

            return ExitCode::Ok;
        }
        foreach ($clients as $client) {
            $profiles = array_map(static fn (string $id): string => $store->exists($id) ? $id : "$id (no such profile)", $client->profiles);
            $output->writeln($client->name);
            $output->writeln('  profiles:    ' . implode(', ', $profiles));
            $output->writeln('  fingerprint: ' . AgentPairing::readable(AgentPairing::fingerprint($client->secret)));
            $output->writeln('  made:        ' . $client->created);
        }

        return ExitCode::Ok;
    }

    private function remove(string $data, Input $input, Output $output): ExitCode
    {
        $name = $input->argument(2) ?? throw new UsageError('api client remove needs a name ("api client list" shows them).');
        $audit = $this->audit($data);
        $clients = new ApiClientStore($data . '/api-clients.json');
        $client = $clients->find($name) ?? throw new GuardFailed("There is no client \"$name\".");
        // what it held is released first: afterwards nobody could
        (new ApiHolding($data, new ProfileStore($data . '/profiles')))->releaseAll($client);
        $clients->remove($name);
        $audit->record('api.client.removed', '-', '', ['source' => 'command line', 'client' => $name]);
        $output->writeln("The client \"$name\" is removed; its pairing no longer works.");

        return ExitCode::Ok;
    }

    private function audit(string $data): AuditLog
    {
        return new AuditLog($data . '/audit.log', Config::load($data . '/config.json')->auditMaxBytes());
    }
}
