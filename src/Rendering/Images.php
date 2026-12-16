<?php

declare(strict_types=1);

namespace SiteBuilder\Components\Rendering;

use Illuminate\View\ComponentAttributeBag;
use SiteBuilder\Components\Media\LibraryMediaResolver;
use SiteBuilder\Core\Components\PropertyDefinition;
use SiteBuilder\Core\Contracts\MediaResolver;
use SiteBuilder\Core\Rendering\SafeUrl;

final class Images
{
    public function __construct(private SafeUrl $safe, private ?MediaResolver $media = null) {}

    public static function dimensions(): PropertyDefinition
    {
        return new PropertyDefinition('number', nullable: true, rules: ['integer', 'min:1', 'max:20000']);
    }

    public static function sources(): PropertyDefinition
    {
        return PropertyDefinition::list(PropertyDefinition::object(['image' => PropertyDefinition::media(), 'width' => self::dimensions()]));
    }

    public static function layoutSizes(string $columns = 'one', bool $lazy = true): string
    {
        $desktop = match ($columns) {
            'two' => 'min(50vw, 36rem)',
            'three' => 'min(33.33vw, 24rem)',
            'four' => 'min(25vw, 18rem)',
            default => 'min(100vw, 72rem)',
        };

        return ($lazy ? 'auto, ' : '').'(max-width: 48rem) 100vw, '.$desktop;
    }

    public function attributes(array|object $props, string $sizes, ?string $generatedSizes = null, string $imageKey = 'image', bool $independentDimensions = false): ComponentAttributeBag
    {
        $url = data_get($props, $imageKey);
        $responsive = is_string($url) && $this->media instanceof LibraryMediaResolver ? $this->media->responsiveImage($url) : null;
        $width = data_get($props, 'width') ?? $responsive['width'] ?? null;
        $height = data_get($props, 'height') ?? $responsive['height'] ?? null;
        $authored = $this->srcset(data_get($props, 'sources'));
        $srcset = $authored ?? $this->srcset($responsive['sources'] ?? null);

        return new ComponentAttributeBag([
            'width' => $width > 0 && ($height > 0 || $independentDimensions) ? (int) $width : null,
            'height' => $height > 0 && ($width > 0 || $independentDimensions) ? (int) $height : null,
            'srcset' => $srcset === null ? null : e($srcset),
            'sizes' => $srcset === null ? null : e($authored === null ? ($generatedSizes ?? $sizes) : $sizes),
        ]);
    }

    public function srcset(?array $sources): ?string
    {
        $result = [];
        foreach ($sources ?? [] as $source) {
            $image = data_get($source, 'image');
            $width = data_get($source, 'width');
            if (is_string($image) && $image !== '' && ! str_contains($image, ',') && $this->safe->valid($image, true) && is_int($width) && $width > 0 && $width <= 20000) {
                $result[$width] = $image.' '.$width.'w';
            }
        }
        ksort($result, SORT_NUMERIC);

        return $result === [] ? null : implode(', ', $result);
    }
}
