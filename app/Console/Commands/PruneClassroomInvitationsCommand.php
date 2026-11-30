<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Classroom\PruneExpiredClassroomInvitationsAction;
use Illuminate\Console\Command;

final class PruneClassroomInvitationsCommand extends Command
{
    protected $signature = 'classrooms:prune-invitations';

    protected $description = 'Delete class invitations that expired more than 30 days ago, with their names, addresses, and student numbers';

    public function handle(PruneExpiredClassroomInvitationsAction $action): int
    {
        $this->info(sprintf('Pruned %d class invitations.', $action->handle()));

        return self::SUCCESS;
    }
}
