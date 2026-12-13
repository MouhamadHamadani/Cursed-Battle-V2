{{--
    Page banner: the hero strip a page's title sits on. It is the page's <h1>, so
    a page uses it INSTEAD of the layout's `header` slot, not as well as it.

    Two backdrops:
      image    a shopfront or similar picture, cropped with object-position
      (none)   the town map, zoomed in on the page's own marker. mapFocus is that
               marker's "x% y%" on the map — the numbers navigation.blade.php's
               $locations already carry — and is the CENTRE of the crop. It is not
               a CSS background-position: those percentages align the same
               fraction of image and box, so they park the marker off-centre.

    Height is h-32 on a phone, not the h-40 first drawn: at h-40 the strip moved
    Train's first button from y=838 to 890 on a 390x844 screen, off the fold. The
    pages trim their top padding to pt-6 under sm for the same reason.

    Both backdrops are decorative (alt=""), eager (the strip is above the fold)
    and sit in a box of fixed height, so nothing shifts while they load. The
    scrim and gradient keep the white title above 4.5:1 on any picture: the
    gradient alone left the brightest pixel behind a phone-size title at 2.9:1
    (armors-2), the 30% scrim lifts the worst case across all 14 backdrops to 5.7.

    The brass corners are drawn after the picture and the gradient, and the title
    is stacked over them, as <x-brass-corners> requires.
--}}
@props([
    'title',
    'subtitle' => null,
    'image' => null,
    'position' => 'center',
    'mapFocus' => '50% 50%',
])

@php
    // The map is drawn $zoom times the box's width. The brief asked for about
    // 300%; judged on screen that is a 2.8x upscale of a 1303px map at desktop
    // width, a soft sliver 10% of the map tall. 200% stays sharp and shows the
    // marker's building with its street around it.
    //
    // Keep the centre far enough from each edge that the crop never runs off
    // the map into the black behind it: half the visible width horizontally,
    // and 20% vertically — the phone strip is the tallest slice, about 40% of
    // the map's height.
    $zoom = 2;
    [$focusX, $focusY] = array_map('floatval', preg_split('/[\s,%]+/', trim($mapFocus), -1, PREG_SPLIT_NO_EMPTY)) + [50, 50];
    $halfWidth = 50 / $zoom;
    $focusX = min(max($focusX, $halfWidth), 100 - $halfWidth);
    $focusY = min(max($focusY, 20), 80);
@endphp

<div {{ $attributes->class('relative isolate h-32 w-full overflow-hidden border border-yellow-700 bg-black sm:h-40 md:h-56') }}>
    @if ($image)
        <img src="{{ $image }}" alt="" width="1280" height="720"
             loading="eager" fetchpriority="high" decoding="async"
             class="absolute inset-0 h-full w-full object-cover"
             style="object-position: {{ $position }};">
    @else
        {{-- The map's own box: $zoom times the strip's width at the map's ratio,
             its top-left pulled to the strip's centre and then slid back by the
             focus point. translate() percentages are of the element itself, which
             is what makes the focus land dead centre at every strip size. The
             WebP is the same art as map.png at a seventh of the weight; the Town
             overlay keeps the PNG. --}}
        <div aria-hidden="true"
             class="absolute left-1/2 top-1/2 bg-cover"
             style="width: {{ $zoom * 100 }}%; aspect-ratio: 1303 / 733; background-image: url('{{ asset('images/map.webp') }}'); transform: translate(-{{ $focusX }}%, -{{ $focusY }}%);"></div>
    @endif

    <div aria-hidden="true" class="absolute inset-0 bg-black/30 bg-gradient-to-t from-black/80 via-black/40 to-transparent"></div>

    <x-brass-corners class="h-5 w-5 text-yellow-600/70" />

    <div class="relative z-10 flex h-full flex-col items-center justify-end px-4 pb-4 text-center md:pb-6">
        <x-label as="h1" class="text-3xl text-white text-shadow-lg shadow-black md:text-5xl">
            @if ($subtitle)
                <span class="block text-xs uppercase tracking-widest text-stone-200 md:text-sm">{{ $subtitle }}</span>
            @endif
            {{ $title }}
        </x-label>
    </div>
</div>
