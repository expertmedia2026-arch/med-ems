<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>External Laboratory Referral · {{ $visit->patient->full_name }}</title>
    <style>
        body { color: #0f172a; font: 14px/1.55 Arial, sans-serif; margin: 0; }
        main { margin: 36px auto; max-width: 760px; padding: 32px; }
        header { border-bottom: 2px solid #0f766e; margin-bottom: 28px; padding-bottom: 16px; }
        h1 { font-size: 22px; margin: 0 0 4px; }
        h2 { font-size: 14px; margin: 26px 0 10px; text-transform: uppercase; letter-spacing: .05em; }
        p { margin: 4px 0; }
        .muted { color: #475569; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px 24px; }
        .box { border: 1px solid #cbd5e1; border-radius: 6px; padding: 14px; white-space: pre-line; }
        .signature { display: grid; grid-template-columns: 1fr 1fr; gap: 48px; margin-top: 56px; }
        .line { border-top: 1px solid #64748b; padding-top: 8px; }
        .actions { margin: 0 auto 24px; max-width: 760px; padding: 0 32px; }
        button { background: #0f766e; border: 0; border-radius: 5px; color: white; cursor: pointer; padding: 10px 16px; }
        @media print { main { margin: 0 auto; padding: 18px 0; } .actions { display: none; } }
        @media (max-width: 560px) { main { padding: 20px; } .grid, .signature { grid-template-columns: 1fr; gap: 8px; } }
    </style>
</head>
<body>
    <div class="actions"><button type="button" onclick="window.print()">Print referral</button></div>
    <main>
        <header>
            <p class="muted">{{ auth()->user()->hospital?->name ?? config('app.name') }}</p>
            <h1>External Laboratory Referral</h1>
            <p class="muted">Referral no. EXT-LAB-{{ str_pad((string) $externalLabRequest->id, 6, '0', STR_PAD_LEFT) }}</p>
        </header>

        <section class="grid">
            <p><strong>Patient:</strong> {{ $visit->patient->full_name }}</p>
            <p><strong>Hospital number:</strong> {{ $visit->patient->hospital_number }}</p>
            <p><strong>Age / gender:</strong> {{ $visit->patient->age }} / {{ ucfirst($visit->patient->gender) }}</p>
            <p><strong>Phone:</strong> {{ $visit->patient->phone ?: '—' }}</p>
            <p><strong>Referring clinician:</strong> {{ $externalLabRequest->requester?->name ?? $visit->doctor?->name ?? '—' }}</p>
            <p><strong>Department:</strong> {{ $visit->department?->name ?? '—' }}</p>
            <p><strong>Date:</strong> {{ $externalLabRequest->created_at->format('d M Y') }}</p>
            <p><strong>Receiving facility:</strong> {{ $externalLabRequest->facility_name ?: 'To be selected by patient' }}</p>
        </section>

        <h2>Clinical diagnosis</h2>
        <div class="box">{{ $visit->diagnosis ?: 'Not recorded' }}</div>

        <h2>Investigations requested</h2>
        <div class="box">{{ $externalLabRequest->investigations }}</div>

        @if ($externalLabRequest->clinical_notes)
            <h2>Clinical notes for the receiving facility</h2>
            <div class="box">{{ $externalLabRequest->clinical_notes }}</div>
        @endif

        <div class="signature">
            <p class="line">Referring clinician's signature and stamp</p>
            <p class="line">Date and receiving facility notes</p>
        </div>
    </main>
</body>
</html>
