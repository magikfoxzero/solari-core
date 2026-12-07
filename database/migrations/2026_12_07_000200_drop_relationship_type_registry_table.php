<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Drops relationship_type_registry (CORE-6, 2026-12-06; triage C-99..C-102; coverage/core.md
 * CORE-55). The owner's answer: relationship ("link") types stay free text, and the registry goes.
 * Nothing wrote the table (RelationshipTypeRegistryService::register()/bulkRegister() had no caller,
 * seeder, route or UI) and nothing it held could apply: attachEntity() looked each type up and,
 * finding none, accepted it; only RelationshipService, which had no caller either, refused an
 * unknown type. The model, both services and the table's creation in create_core_tables went the
 * same day; a database created before still has the table, dropped here.
 *
 * Pre-release, so no data is moved: the local database's table held no rows.
 *
 * down() does not create it again: nothing would read it (create_core_tables no longer does
 * either).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('relationship_type_registry')) {
            return;
        }
        // its only foreign key is its own (inverse_type -> type_key)
        Schema::disableForeignKeyConstraints();
        try {
            Schema::drop('relationship_type_registry');
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    public function down(): void
    {
        // (nothing: see above)
    }
};
