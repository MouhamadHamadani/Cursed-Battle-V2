<x-app-layout>
    {{-- Everything lives in the component — title banner included — matching
         Work, Train, Battle, Market and Hospital. The quick-link cards in particular
         have to be inside it: they read the character's busy/hospitalized state
         to show which of the four are currently closed, and only a Livewire
         component re-renders on the 'character-updated' event, so a session
         finishing unlocks them in place instead of on the next page load. --}}
    <livewire:home />
</x-app-layout>
