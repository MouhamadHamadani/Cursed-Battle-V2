<?php

namespace Database\Seeders;

use App\Models\Character;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The passive bot opponents (ADR-006): 3 per level for levels 1-12, 36 in all.
 *
 * Each bot is one `users` row that cannot log in (a random 64-character password, stored hashed by the
 * User model's cast, on an `.invalid` email) plus one `characters` row flagged `is_bot`.
 *
 * Idempotent and create-only, keyed on the bot's email (database/seeders/data/bots.php). A bot whose email
 * already exists is skipped whole: nothing about it is rewritten, its password is never regenerated and
 * its updated_at never moves. That includes its stats. Retuning a live bot (or retiring one) is a
 * deliberate act of its own, never a side effect of the deploy seed.
 *
 * Never deletes: combat_logs.attacker_id / defender_id cascade on delete, so deleting a bot would erase
 * every player's fight history with it.
 *
 * Safe for the deploy seed (`db:seed --force`) because a repeat run writes nothing, and the one random
 * value, the password, is drawn only when a bot is first created.
 */
class BotSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        ['stats' => $stats, 'roster' => $roster] = require database_path('seeders/data/bots.php');

        foreach ($roster as $bot) {
            if (User::where('email', $bot['email'])->exists()) {
                continue;
            }

            [$strength, $defense, $speed, $dexterity, $maxHealth] = $stats[$bot['level']];

            // One transaction per bot: a user row without its character would be skipped on the next
            // run and never get one.
            DB::transaction(function () use ($bot, $strength, $defense, $speed, $dexterity, $maxHealth) {
                $user = User::create([
                    'name' => $bot['name'],
                    'email' => $bot['email'],
                    'password' => Str::random(64),
                ]);

                // forceCreate: is_bot and the stats are not mass-assignable (Character::$fillable).
                Character::forceCreate([
                    'user_id' => $user->id,
                    'faction' => $bot['faction'],
                    'is_bot' => true,
                    'level' => $bot['level'],
                    'xp' => 0,
                    'gold' => 0,
                    'strength' => $strength,
                    'defense' => $defense,
                    'speed' => $speed,
                    'dexterity' => $dexterity,
                    'max_health' => $maxHealth,
                    'health' => $maxHealth,
                ]);
            });
        }
    }
}
