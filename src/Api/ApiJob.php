<?php

declare(strict_types=1);

namespace ThreadSafe\Api;

/**
 * A backup that a client asked for (docs/PHASE19.md 3.2, 3.3).
 */
final readonly class ApiJob
{
    public const string QUEUED = 'queued';

    public const string RUNNING = 'running';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    /**
     * @param int                       $created when it was asked for
     * @param int                       $seen    when a client asked about it last
     * @param int                       $started when the run began, 0 before that
     * @param array<string, mixed>|null $backup  the backup, once there is one
     * @param string                    $error   the reason code of a failure
     * @param bool                      $made    whether a backup was written for this job (what counts for the hour, 3.5)
     */
    public function __construct(
        public string $id,
        public string $client,
        public string $profile,
        public string $requestId,
        public string $reason,
        public string $state,
        public int $created,
        public int $seen,
        public int $started = 0,
        public string $run = '',
        public ?array $backup = null,
        public string $error = '',
        public string $message = '',
        public bool $made = false,
    ) {
    }

    public function isOpen(): bool
    {
        return $this->state === self::QUEUED || $this->state === self::RUNNING;
    }

    /** @param array<string, mixed> $changes property name => value */
    public function with(array $changes): self
    {
        return self::fromArray([...get_object_vars($this), ...$changes]) ?? throw new \LogicException('A job was changed to something that is none.');
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): ?self
    {
        foreach (['id', 'client', 'profile', 'requestId', 'reason', 'state', 'run', 'error', 'message'] as $key) {
            if (!is_string($data[$key] ?? null)) {
                return null;
            }
        }
        foreach (['created', 'seen', 'started'] as $key) {
            if (!is_int($data[$key] ?? null)) {
                return null;
            }
        }
        $backup = null;
        if (is_array($data['backup'] ?? null)) {
            $backup = [];
            foreach ($data['backup'] as $key => $value) {
                $backup[(string) $key] = $value;
            }
        }

        return new self($data['id'], $data['client'], $data['profile'], $data['requestId'], $data['reason'], $data['state'], $data['created'], $data['seen'], $data['started'],
            $data['run'], $backup, $data['error'], $data['message'], ($data['made'] ?? false) === true);
    }
}
