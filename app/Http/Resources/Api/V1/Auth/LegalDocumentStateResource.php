<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Auth;

use App\Data\Legal\LegalDocumentStateData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property LegalDocumentStateData $resource */
final class LegalDocumentStateResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'document' => $this->resource->document,
            /** The Indonesian title. */
            'title' => $this->resource->document->title(),
            /** The document's page on the public site. */
            'url' => $this->resource->document->url(),
            /** The version in force now, to send back when accepting. */
            'version' => $this->resource->version,
            /**
             * `needs_agreement`: waits for this account. `changed`: newer than the version on record, and asks for
             * nothing. `current`: on record.
             */
            'status' => $this->resource->status,
            /** The last version this account accepted or acknowledged; null for an account without any record. */
            'recorded_version' => $this->resource->recordedVersion,
            /** The version `changes` starts from; null when `changes` is empty. */
            'changes_since' => $this->resource->changesSince,
            /**
             * What changed, in Indonesian and plain text, oldest first. Empty when nothing is new, when the account
             * has no earlier version on record, and when no complete summary exists.
             *
             * @var list<string>
             */
            'changes' => $this->resource->changes,
        ];
    }
}
