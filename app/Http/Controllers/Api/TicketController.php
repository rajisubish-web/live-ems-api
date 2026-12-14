<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\TicketAssignedMail;
use App\Mail\TicketReplyMail;
use App\Models\Milestone;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\TicketAttachment;
use App\Models\TicketComment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class TicketController extends Controller
{
    private const STATUSES = [
        'New', 'Accepted', 'Test', 'OnHold',
        'Ready for Rollout', 'Waiting Information', 'Invalid', 'Fixed',
    ];

    private const PRIORITIES = ['Highest', 'High', 'Normal', 'Low', 'Lowest'];

    private const DEPT_ADMIN_TYPE_ID = 4;
    private const EMPLOYEE_TYPE_ID = 5;

    // roles allowed to edit/delete content they didn't create themselves
    // (used by updateComment(), destroyComment() and deleteAttachment() below)
    private const PRIVILEGED_TYPE_IDS = [1, 2, 3]; // Super/Company/Branch Admin


    public function index(Request $request)
    {
        $base = Ticket::query();
        $this->applyCommonFilters($base, $request);
        $this->applyDepartmentScope($base, $request->user());

        $counts = [
            'All'      => (clone $base)->count(),
            'New'      => (clone $base)->where('status', 'New')->count(),
            'Accepted' => (clone $base)->where('status', 'Accepted')->count(),
            'Test'     => (clone $base)->where('status', 'Test')->count(),
            'Fixed'    => (clone $base)->where('status', 'Fixed')->count(),
            'OnHold'   => (clone $base)->where('status', 'OnHold')->count(),
        ];

        if ($request->filled('status')) {
            $base->where('status', $request->string('status'));
        }

        $tickets = $base->with(['project', 'creator', 'assignedUser', 'milestoneRelation'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Ticket $t) => $this->transformListItem($t))
            ->values();

        return response()->json(['tickets' => $tickets, 'counts' => $counts]);
    }

    // POST /api/admin/tickets
    public function store(Request $request)
    {
        $data = $request->validate([
            'project_id'      => ['required', 'exists:projects,id'],
            'heading'         => ['required', 'string', 'max:255'],
            'description'     => ['nullable', 'string'],
            'priority'        => ['nullable', 'in:Highest,High,Normal,Low,Lowest'],
            'permission_type' => ['nullable', 'in:Private,Public'],
            'milestone'       => ['nullable', 'string', 'max:255'],
            // ✅ Milestone is now REQUIRED at creation time (was
            // 'nullable') — every new ticket must belong to a milestone.
            'milestone_id'    => ['required', 'exists:milestones,id'],
            'estimated_time'  => ['nullable', 'string', 'max:50'],
            'assigned_to'     => ['nullable', 'exists:users,id'],
            'responsible_2'   => ['nullable', 'exists:users,id'],
            'due_date'        => ['nullable', 'date'],
            'due_time'        => ['nullable', 'date_format:H:i'],
        ]);

        $authUser = $request->user();


        if ((int) $authUser->user_types_id === self::EMPLOYEE_TYPE_ID && empty($data['assigned_to'])) {
            $data['assigned_to'] = $authUser->id;
        }

        if (!empty($data['assigned_to']) && !$this->canAssignTicketTo($authUser, (int) $data['assigned_to'])) {
            return response()->json([
                'message' => 'You can only assign tickets to employees in your own department.',
            ], 403);
        }


        if (!empty($data['responsible_2']) && !$this->canSetResponsible2($authUser, (int) $data['responsible_2'])) {
            return response()->json([
                'message' => 'Responsible 2 must be a department head in your own department.',
            ], 403);
        }

        $ticket = Ticket::create([
            'project_id'      => $data['project_id'],
            'heading'         => $data['heading'],
            'description'     => $data['description'] ?? null,
            'priority'        => $data['priority'] ?? 'Normal',
            'permission_type' => $data['permission_type'] ?? 'Private',
            'milestone'       => $data['milestone'] ?? null,
            'milestone_id'    => $data['milestone_id'],
            'estimated_time'  => $data['estimated_time'] ?? null,
            'assigned_to'     => $data['assigned_to'] ?? null,
            'responsible_2'   => $data['responsible_2'] ?? null,
            'due_date'        => $data['due_date'] ?? null,
            'due_time'        => $data['due_time'] ?? null,
            'status'          => 'New',
            'created_by'      => $authUser->id,
        ]);

        // mail the assignee, if the ticket was created already assigned
        // to someone. Silently skipped if mail fails so ticket creation
        // never breaks because of an SMTP hiccup.
        if ($ticket->assigned_to) {
            $this->sendAssignedMail($ticket);
        }

        // { id } is enough — the front end immediately calls
        // openTicketModal(created.id) to fetch the full detail.
        return response()->json(['id' => $ticket->code], 201);
    }

    // GET /api/admin/tickets/{ticket}
    public function show(Ticket $ticket)
    {
        return response()->json($this->transformDetail($ticket));
    }

    // PUT /api/admin/tickets/{ticket} — full-field edit. Used by the
    // front end's inline title-edit (heading only) as well as any
    // future "Edit ticket" form.
    public function update(Request $request, Ticket $ticket)
    {
        $authUser = $request->user();
        if (!in_array((int) $authUser->user_types_id, [1, 2, 3, self::DEPT_ADMIN_TYPE_ID], true)) {
            return response()->json(['message' => 'Not authorized to edit this ticket.'], 403);
        }

        $data = $request->validate([
            'project_id'      => ['sometimes', 'exists:projects,id'],
            'heading'         => ['sometimes', 'string', 'max:255'],
            'description'     => ['nullable', 'string'],
            'status'          => ['sometimes', 'in:' . implode(',', self::STATUSES)],
            'priority'        => ['sometimes', 'in:' . implode(',', self::PRIORITIES)],
            'permission_type' => ['sometimes', 'in:Private,Public'],
            'milestone'       => ['nullable', 'string', 'max:255'],
            'milestone_id'    => ['nullable', 'exists:milestones,id'],
            'estimated_time'  => ['nullable', 'string', 'max:50'],
            'assigned_to'     => ['nullable', 'exists:users,id'],
            'responsible_2'   => ['nullable', 'exists:users,id'],
            'due_date'        => ['nullable', 'date'],
            'due_time'        => ['nullable', 'date_format:H:i'],
        ]);

        // same server-side department check as store(); this is the
        // general-purpose "Edit ticket" endpoint, so it needs the same
        // guard even though the current front end doesn't call it for
        // reassignment yet (it uses addComment() instead).
        if (array_key_exists('assigned_to', $data) && !empty($data['assigned_to'])
            && !$this->canAssignTicketTo($request->user(), (int) $data['assigned_to'])) {
            return response()->json([
                'message' => 'You can only assign tickets to employees in your own department.',
            ], 403);
        }

        if (array_key_exists('responsible_2', $data) && !empty($data['responsible_2'])
            && !$this->canSetResponsible2($request->user(), (int) $data['responsible_2'])) {
            return response()->json([
                'message' => 'Responsible 2 must be a department head in your own department.',
            ], 403);
        }

        // mail the assignee on reassignment through this endpoint too,
        // same as addComment()'s reassignment path below.
        $wasAssignedTo = $ticket->assigned_to;

        $ticket->update($data);

        $ticket->refresh();

        if (array_key_exists('assigned_to', $data) && !empty($data['assigned_to'])
            && (int) $data['assigned_to'] !== (int) $wasAssignedTo) {
            $this->sendAssignedMail($ticket->fresh());
        }

        return response()->json($this->transformDetail($ticket));
    }


    public function destroy(Ticket $ticket)
    {
        foreach ($ticket->attachments as $attachment) {
            Storage::disk('public')->delete($attachment->path);
        }

        $ticket->delete(); // cascades to comments/activities/attachments rows
        return response()->json(null, 204);
    }


    public function addComment(Request $request, Ticket $ticket)
    {
        $data = $request->validate([
            'message'          => ['nullable', 'string'],
            'file'             => ['nullable', 'file', 'max:10240'], // 10 MB
            'status'           => ['nullable', 'in:' . implode(',', self::STATUSES)],
            'priority'         => ['nullable', 'in:' . implode(',', self::PRIORITIES)],
            'assigned_to'      => ['nullable', 'exists:users,id'],
            'responsible_2'    => ['nullable', 'exists:users,id'], // NEW
            'milestone_id'     => ['nullable', 'exists:milestones,id'], // NEW
            'total_worked_hrs' => ['nullable', 'numeric', 'min:0'],
        ]);

        $hasMessage = filled($data['message'] ?? null);
        $hasFile = $request->hasFile('file');
        $statusChanged = filled($data['status'] ?? null) && $data['status'] !== $ticket->status;
        $priorityChanged = filled($data['priority'] ?? null) && $data['priority'] !== $ticket->priority;
        $assignChanged = filled($data['assigned_to'] ?? null) && (int) $data['assigned_to'] !== (int) $ticket->assigned_to;
        // NEW
        $responsible2Changed = filled($data['responsible_2'] ?? null) && (int) $data['responsible_2'] !== (int) $ticket->responsible_2;
        // NEW — "Change milestone…" dropdown in the ticket detail modal
        $milestoneChanged = filled($data['milestone_id'] ?? null) && (int) $data['milestone_id'] !== (int) $ticket->milestone_id;
        $hasHours = array_key_exists('total_worked_hrs', $data) && $data['total_worked_hrs'] !== null;

        if (!$hasMessage && !$hasFile && !$statusChanged && !$priorityChanged && !$assignChanged && !$responsible2Changed && !$milestoneChanged && !$hasHours) {
            return response()->json(['message' => 'Add a comment, a file, or change a field first.'], 422);
        }


        if ($assignChanged && !$this->canAssignTicketTo($request->user(), (int) $data['assigned_to'])) {
            return response()->json([
                'message' => 'You can only assign tickets to employees in your own department.',
            ], 403);
        }

        // NEW — same guard as store()/update() for changing Responsible 2
        // through the "Change Responsible 2…" dropdown.
        if ($responsible2Changed && !$this->canSetResponsible2($request->user(), (int) $data['responsible_2'])) {
            return response()->json([
                'message' => 'Responsible 2 must be a department head in your own department.',
            ], 403);
        }

        $comment = DB::transaction(function () use ($request, $ticket, $data, $hasMessage, $hasFile, $statusChanged, $priorityChanged, $assignChanged, $responsible2Changed, $milestoneChanged, $hasHours) {
            $comment = TicketComment::create([
                'ticket_id' => $ticket->id,
                'user_id'   => $request->user()->id,
                'message'   => $hasMessage ? $data['message'] : null,
            ]);

            if ($statusChanged) {
                TicketActivity::create([
                    'ticket_id'         => $ticket->id,
                    'ticket_comment_id' => $comment->id,
                    'field'             => 'status',
                    'label'             => 'Status',
                    'old_value'         => $ticket->status,
                    'new_value'         => $data['status'],
                ]);
                $ticket->status = $data['status'];
            }

            if ($priorityChanged) {
                TicketActivity::create([
                    'ticket_id'         => $ticket->id,
                    'ticket_comment_id' => $comment->id,
                    'field'             => 'priority',
                    'label'             => 'Priority',
                    'old_value'         => $ticket->priority,
                    'new_value'         => $data['priority'],
                ]);
                $ticket->priority = $data['priority'];
            }

            if ($assignChanged) {
                // NOTE: `users` table has no `name` column — the display
                // name lives in `username`. Using ->name here silently
                // returned null, so "Assigned to changed from — to —"
                // showed blank on both sides in the activity log.
                $oldName = optional($ticket->assignedUser)->username;
                $newUser = User::find($data['assigned_to']);
                TicketActivity::create([
                    'ticket_id'         => $ticket->id,
                    'ticket_comment_id' => $comment->id,
                    'field'             => 'assigned_to',
                    'label'             => 'Assigned to',
                    'old_value'         => $oldName,
                    'new_value'         => optional($newUser)->username,
                ]);
                $ticket->assigned_to = $data['assigned_to'];
            }

            // NEW — Responsible 2 change, logged the same way as
            // assigned_to.
            if ($responsible2Changed) {
                $oldName = optional($ticket->responsible2User)->username;
                $newUser = User::find($data['responsible_2']);
                TicketActivity::create([
                    'ticket_id'         => $ticket->id,
                    'ticket_comment_id' => $comment->id,
                    'field'             => 'responsible_2',
                    'label'             => 'Responsible 2',
                    'old_value'         => $oldName,
                    'new_value'         => optional($newUser)->username,
                ]);
                $ticket->responsible_2 = $data['responsible_2'];
            }


            if ($milestoneChanged) {
                $oldMilestone = optional($ticket->milestoneRelation)->name ?? $ticket->milestone;
                $newMilestone = Milestone::find($data['milestone_id']);
                TicketActivity::create([
                    'ticket_id'         => $ticket->id,
                    'ticket_comment_id' => $comment->id,
                    'field'             => 'milestone_id',
                    'label'             => 'Milestone',
                    'old_value'         => $oldMilestone,
                    'new_value'         => optional($newMilestone)->name,
                ]);
                $ticket->milestone_id = $data['milestone_id'];
            }

            if ($hasHours) {
                $old = (float) $ticket->total_worked_hrs;
                $new = $old + (float) $data['total_worked_hrs']; // hours are LOGGED (added), not overwritten
                TicketActivity::create([
                    'ticket_id'         => $ticket->id,
                    'ticket_comment_id' => $comment->id,
                    'field'             => 'total_worked_hrs',
                    'label'             => 'Hours logged',
                    'old_value'         => (string) $old,
                    'new_value'         => (string) $new,
                ]);
                $ticket->total_worked_hrs = $new;
            }

            if ($statusChanged || $priorityChanged || $assignChanged || $responsible2Changed || $milestoneChanged || $hasHours) {
                $ticket->save();
            }

            if ($hasFile) {
                $file = $request->file('file');
                $path = $file->store("tickets/{$ticket->id}", 'public');
                TicketAttachment::create([
                    'ticket_id'         => $ticket->id,
                    'ticket_comment_id' => $comment->id,
                    'uploaded_by'       => $request->user()->id,
                    'original_name'     => $file->getClientOriginalName(),
                    'path'              => $path,
                    'size'              => $file->getSize(),
                ]);
            }

            return $comment;
        });


        if ($assignChanged) {
            $this->sendAssignedMail($ticket->fresh());
        }

        if ($hasMessage || $hasFile) {
            $this->sendReplyMail($ticket->fresh(), $comment, $request->user()->id);
        }

        return response()->json(['id' => $comment->id], 201);
    }


    public function updateComment(Request $request, Ticket $ticket, TicketComment $comment)
    {
        if ((int) $comment->ticket_id !== (int) $ticket->id) {
            abort(404);
        }

        $authUser = $request->user();
        $isOwner = (int) $comment->user_id === (int) $authUser->id;
        $isPrivileged = in_array((int) $authUser->user_types_id, self::PRIVILEGED_TYPE_IDS, true);

        if (!$isOwner && !$isPrivileged) {
            return response()->json(['message' => 'You can only edit your own comments.'], 403);
        }

        $data = $request->validate([
            'message' => ['required', 'string'],
        ]);

        $comment->update(['message' => $data['message']]);

        return response()->json([
            'id'      => $comment->id,
            'message' => $comment->message,
        ]);
    }


    public function destroyComment(Request $request, Ticket $ticket, TicketComment $comment)
    {
        if ((int) $comment->ticket_id !== (int) $ticket->id) {
            abort(404);
        }

        $authUser = $request->user();
        $isPrivileged = in_array((int) $authUser->user_types_id, self::PRIVILEGED_TYPE_IDS, true);

        // Delete is Admin/SuperAdmin-only now (Dept Admins and
        // Employees can never delete a comment, even their own —
        // matches the front end hiding the delete icon for them).
        if (!$isPrivileged) {
            return response()->json(['message' => 'Only an admin can delete comments.'], 403);
        }

        DB::transaction(function () use ($comment) {
            if ($comment->attachment) {
                Storage::disk('public')->delete($comment->attachment->path);
                $comment->attachment->delete();
            }
            $comment->activities()->delete();
            $comment->delete();
        });

        return response()->json(null, 204);
    }


    public function deleteAttachment(Request $request, Ticket $ticket, TicketAttachment $attachment)
    {
        if ((int) $attachment->ticket_id !== (int) $ticket->id) {
            abort(404);
        }

        $authUser = $request->user();
        $isOwner = (int) $attachment->uploaded_by === (int) $authUser->id;
        $isPrivileged = in_array((int) $authUser->user_types_id, self::PRIVILEGED_TYPE_IDS, true);

        if (!$isOwner && !$isPrivileged) {
            return response()->json(['message' => 'You can only delete attachments you uploaded.'], 403);
        }

        Storage::disk('public')->delete($attachment->path);
        $attachment->delete();

        return response()->json(null, 204);
    }


    public function uploadAttachment(Request $request, Ticket $ticket)
    {
        $request->validate(['file' => ['required', 'file', 'max:10240']]);

        $file = $request->file('file');
        $path = $file->store("tickets/{$ticket->id}", 'public');

        $attachment = TicketAttachment::create([
            'ticket_id'     => $ticket->id,
            'uploaded_by'   => $request->user()->id,
            'original_name' => $file->getClientOriginalName(),
            'path'          => $path,
            'size'          => $file->getSize(),
        ]);

        return response()->json([
            'id'   => $attachment->id,
            'name' => $attachment->original_name,
            'url'  => $attachment->url,
            'size' => $attachment->size,
        ], 201);
    }

    // GET /api/my-tickets — tickets assigned to the logged-in employee
    public function myTickets(Request $request)
    {
        $tickets = Ticket::with(['project', 'creator', 'assignedUser', 'milestoneRelation'])
            ->where('assigned_to', $request->user()->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Ticket $t) => $this->transformListItem($t))
            ->values();

        return response()->json(['tickets' => $tickets]);
    }


    public function activityReport(Request $request)
    {
        $request->validate([
            'from_date' => ['required', 'date'],
            'to_date'   => ['required', 'date'],
            'user_id'   => ['nullable', 'exists:users,id'],
        ]);

        $from = $request->date('from_date')->startOfDay();
        $to   = $request->date('to_date')->endOfDay();

        $commentsQuery = TicketComment::query()
            ->with(['user', 'ticket', 'activities'])
            ->whereBetween('created_at', [$from, $to])
            ->whereHas('ticket', function (Builder $q) use ($request) {
                $this->applyDepartmentScope($q, $request->user());
            });

        if ($request->filled('user_id')) {
            $commentsQuery->where('user_id', $request->integer('user_id'));
        }

        $comments = $commentsQuery->orderByDesc('created_at')->get();

        $typeForField = [
            'status'           => 'status',
            'priority'         => 'priority',
            'assigned_to'      => 'assign',
            'responsible_2'    => 'responsible2',
            'milestone_id'     => 'milestone',
            'total_worked_hrs' => 'hours',
        ];

        $rows = collect();

        foreach ($comments as $comment) {
            $ticket = $comment->ticket;
            if (!$ticket) {
                continue;
            }

            $userName = optional($comment->user)->username;
            $time = $comment->created_at->format('d M Y, h:i A');

            if (filled($comment->message)) {
                // decode entities (e.g. &nbsp;) before stripping tags, so a
                // comment that's only whitespace-in-disguise is correctly
                // detected as empty rather than leaving stray "&nbsp;" text.
                $plainMessage = trim(html_entity_decode(strip_tags($comment->message), ENT_QUOTES));
                $hasImage = (bool) preg_match('/<img\b/i', $comment->message);

                if ($plainMessage !== '') {
                    $summary = Str::limit($plainMessage, 160);
                } elseif ($hasImage) {
                    // pasted directly into the rich-text box (not a file
                    // attachment) — strip_tags removes the <img> entirely,
                    // so without this the comment silently disappears from
                    // the report even though the user did post something.
                    $summary = '📷 Sent an image';
                } else {
                    $summary = null;
                }

                $rows->push([
                    'user'         => $userName,
                    'type'         => 'comment',
                    'ticket_id'    => $ticket->code,
                    'ticket_title' => $ticket->heading,
                    'summary'      => $summary,
                    'old_value'    => null,
                    'new_value'    => null,
                    'time'         => $time,
                    'sort'         => $comment->created_at,
                ]);
            }

            if ($comment->attachment) {
                $rows->push([
                    'user'         => $userName,
                    'type'         => 'attachment',
                    'ticket_id'    => $ticket->code,
                    'ticket_title' => $ticket->heading,
                    'summary'      => 'Attached ' . $comment->attachment->original_name,
                    'old_value'    => null,
                    'new_value'    => null,
                    'time'         => $time,
                    'sort'         => $comment->created_at,
                ]);
            }

            foreach ($comment->activities as $activity) {
                $rows->push([
                    'user'         => $userName,
                    'type'         => $typeForField[$activity->field] ?? 'other',
                    'ticket_id'    => $ticket->code,
                    'ticket_title' => $ticket->heading,
                    'summary'      => null,
                    'old_value'    => $activity->old_value,
                    'new_value'    => $activity->new_value,
                    'time'         => $time,
                    'sort'         => $comment->created_at,
                ]);
            }
        }

        $rows = $rows->sortByDesc('sort')->map(function ($r) {
            unset($r['sort']);
            return $r;
        })->values();

        return response()->json(['rows' => $rows]);
    }


    private function resolveDeptIdForDeptAdmin($authUser): ?int
    {
        if (!empty($authUser->department_id)) {
            return (int) $authUser->department_id;
        }

        $deptId = DB::table('department_users')
            ->where('users_id', $authUser->id)
            ->value('department_id');

        return $deptId ? (int) $deptId : null;
    }


    private function canAssignTicketTo($authUser, int $assignedToId): bool
    {
        $typeId = (int) $authUser->user_types_id;

        if ($typeId !== self::DEPT_ADMIN_TYPE_ID && $typeId !== self::EMPLOYEE_TYPE_ID) {
            return true;
        }

        $deptId = $this->resolveDeptIdForDeptAdmin($authUser);
        if (!$deptId) {
            // No resolvable department — fail closed rather than
            // silently allowing a cross-department assignment.
            return false;
        }

        $assignedDeptId = DB::table('users')->where('id', $assignedToId)->value('department_id');

        return (int) $assignedDeptId === $deptId;
    }


    private function canSetResponsible2($authUser, int $responsibleId): bool
    {
        if ((int) $authUser->user_types_id !== self::EMPLOYEE_TYPE_ID) {
            return true;
        }

        $deptId = $this->resolveDeptIdForDeptAdmin($authUser);
        if (!$deptId) {
            return false;
        }

        $candidate = DB::table('users')->where('id', $responsibleId)->first(['user_types_id', 'department_id']);

        return $candidate
            && (int) $candidate->user_types_id === self::DEPT_ADMIN_TYPE_ID
            && (int) $candidate->department_id === $deptId;
    }


    private function applyDepartmentScope(Builder $query, $authUser): void
    {
        // Admin (1/2/3) and Dept Admin (4) see every ticket, company-wide.
        // Only a plain Employee (5) is scoped — to just their OWN
        // assigned tickets, not their whole department's.
        if ((int) $authUser->user_types_id !== self::EMPLOYEE_TYPE_ID) {
            return;
        }

        $query->where('assigned_to', $authUser->id);
    }

    private function applyCommonFilters(Builder $query, Request $request): void
    {
        if ($request->filled('project_id')) {
            $query->where('project_id', $request->integer('project_id'));
        }

        if ($request->filled('priority')) {
            $query->where('priority', $request->string('priority'));
        }

        if ($request->filled('milestone_id')) {
            $query->where('milestone_id', $request->integer('milestone_id'));
        }

        if ($request->filled('assigned_to')) {
            if ($request->string('assigned_to') === 'unassigned') {
                $query->whereNull('assigned_to');
            } else {
                $query->where('assigned_to', $request->integer('assigned_to'));
            }
        }

        // Active/Fixed master toggle. 'active' (the front end's
        // default) excludes Fixed tickets; 'fixed' shows only Fixed
        // tickets. Any other value (missing, 'all', etc.) applies no
        // extra restriction, so this stays backwards compatible with
        // any other caller of this endpoint (e.g. a future report).
        if ($request->filled('view')) {
            // NOTE: $request->string('view') returns a Stringable
            // object, not a plain string — comparing it to 'active'/
            // 'fixed' with === was always false (object !== string),
            // so this filter silently did nothing. Use ->query()/
            // ->input() to get the raw string value instead.
            $view = (string) $request->query('view');
            if ($view === 'active') {
                $query->where('status', '!=', 'Fixed');
            } elseif ($view === 'fixed') {
                $query->where('status', 'Fixed');
            }
        }

        if ($request->filled('search')) {
            $search = $request->string('search');
            $query->where(function (Builder $q) use ($search) {
                // NOTE: `users` table column is `username`, not `name` —
                // searching creator.name here would silently match
                // nothing and just fall back to the heading search.
                $q->where('heading', 'like', "%{$search}%")
                    ->orWhereHas('creator', fn (Builder $q2) => $q2->where('username', 'like', "%{$search}%"));
            });
        }
    }

    // mail the assignee that a ticket was assigned to them. Wrapped in
    // try/catch so a broken mail server never blocks the actual ticket
    // create/reassign/comment flow.
    private function sendAssignedMail(Ticket $ticket): void
    {
        if (!$ticket->assigned_to) {
            return;
        }

        $assignee = $ticket->assignedUser ?? User::find($ticket->assigned_to);

        if (!$assignee || !$assignee->email) {
            return;
        }

        try {
            Mail::to($assignee->email)->send(new TicketAssignedMail($ticket->load('project', 'assignedUser')));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // mail the ticket creator + current assignee about a new reply,
    // skipping whoever just posted it so you don't get mailed your own
    // comment. Sends to up to two distinct addresses.
    private function sendReplyMail(Ticket $ticket, TicketComment $comment, int $commenterId): void
    {
        $recipients = collect([$ticket->creator, $ticket->assignedUser])
            ->filter()
            ->reject(fn (User $u) => (int) $u->id === $commenterId)
            ->unique('id')
            ->pluck('email')
            ->filter()
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        try {
            Mail::to($recipients->all())->send(new TicketReplyMail($ticket->load('project'), $comment->load('user')));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function transformListItem(Ticket $t): array
    {
        return [
            'id'           => $t->code,
            'title'        => $t->heading,
            'reported_by'  => optional($t->creator)->username,
            'project_id'   => $t->project_id,
            'project_name' => optional($t->project)->name,
            'status'       => $t->status,
            'priority'     => $t->priority,
            'assigned_to'  => optional($t->assignedUser)->username,
            'due_date'     => optional($t->due_date)->toDateString(),
            'due_time'     => $t->due_time ? substr($t->due_time, 0, 5) : null,
            // falls back to the legacy free-text `milestone` column when
            // there's no milestone_id — old tickets keep showing fine.
            'milestone'    => optional($t->milestoneRelation)->name ?? $t->milestone,
            'milestone_id' => $t->milestone_id,
        ];
    }

    private function transformDetail(Ticket $t): array
    {
        $t->load([
            'project', 'creator', 'assignedUser', 'responsible2User', 'milestoneRelation',
            'comments.user', 'comments.activities', 'comments.attachment',
            'attachments',
        ]);

        $comments = $t->comments->map(function (TicketComment $c) {
            return [
                'id'      => $c->id, // needed by the front end to edit/delete this comment
                'user'    => optional($c->user)->username,
                'user_id' => $c->user_id, // front end uses this to show/hide the Edit/Delete icons
                'time'    => $c->created_at->format('d M Y, h:i A'),
                'message' => $c->message,
                'activities' => $c->activities->map(fn (TicketActivity $a) => [
                    'label'     => $a->label,
                    'old_value' => $a->old_value,
                    'new_value' => $a->new_value,
                ])->values(),
                'attachment' => $c->attachment ? [
                    'id'   => $c->attachment->id, // needed to delete this attachment
                    'name' => $c->attachment->original_name,
                    'url'  => $c->attachment->url,
                    'size' => $c->attachment->size,
                ] : null,
            ];
        })->values();

        $attachments = $t->attachments->map(fn (TicketAttachment $a) => [
            'id'   => $a->id, // needed to delete this attachment
            'name' => $a->original_name,
            'url'  => $a->url,
            'size' => $a->size,
        ])->values();

        return [
            'id'               => $t->code,
            'title'            => $t->heading,
            // Split on blank lines into paragraphs for the front end's
            // description.map(p => `<p>...`) rendering.
            'description'      => $t->description ? preg_split('/\n\s*\n/', trim($t->description)) : [],
            'created_on'       => $t->created_at->format('d M Y'),
            'reported_by'      => optional($t->creator)->username,
            'status'           => $t->status,
            'priority'         => $t->priority,
            'assigned_to'      => optional($t->assignedUser)->username,
            'assigned_to_id'   => $t->assigned_to,
            'project_id'       => $t->project_id,
            'project_name'     => optional($t->project)->name,
            'milestone'        => optional($t->milestoneRelation)->name ?? $t->milestone,
            'milestone_id'     => $t->milestone_id,
            'permission_type'  => $t->permission_type,
            'due_date'         => optional($t->due_date)->toDateString(),
            'due_time'         => $t->due_time ? substr($t->due_time, 0, 5) : null,
            'estimated_time'   => $t->estimated_time,
            'responsible_2'    => optional($t->responsible2User)->username,
            'responsible_2_id' => $t->responsible_2, // needed by the Responsible 2 dropdown
            'total_worked_hrs' => (string) $t->total_worked_hrs,
            'comments'         => $comments,
            'attachments'      => $attachments,
        ];
    }
}