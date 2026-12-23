<?php

declare(strict_types=1);

namespace App\Exceptions\Abuse;

use App\Exceptions\ManagedResourceRuleException;

/**
 * An abuse report rule (docs/ABUSE.md). The shape and its OpenAPI description
 * come from ManagedResourceRuleException, like the managed resources.
 */
abstract class AbuseReportRuleException extends ManagedResourceRuleException {}
