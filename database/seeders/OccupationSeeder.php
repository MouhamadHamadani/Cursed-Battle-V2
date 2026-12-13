<?php

namespace Database\Seeders;

use App\Models\Occupation;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class OccupationSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * The four placeholder jobs the V1 ladder replaces (ADR-007 fork 7 A). Deleted by name on every run:
     * re-adding any of these names as a real job later would see it deleted on every seed.
     * Safe: `activity_occupation_id` is nullOnDelete, and a running shift pays from its snapshotted
     * `activity_gold_rate` (WorkService::resolvePending), so a shift started on one still pays in full.
     *
     * @var list<string>
     */
    private const RETIRED = ['Grave Digger', 'Cursed Courier', 'Bone Merchant', 'Soul Broker'];

    /**
     * Seed the occupations table with the 25 V1 jobs (ADR-007 §5).
     *
     * Idempotent: `updateOrCreate` keyed on name, then the retired names are removed. `gold_per_energy` is
     * the job's min_level, so every level has exactly one best rate; High Warlord is open-ended (the game has
     * no level cap, and a level-16 character must still be able to work).
     */
    public function run(): void
    {
        $occupations = [
            [
                'name' => 'Farmhand',
                'description' => 'Tend the fields and the animals of a village farm. The village eats because someone rose before the cockerel.',
                'min_level' => 1,
                'max_level' => 2,
                'gold_per_energy' => 1,
            ],
            [
                'name' => 'Village Courier',
                'description' => 'Carry letters and parcels from door to door. You learn every lane in the village, and which dogs to avoid.',
                'min_level' => 1,
                'max_level' => 2,
                'gold_per_energy' => 1,
            ],
            [
                'name' => 'Apprentice Herbalist',
                'description' => 'Gather roots and leaves of medicinal worth for the village healer, and learn to tell a remedy from a poison. The distinction is narrower than advertised.',
                'min_level' => 2,
                'max_level' => 3,
                'gold_per_energy' => 2,
            ],
            [
                'name' => 'Fisher\'s Apprentice',
                'description' => 'Cast, haul, and gut the day\'s catch for the cooking pots and the market. The river gives, and keeps a share.',
                'min_level' => 2,
                'max_level' => 3,
                'gold_per_energy' => 2,
            ],
            [
                'name' => 'Squire',
                'description' => 'Serve a knight: carry the gear, tend the horse, and learn the sword by standing too near it. Every knight began by being useful to one.',
                'min_level' => 3,
                'max_level' => 4,
                'gold_per_energy' => 3,
            ],
            [
                'name' => 'Tavern Server',
                'description' => 'Pour, carry, and clear for a tavern\'s regulars. The pay is small, but the rumours are free.',
                'min_level' => 3,
                'max_level' => 4,
                'gold_per_energy' => 3,
            ],
            [
                'name' => 'Novice Hunter',
                'description' => 'Range the wilds with bow and snare for hides, meat, and bone. The woods feed those who learn them, and lose patience with those who do not.',
                'min_level' => 4,
                'max_level' => 5,
                'gold_per_energy' => 4,
            ],
            [
                'name' => 'Miner\'s Assistant',
                'description' => 'Haul ore and gems up from the deep seams beside the miners. You learn stone, and how little the roof cares about you.',
                'min_level' => 4,
                'max_level' => 5,
                'gold_per_energy' => 4,
            ],
            [
                'name' => 'Blacksmith\'s Apprentice',
                'description' => 'Work the forge beside a smith, turning ore into blades, plate, and tools. The first year is mostly carrying coal and being corrected.',
                'min_level' => 5,
                'max_level' => 6,
                'gold_per_energy' => 5,
            ],
            [
                'name' => 'Mercenary Recruit',
                'description' => 'Join a company of hired blades and take contracts to guard caravans or put down whatever threatens them. Coin comes first and questions last.',
                'min_level' => 5,
                'max_level' => 6,
                'gold_per_energy' => 5,
            ],
            [
                'name' => 'Journeyman Mage',
                'description' => 'Practise the arcane schools under a patient master, and help with research and the occasional ward. Most of the work is cleaning up afterwards.',
                'min_level' => 6,
                'max_level' => 7,
                'gold_per_energy' => 6,
            ],
            [
                'name' => 'Appraiser',
                'description' => 'Weigh, test, and price artefacts and valuables for merchants and collectors. Telling the genuine from the forged is the entire trade.',
                'min_level' => 6,
                'max_level' => 7,
                'gold_per_energy' => 6,
            ],
            [
                'name' => 'Bardic Performer',
                'description' => 'Sing and play from town to town, gathering tales and trading them for coin. A good song can sway a crowd; a bad one can only clear it.',
                'min_level' => 7,
                'max_level' => 8,
                'gold_per_energy' => 7,
            ],
            [
                'name' => 'Zookeeper\'s Aide',
                'description' => 'Feed, clean, and calm the beasts of a travelling menagerie. You learn their habits, and why the cages are as strong as they are.',
                'min_level' => 7,
                'max_level' => 8,
                'gold_per_energy' => 7,
            ],
            [
                'name' => 'Experienced Alchemist',
                'description' => 'Study the old craft of alchemy, combining rare reagents in careful ratios. The results vary by batch, and the labels are mostly aspirational.',
                'min_level' => 8,
                'max_level' => 9,
                'gold_per_energy' => 8,
            ],
            [
                'name' => 'Cartographer\'s Apprentice',
                'description' => 'Survey the surrounding lands and set them down on vellum, and chart paths where none were drawn. A map is only as honest as the one who walked it.',
                'min_level' => 8,
                'max_level' => 9,
                'gold_per_energy' => 8,
            ],
            [
                'name' => 'Master Thief',
                'description' => 'Take valuables from well-guarded places and stay a step ahead of the law. The guards are paid to notice; you are paid to be elsewhere.',
                'min_level' => 9,
                'max_level' => 10,
                'gold_per_energy' => 9,
            ],
            [
                'name' => 'Master Brewer',
                'description' => 'Brew ales, meads, and stronger things, and run a small brewery. Experiments are welcome, so long as someone else tastes them first.',
                'min_level' => 9,
                'max_level' => 10,
                'gold_per_energy' => 9,
            ],
            [
                'name' => 'Knight Commander',
                'description' => 'Lead a company of knights in the realm\'s defence: give the orders, and answer for how they went. The knights remember the second part longest.',
                'min_level' => 10,
                'max_level' => 10,
                'gold_per_energy' => 10,
            ],
            [
                'name' => 'Royal Guard',
                'description' => 'Stand among the elite ranks that keep the monarch alive and the halls in order. Most of the work is standing very still.',
                'min_level' => 10,
                'max_level' => 11,
                'gold_per_energy' => 10,
            ],
            [
                'name' => 'Wizard Scholar',
                'description' => 'Read the old texts, recover forgotten spells, and mentor apprentices who ask too few questions. Some of the books should have stayed shelved.',
                'min_level' => 11,
                'max_level' => 12,
                'gold_per_energy' => 11,
            ],
            [
                'name' => 'Royal Advisor',
                'description' => 'Counsel the monarch on policy and decision. If the realm prospers, it was the crown\'s idea; if not, yours.',
                'min_level' => 12,
                'max_level' => 13,
                'gold_per_energy' => 12,
            ],
            [
                'name' => 'Legendary Artisan',
                'description' => 'Make works of art, building, and craft that stand long after their makers. Your hands are forgotten first, and your work is admired anyway.',
                'min_level' => 13,
                'max_level' => 14,
                'gold_per_energy' => 13,
            ],
            [
                'name' => 'Master Healer',
                'description' => 'Mend the sick and the wounded with hard-won medicine and a little magic. Armies fight a good deal longer with you standing behind them.',
                'min_level' => 14,
                'max_level' => 15,
                'gold_per_energy' => 14,
            ],
            [
                'name' => 'High Warlord',
                'description' => 'Lead armies into pitched battle and widen your kingdom\'s borders. Your reputation as a warlord is known far and wide, and is rarely a comfort to anyone.',
                'min_level' => 15,
                'max_level' => null,
                'gold_per_energy' => 15,
            ],
        ];

        foreach ($occupations as $occupation) {
            Occupation::updateOrCreate(
                ['name' => $occupation['name']],
                $occupation
            );
        }

        Occupation::whereIn('name', self::RETIRED)->delete();
    }
}
