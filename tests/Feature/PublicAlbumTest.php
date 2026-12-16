<?php

declare(strict_types=1);

namespace SiteBuilder\Components\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use SiteBuilder\Components\Albums\AlbumLibrary;
use SiteBuilder\Components\Media\MediaAsset;
use SiteBuilder\Components\Media\MediaLibrary;
use SiteBuilder\Components\Tests\DatabaseTestCase;
use SiteBuilder\Core\Content\Document;
use SiteBuilder\Core\Content\JsonObject;
use SiteBuilder\Core\Content\Node;
use SiteBuilder\Core\Rendering\DocumentRenderer;
use SiteBuilder\Core\Rendering\RenderContext;

class PublicAlbumTest extends DatabaseTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('site-builder.routes.prefix', 'photos');
        $app['config']->set('site-builder-components.album_routes', true);
    }

    public function test_shared_url_serves_only_the_published_cover_and_gallery_under_the_public_prefix(): void
    {
        Storage::fake('public');
        $media = app(MediaLibrary::class);
        $cover = $media->store(UploadedFile::fake()->image('cover.jpg'));
        $first = $media->store(UploadedFile::fake()->image('glacier.jpg'));
        $second = $media->store(UploadedFile::fake()->image('river.jpg'));
        $albums = app(AlbumLibrary::class);
        $album = $albums->create([
            'title' => 'Summer trip', 'slug' => 'summer-trip', 'cover' => $cover->path,
            'items' => [
                ['image' => $first->path, 'alt' => 'Glacier at sunrise', 'caption' => 'On the mountain'],
                ['image' => $second->path, 'alt' => 'River in the valley', 'caption' => 'Downstream'],
            ],
        ]);
        $url = route('site-builder.album', ['slug' => 'summer-trip'], false);
        $this->assertSame('/photos/albums/summer-trip', $url);
        $this->get($url)->assertNotFound();
        $this->get('/albums/summer-trip')->assertNotFound();

        $album = $albums->publish($album, $album->write_version);
        $this->get($url)->assertOk()
            ->assertSee('<h1>Summer trip</h1>', false)
            ->assertSeeInOrder([$cover->path, 'Glacier at sunrise', 'On the mountain', 'River in the valley', 'Downstream'])
            ->assertSee('data-sb-gallery-dialog', false)
            ->assertSee('gallery.js?v=', false)
            ->assertSee('property="og:image" content="'.url('/storage/'.$cover->path).'"', false);

        $album = $albums->saveDraft($album, [
            ...$album->draft, 'slug' => 'alpine-summer', 'title' => 'Alpine summer',
            'items' => array_reverse($album->draft['items']), 'lightbox' => false,
        ], $album->write_version);
        $this->get($url)->assertOk()->assertDontSee('Alpine summer');
        $this->get('/photos/albums/alpine-summer')->assertNotFound();
        $albums->publish($album, $album->write_version);
        $this->get($url)->assertNotFound();
        $this->get('/photos/albums/alpine-summer')->assertOk()->assertSee('Alpine summer')
            ->assertSeeInOrder(['Downstream', 'On the mountain'])->assertDontSee('gallery.js');
    }

    public function test_publishing_and_rendering_a_full_album_each_use_one_media_lookup(): void
    {
        Storage::fake('public');
        $media = app(MediaLibrary::class);
        $cover = $media->store(UploadedFile::fake()->image('cover.jpg'));
        $items = [];
        foreach (range(1, 48) as $number) {
            $photo = $media->store(UploadedFile::fake()->image("photo-{$number}.jpg"), ['en' => "Lake {$number}"]);
            $items[] = ['image' => $photo->path];
        }
        $albums = app(AlbumLibrary::class);
        $album = $albums->create(['title' => 'Lakes', 'slug' => 'lakes', 'cover' => $cover->path, 'items' => $items]);
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads): void {
            if (str_contains($query->sql, 'site_builder_media_assets') && str_starts_with($query->sql, 'select')) {
                $reads++;
            }
        });

        $albums->publish($album, 0);
        $this->assertSame(1, $reads);

        $reads = 0;
        $this->get('/photos/albums/lakes')->assertOk()->assertSeeInOrder([$cover->path, 'Lake 1', 'Lake 48']);
        $this->assertSame(1, $reads);

        // A later embed must see changed rows and missing files without retrying each miss.
        MediaAsset::query()->where('path', $items[0]['image'])->delete();
        Storage::disk('public')->delete($items[1]['image']);
        $reads = 0;
        $document = new Document([new Node('album', 'standard.album', props: new JsonObject(['album' => $album->id]))]);
        $html = (string) app(DocumentRenderer::class)->render($document, new RenderContext('en'))->html;
        $this->assertSame(2, substr_count($html, 'Image unavailable'));
        $this->assertStringContainsString('alt="Lake 48"', $html);
        $this->assertSame(1, $reads);
    }

    public function test_absent_optional_album_schema_returns_not_found(): void
    {
        Schema::drop('site_builder_albums');
        $this->get('/photos/albums/summer-trip')->assertNotFound();
    }
}
