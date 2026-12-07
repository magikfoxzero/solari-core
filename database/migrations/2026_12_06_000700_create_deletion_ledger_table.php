<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * deletion_ledger: what each soft delete took, so that a restore brings back exactly that (the
 * owner's answer W4-10, 2026-12-05: "a restored record gets back the links the delete removed along
 * with it"; CORE-RESTORE; NewSolari\Core\Entity\DeletionLedger; coverage/core.md CORE-47).
 *
 * One entry per soft-deleted row that a deletion through the model holds now: the record a user
 * deleted, each record its cascade took, and each relationship row and share the deletion of a
 * record soft-deleted with it. The modules' tables are not core's, so the ledger is a table of its
 * own rather than a column on each of them.
 *
 *  - batch_id: the deletion (one top-level delete call and everything it cascaded to);
 *  - member_table, member_id: the row (unique: the deletion holding it now - a later deletion of the
 *    row replaces the entry, its restore removes it);
 *  - member_class: the model that soft-deleted it (a restore goes through it, so its own listeners
 *    and what it took in turn come back too);
 *  - taken_by_table, taken_by_id: the record whose deletion took it; null for a row deleted on its
 *    own (a user's delete, an unlink): no other record's restore brings it back.
 *
 * Nothing references it by foreign key (members live in every module's tables); archive:records
 * removes the entries of the rows it moves out.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('deletion_ledger')) {
            return;
        }
        Schema::create('deletion_ledger', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('batch_id', 36);
            $table->string('member_table', 64);
            $table->string('member_id', 36);
            $table->string('member_class', 255);
            $table->string('taken_by_table', 64)->nullable();
            $table->string('taken_by_id', 36)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['member_table', 'member_id'], 'deletion_ledger_member_unique');
            $table->index(['taken_by_table', 'taken_by_id'], 'deletion_ledger_taken_by_index');
            $table->index('member_id', 'deletion_ledger_member_id_index');
            $table->index('batch_id', 'deletion_ledger_batch_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deletion_ledger');
    }
};
