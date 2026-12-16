<?php

declare(strict_types=1);

namespace ThreadSafe\Api;

use Closure;
use DateTimeZone;
use ThreadSafe\Admin\AuditLog;
use ThreadSafe\Admin\Config;
use ThreadSafe\App\BackupService;
use ThreadSafe\App\TriggerService;
use ThreadSafe\Engine\EngineException;
use ThreadSafe\Engine\RunStore;
use ThreadSafe\Plugin\PluginRegistry;
use ThreadSafe\Profile\ProfileStore;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Storage\BackupCatalog;
use ThreadSafe\Storage\BackupEntry;
use ThreadSafe\Storage\LocalStorage;
use ThreadSafe\Web\AgentReplayStore;
use ThreadSafe\Web\AgentSignature;
use ThreadSafe\Web\Request;
use ThreadSafe\Web\Response;
use ThreadSafe\Web\StateDirectory;
use ThreadSafe\Web\Throttle;
use Throwable;

/**
 * The calls of the API, below `api/` (docs/PHASE19.md 3.2). There are none as long as there is no client. A request names its client in the
 * header {@see HEADER_CLIENT} and is signed with that client's secret as a request to an agent is ({@see AgentSignature}); over plain http it is
 * answered only to a client that was made with an http address, or from the machine itself.
 *
 * A request that is not signed, or not by a client, gets the answer of an address that does not exist (the caller of {@see handle()} gives it),
 * and nothing such a request does makes a signed one wait: what is slowed down is the log (docs/PHASE13.md 9.11).
 */
final class ApiEndpoint
{
    /** The version of the calls, in every answer. */
    public const int VERSION = 1;

    public const string HEADER_CLIENT = 'X-ThreadSafe-Client';

    /**
     * @param Closure(): int $clock the time in seconds
     * @param (Closure(): \ThreadSafe\Engine\Budget)|null $budgets for tests: the budget of a tick
     * @param string         $logDirectory where the refused requests are noted
     */
    public function __construct(private readonly string $data, private readonly Closure $clock, private readonly string $logDirectory, private readonly ?Closure $budgets = null)
    {
    }

    /**
     * @param string $call the route below `/api/`
     *
     * @return Response|null null: nothing is to be said, answer as for an address that does not exist
     */
    public function handle(Request $request, string $method, string $call): ?Response
    {
        try {
            return $this->guarded($request, $method, $call);
        } catch (Throwable $e) {
            @error_log('ThreadSafe API: ' . $e->getMessage());

            // only after the signature can anything be said; before it, an error must look like no address
            return $this->signed ? $this->answer(['error' => 'failed', 'message' => 'ThreadSafe could not do what was asked; the error log of the host says why.'], 500) : null;
        }
    }

    private bool $signed = false;

    private function guarded(Request $request, string $method, string $call): ?Response
    {
        $this->signed = false;
        $store = new ApiClientStore($this->data . '/api-clients.json');
        if ($store->all() === []) {
            return null;
        }
        StateDirectory::prepare($this->data);

        $name = $request->header(strtolower(self::HEADER_CLIENT));
        $client = $name === null ? null : $store->find($name);
        if ($client !== null && !$request->https && !$client->plain && !$request->isLocal()) {
            return null;
        }
        // an unknown name is checked against a secret nobody has: it gets the same verdicts as a wrong secret
        $verdict = (new AgentSignature(new AgentReplayStore($this->data . '/api-nonces'), $this->clock))
            ->verify($client === null ? bin2hex(random_bytes(32)) : $client->secret, $request);
        if ($client === null || $verdict === 'headers' || $verdict === 'signature') {
            $throttle = new Throttle($this->logDirectory . '/api.json', $this->logDirectory . '/api.log', $this->clock);
            if ($throttle->begin() === 0) {
                $throttle->failed($request->remoteAddress, 'api: ' . ($client === null ? 'no client' : ($verdict === 'headers' ? 'no signature' : 'wrong signature')));
            }

            return null;
        }
        $this->signed = true;
        if ($verdict === 'time') {
            return $this->answer(['error' => 'clock', 'message' => 'The clocks of the two sides differ by more than ' . AgentSignature::WINDOW . ' seconds.', 'hostTime' => ($this->clock)(), 'window' => AgentSignature::WINDOW], 403);
        }
        if ($verdict === 'replay') {
            return $this->answer(['error' => 'replay', 'message' => 'This request was seen before.'], 403);
        }
        $methods = ['profiles' => 'GET', 'request' => 'POST', 'status' => 'GET', 'hold' => 'POST', 'release' => 'POST'];
        if (!isset($methods[$call])) {
            return $this->answer(['error' => 'unknown', 'message' => 'There is no such call.'], 404);
        }
        if ($method !== $methods[$call]) {
            return $this->answer(['error' => 'method', 'message' => "The call \"$call\" is a {$methods[$call]}."], 405);
        }

        try {
            return match ($call) {
                'request' => $this->request($client, $request),
                'status' => $this->status($client, $request),
                'hold', 'release' => $this->holding($client, $request, $call),
                default => $this->profiles($client),
            };
        } catch (ApiRefusal $e) {
            $answer = $this->answer(['error' => $e->reason, 'message' => $e->getMessage()] + ($e->retryAfter === null ? [] : ['retryAfter' => $e->retryAfter]), $e->status);

            return $e->retryAfter === null ? $answer : $answer->withHeader('Retry-After: ' . $e->retryAfter);
        }
    }

    private function request(ApiClient $client, Request $request): Response
    {
        $body = json_decode($request->body, true);
        $body = is_array($body) ? $body : [];
        $profile = $body['profile'] ?? null;
        $requestId = $body['requestId'] ?? null;
        $reason = $body['reason'] ?? '';
        $maxAge = $body['maxAge'] ?? null;
        if (!is_string($profile) || !is_string($requestId) || preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $requestId) !== 1
            || !is_string($reason) || ($maxAge !== null && (!is_int($maxAge) || $maxAge < 0))) {
            throw new ApiRefusal('bad-request', 'A request needs "profile" and "requestId" (up to 64 of A-Z a-z 0-9 _ . -), and may have "reason" (text) and "maxAge" (seconds).', 400);
        }
        // the reason goes into the list and the logs: one line, not long (a byte that is no UTF-8 cannot come out of the JSON)
        $reason = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $reason));
        $reason = preg_match('/^.{0,200}/us', $reason, $start) === 1 ? $start[0] : '';

        $trigger = $this->trigger();
        $job = $this->queue()->request($client, $profile, $requestId, $reason, $maxAge);
        if ($job->state === ApiJob::QUEUED) {
            (new AuditLog($this->data . '/audit.log', Config::load($this->data . '/config.json')->auditMaxBytes(), $this->clock))
                ->recordLimited('api.requested.' . $client->name, 30, 'api.requested', '-', $request->remoteAddress, ['client' => $client->name, 'profile' => $profile, 'job' => $job->id, 'reason' => $reason]);
            $trigger->wake();
        }

        return $this->job($job);
    }

    private function status(ApiClient $client, Request $request): Response
    {
        $id = $request->query('job') ?? '';
        $job = $this->queue()->ask($client, $id);
        if ($job->isOpen()) {
            $this->trigger()->drive();
            $job = $this->queue()->ask($client, $id);
        }

        return $this->job($job);
    }

    private function holding(ApiClient $client, Request $request, string $call): Response
    {
        $body = json_decode($request->body, true);
        $profile = is_array($body) ? ($body['profile'] ?? null) : null;
        $backup = is_array($body) ? ($body['backup'] ?? null) : null;
        if (!is_string($profile) || !is_string($backup)) {
            throw new ApiRefusal('bad-request', "\"$call\" needs \"profile\" and \"backup\".", 400);
        }
        $holding = new ApiHolding($this->data, new ProfileStore($this->data . '/profiles'));
        $pinned = $call === 'hold' ? $holding->hold($client, $profile, $backup) : $holding->release($client, $profile, $backup);
        if ($holding->changed()) {
            $event = $call === 'hold' ? 'api.held' : 'api.released';
            (new AuditLog($this->data . '/audit.log', Config::load($this->data . '/config.json')->auditMaxBytes(), $this->clock))
                ->recordLimited($event . '.' . $client->name, 60, $event, '-', $request->remoteAddress, ['client' => $client->name, 'profile' => $profile, 'backup' => $backup]);
        }

        return $this->answer(['profile' => $profile, 'backup' => $backup, 'held' => $call === 'hold', 'pinned' => $pinned]);
    }

    private function job(ApiJob $job): Response
    {
        $answer = ['job' => $job->id, 'profile' => $job->profile, 'requestId' => $job->requestId, 'state' => $job->state];
        if ($job->state === ApiJob::RUNNING) {
            try {
                $answer['progress'] = $this->backups()->find($job->run)->progress ?? 'working';
            } catch (EngineException) {
                $answer['progress'] = 'working';
            }
        } elseif ($job->state === ApiJob::QUEUED) {
            $answer['progress'] = $this->backups()->activeRun() !== null ? 'waiting: another backup is running' : 'waiting for its turn';
        }
        if ($job->backup !== null) {
            // the path below the address of the web interface, where a person finds the backup
            $name = $job->backup['name'] ?? null;
            $answer['backup'] = $job->backup + ['page' => 'profiles/' . $job->profile . '/backups/' . (is_string($name) ? $name : '')];
        }
        if ($job->state === ApiJob::FAILED) {
            $answer += ['error' => $job->error, 'message' => $job->message];
        }

        return $this->answer($answer);
    }

    private function backups(): BackupService
    {
        return new BackupService(new ProfileStore($this->data . '/profiles'), PluginRegistry::load(), new RunStore($this->data . '/runs'), $this->data, $this->budgets, $this->clock);
    }

    private function queue(): ApiQueue
    {
        return new ApiQueue($this->data, new ProfileStore($this->data . '/profiles'), $this->backups(), $this->clock);
    }

    private function trigger(): TriggerService
    {
        return TriggerService::create($this->data, $this->clock, $this->budgets);
    }

    private function profiles(ApiClient $client): Response
    {
        $store = new ProfileStore($this->data . '/profiles');
        $list = [];
        foreach ($client->profiles as $id) {
            if (!$store->exists($id)) {
                continue; // deleted since the client was made
            }
            try {
                $profile = $store->load($id);
            } catch (Throwable $e) {
                // damaged: the client does not get it, the host's log says why
                @error_log('ThreadSafe API: ' . $e->getMessage());
                continue;
            }
            $list[] = [
                'id' => $profile->id,
                'name' => $profile->name,
                'site' => $profile->remote !== null ? $profile->remote->url : $profile->path,
                'lastBackup' => $this->lastBackup($profile),
            ];
        }

        return $this->answer(['profiles' => $list]);
    }

    /**
     * @return array{name: string, time: string, status: string}|null the newest usable backup; the time is when it began
     */
    private function lastBackup(SiteProfile $profile): ?array
    {
        try {
            $entries = (new BackupCatalog(new LocalStorage($profile->storage)))->entries($profile->id, false);
        } catch (Throwable $e) {
            @error_log('ThreadSafe API: ' . $e->getMessage());

            return null;
        }
        foreach ($entries as $entry) {
            if ($entry->condition === BackupEntry::COMPLETE && $entry->sidecar !== null && in_array($entry->label(), ApiQueue::USABLE, true)) {
                return ['name' => $entry->name->base(), 'time' => $entry->name->time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), 'status' => $entry->label()];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function answer(array $data, int $status = 200): Response
    {
        return Response::json(['api' => self::VERSION] + $data, $status)->withHeader('Cache-Control: no-store');
    }
}
