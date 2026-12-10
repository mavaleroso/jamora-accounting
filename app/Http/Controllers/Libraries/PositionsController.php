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

class PositionsController extends Controller
{
    public function index(Request $request): Response
    {
        $pageSize = max(1, min(100, (int) $request->get('per_page', 10)));
        $page = max(1, (int) $request->get('page', 1));
        $search = trim((string) $request->get('search', ''));

        $query = Position::query()
            ->with('updater:id,firstname,lastname,username,avatar')
            ->withCount('employees')
            ->orderBy('code')
            ->orderBy('name');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('department', 'like', "%{$search}%");
            });
        }

        $paginator = $query->paginate($pageSize, ['*'], 'page', $page);

        $departments = Department::query()->where('is_active', true)->orderBy('name')->pluck('name')->values();

        return Inertia::render('libraries/positions/page', [
            'positions' => $paginator->items(),
            'totalPositions' => $paginator->total(),
            'pageSize' => $pageSize,
            'currentPage' => $paginator->currentPage(),
            'search' => $search,
            'departments' => $departments,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique('positions', 'code')],
            'name' => ['required', 'string', 'max:120', Rule::unique('positions', 'name')],
            'department' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        Position::query()->create($data);

        return redirect()->back()->with('status', 'Position created successfully.');
    }

    public function update(Request $request, Position $position): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique('positions', 'code')->ignore($position->id)],
            'name' => ['required', 'string', 'max:120', Rule::unique('positions', 'name')->ignore($position->id)],
            'department' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $data['is_active'] = (bool) ($data['is_active'] ?? false);
        $oldName = $position->name;

        DB::transaction(function () use ($position, $data, $oldName) {
            $position->update($data);

            // Keep employee records in sync when a position title is renamed in the library.
            if ($oldName !== $data['name']) {
                Employee::query()
                    ->withoutGlobalScope('entity')
                    ->where('position', $oldName)
                    ->update(['position' => $data['name']]);
            }
        });

        return redirect()->back()->with('status', 'Position updated successfully.');
    }

    public function destroy(Position $position): RedirectResponse
    {
        if ($position->employees()->exists()) {
            return redirect()->back()->with('error', 'Cannot delete a position that is currently assigned to employees.');
        }

        $position->delete();

        return redirect()->back()->with('status', 'Position deleted successfully.');
    }
}
