<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SUPPORTED_FORMAT_CONDITION = "((LOWER(v.original_name) LIKE '%.docx' AND v.mime_type = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document') OR (LOWER(v.original_name) LIKE '%.doc' AND v.mime_type = 'application/msword') OR (LOWER(v.original_name) LIKE '%.xlsx' AND v.mime_type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet') OR (LOWER(v.original_name) LIKE '%.xls' AND v.mime_type = 'application/vnd.ms-excel') OR (LOWER(v.original_name) LIKE '%.pdf' AND v.mime_type = 'application/pdf'))";

    private const DOCX_ONLY_CONDITION = "(LOWER(v.original_name) LIKE '%.docx' AND v.mime_type = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')";

    public function up(): void
    {
        $this->replaceTriggers(self::SUPPORTED_FORMAT_CONDITION);
    }

    public function down(): void
    {
        foreach (['document_templates', 'document_template_publications'] as $table) {
            $incompatible = DB::table($table.' as t')
                ->leftJoin('attachment_versions as v', 'v.id', '=', 't.attachment_version_id')
                ->whereNotNull('t.attachment_version_id')
                ->whereRaw('NOT COALESCE('.self::DOCX_ONLY_CONDITION.', 0)')
                ->exists();

            if ($incompatible) {
                throw new RuntimeException('Cannot roll back template formats while non-DOCX template sources exist.');
            }
        }

        $this->replaceTriggers(self::DOCX_ONLY_CONDITION);
    }

    private function replaceTriggers(string $formatCondition): void
    {
        DB::statement('DROP TRIGGER IF EXISTS document_templates_insert');
        DB::statement('DROP TRIGGER IF EXISTS template_publication_insert');

        $templateInvalid = "NEW.status != 'inactive' OR NEW.retired_by IS NOT NULL OR NEW.retired_at IS NOT NULL OR NEW.retirement_reason IS NOT NULL OR EXISTS (SELECT 1 FROM document_templates WHERE id = NEW.id) OR NOT EXISTS (SELECT 1 FROM authorization_scopes WHERE id = NEW.scope_id AND scope_type = 'site') OR (NEW.attachment_version_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM attachment_versions v JOIN document_attachments a ON a.id = v.attachment_id JOIN controlled_revisions r ON r.id = a.revision_id JOIN controlled_documents d ON d.id = r.document_id WHERE v.id = NEW.attachment_version_id AND a.profile_id = d.profile_id AND d.scope_id = NEW.scope_id AND r.released_at IS NOT NULL AND {$formatCondition}))";

        $publicationInvalid = "EXISTS (SELECT 1 FROM document_template_publications WHERE id = NEW.id OR template_id = NEW.template_id) OR NOT EXISTS (SELECT 1 FROM document_templates t JOIN attachment_versions v ON v.id = t.attachment_version_id JOIN document_attachments a ON a.id = v.attachment_id JOIN controlled_revisions r ON r.id = a.revision_id JOIN controlled_documents d ON d.id = r.document_id JOIN document_approval_submissions s ON s.id = NEW.approval_submission_id WHERE t.id = NEW.template_id AND t.status = 'inactive' AND t.attachment_version_id = NEW.attachment_version_id AND a.profile_id = d.profile_id AND d.scope_id = t.scope_id AND r.id = d.current_revision_id AND r.released_at IS NOT NULL AND d.status = 'current' AND s.profile_id = d.profile_id AND s.revision_id = r.id AND {$formatCondition})";

        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER document_templates_insert BEFORE INSERT ON document_templates WHEN {$templateInvalid} BEGIN SELECT RAISE(ABORT, 'Protected template catalogue'); END");
            DB::statement("CREATE TRIGGER template_publication_insert BEFORE INSERT ON document_template_publications WHEN {$publicationInvalid} BEGIN SELECT RAISE(ABORT, 'Immutable template publication'); END");
        } else {
            DB::statement("CREATE TRIGGER document_templates_insert BEFORE INSERT ON document_templates FOR EACH ROW BEGIN IF {$templateInvalid} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Protected template catalogue'; END IF; END");
            DB::statement("CREATE TRIGGER template_publication_insert BEFORE INSERT ON document_template_publications FOR EACH ROW BEGIN IF {$publicationInvalid} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Immutable template publication'; END IF; END");
        }
    }
};
