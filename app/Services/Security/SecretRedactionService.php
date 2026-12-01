<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * Masks credentials in deployment logs, events, and agent failure messages
 * before they are stored or broadcast. Every member of a workspace, `viewer`
 * included, reads those lines.
 *
 * Two layers, in this order:
 *
 * 1. The exact values of the project's secret variables ({@see ProjectSecretValues}).
 *    This is the reliable layer.
 * 2. Patterns, a safety net for what nobody marked secret: credential shapes
 *    first (private keys, auth headers, cookies, URL passwords, command-line
 *    passwords, tokens with a published format, XML elements), then
 *    `NAME=value` pairs whose name {@see SecretKeyRules} calls secret. The
 *    specific rules run first so the generic one cannot eat the scheme of
 *    `Authorization: Bearer <token>` and leave the token.
 *
 * No maintained PHP library redacts free text (checked on Packagist,
 * 2026-11-30: fuko-php/masked masks array keys only, tiime/monolog-masker is a
 * beta, sirix/redaction has no named maintainer), so the token shapes follow
 * the rules of gitleaks v8.30.1 (config/gitleaks.toml, MIT,
 * https://github.com/gitleaks/gitleaks), rule IDs noted per pattern. Lengths
 * are relaxed where noted so a cut or test token is still caught. Console
 * (`src/lib/features/secrets/redact-secrets.ts`) runs the same rules in the
 * same order.
 *
 * No pattern nests quantifiers, values are scanned possessively, and names
 * are bounded in length; the unit test feeds long hostile lines to keep it so.
 * If PCRE still fails, the whole line is masked rather than stored as is.
 */
final class SecretRedactionService
{
    private const REDACTED = '[REDACTED]';

    /** Normalized names the auth header rule owns; see {@see self::AUTH_HEADER}. */
    private const AUTH_HEADERS = ['AUTHORIZATION', 'PROXY_AUTHORIZATION', 'X_AUTHORIZATION'];

    /**
     * Private key blocks, cut at the end of the text when the END line is
     * missing (a log line holds one line of the block). gitleaks `private-key`.
     */
    private const PRIVATE_KEY = '/-----BEGIN[ A-Z0-9_-]{0,100}PRIVATE KEY(?: BLOCK)?-----(?:[\s\S]*?-----END[ A-Z0-9_-]{0,100}PRIVATE KEY(?: BLOCK)?-----|[\s\S]*+)/';

    /**
     * An `Authorization` header in every shape logs print it: `Authorization:
     * Bearer x`, JSON, `'Authorization' => 'Token x'`, `Authorization :=`,
     * Python `('Authorization', 'Bearer x')`, Go `map[Authorization:[Bearer x]]`,
     * and VarDumper `"authorization" => array:1 [ 0 => "Bearer x" ]`. Keeps
     * the name and the scheme, masks the credential; a `Digest` header is
     * masked to the end of the line, since its parameters are the credential.
     *
     * A value that is already `[REDACTED]` or `<scheme> [REDACTED]` (masked by
     * sakala-agent, or by an earlier pass) is left as it is: the look-aheads
     * refuse it, the prefix is possessive so the pattern cannot retry without
     * it, and a credential never contains `[`.
     */
    private const AUTH_HEADER = '/\b((?:proxy-|x-)?authorization(?:\\\\?["\'][ \t]*+,|\\\\?["\']?[ \t]*+(?::=|=>|:(?!=)|=(?!>)))[ \t]*+(?!\\\\?["\']?(?:[a-z][a-z0-9_-]*+[ \t]++)?\[REDACTED\])(?:array:\d++[ \t]*+\[[ \t]*+\d++[ \t]*+=>[ \t]*+|\[)?+\\\\?["\']?)(?!(?:[a-z][a-z0-9_-]*+[ \t]++)?\[REDACTED\])(?:(digest)[ \t]++[^\r\n]*+|(?:([a-z][a-z0-9_-]*+)[ \t]++)?([^\s"\'\\\\;\[\])]++))/i';

    /**
     * What sakala-agent leaves of a scheme header: it masks the first word
     * after `Authorization:`, so `Authorization: Basic <credential>` arrives as
     * `Authorization: [REDACTED] <credential>`. A credential-shaped word right
     * after that marker is masked too. It runs in the same pass as
     * {@see self::AUTH_HEADER}, so redacting twice changes nothing.
     */
    private const AUTH_LEFTOVER = '/\b((?:proxy-|x-)?authorization\\\\?["\']?[ \t]*+(?::=|=>|:(?!=)|=(?!>))[ \t]*+\\\\?["\']?\[REDACTED\][ \t]++)(?=[A-Za-z0-9+\/._~-]*[0-9=])[A-Za-z0-9+\/._~-]{8,}+=*+/i';

    /** `Cookie:` and `Set-Cookie:` header lines carry session tokens; the whole value goes. */
    private const COOKIE_HEADER = '/(?<![A-Za-z0-9_-])((?:Set-)?Cookie[ \t]*:[ \t]*)[^\r\n]++/i';

    /**
     * A bearer or basic credential outside a header, in any letter case. It
     * needs a digit, so "Bearer token" in a sentence stays.
     */
    private const BARE_AUTH_SCHEME = '/\b((?i:bearer|basic))[ \t]++(?=[A-Za-z0-9._~+\/-]*\d)[A-Za-z0-9._~+\/-]{8,}+=*+/';

    /**
     * `scheme://user:password@host` for every scheme (postgres, mysql, redis,
     * amqp, https, git+ssh). The user and host stay: they help debugging and
     * are not credentials. The password runs to the last `@` of the authority.
     */
    private const URL_PASSWORD = '/\b([a-z][a-z0-9+.-]{0,31}:\/\/[^\s\/?#@:]*+):[^\s\/?#]*@/i';

    /**
     * Passwords that tools take as an argument, where the shape is precise
     * enough to tell a password from other flags: `curl -u user:password`,
     * `docker login -p password`, and `mysql -ppassword` (the value glued to
     * `-p`; a bare `-p` asks for it). The flag must follow the command within
     * 256 characters, so `curl curl curl ...` cannot rescan the line.
     *
     * @var list<string>
     */
    private const COMMAND_PASSWORDS = [
        '/\bcurl\b[^\r\n]{0,256}?[ \t](?:-u|--user)(?:[ \t]++|=)["\']?[^\s:"\']++:\K[^\s"\']++/',
        '/\bdocker[ \t]++login\b[^\r\n]{0,256}?[ \t](?:-p|--password)(?:[ \t]++|=)\K[^\s"\']++/',
        '/\b(?:mysql|mysqldump|mysqladmin|mariadb|mariadb-dump)\b[^\r\n]{0,256}?[ \t]-p\K[^\s-][^\s]*+/',
    ];

    /**
     * Credentials with a published shape, as pattern => gitleaks rule ID.
     *
     * @var array<string, string>
     */
    private const TOKEN_PATTERNS = [
        '/\b(?:A3T[A-Z0-9]|AKIA|ASIA|ABIA|ACCA)[A-Z2-7]{16}\b/' => 'aws-access-token',
        // github-pat, github-oauth, github-app-token, github-refresh-token, and
        // github-fine-grained-pat fix the length (36 and 82); any length is
        // masked here, as before, so a cut or test token is caught too.
        '/\bgh[pousr]_[A-Za-z0-9_-]++/' => 'github-*',
        '/\bgithub_pat_[A-Za-z0-9_-]++/' => 'github-fine-grained-pat',
        // gitlab-pat, gitlab-deploy-token, gitlab-ptt, gitlab-rrt,
        // gitlab-runner-authentication-token, gitlab-cicd-job-token,
        // gitlab-feature-flag-client-token, gitlab-feed-token,
        // gitlab-incoming-mail-token, gitlab-kubernetes-agent-token,
        // gitlab-oauth-app-secret, gitlab-scim-token; 20 or more characters.
        '/\bgl(?:pat|dt|ptt|rt|cbt|ffct|ft|imt|agent|oas|soat)-[\w.-]{20,}+/' => 'gitlab-*',
        '/\bGR1348941[\w-]{20,}+/' => 'gitlab-rrt',
        '/\bnpm_[A-Za-z0-9]{36}\b/' => 'npm-access-token',
        '/\bpypi-AgEIcHlwaS5vcmc[\w-]{50,}+/' => 'pypi-upload-token',
        // Secret and restricted keys; `pk_` keys are public.
        '/\b(?:sk|rk)_(?:test|live|prod)_[A-Za-z0-9]{10,99}+/' => 'stripe-access-token',
        '/\bwhsec_[A-Za-z0-9]{24,}+/' => 'not in gitleaks: Stripe webhook signing secret',
        // Anthropic before OpenAI: both start with `sk-`. gitleaks fixes 93
        // characters and an `AA` end; 20 or more here.
        '/\bsk-ant-(?:api03|admin01)-[\w-]{20,}+/' => 'anthropic-api-key, anthropic-admin-api-key',
        // gitleaks wants the `T3BlbkFJ` marker; the prefix is precise enough.
        '/\bsk-(?:proj|svcacct|admin)-[\w-]{20,}+/' => 'openai-api-key',
        '/\bsk-[A-Za-z0-9]{20}T3BlbkFJ[A-Za-z0-9]{20}\b/' => 'openai-api-key (legacy)',
        '/\bgsk_[A-Za-z0-9]{50,}+/' => 'not in gitleaks: Groq API key',
        '/\bpplx-[A-Za-z0-9]{48}\b/' => 'perplexity-api-key',
        '/\b(?:hf|api_org)_[A-Za-z]{34}\b/' => 'huggingface-access-token, huggingface-organization-api-token',
        '/\bSG\.[\w=.-]{66}(?![\w=.-])/' => 'sendgrid-api-token',
        '/\bxkeysib-[a-f0-9]{64}-[A-Za-z0-9]{16}\b/' => 'sendinblue-api-token',
        '/\bdo[opr]_v1_[a-f0-9]{64}\b/' => 'digitalocean-pat, digitalocean-access-token, digitalocean-refresh-token',
        '/\bshp(?:at|ca|pa|ss)_[a-fA-F0-9]{32}\b/' => 'shopify-*',
        '/\bdp\.(?:pt|st|sa|ct|scim|audit)\.[A-Za-z0-9]{40,}+/' => 'doppler-api-token',
        '/\bSK[0-9a-fA-F]{32}\b/' => 'twilio-api-key',
        '/\bhv[sb]\.[\w-]{90,}+/' => 'vault-service-token, vault-batch-token',
        '/\bglsa_[A-Za-z0-9]{32}_[A-Fa-f0-9]{8}\b/' => 'grafana-service-account-token',
        '/\bglc_[A-Za-z0-9+\/]{32,400}+={0,3}/' => 'grafana-cloud-api-token',
        '/\bHRKU-AA[\w-]{58}\b/' => 'heroku-api-key-v2',
        '/\blin_api_[A-Za-z0-9]{40}\b/' => 'linear-api-key',
        '/\bntn_\d{11}[A-Za-z0-9]{35}\b/' => 'notion-api-token',
        '/\bpscale_(?:tkn|oauth|pw)_[\w=.-]{32,64}+/' => 'planetscale-*',
        '/\bPMAK-[a-fA-F0-9]{24}-[a-fA-F0-9]{34}\b/' => 'postman-api-token',
        '/\bpul-[a-f0-9]{40}\b/' => 'pulumi-api-token',
        '/\brubygems_[a-f0-9]{48}\b/' => 'rubygems-api-token',
        '/\bsntryu_[a-f0-9]{64}\b/' => 'sentry-user-token',
        '/\bdapi[a-f0-9]{32}(?:-\d)?\b/' => 'databricks-api-token',
        '/\bAGE-SECRET-KEY-1[QPZRY9X8GF2TVDW0S3JN54KHCE6MUA7L]{58}/' => 'age-secret-key',
        // gitleaks wants "telegr" nearby; the digits, colon, and `AA` are
        // precise enough without it.
        '/\b\d{8,10}:AA[\w-]{33}\b/' => 'telegram-bot-api-token',
        '/\bxox[abeoprs]-[0-9A-Za-z-]{10,}+/' => 'slack-bot-token, slack-user-token, slack-legacy-token',
        '/\bxapp-\d-[A-Za-z0-9]++-\d++-[A-Za-z0-9]++/' => 'slack-app-token',
        // The path is the credential.
        '/\bhooks\.slack\.com\/(?:services|workflows|triggers)\/[A-Za-z0-9+\/]{43,56}+/' => 'slack-webhook-url',
        '/\bdiscord(?:app)?\.com\/api\/webhooks\/\d{5,30}+\/[\w-]{20,}+/' => 'not in gitleaks: Discord webhook URL',
        '/\bAIza[\w-]{35}(?![\w-])/' => 'gcp-api-key',
        // Header and payload both start with `ey`, the base64 of `{"`. gitleaks
        // wants 17 characters each; 10 here, so `{"sub":"1"}` is caught. The
        // start must not follow a token character, so a long run is tried once.
        '/(?<![A-Za-z0-9_-])ey[A-Za-z0-9_-]{10,}+\.ey[A-Za-z0-9_\/-]{10,}+\.(?:[A-Za-z0-9_\/-]{10,}+={0,2})?/' => 'jwt',
        '/\bbase64:[A-Za-z0-9+\/]{32,}+={0,2}/' => 'not in gitleaks: Laravel APP_KEY',
    ];

    /** `<password>value</password>` and other elements named like a secret. */
    private const XML_ELEMENT = '/<([A-Za-z_][\w.:-]{0,63}+)>([^<]*+)<\/\1>/';

    /** `<add key="ApiKey" value="..."/>`, `<input name="password" value="...">`. */
    private const XML_ATTRIBUTE = '/\b((?:key|name)=(["\'])([^"\'<>\r\n]{1,128}+)\2[ \t]++value=(["\']))([^"\'<>\r\n]*+)\4/i';

    /**
     * The name and separator of `NAME=value`, `NAME: value`, `"name": "value"`,
     * `\"name\":\"value\"`, `name => 'value'`, `--name=value`, `?name=value&`.
     * Whether the name is secret is decided by {@see SecretKeyRules}; only then
     * is the value read, so a long value after a name that is not secret is
     * never scanned twice.
     */
    private const PAIR_KEY = '/(?<![A-Za-z0-9_.])(?<kq>\\\\?["\']?)(?<key>[A-Za-z_][A-Za-z0-9_.-]{0,127}+)\k<kq>[ \t]*+(?:=>|:=|=|:)[ \t]*+/';

    /**
     * The value at the offset where {@see self::PAIR_KEY} ended: a quoted
     * value to its closing quote (across lines), a quote that is never closed
     * to the end of the text (an agent cuts a line at 4,096 bytes), or an
     * unquoted value up to whitespace, a quote, `&`, or `;`.
     */
    private const PAIR_VALUE = '/\G(?:"(?:[^"\\\\]|\\\\[\s\S])*+"|\\\\"(?:[^"\\\\]|\\\\[^"])*+\\\\"|\'[^\']*+\'|(?:\\\\"|["\'])[\s\S]*+|[^\s"\'&;]++)/';

    /** A value right after an auth header name that the header rule already masked. */
    private const AUTH_DONE = '/\G[^\r\n]{0,64}?\[REDACTED\]/';

    /** Values that answer a question rather than hold a secret: `(using password: YES)`. */
    private const NOT_A_SECRET_VALUE = '/^(?:yes|no|true|false|null|nil|none|undefined|\*++)$/i';

    /** A URL whose password the URL rule masked; user and host stay readable. */
    private const MASKED_URL = '/^["\']?[a-z][a-z0-9+.-]{0,31}:\/\/[^\s\/?#@]*\[REDACTED\]@/i';

    /** Unquoted values in JSON end at these, so `{"password":1234}` keeps its braces. */
    private const JSON_VALUE_END = ',}]';

    public function __construct(
        private readonly SecretKeyRules $keyRules = new SecretKeyRules,
    ) {}

    /**
     * @param  list<string>  $knownValues  Exact values to remove first, typically
     *                                     from {@see ProjectSecretValues}.
     */
    public function redactString(string $value, array $knownValues = []): string
    {
        if ($knownValues !== []) {
            // strtr prefers the longest match, so a value that contains another
            // one is replaced whole.
            $value = strtr($value, array_fill_keys($knownValues, self::REDACTED));
        }

        $steps = [
            static fn (string $v): ?string => preg_replace(self::PRIVATE_KEY, self::REDACTED, $v),
            static fn (string $v): ?string => preg_replace_callback(
                self::AUTH_HEADER,
                static fn (array $m): string => match (true) {
                    ($m[2] ?? '') !== '' => $m[1].$m[2].' '.self::REDACTED,
                    ($m[3] ?? '') !== '' => $m[1].$m[3].' '.self::REDACTED,
                    default => $m[1].self::REDACTED,
                },
                $v,
            ),
            static fn (string $v): ?string => preg_replace(self::AUTH_LEFTOVER, '$1'.self::REDACTED, $v),
            static fn (string $v): ?string => preg_replace(self::COOKIE_HEADER, '$1'.self::REDACTED, $v),
            static fn (string $v): ?string => preg_replace(self::BARE_AUTH_SCHEME, '$1 '.self::REDACTED, $v),
            static fn (string $v): ?string => preg_replace(self::URL_PASSWORD, '$1:'.self::REDACTED.'@', $v),
            static fn (string $v): ?string => preg_replace(self::COMMAND_PASSWORDS, self::REDACTED, $v),
            static fn (string $v): ?string => preg_replace(array_keys(self::TOKEN_PATTERNS), self::REDACTED, $v),
            fn (string $v): ?string => preg_replace_callback(
                self::XML_ELEMENT,
                fn (array $m): string => $this->isSecretName($m[1]) && $m[2] !== ''
                    ? "<{$m[1]}>".self::REDACTED."</{$m[1]}>"
                    : $m[0],
                $v,
            ),
            fn (string $v): ?string => preg_replace_callback(
                self::XML_ATTRIBUTE,
                fn (array $m): string => $this->isSecretName($m[3]) && $m[5] !== ''
                    ? $m[1].self::REDACTED.$m[4]
                    : $m[0],
                $v,
            ),
            fn (string $v): ?string => $this->redactKeyValues($v),
        ];

        foreach ($steps as $step) {
            $value = $step($value);

            if ($value === null) {
                // A pattern hit a PCRE limit. Losing the line is better than
                // storing it unredacted.
                return self::REDACTED;
            }
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>|null  $values
     * @param  list<string>  $knownValues
     * @return array<array-key, mixed>|null
     */
    public function redactArray(?array $values, array $knownValues = []): ?array
    {
        if ($values === null) {
            return null;
        }

        $redacted = [];

        foreach ($values as $key => $value) {
            $redacted[$key] = $this->keyRules->isSecret($key)
                ? self::REDACTED
                : match (true) {
                    is_string($value) => $this->redactString($value, $knownValues),
                    is_array($value) => $this->redactArray($value, $knownValues),
                    default => $value,
                };
        }

        return $redacted;
    }

    /** An XML name such as `ns:password` is judged by its local part. */
    private function isSecretName(string $name): bool
    {
        $colon = strrpos($name, ':');

        return $this->keyRules->isSecret($colon === false ? $name : substr($name, $colon + 1));
    }

    /**
     * Walks the pairs left to right. A pair whose name is not secret keeps its
     * value and the scan goes on from the start of that value, so a pair
     * inside it (`env: DB_PASSWORD=x`) is still found. A loop, not recursion:
     * `a:a:a:...` must not grow the stack.
     */
    private function redactKeyValues(string $value): ?string
    {
        $redacted = '';
        $offset = 0;
        $length = strlen($value);

        while (true) {
            $found = preg_match(self::PAIR_KEY, $value, $key, PREG_OFFSET_CAPTURE, $offset);

            if ($found === false) {
                return null;
            }

            if ($found === 0) {
                return $redacted.substr($value, $offset);
            }

            // The scan goes on right after the separator, inside the value.
            $valueStart = $key[0][1] + strlen($key[0][0]);
            $redacted .= substr($value, $offset, $valueStart - $offset);
            $offset = $valueStart;
            $name = $key['key'][0];

            if ($valueStart >= $length || ! $this->keyRules->isSecret($name)) {
                continue;
            }

            if (in_array(implode('_', SecretKeyRules::words($name)), self::AUTH_HEADERS, true)) {
                $done = preg_match(self::AUTH_DONE, $value, $unused, 0, $valueStart);

                if ($done === false) {
                    return null;
                }

                if ($done === 1) {
                    continue;
                }
            }

            $pairValue = $this->pairValue($value, $valueStart, $key['kq'][0] !== '');

            if ($pairValue === null) {
                return null;
            }

            [$text, $masked] = $pairValue;
            $redacted .= $masked;
            $offset = $valueStart + strlen($text);
        }
    }

    /**
     * The value that starts at `$start`, and what replaces it.
     *
     * @return array{0: string, 1: string}|null
     */
    private function pairValue(string $value, int $start, bool $quotedKey): ?array
    {
        if (substr_compare($value, self::REDACTED, $start, strlen(self::REDACTED)) === 0) {
            // A shape rule already masked it: `Set-Cookie: [REDACTED]`.
            return [self::REDACTED, self::REDACTED];
        }

        $first = $value[$start];

        if ($first === '{' || $first === '[') {
            $text = substr($value, $start, $this->balancedLength($value, $start));
            $closed = strlen($text) > 1 && str_ends_with($text, $first === '{' ? '}' : ']');

            return [$text, $first.self::REDACTED.($closed ? substr($text, -1) : '')];
        }

        $found = preg_match(self::PAIR_VALUE, $value, $match, 0, $start);

        if ($found === false) {
            return null;
        }

        if ($found === 0) {
            return ['', ''];
        }

        $text = $match[0];

        if ($quotedKey && ! in_array($text[0], ['"', "'", '\\'], true)) {
            // JSON: `{"password":12345678}` ends the value at `}`.
            $text = substr($text, 0, strcspn($text, self::JSON_VALUE_END));
        }

        if ($text === '' || $this->keepsValue($text)) {
            return [$text, $text];
        }

        return [$text, $this->quoted($text)];
    }

    /**
     * Length of the bracketed value at `$start` up to its matching bracket,
     * skipping brackets inside strings; the rest of the text when it is never
     * closed. One pass, so a hostile `{{{{` stays linear.
     */
    private function balancedLength(string $value, int $start): int
    {
        $depth = 0;
        $quote = null;
        $length = strlen($value);

        for ($i = $start; $i < $length; $i++) {
            $char = $value[$i];

            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '{' || $char === '[') {
                $depth++;
            } elseif (($char === '}' || $char === ']') && --$depth === 0) {
                return $i - $start + 1;
            }
        }

        return $length - $start;
    }

    private function keepsValue(string $text): bool
    {
        // Already masked, a URL whose password is masked
        // (`dsn=postgresql://app:[REDACTED]@db/app`), or an answer such as
        // `(using password: YES)`.
        return str_starts_with($text, self::REDACTED)
            || preg_match(self::MASKED_URL, $text) === 1
            || preg_match(self::NOT_A_SECRET_VALUE, trim(rtrim($text, '),;'), '"\'')) === 1;
    }

    /**
     * Keeps the quotes around a masked value so JSON stays JSON; a quote that
     * is never closed keeps only the opening one.
     */
    private function quoted(string $value): string
    {
        foreach (['\\"', '"', "'"] as $quote) {
            if (! str_starts_with($value, $quote)) {
                continue;
            }

            $closed = strlen($value) >= 2 * strlen($quote) && str_ends_with($value, $quote);

            return $quote.self::REDACTED.($closed ? $quote : '');
        }

        return self::REDACTED;
    }
}
