<?php

namespace App\Http\Controllers\Libraries;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Position;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class DepartmentsController extends Controller
{
    public function index(Request $request): Response
    {
        $pageSize = max(1, min(100, (int) $request->get('per_page', 10)));
        $page = max(1, (int) $request->get('page', 1));
        $search = trim((string) $request->get('search', ''));

        $query = Department::query()
            ->with('updater:id,firstname,lastname,username,avatar')
            ->withCount(['employees', 'positions'])
            ->orderBy('code')
            ->orderBy('name');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        $paginator = $query->paginate($pageSize, ['*'], 'page', $page);

        return Inertia::render('libraries/departments/page', [
            'departments' => $paginator->items(),
            'totalDepartments' => $paginator->total(),
            'pageSize' => $pageSize,
            'currentPage' => $paginator->currentPage(),
            'search' => $search,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique('departments', 'code')],
            'name' => ['required', 'string', 'max:120', Rule::unique('departments', 'name')],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        Department::query()->create($data);

        return redirect()->back()->with('status', 'Department created successfully.');
    }

    public function update(Request $request, Department $department): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique('departments', 'code')->ignore($department->id)],
            'name' => ['required', 'string', 'max:120', Rule::unique('departments', 'name')->ignore($department->id)],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $data['is_active'] = (bool) ($data['is_active'] ?? false);
        $oldName = $department->name;

        DB::transaction(function () use ($department, $data, $oldName) {
            $department->update($data);

            // Keep employees and positions in sync when a department is renamed.
            if ($oldName !== $data['name']) {
                Employee::query()
                    ->withoutGlobalScope('entity')
                    ->where('department', $oldName)
                    ->update(['department' => $data['name']]);

                Position::query()
                    ->where('department', $oldName)
                    ->update(['department' => $data['name']]);
            }
        });

        return redirect()->back()->with('status', 'Department updated successfully.');
    }

    public function destroy(Department $department): RedirectResponse
    {
        if ($department->employees()->exists() || $department->positions()->exists()) {
            return redirect()->back()->with('error', 'Cannot delete a department that is currently assigned to employees or positions.');
        }

        $department->delete();

        return redirect()->back()->with('status', 'Department deleted successfully.');
    }
}
