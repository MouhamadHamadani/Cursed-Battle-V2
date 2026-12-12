<?php

/*
 * Faction display copy — the single source of every faction name shown to a
 * player. Keys are the DB keys (Character::FACTIONS) and never change; only
 * the words here do. Read only through the Character / Item faction helpers,
 * never directly from views.
 *
 * Art direction: avoid crescent-vs-cross imagery. Both factions are invented
 * lands, and neither is "the good side".
 *
 * A faction grants NO stat bonus. The pick only decides which wares a
 * character can buy, so the blurbs are flavour and must never imply otherwise.
 */

return [

    'faction_1' => [
        'name' => 'Cinder Dominion',
        'tagline' => 'Brass, ash, and the long patience of the desert.',
        'blurb' => 'A realm of brass domes and ash-fields, where every grievance is filed and none is ever forgotten. Its smiths forge curved blades and latticed plate that no other banner may carry.',
    ],

    'faction_2' => [
        'name' => 'Tidebound Reach',
        'tagline' => 'Iron, salt, and the weight of the sea.',
        'blurb' => 'A coast of iron towns and salt-eaten walls, where the sea takes what it likes and the rest is bolted down. Its smiths forge axes and heavy plate that no other banner may carry.',
    ],

];
