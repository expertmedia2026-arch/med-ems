<x-app-layout>
    <x-slot name="header">Department Services &amp; Charges</x-slot>

    @if (session('success'))<div class="mb-5 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('success') }}</div>@endif

    <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h2 class="text-xl font-semibold text-slate-900">Department services and charges</h2>
            <p class="mt-1 text-sm text-slate-600">Define services offered by each department and the price staff should use.</p>
        </div>
        <a href="{{ route('department-services.create') }}" class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">Add service or charge</a>
    </div>

    <div class="overflow-x-auto rounded-xl border bg-white shadow-sm">
        <table class="min-w-full divide-y divide-slate-200 text-sm">
            <thead class="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                <tr><th class="px-4 py-3">Department</th><th class="px-4 py-3">Service / charge</th><th class="px-4 py-3">Category</th><th class="px-4 py-3">Price</th><th class="px-4 py-3">Status</th><th class="px-4 py-3"></th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($departmentServices as $service)
                    <tr>
                        <td class="px-4 py-3">{{ $service->department->name }}</td>
                        <td class="px-4 py-3"><span class="font-medium">{{ $service->name }}</span>@if ($service->description)<span class="mt-1 block text-xs text-slate-500">{{ $service->description }}</span>@endif</td>
                        <td class="px-4 py-3">{{ str($service->category)->headline() }}</td>
                        <td class="px-4 py-3 font-medium">₦{{ number_format((float) $service->price, 2) }}</td>
                        <td class="px-4 py-3"><x-badge :color="$service->is_active ? 'green' : 'slate'">{{ $service->is_active ? 'Active' : 'Inactive' }}</x-badge></td>
                        <td class="px-4 py-3 text-right"><a href="{{ route('department-services.edit', $service) }}" class="font-medium text-teal-700 hover:underline">Edit</a></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-12 text-center text-slate-500">No department services or charges have been added yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $departmentServices->links() }}</div>
</x-app-layout>
