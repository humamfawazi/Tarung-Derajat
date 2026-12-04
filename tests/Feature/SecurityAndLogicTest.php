<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Gallery;
use App\Models\Member;
use App\Models\User;
use App\Models\Video;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityAndLogicTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'role' => [
                'name' => 'admin',
                'permissions' => ['users.view', 'users.create', 'users.edit', 'users.delete', 'videos.view', 'videos.create', 'videos.edit', 'videos.delete'],
            ],
        ]);
    }

    public function test_member_import_blocks_path_traversal_and_arbitrary_file_deletion(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('private/youtube_refresh_token.enc', 'secret-token');

        $admin = $this->createAdmin();

        $response = $this->actingAs($admin)->postJson(route('admin.members.import.process'), [
            'filename' => 'private/youtube_refresh_token.enc',
            'mapping' => [
                'name' => 'Nama',
                'member_type' => 'Tipe',
            ],
        ]);

        $response->assertStatus(400);
        Storage::disk('local')->assertExists('private/youtube_refresh_token.enc');
    }

    public function test_private_videos_are_hidden_from_public_routes_and_api(): void
    {
        $admin = $this->createAdmin();

        $privateVideo = Video::create([
            'uploader_id' => $admin->id,
            'title' => 'Private Technique',
            'description' => 'Internal only',
            'youtube_video_id' => 'dQw4w9WgXcQ',
            'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'thumbnail_url' => 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg',
            'visibility' => 'private',
            'status' => 'published',
            'published_at' => now(),
        ]);

        $publicVideo = Video::create([
            'uploader_id' => $admin->id,
            'title' => 'Public Technique',
            'description' => 'For everyone',
            'youtube_video_id' => '9bZkp7q19f0',
            'youtube_url' => 'https://www.youtube.com/watch?v=9bZkp7q19f0',
            'thumbnail_url' => 'https://i.ytimg.com/vi/9bZkp7q19f0/hqdefault.jpg',
            'visibility' => 'public',
            'status' => 'published',
            'published_at' => now(),
        ]);

        $this->get('/api/videos')
            ->assertOk()
            ->assertJsonMissing(['youtube_video_id' => $privateVideo->youtube_video_id])
            ->assertJsonFragment(['youtube_video_id' => $publicVideo->youtube_video_id]);

        $this->get(route('videos.show', $privateVideo))->assertNotFound();
        $this->get(route('videos.show', $publicVideo))->assertOk();
    }

    public function test_admin_update_preserves_permissions_and_blocks_self_unverify(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin)->patch(route('admin.users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'role_name' => 'admin',
            'is_verified' => false,
        ])->assertSessionHasErrors('is_verified');

        $this->actingAs($admin)->patch(route('admin.users.update', $admin), [
            'name' => 'Updated Admin',
            'email' => $admin->email,
            'role_name' => 'admin',
            'is_verified' => true,
        ])->assertRedirect(route('admin.users.index'));

        $admin->refresh();
        $this->assertTrue($admin->hasPermission('users.edit'));
        $this->assertNotNull($admin->email_verified_at);
    }

    public function test_article_and_member_can_select_gallery_image_without_deleting_gallery_file(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('galleries/sample.jpg', 'img');

        $admin = $this->createAdmin();
        $gallery = Gallery::create([
            'title' => 'Sample',
            'image_path' => 'galleries/sample.jpg',
            'is_active' => true,
        ]);

        $article = Article::create([
            'user_id' => $admin->id,
            'title' => 'Article 1',
            'content' => 'Content',
            'is_featured' => false,
        ]);

        $this->actingAs($admin)->patch(route('admin.articles.update', $article), [
            'title' => 'Article 1',
            'content' => 'Content',
            'is_featured' => false,
            'image_path' => $gallery->image_path,
        ])->assertRedirect(route('admin.articles.index'));

        $this->assertSame('galleries/sample.jpg', $article->fresh()->image_path);

        $this->actingAs($admin)->delete(route('admin.articles.destroy', $article))
            ->assertRedirect(route('admin.articles.index'));

        Storage::disk('public')->assertExists('galleries/sample.jpg');

        $this->actingAs($admin)->post(route('admin.members.store'), [
            'name' => 'Atlet Uji',
            'member_type' => 'Atlet',
            'photo_path' => $gallery->image_path,
        ])->assertRedirect(route('admin.members.index'));

        $this->assertSame('galleries/sample.jpg', Member::first()->photo_path);
    }

    public function test_youtube_disconnect_requires_post(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin)->get('/dashboard/manage/youtube/disconnect')
            ->assertStatus(405);

        $this->actingAs($admin)->post(route('admin.youtube.disconnect'))
            ->assertRedirect(route('dashboard'));
    }

    public function test_admin_members_index_includes_inactive_members(): void
    {
        $admin = $this->createAdmin();

        Member::create([
            'name' => 'Inactive Member',
            'member_type' => 'Atlet',
            'is_active' => false,
        ]);

        $this->actingAs($admin)->get(route('admin.members.index'))
            ->assertOk()
            ->assertSee('Inactive Member');
    }

    public function test_content_and_video_routes_do_not_crash_when_youtube_is_disconnected(): void
    {
        Storage::fake('local');
        $admin = $this->createAdmin();

        $this->actingAs($admin)->post(route('content.store'), [
            'content_type' => 'article',
            'title' => 'Artikel Tanpa YouTube',
            'content' => 'Isi artikel',
        ])->assertRedirect(route('content.create', ['type' => 'article']));

        $this->actingAs($admin)->post(route('videos.store'), [
            'video_source' => 'link',
            'title' => 'Link Video',
            'visibility' => 'public',
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
        ])->assertRedirect(route('videos.index'));

        $fakeVideo = UploadedFile::fake()->create('demo.mp4', 100, 'video/mp4');
        $this->actingAs($admin)->post(route('videos.store'), [
            'video_source' => 'upload',
            'title' => 'Upload Tanpa OAuth',
            'visibility' => 'unlisted',
            'video' => $fakeVideo,
        ])->assertSessionHasErrors('video');
    }
}
