<?php

/**
 * Stand-ins for the few functions of WordPress that the update code of the plugin ThreadSafe Connector calls (WordPressUpdateTest). What they answer is
 * set in $GLOBALS['wordpress']. Load it only in a test process of its own.
 */

declare(strict_types=1);

namespace {
    class WP_Error
    {
        public function __construct(public string $code = '', public string $message = '')
        {
        }
    }
}

namespace ThreadSafeConnector {
    /** @return array{code: int, body: string} */
    function wp_remote_get(string $url): array
    {
        return ['code' => $GLOBALS['wordpress']['code'], 'body' => $GLOBALS['wordpress']['body']];
    }

    function is_wp_error(mixed $value): bool
    {
        return $value instanceof \WP_Error;
    }

    /** @param array{code: int, body: string} $response */
    function wp_remote_retrieve_response_code(array $response): int
    {
        return $response['code'];
    }

    /** @param array{code: int, body: string} $response */
    function wp_remote_retrieve_body(array $response): string
    {
        return $response['body'];
    }

    function plugin_basename(string $file): string
    {
        return 'threadsafe-connector/threadsafe-connector.php';
    }

    function download_url(string $url, int $timeout = 300): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'dl');
        file_put_contents($file, $GLOBALS['wordpress']['package']);
        $GLOBALS['wordpress']['downloaded'] = $file;

        return $file;
    }

    function wp_delete_file(string $file): void
    {
        @unlink($file);
    }
}
