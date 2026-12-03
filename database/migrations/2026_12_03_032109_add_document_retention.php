<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DOCUMENT_TABLES = ['incoming_correspondences', 'outgoing_correspondences', 'controlled_documents'];

    public function up(): void
    {
        Schema::table('document_categories', function (Blueprint $table): void {
            $table->string('retention_policy', 16)->default('unconfigured');
            $table->unsignedSmallInteger('retention_years')->nullable();
            $table->string('retention_basis', 20)->nullable();
        });
        foreach (self::DOCUMENT_TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->json('retention_snapshot')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('document_categories')->where('retention_policy', '<>', 'unconfigured')->exists()) {
            throw new RuntimeException('Rollback would remove configured retention policies.');
        }
        foreach (self::DOCUMENT_TABLES as $name) {
            if (DB::table($name)->whereNotNull('retention_snapshot')->exists()) {
                throw new RuntimeException('Rollback would remove recorded document retention obligations.');
            }
        }
        foreach (self::DOCUMENT_TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('retention_snapshot');
            });
        }
        Schema::table('document_categories', function (Blueprint $table): void {
            $table->dropColumn(['retention_policy', 'retention_years', 'retention_basis']);
        });
    }
};
