<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Admin\AdminStore;
use ThreadSafe\Tests\Support\AdminBrowser;
use ThreadSafe\Tests\Support\TempDirectory;

/** A session belongs to the password it was made under (docs/WEB.md "Logging in"). */
final class SessionsAfterAPasswordChangeTest extends TestCase
{
    use TempDirectory;

    private AdminBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = new AdminBrowser($this->tempDirectory() . '/data');
        $this->browser->install();
        $this->browser->now = time();
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    private function admin(): AdminStore
    {
        return new AdminStore($this->browser->data . '/admin.json');
    }

    public function testANewPasswordEndsALogin(): void
    {
        self::assertSame(303, $this->browser->login()->status);
        self::assertSame(200, $this->browser->get('/')->status);

        $this->admin()->setPassword('admin', 'another long password');

        self::assertSame(303, $this->browser->get('/')->status);
    }

    public function testSettingTheSamePasswordAgainEndsALoginToo(): void
    {
        $this->browser->login();

        $this->admin()->setPassword('admin', AdminBrowser::PASSWORD);

        self::assertSame(303, $this->browser->get('/')->status);
    }

    public function testANewPasswordEndsTheWaitForACode(): void
    {
        $this->browser->enableTwoFactor();
        $this->browser->get('/login');
        self::assertSame('/login/code', $this->browser->send('POST', '/login', ['user' => 'admin', 'password' => AdminBrowser::PASSWORD])->header('Location'));
        self::assertSame(200, $this->browser->get('/login/code')->status);

        $this->admin()->setPassword('admin', 'another long password');

        self::assertNotSame(200, $this->browser->get('/login/code')->status);
    }

    public function testALoginWithACodeHolds(): void
    {
        $this->browser->enableTwoFactor();
        $this->browser->get('/login');
        $this->browser->send('POST', '/login', ['user' => 'admin', 'password' => AdminBrowser::PASSWORD]);
        $this->browser->get('/login/code');

        self::assertSame(303, $this->browser->post('/login/code', ['code' => $this->browser->code()])->status);
        self::assertSame(200, $this->browser->get('/')->status);
    }

    public function testANewHashOfTheSamePasswordEndsNothing(): void
    {
        $this->browser->login();

        $this->admin()->setPassword('admin', AdminBrowser::PASSWORD, false);

        self::assertSame(200, $this->browser->get('/')->status);
    }

    public function testALoginFromBeforeTheUpdateHoldsUntilThePasswordChanges(): void
    {
        file_put_contents($this->browser->data . '/admin.json', json_encode(['users' => [['name' => 'admin', 'hash' => password_hash(AdminBrowser::PASSWORD, PASSWORD_DEFAULT), 'changed' => '2026-01-01T00:00:00Z']]]));
        self::assertSame(303, $this->browser->login()->status);
        self::assertSame(200, $this->browser->get('/')->status);

        $this->admin()->setPassword('admin', 'another long password');

        self::assertSame(303, $this->browser->get('/')->status);
    }
}
