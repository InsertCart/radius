<dl class="divide-y divide-slate-100 border-t border-slate-100">
    @foreach ($schema['properties'] as $field => $rule)
        <div class="grid gap-1 py-3 sm:grid-cols-3 sm:gap-4">
            <dt>
                <code class="font-semibold text-slate-900">{{ $field }}</code>
                <span class="block text-xs text-slate-500">
                    @if ($rule['type'] === 'array')
                        Up to {{ $rule['maxItems'] }} strings, {{ $rule['items']['maxLength'] }} characters each
                    @elseif ($rule['type'] === 'integer')
                        Integer, {{ $rule['minimum'] }}{{ isset($rule['maximum']) ? '–'.$rule['maximum'] : '+' }}
                    @else
                        String{{ isset($rule['maxLength']) ? ', up to '.$rule['maxLength'].' characters' : '' }}
                    @endif
                    @if (($posting ?? false) && $field === 'id')
                        · Edit only, required
                    @elseif (($posting ?? false) && $field === 'title')
                        · Required on create
                    @elseif (in_array($field, $schema['required'], true))
                        · Required
                    @endif
                </span>
            </dt>
            <dd class="min-w-0 sm:col-span-2">
                {{ $rule['description'] }}
                @if (isset($rule['enum']))
                    <div class="mt-2 flex flex-wrap gap-1">
                        @foreach ($rule['enum'] as $option)
                            <code class="rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-700">{{ $option === '' ? '""' : $option }}</code>
                        @endforeach
                    </div>
                @endif
            </dd>
        </div>
    @endforeach
</dl>
