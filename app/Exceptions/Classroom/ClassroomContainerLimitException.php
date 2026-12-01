<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/**
 * Starting the project's containers would take the seats of its class past
 * the class limit of running containers (ADR-026 §4, §10). Deploying,
 * redeploying, rolling back, and waking from the Console answer this; the
 * public wake answers PROJECT_WAKE_LIMIT_EXCEEDED without counts, as it does
 * for the workspace limit.
 */
final class ClassroomContainerLimitException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_CONTAINER_LIMIT';

    public const STATUS = 422;

    /** The limit name usage signals record for this rejection. */
    public const LIMIT_NAME = 'max_classroom_active_containers';

    public const CONTEXT = ['limit' => 'integer', 'in_use' => 'integer'];

    public const DESCRIPTION = 'The seats of the class already run `in_use` containers together and the project would take them past `limit`, the class limit of its host (`max_classroom_active_containers`, else `SAKALA_CLASSROOM_DEFAULT_MAX_ACTIVE_CONTAINERS`, else 3). Checked after the seat\'s own limits, only for a class seat, counted under the class row lock. Nothing was created. A project that already runs as many containers as it needs never hits this.';

    private function __construct(
        public readonly int $limit,
        public readonly int $inUse,
        string $message,
    ) {
        parent::__construct($message);
    }

    /**
     * @param  int  $requested  Containers the project needs: its replicas and worker containers.
     * @param  int  $idleSleepMinutes  When a seat's unused project sleeps on its own; 0 when it never does.
     */
    public static function forDeploy(int $limit, int $inUse, int $requested, int $idleSleepMinutes): self
    {
        return new self($limit, $inUse, self::sentence($limit, $inUse, $requested, 'Coba deploy lagi beberapa menit lagi', $idleSleepMinutes));
    }

    /** The same for waking a sleeping project from the Console. */
    public static function forWake(int $limit, int $inUse, int $requested, int $idleSleepMinutes): self
    {
        return new self($limit, $inUse, self::sentence($limit, $inUse, $requested, 'Proyek ini belum bisa dibangunkan. Coba lagi beberapa menit lagi', $idleSleepMinutes));
    }

    /** @return array{limit: int, in_use: int} */
    public function context(): array
    {
        return ['limit' => $this->limit, 'in_use' => $this->inUse];
    }

    private static function sentence(int $limit, int $inUse, int $requested, string $retry, int $idleSleepMinutes): string
    {
        $state = $inUse <= $limit
            ? sprintf('Kelas sedang menjalankan %d dari %d aplikasi.', $inUse, $limit)
            : sprintf('Kelas sedang menjalankan %d aplikasi, lebih dari batasnya %d.', $inUse, $limit);

        // One container per project is the seat default; more only when an admin allows it.
        if ($requested > 1) {
            $state = sprintf('Proyek ini butuh %d container. %s', $requested, $state);
        }

        $sleep = $idleSleepMinutes > 0
            ? sprintf('; aplikasi yang tidak dibuka tidur sendiri setelah %d menit.', $idleSleepMinutes)
            : '.';

        return $state.' '.$retry.$sleep;
    }
}
