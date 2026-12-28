<?php

namespace App\Http\Controllers;

use App\Models\Hospital;
use App\Services\PlatformFeeLedgerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PlatformFeeController extends Controller
{
    public function globalIndex(PlatformFeeLedgerService $ledger): View
    {
        return view('global-admin.platform-fees.index', [
            'workspaces' => $ledger->workspaceSummaries(),
        ]);
    }

    public function globalShow(Hospital $hospital, PlatformFeeLedgerService $ledger): View
    {
        return view('global-admin.platform-fees.show', $ledger->workspaceLedger($hospital));
    }

    public function storeRemittance(
        Request $request,
        Hospital $hospital,
        PlatformFeeLedgerService $ledger,
    ): RedirectResponse {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'remitted_at' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $ledger->recordRemittance($hospital, $data, (int) $request->user()->id);

        return redirect()->route('global-admin.platform-fees.show', $hospital)
            ->with('success', 'The remittance was recorded. The workspace balance has been updated.');
    }

    public function hospitalIndex(Request $request, PlatformFeeLedgerService $ledger): View
    {
        $hospital = Hospital::query()->findOrFail($request->user()->hospital_id);

        return view('platform-fees.index', $ledger->workspaceLedger($hospital));
    }
}
