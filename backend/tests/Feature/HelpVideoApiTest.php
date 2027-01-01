<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Services\SharepointService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

class HelpVideoApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Help video API tests require sqlite.');
        }

        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        Storage::fake('public');
        Schema::dropIfExists('help_video');
        (require database_path('migrations/2027_01_01_120000_create_help_video_table.php'))->up();
    }

    private function thumbnail(?string $image): void
    {
        $this->mock(SharepointService::class, function (MockInterface $mock) use ($image) {
            $mock->shouldReceive('fetchThumbnail')->andReturn($image);
        });
    }

    public function test_add_reorder_and_delete(): void
    {
        $this->thumbnail(null);
        $first = $this->postJson('/api/admin/help/videos', ['title' => 'Eins', 'url' => 'https://example.com/1'])
            ->assertCreated()->assertJsonPath('image_url', null)->json('id');
        $second = $this->postJson('/api/admin/help/videos', ['title' => 'Zwei', 'url' => 'https://example.com/2'])
            ->assertCreated()->json('id');

        $this->postJson('/api/admin/help/videos/reorder', ['ids' => [$second, $first]])->assertOk();
        $this->getJson('/api/help/videos')->assertOk()->assertJsonPath('0.title', 'Zwei')->assertJsonPath('1.title', 'Eins');

        $this->deleteJson("/api/admin/help/videos/{$first}")->assertOk();
        $this->getJson('/api/help/videos')->assertJsonCount(1);
    }

    public function test_only_https_links(): void
    {
        $this->postJson('/api/admin/help/videos', ['title' => 'Böse', 'url' => 'javascript:alert(1)'])
            ->assertStatus(422);
        $this->postJson('/api/admin/help/videos', ['title' => 'Offen', 'url' => 'http://example.com'])
            ->assertStatus(422);
    }

    public function test_picture_from_sharepoint_or_upload(): void
    {
        $this->thumbnail('jpeg-bytes');
        $created = $this->postJson('/api/admin/help/videos', ['title' => 'Bild', 'url' => 'https://example.com/1'])
            ->assertCreated();
        $fetched = str_replace('/storage/', '', $created->json('image_url'));
        Storage::disk('public')->assertExists($fetched);

        $id = $created->json('id');
        $this->post("/api/admin/help/videos/{$id}/image", ['file' => UploadedFile::fake()->image('a.png')])->assertOk();
        Storage::disk('public')->assertMissing($fetched);
        $this->assertCount(1, Storage::disk('public')->files('help-videos'));

        $this->deleteJson("/api/admin/help/videos/{$id}")->assertOk();
        $this->assertCount(0, Storage::disk('public')->files('help-videos'));
    }
}
