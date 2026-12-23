<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * One browser with its own cookies, against the database session driver
 * production uses. Every request starts without anything a previous one left
 * in memory, as a new PHP process would, so a test sees what the session
 * itself allows. Use several to hold several sessions.
 */
final class ConsoleBrowser
{
    public const string ORIGIN = 'http://app.sakala.localhost:5173';

    /** @var array<string, string> Raw (encrypted) cookie values. */
    private array $cookies = [];

    public function __construct(
        private readonly TestCase $test,
    ) {
        config([
            'session.driver' => 'database',
            'sanctum.stateful' => [parse_url(self::ORIGIN, PHP_URL_HOST).':'.parse_url(self::ORIGIN, PHP_URL_PORT)],
            'sakala.console_url' => self::ORIGIN,
        ]);
    }

    /** @param  array<string, mixed>  $data */
    public function json(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->send(fn (TestCase $test): TestResponse => $test->withHeader('Origin', self::ORIGIN)->json($method, $uri, $data));
    }

    public function visit(string $uri): TestResponse
    {
        return $this->send(fn (TestCase $test): TestResponse => $test->get($uri));
    }

    /** Puts values in the session, such as the OAuth state a redirect would. @param  array<string, mixed>  $values */
    public function sessionHas(array $values): void
    {
        $this->send(function (TestCase $test) use ($values): TestResponse {
            $test->withSession($values);

            return $test->get('/sanctum/csrf-cookie');
        });
    }

    public function login(string $email, string $password = 'password'): TestResponse
    {
        return $this->json('POST', '/api/v1/auth/login', ['email' => $email, 'password' => $password]);
    }

    public function sessionId(): ?string
    {
        $cookie = $this->cookies[(string) config('session.cookie')] ?? null;

        if ($cookie === null) {
            return null;
        }

        // `prefix|id`, the way EncryptCookies ties a value to its cookie name.
        return explode('|', (string) decrypt($cookie, false), 2)[1];
    }

    /** @return array<string, mixed>|null the stored session, or null once its row is gone */
    public function storedSession(): ?array
    {
        $payload = DB::table('sessions')->where('id', $this->sessionId())->value('payload');

        return is_string($payload) ? json_decode((string) base64_decode($payload, true), true, flags: JSON_THROW_ON_ERROR) : null;
    }

    /** A second browser holding a copy of these cookies, like a thief's. */
    public function stolenCopy(): self
    {
        $copy = new self($this->test);
        $copy->cookies = $this->cookies;

        return $copy;
    }

    /** @param  callable(TestCase): TestResponse  $request */
    private function send(callable $request): TestResponse
    {
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        app('auth')->forgetGuards();
        $this->test->flushHeaders();
        $cookies = $this->cookies;
        (function () use ($cookies): void {
            $this->defaultCookies = [];
            $this->unencryptedCookies = $cookies;
        })->call($this->test);

        $response = $request($this->test->withCredentials());

        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $response;
    }
}
