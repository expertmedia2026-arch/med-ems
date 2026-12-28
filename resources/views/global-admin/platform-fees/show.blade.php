@extends('layouts.global-admin', ['title' => $hospital->name.' platform fees'])

@section('content')
<div class="space-y-7">
    <div>
        <a href="{{ route('global-admin.platform-fees.index') }}" class="text-sm font-semibold text-[#c81020] hover:underline">← All workspace balances</a>
        <p class="mt-5 text-xs font-bold uppercase tracking-[.16em] text-[#c81020]">Platform fee ledger</p>
        <h1 class="mt-2 text-2xl font-bold tracking-tight">{{ $hospital->name }}</h1>
        <p class="mt-1 text-sm text-slate-600">Patient-paid platform charges and remittances recorded by the platform team.</p>
    </div>
    @if (session('success')) <div class="rounded-lg border border-green-200 bg-green-50 p-4 text-green-800">{{ session('success') }}</div> @endif
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
        <article class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-xs font-bold uppercase tracking-wide text-slate-500">Registration platform fees</p><p class="mt-2 text-2xl font-bold">₦{{ number_format($registration_fees, 2) }}</p></article>
        <article class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-xs font-bold uppercase tracking-wide text-slate-500">Monthly platform fees</p><p class="mt-2 text-2xl font-bold">₦{{ number_format($monthly_fees, 2) }}</p></article>
        <article class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-xs font-bold uppercase tracking-wide text-slate-500">Remitted so far</p><p class="mt-2 text-2xl font-bold text-green-700">₦{{ number_format($amount_remitted, 2) }}</p></article>
        <article class="rounded-xl border border-teal-200 bg-teal-50 p-5 shadow-sm"><p class="text-xs font-bold uppercase tracking-wide text-teal-800">Received through Paystack</p><p class="mt-2 text-2xl font-bold text-teal-950">₦{{ number_format($platform_fees_received_online, 2) }}</p></article>
        <article class="rounded-xl border border-amber-200 bg-amber-50 p-5 shadow-sm"><p class="text-xs font-bold uppercase tracking-wide text-amber-800">Outstanding balance</p><p class="mt-2 text-2xl font-bold text-amber-950">₦{{ number_format($outstanding_balance, 2) }}</p></article>
    </div>
    <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
        <h2 class="font-bold">Record a remittance</h2>
        <p class="mt-1 text-sm text-slate-600">Enter the amount received from this workspace. Partial remittances are supported and the old ledger entries remain available below.</p>
        <form method="POST" action="{{ route('global-admin.platform-fees.remittances.store', $hospital) }}" class="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            @csrf
            <label class="text-sm font-semibold">Amount received (₦)<input name="amount" type="number" min="0.01" max="{{ number_format($outstanding_balance, 2, '.', '') }}" step="0.01" value="{{ old('amount') }}" required class="mt-1 block w-full rounded-md border-slate-300 font-normal"><span class="mt-1 block text-xs font-normal text-slate-500">Up to ₦{{ number_format($outstanding_balance, 2) }} outstanding</span>@error('amount')<span class="mt-1 block text-xs font-normal text-red-700">{{ $message }}</span>@enderror</label>
            <label class="text-sm font-semibold">Date received<input name="remitted_at" type="date" value="{{ old('remitted_at', today()->toDateString()) }}" required class="mt-1 block w-full rounded-md border-slate-300 font-normal">@error('remitted_at')<span class="mt-1 block text-xs font-normal text-red-700">{{ $message }}</span>@enderror</label>
            <label class="text-sm font-semibold">Reference (optional)<input name="reference" value="{{ old('reference') }}" maxlength="255" class="mt-1 block w-full rounded-md border-slate-300 font-normal">@error('reference')<span class="mt-1 block text-xs font-normal text-red-700">{{ $message }}</span>@enderror</label>
            <label class="text-sm font-semibold">Note (optional)<input name="note" value="{{ old('note') }}" maxlength="2000" class="mt-1 block w-full rounded-md border-slate-300 font-normal">@error('note')<span class="mt-1 block text-xs font-normal text-red-700">{{ $message }}</span>@enderror</label>
            <div class="sm:col-span-2 xl:col-span-4"><button @disabled($outstanding_balance <= 0) class="rounded-md bg-[#e51d2a] px-4 py-2.5 text-sm font-bold text-white hover:bg-[#c81020] disabled:cursor-not-allowed disabled:opacity-50">Record remittance</button></div>
        </form>
    </section>
    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-200 px-5 py-4"><h2 class="font-bold">Patient-paid platform fees</h2><p class="mt-1 text-sm text-slate-500">Only registration and monthly platform fee items marked paid are included in the workspace balance.</p></div>
        <div class="overflow-x-auto"><table class="min-w-[760px] text-left text-sm"><thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr><th class="px-5 py-3">Paid date</th><th class="px-5 py-3">Patient</th><th class="px-5 py-3">Fee type</th><th class="px-5 py-3">Invoice</th><th class="px-5 py-3">Amount</th></tr></thead><tbody class="divide-y divide-slate-100">
            @forelse ($fee_items as $item)
                <tr><td class="px-5 py-4">{{ $item->payment?->created_at?->format('d M Y') ?? '—' }}</td><td class="px-5 py-4">{{ $item->invoice?->patient?->full_name ?? 'Patient unavailable' }}<span class="block text-xs text-slate-500">{{ $item->invoice?->patient?->hospital_number }}</span></td><td class="px-5 py-4">{{ $item->category === 'platform_registration' ? 'Patient registration' : 'Monthly visit' }}</td><td class="px-5 py-4">{{ $item->invoice?->invoice_number ?? '—' }}</td><td class="px-5 py-4 font-semibold">₦{{ number_format((float) $item->total, 2) }}</td></tr>
            @empty <tr><td colspan="5" class="px-5 py-10 text-center text-slate-500">No patient-paid platform fees recorded yet.</td></tr>@endforelse
        </tbody></table></div>
    </section>
    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-200 px-5 py-4"><h2 class="font-bold">Remittance history</h2><p class="mt-1 text-sm text-slate-500">Each recorded payment reduces the balance without removing earlier history.</p></div>
        <div class="overflow-x-auto"><table class="min-w-[700px] text-left text-sm"><thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr><th class="px-5 py-3">Date received</th><th class="px-5 py-3">Amount</th><th class="px-5 py-3">Reference</th><th class="px-5 py-3">Note</th><th class="px-5 py-3">Recorded by</th></tr></thead><tbody class="divide-y divide-slate-100">
            @forelse ($remittances as $remittance)
                <tr><td class="px-5 py-4">{{ $remittance->remitted_at->format('d M Y') }}</td><td class="px-5 py-4 font-semibold text-green-700">₦{{ number_format((float) $remittance->amount, 2) }}</td><td class="px-5 py-4">{{ $remittance->reference ?: '—' }}</td><td class="max-w-sm whitespace-normal px-5 py-4">{{ $remittance->note ?: '—' }}</td><td class="px-5 py-4">{{ $remittance->recorder?->name ?? 'Platform admin' }}</td></tr>
            @empty <tr><td colspan="5" class="px-5 py-10 text-center text-slate-500">No remittances recorded yet.</td></tr>@endforelse
        </tbody></table></div>
    </section>
</div>
@endsection
