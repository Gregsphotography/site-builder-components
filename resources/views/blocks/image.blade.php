@use('SiteBuilder\Components\Rendering\Images')
<figure {{ $attributes->class(['sb-block', 'sb-image', 'sb-image--'.($props['variant'] ?? 'default')]) }}>
    @if (filled($props['image']))<img src="{{ $props['image'] }}" alt="{{ ($props['decorative'] ?? false) ? '' : ($props['alt'] ?? '') }}" loading="lazy" {{ app(Images::class)->attributes($props, '(max-width: 48rem) 100vw, 72rem', Images::layoutSizes()) }} @if ($props['decorative'] ?? false) role="presentation" @endif>@endif
    @if (filled($props['caption']))<figcaption>{{ $props['caption'] }}</figcaption>@endif
</figure>
