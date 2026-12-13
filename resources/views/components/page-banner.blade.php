{{--
    Page banner: the hero strip a page's title sits on, with the title dead centre.
    It is the page's <h1>, so a page uses it INSTEAD of the layout's `header`
    slot, not as well as it.

    The picture is V1's own art (public/images/banners/, public/images/market/),
    cropped to the strip with object-position: the covers are square, so the
    strip shows a band of them and `position` picks which band.

    The picture is decorative (alt=""), eager (the strip is above the fold) and
    sits in a box of fixed height, so nothing shifts while it loads.

    The title is mid-picture, so the scrim is a flat 40% black plus a radial
    pool of black that is deepest under the title and fades to nothing at the
    edges. Measured against the shipped pictures, the white title's worst case is
    4.9:1 at phone size and 6.9:1 at desktop size, above the 4.5:1 text bar.

    Height is h-40 on a phone: at h-32 the strip was shorter than the brief asked
    for. The pages trim their top padding to pt-6 under sm to take some of it back.

    The brass corners are drawn after the picture and the scrim, and the title
    is stacked over them, as <x-brass-corners> requires.
--}}
@props([
    'title',
    'image',
    'subtitle' => null,
    'position' => 'center',
])

<div {{ $attributes->class('relative isolate h-40 w-full overflow-hidden border border-yellow-700 bg-black sm:h-64 lg:h-96') }}>
    <img src="{{ $image }}" alt="" width="1280" height="720"
         loading="eager" fetchpriority="high" decoding="async"
         class="absolute inset-0 h-full w-full object-cover"
         style="object-position: {{ $position }};">

    <div aria-hidden="true" class="absolute inset-0 bg-black/40 bg-[radial-gradient(closest-side,theme(colors.black/60%),transparent)]"></div>

    <x-brass-corners class="h-5 w-5 text-yellow-600/70 lg:h-7 lg:w-7" />

    <div class="relative z-10 flex h-full items-center justify-center px-4 text-center">
        <x-label as="h1" class="text-3xl text-white text-shadow-lg shadow-black md:text-5xl">
            @if ($subtitle)
                <span class="block text-xs uppercase tracking-widest text-stone-200 md:text-sm">{{ $subtitle }}</span>
            @endif
            {{ $title }}
        </x-label>
    </div>
</div>
