<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

use App\Exceptions\ManagedResourceRuleException;

/** A two-factor authentication rule the Console reads by `code`. */
abstract class TwoFactorRuleException extends ManagedResourceRuleException {}
