<x-app-layout>
    <x-slot name="header">Add Department Service or Charge</x-slot>

    @if ($errors->any())<div class="mb-5 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800"><p class="font-semibold">Please check the fields below.</p><ul class="mt-1 list-disc pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif

    <form method="POST" action="{{ route('department-services.store') }}" class="rounded-xl border bg-white p-5 shadow-sm sm:p-6">
        @csrf
        @include('department-services._form', ['departmentService' => null])
        <div class="mt-6 flex justify-end gap-3 border-t pt-5">
            <a href="{{ route('department-services.index') }}" class="rounded-lg border px-4 py-2 text-sm">Cancel</a>
            <button class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white">Save service or charge</button>
        </div>
    </form>
</x-app-layout>
