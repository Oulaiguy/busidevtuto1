@props(['status'])

@php
    $classes = match ($status->color()) {
        'blue' => 'bg-blue-50 text-blue-700 ring-blue-600/20',
        'amber' => 'bg-amber-50 text-amber-800 ring-amber-600/20',
        'green' => 'bg-green-50 text-green-700 ring-green-600/20',
        'slate' => 'bg-slate-100 text-slate-600 ring-slate-500/20',
        default => 'bg-gray-50 text-gray-600 ring-gray-500/20',
    };
@endphp

<span {{ $attributes->merge(['class' => "inline-flex items-center rounded-md px-2 py-1 text-xs font-medium ring-1 ring-inset $classes"]) }}>
    {{ $status->label() }}
</span>
