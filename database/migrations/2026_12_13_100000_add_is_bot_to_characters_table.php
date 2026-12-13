<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Passive bot opponents (ADR-006 §1).
 *
 * A bot is an ordinary `characters` row with this flag set, so combat, the
 * opponent search and combat_logs work on it unchanged. Default false: every
 * existing row is a human. No index — about 36 bots, and the only filters on
 * the column are two small counts and the restore UPDATE (ADR-006 §1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $table) {
            $table->boolean('is_bot')->default(false);
        });
    }

    /**
     * Dropping the column leaves the bot rows behind as unflagged, human-looking
     * characters (one per roster entry in database/seeders/data/bots.php), and
     * BotSeeder will not re-flag them: it skips any bot whose email already exists.
     * Roll this back on a dev database only, followed by migrate:fresh.
     */
    public function down(): void
    {
        Schema::table('characters', function (Blueprint $table) {
            $table->dropColumn('is_bot');
        });
    }
};
