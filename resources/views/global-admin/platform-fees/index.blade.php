@extends('layouts.global-admin', ['title' => 'Platform fees'])

@section('content')
<div class="space-y-7">
    <div>
        <p class="text-xs font-bold uppercase tracking-[.16em] text-[#c81020]">Platform revenue</p>
        <h1 class="mt-2 text-2xl font-bold tracking-tight">Workspace platform fees</h1>
        <p class="mt-1 text-sm text-slate-600">Patient-paid registration and monthly platform fees, hospital remittances, and outstanding balances.</p>
    </div>
    @php
        $totalFees = (float) $workspaces->sum('platform_fees_paid_by_patients');
        $totalRemitted = (float) $workspaces->sum('amount_remitted');
        $totalReceivedOnline = (float) $workspaces->sum('platform_fees_received_online');
        $totalOutstanding = (float) $workspaces->sum('outstanding_balance');
    @endphp
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <article class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-xs font-bold uppercase tracking-wide text-slate-500">Platform fees paid by patients</p><p class="mt-2 text-2xl font-bold">₦{{ number_format($totalFees, 2) }}</p></article>
        <article class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-xs font-bold uppercase tracking-wide text-slate-500">Remitted by workspaces</p><p class="mt-2 text-2xl font-bold text-green-700">₦{{ number_format($totalRemitted, 2) }}</p></article>
        <article class="rounded-xl border border-teal-200 bg-teal-50 p-5"><p class="text-xs font-bold uppercase tracking-wide text-teal-800">Received through Paystack</p><p class="mt-2 text-2xl font-bold text-teal-950">₦{{ number_format($totalReceivedOnline, 2) }}</p></article>
        <article class="rounded-xl border border-amber-200 bg-amber-50 p-5 shadow-sm"><p class="text-xs font-bold uppercase tracking-wide text-amber-800">Outstanding to platform</p><p class="mt-2 text-2xl font-bold text-amber-950">₦{{ number_format($totalOutstanding, 2) }}</p></article>
    </div>
    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-200 px-5 py-4"><h2 class="font-bold">Workspace balances</h2><p class="mt-1 text-sm text-slate-500">Open a workspace to review fee and remittance history or record a payment.</p></div>
        <div class="overflow-x-auto">
            <table class="min-w-[760px] text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr><th class="px-5 py-3">Workspace</th><th class="px-5 py-3">Patient-paid fees</th><th class="px-5 py-3">Paystack split</th><th class="px-5 py-3">Remitted</th><th class="px-5 py-3">Outstanding</th><th class="px-5 py-3"></th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($workspaces as $workspace)
                        <tr>
                            <td class="px-5 py-4"><p class="font-bold">{{ $workspace->name }}</p><p class="mt-1 text-xs text-slate-500">{{ $workspace->slug }}</p></td>
                            <td class="px-5 py-4">₦{{ number_format($workspace->platform_fees_paid_by_patients, 2) }}</td>
                            <td class="px-5 py-4 text-teal-700">₦{{ number_format($workspace->platform_fees_received_online, 2) }}</td>
                            <td class="px-5 py-4 text-green-700">₦{{ number_format($workspace->amount_remitted, 2) }}</td>
                            <td class="px-5 py-4 font-bold {{ $workspace->outstanding_balance > 0 ? 'text-amber-800' : 'text-slate-700' }}">₦{{ number_format($workspace->outstanding_balance, 2) }}</td>
                            <td class="px-5 py-4 text-right"><a href="{{ route('global-admin.platform-fees.show', $workspace) }}" class="font-bold text-[#c81020] hover:underline">View ledger</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-5 py-12 text-center text-slate-500">No workspaces found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
