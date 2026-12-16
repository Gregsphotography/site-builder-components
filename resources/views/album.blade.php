@use('SiteBuilder\Components\Rendering\Images')

<article>
    <header class="sb-block">
        <h1>{{ $snapshot['title'] }}</h1>
        @if ($cover)
            <img class="sb-hero__image" src="{{ $cover }}" alt="" {{ app(Images::class)->attributes(['image' => $cover], Images::layoutSizes('one', false)) }}>
        @endif
    </header>
    @include('site-builder-components::album-gallery', ['showHeading' => false])
</article>
