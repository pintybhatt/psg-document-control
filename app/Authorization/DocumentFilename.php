<?php

namespace App\Authorization;

use App\Models\AttachmentVersion;
use App\Models\ControlledDocument;
use App\Models\ControlledRevision;
use App\Models\DocumentAttachment;
use App\Models\DocumentTemplate;
use App\Models\DocumentTemplateFile;
use App\Models\IncomingCorrespondence;
use App\Models\OutgoingCorrespondence;
use Illuminate\Database\Eloquent\Model;

class DocumentFilename
{
    private const RESERVED_WINDOWS_NAMES = [
        'CON', 'PRN', 'AUX', 'NUL',
        'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9',
        'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9',
    ];

    /**
     * Build the standardized download filename for a document attachment version.
     */
    public static function forAttachment(
        Model $record,
        AttachmentVersion $version,
        ?ControlledRevision $revision = null,
        int $attachmentIndex = 1,
        int $attachmentCount = 1,
        ?int $latestVersion = null,
    ): string {
        $extension = self::extension($version->original_name);
        $identifier = self::authoritativeIdentifier($record, $revision);
        $isHistoricalVersion = $latestVersion !== null && $version->version < $latestVersion;
        $versionSuffix = $isHistoricalVersion ? '-v'.$version->version : '';

        if ($identifier === null) {
            return self::draftFallback($version->original_name, $extension, $versionSuffix);
        }

        return self::identifiedFilename(
            $identifier,
            $version,
            $attachmentIndex,
            $attachmentCount,
            $versionSuffix,
        );
    }

    /**
     * Build the standardized download filename for an approved published template.
     */
    public static function forTemplate(DocumentTemplate $template, AttachmentVersion $source): string
    {
        $extension = self::extension($source->original_name);
        $code = is_string($source->document_code ?? null) ? trim($source->document_code) : '';

        if ($code !== '' && isset($source->profile_id, $source->source_revision_id, $source->revision_number)) {
            $record = new ControlledDocument;
            $record->profile_id = $source->profile_id;

            $position = self::attachmentPosition(
                $record,
                (int) $source->source_revision_id,
                $source,
            );

            $identifier = self::controlledIdentifier($code, (int) $source->revision_number);

            return self::identifiedFilename(
                $identifier,
                $source,
                $position['index'],
                $position['count'],
                $source->version > 1 || $source->version < $position['latest_version']
                    ? '-v'.$source->version
                    : '',
            );
        }

        $fallbackBase = 'TPL-'.$template->id.($source->version > 0 ? '-v'.$source->version : '');

        return $extension !== '' ? $fallbackBase.'.'.$extension : $fallbackBase;
    }

    /**
     * Build the standardized download filename for a directly uploaded template version.
     */
    public static function forDirectTemplate(DocumentTemplate $template, DocumentTemplateFile $file): string
    {
        $extension = self::extension($file->original_name);
        $versionTag = '-V'.max(1, (int) ($template->version_number ?: 1));
        $nameBase = self::sanitizeSegment((string) $template->name_en, 140);
        if ($nameBase === '') {
            $nameBase = self::sanitizeSegment(pathinfo($file->original_name, PATHINFO_FILENAME), 140);
        }
        if ($nameBase === '') {
            $nameBase = 'TPL-'.$template->id;
        }
        $base = self::guardReservedName(self::trimToLength($nameBase, 170 - strlen($versionTag)).$versionTag);

        return $extension !== '' ? $base.'.'.$extension : $base;
    }

    /**
     * Build a safe ASCII-only fallback filename for RFC 6266 Content-Disposition headers.
     */
    public static function asciiFallback(string $filename, string $extension = ''): string
    {
        $resolvedExtension = $extension !== '' ? strtolower($extension) : self::extension($filename);
        $stem = $resolvedExtension !== '' && str_ends_with(strtolower($filename), '.'.$resolvedExtension)
            ? substr($filename, 0, -(strlen($resolvedExtension) + 1))
            : pathinfo($filename, PATHINFO_FILENAME);

        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '-', $stem) ?? '';
        $ascii = preg_replace('/\.{2,}/', '.', $ascii) ?? '';
        $ascii = preg_replace('/-{2,}/', '-', $ascii) ?? '';
        $ascii = trim($ascii, " .-_\t\n\r\0\x0B");

        if ($ascii === '' || in_array(strtoupper($ascii), self::RESERVED_WINDOWS_NAMES, true)) {
            $ascii = 'document';
        }

        $ascii = substr($ascii, 0, 170);

        return $resolvedExtension !== '' ? $ascii.'.'.$resolvedExtension : $ascii;
    }

    /**
     * Sanitize an arbitrary segment into a safe filename component without path traversal or unsafe characters.
     */
    public static function sanitizeSegment(string $value, int $maxLength = 160): string
    {
        $clean = str_replace(['/', '\\'], '-', $value);
        $clean = preg_replace('/[\x00-\x1f\x7f:<>"|?*\x{202a}-\x{202e}\x{2066}-\x{2069}]+/u', '-', $clean) ?? '';
        $clean = preg_replace('/\.{2,}/', '.', $clean) ?? '';
        $clean = preg_replace('/\s+/u', '-', $clean) ?? '';
        $clean = preg_replace('/-{2,}/', '-', $clean) ?? '';
        $clean = trim($clean, " .-_\t\n\r\0\x0B");

        return self::trimToLength($clean, $maxLength);
    }

    /**
     * Compute deterministic attachment position and count for a record and optional controlled revision.
     *
     * @return array{index: int, count: int, latest_version: int}
     */
    public static function attachmentPosition(Model $record, ?int $revisionId, AttachmentVersion $version): array
    {
        $attachments = DocumentAttachment::query()
            ->where('profile_id', $record->profile_id)
            ->where('revision_id', $revisionId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('id')
            ->values();

        $position = $attachments->search($version->attachment_id, true);
        $latestVersion = (int) AttachmentVersion::query()
            ->where('attachment_id', $version->attachment_id)
            ->max('version');

        return [
            'index' => $position === false ? 1 : $position + 1,
            'count' => max(1, $attachments->count()),
            'latest_version' => max($version->version, $latestVersion),
        ];
    }

    /**
     * Resolve the authoritative identifier for a registered document, or null for unnumbered drafts.
     */
    public static function authoritativeIdentifier(Model $record, ?ControlledRevision $revision = null): ?string
    {
        if ($record instanceof IncomingCorrespondence) {
            return $record->isFormallyRegistered() && is_string($record->internal_number) && trim($record->internal_number) !== ''
                ? trim($record->internal_number)
                : null;
        }

        if ($record instanceof OutgoingCorrespondence) {
            if (! $record->isFormallyRegistered()) {
                return null;
            }
            if (is_string($record->official_number) && trim($record->official_number) !== '') {
                return trim($record->official_number);
            }
            if (is_string($record->internal_number) && trim($record->internal_number) !== '') {
                return trim($record->internal_number);
            }

            return null;
        }

        if ($record instanceof ControlledDocument) {
            if (! $record->isFormallyRegistered() || ! is_string($record->document_code) || trim($record->document_code) === '') {
                return null;
            }
            $code = trim($record->document_code);

            return $revision !== null
                ? self::controlledIdentifier($code, $revision->revision_number)
                : $code;
        }

        return null;
    }

    /**
     * Build logical electronic filing metadata directly from the existing parent document and security profile.
     *
     * @return array<string, mixed>
     */
    public static function filingSummary(Model $record, string $type, ?ControlledRevision $revision = null): array
    {
        $record->loadMissing(['profile.company', 'profile.site', 'profile.department', 'type.category']);
        $profile = $record->profile;
        $identifier = self::authoritativeIdentifier($record, $revision);

        $status = match (true) {
            $record instanceof IncomingCorrespondence => $record->operation?->status ?? ($record->status === 'registered' ? 'received' : $record->status),
            $record instanceof OutgoingCorrespondence => $record->operation?->status ?? $record->status,
            default => $record->status,
        };

        return [
            'register' => $type,
            'company' => $profile?->company?->only(['id', 'code', 'name_en', 'name_lo']),
            'site' => $profile?->site?->only(['id', 'code', 'name_en', 'name_lo']),
            'department' => $profile?->department?->only(['id', 'code', 'name_en', 'name_lo']),
            'category' => $record->type?->category?->only(['id', 'code', 'name_en', 'name_lo']),
            'document_type' => $record->type?->only(['id', 'code', 'name_en', 'name_lo']),
            'identifier' => $identifier,
            'revision' => $revision?->identifier(),
            'status' => $status,
        ];
    }

    private static function identifiedFilename(
        string $identifier,
        AttachmentVersion $version,
        int $attachmentIndex,
        int $attachmentCount,
        string $versionSuffix,
    ): string {
        $extension = self::extension($version->original_name);
        $base = self::sanitizeSegment($identifier, 110);
        if ($base === '') {
            return self::draftFallback($version->original_name, $extension, $versionSuffix);
        }

        if ($attachmentCount > 1) {
            $sequence = str_pad((string) max(1, $attachmentIndex), 2, '0', STR_PAD_LEFT);
            $stem = self::sanitizeSegment(pathinfo($version->original_name, PATHINFO_FILENAME), 55);
            if ($stem !== '' && mb_strtolower($stem) !== mb_strtolower($base)) {
                $base .= '-'.$sequence.'-'.$stem;
            } else {
                $base .= '-'.$sequence;
            }
        }

        $base = self::guardReservedName(self::trimToLength($base, 170 - strlen($versionSuffix)).$versionSuffix);

        return $extension !== '' ? $base.'.'.$extension : $base;
    }

    private static function controlledIdentifier(string $documentCode, int $revisionNumber): string
    {
        $revision = new ControlledRevision(['revision_number' => $revisionNumber]);

        return $revision->displayIdentifier($documentCode) ?? $documentCode.'-'.$revision->identifier();
    }

    private static function draftFallback(string $originalName, string $extension, string $versionSuffix): string
    {
        $safeOriginal = self::sanitizeOriginalFilename($originalName, $extension);
        if ($versionSuffix === '') {
            return $safeOriginal;
        }
        $stem = $extension !== '' && str_ends_with(strtolower($safeOriginal), '.'.$extension)
            ? substr($safeOriginal, 0, -(strlen($extension) + 1))
            : pathinfo($safeOriginal, PATHINFO_FILENAME);
        $base = self::guardReservedName(self::trimToLength($stem, 170 - strlen($versionSuffix)).$versionSuffix);

        return $extension !== '' ? $base.'.'.$extension : $base;
    }

    private static function sanitizeOriginalFilename(string $originalName, string $extension): string
    {
        $stem = $extension !== '' && str_ends_with(strtolower($originalName), '.'.$extension)
            ? substr($originalName, 0, -(strlen($extension) + 1))
            : pathinfo($originalName, PATHINFO_FILENAME);

        $clean = str_replace(['/', '\\'], '-', $stem);
        $clean = preg_replace('/[\x00-\x1f\x7f:<>"|?*\x{202a}-\x{202e}\x{2066}-\x{2069}]+/u', '-', $clean) ?? '';
        $clean = preg_replace('/\.{2,}/', '.', $clean) ?? '';
        $clean = trim($clean, " .\t\n\r\0\x0B");
        $clean = self::guardReservedName(self::trimToLength($clean, 170));

        return $extension !== '' ? $clean.'.'.$extension : $clean;
    }

    private static function extension(string $filename): string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return preg_replace('/[^a-z0-9]/', '', $extension) ?? '';
    }

    private static function guardReservedName(string $base): string
    {
        if ($base === '' || in_array(strtoupper($base), self::RESERVED_WINDOWS_NAMES, true)) {
            return 'document';
        }

        return $base;
    }

    private static function trimToLength(string $value, int $maxLength): string
    {
        if ($maxLength <= 0 || mb_strlen($value) <= $maxLength) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, $maxLength), ' .-_');
    }
}
