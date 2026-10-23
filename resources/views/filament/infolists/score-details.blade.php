@php
    $record = $getRecord();
    $details = $record && $record->score ? $record->score->details()->with('criteria')->get() : collect();
@endphp

@if ($details->isEmpty())
    <p class="text-sm text-gray-500 dark:text-gray-400 italic">Belum ada rincian penilaian untuk lamaran ini.</p>
@else
    <div class="space-y-3">
        @foreach ($details as $detail)
            @php
                $criteriaName = $detail->criteria?->criteria ?? 'Kriteria tidak ditemukan';
                $score = $detail->score;
                $maxScore = $detail->max_score;
                $percentage = $maxScore > 0 ? round(($score / $maxScore) * 100) : 0;
                $isRequired = $detail->criteria?->required ?? false;
            @endphp
            <div>
                <div class="flex items-center justify-between text-sm mb-1">
                    <span class="font-medium text-gray-700 dark:text-gray-300">
                        {{ $criteriaName }}
                        @if ($isRequired)
                            <span class="text-xs text-red-500 ml-1">Wajib</span>
                        @endif
                    </span>
                    <span class="font-semibold text-gray-900 dark:text-white">{{ $score }} /
                        {{ $maxScore }}</span>
                </div>
                <div class="w-full rounded-full h-2.5 bg-gray-200 dark:bg-gray-700">
                    <div class="h-2.5 rounded-full transition-all duration-300 {{ $percentage >= 80 ? 'bg-green-500' : ($percentage >= 50 ? 'bg-yellow-400' : 'bg-red-400') }}"
                        style="width: {{ $percentage }}%"></div>
                </div>
            </div>
        @endforeach
    </div>
@endif
