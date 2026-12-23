<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PublicAbuse;

use App\Actions\Abuse\SubmitPublicAbuseReportAction;
use App\Enums\AbuseReportFormError;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Abuse\SubmitAbuseReportRequest;
use App\Support\Abuse\AbuseReference;
use App\Support\Abuse\AbuseReportFormRedirect;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Http\RedirectResponse;

final class AbuseReportController extends Controller
{
    /**
     * The abuse report form of the public site, sent as a plain HTML form (`application/x-www-form-urlencoded`), so it
     * needs no CORS, cookie, or JavaScript of its own. Every answer is a 303 to that site: the thank-you page with
     * `ref`, or the form with `error` (`invalid` with `fields`, `captcha`, `rate_limited`, `unavailable`). The answer
     * is the same whether or not the address belongs to a project. `404` while `SAKALA_ABUSE_REPORTS_ENABLED` is off.
     *
     * @requestMediaType application/x-www-form-urlencoded
     *
     * @unauthenticated
     */
    #[OpenApiResponse(303, 'Kept (`/lapor/terima-kasih?ref=`), or back to the form (`/lapor?error=`). The English pages are `/en/report/thank-you` and `/en/report`.')]
    public function __invoke(SubmitAbuseReportRequest $request, SubmitPublicAbuseReportAction $action): RedirectResponse
    {
        if ($request->isTrapped()) {
            return AbuseReportFormRedirect::thanks($request, AbuseReference::generate());
        }

        $result = $action->handle($request->toData());

        return $result->reference !== null
            ? AbuseReportFormRedirect::thanks($request, $result->reference)
            : AbuseReportFormRedirect::refused($request, $result->error ?? AbuseReportFormError::Unavailable);
    }
}
