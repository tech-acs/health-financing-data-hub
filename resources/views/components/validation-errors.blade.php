@if ($errors->any())
    <div role="alert" {{ $attributes->merge(['class' => 'rounded-md border border-danger/30 bg-danger/5 px-4 py-3 text-sm']) }}>
        <div class="font-semibold text-danger">{{ __('Please review the highlighted details.') }}</div>

        <ul class="mt-3 list-disc space-y-1 pl-5 text-danger">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif
