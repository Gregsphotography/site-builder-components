<?php

declare(strict_types=1);

return [
    'register_standard' => true,
    'register_demo_compatibility' => true,
    'theme' => 'minimal',
    'assets' => true,
    // Reserve /albums/{slug} under the builder's public prefix for published albums.
    'album_routes' => false,
    // Trusted locally loaded font families can be registered as id => ['label' => ..., 'stack' => ...].
    'appearance' => ['fonts' => []],
    // Trusted host component types that may appear inside standard layout blocks.
    'additional_layout_children' => [],
    'navigation' => ['header' => 'primary', 'footer' => 'footer'],
    // Copy sources are opt-in AND require the host's copySiteBuilderMetadata/Menu gates.
    'snapshots' => ['metadata' => [], 'menus' => []],
    'media' => [
        'disk' => 'public',
        'directory' => 'site-builder-media',
        'max_kilobytes' => 10240,
        'video_max_kilobytes' => 102400,
        'track_max_kilobytes' => 1024,
    ],
];
