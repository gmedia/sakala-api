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
 *    first (private keys, auth headers, URL passwords, tokens with a published
 *    format), then `NAME=value` pairs whose name {@see SecretKeyRules} calls
 *    secret. The specific rules run first so the generic one cannot eat the
 *    scheme of `Authorization: Bearer <token>` and leave the token.
 *
 * No maintained PHP library redacts free text (checked on Packagist,
 * 2026-11-30: fuko-php/masked masks array keys only, tiime/monolog-masker is a
 * beta, sirix/redaction has no named maintainer), so the token shapes follow
 * the rules of gitleaks v8.30.1 (config/gitleaks.toml, MIT,
 * https://github.com/gitleaks/gitleaks), rule IDs noted per pattern. Lengths
 * are relaxed where noted so a cut or test token is still caught.
 *
 * No pattern nests quantifiers, values are scanned possessively, and names
 * are bounded in length; the unit test feeds long hostile lines to keep it so.
 * If PCRE still fails, the whole line is masked rather than stored as is.
 */
final class SecretRedactionService
{
    private const REDACTED = '[REDACTED]';

    /** Header names whose value is `<scheme> <credential>` or a bare credential. */
    private const AUTH_HEADERS = ['AUTHORIZATION', 'PROXY_AUTHORIZATION'];

    /**
     * Private key blocks, cut at the end of the text when the END line is
     * missing (a log line holds one line of the block). gitleaks `private-key`.
     */
    private const PRIVATE_KEY = '/-----BEGIN[ A-Z0-9_-]{0,100}PRIVATE KEY(?: BLOCK)?-----(?:[\s\S]*?-----END[ A-Z0-9_-]{0,100}PRIVATE KEY(?: BLOCK)?-----|[\s\S]*+)/';

    /**
     * `Authorization: Bearer x`, `"authorization":"Basic x"`, `Authorization=x`:
     * keeps the header name and the scheme, masks the credential.
     */
    private const AUTH_HEADER = '/\b((?:Proxy-)?Authorization\\\\?["\']?[ \t]*[:=][ \t]*\\\\?["\']?)(?:([A-Za-z][A-Za-z0-9_-]*+)[ \t]+)?([^\s"\'\\\\,;]++)/i';

    /** `Cookie:` and `Set-Cookie:` header lines carry session tokens; the whole value goes. */
    private const COOKIE_HEADER = '/(?<![A-Za-z0-9_-])((?:Set-)?Cookie[ \t]*:[ \t]*)[^\r\n]++/i';

    /**
     * A bearer or basic credential outside a header (`curl -H "..."` is caught
     * above). It needs a digit, so "Bearer token" in a sentence stays.
     */
    private const BARE_AUTH_SCHEME = '/\b([Bb]earer|[Bb]asic)[ \t]++(?=[A-Za-z0-9._~+\/-]*\d)[A-Za-z0-9._~+\/-]{8,}+=*+/';

    /**
     * `scheme://user:password@host` for every scheme (postgres, mysql, redis,
     * amqp, https, git+ssh). The user and host stay: they help debugging and
     * are not credentials. The password runs to the last `@` of the authority.
     */
    private const URL_PASSWORD = '/\b([a-z][a-z0-9+.-]{0,31}:\/\/[^\s\/?#@:]*+):[^\s\/?#]*@/i';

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
        '/\bglpat-[\w-]{20,}+/' => 'gitlab-pat',
        '/\bnpm_[A-Za-z0-9]{36}\b/' => 'npm-access-token',
        // Secret and restricted keys; `pk_` keys are public.
        '/\b(?:sk|rk)_(?:test|live|prod)_[A-Za-z0-9]{10,99}+/' => 'stripe-access-token',
        '/\bxox[abeoprs]-[0-9A-Za-z-]{10,}+/' => 'slack-bot-token, slack-user-token, slack-legacy-token',
        '/\bxapp-\d-[A-Za-z0-9]++-\d++-[A-Za-z0-9]++/' => 'slack-app-token',
        // The path is the credential.
        '/\bhooks\.slack\.com\/(?:services|workflows|triggers)\/[A-Za-z0-9+\/]{43,56}+/' => 'slack-webhook-url',
        '/\bAIza[\w-]{35}(?![\w-])/' => 'gcp-api-key',
        // Header and payload both start with `ey`, the base64 of `{"`. gitleaks
        // wants 17 characters each; 10 here, so `{"sub":"1"}` is caught.
        '/\bey[A-Za-z0-9_-]{10,}+\.ey[A-Za-z0-9_\/-]{10,}+\.(?:[A-Za-z0-9_\/-]{10,}+={0,2})?/' => 'jwt',
        '/\bbase64:[A-Za-z0-9+\/]{32,}+={0,2}/' => 'not in gitleaks: Laravel APP_KEY',
    ];

    /**
     * The name and separator of `NAME=value`, `NAME: value`, `"name": "value"`,
     * `\"name\":\"value\"`, `name => 'value'`, `--name=value`, `?name=value&`.
     * Whether the name is secret is decided by {@see SecretKeyRules}; only then
     * is {@see self::PAIR_VALUE} read, so a long value after a name that is not
     * secret is never scanned twice.
     */
    private const PAIR_KEY = '/(?<![A-Za-z0-9_.])(?<kq>\\\\?["\']?)(?<key>[A-Za-z_][A-Za-z0-9_.-]{0,127}+)\k<kq>[ \t]*+(?:=>|:=|=|:)[ \t]*+/';

    /**
     * The value at the offset where {@see self::PAIR_KEY} ended. A quoted value
     * ends at its closing quote on the same line; an unquoted one at
     * whitespace, a quote, or `&`.
     */
    private const PAIR_VALUE = '/\G(?:"(?:[^"\\\\\r\n]|\\\\.)*+"|\\\\"(?:[^"\\\\\r\n]|\\\\[^"\r\n])*+\\\\"|\'[^\'\r\n]*+\'|[^\s"\'&]++)/';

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
                static fn (array $m): string => $m[1].($m[2] === '' ? '' : $m[2].' ').self::REDACTED,
                $v,
            ),
            static fn (string $v): ?string => preg_replace(self::COOKIE_HEADER, '$1'.self::REDACTED, $v),
            static fn (string $v): ?string => preg_replace(self::BARE_AUTH_SCHEME, '$1 '.self::REDACTED, $v),
            static fn (string $v): ?string => preg_replace(self::URL_PASSWORD, '$1:'.self::REDACTED.'@', $v),
            static fn (string $v): ?string => preg_replace(array_keys(self::TOKEN_PATTERNS), self::REDACTED, $v),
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

            if (! $this->keyRules->isSecret($key['key'][0])) {
                continue;
            }

            $found = preg_match(self::PAIR_VALUE, $value, $pairValue, 0, $valueStart);

            if ($found === false) {
                return null;
            }

            if ($found === 0) {
                continue;
            }

            $redacted .= $this->keepsValue($key['key'][0], $pairValue[0]) ? $pairValue[0] : $this->quoted($pairValue[0]);
            $offset = $valueStart + strlen($pairValue[0]);
        }
    }

    private function keepsValue(string $key, string $value): bool
    {
        // The header rule above owns `Authorization`; masking here would hide
        // the scheme it kept. And in `https://x-access-token:[REDACTED]@github.com`
        // the URL rule already masked the password; the host after it stays.
        return in_array(implode('_', SecretKeyRules::words($key)), self::AUTH_HEADERS, true)
            || str_starts_with($value, self::REDACTED.'@');
    }

    /**
     * Keeps the quotes around a masked value so JSON stays JSON.
     */
    private function quoted(string $value): string
    {
        foreach (['\\"', '"', "'"] as $quote) {
            if (str_starts_with($value, $quote) && str_ends_with($value, $quote) && strlen($value) >= 2 * strlen($quote)) {
                return $quote.self::REDACTED.$quote;
            }
        }

        return self::REDACTED;
    }
}
