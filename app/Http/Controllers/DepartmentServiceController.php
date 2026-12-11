<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveDepartmentServiceRequest;
use App\Models\DepartmentService;
use App\Services\DepartmentServiceCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class DepartmentServiceController extends Controller
{
    public function index(DepartmentServiceCatalog $catalog): View
    {
        return view('department-services.index', ['departmentServices' => $catalog->index()]);
    }

    public function create(DepartmentServiceCatalog $catalog): View
    {
        return view('department-services.create', ['departments' => $catalog->departments()]);
    }

    public function store(SaveDepartmentServiceRequest $request, DepartmentServiceCatalog $catalog): RedirectResponse
    {
        $catalog->create($request->validated());

        return redirect()->route('department-services.index')->with('success', 'Department service or charge added.');
    }

    public function edit(DepartmentService $departmentService, DepartmentServiceCatalog $catalog): View
    {
        return view('department-services.edit', [
            'departmentService' => $departmentService,
            'departments' => $catalog->departments(),
        ]);
    }

    public function update(
        SaveDepartmentServiceRequest $request,
        DepartmentService $departmentService,
        DepartmentServiceCatalog $catalog,
    ): RedirectResponse {
        $catalog->update($departmentService, $request->validated());

        return redirect()->route('department-services.index')->with('success', 'Department service or charge updated.');
    }
}
