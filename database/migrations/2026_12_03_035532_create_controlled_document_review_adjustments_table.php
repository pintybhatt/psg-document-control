<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('controlled_document_review_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('revision_id')->constrained('controlled_revisions')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->unsignedInteger('document_version');
            $table->date('previous_review_date');
            $table->date('new_review_date');
            $table->text('reason');
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->unique(['revision_id', 'document_version'], 'controlled_review_adjustment_version_unique');
            $table->index(['revision_id', 'document_version', 'id'], 'controlled_review_adjustment_lookup_index');
        });
        foreach (['UPDATE', 'DELETE'] as $event) {
            $this->guard($event, '1 = 1');
        }
        $this->guard('INSERT', "NEW.document_version < 1 OR NEW.previous_review_date IS NULL OR NEW.new_review_date IS NULL OR NEW.new_review_date = NEW.previous_review_date OR NEW.reason IS NULL OR TRIM(NEW.reason) = '' OR EXISTS (SELECT 1 FROM controlled_document_review_adjustments WHERE id = NEW.id OR (revision_id = NEW.revision_id AND document_version = NEW.document_version)) OR EXISTS (SELECT 1 FROM controlled_document_reviews WHERE revision_id = NEW.revision_id AND document_version = NEW.document_version) OR NOT EXISTS (SELECT 1 FROM controlled_revisions r JOIN controlled_documents d ON d.id = r.document_id WHERE r.id = NEW.revision_id AND r.released_at IS NOT NULL AND d.status = 'current' AND d.current_revision_id = r.id AND d.lock_version = NEW.document_version AND NEW.new_review_date >= r.effective_date)");
    }

    private function guard(string $event, string $invalid): void
    {
        $name = 'controlled_review_adjustment_'.strtolower($event);
        DB::statement(DB::getDriverName() === 'sqlite'
            ? "CREATE TRIGGER {$name} BEFORE {$event} ON controlled_document_review_adjustments WHEN {$invalid} BEGIN SELECT RAISE(ABORT, 'Immutable controlled review adjustment history'); END"
            : "CREATE TRIGGER {$name} BEFORE {$event} ON controlled_document_review_adjustments FOR EACH ROW BEGIN IF {$invalid} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Immutable controlled review adjustment history'; END IF; END");
    }

    public function down(): void
    {
        if (Schema::hasTable('controlled_document_review_adjustments') && DB::table('controlled_document_review_adjustments')->exists()) {
            throw new RuntimeException('Rollback would remove recorded review due date adjustments.');
        }
        Schema::dropIfExists('controlled_document_review_adjustments');
    }
};
