@php
    $input = 'mt-1 block w-full rounded-lg border-slate-300 shadow-sm focus:border-teal-600 focus:ring-teal-600';
    $label = 'block text-sm font-medium text-slate-700';
@endphp

<div class="grid gap-5 md:grid-cols-2">
    <label class="{{ $label }}">Department
        <select name="department_id" required class="{{ $input }}">
            <option value="">Select department</option>
            @foreach ($departments as $department)
                <option value="{{ $department->id }}" @selected(old('department_id', $departmentService?->department_id) == $department->id)>{{ $department->name }}</option>
            @endforeach
        </select>
        @error('department_id')<span class="mt-1 block text-sm text-red-600">{{ $message }}</span>@enderror
    </label>

    <label class="{{ $label }}">Service or charge name
        <input name="name" required maxlength="150" value="{{ old('name', $departmentService?->name) }}" placeholder="e.g. Refraction test or physiotherapy session" class="{{ $input }}">
        @error('name')<span class="mt-1 block text-sm text-red-600">{{ $message }}</span>@enderror
    </label>

    <label class="{{ $label }}">Category
        <select name="category" required class="{{ $input }}">
            @foreach (['consultation' => 'Consultation', 'diagnostic' => 'Diagnostic', 'procedure' => 'Procedure', 'therapy' => 'Therapy', 'supply' => 'Supply', 'other' => 'Other'] as $value => $title)
                <option value="{{ $value }}" @selected(old('category', $departmentService?->category ?? 'other') === $value)>{{ $title }}</option>
            @endforeach
        </select>
        @error('category')<span class="mt-1 block text-sm text-red-600">{{ $message }}</span>@enderror
    </label>

    <label class="{{ $label }}">Price (₦)
        <input name="price" type="number" min="0" max="99999999" step="0.01" required value="{{ old('price', $departmentService?->price) }}" class="{{ $input }}">
        @error('price')<span class="mt-1 block text-sm text-red-600">{{ $message }}</span>@enderror
    </label>

    <label class="{{ $label }} md:col-span-2">Description (optional)
        <textarea name="description" rows="2" maxlength="500" class="{{ $input }}">{{ old('description', $departmentService?->description) }}</textarea>
        @error('description')<span class="mt-1 block text-sm text-red-600">{{ $message }}</span>@enderror
    </label>

    <label class="inline-flex items-center gap-2 text-sm text-slate-700 md:col-span-2">
        <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $departmentService?->is_active ?? true)) class="rounded border-slate-300 text-teal-700 focus:ring-teal-600">
        Available for use
    </label>
</div>
