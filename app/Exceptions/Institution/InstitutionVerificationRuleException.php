<?php

declare(strict_types=1);

namespace App\Exceptions\Institution;

use App\Exceptions\ManagedResourceRuleException;

/**
 * A campus email verification rule (ADR-025). The shape and its OpenAPI
 * description come from ManagedResourceRuleException, like the managed
 * resources and custom domains.
 */
abstract class InstitutionVerificationRuleException extends ManagedResourceRuleException {}
