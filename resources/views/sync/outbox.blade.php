<x-app-layout>
    <x-slot name="header">Offline sync status</x-slot>

    <div class="space-y-7">
        <div>
            <p class="text-xs font-bold uppercase tracking-wide text-teal-700">Offline server</p>
            <h1 class="mt-2 text-2xl font-bold tracking-tight">Offline sync status</h1>
            <p class="mt-1 text-sm text-slate-600">Changes wait here until the internet connection is available and the sender receives confirmation.</p>
        </div>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
            @foreach ([['Pending', 'pending', 'text-slate-900'], ['Failed', 'failed', 'text-red-700'], ['Needs review', 'conflict', 'text-red-800'], ['Sending', 'processing', 'text-amber-700'], ['Sent', 'sent', 'text-green-700']] as [$label, $key, $color])
                <article class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <p class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $label }}</p>
                    <p class="mt-2 text-2xl font-bold {{ $color }}">{{ number_format($counts[$key]) }}</p>
                </article>
            @endforeach
        </div>
        <p class="-mt-5 text-xs text-slate-500">Totals combine patient changes and other record changes.</p>

        <section class="rounded-xl border border-slate-200 bg-white px-5 py-4 shadow-sm">
            <h2 class="font-bold">Central updates</h2>
            <p class="mt-1 text-sm text-slate-600">Last applied central change ID: {{ $pullCursor?->last_change_id ?? 0 }}</p>
            @if ($pullCursor?->last_error)
                <p class="mt-2 text-sm text-red-700">Last pull error: {{ $pullCursor->last_error }}</p>
            @endif
        </section>

        <section class="rounded-xl border border-slate-200 bg-white px-5 py-4 shadow-sm">
            <h2 class="font-bold">Other record sync queue</h2>
            <p class="mt-1 text-sm text-slate-600">Pending {{ $recordCounts['pending'] }}, failed {{ $recordCounts['failed'] }}, needs review {{ $recordCounts['conflict'] }}, sending {{ $recordCounts['processing'] }}, sent {{ $recordCounts['sent'] }}.</p>
            <div class="mt-4 overflow-x-auto">
                <table class="min-w-[760px] text-left text-sm">
                    <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr><th class="px-5 py-3">Type</th><th class="px-5 py-3">Record ID</th><th class="px-5 py-3">Status</th><th class="px-5 py-3">Attempts</th><th class="px-5 py-3">Last error</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($recordItems as $item)
                            <tr><td class="px-5 py-4">{{ $item->record_type }}</td><td class="px-5 py-4 font-mono text-xs">{{ $item->record_id }}</td><td class="px-5 py-4">{{ ucfirst($item->status) }}</td><td class="px-5 py-4">{{ $item->attempts }}</td><td class="max-w-md whitespace-normal px-5 py-4 text-red-700">{{ $item->last_error ?: 'Waiting for the next scheduled attempt.' }}</td></tr>
                        @empty
                            <tr><td colspan="5" class="px-5 py-8 text-center text-slate-500">There are no unsent record changes.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="overflow-hidden rounded-xl border border-red-200 bg-white shadow-sm">
            <div class="border-b border-red-100 px-5 py-4">
                <h2 class="font-bold">Outgoing record conflicts needing review</h2>
                <p class="mt-1 text-sm text-slate-500">These local changes were rejected by the central server, usually because its copy changed after the local baseline. They stay in the outbox until the two copies are reconciled.</p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-[760px] text-left text-sm">
                    <thead class="bg-red-50 text-xs uppercase tracking-wide text-slate-500"><tr><th class="px-5 py-3">Record type</th><th class="px-5 py-3">Record ID</th><th class="px-5 py-3">Attempts</th><th class="px-5 py-3">Issue</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($recordQueueConflicts as $item)
                            <tr><td class="px-5 py-4">{{ $item->record_type }}</td><td class="px-5 py-4 font-mono text-xs">{{ $item->record_id }}</td><td class="px-5 py-4">{{ $item->attempts }}</td><td class="max-w-md whitespace-normal px-5 py-4 text-red-700">{{ $item->last_error ?: 'Review both copies before retrying.' }}</td></tr>
                        @empty
                            <tr><td colspan="4" class="px-5 py-8 text-center text-slate-500">There are no outgoing record conflicts needing review.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="overflow-hidden rounded-xl border border-red-200 bg-white shadow-sm">
            <div class="border-b border-red-100 px-5 py-4"><h2 class="font-bold">Central changes rejected on this server</h2><p class="mt-1 text-sm text-slate-500">These are changes pulled from the Mac that conflicted with local edits. They are separate from the outgoing record conflicts above.</p></div>
            <div class="overflow-x-auto"><table class="min-w-[760px] text-left text-sm">
                <thead class="bg-red-50 text-xs uppercase tracking-wide text-slate-500"><tr><th class="px-5 py-3">Change ID</th><th class="px-5 py-3">Type / ID</th><th class="px-5 py-3">Operation</th><th class="px-5 py-3">Issue</th><th class="px-5 py-3">Review</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($recordConflicts as $conflict)
                        <tr><td class="px-5 py-4">{{ $conflict->change_id }}</td><td class="px-5 py-4 font-mono text-xs">{{ $conflict->record_type }}<br>{{ $conflict->record_id }}</td><td class="px-5 py-4">{{ ucfirst($conflict->operation) }}</td><td class="max-w-md whitespace-normal px-5 py-4 text-red-700">{{ $conflict->message }}</td><td class="px-5 py-4"><form method="POST" action="{{ route('sync.conflicts.resolve', $conflict->id) }}">@csrf<button class="rounded-md border border-slate-300 px-3 py-1.5 text-xs font-semibold hover:bg-slate-50">Mark reviewed</button></form></td></tr>
                    @empty
                        <tr><td colspan="5" class="px-5 py-8 text-center text-slate-500">There are no other record changes awaiting review.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
        </section>

        <section class="overflow-hidden rounded-xl border border-red-200 bg-white shadow-sm">
            <div class="border-b border-red-100 px-5 py-4">
                <h2 class="font-bold">Central changes needing review</h2>
                <p class="mt-1 text-sm text-slate-500">These changes were saved as conflicts. Review both records and reconcile them before continuing patient edits.</p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-[760px] text-left text-sm">
                    <thead class="bg-red-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="px-5 py-3">Change ID</th>
                            <th class="px-5 py-3">Patient ID</th>
                            <th class="px-5 py-3">Operation</th>
                            <th class="px-5 py-3">Issue</th>
                            <th class="px-5 py-3">Received</th>
                            <th class="px-5 py-3">Review</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($conflicts as $conflict)
                            <tr>
                                <td class="px-5 py-4 font-mono text-xs">{{ $conflict->change_id }}</td>
                                <td class="px-5 py-4 font-mono text-xs">{{ $conflict->patient_id }}</td>
                                <td class="px-5 py-4">{{ ucfirst($conflict->operation) }}</td>
                                <td class="max-w-md whitespace-normal px-5 py-4 text-red-700">{{ $conflict->message }}</td>
                                <td class="px-5 py-4">{{ \Illuminate\Support\Carbon::parse($conflict->created_at)->format('d M Y H:i') }}</td>
                                <td class="px-5 py-4">
                                    <form method="POST" action="{{ route('sync.conflicts.resolve', $conflict->id) }}">
                                        @csrf
                                        <button class="rounded-md border border-slate-300 px-3 py-1.5 text-xs font-semibold hover:bg-slate-50">Mark reviewed</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-5 py-8 text-center text-slate-500">There are no central changes awaiting review.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="border-b border-slate-200 px-5 py-4">
                <h2 class="font-bold">Patient changes waiting to sync</h2>
                <p class="mt-1 text-sm text-slate-500">This table shows patient outbox items only. Other record changes and their conflicts are listed above.</p>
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
