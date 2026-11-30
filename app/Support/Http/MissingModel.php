<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The 404 for a record that does not exist, or is not reachable through the
 * route (scoped binding, firstOrFail()). Laravel's own message is "No query
 * results for model [App\Models\X] <id>", which it sends even with
 * APP_DEBUG off: it names an internal class and echoes the ID. Every such
 * 404 carries this message instead, without `code`, so a missing ID of any
 * resource answers the same body.
 */
final class MissingModel
{
    public const MESSAGE = 'Data tidak ditemukan.';

    /** @param  ModelNotFoundException<Model>  $exception */
    public static function toHttpException(ModelNotFoundException $exception): NotFoundHttpException
    {
        return new NotFoundHttpException(self::MESSAGE, $exception);
    }
}
