<?php

declare(strict_types=1);

namespace SiteBuilder\Components\Media;

use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Validation\Factory as Validation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use SiteBuilder\Core\Exceptions\WriteConflict;
use SiteBuilder\Core\Rendering\LocaleCatalog;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** Optional local media ownership; host authorization belongs to the caller. */
final class MediaLibrary
{
    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/avif' => 'avif'];

    private const SETTINGS_TABLE = 'site_builder_media_settings';

    /** @var array<string, bool> */
    private array $tableAvailability = [];

    /** @var array<string, MediaAsset> */
    private array $resolvedImages = [];

    /** @var array<string, MediaAsset|null> */
    private array $imageBatch = [];

    public function __construct(
        private Filesystems $files,
        private Validation $validation,
        private LocaleCatalog $locales,
        private ImageOptimizer $optimizer = new ImageOptimizer,
    ) {}

    public function available(): bool
    {
        return $this->publicLocalDisk(config('site-builder-components.media.disk', 'public'))
            && $this->hasTable((new MediaAsset)->getTable());
    }

    public function clearAvailabilityCache(): void
    {
        $this->tableAvailability = [];
        $this->resolvedImages = [];
    }

    public function optimizationAvailable(): bool
    {
        return $this->available() && $this->hasTable(self::SETTINGS_TABLE) && $this->optimizer->available();
    }

    /** @return array{optimize: bool, keep_original: bool, write_version: int}|null */
    public function uploadDefaults(): ?array
    {
        if (! $this->available() || ! $this->hasTable(self::SETTINGS_TABLE)) {
            return null;
        }
        $settings = $this->settings()->first();

        return [
            'optimize' => (bool) $settings->optimize,
            'keep_original' => (bool) $settings->keep_original,
            'write_version' => (int) $settings->write_version,
        ];
    }

    public function updateUploadDefaults(bool $optimize, bool $keepOriginal, int $expectedVersion): int
    {
        $this->assertAvailable();
        if (! $this->hasTable(self::SETTINGS_TABLE)) {
            throw new LogicException('Publish and run the optional media settings migration first.');
        }
        $nextVersion = $expectedVersion + 1;
        if ($this->settings()->where('write_version', $expectedVersion)->update([
            'optimize' => $optimize, 'keep_original' => $keepOriginal, 'write_version' => $nextVersion,
        ]) !== 1) {
            throw new WriteConflict('stale_media_settings', $this->uploadDefaults()['write_version']);
        }

        return $nextVersion;
    }

    /** @return Collection<int, MediaAsset> */
    public function entries(string $kind = 'image'): Collection
    {
        $this->assertAvailable();

        return MediaAsset::query()->when($kind !== 'all', fn ($query) => match ($kind) {
            'image' => $query->where('mime', 'like', 'image/%'), 'video' => $query->whereIn('mime', ['video/mp4', 'video/webm']), 'track' => $query->where('mime', 'text/vtt'), default => throw new LogicException('Unknown media kind.'),
        })->latest()->orderBy('id')->get();
    }

    /** @return array<string, string> */
    public function options(string $locale, string $kind = 'image'): array
    {
        if (! $this->available()) {
            return [];
        }

        return $this->entries($kind)->mapWithKeys(fn (MediaAsset $asset): array => [$asset->path => $asset->name.' — '.($asset->alt[$locale] ?? $asset->alt[$this->locales->default()] ?? $asset->mime)])->all();
    }

    public function store(UploadedFile $file, array $alt = [], ?string $name = null, bool $optimize = false, bool $keepOriginal = true): MediaAsset
    {
        return $this->storeAsset($file, 'image', $alt, $name, $optimize, $keepOriginal);
    }

    public function storeVideo(UploadedFile $file, ?string $name = null): MediaAsset
    {
        return $this->storeAsset($file, 'video', [], $name);
    }

    public function storeTrack(UploadedFile $file, ?string $name = null): MediaAsset
    {
        return $this->storeAsset($file, 'track', [], $name);
    }

    private function storeAsset(UploadedFile $file, string $kind, array $alt, ?string $name, bool $optimize = false, bool $keepOriginal = true): MediaAsset
    {
        $this->assertAvailable();
        $this->validation->make(['file' => $file, 'name' => $name], [
            'file' => match ($kind) {
                'image' => ['required', 'file', 'mimes:jpg,jpeg,png,apng,webp,gif,avif,avifs', 'max:'.config('site-builder-components.media.max_kilobytes', 10240)],
                'video' => ['required', 'file', 'mimetypes:video/mp4,video/webm', 'extensions:mp4,webm', 'max:'.config('site-builder-components.media.video_max_kilobytes', 102400)],
                'track' => ['required', 'file', 'extensions:vtt', 'max:'.config('site-builder-components.media.track_max_kilobytes', 1024)],
            },
            'name' => ['nullable', 'string', 'max:255'],
        ])->validate();
        if ($kind === 'track') {
            $text = file_get_contents($file->getRealPath());
            if (! mb_check_encoding($text, 'UTF-8') || ! preg_match('/^(?:\xEF\xBB\xBF)?WEBVTT(?:[ \t].*)?(?:\r?\n|$)/', $text) || str_contains($text, "\0")) {
                throw ValidationException::withMessages(['file' => 'Choose a UTF-8 WebVTT caption file.']);
            }
        }
        $alt = $this->validatedAlt($alt);
        $dimensions = null;
        if ($kind === 'image') {
            $dimensions = @getimagesize($file->getRealPath());
            $extension = self::EXTENSIONS[$dimensions['mime'] ?? ''] ?? null;
            if ($extension === null || min($dimensions[0], $dimensions[1]) < 1) {
                throw ValidationException::withMessages(['file' => 'Choose a readable JPEG, PNG, WebP, GIF or AVIF image.']);
            }
            $mime = $dimensions['mime'];
            if ($optimize && ! $this->optimizationAvailable()) {
                throw ValidationException::withMessages(['file' => 'Image optimisation is unavailable. Turn it off and retry to upload the file as-is.']);
            }
        } else {
            $extension = $kind === 'track' ? 'vtt' : $file->extension();
            $mime = $kind === 'track' ? 'text/vtt' : $file->getMimeType();
        }
        $diskName = config('site-builder-components.media.disk', 'public');
        $directory = trim(config('site-builder-components.media.directory', 'site-builder-media'), '/');
        if (! preg_match('~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D', $directory)) {
            throw new LogicException('The owned media directory must be a safe relative path.');
        }
        $id = (string) Str::uuid();
        $path = $directory.'/'.$id.'.'.$extension;
        $disk = $this->files->disk($diskName);
        $written = $variantWidths = [];
        $originals = $originalPath = null;
        $metadata = ['path' => $path, 'mime' => $mime, 'size' => $file->getSize(), 'width' => $dimensions[0] ?? null, 'height' => $dimensions[1] ?? null];

        try {
            $variants = $optimize && $kind === 'image' ? $this->optimizer->variants($file->getRealPath(), $dimensions) : [];
            foreach ($variants as $variant) {
                $width = $variant['width'];
                $variantPath = $directory.'/'.$id.($variant['primary'] ? '' : '-'.$width).'.webp';
                $written[] = $variantPath;
                if (! $disk->put($variantPath, $variant['bytes'], ['visibility' => 'public'])) {
                    throw new RuntimeException('A public image version could not be stored.');
                }
                if ($variant['primary']) {
                    $metadata = ['path' => $variantPath, 'mime' => 'image/webp', 'size' => strlen($variant['bytes']), 'width' => $width,
                        'height' => $variant['height'], 'variant_widths' => $variantWidths];
                } else {
                    $variantWidths[] = $width;
                }
            }
            if (! isset($metadata['variant_widths'])) {
                $written[] = $path;
                if ($disk->putFileAs($directory, $file, basename($path), ['visibility' => 'public']) !== $path) {
                    throw new RuntimeException('The uploaded file could not be stored.');
                }
            } elseif ($keepOriginal) {
                $originals = $this->originals();
                $originalPath = $id.'.'.$extension;
                if ($originals->putFileAs('', $file, $originalPath, ['visibility' => 'private']) !== $originalPath) {
                    throw new RuntimeException('The original image could not be stored.');
                }
                $downloadName = preg_replace('/[[:cntrl:]]/', '', str_replace(['/', '\\'], '_', $file->getClientOriginalName()));
                $metadata['original'] = ['extension' => $extension, 'name' => Str::limit($downloadName ?: 'original.'.$extension, 255, '')];
            }
            $asset = new MediaAsset([
                ...$metadata,
                'disk' => $diskName,
                'name' => $name ?: Str::limit(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), 255, ''),
                'alt' => $alt,
            ]);
            $asset->id = $id;
            $asset->write_version = 0;
            $asset->getConnection()->transaction(function () use ($asset): void {
                if (! $asset->save()) {
                    throw new RuntimeException('The media record could not be saved.');
                }
            });

            return $asset;
        } catch (Throwable $exception) {
            $this->cleanUp($disk, $written);
            if ($originalPath !== null) {
                $this->cleanUp($originals, [$originalPath]);
            }
            throw $exception;
        }
    }

    public function updateAlt(MediaAsset|string $asset, array $alt, int $expectedVersion): MediaAsset
    {
        $this->assertAvailable();
        $id = is_string($asset) ? $asset : $asset->getKey();
        $asset = MediaAsset::query()->findOrFail($id);
        $merged = array_replace($asset->alt ?? [], $this->validatedAlt($alt));
        $updated = MediaAsset::query()->whereKey($id)->where('write_version', $expectedVersion)->update([
            'alt' => json_encode($merged, JSON_THROW_ON_ERROR),
            'write_version' => $expectedVersion + 1,
            'updated_at' => now(),
        ]);
        if ($updated !== 1) {
            throw new WriteConflict('stale_media_version', MediaAsset::query()->find($id)?->write_version);
        }

        return $asset->fresh();
    }

    /**
     * Load a group of images for validation or rendering. Keep missing rows in the
     * lookup too, but never serve a cached record outside the current operation.
     *
     * @param  list<string>  $paths
     * @param  callable(array<string, MediaAsset>): mixed  $read
     */
    public function withImages(array $paths, callable $read): mixed
    {
        $this->assertAvailable();
        $images = MediaAsset::query()->where('mime', 'like', 'image/%')->whereIn('path', array_unique($paths))->get()->keyBy('path')->all();
        $previous = $this->imageBatch;
        $this->imageBatch = $images + array_fill_keys($paths, null) + $previous;
        try {
            return $read($images);
        } finally {
            $this->imageBatch = $previous;
        }
    }

    public function url(string $path): ?string
    {
        if (! $this->available()) {
            return null;
        }
        $asset = array_key_exists($path, $this->imageBatch) ? $this->imageBatch[$path] : MediaAsset::query()->where('path', $path)->first();
        if ($asset === null || ! $this->publicLocalDisk($asset->disk)) {
            return null;
        }
        $disk = $this->files->disk($asset->disk);
        if (! $disk->exists($asset->path)) {
            return null;
        }
        $url = $disk->url($asset->path);
        if ($asset->variant_widths !== null) {
            $this->resolvedImages[$url] = $asset;
        }

        return $url;
    }

    /** @return array{width: int, height: int, sources: list<array{image: string, width: int}>}|null */
    public function responsiveImage(string $url): ?array
    {
        $asset = $this->resolvedImages[$url] ?? null;
        if ($asset === null || ! $this->publicLocalDisk($asset->disk)) {
            return null;
        }
        $disk = $this->files->disk($asset->disk);
        $sources = iterator_to_array($this->variantSources($asset, $disk), false);
        if ($sources !== []) {
            $sources[] = ['image' => $url, 'width' => $asset->width];
        }

        return ['width' => $asset->width, 'height' => $asset->height, 'sources' => $sources];
    }

    public function thumbnailUrl(MediaAsset $asset): ?string
    {
        if (! $this->publicLocalDisk($asset->disk)) {
            return null;
        }
        $disk = $this->files->disk($asset->disk);
        foreach ($this->variantSources($asset, $disk) as $source) {
            return $source['image'];
        }

        return $disk->exists($asset->path) ? $disk->url($asset->path) : null;
    }

    public function kind(string $path): ?string
    {
        if (! $this->available()) {
            return null;
        }
        $mime = array_key_exists($path, $this->imageBatch) ? $this->imageBatch[$path]?->mime : MediaAsset::query()->where('path', $path)->value('mime');

        return is_string($mime) ? (str_starts_with($mime, 'image/') ? 'image' : (str_starts_with($mime, 'video/') ? 'video' : ($mime === 'text/vtt' ? 'track' : null))) : null;
    }

    public function uploadReadiness(string $kind): array
    {
        $configured = (int) match ($kind) {
            'image' => config('site-builder-components.media.max_kilobytes', 10240),
            'video' => config('site-builder-components.media.video_max_kilobytes', 102400),
            'track' => config('site-builder-components.media.track_max_kilobytes', 1024),
            default => throw new LogicException('Unknown media kind.'),
        };
        $php = array_map(fn ($key): int => (($bytes = ini_parse_quantity((string) ini_get($key))) > 0 ? (int) floor($bytes / 1024) : PHP_INT_MAX), ['upload_max_filesize', 'post_max_size']);
        $temporary = null;
        if (config()->has('livewire')) {
            $rules = config('livewire.temporary_file_upload.rules') ?? ['required', 'file', 'max:12288'];
            foreach (is_array($rules) ? $rules : explode('|', $rules) as $rule) {
                if (is_string($rule) && preg_match('/^max:([0-9]+)$/D', $rule, $match)) {
                    $temporary = (int) $match[1];
                }
            }
        }

        return ['configured_kilobytes' => $configured, 'php_kilobytes' => min($php), 'temporary_kilobytes' => $temporary, 'effective_kilobytes' => min([$configured, ...$php, $temporary ?? PHP_INT_MAX])];
    }

    public function downloadOriginal(string $id): ?StreamedResponse
    {
        $this->assertAvailable();
        $asset = Str::isUuid($id) ? MediaAsset::query()->find($id) : null;
        $original = $asset?->original;
        if ($original === null || ! in_array($original['extension'], self::EXTENSIONS, true)) {
            return null;
        }
        $disk = $this->originals();
        $path = $id.'.'.$original['extension'];

        return $disk->exists($path) ? $disk->download($path, $original['name'], [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]) : null;
    }

    /** @return iterable<array{image: string, width: int}> */
    private function variantSources(MediaAsset $asset, Filesystem $disk): iterable
    {
        foreach ($asset->variant_widths ?? [] as $width) {
            $path = substr($asset->path, 0, -5).'-'.$width.'.webp';
            if ($disk->exists($path)) {
                yield ['image' => $disk->url($path), 'width' => $width];
            }
        }
    }

    private function originals(): FilesystemAdapter
    {
        $root = $this->resolvedRoot(storage_path('app/private/site-builder-media-originals'));
        $publicRoots = [public_path(), ...array_values(config('filesystems.links', []))];
        foreach (config('filesystems.disks', []) as $name => $disk) {
            if ($this->publicLocalDisk($name) && isset($disk['root'])) {
                $publicRoots[] = $disk['root'];
            }
        }
        foreach ($publicRoots as $publicRoot) {
            if (str_starts_with($root.'/', $this->resolvedRoot($publicRoot).'/')) {
                throw new LogicException('Original images require storage outside publicly served directories.');
            }
        }

        return app(FilesystemManager::class)->build(['driver' => 'local', 'root' => $root, 'visibility' => 'private', 'throw' => true]);
    }

    private function resolvedRoot(string $path): string
    {
        $suffix = '';
        while (($resolved = realpath($path)) === false) {
            $parent = dirname($path);
            if ($parent === $path || is_link($path)) {
                throw new LogicException('The media storage path could not be resolved.');
            }
            $suffix = '/'.basename($path).$suffix;
            $path = $parent;
        }

        return rtrim(str_replace('\\', '/', $resolved).$suffix, '/');
    }

    /** @param list<string> $paths */
    private function cleanUp(Filesystem $disk, array $paths): void
    {
        try {
            if ($paths !== [] && ! $disk->delete($paths)) {
                report(new RuntimeException('The incomplete image files could not be removed.'));
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function hasTable(string $table): bool
    {
        $connection = (new MediaAsset)->getConnection();
        $key = json_encode([spl_object_id($connection), $connection->getName(), $connection->getDatabaseName(), $connection->getTablePrefix(), $table], JSON_THROW_ON_ERROR);

        return $this->tableAvailability[$key] ??= $connection->getSchemaBuilder()->hasTable($table);
    }

    private function settings(): Builder
    {
        return (new MediaAsset)->getConnection()->table(self::SETTINGS_TABLE)->where('id', 1);
    }

    private function validatedAlt(array $alt): array
    {
        $this->validation->make(['alt' => $alt], ['alt' => ['array'], 'alt.*' => ['nullable', 'string', 'max:2000']])->validate();
        foreach (array_keys($alt) as $locale) {
            if (! is_string($locale) || ! $this->locales->has($locale)) {
                throw new LogicException('Media alt text requires a configured locale key.');
            }
        }

        return array_map(fn ($value): string => $value ?? '', $alt);
    }

    private function publicLocalDisk(string $disk): bool
    {
        return config('filesystems.disks.'.$disk.'.driver') === 'local'
            && config('filesystems.disks.'.$disk.'.visibility') === 'public';
    }

    private function assertAvailable(): void
    {
        if (! $this->available()) {
            throw new LogicException('Install the optional local media migration with site-builder:components-install --media, run migrate, and configure a local public disk.');
        }
    }
}
