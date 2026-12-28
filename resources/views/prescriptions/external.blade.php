<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Prescription · {{ $prescription->visit->patient->full_name }}</title>
    <style>
        body{font-family:Arial,sans-serif;color:#172033;margin:0;background:#f1f5f9}.sheet{max-width:760px;margin:32px auto;background:#fff;padding:42px;border:1px solid #dbe2ea}.brand{display:flex;gap:18px;align-items:center;border-bottom:2px solid #0f766e;padding-bottom:20px}.brand img{max-width:100px;max-height:80px;object-fit:contain}.brand h1{margin:0;font-size:23px}.muted{color:#64748b;font-size:13px;line-height:1.5}.title{margin:28px 0 18px;font-size:20px}.grid{display:grid;grid-template-columns:1fr 1fr;gap:18px;margin:20px 0}.label{font-size:11px;text-transform:uppercase;color:#64748b;letter-spacing:.06em}.value{font-size:15px;margin-top:5px}.medicine{border:1px solid #cbd5e1;padding:18px;margin:24px 0}.medicine h2{font-size:19px;margin:0 0 14px}.signature{margin-top:65px;border-top:1px solid #64748b;width:260px;padding-top:8px;font-size:13px}.actions{max-width:760px;margin:0 auto 24px;display:flex;justify-content:flex-end}.actions button{background:#0f766e;color:white;border:0;border-radius:6px;padding:10px 16px;cursor:pointer}@media print{body{background:#fff}.sheet{margin:0 auto;border:0;padding:24px;max-width:none}.actions{display:none}}
    </style>
</head>
<body>
    <div class="actions"><button onclick="window.print()">Print prescription</button></div>
    <main class="sheet">
        <header class="brand">
            @if ($settings->logo_url)<img src="{{ $settings->logo_url }}" alt="{{ $settings->name }} logo">@endif
            <div>
                <h1>{{ $settings->name }}</h1>
                <div class="muted">{{ $settings->address }}{{ $settings->phone ? ' · '.$settings->phone : '' }}</div>
                @if ($settings->email || $settings->website)<div class="muted">{{ $settings->email }}{{ $settings->website ? ' · '.$settings->website : '' }}</div>@endif
            </div>
        </header>
        <h2 class="title">Prescription</h2>
        <div class="grid">
            <div><div class="label">Patient</div><div class="value">{{ $prescription->visit->patient->full_name }}</div></div>
            <div><div class="label">Hospital number</div><div class="value">{{ $prescription->visit->patient->hospital_number }}</div></div>
            <div><div class="label">Date</div><div class="value">{{ $prescription->created_at->format('d M Y') }}</div></div>
            <div><div class="label">Prescribing doctor</div><div class="value">{{ $prescription->prescriber->name }}</div></div>
        </div>
        <section class="medicine">
            <h2>{{ $prescription->display_name }}</h2>
            <div class="grid">
                <div><div class="label">Dosage</div><div class="value">{{ $prescription->dosage }}</div></div>
                <div><div class="label">Frequency</div><div class="value">{{ $prescription->frequency }}</div></div>
                <div><div class="label">Duration</div><div class="value">{{ $prescription->duration }}</div></div>
                <div><div class="label">Quantity</div><div class="value">{{ $prescription->quantity }}</div></div>
            </div>
            @if ($prescription->instructions)<div><div class="label">Instructions</div><div class="value">{{ $prescription->instructions }}</div></div>@endif
        </section>
        <div class="signature">{{ $prescription->prescriber->name }}<br><span class="muted">Prescribing doctor</span></div>
        @if ($settings->receipt_footer)<p class="muted" style="margin-top:34px">{{ $settings->receipt_footer }}</p>@endif
    </main>
</body>
</html>
