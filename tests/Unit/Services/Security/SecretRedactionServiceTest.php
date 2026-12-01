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
    'S3-compatible access key id' => ['AWS_ACCESS_KEY_ID=rustfsAccessKey123', 'AWS_ACCESS_KEY_ID=[REDACTED]'],
    'R2 access key id in json' => ['{"r2_access_key_id":"0123456789abcdef0123456789abcdef"}', '{"r2_access_key_id":"[REDACTED]"}'],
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

/*
 * Findings of the independent security review of 1 December 2026. Each set
 * leaked or broke on the first version of this rewrite.
 */
dataset('authorization in every shape', [
    'php array' => ["'Authorization' => 'Token 4f9a8b7c6d5e4f3a2b1c'", "'Authorization' => 'Token [REDACTED]'"],
    'php array, bare credential' => ['"Authorization" => "c2VjcmV0LWFwaS1rZXktdmFsdWU="', '"Authorization" => "[REDACTED]"'],
    'vardumper' => ['"authorization" => array:1 [ 0 => "Bearer abcDEFghiJKLmnoPQR" ]', '"authorization" => array:1 [ 0 => "Bearer [REDACTED]" ]'],
    'go map' => ['map[Authorization:[Bearer abcdefghijklmnopqrst] Content-Type:[application/json]]', 'map[Authorization:[Bearer [REDACTED]] Content-Type:[application/json]]'],
    'python tuple' => ["[('Authorization', 'Bearer abcdefghijklmnopqrst')]", "[('Authorization', 'Bearer [REDACTED]')]"],
    'go short assignment' => ['Authorization := "Bearer abcdefghijklmnopqrst"', 'Authorization := "Bearer [REDACTED]"'],
    'x-authorization' => ['X-Authorization: abc123def456ghi789', 'X-Authorization: [REDACTED]'],
    'comma inside the credential' => ['Authorization: Bearer abc123,def456', 'Authorization: Bearer [REDACTED]'],
    'digest parameters' => ['Authorization: Digest username="app", nonce="abc", response="6629fae49393a05397450978507c4ef1"', 'Authorization: Digest [REDACTED]'],
    'header keeps its scheme' => ['Authorization: Bearer abc123def456ghi789', 'Authorization: Bearer [REDACTED]'],
    'upper-case bearer' => ['BEARER abc123def456ghi789', 'BEARER [REDACTED]'],
    'escaped json' => ['{\\"Authorization\\":\\"Bearer abc123def456\\"}', '{\\"Authorization\\":\\"Bearer [REDACTED]\\"}'],
    'upper-case basic' => ['sent BASIC YXBwOlMzY3IzdA== upstream', 'sent BASIC [REDACTED] upstream'],
]);

test('an authorization credential is masked in every shape and the scheme stays', function (string $input, string $expected): void {
    expect(redactLine($input))->toBe($expected);
})->with('authorization in every shape');

dataset('provider tokens', [
    'openai project' => [fn (): string => 'key '.fakeSecretToken('sk-'.'proj-', 40).' used'],
    'openai legacy' => [fn (): string => 'key '.fakeSecretToken('sk-', 20, 'Ab1').'T3Blbk'.'FJ'.fakeSecretToken('', 20, 'Cd2').' used'],
    'anthropic' => [fn (): string => 'key '.fakeSecretToken('sk-'.'ant-api03-', 95).' used'],
    'groq' => [fn (): string => 'key '.fakeSecretToken('gs'.'k_', 52).' used'],
    'huggingface' => [fn (): string => 'key '.fakeSecretToken('h'.'f_', 34, 'abcdefghijKLMNOP').' used'],
    'sendgrid' => [fn (): string => 'key '.fakeSecretToken('S'.'G.', 22).'.'.fakeSecretToken('', 43).' used'],
    'digitalocean' => [fn (): string => 'key '.fakeSecretToken('do'.'p_v1_', 64, 'abcdef0123456789').' used'],
    'gitlab deploy token' => [fn (): string => 'key '.fakeSecretToken('gl'.'dt-', 20).' used'],
    'gitlab runner token' => [fn (): string => 'key '.fakeSecretToken('gl'.'rt-', 20).' used'],
    'shopify' => [fn (): string => 'key '.fakeSecretToken('shp'.'at_', 32, 'abcdef0123456789').' used'],
    'doppler' => [fn (): string => 'key '.fakeSecretToken('dp'.'.pt.', 43).' used'],
    'twilio' => [fn (): string => 'key '.fakeSecretToken('S'.'K', 32, 'abcdef0123456789').' used'],
    'stripe webhook secret' => [fn (): string => 'key '.fakeSecretToken('wh'.'sec_', 32).' used'],
    'telegram bot' => [fn (): string => 'key 1234567890:'.fakeSecretToken('A'.'A', 33).' used'],
    'discord webhook' => [fn (): string => 'post https://discord.com/api/webhooks/123456789012345678/'.fakeSecretToken('', 40).' done'],
]);

test('a provider token is masked', function (Closure $input): void {
    $line = $input();
    $redacted = redactLine($line);

    expect($redacted)->toContain('[REDACTED]')
        ->and($redacted)->toEndWith(' '.explode(' ', $line)[array_key_last(explode(' ', $line))]);
})->with('provider tokens');

dataset('broken or open values', [
    'unclosed double quote' => ['password="S3cr3t Passw0rd', 'password="[REDACTED]'],
    'unclosed single quote' => ["password='S3cr3t Passw0rd", "password='[REDACTED]"],
    'cut json value' => ['{"password":"S3cr3tPassw0rd', '{"password":"[REDACTED]'],
    'quoted across lines' => ["password=\"first line\nsecond line\" next=1", 'password="[REDACTED]" next=1'],
    'json number keeps braces' => ['{"db":{"password":12345678}}', '{"db":{"password":[REDACTED]}}'],
    'json number before next key' => ['{"token":1234567890,"ok":true}', '{"token":[REDACTED],"ok":true}'],
    'object under a secret name' => ['{"credentials":{"user":"app","value":"S3cr3tPassw0rd"}}', '{"credentials":{[REDACTED]}}'],
    'json env var' => [fn (): string => 'COMPOSER_AUTH={"github-oauth":{"github.com":"'.fakeSecretToken('gh'.'p_', 36).'"}}', 'COMPOSER_AUTH={[REDACTED]}'],
    'unclosed object' => ['COMPOSER_AUTH={"http-basic":{"repo":{"pwd":"S3cr3t', 'COMPOSER_AUTH={[REDACTED]'],
]);

test('a value that is cut, multi-line, or structured is masked whole', function (string|Closure $input, string $expected): void {
    $input = $input instanceof Closure ? $input() : $input;

    expect(redactLine($input))->toBe($expected);
})->with('broken or open values');

dataset('cookies, xml, and command lines', [
    'session cookie by name' => ['laravel_session=eyJpdiI6IjEyMyIsInZhbHVlIjoiYWJjIn0%3D', 'laravel_session=[REDACTED]'],
    'php session id' => ['PHPSESSID=abcdef1234567890 path=/', 'PHPSESSID=[REDACTED] path=/'],
    'express session' => ['connect.sid=s%3Aabcdef.123456', 'connect.sid=[REDACTED]'],
    'django session' => ['sessionid=abcdef1234567890', 'sessionid=[REDACTED]'],
    'document cookie' => ['document.cookie = "session=abcdef1234567890"', 'document.cookie = "[REDACTED]"'],
    'xml element' => ['<password>S3cr3tPassw0rd</password>', '<password>[REDACTED]</password>'],
    'xml element with namespace' => ['<ns:ApiKey>abc123</ns:ApiKey>', '<ns:ApiKey>[REDACTED]</ns:ApiKey>'],
    'app settings attribute' => ['<add key="ApiKey" value="abcdef1234567890" />', '<add key="ApiKey" value="[REDACTED]" />'],
    'html input' => ['<input type="password" name="password" value="hunter2xyz">', '<input type="password" name="password" value="[REDACTED]">'],
    'curl user' => ['curl -u admin:S3cr3tPassw0rd https://api.example.com', 'curl -u admin:[REDACTED] https://api.example.com'],
    'docker login' => ['docker login -u user -p S3cr3tPassw0rd registry.example.com', 'docker login -u user -p [REDACTED] registry.example.com'],
    'mysql glued password' => ['mysql -uroot -pS3cr3tPassw0rd -h db app', 'mysql -uroot -p[REDACTED] -h db app'],
    'url password under a secret name' => ['dsn=postgresql://app:S3cr3tPassw0rd@db/app', 'dsn=postgresql://app:[REDACTED]@db/app'],
]);

test('session cookies, xml values, and command-line passwords are masked', function (string $input, string $expected): void {
    expect(redactLine($input))->toBe($expected);
})->with('cookies, xml, and command lines');

dataset('lines that only look like a credential', [
    'token usage' => ['{"usage":{"prompt_tokens":123,"completion_tokens":456,"total_tokens":579}}'],
    'max tokens' => ['max_tokens=4096 model=gpt-4o'],
    'tokenizers warning' => ['huggingface/tokenizers: The current process just got forked, after parallelism has already been used.'],
    'key id' => ['api_key_id=key_01HXYZ status=revoked'],
    'timeout' => ['PASSWORD_TIMEOUT=10800'],
    'token type' => ['token_type=Bearer expires_in=3600'],
    'mysql answer' => ["Access denied for user 'app'@'10.0.0.5' (using password: YES)"],
    'secret name' => ['secret_name: app-env mounted'],
    'reset url' => ['password_reset_url=https://app.example.com/reset'],
    'key rotation' => ['auth_key_rotation: scheduled'],
    'session uuid' => ['request_id=0b1e9a6c-3c2e-4f62-9d7e-8a1b2c3d4e5f session_id=9b8a7c6d-1234-4f62-9d7e-8a1b2c3d4e5f'],
    'docker run user' => ['docker run -u 1000:1000 app'],
    'mysql prompt' => ['mysql -u root -p -h db'],
    'xml non-secret' => ['<username>app</username>'],
]);

test('a line that only looks like a credential is left alone', function (string $input): void {
    expect(redactLine($input))->toBe($input);
})->with('lines that only look like a credential');

/*
 * sakala-agent redacts a line before sending it (crates/sakala-agent-core/src/logs/redactor.rs
 * on agent main 307984a), so the API sees its output and redacts again. These
 * are the shapes the agent produces, and what the API must store.
 */
dataset('what sakala-agent sends', [
    'header masked whole' => ['[runtime] Authorization: [REDACTED]', '[runtime] Authorization: [REDACTED]'],
    'bearer masked' => ['Authorization: Bearer [REDACTED]', 'Authorization: Bearer [REDACTED]'],
    'lower-case bearer, two spaces' => ['authorization: bearer  [REDACTED]', 'authorization: bearer  [REDACTED]'],
    'quoted bearer' => ['Authorization: "Bearer [REDACTED]"', 'Authorization: "Bearer [REDACTED]"'],
    'json header' => ['{"access_token":"[REDACTED]","Authorization":"[REDACTED]"} password: [REDACTED]', '{"access_token":"[REDACTED]","Authorization":"[REDACTED]"} password: [REDACTED]'],
    'json bearer' => ['{"Authorization":"Bearer [REDACTED]"}', '{"Authorization":"Bearer [REDACTED]"}'],
    'pair' => ['TOKEN=[REDACTED]', 'TOKEN=[REDACTED]'],
    'known value' => ['connecting with [REDACTED] now, MY_THING=[REDACTED]', 'connecting with [REDACTED] now, MY_THING=[REDACTED]'],
    'prefixed token' => ['remote rejected [REDACTED]', 'remote rejected [REDACTED]'],
    'several pairs' => ['DB_PASSWORD=[REDACTED], token=[REDACTED], "password":"[REDACTED]", Cookie: [REDACTED]', 'DB_PASSWORD=[REDACTED], token=[REDACTED], "password":"[REDACTED]", Cookie: [REDACTED]'],
    'unprocessable line' => ['[REDACTED: this line could not be processed]', '[REDACTED: this line could not be processed]'],
    'proxy and x- headers' => ['Proxy-Authorization: [REDACTED] X-Authorization: [REDACTED]', 'Proxy-Authorization: [REDACTED] X-Authorization: [REDACTED]'],
    // From gmedia/sakala-agent#155 on, the
    // agent keeps the scheme and masks the whole credential, as the API does.
    'basic, scheme kept' => ['Authorization: Basic [REDACTED]', 'Authorization: Basic [REDACTED]'],
    'token, scheme kept' => ['Authorization: Token [REDACTED]', 'Authorization: Token [REDACTED]'],
    'digest, scheme kept' => ['Authorization: Digest [REDACTED]', 'Authorization: Digest [REDACTED]'],
    'upper-case scheme kept' => ['AUTHORIZATION: BASIC [REDACTED]', 'AUTHORIZATION: BASIC [REDACTED]'],
    'json, scheme kept' => ['{"Authorization":"Token [REDACTED]"}', '{"Authorization":"Token [REDACTED]"}'],
    'python dict, scheme kept' => ["headers: {'Authorization': 'Basic [REDACTED]'}", "headers: {'Authorization': 'Basic [REDACTED]'}"],
    'proxy, scheme kept' => ['Proxy-Authorization: Basic [REDACTED]', 'Proxy-Authorization: Basic [REDACTED]'],
    // Older agents (0.20.0 and before) mask only the first word after
    // `Authorization:`, so a Basic or Token credential arrives in the
    // clear; the API masks it.
    'basic credential the agent left' => ['Authorization: [REDACTED] dXNlcjpwYXNzd29yZA==', 'Authorization: [REDACTED] [REDACTED]'],
    'token credential the agent left' => ['Authorization: [REDACTED] 4f9a8b7c6d5e4f3a2b1c', 'Authorization: [REDACTED] [REDACTED]'],
    'a plain word after the marker stays' => ['Authorization: [REDACTED] missing', 'Authorization: [REDACTED] missing'],
]);

test('a line sakala-agent already redacted is stored right', function (string $input, string $expected): void {
    expect(redactLine($input))->toBe($expected);
})->with('what sakala-agent sends');

/*
 * Redacting a redacted line must change nothing: the agent redacts first,
 * the API again, and a retried report goes through the API twice. Every
 * input of every table above is checked, the credential lines and the lines
 * that must stay alike, and brackets that were balanced stay balanced.
 */
function assertIdempotentAndBalanced(string|Closure $input): void
{
    $input = $input instanceof Closure ? $input() : $input;
    $once = redactLine($input);

    expect(redactLine($once))->toBe($once, "redacting twice changed: {$input}");

    foreach (['[' => ']', '{' => '}', '(' => ')'] as $open => $close) {
        if (substr_count($input, $open) === substr_count($input, $close)) {
            expect(substr_count($once, $open))->toBe(substr_count($once, $close), "{$open}{$close} unbalanced after redacting: {$input}");
        }
    }
}

foreach ([
    'regressions from the 2026-11-30 audit',
    'lines with a credential',
    'lines without a credential',
    'authorization in every shape',
    'provider tokens',
    'broken or open values',
    'cookies, xml, and command lines',
    'lines that only look like a credential',
    'what sakala-agent sends',
] as $table) {
    test("redacting twice changes nothing: {$table}", function (string|Closure $input): void {
        assertIdempotentAndBalanced($input);
    })->with($table);
}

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
        str_repeat('ey-', 20_000),
        str_repeat('{', 60_000),
        'password='.str_repeat('{', 60_000),
        str_repeat('password="', 6_000),
        str_repeat('<password>', 6_000),
        str_repeat('Authorization: ', 4_000),
        'curl '.str_repeat('-u a', 15_000),
        str_repeat('curl ', 12_000),
        str_repeat('mysql ', 10_000),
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
