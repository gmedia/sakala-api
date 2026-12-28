<?php

declare(strict_types=1);

namespace App\Support\Abuse;

use App\Enums\AbuseReportFormError;
use App\Enums\AbuseReportFormLanguage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where a browser goes after the public report form: always a fixed page of
 * the public site, picked by the form's `lang`. Nothing that was typed goes
 * into the address, because addresses end up in history and logs.
 */
final class AbuseReportFormRedirect
{
    public const LANGUAGE_FIELD = 'lang';

    public static function thanks(Request $request, string $reference): RedirectResponse
    {
        return self::to(self::language($request)->thanksPath(), ['ref' => $reference]);
    }

    /** @param  list<string>  $fields  Names of the fields to correct. */
    public static function refused(Request $request, AbuseReportFormError $error, array $fields = []): RedirectResponse
    {
        return self::to(self::language($request)->formPath(), array_filter([
            'error' => $error->value,
            'fields' => implode(',', $fields),
        ]));
    }

    private static function language(Request $request): AbuseReportFormLanguage
    {
        $language = $request->input(self::LANGUAGE_FIELD);

        return AbuseReportFormLanguage::tryFrom(is_string($language) ? $language : '') ?? AbuseReportFormLanguage::Indonesian;
    }

    /** @param  array<string, string>  $query */
    private static function to(string $path, array $query): RedirectResponse
    {
        $url = rtrim(config()->string('sakala.landing_url'), '/').$path.'?'.http_build_query($query);

        // 303: the browser follows with GET, so reloading the page sends nothing again.
        return new RedirectResponse($url, Response::HTTP_SEE_OTHER, ['Cache-Control' => 'no-store']);
    }
}
