<x-app-layout>
    <x-slot name="header">Patient sync status</x-slot>

    <div class="space-y-7">
        <div>
            <p class="text-xs font-bold uppercase tracking-wide text-teal-700">Offline server</p>
            <h1 class="mt-2 text-2xl font-bold tracking-tight">Patient sync status</h1>
            <p class="mt-1 text-sm text-slate-600">Patient changes wait here until the internet connection is available and the sender receives confirmation.</p>
        </div>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            @foreach ([['Pending', 'pending', 'text-slate-900'], ['Failed', 'failed', 'text-red-700'], ['Sending', 'processing', 'text-amber-700'], ['Sent', 'sent', 'text-green-700']] as [$label, $key, $color])
                <article class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <p class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $label }}</p>
                    <p class="mt-2 text-2xl font-bold {{ $color }}">{{ number_format($counts[$key]) }}</p>
                </article>
            @endforeach
        </div>

        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="border-b border-slate-200 px-5 py-4">
                <h2 class="font-bold">Items needing attention</h2>
                <p class="mt-1 text-sm text-slate-500">Failed items retry automatically. They remain listed here until the central server acknowledges them.</p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-[760px] text-left text-sm">
                    <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="px-5 py-3">Patient ID</th>
                            <th class="px-5 py-3">Status</th>
                            <th class="px-5 py-3">Attempts</th>
                            <th class="px-5 py-3">Next retry</th>
                            <th class="px-5 py-3">Last error</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($items as $item)
                            <tr>
                                <td class="px-5 py-4 font-mono text-xs">{{ $item->patient_id }}</td>
                                <td class="px-5 py-4"><span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold">{{ ucfirst($item->status) }}</span></td>
                                <td class="px-5 py-4">{{ $item->attempts }}</td>
                                <td class="px-5 py-4">{{ $item->next_attempt_at ? \Illuminate\Support\Carbon::parse($item->next_attempt_at)->format('d M Y H:i') : 'When sender runs' }}</td>
                                <td class="max-w-md whitespace-normal px-5 py-4 text-red-700">{{ $item->last_error ?: 'Waiting for the next scheduled attempt.' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-5 py-10 text-center text-slate-500">There are no unsent patient changes.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-app-layout>
