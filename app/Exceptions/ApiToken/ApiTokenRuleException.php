<?php

declare(strict_types=1);

namespace App\Exceptions\ApiToken;

use App\Exceptions\ManagedResourceRuleException;

/**
 * A personal access token rule (api #130). The shape and its OpenAPI
 * description come from ManagedResourceRuleException, like the managed
 * resources.
 */
abstract class ApiTokenRuleException extends ManagedResourceRuleException {}
