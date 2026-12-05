<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Support;

/**
 * A browser for the tests of the Joomla component: it logs in to the administrator area and keeps the cookies, like `PrestaShopClient`. It talks to a
 * service by name. The login form of Joomla carries a token as a hidden field whose name is the token itself (the value is 1).
 */
final class JoomlaClient
{
    /** @var array<string, string> cookie name => value */
    private array $cookies = [];

    public function __construct(private readonly string $baseUrl, private readonly string $admin = '/administrator')
    {
    }

    /** Logs in; true if Joomla took the password and led to the control panel. */
    public function login(string $username, string $password): bool
    {
        $this->cookies = [];
        $form = $this->get($this->admin . '/index.php');
        if (preg_match('~<input type="hidden" name="([0-9a-f]{32})" value="1"~', $form['body'], $m) !== 1) {
            return false;
        }
        $response = $this->post($this->admin . '/index.php', [
            'username' => $username, 'passwd' => $password, 'option' => 'com_login', 'task' => 'login', 'return' => '', $m[1] => '1',
        ]);

        return $response['status'] === 200 && str_contains($response['body'], 'task=logout');
    }

    /** The address of the page of the component. */
    public function pageUrl(string $component): string
    {
        return $this->admin . '/index.php?option=' . $component;
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    public function get(string $path): array
    {
        return $this->follow('GET', $path, null);
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function post(string $path, array $fields): array
    {
        return $this->follow('POST', $path, http_build_query($fields));
    }

    /**
     * Follows redirects as a browser does: 301 to 303 turn into a GET, 307 and 308 repeat the request.
     *
     * @phpstan-impure
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function follow(string $method, string $path, ?string $body): array
    {
        $response = $this->request($method, $path, $body);
        for ($i = 0; $i < 8 && in_array($response['status'], [301, 302, 303, 307, 308], true) && isset($response['headers']['location']); ++$i) {
            $parts = parse_url($response['headers']['location']);
            $next = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
            if (in_array($response['status'], [307, 308], true)) {
                $response = $this->request($method, $next, $body);
            } else {
                $response = $this->request('GET', $next, null);
            }
        }

        return $response;
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function request(string $method, string $path, ?string $body): array
    {
        $cookie = [];
        foreach ($this->cookies as $name => $value) {
            $cookie[] = "$name=$value";
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => "User-Agent: ThreadSafe-Tests\r\n" . ($cookie === [] ? '' : 'Cookie: ' . implode('; ', $cookie) . "\r\n") . ($body !== null ? "Content-Type: application/x-www-form-urlencoded\r\n" : ''),
            'content' => $body ?? '',
            'follow_location' => 0,
            'ignore_errors' => true,
            'timeout' => 120,
        ]]);
        $content = @file_get_contents($this->baseUrl . $path, false, $context);

        $status = 0;
        $received = [];
        foreach ($http_response_header as $line) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m) === 1) {
                $status = (int) $m[1];
                $received = [];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $name = strtolower(trim($name));
                $received[$name] = trim($value);
                if ($name === 'set-cookie') {
                    [$pair] = explode(';', trim($value), 2);
                    [$cookieName, $cookieValue] = array_pad(explode('=', $pair, 2), 2, '');
                    $this->cookies[$cookieName] = $cookieValue;
                }
            }
        }

        return ['status' => $status, 'headers' => $received, 'body' => $content === false ? '' : $content];
    }
}
