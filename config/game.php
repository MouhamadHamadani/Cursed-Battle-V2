<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Faction headcount
    |--------------------------------------------------------------------------
    |
    | Whether Home shows how many characters share the viewer's faction.
    | Undecided by design: an honest count reads thin while the population is
    | small, so it stays a switch rather than a rewrite. False hides the line;
    | nothing else about the faction panel changes.
    |
    */

    'faction_headcount' => env('GAME_FACTION_HEADCOUNT', true),

    /*
    |--------------------------------------------------------------------------
    | Landing stats
    |--------------------------------------------------------------------------
    |
    | Whether the public landing page shows the player / character / battle
    | strip. Same call as the headcount above — the figures are real, but real
    | figures look thin on a young server. False drops the whole section.
    |
    */

    'landing_stats' => env('GAME_LANDING_STATS', true),

    /*
    |--------------------------------------------------------------------------
    | Email verification
    |--------------------------------------------------------------------------
    |
    | Whether game routes (and Livewire's /livewire/update) demand a verified
    | email, and whether registration sends the verification mail at all. Off
    | while there is no working mailer; turning it on is an env change only.
    |
    */

    'require_verified_email' => filter_var(env('REQUIRE_VERIFIED_EMAIL', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Registration invite code
    |--------------------------------------------------------------------------
    |
    | Non-empty: the register form asks for it and rejects anything else.
    | Empty/unset: registration is open and the field is not rendered.
    |
    */

    'registration_invite_code' => (string) env('REGISTRATION_INVITE_CODE', ''),

];
