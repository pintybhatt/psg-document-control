<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SUPPORTED_FORMAT_CONDITION = "((LOWER(v.original_name) LIKE '%.docx' AND v.mime_type = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document') OR (LOWER(v.original_name) LIKE '%.doc' AND v.mime_type = 'application/msword') OR (LOWER(v.original_name) LIKE '%.xlsx' AND v.mime_type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet') OR (LOWER(v.original_name) LIKE '%.xls' AND v.mime_type = 'application/vnd.ms-excel') OR (LOWER(v.original_name) LIKE '%.pdf' AND v.mime_type = 'application/pdf'))";

    private const DIRECT_FILE_FORMAT_CONDITION = "((LOWER(NEW.original_name) LIKE '%.docx' AND NEW.mime_type = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document') OR (LOWER(NEW.original_name) LIKE '%.doc' AND NEW.mime_type = 'application/msword') OR (LOWER(NEW.original_name) LIKE '%.xlsx' AND NEW.mime_type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet') OR (LOWER(NEW.original_name) LIKE '%.xls' AND NEW.mime_type = 'application/vnd.ms-excel') OR (LOWER(NEW.original_name) LIKE '%.pdf' AND NEW.mime_type = 'application/pdf'))";

    public function up(): void
    {
        Schema::create('document_template_files', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('scope_id')->constrained('authorization_scopes')->restrictOnDelete()->restrictOnUpdate();
            $table->string('original_name', 200);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->timestamps();
            $table->index(['scope_id', 'id']);
        });

        $this->dropTemplateTriggers();

        Schema::table('document_templates', function (Blueprint $table): void {
            $table->foreignUuid('template_file_id')->nullable()->after('attachment_version_id')
                ->constrained('document_template_files')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('replaces_template_id')->nullable()->after('template_file_id')
                ->constrained('document_templates')->restrictOnDelete()->restrictOnUpdate();
            $table->unsignedInteger('version_number')->default(1)->after('replaces_template_id');
            $table->index(['scope_id', 'replaces_template_id'], 'document_templates_scope_replaces_idx');
        });

        Schema::table('document_template_publications', function (Blueprint $table): void {
            $table->uuid('attachment_version_id')->nullable()->change();
            $table->unsignedBigInteger('approval_submission_id')->nullable()->change();
            $table->foreignUuid('template_file_id')->nullable()->after('attachment_version_id')
                ->constrained('document_template_files')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('supersedes_publication_id')->nullable()->unique()->after('approval_submission_id')
                ->constrained('document_template_publications')->restrictOnDelete()->restrictOnUpdate();
            $table->unsignedInteger('version_number')->default(1)->after('supersedes_publication_id');
        });

        $this->createPhase1551Triggers();
    }

    public function down(): void
    {
        if (Schema::hasTable('document_template_files') && DB::table('document_template_files')->exists()) {
            throw new RuntimeException('Cannot roll back simplified templates while direct template files exist.');
        }

        if (DB::table('document_templates')
            ->where(function ($query): void {
                $query->whereNotNull('template_file_id')
                    ->orWhereNotNull('replaces_template_id')
                    ->orWhere('version_number', '!=', 1);
            })
            ->exists()) {
            throw new RuntimeException('Cannot roll back simplified templates while direct-upload or versioned templates exist.');
        }

        if (DB::table('document_template_publications')
            ->where(function ($query): void {
                $query->whereNotNull('template_file_id')
                    ->orWhereNotNull('supersedes_publication_id')
                    ->orWhereNull('attachment_version_id')
                    ->orWhereNull('approval_submission_id')
                    ->orWhere('version_number', '!=', 1);
            })
            ->exists()) {
            throw new RuntimeException('Cannot roll back simplified templates while direct-upload or versioned publications exist.');
        }

        $this->dropTemplateTriggers();
        $this->dropDirectFileTriggers();

        Schema::table('document_template_publications', function (Blueprint $table): void {
            $table->dropForeign(['template_file_id']);
            $table->dropForeign(['supersedes_publication_id']);
            $table->dropUnique(['supersedes_publication_id']);
            $table->dropColumn(['template_file_id', 'supersedes_publication_id', 'version_number']);
            $table->uuid('attachment_version_id')->nullable(false)->change();
            $table->unsignedBigInteger('approval_submission_id')->nullable(false)->change();
        });

        Schema::table('document_templates', function (Blueprint $table): void {
            $table->dropIndex('document_templates_scope_replaces_idx');
            $table->dropForeign(['template_file_id']);
            $table->dropForeign(['replaces_template_id']);
            $table->dropColumn(['template_file_id', 'replaces_template_id', 'version_number']);
        });

        Schema::dropIfExists('document_template_files');

        $this->restorePhase155Triggers();
    }

    private function dropTemplateTriggers(): void
    {
        foreach ([
            'document_template_audits_insert',
            'document_templates_insert',
            'document_templates_update',
            'document_templates_delete',
            'template_publication_insert',
            'template_publication_update',
            'template_publication_delete',
        ] as $trigger) {
            DB::statement('DROP TRIGGER IF EXISTS '.$trigger);
        }
    }

    private function dropDirectFileTriggers(): void
    {
        foreach ([
            'document_template_files_insert',
            'document_template_files_update',
            'document_template_files_delete',
        ] as $trigger) {
            DB::statement('DROP TRIGGER IF EXISTS '.$trigger);
        }
    }

    private function createPhase1551Triggers(): void
    {
        $format = self::SUPPORTED_FORMAT_CONDITION;
        $directFormat = self::DIRECT_FILE_FORMAT_CONDITION;

        $this->createTrigger(
            'document_template_files',
            'INSERT',
            "EXISTS (SELECT 1 FROM document_template_files WHERE id = NEW.id) OR NEW.size < 1 OR NOT EXISTS (SELECT 1 FROM authorization_scopes WHERE id = NEW.scope_id AND scope_type = 'site') OR NOT ({$directFormat})",
            'Protected template file',
        );
        $this->createTrigger('document_template_files', 'UPDATE', '1 = 1', 'Protected template file');
        $this->createTrigger('document_template_files', 'DELETE', '1 = 1', 'Protected template file');

        $controlledSourceCheck = "EXISTS (SELECT 1 FROM attachment_versions v JOIN document_attachments a ON a.id = v.attachment_id JOIN controlled_revisions r ON r.id = a.revision_id JOIN controlled_documents d ON d.id = r.document_id WHERE v.id = NEW.attachment_version_id AND a.profile_id = d.profile_id AND d.scope_id = NEW.scope_id AND r.released_at IS NOT NULL AND {$format})";
        $directFileCheck = 'EXISTS (SELECT 1 FROM document_template_files f WHERE f.id = NEW.template_file_id AND f.scope_id = NEW.scope_id)';

        $templateInsertInvalid = "NEW.status != 'inactive'"
            .' OR NEW.retired_by IS NOT NULL OR NEW.retired_at IS NOT NULL OR NEW.retirement_reason IS NOT NULL'
            .' OR EXISTS (SELECT 1 FROM document_templates WHERE id = NEW.id)'
            ." OR NOT EXISTS (SELECT 1 FROM authorization_scopes WHERE id = NEW.scope_id AND scope_type = 'site')"
            .' OR NEW.version_number < 1'
            .' OR (NEW.attachment_version_id IS NOT NULL AND NEW.template_file_id IS NOT NULL)'
            ." OR (NEW.attachment_version_id IS NOT NULL AND NOT {$controlledSourceCheck})"
            ." OR (NEW.template_file_id IS NOT NULL AND NOT {$directFileCheck})"
            .' OR (NEW.replaces_template_id IS NULL AND NEW.version_number != 1)'
            .' OR (NEW.replaces_template_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM document_templates prev JOIN document_template_publications p ON p.template_id = prev.id WHERE prev.id = NEW.replaces_template_id AND prev.scope_id = NEW.scope_id AND NEW.version_number = prev.version_number + 1))';

        $validDraftEdit = "(OLD.status = 'inactive' AND NEW.status = 'inactive'"
            .' AND NOT EXISTS (SELECT 1 FROM document_template_publications WHERE template_id = OLD.id)'
            .' AND NEW.id = OLD.id AND NEW.scope_id = OLD.scope_id AND NEW.created_by = OLD.created_by'
            .' AND (NEW.created_at <=> OLD.created_at)'
            .' AND NEW.version_number = OLD.version_number'
            .' AND (NEW.replaces_template_id <=> OLD.replaces_template_id)'
            .' AND NEW.retired_by IS NULL AND NEW.retired_at IS NULL AND NEW.retirement_reason IS NULL'
            .' AND NOT (NEW.attachment_version_id IS NOT NULL AND NEW.template_file_id IS NOT NULL)'
            ." AND (NEW.attachment_version_id IS NULL OR {$controlledSourceCheck})"
            ." AND (NEW.template_file_id IS NULL OR {$directFileCheck}))";

        $validRetirement = "(OLD.status = 'inactive' AND NEW.status = 'retired'"
            ." AND NEW.retired_by IS NOT NULL AND NEW.retired_at IS NOT NULL AND NEW.retirement_reason IS NOT NULL AND NEW.retirement_reason != ''"
            .' AND NEW.id = OLD.id AND NEW.scope_id = OLD.scope_id'
            .' AND NEW.name_en = OLD.name_en AND NEW.name_lo = OLD.name_lo'
            .' AND (NEW.description_en <=> OLD.description_en) AND (NEW.description_lo <=> OLD.description_lo)'
            .' AND NEW.purpose = OLD.purpose'
            .' AND (NEW.attachment_version_id <=> OLD.attachment_version_id)'
            .' AND (NEW.template_file_id <=> OLD.template_file_id)'
            .' AND (NEW.replaces_template_id <=> OLD.replaces_template_id)'
            .' AND NEW.version_number = OLD.version_number'
            .' AND NEW.created_by = OLD.created_by AND (NEW.created_at <=> OLD.created_at))';

        $this->createTrigger('document_templates', 'INSERT', $templateInsertInvalid, 'Protected template catalogue');
        $this->createTrigger('document_templates', 'UPDATE', "NOT ({$validDraftEdit} OR {$validRetirement})", 'Protected template catalogue');
        $this->createTrigger('document_templates', 'DELETE', '1 = 1', 'Protected template catalogue');

        $replacementMatch = '((t.replaces_template_id IS NULL AND NEW.supersedes_publication_id IS NULL) OR (t.replaces_template_id IS NOT NULL AND EXISTS (SELECT 1 FROM document_template_publications prev WHERE prev.id = NEW.supersedes_publication_id AND prev.template_id = t.replaces_template_id)))';

        $validDirectPublication = '(NEW.template_file_id IS NOT NULL AND NEW.attachment_version_id IS NULL AND NEW.approval_submission_id IS NULL'
            ." AND EXISTS (SELECT 1 FROM document_templates t JOIN document_template_files f ON f.id = t.template_file_id WHERE t.id = NEW.template_id AND t.status = 'inactive' AND t.template_file_id = NEW.template_file_id AND t.attachment_version_id IS NULL AND t.version_number = NEW.version_number AND f.scope_id = t.scope_id AND {$replacementMatch}))";

        $validControlledPublication = '(NEW.template_file_id IS NULL AND NEW.attachment_version_id IS NOT NULL AND NEW.approval_submission_id IS NOT NULL'
            ." AND EXISTS (SELECT 1 FROM document_templates t JOIN attachment_versions v ON v.id = t.attachment_version_id JOIN document_attachments a ON a.id = v.attachment_id JOIN controlled_revisions r ON r.id = a.revision_id JOIN controlled_documents d ON d.id = r.document_id JOIN document_approval_submissions s ON s.id = NEW.approval_submission_id WHERE t.id = NEW.template_id AND t.status = 'inactive' AND t.attachment_version_id = NEW.attachment_version_id AND t.template_file_id IS NULL AND t.version_number = NEW.version_number AND a.profile_id = d.profile_id AND d.scope_id = t.scope_id AND r.id = d.current_revision_id AND r.released_at IS NOT NULL AND d.status = 'current' AND s.profile_id = d.profile_id AND s.revision_id = r.id AND {$format} AND {$replacementMatch}))";

        $publicationInsertInvalid = 'EXISTS (SELECT 1 FROM document_template_publications WHERE id = NEW.id OR template_id = NEW.template_id)'
            .' OR (NEW.supersedes_publication_id IS NOT NULL AND EXISTS (SELECT 1 FROM document_template_publications WHERE supersedes_publication_id = NEW.supersedes_publication_id))'
            .' OR NEW.version_number < 1'
            ." OR NOT ({$validDirectPublication} OR {$validControlledPublication})";

        $this->createPublicationTrigger('INSERT', $publicationInsertInvalid);
        $this->createPublicationTrigger('UPDATE', '1 = 1');
        $this->createPublicationTrigger('DELETE', '1 = 1');
        $this->createAuditInsertTrigger();
    }

    private function restorePhase155Triggers(): void
    {
        $format = self::SUPPORTED_FORMAT_CONDITION;

        $templateInsert = "NEW.status != 'inactive' OR NEW.retired_by IS NOT NULL OR NEW.retired_at IS NOT NULL OR NEW.retirement_reason IS NOT NULL OR EXISTS (SELECT 1 FROM document_templates WHERE id = NEW.id) OR NOT EXISTS (SELECT 1 FROM authorization_scopes WHERE id = NEW.scope_id AND scope_type = 'site') OR (NEW.attachment_version_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM attachment_versions v JOIN document_attachments a ON a.id = v.attachment_id JOIN controlled_revisions r ON r.id = a.revision_id JOIN controlled_documents d ON d.id = r.document_id WHERE v.id = NEW.attachment_version_id AND a.profile_id = d.profile_id AND d.scope_id = NEW.scope_id AND r.released_at IS NOT NULL AND {$format}))";
        $templateUpdate = "OLD.status != 'inactive' OR NEW.status != 'retired' OR NEW.retired_by IS NULL OR NEW.retired_at IS NULL OR NEW.retirement_reason IS NULL OR NEW.retirement_reason = '' OR NEW.id != OLD.id OR NEW.scope_id != OLD.scope_id OR NEW.name_en != OLD.name_en OR NEW.name_lo != OLD.name_lo OR NOT (NEW.description_en <=> OLD.description_en) OR NOT (NEW.description_lo <=> OLD.description_lo) OR NEW.purpose != OLD.purpose OR NOT (NEW.attachment_version_id <=> OLD.attachment_version_id) OR NEW.created_by != OLD.created_by OR NOT (NEW.created_at <=> OLD.created_at)";
        $publicationInsert = "EXISTS (SELECT 1 FROM document_template_publications WHERE id = NEW.id OR template_id = NEW.template_id) OR NOT EXISTS (SELECT 1 FROM document_templates t JOIN attachment_versions v ON v.id = t.attachment_version_id JOIN document_attachments a ON a.id = v.attachment_id JOIN controlled_revisions r ON r.id = a.revision_id JOIN controlled_documents d ON d.id = r.document_id JOIN document_approval_submissions s ON s.id = NEW.approval_submission_id WHERE t.id = NEW.template_id AND t.status = 'inactive' AND t.attachment_version_id = NEW.attachment_version_id AND a.profile_id = d.profile_id AND d.scope_id = t.scope_id AND r.id = d.current_revision_id AND r.released_at IS NOT NULL AND d.status = 'current' AND s.profile_id = d.profile_id AND s.revision_id = r.id AND {$format})";

        $this->createTrigger('document_templates', 'INSERT', $templateInsert, 'Protected template catalogue');
        $this->createTrigger('document_templates', 'UPDATE', $templateUpdate, 'Protected template catalogue');
        $this->createTrigger('document_templates', 'DELETE', '1 = 1', 'Protected template catalogue');
        $this->createPublicationTrigger('INSERT', $publicationInsert);
        $this->createPublicationTrigger('UPDATE', '1 = 1');
        $this->createPublicationTrigger('DELETE', '1 = 1');
        $this->createAuditInsertTrigger();
    }

    private function createAuditInsertTrigger(): void
    {
        $this->createTrigger(
            'document_template_audits',
            'INSERT',
            "EXISTS (SELECT 1 FROM document_template_audits WHERE id = NEW.id OR (template_id = NEW.template_id AND action = NEW.action)) OR NOT EXISTS (SELECT 1 FROM document_templates WHERE id = NEW.template_id AND ((NEW.action = 'created' AND status = 'inactive') OR (NEW.action = 'retired' AND status = 'retired')))",
            'Protected template catalogue',
        );
    }

    private function createTrigger(string $table, string $event, string $invalid, string $message): void
    {
        $name = $table.'_'.strtolower($event);
        $condition = DB::getDriverName() === 'sqlite' ? str_replace('<=>', 'IS', $invalid) : $invalid;
        DB::statement(DB::getDriverName() === 'sqlite'
            ? "CREATE TRIGGER {$name} BEFORE {$event} ON {$table} WHEN {$condition} BEGIN SELECT RAISE(ABORT, '{$message}'); END"
            : "CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW BEGIN IF {$condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'; END IF; END");
    }

    private function createPublicationTrigger(string $event, string $invalid): void
    {
        $name = 'template_publication_'.strtolower($event);
        $condition = DB::getDriverName() === 'sqlite' ? str_replace('<=>', 'IS', $invalid) : $invalid;
        DB::statement(DB::getDriverName() === 'sqlite'
            ? "CREATE TRIGGER {$name} BEFORE {$event} ON document_template_publications WHEN {$condition} BEGIN SELECT RAISE(ABORT, 'Immutable template publication'); END"
            : "CREATE TRIGGER {$name} BEFORE {$event} ON document_template_publications FOR EACH ROW BEGIN IF {$condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Immutable template publication'; END IF; END");
    }
};
