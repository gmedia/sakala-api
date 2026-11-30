<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Data\Classroom\ClassroomJoinLinkData;
use App\Exceptions\Classroom\ClassroomJoinLinkMissingException;
use App\Models\Classroom;

/** The class link that works now, decrypted for its teacher to copy again. */
final class ShowClassroomJoinLinkAction
{
    /**
     * @throws ClassroomJoinLinkMissingException
     */
    public function handle(Classroom $classroom): ClassroomJoinLinkData
    {
        $token = $classroom->join_token_encrypted;

        if (! $classroom->hasActiveJoinLink() || $token === null || $classroom->join_expires_at === null) {
            throw new ClassroomJoinLinkMissingException;
        }

        return new ClassroomJoinLinkData($classroom->id, $token, $classroom->join_expires_at);
    }
}
