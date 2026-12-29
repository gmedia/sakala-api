<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Database;

use App\Data\Database\DatabaseExportLinkData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DatabaseExportLinkData
 *
 * @property DatabaseExportLinkData $resource
 */
final class DatabaseExportLinkResource extends JsonResource
{
    /** @return array{url: string, expires_at: string, filename: string, size_bytes: int|null, sha256: string|null} */
    public function toArray(Request $request): array
    {
        return [
            /** Downloads the file without signing in, so it is as good as the file: open it at once and never store or log it. */
            'url' => $this->resource->url,
            /** After this the link starts no new download, 5 minutes from now at most; one already running finishes. */
            'expires_at' => $this->resource->expiresAt->toAtomString(),
            'filename' => $this->resource->filename,
            'size_bytes' => $this->resource->export->size_bytes,
            'sha256' => $this->resource->export->sha256,
        ];
    }
}
