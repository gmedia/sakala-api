<?php

declare(strict_types=1);

namespace App\Services\Security;

use RuntimeException;

/**
 * Decides whether a variable, header, or field name holds a credential
 * (`DB_PASS`, `apiKey`, `X-Auth-Token`, `Authorization`).
 *
 * The rules are data in `resources/data/secret-key-rules.json`, which Console
 * copies byte for byte for its `.env` import and its failure summary, so the
 * three places that judge a name agree. The file explains the algorithm; this
 * class and Console's `secret-key-rules.ts` implement the same one, and both
 * test the `examples` in the file.
 */
final class SecretKeyRules
{
    private const RULES_PATH = 'data/secret-key-rules.json';

    /** Separator the normalized words are joined with, as in `DB_PASSWORD`. */
    private const WORD_SEPARATOR = '_';

    /**
     * Names come from log lines, so the memo is bounded: a long-lived worker
     * must not grow with every new name an application prints.
     */
    private const CACHE_LIMIT = 1024;

    /** @var array{keys: list<string>, secret_suffixes: list<string>, not_secret_last_words: list<string>, secret_despite_last_word: list<string>, word_endings: list<string>, words: list<string>, compound_words: list<string>, not_secret_key_qualifiers: list<string>, suffix_words: list<string>, examples: array{secret: list<string>, not_secret: list<string>}}|null */
    private static ?array $rules = null;

    /** @var array<string, bool> */
    private array $cache = [];

    public function isSecret(int|string $name): bool
    {
        $name = (string) $name;

        if (array_key_exists($name, $this->cache)) {
            return $this->cache[$name];
        }

        if (count($this->cache) >= self::CACHE_LIMIT) {
            $this->cache = [];
        }

        return $this->cache[$name] = $this->classify($name);
    }

    /**
     * @return array{secret: list<string>, not_secret: list<string>}
     */
    public static function examples(): array
    {
        return self::rules()['examples'];
    }

    /**
     * `dbPassword`, `db-password`, and `DB.PASSWORD` all become `DB_PASSWORD`.
     *
     * @return list<string>
     */
    public static function words(string $name): array
    {
        // apiKey -> api_Key, APIKey -> API_Key, so camelCase splits into words.
        $split = preg_replace(['/([a-z0-9])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'], '$1_$2', $name) ?? $name;

        return array_values(array_filter(
            preg_split('/[^A-Z0-9]+/', strtoupper($split)) ?: [],
            static fn (string $word): bool => $word !== '',
        ));
    }

    private function classify(string $name): bool
    {
        $rules = self::rules();
        $words = self::words($name);
        $count = count($words);

        if ($count === 0) {
            return false;
        }

        $joined = implode(self::WORD_SEPARATOR, $words);

        if (in_array($joined, $rules['keys'], true)) {
            return true;
        }

        foreach ($rules['secret_suffixes'] as $suffix) {
            if ($joined === $suffix || str_ends_with($joined, self::WORD_SEPARATOR.$suffix)) {
                return true;
            }
        }

        if (in_array($words[$count - 1], $rules['not_secret_last_words'], true)) {
            return array_intersect($words, $rules['secret_despite_last_word']) !== [];
        }

        foreach ($words as $index => $word) {
            foreach ($rules['word_endings'] as $ending) {
                if (str_ends_with($word, $ending)) {
                    return true;
                }
            }

            if (in_array($word, $rules['words'], true)) {
                return true;
            }

            if ($count >= 2
                && in_array($word, $rules['compound_words'], true)
                && ($index === 0 || ! in_array($words[$index - 1], $rules['not_secret_key_qualifiers'], true))) {
                return true;
            }
        }

        return $count >= 2 && in_array($words[$count - 1], $rules['suffix_words'], true);
    }

    /**
     * @return array{keys: list<string>, secret_suffixes: list<string>, not_secret_last_words: list<string>, secret_despite_last_word: list<string>, word_endings: list<string>, words: list<string>, compound_words: list<string>, not_secret_key_qualifiers: list<string>, suffix_words: list<string>, examples: array{secret: list<string>, not_secret: list<string>}}
     */
    private static function rules(): array
    {
        if (self::$rules !== null) {
            return self::$rules;
        }

        $contents = file_get_contents(resource_path(self::RULES_PATH));

        if ($contents === false) {
            throw new RuntimeException('The secret key rules file is missing.');
        }

        /** @var array{keys: list<string>, secret_suffixes: list<string>, not_secret_last_words: list<string>, secret_despite_last_word: list<string>, word_endings: list<string>, words: list<string>, compound_words: list<string>, not_secret_key_qualifiers: list<string>, suffix_words: list<string>, examples: array{secret: list<string>, not_secret: list<string>}} $rules */
        $rules = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

        return self::$rules = $rules;
    }
}
