<?php

declare(strict_types=1);

namespace SiteBuilder\Components\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Imagick;
use ImagickPixel;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SiteBuilder\Components\Media\ImageOptimizer;
use SiteBuilder\Components\Media\MediaAsset;
use SiteBuilder\Components\Media\MediaLibrary;
use SiteBuilder\Components\Tests\DatabaseTestCase;
use SiteBuilder\Core\Content\Document;
use SiteBuilder\Core\Content\JsonObject;
use SiteBuilder\Core\Content\Node;
use SiteBuilder\Core\Rendering\DocumentRenderer;
use SiteBuilder\Core\Rendering\RenderContext;

class MediaOptimizationTest extends DatabaseTestCase
{
    private ?string $storage = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (! app(ImageOptimizer::class)->available()) {
            $this->markTestSkipped('Imagick with WebP support is needed for image optimisation.');
        }
        $this->storage = sys_get_temp_dir().'/site-builder-media-'.Str::uuid();
        $this->app->useStoragePath($this->storage);
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        if ($this->storage !== null) {
            File::deleteDirectory($this->storage);
        }
        parent::tearDown();
    }

    public function test_web_versions_and_private_download_use_one_stable_media_reference(): void
    {
        $library = app(MediaLibrary::class);
        $file = UploadedFile::fake()->image('landscape.png', 900, 600);
        $asset = $library->store($file, ['en' => 'Landscape'], optimize: true);
        $base = substr($asset->path, 0, -5);
        $disk = Storage::disk('public');
        $this->assertSame(['image/webp', 900, 600, [320, 640]], [$asset->mime, $asset->width, $asset->height, $asset->variant_widths]);
        $this->assertEqualsCanonicalizing([$base.'-320.webp', $base.'-640.webp', $asset->path], $disk->allFiles());
        $this->assertSame($disk->url($base.'-320.webp'), $library->thumbnailUrl($asset));
        foreach ([320 => $base.'-320.webp', 640 => $base.'-640.webp', 900 => $asset->path] as $width => $path) {
            $encoded = getimagesizefromstring($disk->get($path));
            $this->assertSame([$width, (int) round($width * 2 / 3), 'image/webp'], [$encoded[0], $encoded[1], $encoded['mime']]);
        }

        $download = $library->downloadOriginal($asset->id);
        $this->assertStringContainsString('attachment; filename=landscape.png', $download->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
        ob_start();
        try {
            $download->sendContent();
            $this->assertSame(file_get_contents($file->getRealPath()), ob_get_contents());
        } finally {
            ob_end_clean();
        }
        $this->assertNull($library->url($base.'.png'));
        $this->assertArrayNotHasKey('original', $asset->toArray());

        $hero = new Node('hero', 'standard.hero', props: new JsonObject(['variant' => 'split', 'image' => $asset->path]));
        $gallery = new Node('gallery', 'standard.gallery', props: new JsonObject(['lightbox' => true, 'columns' => 'four']),
            translations: new JsonObject(['en' => (object) ['items' => [(object) ['image' => $asset->path, 'alt' => 'A landscape']]]]));
        $renderer = app(DocumentRenderer::class);
        $html = (string) $renderer->render(new Document([$hero, $gallery]), new RenderContext('en'))->html;
        $this->assertStringContainsString('width="900" height="600"', $html);
        $this->assertStringContainsString($disk->url($base.'-640.webp').' 640w, '.$disk->url($asset->path).' 900w', $html);
        $this->assertStringContainsString('sizes="(max-width: 48rem) 100vw, min(50vw, 36rem)"', $html);
        $this->assertStringContainsString('sizes="auto, (max-width: 48rem) 100vw, min(25vw, 18rem)"', $html);
        $this->assertStringContainsString('href="'.$disk->url($asset->path).'"', $html);

        $disk->delete($base.'-320.webp');
        $authored = new Node('image', 'standard.image', props: new JsonObject(['image' => $asset->path, 'sources' => [(object) ['image' => '/custom.webp', 'width' => 500]]]));
        $html = (string) $renderer->render(new Document([$hero, $authored]), new RenderContext('en'))->html;
        $this->assertStringNotContainsString('-320.webp', $html);
        $this->assertStringContainsString('srcset="/custom.webp 500w" sizes="(max-width: 48rem) 100vw, 72rem"', $html);
    }

    public function test_small_transparent_graphic_is_lossless_without_upscaling_or_archiving(): void
    {
        $profile = base64_decode(<<<'ICC'
            AAACTGxjbXMEQAAAbW50clJHQiBYWVogB+oACwAKABUANQAvYWNzcEFQUEwAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
            AAAAAPbWAAEAAAAA0y1sY21zAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAL
            ZGVzYwAAAQgAAAA2Y3BydAAAAUAAAABMd3RwdAAAAYwAAAAUY2hhZAAAAaAAAAAsclhZWgAAAcwAAAAUYlhZWgAA
            AeAAAAAUZ1hZWgAAAfQAAAAUclRSQwAAAggAAAAgZ1RSQwAAAggAAAAgYlRSQwAAAggAAAAgY2hybQAAAigAAAAk
            bWx1YwAAAAAAAAABAAAADGVuVVMAAAAaAAAAHABzAFIARwBCACAAYgB1AGkAbAB0AC0AaQBuAABtbHVjAAAAAAAA
            AAEAAAAMZW5VUwAAADAAAAAcAE4AbwAgAGMAbwBwAHkAcgBpAGcAaAB0ACwAIAB1AHMAZQAgAGYAcgBlAGUAbAB5
            WFlaIAAAAAAAAPbWAAEAAAAA0y1zZjMyAAAAAAABDEIAAAXe///zJQAAB5MAAP2Q///7of///aIAAAPcAADAblhZ
            WiAAAAAAAABvoAAAOPUAAAOQWFlaIAAAAAAAACSfAAAPhAAAtsNYWVogAAAAAAAAYpcAALeHAAAY2XBhcmEAAAAA
            AAMAAAACZmYAAPKnAAANWQAAE9AAAApbY2hybQAAAAAAAwAAAACj1wAAVHsAAEzNAACZmgAAJmYAAA9c
            ICC);
        $image = new Imagick;
        $image->newImage(123, 80, new ImagickPixel('rgba(45,150,210,0.5)'), 'PNG');
        $image->setImageProfile('icc', $profile);
        $asset = app(MediaLibrary::class)->store(
            UploadedFile::fake()->createWithContent('transparent.png', $image->getImageBlob()),
            optimize: true, keepOriginal: false,
        );
        $disk = Storage::disk('public');
        $this->assertSame([$asset->path], $disk->allFiles());
        $this->assertSame([123, 80, [], null], [$asset->width, $asset->height, $asset->variant_widths, $asset->original]);
        $this->assertDirectoryDoesNotExist($this->storage.'/app/private/site-builder-media-originals');
        $this->assertNull(app(MediaLibrary::class)->downloadOriginal($asset->id));
        $webp = new Imagick;
        $webp->readImageBlob($disk->get($asset->path));
        $this->assertSame($profile, $webp->getImageProfiles('icc')['icc'] ?? null);
        $pixel = $webp->getImagePixelColor(10, 10)->getColor(1);
        $this->assertEqualsWithDelta(45 / 255, $pixel['r'], 0.005);
        $this->assertEqualsWithDelta(150 / 255, $pixel['g'], 0.005);
        $this->assertEqualsWithDelta(210 / 255, $pixel['b'], 0.005);
        $this->assertEqualsWithDelta(0.5, $pixel['a'], 0.005);
    }

    public function test_exif_rotation_precedes_the_portrait_edge_limit_and_metadata_is_removed(): void
    {
        $source = UploadedFile::fake()->image('portrait.jpg', 3000, 1800);
        $jpeg = file_get_contents($source->getRealPath());
        $exif = "Exif\0\0II".pack('vVv', 42, 8, 1).pack('vvVvvV', 0x0112, 3, 1, 6, 0, 0);
        $rotated = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
        $asset = app(MediaLibrary::class)->store(UploadedFile::fake()->createWithContent('portrait.jpg', $rotated), optimize: true, keepOriginal: false);
        $this->assertSame([1536, 2560, [320, 640, 960, 1280]], [$asset->width, $asset->height, $asset->variant_widths]);
        $output = new Imagick;
        $output->readImageBlob(Storage::disk('public')->get($asset->path));
        $this->assertSame([], $output->getImageProfiles('exif'));
    }

    #[DataProvider('animatedImages')]
    public function test_animated_images_use_the_original_bytes_and_format(string $name, string $encoded): void
    {
        $bytes = base64_decode($encoded, true);
        $asset = app(MediaLibrary::class)->store(UploadedFile::fake()->createWithContent($name, $bytes), optimize: true);
        $this->assertSame($bytes, Storage::disk('public')->get($asset->path));
        $this->assertNull($asset->variant_widths);
        $this->assertNull($asset->original);
    }

    public static function animatedImages(): array
    {
        return [
            'APNG' => ['animated.png', 'iVBORw0KGgoAAAANSUhEUgAAAAwAAAAICAIAAABChommAAAACGFjVEwAAAACAAAAAPONk3AAAAAaZmNUTAAAAAAAAAAMAAAACAAAAAAAAAAAAGQD6AAA8ifknQAAABVJREFUeJxjvKMhx0AIMBFUMewVAQBYQQEyZaP+LwAAABpmY1RMAAAAAQAAAAwAAAAIAAAAAAAAAAAAZAPoAABpVA5JAAAAGWZkQVQAAAACeJxjlNO4w0AIMBFUMewVAQBWxQEyVDdVeQAAAABJRU5ErkJggg=='],
            'WebP' => ['animated.webp', 'UklGRsIAAABXRUJQVlA4WAoAAAACAAAACwAABwAAQU5JTQYAAAAAAAAAAABBTk1GSAAAAAAAAAAAAAsAAAcAAGQAAAJWUDggMAAAADABAJ0BKgwACAABQCYloAADcAD+771X//yDH+hr/BXgD//+/aX/99AP/76Af6LAAEFOTUZGAAAAAAAAAAAACwAABwAAZAAAAFZQOCAuAAAANAEAnQEqDAAIAAAAJiWgAANwAP74BD///ftL/+/aX/9+0v9e3/6Fesvvpi4AAA=='],
        ];
    }

    public function test_database_failure_rolls_back_the_record_and_both_sets_of_files(): void
    {
        MediaAsset::created(fn () => throw new RuntimeException('Simulated failure after insert.'));
        try {
            app(MediaLibrary::class)->store(UploadedFile::fake()->image('failed.png', 700, 450), optimize: true);
            $this->fail('The simulated error must be reported to the caller.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated failure after insert.', $exception->getMessage());
        }
        $this->assertSame(0, MediaAsset::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame([], File::files($this->storage.'/app/private/site-builder-media-originals'));
    }

    public function test_archive_storage_failure_removes_previously_written_web_versions(): void
    {
        config(['filesystems.disks.public.root' => $this->storage.'/app']);
        try {
            app(MediaLibrary::class)->store(UploadedFile::fake()->image('private.png', 700, 450), optimize: true);
            $this->fail('Archive storage inside a public root must be rejected.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('outside publicly served directories', $exception->getMessage());
        }
        $this->assertSame(0, MediaAsset::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertDirectoryDoesNotExist($this->storage.'/app/private/site-builder-media-originals');
    }
}
