@props(['title' => 'Review the highlighted fields'])

@if ($errors->any())
    <div
        role="alert"
        tabindex="-1"
        x-data
        x-init="$nextTick(() => $el.focus())"
        {{ $attributes->merge(['class' => 'rounded-md border border-danger/30 bg-danger/5 px-4 py-3 text-sm text-danger']) }}
    >
        <p class="font-semibold">{{ $title }}</p>
        <ul class="mt-2 list-disc space-y-1 pl-5">
            @foreach ($errors->all() as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    </div>
@endif
