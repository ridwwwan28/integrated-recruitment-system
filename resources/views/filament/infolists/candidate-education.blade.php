@php
    $record = $getRecord();
    $educations = $record && $record->candidate ? $record->candidate->educations : collect();
@endphp

@if ($educations->isEmpty())
    <p class="text-sm text-gray-400 italic">Belum ada riwayat pendidikan.</p>
@else
    <ul class="list-disc list-inside space-y-1 text-sm text-gray-700 dark:text-gray-300">
        @foreach ($educations as $edu)
            <li>
                <strong>{{ $edu->degree }}</strong>{{ $edu->major ? " ({$edu->major})" : '' }}
                &mdash; {{ $edu->institution }}
            </li>
        @endforeach
    </ul>
@endif
