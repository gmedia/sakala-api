<?php

declare(strict_types=1);

namespace App\Exceptions\Admin;

use Symfony\Component\HttpFoundation\Response;

/** A profile the API attaches on its own (`automatic_grant`) is never deleted through the admin API. */
final class LimitProfileAutomaticGrantException extends AdminRuleException
{
    public function __construct(private readonly string $grant)
    {
        parent::__construct('Profil ini dipasang otomatis oleh Sakala (misalnya untuk verifikasi kampus), jadi tidak bisa dihapus. Ubah angkanya saja kalau perlu.');
    }

    public function errorCode(): string
    {
        return 'LIMIT_PROFILE_AUTOMATIC';
    }

    public function status(): int
    {
        return Response::HTTP_CONFLICT;
    }

    /** @return array{automatic_grant: string} */
    public function context(): array
    {
        return ['automatic_grant' => $this->grant];
    }
}
