<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

use RuntimeException;

/**
 * Internal to JoinClassroomAction: a teacher or mentor was added between
 * locking the staff's user rows and locking the class, so the join starts
 * over with the new staff locked too. Never reaches a response unless it
 * repeats past the attempt limit, which would be a fault worth reporting.
 */
final class ClassroomStaffChangedException extends RuntimeException {}
