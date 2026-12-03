<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * entity_relationships_archive.created_by may be NULL, as entity_relationships.created_by may (core
 * ArchiveTablesFitTest; found by FIXUP-2, fixed by FIXUP-4, 2026-12-02). create_core_tables made the
 * archive's column NOT NULL while the live one is nullable (its foreign key to identity_users nulls it
 * when the user goes), so ArchiveService failed every relationship row without a creator: counted
 * failed, the row left in entity_relationships.
 *
 * down() makes it NOT NULL again, which fails while an archived row has none (nothing is released, so
 * no such row exists outside a test).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('entity_relationships_archive')) {
            return;
        }
        Schema::table('entity_relationships_archive', function (Blueprint $table) {
            $table->string('created_by', 36)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('entity_relationships_archive')) {
            return;
        }
        Schema::table('entity_relationships_archive', function (Blueprint $table) {
            $table->string('created_by', 36)->nullable(false)->change();
        });
    }
};
