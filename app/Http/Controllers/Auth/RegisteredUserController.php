<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        // Its own validate(), run first: without the code you learn nothing
        // about the other fields (e.g. which emails are taken). No code
        // configured = open registration.
        $invite = config('game.registration_invite_code');

        if (filled($invite)) {
            $request->validate([
                'invite_code' => ['required', function ($attribute, $value, $fail) use ($invite) {
                    if (! is_string($value) || ! hash_equals($invite, $value)) {
                        $fail(__('That invite code is not valid.'));
                    }
                }],
            ]);
        }

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            // @bots.invalid is the bot roster's (audit B-04). ascii, because MySQL
            // compares 'bóts' equal to 'bots'.
            'email' => ['required', 'string', 'lowercase', 'email', 'ascii', 'doesnt_end_with:@bots.invalid', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        // No character yet: it is forged on the faction page, where the pick
        // that has to be stamped on it is actually made. EnsureCharacterExists
        // keeps the user there until it is.
        event(new Registered($user));

        Auth::login($user);

        return redirect(route('faction.select', absolute: false));
    }
}
