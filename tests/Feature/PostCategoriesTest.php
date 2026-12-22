<?php

namespace Tests\Feature;

use App\Cms\Builder\Blocks\PostsBlock;
use App\Models\Category;
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostCategoriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cms.install_lock' => __FILE__]);
        $this->get('/');
        modules()->sync();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN, 'status' => 'active']));
    }

    public function test_editor_categories_are_visible_in_filters_archives_and_builder(): void
    {
        $first = Category::create(['type' => 'blog', 'name' => 'Employer']);
        $second = Category::create(['type' => 'blog', 'name' => 'Engineering']);
        $shop = Category::create(['type' => 'shop', 'name' => 'Shoes']);
        $this->get(route('admin.posts.create'))->assertOk()->assertSee('Additional categories')
            ->assertSee('name="categories[]"', false)->assertDontSee('Shoes');
        $data = ['title' => 'Apprentice role', 'status' => 'published'];
        $this->post(route('admin.posts.store'), $data + [
            'category_id' => $first->id, 'categories' => [$second->id, $first->id],
        ])->assertSessionHasNoErrors();
        $post = Post::sole();
        $this->assertSame($first->id, $post->category_id);
        $this->assertSame([$first->id, $second->id], $post->categories->modelKeys());
        $this->get(route('admin.posts.edit', $post))->assertOk()->assertSee('value="'.$second->id.'"', false);
        $this->get(route('admin.posts.index', ['category' => $second->id]))
            ->assertOk()->assertSee('Apprentice role')->assertSee('Employer, Engineering');
        foreach ([$first, $second] as $category) {
            $this->get($category->url())->assertOk()->assertSee('Apprentice role');
            $this->assertSame(1, $category->loadCount('posts')->posts_count);
        }
        $this->get($post->url())->assertOk()->assertSee($second->url());
        $block = app(PostsBlock::class)->data(['category' => $second->id]);
        $this->assertSame([$post->id], $block['posts']->modelKeys());

        $url = route('admin.posts.update', $post);
        $this->put($url, $data + ['categories' => [$shop->id]])->assertSessionHasErrors('categories.0');
        $this->put($url, $data + ['category_id' => $shop->id])->assertSessionHasErrors('category_id');
        $this->assertCount(2, $post->refresh()->categories);
        $this->put($url, $data + ['categories' => [$second->id]])->assertSessionHasNoErrors();
        $this->assertSame($second->id, $post->refresh()->category_id);
        $this->assertCount(0, $first->posts);
        $this->put($url, $data + ['category_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($post->refresh()->category_id);
        $this->assertCount(0, $post->categories);
    }

    public function test_legacy_assignments_and_deleting_a_primary_category(): void
    {
        $first = Category::create(['type' => 'blog', 'name' => 'News']);
        $second = Category::create(['type' => 'blog', 'name' => 'Science']);
        $post = Post::create(['title' => 'Story', 'category_id' => $first->id]);
        $this->assertSame([$first->id], $post->categories->modelKeys());
        $post->setCategoryIds([$first->id, $second->id]);
        $post->save();
        $post->delete();
        $first->delete();
        $post->refresh()->restore();
        $this->assertSame($second->id, $post->category_id);
        $this->assertSame([$second->id], $post->categories->modelKeys());
        $second->delete();
        $this->assertNull($post->refresh()->category_id);
    }

    public function test_migration_backfills_active_and_trashed_posts_and_keeps_primary_on_rollback(): void
    {
        $migration = require database_path('migrations/2026_12_22_000001_create_category_post_table.php');
        $migration->down();
        $category = Category::create(['type' => 'blog', 'name' => 'News']);
        foreach (['story' => null, 'trashed' => now()] as $slug => $deleted) {
            DB::table('posts')->insert(['title' => $slug, 'slug' => $slug, 'category_id' => $category->id, 'deleted_at' => $deleted]);
        }
        $migration->up();
        $this->assertDatabaseCount('category_post', 2);
        $this->assertCount(1, $category->posts);
        $migration->down();
        $this->assertSame(2, Post::withTrashed()->where('category_id', $category->id)->count());
        $migration->up();
    }
}
