<?php

declare(strict_types=1);

namespace SiteBuilder\Components\Albums;

use SiteBuilder\Components\Definitions\Gallery;
use SiteBuilder\Components\Media\LibraryMediaResolver;
use SiteBuilder\Components\Media\MediaLibrary;
use SiteBuilder\Core\Content\JsonObject;
use SiteBuilder\Core\Content\Node;
use SiteBuilder\Core\Contracts\MediaResolver;
use SiteBuilder\Core\Rendering\PropertyResolver;
use SiteBuilder\Core\Rendering\SafeUrl;

final class AlbumGallery
{
    public function __construct(
        private MediaResolver $media,
        private MediaLibrary $library,
        private PropertyResolver $properties,
        private SafeUrl $urls,
    ) {}

    /** @return array{cover: ?string, galleryProps: array} */
    public function resolve(array $snapshot, string $locale, bool $standalone = false): array
    {
        $gallery = new Node('album-gallery', 'standard.gallery', props: new JsonObject([
            'label' => $snapshot['title'],
            'heading' => $standalone ? null : $snapshot['title'],
            'items' => $snapshot['items'],
            'columns' => $snapshot['columns'],
            'lightbox' => $snapshot['lightbox'],
        ]));
        $cover = $standalone ? $snapshot['cover'] : null;
        $resolve = function () use ($gallery, $locale, $cover): array {
            $url = $cover === null ? null : $this->media->url($cover);

            return [
                'cover' => filled($url) && $this->urls->valid($url, true) ? $url : null,
                'galleryProps' => $this->properties->resolve($gallery, new Gallery, $locale),
            ];
        };
        if (! $this->media instanceof LibraryMediaResolver) {
            return $resolve();
        }
        $paths = array_column($snapshot['items'], 'image');
        if ($cover !== null) {
            $paths[] = $cover;
        }

        return $this->library->withImages($paths, $resolve);
    }
}
