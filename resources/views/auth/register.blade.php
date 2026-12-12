<x-guest-layout>
    {{-- Account only. The character — and the faction stamped on it — is
         forged on the next screen. --}}
    <x-gothic-arch-frame class="text-center">
        <x-label class="text-3xl text-yellow-500 text-shadow-lg shadow-yellow-600">{{ __('Forge Your Champion') }}</x-label>
        <p class="mt-2 font-sans text-sm text-stone-300">{{ __('Name thyself. Thy banner is chosen on the next screen.') }}</p>
    </x-gothic-arch-frame>

    <x-chain-divider class="mb-6" />

    <form method="POST" action="{{ route('register') }}">
        @csrf

        @if (filled(config('game.registration_invite_code')))
            <!-- Invite code (closed test: shown only while a code is configured) -->
            <div class="mb-4">
                <x-input-label for="invite_code" :value="__('Invite Code')" />
                <x-text-input icon="fa-key" id="invite_code" class="block mt-1 w-full" type="text" name="invite_code" :value="old('invite_code')" required autocomplete="off" />
                <x-input-error :messages="$errors->get('invite_code')" class="mt-2" />
            </div>
        @endif

        <!-- Name -->
        <div>
            <x-input-label for="name" :value="__('Name')" />
            <x-text-input icon="fa-user" id="name" class="block mt-1 w-full" type="text" name="name" :value="old('name')" required autofocus autocomplete="name" />
            <x-input-error :messages="$errors->get('name')" class="mt-2" />
        </div>

        <!-- Email Address -->
        <div class="mt-4">
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input icon="fa-envelope" id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email')" required autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <!-- Password -->
        <div class="mt-4">
            <x-input-label for="password" :value="__('Password')" />

            <x-text-input icon="fa-lock" id="password" class="block mt-1 w-full"
                            type="password"
                            name="password"
                            required autocomplete="new-password" />

            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <!-- Confirm Password -->
        <div class="mt-4">
            <x-input-label for="password_confirmation" :value="__('Confirm Password')" />

            <x-text-input icon="fa-lock" id="password_confirmation" class="block mt-1 w-full"
                            type="password"
                            name="password_confirmation" required autocomplete="new-password" />

            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
        </div>

        <div class="flex items-center justify-end mt-4">
            <a class="underline font-newRocker text-sm text-yellow-500 hover:text-yellow-300 focus:outline-none" href="{{ route('login') }}" wire:navigate>
                {{ __('Already registered?') }}
            </a>

            <x-primary-button class="ms-4">
                {{ __('Register') }}
            </x-primary-button>
        </div>
    </form>
</x-guest-layout>
