@php
    $record = $getRecord();
    $skills = $record && $record->candidate ? $record->candidate->skills()->with('skill')->get() : collect();
@endphp

@if ($skills->isEmpty())
    <p class="text-sm text-gray-400 italic">Belum ada keahlian yang tercatat.</p>
@else
    <div class="flex flex-wrap gap-1.5">
        @foreach ($skills as $cs)
            <span
                class="inline-flex items-center rounded-md bg-blue-50 px-2 py-1 text-xs font-medium text-blue-700 ring-1 ring-inset ring-blue-700/10 dark:bg-blue-400/10 dark:text-blue-400 dark:ring-blue-400/30">
                {{ $cs->skill?->name ?? 'Skill' }}
                @if ($cs->year_experience)
                    ({{ $cs->year_experience }} thn)
                @endif
            </span>
        @endforeach
    </div>
@endif
