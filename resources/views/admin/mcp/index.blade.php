@extends('admin.layout')
@section('title', 'MCP server')
@section('subtitle', 'Connect an AI client to your blog posts.')

@section('content')
    <div class="max-w-3xl space-y-6">
        <x-admin.card title="Connection">
            <p class="text-sm text-slate-600">Choose Streamable HTTP in your MCP client and enter this endpoint.</p>
            <code class="mt-2 block break-all">{{ route('mcp.server') }}</code>
            <p class="mt-3 text-sm text-slate-600">Set the Authorization header to <code>Bearer YOUR_TOKEN</code>. Use HTTPS for remote connections.</p>
            <p class="mt-3 text-sm font-medium text-indigo-600">
                <a class="hover:underline" href="#post-parameters">Posting parameters</a>
                <span class="mx-2 text-slate-300">·</span>
                <a class="hover:underline" href="#job-example">Job posting example</a>
            </p>
        </x-admin.card>

        @if (session('mcp_secret'))
            <x-admin.card title="Copy your token">
                <label class="block text-sm">Save this token in your client's secret settings. It appears once.
                    <input readonly onclick="this.select()" value="{{ session('mcp_secret') }}"
                           class="mt-2 w-full rounded-lg border px-3 py-2 font-mono text-sm">
                </label>
            </x-admin.card>
        @endif

        <x-admin.card title="Issue a token">
            <form method="POST" action="{{ route('admin.mcp.store') }}" class="space-y-4">
                @csrf
                <label class="block text-sm">Client name
                    <input name="name" value="{{ old('name') }}" maxlength="100" required
                           class="mt-1 block w-full rounded-lg border px-3 py-2">
                </label>
                <label class="block text-sm">Blog access
                    <select name="access" class="mt-1 block w-full rounded-lg border px-3 py-2">
                        <option value="read">Read and analyse all posts, including drafts</option>
                        <option value="write">Read, analyse, create, edit and publish posts</option>
                    </select>
                </label>
                <button class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white">Create token</button>
            </form>
        </x-admin.card>

        <x-admin.card title="Issued tokens">
            <ul class="divide-y divide-slate-100">
                @forelse ($tokens as $token)
                    <li class="flex items-center justify-between gap-3 py-3">
                        <div>
                            <p class="font-medium">{{ $token->name }}</p>
                            <p class="text-xs text-slate-500">{{ $token->can_write ? 'Read and write' : 'Read only' }} · {{ $token->user?->name ?? 'Former account' }}</p>
                        </div>
                        <form method="POST" action="{{ route('admin.mcp.destroy', $token) }}">
                            @csrf
                            @method('DELETE')
                            <button class="text-sm font-semibold text-red-700" aria-label="Revoke token for {{ $token->name }}">Revoke</button>
                        </form>
                    </li>
                @empty
                    <li class="text-sm text-slate-500">No tokens issued.</li>
                @endforelse
            </ul>
        </x-admin.card>

        <x-admin.card id="post-parameters" style="scroll-margin-top: 5rem" title="Posting parameters"
                      description="Both tools require a token with write access. Send the fields as a JSON arguments object.">
            <div class="space-y-3 text-sm text-slate-600">
                <p><code class="font-semibold text-slate-900">create_post</code> requires <code>title</code>.
                    The CMS generates the slug and returns the post ID.</p>
                <p><code class="font-semibold text-slate-900">edit_post</code> requires <code>id</code> and at least one field to change.
                    Omitted fields keep their values. Read the current categories and tags with <code>get_post</code> before replacing them.</p>
                <p>For multiple categories, send <code>"categories": ["Engineering", "Apprenticeships"]</code>.
                    The first name is primary unless you also supply <code>category</code>. Each selected category lists the post.</p>
                <p>For example, publish draft 42 with <code>edit_post</code> using
                    <code class="break-words">{"id": 42, "status": "published"}</code>.</p>
                @include('admin.mcp.parameters', ['schema' => $tools['edit_post']['inputSchema'], 'posting' => true])
            </div>
        </x-admin.card>

        <x-admin.card id="job-example" style="scroll-margin-top: 5rem" title="Job posting example"
                      description="Copy these arguments for create_post. The example creates a draft for review.">
            <div class="space-y-3 text-sm text-slate-600" x-data="{
                label: 'Copy JSON',
                async copyExample() {
                    try {
                        await navigator.clipboard.writeText(this.$refs.example.value)
                        this.label = 'Copied'
                    } catch {
                        this.$refs.example.select()
                        this.label = 'Selected for manual copy'
                    }
                    setTimeout(() => this.label = 'Copy JSON', 2500)
                }
            }">
                <p>Jobline lists published posts with <code>schema_type</code> set to <code>JobPosting</code>.
                    Use the employer as the primary category and list additional categories by name. Put the application link in the HTML content.</p>
                <textarea x-ref="example" aria-label="Job posting JSON" readonly rows="20" spellcheck="false"
                          class="block w-full rounded-lg border border-slate-200 bg-slate-50 p-3 font-mono text-xs leading-5 text-slate-900"
                          onclick="this.select()">{
  "title": "Senior UI/UX Designer",
  "category": "Example Technologies",
  "categories": ["Design", "Full-time jobs"],
  "schema_type": "JobPosting",
  "featured_image": "https://example.com/logo.png",
  "excerpt": "Join our design team in Kochi.",
  "content": "&lt;p&gt;Design mobile products.&lt;/p&gt;&lt;a href=\"https://example.com/apply\"&gt;Apply now&lt;/a&gt;",
  "tags": [
    "Country: India",
    "City: Kochi",
    "Work: Hybrid",
    "Type: Full-time",
    "Level: Senior",
    "Salary: 1200000",
    "Design",
    "Figma"
  ],
  "status": "draft"
}</textarea>
                <button type="button" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white"
                        aria-live="polite" x-text="label"
                        @click="copyExample()">Copy JSON</button>
                <p>Use one tag per field. Enter annual salary as whole digits in the board’s currency without commas or a currency symbol.
                    Use plain tags for skills. Replace the sample URLs before publishing.</p>
                <details class="rounded-lg border border-slate-200 p-3">
                    <summary class="cursor-pointer font-medium text-slate-900">If your MCP client sends tags or categories as text</summary>
                    <p class="mt-2">Prefer the JSON array shown above. Both write tools also accept a JSON array encoded as text
                        or names separated by a vertical bar for both fields. These two examples send the same tags.</p>
                    <pre class="mt-2 overflow-x-auto rounded bg-slate-50 p-3 text-xs"><code>"tags": "[\"Country: India\", \"City: Neyveli\"]"
"tags": "Country: India | City: Neyveli"</code></pre>
                    <p class="mt-2">Include every tag you want to keep. Send only <code>id</code> and <code>tags</code>
                        to <code>edit_post</code> to leave publication status unchanged. Verify with <code>get_post</code>.</p>
                </details>
            </div>
        </x-admin.card>

        <x-admin.card title="Read tools" description="Available with either read or write access, including for drafts.">
            <div class="divide-y divide-slate-100 text-sm text-slate-600">
                @foreach (['list_posts', 'get_post', 'analyze_posts'] as $name)
                    <details class="py-3">
                        <summary class="cursor-pointer font-mono font-semibold text-slate-900">{{ $name }}</summary>
                        <p class="my-3">{{ $tools[$name]['description'] }}</p>
                        @include('admin.mcp.parameters', ['schema' => $tools[$name]['inputSchema']])
                    </details>
                @endforeach
            </div>
        </x-admin.card>
    </div>
@endsection
