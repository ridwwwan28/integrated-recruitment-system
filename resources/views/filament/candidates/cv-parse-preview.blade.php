<div class="space-y-6 text-sm">
    {{-- Personal Info --}}
    @php $personal = $data['personal_info'] ?? []; @endphp
    <div>
        <h3 class="font-semibold text-gray-700 dark:text-gray-300 mb-2">Informasi Pribadi</h3>
        <dl class="grid grid-cols-2 gap-x-4 gap-y-1">
            @foreach (['name' => 'Nama', 'email' => 'Email', 'phone' => 'Telepon', 'age' => 'Usia', 'location' => 'Lokasi'] as $key => $label)
                <dt class="text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                <dd class="text-gray-900 dark:text-gray-100">{{ $personal[$key] ?? '-' }}</dd>
            @endforeach
        </dl>
    </div>

    {{-- Educations --}}
    @php $educations = $data['educations'] ?? []; @endphp
    <div>
        <h3 class="font-semibold text-gray-700 dark:text-gray-300 mb-2">
            Pendidikan
            <span class="ml-1 text-xs font-normal text-gray-400">({{ count($educations) }} entri)</span>
        </h3>
        @if (count($educations))
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="border-b border-gray-200 dark:border-gray-700">
                        <th class="pr-4 py-1 text-gray-500 font-medium">Jenjang</th>
                        <th class="pr-4 py-1 text-gray-500 font-medium">Jurusan</th>
                        <th class="py-1 text-gray-500 font-medium">Institusi</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($educations as $edu)
                        <tr class="border-b border-gray-100 dark:border-gray-800">
                            <td class="pr-4 py-1">{{ $edu['degree'] ?? '-' }}</td>
                            <td class="pr-4 py-1">{{ $edu['major'] ?? '-' }}</td>
                            <td class="py-1">{{ $edu['institution'] ?? '-' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <p class="text-gray-400 italic">Tidak ada data pendidikan terdeteksi.</p>
        @endif
    </div>

    {{-- Experiences --}}
    @php $experiences = $data['experiences'] ?? []; @endphp
    <div>
        <h3 class="font-semibold text-gray-700 dark:text-gray-300 mb-2">
            Pengalaman Kerja
            <span class="ml-1 text-xs font-normal text-gray-400">({{ count($experiences) }} entri)</span>
        </h3>
        @if (count($experiences))
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="border-b border-gray-200 dark:border-gray-700">
                        <th class="pr-4 py-1 text-gray-500 font-medium">Posisi</th>
                        <th class="pr-4 py-1 text-gray-500 font-medium">Perusahaan</th>
                        <th class="py-1 text-gray-500 font-medium">Periode</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($experiences as $exp)
                        <tr class="border-b border-gray-100 dark:border-gray-800">
                            <td class="pr-4 py-1">{{ $exp['position'] ?? '-' }}</td>
                            <td class="pr-4 py-1">{{ $exp['company'] ?? '-' }}</td>
                            <td class="py-1">{{ $exp['start_date'] ?? '?' }} – {{ $exp['end_date'] ?? '?' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <p class="text-gray-400 italic">Tidak ada data pengalaman kerja terdeteksi.</p>
        @endif
    </div>

    {{-- Skills --}}
    @php $skills = $data['skills'] ?? []; @endphp
    <div>
        <h3 class="font-semibold text-gray-700 dark:text-gray-300 mb-2">
            Keahlian
            <span class="ml-1 text-xs font-normal text-gray-400">({{ count($skills) }} keahlian)</span>
        </h3>
        @if (count($skills))
            <div class="flex flex-wrap gap-2">
                @foreach ($skills as $skill)
                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-blue-100 dark:bg-blue-900 text-blue-800 dark:text-blue-200 text-xs">
                        {{ is_array($skill) ? ($skill['name'] ?? '') : $skill }}
                        @if (is_array($skill) && !empty($skill['year_experience']))
                            <span class="text-blue-500">&middot; {{ $skill['year_experience'] }}th</span>
                        @endif
                    </span>
                @endforeach
            </div>
        @else
            <p class="text-gray-400 italic">Tidak ada keahlian terdeteksi.</p>
        @endif
    </div>
</div>
