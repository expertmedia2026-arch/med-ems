<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Department;
use App\Models\DepartmentInventoryItem;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Maintains department-owned consumables and an auditable movement history.
 */
class DepartmentInventoryService
{
    /**
     * Build the inventory listing for an administrator or department-bound laboratory staff member.
     * Laboratory staff are restricted to their assigned department; administrators may filter by one.
     *
     * @return array{items: LengthAwarePaginator, departments: Collection, selectedDepartmentId: int|null}
     */
    public function indexData(User $user, int|string|null $departmentId = null): array
    {
        abort_if($user->hasRole(Role::Lab) && ! $user->department_id, 403, 'Assign this staff member to a department first.');

        $query = DepartmentInventoryItem::query()->with([
            'department:id,name',
            'movements' => fn ($movements) => $movements->with('recorder:id,name')->latest()->limit(5),
        ])
            ->when($user->hasRole(Role::Lab), fn ($query) => $query->where('department_id', $user->department_id))
            ->when($user->hasRole(Role::Admin) && $departmentId, fn ($query) => $query->where('department_id', $departmentId))
            ->orderBy('department_id')->orderBy('name');

        return [
            'items' => $query->paginate(20)->withQueryString(),
            'departments' => Department::orderBy('name')->get(['id', 'name']),
            'selectedDepartmentId' => $user->hasRole(Role::Lab) ? $user->department_id : $departmentId,
        ];
    }

    /**
     * Create an inventory item and, when nonzero, its opening-balance movement atomically.
     *
     * @param  array<string, mixed>  $data  Validated department, item, unit, threshold, and optional opening quantity.
     */
    public function create(array $data, User $user): DepartmentInventoryItem
    {
        $this->authorizeDepartment($data['department_id'], $user);

        return DB::transaction(function () use ($data, $user) {
            $opening = (float) ($data['opening_quantity'] ?? 0);
            $item = DepartmentInventoryItem::create([
                'department_id' => $data['department_id'],
                'name' => trim($data['name']),
                'category' => $data['category'] ?? null,
                'unit' => trim($data['unit']),
                'quantity_on_hand' => $opening,
                'reorder_level' => $data['reorder_level'],
            ]);

            if ($opening > 0) {
                $item->movements()->create([
                    'recorded_by' => $user->id,
                    'movement_type' => 'opening',
                    'quantity' => $opening,
                    'balance_after' => $opening,
                    'note' => 'Opening stock balance',
                ]);
            }

            return $item;
        });
    }

    /**
     * Apply a restock or usage movement under a row lock and reject a balance below zero.
     *
     * The item balance and audit movement are committed together; admins may act for any
     * department, while laboratory staff may only act in their assigned department.
     *
     * @param  array<string, mixed>  $data  Validated quantity and optional reference/note.
     */
    public function recordMovement(DepartmentInventoryItem $item, array $data, User $user, bool $restock): DepartmentInventoryItem
    {
        $this->authorizeDepartment($item->department_id, $user);

        return DB::transaction(function () use ($item, $data, $user, $restock) {
            $item = DepartmentInventoryItem::query()->lockForUpdate()->findOrFail($item->id);
            $quantity = (float) $data['quantity'];
            $balance = (float) $item->quantity_on_hand + ($restock ? $quantity : -$quantity);
            abort_if($balance < 0, 422, 'There is not enough stock to record this usage.');

            $item->update(['quantity_on_hand' => $balance]);
            $item->movements()->create([
                'recorded_by' => $user->id,
                'movement_type' => $restock ? 'restock' : 'usage',
                'quantity' => $quantity,
                'balance_after' => $balance,
                'reference' => $data['reference'] ?? null,
                'note' => $data['note'] ?? null,
            ]);

            return $item->refresh();
        });
    }

    /** Restrict inventory mutations to administrators or laboratory staff in the item department. */
    private function authorizeDepartment(int|string $departmentId, User $user): void
    {
        abort_unless($user->hasRole(Role::Admin) || ($user->hasRole(Role::Lab) && $user->department_id === $departmentId), 403);
    }
}
