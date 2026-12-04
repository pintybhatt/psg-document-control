<?php

namespace App\Http\Resources;

use App\Authorization\DocumentFilename;
use App\Models\AttachmentVersion;
use App\Models\ControlledRevision;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttachmentResource extends JsonResource
{
    private ?Model $parentRecord = null;

    private ?ControlledRevision $parentRevision = null;

    private int $attachmentIndex = 1;

    private int $attachmentCount = 1;

    public function withDocumentContext(Model $record, ?ControlledRevision $revision = null, int $attachmentIndex = 1, int $attachmentCount = 1): self
    {
        $this->parentRecord = $record;
        $this->parentRevision = $revision;
        $this->attachmentIndex = $attachmentIndex;
        $this->attachmentCount = $attachmentCount;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $latestVersion = $this->versions->max('version');

        return [
            'id' => $this->id,
            'revision_id' => $this->revision_id,
            'versions' => $this->versions->map(function (AttachmentVersion $version) use ($latestVersion): array {
                $downloadName = $this->parentRecord !== null
                    ? DocumentFilename::forAttachment($this->parentRecord, $version, $this->parentRevision, $this->attachmentIndex, $this->attachmentCount, $latestVersion !== null ? (int) $latestVersion : null)
                    : $version->original_name;

                return $version->only(['id', 'version', 'original_name', 'mime_type', 'size', 'uploaded_by', 'reason']) + [
                    'download_name' => $downloadName,
                    'uploaded_at' => $version->created_at->toISOString(),
                    'previewable' => in_array($version->mime_type, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true),
                ];
            })->values(),
        ];
    }
}
