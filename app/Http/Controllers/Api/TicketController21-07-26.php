<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\TicketAssignedMail;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\CommentActivity;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class TicketController extends Controller
{
    /**
     * GET /admin/tickets
     * List + status pill counts + filters (status, priority, search).
     *
     * Scoped to the logged-in user's own department (via the ticket's
     * reporter), unless they're a Superadmin — see Ticket::scopeForUser().
     */
    public function index(Request $request)
    {
        $tickets = Ticket::with(['reportedBy', 'assignedTo'])
            ->forUser(Auth::user())
            ->status($request->query('status'))
            ->priority($request->query('priority'))
            ->search($request->query('search'))
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Ticket $t) => $this->transformListItem($t));

        // Pill counts must be scoped the same way as the list, otherwise
        // the numbers on the status pills would leak counts from other
        // departments even though the table below is correctly filtered.
        $baseCounts = Ticket::forUser(Auth::user());

        $counts = [
            'All'                  => (clone $baseCounts)->count(),
            'New'                  => (clone $baseCounts)->status('New')->count(),
            'Accepted'             => (clone $baseCounts)->status('Accepted')->count(),
            'Test'                 => (clone $baseCounts)->status('Test')->count(),
            'OnHold'               => (clone $baseCounts)->status('OnHold')->count(),
            'Ready for Rollout'    => (clone $baseCounts)->status('Ready for Rollout')->count(),
            'Waiting Information'  => (clone $baseCounts)->status('Waiting Information')->count(),
            'Invalid'              => (clone $baseCounts)->status('Invalid')->count(),
            'Fixed'                => (clone $baseCounts)->status('Fixed')->count(),
        ];

        return response()->json(['tickets' => $tickets, 'counts' => $counts]);
    }

    /**
     * GET /my-tickets
     * NEW — self-service endpoint (mirrors MyTaskController's pattern),
     * scoped strictly to tickets currently assigned to the logged-in
     * user. Powers the "Assigned Tickets" tile on the employee dashboard.
     */
    public function myTickets(Request $request)
    {
        $tickets = Ticket::with(['reportedBy', 'assignedTo'])
            ->where('assigned_to', Auth::id())
            ->orderByRaw("FIELD(status, 'New','Accepted','Test','OnHold','Waiting Information') DESC")
            ->orderByDesc('created_at')
            ->get();

        $pendingCount = $tickets->whereNotIn('status', ['Fixed', 'Invalid'])->count();

        return response()->json([
            'status'        => true,
            'rows'          => $tickets->map(fn (Ticket $t) => $this->transformDetail($t))->values(),
            'pending_count' => $pendingCount,
        ]);
    }

    /**
     * POST /admin/tickets
     *
     * No department_id to set here — the ticket's department is implicitly
     * whatever department the reporter (Auth::id()) belongs to. If created
     * with an assignee already set, notify them by email.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'heading'          => 'required|string|max:255',
            'description'      => 'nullable|string',
            'priority'         => 'nullable|in:Highest,High,Normal,Low,Lowest',
            'milestone'        => 'nullable|string|max:255',
            'permission_type'  => 'nullable|in:Private,Public',
            'due_date'         => 'nullable|date',
            'estimated_time'   => 'nullable|string|max:255',
            'assigned_to'      => 'nullable|exists:users,id',
            'responsible_2'    => 'nullable|exists:users,id',
        ]);

        $ticket = Ticket::create($data + [
            'reported_by' => Auth::id(),
            'status'      => 'New',
        ]);

        if (!empty($data['assigned_to'])) {
            $this->notifyAssignee($ticket->fresh(), $data['assigned_to']);
        }

        return response()->json($this->transformDetail($ticket->fresh()), 201);
    }

    /**
     * GET /admin/tickets/{ticket}
     * {ticket} is resolved against ticket_no (e.g. CKMC-8984), see
     * Ticket::getRouteKeyName() — the frontend uses ticket_no as the id.
     *
     * Blocks direct-URL access to a ticket outside the user's own
     * department (Superadmin exempted), even though it's already
     * filtered out of the list.
     */
    public function show(Ticket $ticket)
    {
        $user = Auth::user();
        $ticket->loadMissing('reportedBy');

        if ((int) $user->user_types_id !== 1
            && optional($ticket->reportedBy)->department_id !== $user->department_id) {
            abort(403, 'This ticket belongs to a different department.');
        }

        return response()->json($this->transformDetail($ticket));
    }

    /**
     * PUT/PATCH /admin/tickets/{ticket}
     * If assigned_to changes here, notify the new assignee too.
     */
    public function update(Request $request, Ticket $ticket)
    {
        $data = $request->validate([
            'heading'          => 'sometimes|string|max:255',
            'description'      => 'sometimes|nullable|string',
            'status'           => 'sometimes|in:New,Accepted,Test,OnHold,Ready for Rollout,Waiting Information,Invalid,Fixed',
            'priority'         => 'sometimes|in:Highest,High,Normal,Low,Lowest',
            'milestone'        => 'sometimes|nullable|string|max:255',
            'permission_type'  => 'sometimes|in:Private,Public',
            'due_date'         => 'sometimes|nullable|date',
            'estimated_time'   => 'sometimes|nullable|string|max:255',
            'assigned_to'      => 'sometimes|nullable|exists:users,id',
            'total_worked_hrs' => 'sometimes|numeric|min:0',
            'responsible_2'    => 'sometimes|nullable|exists:users,id',
        ]);

        $assigneeChanged = array_key_exists('assigned_to', $data)
            && $data['assigned_to']
            && (string) $data['assigned_to'] !== (string) $ticket->assigned_to;

        $ticket->update($data);

        if ($assigneeChanged) {
            $this->notifyAssignee($ticket->fresh(), $data['assigned_to']);
        }

        return response()->json($this->transformDetail($ticket->fresh()));
    }

    /**
     * DELETE /admin/tickets/{ticket}
     */
    public function destroy(Ticket $ticket)
    {
        $ticket->delete();
        return response()->json(['message' => 'Ticket deleted']);
    }

    /**
     * POST /admin/tickets/{ticket}/comments
     * Body: message (optional), file (optional upload), status (optional),
     *       assigned_to (optional), total_worked_hrs (optional).
     * At least ONE of these must be present. Any field-change is applied
     * to the ticket AND logged as a comment_activities row, so multiple
     * changes bundled into one submit show up as multiple lines under
     * the SAME timeline entry (matches the Redmine-style UI).
     *
     * If assigned_to changes here (this is the main reassign path used
     * by the ticket detail popup), the new assignee gets an email too.
     */
    public function addComment(Request $request, Ticket $ticket)
    {
        $data = $request->validate([
            'message'           => 'nullable|string',
            'file'              => 'nullable|file|max:10240', // 10MB
            'status'            => 'nullable|in:New,Accepted,Test,OnHold,Ready for Rollout,Waiting Information,Invalid,Fixed',
            'assigned_to'       => 'nullable|exists:users,id',
            'total_worked_hrs'  => 'nullable|numeric|min:0',
        ]);

        if (empty($data['message']) && !$request->hasFile('file')
            && empty($data['status']) && empty($data['assigned_to']) && !isset($data['total_worked_hrs'])) {
            return response()->json(['message' => 'Add a comment, a file, or change a field first.'], 422);
        }

        $newAssigneeId = null;

        $comment = DB::transaction(function () use ($request, $data, $ticket, &$newAssigneeId) {
            $attachmentId = null;
            if ($request->hasFile('file')) {
                $path = $request->file('file')->store("tickets/{$ticket->id}", 'public');
                $attachmentId = Attachment::create([
                    'ticket_id' => $ticket->id,
                    'file'      => $path,
                ])->id;
            }

            $comment = Comment::create([
                'ticket_id'     => $ticket->id,
                'user_id'       => Auth::id(),
                'message'       => $data['message'] ?? '',
                'attachment_id' => $attachmentId,
            ]);

            $fieldMap = [
                'status'           => 'Status',
                'assigned_to'      => 'Assigned to',
                'total_worked_hrs' => 'Total invested hours',
            ];

            foreach ($fieldMap as $field => $label) {
                if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
                    continue;
                }

                $oldRaw = $ticket->{$field};
                $newRaw = $data[$field];

                // Skip no-op changes (e.g. reassigning to the same user,
                // or picking the status the ticket already has).
                if ((string) $oldRaw === (string) $newRaw) {
                    continue;
                }

                CommentActivity::create([
                    'comment_id'  => $comment->id,
                    'field_name'  => $field,
                    'field_label' => $label,
                    'old_value'   => $this->displayValueFor($field, $oldRaw),
                    'new_value'   => $this->displayValueFor($field, $newRaw),
                ]);

                $ticket->{$field} = $newRaw;

                if ($field === 'assigned_to') {
                    $newAssigneeId = $newRaw;
                }
            }

            $ticket->save();

            return $comment;
        });

        if ($newAssigneeId) {
            $this->notifyAssignee($ticket->fresh(), $newAssigneeId);
        }

        return response()->json(
            $this->transformComment($comment->load(['user', 'attachment', 'activities'])),
            201
        );
    }

    /**
     * POST /admin/tickets/{ticket}/attachments
     * Standalone attachment (not tied to a specific comment).
     */
    public function uploadAttachment(Request $request, Ticket $ticket)
    {
        $request->validate(['file' => 'required|file|max:10240']);

        $path = $request->file('file')->store("tickets/{$ticket->id}", 'public');

        $attachment = Attachment::create([
            'ticket_id' => $ticket->id,
            'file'      => $path,
        ]);

        return response()->json([
            'id'  => $attachment->id,
            'url' => $this->attachmentUrl($attachment->file),
            'name'=> basename($attachment->file),
        ], 201);
    }

    /**
     * Sends the "ticket assigned to you" email to the given user id.
     * Silently skips if the user has no email on file — never lets a
     * mail failure break the actual assign/comment request.
     */
    private function notifyAssignee(Ticket $ticket, $userId): void
    {
        $assignee = User::find($userId);
        if (!$assignee || empty($assignee->email)) {
            return;
        }

        try {
            Mail::to($assignee->email)->send(new TicketAssignedMail($ticket));
        } catch (\Throwable $e) {
            // Swallow mail errors (e.g. SMTP down) so ticket assignment
            // itself never fails because of a notification hiccup.
            report($e);
        }
    }

    /**
     * Build the public URL for a stored file.
     *
     * This app does NOT use Laravel's default storage:link symlink layout
     * (which Storage::url() assumes → would produce .../storage/{path}).
     * Files here are actually served straight out of storage/app/public
     * under the app's own subdirectory, e.g.:
     *   https://disagglobal.com/ems/api/storage/app/public/tickets/2/xxx.jpg
     */
    private function attachmentUrl(string $file): string
    {
        return 'https://disagglobal.com/ems/api/storage/app/public/' . ltrim($file, '/');
    }

    /**
     * Renders a raw column value as a human-readable string for the
     * activity log — mainly to turn assigned_to's user id into a
     * username so the frontend line reads "kmcteam → kmcreporter"
     * instead of raw ids.
     */
    private function displayValueFor(string $field, $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($field === 'assigned_to') {
            return optional(User::find($value))->username ?? "User #{$value}";
        }

        return (string) $value;
    }

    // ---------------------------------------------------------------
    // Transformers - keep JSON shape stable for the frontend widget.
    // ---------------------------------------------------------------

    private function transformListItem(Ticket $t): array
    {
        return [
            'id'          => $t->ticket_no,
            'title'       => $t->heading,
            'reported_by' => optional($t->reportedBy)->username,
            'status'      => $t->status,
            'priority'    => $t->priority,
            'assigned_to' => optional($t->assignedTo)->username,
            'milestone'   => $t->milestone,
            'due_date'    => optional($t->due_date)->toDateString(),
        ];
    }

    private function transformDetail(Ticket $t): array
    {
        $t->load(['reportedBy', 'assignedTo', 'responsible2', 'comments.user', 'comments.attachment', 'comments.activities', 'attachments']);

        return [
            'id'                => $t->ticket_no,
            'db_id'             => $t->id,
            'title'             => $t->heading,
            'description'       => $t->description ? preg_split('/\r?\n/', trim($t->description)) : [],
            'reported_by'       => optional($t->reportedBy)->username,
            'status'            => $t->status,
            'priority'          => $t->priority,
            'assigned_to'       => optional($t->assignedTo)->username,
            'assigned_to_id'    => $t->assigned_to, // used by the reassign dropdown to pre-select
            'milestone'         => $t->milestone,
            'permission_type'   => $t->permission_type,
            'due_date'          => optional($t->due_date)->toDateString(),
            'estimated_time'    => $t->estimated_time,
            'total_worked_hrs'  => (float) $t->total_worked_hrs,
            'responsible_2'     => optional($t->responsible2)->username,
            'created_on'        => $t->created_at->format('Y-m-d H:i'),
            'attachments'       => $t->attachments->map(fn ($a) => [
                'id'   => $a->id,
                'name' => basename($a->file),
                'url'  => $this->attachmentUrl($a->file),
            ])->values(),
            'comments'          => $t->comments->map(fn ($c) => $this->transformComment($c))->values(),
        ];
    }

    private function transformComment(Comment $c): array
    {
        return [
            'id'         => $c->id,
            'user'       => optional($c->user)->username,
            'message'    => $c->message,
            'attachment' => $c->attachment ? [
                'id'   => $c->attachment->id,
                'name' => basename($c->attachment->file),
                'url'  => $this->attachmentUrl($c->attachment->file),
            ] : null,
            'time'       => $c->created_at->format('Y-m-d H:i'),
            'activities' => $c->relationLoaded('activities')
                ? $c->activities->map(fn ($a) => [
                    'label'     => $a->field_label,
                    'old_value' => $a->old_value,
                    'new_value' => $a->new_value,
                ])->values()
                : [],
        ];
    }
}