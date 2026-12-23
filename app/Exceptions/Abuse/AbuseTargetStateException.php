<?php

declare(strict_types=1);

namespace App\Exceptions\Abuse;

final class AbuseTargetStateException extends AbuseReportRuleException
{
    public const CODE = 'ABUSE_TARGET_STATE';

    public const CONTEXT = ['target_status' => 'string'];

    public const DESCRIPTION = 'The domain, bucket, or Valkey store is not in a state this action works on, for example already disabled or with a lock on its way; `target_status` is its current status.';

    public function __construct(
        public readonly string $targetStatus,
    ) {
        parent::__construct('Tindakan ini tidak bisa dijalankan pada status sekarang. Mungkin sudah dikunci atau dinonaktifkan, atau prosesnya masih berjalan.');
    }

    /** @return array{target_status: string} */
    public function context(): array
    {
        return ['target_status' => $this->targetStatus];
    }
}
