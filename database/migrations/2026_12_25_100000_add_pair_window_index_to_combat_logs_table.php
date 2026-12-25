<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-005: resolve() counts this attacker's paid wins over this defender in
     * the last 24 hours, inside its locked transaction.
     */
    public function up(): void
    {
        Schema::table('combat_logs', function (Blueprint $table) {
            $table->index(['attacker_id', 'defender_id', 'created_at'], 'combat_logs_pair_window_index');
        });
    }

    public function down(): void
    {
        // MySQL drops a foreign key's own index once another starts with the
        // same column, and then refuses to drop that one. Give it back first.
        if (! Schema::hasIndex('combat_logs', ['attacker_id'])) {
            Schema::table('combat_logs', fn (Blueprint $table) => $table->index('attacker_id', 'combat_logs_attacker_id_foreign'));
        }

        Schema::table('combat_logs', fn (Blueprint $table) => $table->dropIndex('combat_logs_pair_window_index'));
    }
};
