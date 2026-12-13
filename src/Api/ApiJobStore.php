<?php

declare(strict_types=1);

namespace ThreadSafe\Api;

use Closure;
use ThreadSafe\Core\AtomicFile;

/**
 * The jobs in `data/api-jobs.json`, in the order they were asked for. A change reads and writes under a lock.
 */
final class ApiJobStore
{
    public function __construct(private readonly string $file)
    {
    }

    /**
     * @return array<string, ApiJob> id => job
     *
     * @throws ApiException
     */
    public function all(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $content = @file_get_contents($this->file);
        $data = $content === false ? null : json_decode($content, true);
        if (!is_array($data) || !is_array($data['jobs'] ?? null)) {
            throw new ApiException('The file of the API jobs "' . $this->file . '" cannot be read.');
        }
        $jobs = [];
        foreach ($data['jobs'] as $entry) {
            $job = is_array($entry) ? ApiJob::fromArray($entry) : null;
            if ($job !== null) {
                $jobs[$job->id] = $job;
            }
        }

        return $jobs;
    }

    /**
     * @template T
     *
     * @param Closure(array<string, ApiJob>&): T $work changes the jobs it is given
     *
     * @return T
     *
     * @throws ApiException
     */
    public function change(Closure $work): mixed
    {
        $directory = dirname($this->file);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new ApiException("Cannot create the directory \"$directory\".");
        }
        $lock = @fopen($this->file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new ApiException('Cannot lock the file of the API jobs "' . $this->file . '".');
        }
        @chmod($this->file . '.lock', 0600);
        AtomicFile::adoptOwner($this->file . '.lock', $directory);
        try {
            $jobs = $this->all();
            $before = $jobs;
            $result = $work($jobs);
            if ($jobs !== $before) {
                $this->write($jobs);
            }

            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param array<string, ApiJob> $jobs
     *
     * @throws ApiException
     */
    private function write(array $jobs): void
    {
        $list = array_values(array_map(static fn (ApiJob $job): array => get_object_vars($job), $jobs));
        $temporary = $this->file . '.' . bin2hex(random_bytes(3)) . '.tmp';
        $written = @touch($temporary) && @chmod($temporary, 0600)
            && @file_put_contents($temporary, json_encode(['jobs' => $list], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", LOCK_EX) !== false;
        if ($written) {
            AtomicFile::adoptOwner($temporary, is_file($this->file) ? $this->file : dirname($this->file));
        }
        if (!$written || !@rename($temporary, $this->file)) {
            @unlink($temporary);

            throw new ApiException('Cannot write the file of the API jobs "' . $this->file . '".');
        }
    }
}
