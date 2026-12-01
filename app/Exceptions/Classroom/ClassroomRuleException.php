<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

use App\Exceptions\ManagedResourceRuleException;

/**
 * A Sakala Learn rule (ADR-026). The shape and its OpenAPI description come
 * from ManagedResourceRuleException, like campus verification.
 */
abstract class ClassroomRuleException extends ManagedResourceRuleException {}
