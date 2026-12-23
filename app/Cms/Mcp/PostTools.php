<?php

namespace App\Cms\Mcp;

use App\Cms\Seo\SeoManager;
use App\Cms\Support\HtmlSanitizer;
use App\Models\Category;
use App\Models\McpToken;
use App\Models\Post;
use App\Models\Tag;
use BadMethodCallException;
use DomainException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PostTools
{
    private const SUMMARY = ['id', 'title', 'slug', 'status', 'published_at', 'updated_at'];

    public function __construct(private HtmlSanitizer $sanitizer) {}

    public function definitions(bool $canWrite): array
    {
        $id = ['type' => 'integer', 'minimum' => 1, 'description' => 'Post ID returned by create_post or list_posts.'];
        $fields = [
            'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 190, 'description' => 'Post title or job title.'],
            'excerpt' => ['type' => 'string', 'maxLength' => 1000, 'description' => 'Short summary for listings.'],
            'content' => ['type' => 'string', 'description' => 'Post body as sanitised HTML. Include any application link here.'],
            'category' => [
                'type' => 'string', 'maxLength' => 190,
                'description' => 'Single blog category. When supplied with categories, this name comes first. Used alone, it replaces the list. Send "" alone to clear.',
            ],
            'categories' => [
                'type' => 'array', 'maxItems' => 100,
                'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 190],
                'description' => 'Ordered blog category names. The first is primary (employer for Jobline). Missing names are created. Replaces all categories. Send [] to clear or omit both category fields to keep existing assignments.',
            ],
            'schema_type' => [
                'type' => 'string', 'enum' => [...array_keys(SeoManager::SCHEMA_TYPES), ''],
                'description' => 'SEO schema type. Use JobPosting for Jobline. Send "" to restore the default.',
            ],
            'featured_image' => [
                'type' => 'string', 'maxLength' => 255,
                'description' => 'HTTP or HTTPS image URL or relative CMS media path. Use a company logo for jobs. Send "" to remove.',
            ],
            'tags' => [
                'type' => 'array', 'maxItems' => 20,
                'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'description' => 'Send an array of strings, e.g. ["Country: India", "City: Neyveli"]. Replaces all tags and creates missing ones. Send [] to clear. No commas within tags, 500 characters total including separators. Jobline also uses Work: Hybrid, Type: Full-time, Level: Senior, Salary: 1200000 and plain skill names.',
            ],
            'status' => [
                'type' => 'string', 'enum' => ['draft', 'published'],
                'description' => 'Defaults to draft on creation. Use published to make the post public. The first time a post is published, push subscribers are notified if the site has that switched on.',
            ],
        ];
        $tools = [
            $this->tool('list_posts', 'Find blog posts, newest ID first. Supply before_id from the previous response to continue.', [
                'search' => ['type' => 'string', 'maxLength' => 190, 'description' => 'Search the title, excerpt and body.'],
                'before_id' => ['description' => 'Use the cursor from the previous response to load older posts.'] + $id,
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Posts per page. Defaults to 20.'],
            ]),
            $this->tool('get_post', 'Read the body, excerpt, primary category, ordered categories, schema type, featured image, tags and publication details by ID.', ['id' => $id], ['id']),
            $this->tool('analyze_posts', 'Get lifetime views and post counts by status, or pass an ID for views, reading time and SEO metadata for one post.', ['id' => $id]),
        ];
        if ($canWrite) {
            $tools[] = $this->tool('create_post', 'Create a draft by default. Set status to published to publish it.', $fields, ['title']);
            $tools[] = $this->tool('edit_post', 'Update only the supplied fields of an existing post. Omitted fields keep their values.', ['id' => $id] + $fields, ['id']);
        }

        return $tools;
    }

    private function tool(string $name, string $description, array $properties, array $required = []): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => [
                'type' => 'object', 'properties' => $properties,
                'required' => $required, 'additionalProperties' => false,
            ],
        ];
    }

    public function call(string $name, array $args, McpToken $token): array
    {
        $tools = array_column($this->definitions($token->can_write), null, 'name');
        if (! isset($tools[$name])) {
            throw new BadMethodCallException('Unknown or unavailable tool.');
        }
        $schema = $tools[$name]['inputSchema'];
        // Some MCP clients serialise the array a second time. Keep the native
        // array in tools/list and apply the same validation to both forms.
        foreach (['tags', 'categories'] as $field) {
            if (isset($schema['properties'][$field]) && is_string($args[$field] ?? null)) {
                $args[$field] = $this->parseListText($args[$field], $field, $schema['properties'][$field]['maxItems']);
            }
        }
        $this->validateArguments($schema, $args);

        return match ($name) {
            'list_posts' => $this->listPosts($args),
            'get_post' => $this->details($this->post($args['id'])),
            'analyze_posts' => $this->analyze($args['id'] ?? null),
            'create_post', 'edit_post' => $this->save($args, $token),
        };
    }

    private function validateArguments(array $schema, array $args): void
    {
        foreach ($schema['required'] as $key) {
            if (! array_key_exists($key, $args)) {
                throw new DomainException("Missing field: {$key}.");
            }
        }
        foreach ($args as $key => $value) {
            $rule = $schema['properties'][$key] ?? null;
            if ($rule === null) {
                throw new DomainException("Unknown field: {$key}.");
            }
            if ($rule['type'] === 'integer') {
                $valid = is_int($value) && $value >= $rule['minimum'] && $value <= ($rule['maximum'] ?? PHP_INT_MAX);
            } elseif ($rule['type'] === 'array') {
                $this->validateList($key, $value, $rule);

                continue;
            } else {
                $valid = is_string($value)
                    && mb_strlen(trim($value)) >= ($rule['minLength'] ?? 0)
                    && mb_strlen($value) <= ($rule['maxLength'] ?? PHP_INT_MAX)
                    && (! isset($rule['enum']) || in_array($value, $rule['enum'], true));
            }
            if (! $valid) {
                throw new DomainException("Invalid value for {$key}. Check the tool's input schema.");
            }
        }
    }

    private function parseListText(string $text, string $field, int $maxItems): array
    {
        $text = trim($text);
        if (str_starts_with($text, '[')) {
            $list = json_decode($text, depth: 3);
            if (! is_array($list)) {
                throw new DomainException("Invalid JSON in {$field}. Use an array of strings.");
            }

            return $list;
        }
        if (str_contains($text, '|') && ! Str::startsWith($text, ['{', '"'])) {
            // Keep one extra item so oversized lists fail validation instead of being truncated.
            return array_map('trim', explode('|', $text, $maxItems + 1));
        }

        throw new DomainException("Received {$field} as text. Send a JSON array or separate names with |. Use [] to clear.");
    }

    private function validateList(string $field, mixed $items, array $rule): void
    {
        if (! is_array($items) || ! array_is_list($items)) {
            throw new DomainException("Supply {$field} as a JSON array of strings.");
        }
        if (count($items) > $rule['maxItems']) {
            throw new DomainException("Too many {$field}. Supply at most {$rule['maxItems']}.");
        }
        $maxLength = $rule['items']['maxLength'];
        foreach ($items as $item) {
            if (! is_string($item) || trim($item) === '' || mb_strlen($item) > $maxLength) {
                throw new DomainException("Each entry in {$field} must be a non-empty string up to {$maxLength} characters.");
            }
            if ($field === 'tags' && str_contains($item, ',')) {
                throw new DomainException('Individual tags cannot contain commas.');
            }
        }
        // The post editor loads these names into one comma-separated field.
        if ($field === 'tags' && mb_strlen(implode(', ', $items)) > 500) {
            throw new DomainException('Tags must fit in 500 characters including separators.');
        }
    }

    private function listPosts(array $args): array
    {
        $limit = $args['limit'] ?? 20;
        $posts = Post::query()->search($args['search'] ?? null)
            ->when(isset($args['before_id']), fn ($query) => $query->where('id', '<', $args['before_id']))
            ->orderByDesc('id')->limit($limit + 1)->get(self::SUMMARY);
        $page = $posts->take($limit);

        return ['posts' => $page->values()->toArray(), 'before_id' => $posts->count() > $limit ? $page->last()->id : null];
    }

    private function post(int $id): Post
    {
        return Post::find($id) ?? throw new DomainException('Post not found.');
    }

    private function details(Post $post): array
    {
        return $post->only([...self::SUMMARY, 'excerpt', 'content', 'schema_type', 'featured_image']) + [
            'category' => $post->category?->name,
            'categories' => $post->categories->pluck('name')->all(),
            'tags' => $post->tags->pluck('name')->all(),
        ];
    }

    private function image(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (Str::startsWith($value, ['http://', 'https://']) && filter_var($value, FILTER_VALIDATE_URL)) {
            return $value;
        }
        if (! str_starts_with($value, 'http') && preg_match('~^[\pL\pN._ /-]+$~uD', $value)
            && ! array_intersect(explode('/', $value), ['', '.', '..'])) {
            return $value;
        }

        throw new DomainException('Use an HTTP(S) image URL or a relative media path for featured_image.');
    }

    private function analyze(?int $id): array
    {
        if ($id !== null) {
            return $this->post($id)->only([...self::SUMMARY, 'views', 'reading_minutes', 'meta_title', 'meta_description', 'noindex']);
        }
        $groups = Post::query()->select('status')
            ->selectRaw('COUNT(*) AS posts, SUM(views) AS views')
            ->groupBy('status')->orderBy('status')->get()->map(fn ($group) => [
                'status' => $group->status, 'posts' => (int) $group->posts, 'views' => (int) $group->views,
            ]);

        return ['posts' => $groups->sum('posts'), 'views' => $groups->sum('views'), 'by_status' => $groups->all()];
    }

    private function save(array $args, McpToken $token): array
    {
        $fields = Arr::except($args, 'id');
        if ($fields === []) {
            throw new DomainException('Supply at least one field to edit.');
        }
        if (array_key_exists('content', $fields)) {
            $fields['content'] = $this->sanitizer->clean($fields['content']);
        }
        if (isset($fields['featured_image'])) {
            $fields['featured_image'] = $this->image($fields['featured_image']);
        }
        if (($fields['schema_type'] ?? null) === '') {
            $fields['schema_type'] = null;
        }

        return DB::transaction(function () use ($args, $fields, $token) {
            if (isset($args['id'])) {
                $post = Post::lockForUpdate()->find($args['id']) ?? throw new DomainException('Post not found.');
                $action = 'updated';
            } else {
                $post = new Post(['author_id' => $token->user_id, 'status' => 'draft']);
                $action = 'created';
            }
            if (isset($fields['category']) || isset($fields['categories'])) {
                $names = Arr::pull($fields, 'categories', []);
                $primary = trim(Arr::pull($fields, 'category', ''));
                if ($primary !== '') {
                    array_unshift($names, $primary);
                }
                $ids = [];
                foreach (array_unique(array_map('trim', $names)) as $name) {
                    $ids[] = Category::firstOrCreate(['type' => Category::TYPE_BLOG, 'name' => $name])->id;
                }
                $post->setCategoryIds($ids);
            }
            $tags = Arr::pull($fields, 'tags');
            // Publishing an old scheduled draft should make it visible immediately.
            if (($fields['status'] ?? null) === 'published' && $post->published_at?->isFuture()) {
                $post->published_at = now();
            }
            $post->fill($fields)->save();
            if ($tags !== null) {
                $ids = [];
                foreach (array_unique(array_map('trim', $tags)) as $name) {
                    $ids[] = Tag::firstOrCreate(['name' => $name])->id;
                }
                $post->tags()->sync($ids);
            }
            activity("post.{$action}", "MCP client {$token->name} {$action} the post.", $post, ['mcp_token_id' => $token->id]);

            return $post->only(self::SUMMARY);
        });
    }
}
