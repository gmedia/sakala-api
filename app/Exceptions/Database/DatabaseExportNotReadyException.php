<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use App\Enums\DatabaseExportStatus;

/** A link was asked for an export that has no file yet, or never will. */
final class DatabaseExportNotReadyException extends DatabaseRuleException
{
    public const CODE = 'DATABASE_EXPORT_NOT_READY';

    public const STATUS = 409;

    public const CONTEXT = ['status' => 'string'];

    public const DESCRIPTION = 'The export is still waiting or running, or it failed. `status` says which.';

    public function __construct(
        public readonly DatabaseExportStatus $status,
    ) {
        parent::__construct($status->isOpen()
            ? 'Ekspor ini belum selesai. Tunggu sampai berkasnya siap.'
            : 'Ekspor ini gagal, jadi tidak ada berkas yang bisa diunduh. Buat ekspor baru.');
    }

    /** @return array{status: string} */
    public function context(): array
    {
        return ['status' => $this->status->value];
    }
}
