<?php

declare(strict_types=1);

namespace App\Exceptions\Runtime;

use App\Services\Abuse\AbuseReportRules;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class ProjectSuspendedException extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        $contact = (string) config('sakala.contact.abuse_email');

        $appeal = AbuseReportRules::enabled()
            ? "Kamu bisa mengajukan banding dari halaman proyeknya, atau lewat email ke {$contact}."
            : "Kirim email ke {$contact} kalau kamu ingin mengajukan banding.";

        parent::__construct("Proyek ini sedang ditangguhkan oleh admin, jadi belum bisa di-deploy. {$appeal}");
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'PROJECT_SUSPENDED',
        ], Response::HTTP_CONFLICT);
    }
}
