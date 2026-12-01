<?php

declare(strict_types=1);

namespace App\Enums;

use App\Support\GitHub\RepositoryParser;

/**
 * Why a repository URL names no GitHub repository. The Console has the same
 * reasons with its own wording; both parsers are pinned by the shared
 * fixture tests/Fixtures/contracts/github-repository-urls.json.
 */
enum RepositoryUrlError: string
{
    case Required = 'required';
    case NotGithub = 'not_github';
    case MissingRepository = 'missing_repository';
    case Unreadable = 'unreadable';
    case Credentials = 'credentials';

    public function message(): string
    {
        $example = RepositoryParser::EXAMPLE;

        return match ($this) {
            self::Required => "Tempel alamat repository GitHub, contohnya {$example}.",
            self::NotGithub => 'Saat ini Sakala hanya mendukung repository dari GitHub.',
            self::MissingRepository => "Alamat ini belum menyebut nama repository-nya. Contoh lengkapnya: {$example}.",
            self::Unreadable => "URL repository tidak bisa dibaca. Contoh yang benar: {$example}.",
            self::Credentials => "URL repository tidak boleh berisi username, password, atau token. Contoh yang benar: {$example}.",
        };
    }
}
