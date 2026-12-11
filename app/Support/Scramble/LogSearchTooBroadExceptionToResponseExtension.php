<?php

declare(strict_types=1);

namespace App\Support\Scramble;

use App\Exceptions\Deployment\LogSearchTooBroadException;
use Dedoc\Scramble\Extensions\ExceptionToResponseExtension;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;

/**
 * The 422 of a runtime log search that hit its statement timeout, with a
 * stable `code` (docs/API_CONVENTIONS.md).
 */
final class LogSearchTooBroadExceptionToResponseExtension extends ExceptionToResponseExtension
{
    public function shouldHandle(Type $type): bool
    {
        return $type instanceof ObjectType
            && $type->isInstanceOf(LogSearchTooBroadException::class);
    }

    public function toResponse(Type $type): Response
    {
        $body = (new OpenApiObjectType)
            ->addProperty('message', (new StringType)->setDescription('Error overview, in Indonesian, with how to narrow the search.'))
            ->addProperty('code', (new StringType)
                ->enum([LogSearchTooBroadException::CODE])
                ->setDescription('The search ran longer than SAKALA_LOG_SEARCH_TIMEOUT_MS and was stopped. A narrower window or a more specific `q` finishes sooner.'))
            ->addProperty('suggested_window_hours', (new IntegerType)->setDescription('A window, in hours, to try instead.'))
            ->setRequired(['message', 'code', 'suggested_window_hours']);

        return Response::make(422)
            ->setDescription('The search was too broad to finish in time')
            ->setContent('application/json', Schema::fromType($body));
    }

    public function reference(ObjectType $type): Reference
    {
        return new Reference('responses', 'LogSearchTooBroad', $this->components);
    }
}
