<?php

declare(strict_types=1);

use App\Services\Security\SecretKeyRules;
use App\Services\Security\SecretRedactionService;

/*
 * Token-shaped test values are assembled from pieces so this file does not
 * itself look like a leaked credential to a secret scanner.
 */
function fakeSecretToken(string $prefix, int $length, string $alphabet = 'aB3dE5gH7jK9mN1pQ2sT4vW6yZ8'): string
{
    return $prefix.substr(str_repeat($alphabet, (int) ceil($length / strlen($alphabet))), 0, $length);
}

/**
 * @param  list<string>  $knownValues
 */
function redactLine(string $value, array $knownValues = []): string
{
    return (new SecretRedactionService)->redactString($value, $knownValues);
}

test('redacts credentials embedded in basic auth urls', function (): void {
    $redacted = redactLine('cloning https://build-user:super-secret@example.test/repository.git');

    expect($redacted)->toBe('cloning https://build-user:[REDACTED]@example.test/repository.git');
});

/*
 * Regressions for the leaks found on 30 November 2026 against main 66512d1.
 */
dataset('regressions from the 2026-11-30 audit', [
    'compound password name' => ['DB_PASSWORD=hunter2xyz', 'DB_PASSWORD=[REDACTED]'],
    'bearer token kept its token' => ['Authorization: Bearer abcDEF123456', 'Authorization: Bearer [REDACTED]'],
    'postgres url password' => ['postgres://u:pw12345@db/x', 'postgres://u:[REDACTED]@db/x'],
    'github token' => [fn (): string => 'GITHUB_TOKEN='.fakeSecretToken('gh'.'p_', 36), 'GITHUB_TOKEN=[REDACTED]'],
    'stripe key' => [fn (): string => 'API_KEY='.fakeSecretToken('sk_'.'live_', 24), 'API_KEY=[REDACTED]'],
    'short password name' => ['DB_PASS=hunter2xyz', 'DB_PASS=[REDACTED]'],
    'name ending in a secret word' => ['MY_SECRET_KEY=abc123def', 'MY_SECRET_KEY=[REDACTED]'],
    'provider api key name' => ['STRIPE_API_KEY=abc123def', 'STRIPE_API_KEY=[REDACTED]'],
]);

test('the audited leaks are masked', function (string|Closure $input, string $expected): void {
    $input = $input instanceof Closure ? $input() : $input;

    expect(redactLine($input))->toBe($expected);
})->with('regressions from the 2026-11-30 audit');

/*
 * Lines shaped like real build and runtime output: what must go, and the rest
 * of the line that must stay.
 */
dataset('lines with a credential', [
    // .env and shell
    'env assignment' => ['SMTP_PASSWORD=Sup3r$ecret!', 'SMTP_PASSWORD=[REDACTED]'],
    'env with export' => ['export DB_PWD=pa55word', 'export DB_PWD=[REDACTED]'],
    'env quoted double' => ['DB_PASSWORD="two words"', 'DB_PASSWORD="[REDACTED]"'],
    'env quoted single' => ["JWT_SECRET='s3cr3t value'", "JWT_SECRET='[REDACTED]'"],
    'env passwd' => ['MYSQL_PASSWD=abc12345', 'MYSQL_PASSWD=[REDACTED]'],
    'env credentials' => ['GOOGLE_APPLICATION_CREDENTIALS=/run/secrets/gcp.json', 'GOOGLE_APPLICATION_CREDENTIALS=[REDACTED]'],
    'env private key name' => ['JWT_PRIVATE_KEY=abc123', 'JWT_PRIVATE_KEY=[REDACTED]'],
    'database url password' => ['DATABASE_URL=postgres://app:pw12345@db:5432/app', 'DATABASE_URL=postgres://app:[REDACTED]@db:5432/app'],
    'database url query password' => ['DATABASE_URL=mysql://db/app?user=app&password=pw12345', 'DATABASE_URL=mysql://db/app?user=app&password=[REDACTED]'],
    'env dump line' => ['  - APP_KEY=abc123 APP_ENV=production', '  - APP_KEY=[REDACTED] APP_ENV=production'],
    'pair inside a value' => ['env: DB_PASSWORD=x1y2 PORT=3000', 'env: DB_PASSWORD=[REDACTED] PORT=3000'],
    'yaml colon' => ['  password: hunter2xyz', '  password: [REDACTED]'],
    'cli flag' => ['mysqldump -u root --password=topsecret appdb', 'mysqldump -u root --password=[REDACTED] appdb'],
    'php array arrow' => ["'client_secret' => 'abc123'", "'client_secret' => '[REDACTED]'"],
    'aws secret access key' => ['aws_secret_access_key = wJalrXUtnFEMIK7MDENGbPxRfiCYEXAMPLEKEY', 'aws_secret_access_key = [REDACTED]'],
    'npmrc auth token' => ['//registry.npmjs.org/:_authToken=abc-123-def', '//registry.npmjs.org/:_authToken=[REDACTED]'],
    'url query token' => ['GET /callback?code=1&token=abc123&state=x', 'GET /callback?code=1&token=[REDACTED]&state=x'],
    // JSON, raw and escaped inside another JSON string
    'json pair' => ['{"password":"p@ss w0rd","user":"bob"}', '{"password":"[REDACTED]","user":"bob"}'],
    'json camelCase' => ['{"apiKey": "abc123", "region": "id"}', '{"apiKey": "[REDACTED]", "region": "id"}'],
    'escaped json' => ['{\"password\":\"abc\",\"user\":\"bob\"}', '{\"password\":\"[REDACTED]\",\"user\":\"bob\"}'],
    'json with escaped quote in value' => ['{"token":"a\"b","x":1}', '{"token":"[REDACTED]","x":1}'],
    // HTTP headers
    'basic auth header' => ['curl -H "Authorization: Basic dXNlcjpwYXNz" https://x', 'curl -H "Authorization: Basic [REDACTED]" https://x'],
    'bearer in json' => ['{"authorization":"Bearer abc.def.ghi"}', '{"authorization":"Bearer [REDACTED]"}'],
    'token scheme' => ['Authorization: token abc123def', 'Authorization: token [REDACTED]'],
    'bare credential header' => ['Authorization: abc123def', 'Authorization: [REDACTED]'],
    'proxy authorization' => ['Proxy-Authorization: Basic Zm9vOmJhcg==', 'Proxy-Authorization: Basic [REDACTED]'],
    'api key header' => ['X-Api-Key: abc123def', 'X-Api-Key: [REDACTED]'],
    'auth token header' => ['X-Auth-Token: abc123def', 'X-Auth-Token: [REDACTED]'],
    'cookie header' => ['Cookie: laravel_session=abc; other=def', 'Cookie: [REDACTED]'],
    'set-cookie header' => ['Set-Cookie: sid=abc123; Path=/; HttpOnly', 'Set-Cookie: [REDACTED]'],
    'bare bearer' => ['retrying with Bearer abcDEF123456', 'retrying with Bearer [REDACTED]'],
    // URLs with credentials, every scheme
    'mysql url' => ['mysql://app:pa55@10.0.0.5:3306/app', 'mysql://app:[REDACTED]@10.0.0.5:3306/app'],
    'redis url without user' => ['redis://:s3cretpw@valkey:6379/0', 'redis://:[REDACTED]@valkey:6379/0'],
    'amqp url' => ['amqp://guest:guest123@rabbit:5672/', 'amqp://guest:[REDACTED]@rabbit:5672/'],
    'password with at sign' => ['postgresql://u:p@ss@db:5432/x', 'postgresql://u:[REDACTED]@db:5432/x'],
    'git clone with token' => ['git clone https://x-access-token:abc123@github.com/a/b.git', 'git clone https://x-access-token:[REDACTED]@github.com/a/b.git'],
    // Tokens with a published format, anywhere in a line
    'aws access key id' => [fn (): string => 'using '.fakeSecretToken('AK'.'IA', 16, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567').' now', 'using [REDACTED] now'],
    'github oauth' => [fn (): string => 'token '.fakeSecretToken('gh'.'o_', 36), 'token [REDACTED]'],
    'github user to server' => [fn (): string => 'got '.fakeSecretToken('gh'.'u_', 36), 'got [REDACTED]'],
    'github server to server' => [fn (): string => 'got '.fakeSecretToken('gh'.'s_', 36), 'got [REDACTED]'],
    'github refresh' => [fn (): string => 'got '.fakeSecretToken('gh'.'r_', 36), 'got [REDACTED]'],
    'github fine grained' => [fn (): string => 'got '.fakeSecretToken('github'.'_pat_', 82), 'got [REDACTED]'],
    'gitlab pat' => [fn (): string => 'got '.fakeSecretToken('gl'.'pat-', 20), 'got [REDACTED]'],
    'npm token' => [fn (): string => 'got '.fakeSecretToken('np'.'m_', 36), 'got [REDACTED]'],
    'stripe restricted' => [fn (): string => 'key '.fakeSecretToken('rk_'.'live_', 24).' ok', 'key [REDACTED] ok'],
    'slack bot' => [fn (): string => 'slack '.'xo'.'xb-1234567890-1234567890-'.fakeSecretToken('', 24), 'slack [REDACTED]'],
    'slack user' => [fn (): string => 'slack '.'xo'.'xp-1234567890-'.fakeSecretToken('', 24), 'slack [REDACTED]'],
    'slack webhook' => [fn (): string => 'post https://hooks.'.'slack.com/services/'.fakeSecretToken('T0', 43, 'ABCDEFGH12345678'), 'post https://[REDACTED]'],
    'google api key' => [fn (): string => 'maps '.fakeSecretToken('AI'.'za', 35).' ok', 'maps [REDACTED] ok'],
    'short jwt' => ['jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2lnbmF0dXJl', 'jwt [REDACTED]'],
    'jwt' => [fn (): string => 'session '.fakeSecretToken('ey', 20).'.'.fakeSecretToken('ey', 30).'.'.fakeSecretToken('', 43), 'session [REDACTED]'],
    'laravel app key' => [fn (): string => 'key is '.fakeSecretToken('base'.'64:', 44), 'key is [REDACTED]'],
    'pem block' => [
        "key:\n-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEA\n-----END RSA PRIVATE KEY-----\ndone",
        "key:\n[REDACTED]\ndone",
    ],
    'pem first line only' => ['-----BEGIN OPENSSH PRIVATE KEY-----', '[REDACTED]'],
    // Whole lines as the runtimes print them
    'laravel log context' => [
        '[2026-11-30 10:00:00] production.ERROR: Login failed {"email":"a@b.test","password":"hunter2xyz"}',
        '[2026-11-30 10:00:00] production.ERROR: Login failed {"email":"a@b.test","password":"[REDACTED]"}',
    ],
    'node error with url' => [
        'Error: connect ECONNREFUSED postgres://app:pw12345@db:5432/app',
        'Error: connect ECONNREFUSED postgres://app:[REDACTED]@db:5432/app',
    ],
    'node config dump' => [
        "{ host: 'db', user: 'app', password: 'hunter2xyz', port: 5432 }",
        "{ host: 'db', user: 'app', password: '[REDACTED]', port: 5432 }",
    ],
    'docker build arg' => [
        '#7 [build 3/6] RUN --mount=type=secret echo NPM_TOKEN=abc123def',
        '#7 [build 3/6] RUN --mount=type=secret echo NPM_TOKEN=[REDACTED]',
    ],
    'docker compose env' => ['web-1  | REDIS_PASSWORD=s3cret123', 'web-1  | REDIS_PASSWORD=[REDACTED]'],
    'psql connection string' => [
        'psql "host=db user=app password=hunter2xyz dbname=app"',
        'psql "host=db user=app password=[REDACTED] dbname=app"',
    ],
    'pgpassword prefix' => ['PGPASSWORD=hunter2xyz psql -h db -U app', 'PGPASSWORD=[REDACTED] psql -h db -U app'],
]);

test('a credential in a log line is masked and the rest stays', function (string|Closure $input, string $expected): void {
    $input = $input instanceof Closure ? $input() : $input;

    expect(redactLine($input))->toBe($expected);
})->with('lines with a credential');

dataset('lines without a credential', [
    'password in a sentence' => ['Please enter your password'],
    'psql auth failure' => ['FATAL:  password authentication failed for user "app"'],
    'laravel validation' => ['The password field must be at least 8 characters.'],
    'bearer as a word' => ['missing Bearer token in request'],
    'git commit hash' => ['HEAD is now at 3f786850e387550fdab836ed7e6dc881de23001b fix: build'],
    'docker image digest' => ['digest: sha256:9b2a4c6e8f0d1b3a5c7e9f1d3b5a7c9e1f3d5b7a9c1e3f5d7b9a1c3e5f7d9b1a size: 1570'],
    'url without credentials' => ['GET https://api.example.test:8443/v1/items?page=2 200'],
    'ssh git url' => ['Cloning into ssh://git@github.com/gmedia/app.git'],
    'shell pwd' => ['PWD=/app'],
    'database url without credentials' => ['DATABASE_URL=sqlite:///var/app.db'],
    'short jwt-like words' => ['eyes.eyebrows.everything'],
    'key as a plain word' => ['key=users.42 hit'],
    'public key name' => ['VAPID_PUBLIC_KEY=BEl62iUYgUivxIkv69yViEuiBIa'],
    'aws key id name' => ['AWS_DEFAULT_REGION=ap-southeast-3'],
    'laravel sql error' => ['local.ERROR: SQLSTATE[08006] [7] connection to server at "db" (10.0.0.2), port 5432 failed'],
    'psql duplicate key' => ['DETAIL:  Key (email)=(a@b.test) already exists.'],
    'mysql duplicate key' => ["Duplicate entry 'a@b.test' for key 'users_email_unique'"],
    'node module not found' => ["Error: Cannot find module 'express'"],
    'npm audit' => ['found 0 vulnerabilities'],
    'json syntax error' => ['SyntaxError: Unexpected token < in JSON at position 0'],
    'timestamps and ports' => ['2026-11-30T10:00:00Z listening on 0.0.0.0:3000'],
    'docker step' => ['#5 [2/5] RUN composer install --no-dev --prefer-dist'],
    'uuid' => ['deployment 01938f0e-7c1a-7b3e-9f2d-4a5b6c7d8e9f started'],
    'stripe publishable' => [fn (): string => 'pk '.fakeSecretToken('pk_'.'live_', 24)],
    'tokenizer word' => ['Building tokenizer cache'],
    'pass in a word' => ['bypass: enabled, compass: north'],
    'already redacted' => ['DB_PASSWORD=[REDACTED]'],
]);

test('a line without a credential is left alone', function (string|Closure $input): void {
    $input = $input instanceof Closure ? $input() : $input;

    expect(redactLine($input))->toBe($input);
})->with('lines without a credential');

test('the project secret values are removed first and still win', function (): void {
    $known = ['plain-value-1234', 'TOKEN=abcdef1234'];

    expect(redactLine('echo plain-value-1234 and TOKEN=abcdef1234', $known))->toBe('echo [REDACTED] and [REDACTED]')
        ->and(redactLine('LOG_LEVEL=plain-value-1234', $known))->toBe('LOG_LEVEL=[REDACTED]');
});

test('metadata keys follow the shared key rules', function (): void {
    $service = new SecretRedactionService;

    expect($service->redactArray([
        'DB_PASS' => 'x',
        'authorization' => 'Bearer y',
        'nested' => ['privateKey' => 'z', 'region' => 'id', 'note' => 'DB_PASSWORD=abc123'],
        'count' => 3,
    ]))->toBe([
        'DB_PASS' => '[REDACTED]',
        'authorization' => '[REDACTED]',
        'nested' => ['privateKey' => '[REDACTED]', 'region' => 'id', 'note' => 'DB_PASSWORD=[REDACTED]'],
        'count' => 3,
    ])->and($service->redactArray(null))->toBeNull();
});

test('the key rule examples shared with Console hold', function (): void {
    $rules = new SecretKeyRules;
    $examples = SecretKeyRules::examples();

    expect($examples['secret'])->not->toBeEmpty()
        ->and($examples['not_secret'])->not->toBeEmpty();

    foreach ($examples['secret'] as $name) {
        expect($rules->isSecret($name))->toBeTrue("{$name} should be secret");
    }

    foreach ($examples['not_secret'] as $name) {
        expect($rules->isSecret($name))->toBeFalse("{$name} should not be secret");
    }
});

test('names normalize the same in every casing', function (): void {
    expect(SecretKeyRules::words('dbPassword'))->toBe(['DB', 'PASSWORD'])
        ->and(SecretKeyRules::words('APIKey'))->toBe(['API', 'KEY'])
        ->and(SecretKeyRules::words('x-api-key'))->toBe(['X', 'API', 'KEY'])
        ->and(SecretKeyRules::words('services.github.token'))->toBe(['SERVICES', 'GITHUB', 'TOKEN']);
});

test('ten thousand log lines redact quickly and hostile input stays linear', function (): void {
    $lines = [
        '#12 [build 4/9] RUN npm ci --omit=dev',
        '[2026-11-30 10:00:00] production.INFO: Request handled {"path":"/api/items","status":200,"ms":12}',
        'web-1  | 2026-11-30T10:00:00Z GET /health 200 1ms',
        'Step 3/5 : COPY . /app',
        'DB_PASSWORD=hunter2xyz connecting to postgres://app:pw12345@db:5432/app',
        'Authorization: Bearer abcDEF123456 sent to https://api.example.test/v1',
    ];
    $service = new SecretRedactionService;
    $known = ['known-secret-value-1', 'known-secret-value-2'];

    $start = hrtime(true);
    for ($i = 0; $i < 10_000; $i++) {
        $service->redactString($lines[$i % count($lines)], $known);
    }
    $typicalMs = (hrtime(true) - $start) / 1e6;

    // Long runs that make a backtracking pattern blow up: unterminated quotes,
    // separators, URL authority, and key characters.
    $hostile = [
        str_repeat('a:"', 20_000),
        str_repeat('password=', 20_000),
        'https://'.str_repeat('a:', 30_000),
        str_repeat('A', 60_000).'=',
        '-----BEGIN RSA PRIVATE KEY-----'.str_repeat('x', 60_000),
        'Bearer '.str_repeat('a', 60_000),
        str_repeat('ey', 30_000),
    ];

    $start = hrtime(true);
    foreach ($hostile as $index => $input) {
        $service->redactString($input);
        // A PCRE limit would make the line fail closed; none may be hit.
        expect(preg_last_error_msg())->toBe('No error', "hostile input {$index}");
    }
    $hostileMs = (hrtime(true) - $start) / 1e6;

    // Generous ceilings for a slow CI runner; locally both are far lower.
    expect($typicalMs)->toBeLessThan(2_000)
        ->and($hostileMs)->toBeLessThan(2_000);
});

test('a pattern that hits a PCRE limit masks the whole line', function (): void {
    $jit = ini_get('pcre.jit');
    $limit = ini_get('pcre.backtrack_limit');
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1');

    try {
        expect(redactLine('connecting with DB_PASSWORD=hunter2xyz'))->toBe('[REDACTED]');
    } finally {
        ini_set('pcre.jit', (string) $jit);
        ini_set('pcre.backtrack_limit', (string) $limit);
    }
});
