<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use App\Support\Formatting\ByteSize;

/** The database is larger than an export may be, by its last reported size. */
final class DatabaseExportTooLargeException extends DatabaseRuleException
{
    public const CODE = 'DATABASE_EXPORT_TOO_LARGE';

    public const STATUS = 409;

    public const CONTEXT = ['size_bytes' => 'integer', 'max_bytes' => 'integer', 'locked' => 'boolean'];

    public const DESCRIPTION = 'The database is larger than `max_bytes`, the most an export takes. `locked` says that it is also locked for its storage quota, so its owner cannot read it through a project either and has to ask an admin.';

    public function __construct(
        public readonly int $sizeBytes,
        public readonly int $maxBytes,
        public readonly bool $locked,
    ) {
        parent::__construct($locked
            ? 'Database ini terkunci dan terlalu besar untuk diunduh dari Console. Hubungi admin Sakala supaya kuotanya dinaikkan sementara dan isinya bisa diambil.'
            : sprintf(
                'Database ini berukuran %s. Unduhan dari Console dibatasi %s. Ikuti panduan mengambil isi database lewat proyek.',
                self::megabytes($sizeBytes),
                self::megabytes($maxBytes),
            ));
    }

    /** @return array{size_bytes: int, max_bytes: int, locked: bool} */
    public function context(): array
    {
        return ['size_bytes' => $this->sizeBytes, 'max_bytes' => $this->maxBytes, 'locked' => $this->locked];
    }

    /** Whole MB rounded up, so a database just over the limit never reads as exactly the limit. */
    private static function megabytes(int $bytes): string
    {
        return number_format((int) ceil($bytes / ByteSize::BYTES_PER_MEGABYTE), 0, ',', '.').' MB';
    }
}
