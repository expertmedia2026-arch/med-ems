<?php

namespace App\Services;

use App\Models\Department;
use App\Models\DepartmentService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

/** Manages department service and charge definitions with tenant-scoped models. */
class DepartmentServiceCatalog
{
    /** Return the department service catalog with department names. */
    public function index(): LengthAwarePaginator
    {
        return DepartmentService::query()->with('department')->orderBy('department_id')->orderBy('name')->paginate(20);
    }

    /** Return departments available in the current hospital. */
    public function departments(): Collection
    {
        return Department::query()->orderBy('name')->get();
    }

    /** Create a service or charge definition for a hospital department. */
    public function create(array $data): DepartmentService
    {
        return DepartmentService::create($data);
    }

    /** Update a service or charge definition and return its persisted state. */
    public function update(DepartmentService $departmentService, array $data): DepartmentService
    {
        $departmentService->update($data);

        return $departmentService->refresh();
    }
}
