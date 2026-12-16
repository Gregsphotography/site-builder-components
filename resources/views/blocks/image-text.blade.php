@use('SiteBuilder\Components\Rendering\Images')
@php($url = app(\SiteBuilder\Components\Rendering\ContentLinks::class)->url($props['page'], $props['url'], $context->locale))
<section {{ $attributes->class(['sb-block', 'sb-image-text', 'sb-image-text--'.($props['variant'] ?? 'image-left')]) }}>
    @if (filled($props['image']))<img class="sb-image-text__image" src="{{ $props['image'] }}" alt="{{ $props['alt'] ?? '' }}" loading="lazy" {{ app(Images::class)->attributes($props, '(max-width: 48rem) 100vw, 36rem', Images::layoutSizes('two')) }}>@endif
    <div>
        @if (filled($props['heading']))<h2>{{ $props['heading'] }}</h2>@endif
        @if (filled($props['body']))<div class="sb-prose">{!! $props['body'] !!}</div>@endif
        @if (filled($url) && filled($props['label']))<a class="sb-button" href="{{ $url }}">{{ $props['label'] }}</a>@endif
    </div>
</section>
