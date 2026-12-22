<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\McpToken;
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class McpServerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cms.install_lock' => __FILE__]);
        $this->get('/');
        modules()->sync();
        $this->assertFalse(modules()->enabled('mcp'));
        modules()->enable('mcp');
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
    }

    private function issue(string $access): string
    {
        $this->actingAs($this->admin)->post(route('admin.mcp.store'), ['name' => 'Assistant', 'access' => $access])
            ->assertRedirect(route('admin.mcp.index'));
        $secret = session('mcp_secret');
        $this->get(route('admin.mcp.index'))->assertOk()->assertSee($secret);
        $this->get(route('admin.mcp.index'))->assertDontSee($secret);

        return $secret;
    }

    private function rpc(string $method, array $params = [], array $headers = []): TestResponse
    {
        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], $headers);
    }

    private function callTool(string $name, array $args = []): TestResponse
    {
        return $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $args]);
    }

    private function toolData(string $tool, array $args = []): array
    {
        $response = $this->callTool($tool, $args)->assertOk()->assertJsonMissingPath('error')->assertJsonMissingPath('result.isError');

        return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_initialization_discovery_and_access_boundaries(): void
    {
        $secret = $this->issue('read');
        $this->rpc('ping')->assertUnauthorized(); // Admin session alone.
        $this->withToken($secret);
        $this->rpc('initialize', ['protocolVersion' => '2025-06-18'])
            ->assertOk()->assertJsonPath('result.protocolVersion', '2025-06-18');
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);
        $this->getJson('/mcp')->assertStatus(405);
        $this->rpc('ping', [], ['Origin' => 'https://other.example'])->assertForbidden();
        $this->rpc('ping', [], ['MCP-Protocol-Version' => 'unknown'])->assertBadRequest();
        $this->rpc('tools/list')->assertJsonCount(3, 'result.tools')->assertJsonMissing(['name' => 'create_post']);
        $this->callTool('create_post', ['title' => 'Denied'])->assertJsonPath('error.code', -32602);
        $this->assertDatabaseCount('posts', 0);

        modules()->disable('blog');
        $this->rpc('ping')->assertNotFound();
        modules()->enable('mcp');
        $this->delete(route('admin.mcp.destroy', McpToken::sole()))->assertRedirect();
        $this->rpc('ping')->assertUnauthorized();
    }

    public function test_post_lifecycle_and_analysis(): void
    {
        $this->withToken($this->issue('write'));
        $this->rpc('tools/list')->assertJsonCount(5, 'result.tools');
        $post = $this->toolData('create_post', ['title' => 'First article', 'content' => '<p data-private="x">First draft</p>']);
        $id = $post['id'];
        $this->assertSame('draft', $post['status']);
        $this->assertDatabaseHas('posts', ['id' => $id, 'content' => '<p>First draft</p>', 'author_id' => $this->admin->id]);
        $this->callTool('edit_post', ['id' => $id, 'author_id' => 999])->assertJsonPath('result.isError', true);
        $this->callTool('edit_post', ['id' => $id, 'status' => 'invalid'])->assertJsonPath('result.isError', true);
        $this->callTool('edit_post', ['id' => $id])->assertJsonPath('result.isError', true);
        $this->callTool('get_post', ['id' => 9999])->assertJsonPath('result.isError', true);
        $this->toolData('edit_post', ['id' => $id, 'title' => 'Edited article', 'status' => 'published']);
        $edited = $this->toolData('get_post', ['id' => $id]);
        $this->assertSame('Edited article', $edited['title']);
        $this->assertSame('first-article', $edited['slug']);
        $this->assertSame('<p>First draft</p>', $edited['content']);
        $this->assertNotNull($edited['published_at']);
        $this->toolData('create_post', ['title' => 'Second article']);
        $page = $this->toolData('list_posts', ['search' => 'article', 'limit' => 1]);
        $this->assertCount(1, $page['posts']);
        $this->assertSame($id, $this->toolData('list_posts', ['before_id' => $page['before_id']])['posts'][0]['id']);
        Post::whereKey($id)->increment('views', 8);
        $this->assertSame(2, $this->toolData('analyze_posts')['posts']);
        $this->assertSame(8, $this->toolData('analyze_posts')['views']);
        $this->assertSame(8, $this->toolData('analyze_posts', ['id' => $id])['views']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'post.updated', 'user_id' => $this->admin->id]);
        $this->admin->update(['status' => 'suspended']);
        $this->rpc('tools/list')->assertUnauthorized();
    }

    public function test_admin_example_creates_a_job_and_partial_edits_preserve_its_metadata(): void
    {
        $this->withToken($this->issue('write'));
        $page = $this->get(route('admin.mcp.index'))->assertOk()->assertSee('Posting parameters');
        $tools = $this->rpc('tools/list')->assertOk()->json('result.tools');
        foreach ($tools as $tool) {
            $page->assertSee($tool['name']);
            foreach (array_keys($tool['inputSchema']['properties']) as $parameter) {
                $page->assertSee('>'.$parameter.'</code>', false);
            }
        }

        // Use the exact JSON the admin copies, so the example cannot silently drift.
        $this->assertSame(1, preg_match('/<textarea[^>]*x-ref="example"[^>]*>(.*?)<\/textarea>/s', $page->getContent(), $match));
        $example = json_decode(html_entity_decode($match[1]), true, flags: JSON_THROW_ON_ERROR);
        Category::create(['type' => Category::TYPE_SHOP, 'name' => $example['category']]);
        $created = $this->toolData('create_post', $example);
        $id = $created['id'];
        $this->assertSame('draft', $created['status']);
        $this->assertSame(Category::TYPE_BLOG, Post::findOrFail($id)->category->type);
        $this->toolData('edit_post', ['id' => $id, 'status' => 'published']);
        $job = $this->toolData('get_post', ['id' => $id]);
        $this->assertSame('published', $job['status']);
        $this->assertSame('JobPosting', $job['schema_type']);
        $this->assertSame($example['category'], $job['category']);
        $this->assertSame([$example['category'], ...$example['categories']], $job['categories']);
        $this->assertSame($example['featured_image'], $job['featured_image']);
        $this->assertStringContainsString('href="https://example.com/apply"', $job['content']);
        $this->assertEqualsCanonicalizing($example['tags'], $job['tags']);

        $this->toolData('create_post', $example);
        $this->assertDatabaseCount('categories', 2 + count($example['categories']));
        $this->assertDatabaseCount('tags', count($example['tags']));
        $this->toolData('edit_post', [
            'id' => $id, 'tags' => [' Figma ', 'Figma', 'Work: Remote'],
            'featured_image' => 'uploads/logo.png', 'schema_type' => 'BlogPosting', 'category' => 'News',
        ]);
        $edited = $this->toolData('get_post', ['id' => $id]);
        $this->assertEqualsCanonicalizing(['Figma', 'Work: Remote'], $edited['tags']);
        $this->assertSame('uploads/logo.png', $edited['featured_image']);
        $this->assertSame('BlogPosting', $edited['schema_type']);
        $this->assertSame('News', $edited['category']);
        $this->assertSame(['News'], $edited['categories']);
        $this->toolData('edit_post', ['id' => $id, 'category' => '', 'tags' => [], 'featured_image' => '', 'schema_type' => '']);
        $cleared = $this->toolData('get_post', ['id' => $id]);
        $this->assertSame([], $cleared['tags']);
        $this->assertNull($cleared['category']);
        $this->assertSame([], $cleared['categories']);
        $this->assertNull($cleared['schema_type']);
        $this->assertNull($cleared['featured_image']);
    }

    public function test_ordered_categories_can_be_replaced_preserved_and_cleared(): void
    {
        $this->withToken($this->issue('write'));
        $id = $this->toolData('create_post', [
            'title' => 'Apprentice', 'categories' => ['Employer, Inc.', ' Engineering ', 'Engineering', 'Jobs'],
        ])['id'];
        $job = $this->toolData('get_post', ['id' => $id]);
        $this->assertSame('Employer, Inc.', $job['category']);
        $this->assertSame(['Employer, Inc.', 'Engineering', 'Jobs'], $job['categories']);
        foreach (['Jobs | Engineering', '["Engineering","Jobs"]'] as $names) {
            $this->toolData('edit_post', ['id' => $id, 'categories' => $names]);
            $this->toolData('edit_post', ['id' => $id, 'excerpt' => 'Apply now']);
            $job = $this->toolData('get_post', ['id' => $id]);
            $expected = $names[0] === '[' ? ['Engineering', 'Jobs'] : ['Jobs', 'Engineering'];
            $this->assertSame($expected[0], $job['category']);
            $this->assertSame($expected, $job['categories']);
        }
        $this->toolData('edit_post', ['id' => $id, 'categories' => []]);
        $job = $this->toolData('get_post', ['id' => $id]);
        $this->assertNull($job['category']);
        $this->assertSame([], $job['categories']);
        $this->assertSame('draft', $job['status']);
    }

    public function test_tag_lists_survive_clients_that_send_text_on_creation_and_edit(): void
    {
        $this->withToken($this->issue('write'));
        $tools = array_column($this->rpc('tools/list')->assertOk()->json('result.tools'), null, 'name');
        foreach (['create_post', 'edit_post'] as $name) {
            $schema = $tools[$name]['inputSchema']['properties']['tags'];
            $this->assertSame('array', $schema['type']);
            $this->assertSame('string', $schema['items']['type']);
            $this->assertSame(20, $schema['maxItems']);
        }

        $tags = [
            'Country: India', 'City: Neyveli', 'Work: On-site', 'Type: Full-time', 'Level: Entry',
            'Salary: 167688', 'Apprentice', 'Engineering', 'Diploma',
        ];
        $post = $this->toolData('create_post', [
            'title' => 'Apprentice', 'category' => 'NLC India Limited', 'schema_type' => 'JobPosting',
            'tags' => '["Initial tag"]',
        ]);
        $id = $post['id'];
        $this->assertSame(['Initial tag'], $this->toolData('get_post', ['id' => $id])['tags']);
        foreach ([json_encode($tags, JSON_THROW_ON_ERROR), implode(' | ', $tags)] as $input) {
            $this->toolData('edit_post', ['id' => $id, 'tags' => $input]);
            $job = $this->toolData('get_post', ['id' => $id]);
            $this->assertEqualsCanonicalizing($tags, $job['tags']);
            $this->assertSame('draft', $job['status']);
            $this->assertSame('NLC India Limited', $job['category']);
            $this->assertSame('JobPosting', $job['schema_type']);
            $this->toolData('edit_post', ['id' => $id, 'tags' => '[]']);
            $this->assertSame([], $this->toolData('get_post', ['id' => $id])['tags']);
        }
    }

    public function test_invalid_text_tag_lists_leave_existing_tags_and_status_untouched(): void
    {
        $this->withToken($this->issue('write'));
        $post = $this->toolData('create_post', ['title' => 'Apprentice', 'tags' => ['Original']]);
        foreach ([
            '', '["broken | JSON"', '{"0":"Design"}', '[42]', '[["Design"]]', '[""]',
            'Design | | Engineering', '["One, Two"]', '["'.str_repeat('x', 256).'"]',
            json_encode(array_fill(0, 21, 'Tag')), implode('|', array_fill(0, 21, 'Tag')),
            str_repeat('a', 250).' | '.str_repeat('b', 250),
        ] as $input) {
            $this->callTool('edit_post', ['id' => $post['id'], 'tags' => $input, 'status' => 'published'])
                ->assertOk()->assertJsonPath('result.isError', true);
        }
        $unchanged = $this->toolData('get_post', ['id' => $post['id']]);
        $this->assertSame(['Original'], $unchanged['tags']);
        $this->assertSame('draft', $unchanged['status']);
    }

    public function test_invalid_post_metadata_is_rejected_before_writing(): void
    {
        $this->withToken($this->issue('write'));
        foreach ([
            ['schema_type' => 'Unknown'], ['category' => 42], ['category' => str_repeat('x', 191)],
            ['categories' => ['Jobs', ' ']], ['categories' => [1]], ['categories' => [str_repeat('z', 191)]],
            ['featured_image' => 'javascript:alert(1)'], ['featured_image' => '../private/image.png'],
            ['tags' => 'Design'], ['tags' => [42]], ['tags' => [' ']], ['tags' => ['Work: Remote, Type: Contract']],
            ['tags' => array_fill(0, 21, 'Tag')], ['tags' => [str_repeat('x', 250), str_repeat('y', 250)]],
        ] as $invalid) {
            $this->callTool('create_post', $invalid + ['title' => 'Designer', 'category' => 'Employer'])
                ->assertOk()->assertJsonPath('result.isError', true);
        }
        $this->assertDatabaseCount('posts', 0);
        $this->assertDatabaseCount('categories', 0);
        $this->assertDatabaseCount('tags', 0);
    }
}
