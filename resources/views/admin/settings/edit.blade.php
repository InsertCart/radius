@extends('admin.layout')
@section('title', 'Settings')
@section('subtitle', $definition['label'] ?? '')

@section('content')
    <div class="grid gap-6 lg:grid-cols-4">
        <nav class="lg:col-span-1">
            <ul class="space-y-1">
                @foreach ($groups as $key => $group)
                    <li>
                        <a href="{{ route('admin.settings.edit', $key) }}"
                           @class([
                               'block rounded-lg px-3 py-2 text-sm transition',
                               'bg-indigo-600 text-white' => $key === $activeGroup,
                               'text-slate-600 hover:bg-white hover:text-slate-900' => $key !== $activeGroup,
                           ])>
                            {{ $group['label'] }}
                        </a>
                    </li>
                @endforeach
            </ul>
        </nav>

        <div class="lg:col-span-3">
            <form method="POST" action="{{ route('admin.settings.update', $activeGroup) }}" x-data="{
                values: @js(collect($definition['fields'])->mapWithKeys(fn ($f, $k) => [$k => old($k, $values[$k] ?? ($f['default'] ?? ''))])->all()),
            }">
                @csrf
                @method('PUT')

                <x-admin.card :title="$definition['label']">
                    @if ($mailStatus && ! $mailStatus['available'])
                        <div class="mb-5 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                            <p class="font-semibold">{{ ucfirst($mailStatus['driver']) }} is not installed on this server.</p>
                            @if ($mailStatus['install_hint'])
                                <p class="mt-1">Run <code class="rounded bg-amber-100 px-1">{{ $mailStatus['install_hint'] }}</code> to enable it. Until then, mail falls back to the log.</p>
                            @endif
                        </div>
                    @endif

                    @if ($mailStatus && $mailStatus['env'])
                        <div class="mb-5 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm">
                            <p class="font-medium text-slate-700">Environment keys for {{ ucfirst($mailStatus['driver']) }}</p>
                            <ul class="mt-2 space-y-1">
                                @foreach ($mailStatus['env'] as $key => $present)
                                    <li class="flex items-center gap-2 text-xs">
                                        <span @class(['h-1.5 w-1.5 rounded-full', 'bg-emerald-500' => $present, 'bg-rose-500' => ! $present])></span>
                                        <code>{{ $key }}</code>
                                        <span class="{{ $present ? 'text-emerald-600' : 'text-rose-600' }}">
                                            {{ $present ? 'set' : 'missing from .env' }}
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="space-y-5">
                        @foreach ($definition['fields'] as $key => $field)
                            @php
                                $type = $field['type'] ?? 'text';
                                $value = $values[$key] ?? ($field['default'] ?? null);
                                $depends = $field['depends'] ?? null;
                            @endphp

                            <div @if ($depends)
                                    x-show="@foreach ($depends as $dk => $dv) values['{{ $dk }}'] === @js($dv) @endforeach"
                                    x-cloak
                                 @endif>
                                @include('admin.settings.field', compact('key', 'field', 'type', 'value'))
                            </div>
                        @endforeach
                    </div>
                </x-admin.card>

                <div class="mt-4 flex justify-end">
                    <button type="submit" class="rounded-lg bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700">
                        Save settings
                    </button>
                </div>
            </form>

            @if ($activeGroup === 'mail')
                <x-admin.card title="Send a test email" description="Confirm your settings work before relying on them" class="mt-6">
                    <form method="POST" action="{{ route('admin.tools.mail.test') }}" class="flex flex-wrap gap-3">
                        @csrf
                        <input type="email" name="email" required value="{{ auth()->user()->email }}"
                               class="flex-1 rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium hover:bg-slate-50">
                            Send test
                        </button>
                    </form>
                </x-admin.card>
            @endif

            @if ($activeGroup === 'search' && $searchStatus)
                @php $usesIndex = $searchStatus['engine'] !== 'database'; @endphp
                <x-admin.card title="Search status"
                              :description="$usesIndex ? 'What the index holds for each kind of content' : 'Database search reads your content directly, so there is nothing to build'"
                              class="mt-6">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th class="py-2 pr-4 font-medium">Content</th>
                                    <th class="py-2 pr-4 font-medium">Searchable</th>
                                    @if ($usesIndex)
                                        <th class="py-2 pr-4 font-medium">Index</th>
                                        <th class="py-2 pr-4 font-medium">Items</th>
                                        <th class="py-2 pr-4 font-medium">Size</th>
                                        <th class="py-2 font-medium">Last change</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($searchStatus['types'] as $row)
                                    <tr>
                                        <td class="py-2 pr-4 font-medium text-slate-700">{{ $row['label'] }}</td>
                                        <td class="py-2 pr-4">
                                            <span class="{{ $row['enabled'] ? 'text-emerald-600' : 'text-slate-400' }}">{{ $row['enabled'] ? 'Yes' : 'No' }}</span>
                                        </td>
                                        @if ($usesIndex)
                                            <td class="py-2 pr-4">
                                                @if ($row['ready'])
                                                    <span class="inline-flex items-center gap-1.5 text-emerald-600"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>Ready</span>
                                                @elseif ($row['enabled'])
                                                    <span class="inline-flex items-center gap-1.5 text-amber-600" title="{{ $row['error'] ?? '' }}"><span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>Not built, using database</span>
                                                @else
                                                    <span class="text-slate-400">Not built</span>
                                                @endif
                                            </td>
                                            <td class="py-2 pr-4 text-slate-600">{{ $row['documents'] ?? '—' }}</td>
                                            <td class="py-2 pr-4 text-slate-600">{{ $row['bytes'] !== null ? \Illuminate\Support\Number::fileSize($row['bytes'], 1) : '—' }}</td>
                                            <td class="py-2 text-slate-600">{{ ($row['updated_at'] ?? null) ? \Illuminate\Support\Carbon::createFromTimestamp($row['updated_at'])->diffForHumans() : '—' }}</td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if ($usesIndex)
                        <form method="POST" action="{{ route('admin.tools.search.rebuild') }}" class="mt-5 flex flex-wrap items-center gap-3">
                            @csrf
                            <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium hover:bg-slate-50">
                                Rebuild index now
                            </button>
                            <p class="text-xs text-slate-500">
                                The index updates itself as you edit. Rebuild after importing content straight into the database, or run
                                <code class="rounded bg-slate-100 px-1">php artisan search:rebuild</code> on the server for very large sites.
                            </p>
                        </form>
                    @endif
                </x-admin.card>
            @endif

            @if ($activeGroup === 'sms')
                <x-admin.card title="Send a test SMS" class="mt-6">
                    <form method="POST" action="{{ route('admin.tools.sms.test') }}" class="flex flex-wrap gap-3">
                        @csrf
                        <input type="text" name="phone" required placeholder="+911234567890"
                               class="flex-1 rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium hover:bg-slate-50">
                            Send test
                        </button>
                    </form>
                </x-admin.card>
            @endif

            @if ($activeGroup === 'firebase' && $pushStatus)
                <x-admin.card title="Service-account file" description="Lets this site send notifications through your Firebase project" class="mt-6">
                    @if ($pushStatus['service_account'])
                        <p class="mb-5 break-words rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                            In use: <strong>{{ $pushStatus['service_account_email'] }}</strong>
                        </p>
                    @endif

                    @if ($pushStatus['custom_path'])
                        <p class="break-words text-sm text-slate-600">
                            Read from <code>{{ $pushStatus['custom_path'] }}</code>, which FIREBASE_CREDENTIALS in .env points at.
                            Remove that line to upload the file here instead.
                        </p>
                    @else
                        <form method="POST" action="{{ route('admin.tools.push.credentials') }}" enctype="multipart/form-data" class="space-y-4">
                            @csrf
                            <x-form.field label="{{ $pushStatus['service_account'] ? 'Replace with another file' : 'JSON file from Firebase' }}" name="service_account"
                                          help="Firebase Console → Project settings → Service accounts → Generate new private key. Upload the file as it is; the name does not matter.">
                                <input type="file" id="service_account" name="service_account" accept=".json,application/json" required
                                       class="block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-indigo-700 hover:file:bg-indigo-100">
                            </x-form.field>
                            <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium hover:bg-slate-50">
                                {{ $pushStatus['service_account'] ? 'Replace file' : 'Upload file' }}
                            </button>
                            <p class="text-xs text-slate-500">
                                This file is a private key. It is stored outside the public folder and never shown again.
                                Save any changes to the settings above before uploading.
                            </p>
                        </form>
                    @endif
                </x-admin.card>

                <x-admin.card title="Send a test notification" description="Goes to every registered device" class="mt-6">
                    <ul class="mb-5 space-y-2 text-sm">
                        @foreach ([
                            [$pushStatus['enabled'], 'Firebase is switched on', 'Tick "Enable Firebase" above and save'],
                            [$pushStatus['client_configured'], 'Web app settings are filled in', 'Fill in the Web API key, Project ID, Messaging sender ID and App ID above'],
                            [$pushStatus['service_account'], 'Service-account file is in place', $pushStatus['custom_path'] ? 'No readable service-account file at '.$pushStatus['custom_path'] : 'Upload the service-account file above'],
                            [$pushStatus['project_matches'], 'Service account belongs to this project', 'The service-account file is from a different Firebase project than the Project ID above'],
                            [request()->isSecure() || in_array(request()->getHost(), ['localhost', '127.0.0.1'], true), 'Site is on HTTPS', 'Browsers only allow notifications on HTTPS'],
                            [$pushStatus['devices'] > 0, $pushStatus['devices'].' registered '.Str::plural('device', $pushStatus['devices']), 'No devices yet. Open the site and choose "Allow" in the notification bar'],
                        ] as [$ok, $good, $bad])
                            <li class="flex items-start gap-2">
                                <span @class(['mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full', 'bg-emerald-500' => $ok, 'bg-rose-500' => ! $ok])></span>
                                <span class="min-w-0 break-words {{ $ok ? 'text-slate-600' : 'text-rose-600' }}">{{ $ok ? $good : $bad }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <form method="POST" action="{{ route('admin.tools.push.test') }}">
                        @csrf
                        <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium hover:bg-slate-50">
                            Send test push
                        </button>
                    </form>
                </x-admin.card>
            @endif
        </div>
    </div>
@endsection
