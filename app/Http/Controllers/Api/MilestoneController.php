<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Milestone;
use Illuminate\Http\Request;
class MilestoneController extends Controller
{
    // GET /api/admin/milestones  or  GET /api/admin/milestones?project_id=1
    // project_id is now OPTIONAL — the front end calls this bare (no
    // project_id) when "All Projects" is selected in the ticket list's
    // milestone filter dropdown, and expects milestones across every
    // project back (with each row's project_name so the filter can
    // label them, e.g. "test · test11").
    public function index(Request $request)
    {
        $request->validate(['project_id' => ['nullable', 'exists:projects,id']]);

        $query = Milestone::withCount('tickets')->with('project:id,name');

        if ($request->filled('project_id')) {
            $query->where('project_id', $request->integer('project_id'));
        }

        $milestones = $query->orderBy('name')->get()->map(function (Milestone $m) {
            return [
                'id' => $m->id,
                'project_id' => $m->project_id,
                'project_name' => optional($m->project)->name,
                'name' => $m->name,
                'description' => $m->description,
                'tickets_count' => $m->tickets_count,
            ];
        });

        return response()->json($milestones);
    }
    // POST /api/admin/milestones
    public function store(Request $request)
    {
        $data = $request->validate([
            'project_id'  => ['required', 'exists:projects,id'],
            'name'        => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);
        $milestone = Milestone::create($data);
        return response()->json($milestone, 201);
    }
    // PUT /api/admin/milestones/{milestone}
    public function update(Request $request, Milestone $milestone)
    {
        $data = $request->validate([
            'name'        => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);
        $milestone->update($data);
        return response()->json($milestone);
    }
    // DELETE /api/admin/milestones/{milestone}
    // Tickets pointing at this milestone fall back to milestone_id = null
    // (nullOnDelete on the FK) — they don't get deleted.
    public function destroy(Milestone $milestone)
    {
        $milestone->delete();
        return response()->json(null, 204);
    }
}