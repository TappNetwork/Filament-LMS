@props([
    'step',
])

@php
    $isTextOnly = blank($step->material_type);
    $collapse = $step->shouldCollapseText();
    $textId = 'lms-step-text-'.$step->getKey();
@endphp

@if ($isTextOnly)
    {{-- Text-only step: fi-prose styles markdown output (headings, bold, lists, etc.) --}}
    <x-filament::section class="max-w-3xl mx-auto">
        <div class="fi-prose">
            {!! \Illuminate\Support\Str::markdown($step->text) !!}
        </div>
    </x-filament::section>
@elseif ($collapse)
    <x-filament::section>
        <details class="lms-step-text-disclosure">
            <summary class="lms-step-text-disclosure__summary">Show step text</summary>
            <div id="{{ $textId }}" class="fi-prose lms-step-text-disclosure__body">
                {!! \Illuminate\Support\Str::markdown($step->text) !!}
            </div>
        </details>
    </x-filament::section>
@else
    <x-filament::section>
        <div class="fi-prose">
            {!! \Illuminate\Support\Str::markdown($step->text) !!}
        </div>
    </x-filament::section>
@endif
