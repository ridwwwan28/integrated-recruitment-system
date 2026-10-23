@php
    $record = $getRecord();
    $experiences = $record && $record->candidate ? $record->candidate->experiences : collect();
@endphp

@if ($experiences->isEmpty())
    <p class="text-sm text-gray-400 italic">Belum ada riwayat pengalaman kerja.</p>
@else
    <ul class="list-disc list-inside space-y-1 text-sm text-gray-700 dark:text-gray-300">
        @foreach ($experiences as $exp)
            <li>
                {{ $exp->position ?? 'Posisi' }}
                {{ $exp->company ? " pada {$exp->company}" : '' }}
                @if ($exp->start_date || $exp->end_date)
                    <span class="text-xs text-gray-500">({{ $exp->start_date }} -
                        {{ $exp->end_date ?? 'Sekarang' }})</span>
                @endif
            </li>
        @endforeach
    </ul>
@endif
