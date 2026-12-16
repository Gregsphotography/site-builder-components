@use('Illuminate\View\ComponentAttributeBag')
@use('SiteBuilder\Components\Albums\AlbumGallery')
@php
    $galleryProps ??= app(AlbumGallery::class)->resolve($snapshot, $context->locale, standalone: !($showHeading ?? true))['galleryProps'];
@endphp
@include('site-builder-components::blocks.gallery', ['props' => $galleryProps, 'attributes' => $attributes ?? new ComponentAttributeBag])
