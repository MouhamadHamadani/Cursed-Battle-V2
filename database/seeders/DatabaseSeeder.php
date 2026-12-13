<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * The seeder `php artisan db:seed --force` runs on every deploy, against a LIVE database.
 *
 * Contract: production-safe and idempotent. Running it any number of times leaves every
 * player row (users, characters, character_items, combat_logs) exactly as it was, and a
 * repeat run changes nothing at all, timestamps included. tests/Feature/ProductionSeedingTest.php
 * holds it to that.
 *
 * A seeder added to the `call()` list below must keep the property. What is allowed there:
 *   - reference data (items, occupations) written with `updateOrCreate` keyed on a stable name;
 *   - the bot opponents (BotSeeder, ADR-006): the one exception to "no users, no characters". They are
 *     create-only, keyed on a stable `.invalid` email, and an existing bot is never touched, so a repeat
 *     run writes nothing. Their random password is drawn once, at creation;
 *   - deleting a row only when nothing a player owns depends on it, or when the foreign key
 *     is nullOnDelete and the dependent state is snapshotted (OccupationSeeder's retired jobs);
 *   - never deleting a row players reference (items: character_items.item_id cascades; bots:
 *     combat_logs cascades).
 * Not allowed there: any other user or character, or anything with a random or time-based value
 * that is rewritten on a repeat run.
 * Anything for development only goes in the `local` block, never in the list.
 */
class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            OccupationSeeder::class,
            ItemSeeder::class,
            BotSeeder::class,
        ]);

        // Development only: a ready login for a local install. Never runs in production or
        // testing. Guarded by a lookup so a repeated local `db:seed` does not trip the unique email.
        if (app()->environment('local') && ! User::where('email', 'test@example.com')->exists()) {
            User::factory()->create([
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);
        }
    }
}
