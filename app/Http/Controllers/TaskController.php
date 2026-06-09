<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Models\Project;
use App\Models\TaskStage;
use App\Models\ProjectMilestone;
use App\Models\User;
use App\Traits\HasPermissionChecks;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TaskController extends Controller
{
    use HasPermissionChecks;
    public function index(Request $request): Response
    {
        $this->authorizePermission('task_view_any');
        
        $user = auth()->user();
        $workspace = $user->currentWorkspace;
        $userWorkspaceRole = $workspace->getMemberRole($user);
        
        $query = Task::with(['project', 'taskStage', 'assignedTo', 'members:id,name,email', 'creator', 'milestone'])
            ->whereHas('project', function($q) use ($user, $userWorkspaceRole) {
                $q->forWorkspace($user->current_workspace_id);
                
                // If not workspace owner, only show tasks from accessible projects
                if ($userWorkspaceRole !== 'owner') {
                    $q->where(function($projectQuery) use ($user) {
                        $projectQuery->whereHas('members', function($memberQuery) use ($user) {
                            $memberQuery->where('user_id', $user->id);
                        })
                        ->orWhereHas('clients', function($clientQuery) use ($user) {
                            $clientQuery->where('user_id', $user->id);
                        })
                        ->orWhere('created_by', $user->id);
                    });
                }
            });
            
        // Filter tasks by assignment for members only
        if ($userWorkspaceRole === 'member') {
            $query->where(function($taskQuery) use ($user) {
                $taskQuery->where('assigned_to', $user->id)
                    ->orWhere('created_by', $user->id);
            });
        }

        if ($request->project_id) {
            $query->forProject($request->project_id);
        }

        if ($request->stage_id) {
            $query->byStage($request->stage_id);
        }

        if ($request->priority) {
            $query->byPriority($request->priority);
        }

        if ($request->assigned_to) {
            $query->where('assigned_to', $request->assigned_to);
        }

        if ($request->search) {
            $query->where('title', 'like', '%' . $request->search . '%');
        }

        // Default to kanban view and get all data without pagination
        $view = $request->get('view', 'kanban');
        
        if ($view === 'kanban') {
            $tasks = $query->get();
        } else {
            $perPage = $request->get('per_page', 20);
            $perPage = in_array($perPage, [20, 50, 100]) ? $perPage : 20;
            $tasks = $query->latest()->paginate($perPage);
        }

        // Apply same access control to projects dropdown as used for task filtering
        $projectsQuery = Project::forWorkspace($user->current_workspace_id)
            ->with(['milestones', 'members.user']);
            
        // If not workspace owner, only show accessible projects
        if ($userWorkspaceRole !== 'owner') {
            $projectsQuery->where(function($q) use ($user) {
                $q->whereHas('members', function($memberQuery) use ($user) {
                    $memberQuery->where('user_id', $user->id);
                })
                ->orWhereHas('clients', function($clientQuery) use ($user) {
                    $clientQuery->where('user_id', $user->id);
                })
                ->orWhere('created_by', $user->id);
            });
        }
        
        $projects = $projectsQuery->get();
        $stages = TaskStage::forWorkspace($user->current_workspace_id)->ordered()->get();
        $members = User::whereHas('workspaces', function($q) use ($workspace) {
            $q->where('workspace_id', $workspace->id)->where('status', 'active');
        })->get();

        return Inertia::render('tasks/Index', [
            'tasks' => $tasks,
            'projects' => $projects,
            'stages' => $stages,
            'members' => $members,
            'filters' => array_merge(
                $request->only(['project_id', 'stage_id', 'priority', 'assigned_to', 'search', 'per_page']),
                ['view' => $view]
            ),
            'project_name' => $request->project_name,
            'userWorkspaceRole' => $userWorkspaceRole,
            'permissions' => [
                'create' => $this->checkPermission('task_create'),
                'update' => $this->checkPermission('task_update'),
                'delete' => $this->checkPermission('task_delete'),
                'duplicate' => $this->checkPermission('task_duplicate'),
                'change_status' => $this->checkPermission('task_change_status'),
                'assign_users' => $this->checkPermission('task_assign_users'),
                'manage_stages' => $this->checkPermission('task_manage_stages'),
                'add_comments' => $this->checkPermission('task_add_comments'),
                'add_attachments' => $this->checkPermission('task_add_attachments'),
                'manage_checklists' => $this->checkPermission('task_manage_checklists'),
            ]
        ]);
    }

    public function show(Task $task)
    {
        $this->authorizePermission('task_view');
        
        $task->load([
            'project.workspace', 'project.members.user', 'taskStage', 'assignedTo', 'creator', 'milestone',
            'comments.user', 'checklists.assignedTo', 'checklists.creator', 'attachments.mediaItem'
        ]);
        
        // Ensure MediaItem appended attributes are loaded
        $task->attachments->load('mediaItem');
        $task->attachments->each(function($attachment) {
            if ($attachment->mediaItem) {
                // Force load the media to ensure appended attributes work
                $attachment->mediaItem->getFirstMedia('images');
            }
        });

        $currentUser = auth()->user();
        $workspace = $currentUser->currentWorkspace;
        
        // Ensure task belongs to current workspace
        if (!$workspace || $task->project->workspace_id !== $workspace->id) {
            abort(403, 'Task not found in current workspace.');
        }
        
        // Add permission flags to comments
        $task->comments->each(function($comment) use ($currentUser) {
            $comment->can_update = $comment->canBeUpdatedBy($currentUser);
            $comment->can_delete = $comment->canBeDeletedBy($currentUser);
        });
        
        // Add permission flags to checklists
        $task->checklists->each(function($checklist) use ($currentUser) {
            $checklist->can_update = $checklist->canBeUpdatedBy($currentUser);
            $checklist->can_delete = $checklist->canBeDeletedBy($currentUser);
        });
        
        $allMembers = User::whereHas('workspaces', function($q) use ($workspace) {
            $q->where('workspace_id', $workspace->id)->where('status', 'active');
        })->get();
        
        // Get project members only (no clients)
        $projectMembers = $task->project->members->filter(function($member) {
            return $member->user && $member->user->type !== 'client';
        })->pluck('user');
        
        $stages = TaskStage::forWorkspace($currentUser->current_workspace_id)->ordered()->get();
        $milestones = $task->project->milestones ?? [];

        return response()->json([
            'task' => $task,
            'members' => $projectMembers->isNotEmpty() ? $projectMembers : $allMembers,
            'stages' => $stages,
            'milestones' => $milestones,
            'permissions' => [
                'update' => $this->checkPermission('task_update'),
                'delete' => $this->checkPermission('task_delete'),
                'duplicate' => $this->checkPermission('task_duplicate'),
                'change_status' => $this->checkPermission('task_change_status'),
                'assign_users' => $this->checkPermission('task_assign_users'),
                'add_comments' => $this->checkPermission('task_add_comments'),
                'add_attachments' => $this->checkPermission('task_add_attachments'),
                'manage_checklists' => $this->checkPermission('task_manage_checklists'),
            ]
        ]);
    }



    public function store(Request $request)
    {
        $this->authorizePermission('task_create');
        
        $user = auth()->user();
        $workspace = $user->currentWorkspace;
        
        if (!$workspace) {
            abort(403, 'No workspace selected.');
        }
        $validated = $request->validate([
            'project_id' => 'required|exists:projects,id',
            'milestone_id' => 'nullable|exists:project_milestones,id',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'priority' => 'required|in:low,medium,high,critical',
            'category' => 'nullable|in:web,content,general',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after:start_date',
            'assigned_to' => 'nullable|exists:users,id',
            'assignee_ids' => 'nullable|array',
            'assignee_ids.*' => 'integer|exists:users,id',
        ]);
        $validated['category'] = $validated['category'] ?? 'general';

        // Multi-assignee: normalise to a unique list. Falls back to the legacy
        // single `assigned_to` field if no array was sent.
        $assigneeIds = array_values(array_unique(array_map('intval', $request->input('assignee_ids', []))));
        if (empty($assigneeIds) && !empty($validated['assigned_to'])) {
            $assigneeIds = [(int) $validated['assigned_to']];
        }

        // Ensure project belongs to current workspace
        $project = Project::find($validated['project_id']);
        if (!$project || $project->workspace_id !== $workspace->id) {
            abort(403, 'Project not found in current workspace.');
        }

        // Get first stage for the workspace
        $firstStage = TaskStage::forWorkspace(auth()->user()->current_workspace_id)
            ->ordered()
            ->first();

        // assigned_to stays as the *primary* (first) assignee for backwards-compat
        // with existing filters / queries; the full list lives in task_members.
        $taskAttrs = collect($validated)->except(['assignee_ids'])->all();
        $taskAttrs['assigned_to'] = $assigneeIds[0] ?? ($validated['assigned_to'] ?? null);

        $task = Task::create([
            ...$taskAttrs,
            'task_stage_id' => $firstStage->id,
            'created_by'    => auth()->id(),
            'progress'      => 0,
        ]);

        $this->syncTaskAssignees($task, $assigneeIds, []);

        return back()->with('success', __('Task created successfully!'));
    }

    public function update(Request $request, Task $task)
    {
        $this->authorizePermission('task_update');
        
        $user = auth()->user();
        $workspace = $user->currentWorkspace;
        
        if (!$workspace || $task->project->workspace_id !== $workspace->id) {
            abort(403, 'Task not found in current workspace.');
        }
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'priority' => 'required|in:low,medium,high,critical',
            'category' => 'nullable|in:web,content,general',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after:start_date',
            'assigned_to' => 'nullable|exists:users,id',
            'milestone_id' => 'nullable|exists:project_milestones,id',
            'assignee_ids' => 'nullable|array',
            'assignee_ids.*' => 'integer|exists:users,id',
        ]);

        $previousAssignees = $task->members()->pluck('users.id')->map(fn ($x) => (int) $x)->all();

        // Build the new assignee list (multi-assignee with single fallback).
        $assigneeIds = array_values(array_unique(array_map('intval', $request->input('assignee_ids', []))));
        if (empty($assigneeIds) && array_key_exists('assigned_to', $validated)) {
            $assigneeIds = $validated['assigned_to'] ? [(int) $validated['assigned_to']] : [];
        }

        // assigned_to mirrors the primary assignee so existing filters keep working.
        $updateAttrs = collect($validated)->except(['assignee_ids'])->all();
        if (!empty($assigneeIds) || array_key_exists('assigned_to', $validated)) {
            $updateAttrs['assigned_to'] = $assigneeIds[0] ?? null;
        }

        $task->update($updateAttrs);

        $this->syncTaskAssignees($task->fresh(), $assigneeIds, $previousAssignees);

        return back()->with('success', __('Task updated successfully!'));
    }

    /**
     * Sync the task_members pivot to the supplied assignee list and email
     * any newly-added assignee.  Re-running with the same list is a no-op.
     */
    private function syncTaskAssignees(Task $task, array $newIds, array $previousIds): void
    {
        $now = now();
        $byId = auth()->id();
        $sync = collect($newIds)->mapWithKeys(fn ($id) => [
            (int) $id => ['assigned_by' => $byId, 'assigned_at' => $now],
        ])->all();
        $task->members()->sync($sync);

        // Email each freshly added assignee (not the ones who were already on the task).
        foreach (array_diff($newIds, $previousIds) as $newId) {
            $this->sendTaskAssignedEmail($task, (int) $newId);
        }
    }

    /**
     * Email the user a task has just been assigned to. Silent on failure so
     * a flaky SMTP doesn't break the task save itself.
     */
    private function sendTaskAssignedEmail(Task $task, int $assigneeId): void
    {
        try {
            $assignee = \App\Models\User::find($assigneeId);
            if (!$assignee || !$assignee->email) return;
            $task->loadMissing('project');
            \Illuminate\Support\Facades\Mail::to($assignee->email)->send(
                new \App\Mail\TaskAssignedToYou($task, $assignee, auth()->user())
            );
        } catch (\Throwable $e) {
            \Log::warning('Task assignment email failed', [
                'task_id'  => $task->id,
                'assignee' => $assigneeId,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    public function destroy(Task $task)
    {
        $this->authorizePermission('task_delete');
        
        $user = auth()->user();
        $workspace = $user->currentWorkspace;
        
        if (!$workspace || $task->project->workspace_id !== $workspace->id) {
            abort(403, 'Task not found in current workspace.');
        }
        $task->delete();

        return back()->with('success', __('Task deleted successfully!'));
    }

    public function duplicate(Task $task)
    {
        $this->authorizePermission('task_duplicate');
        
        $user = auth()->user();
        $workspace = $user->currentWorkspace;
        
        if (!$workspace || $task->project->workspace_id !== $workspace->id) {
            abort(403, 'Task not found in current workspace.');
        }
        $newTask = $task->replicate();
        $newTask->title = $task->title . ' (Copy)';
        $newTask->start_date = null;
        $newTask->end_date = null;
        $newTask->progress = 0;
        $newTask->created_by = auth()->id();
        $newTask->save();

        // Copy checklists
        foreach ($task->checklists as $checklist) {
            $newChecklist = $checklist->replicate();
            $newChecklist->task_id = $newTask->id;
            $newChecklist->is_completed = false;
            $newChecklist->created_by = auth()->id();
            $newChecklist->save();
        }

        return back()->with('success', __('Task duplicated successfully!'));
    }

    public function changeStage(Request $request, Task $task)
    {
        $this->authorizePermission('task_change_status');
        
        $user = auth()->user();
        $workspace = $user->currentWorkspace;
        
        if (!$workspace || $task->project->workspace_id !== $workspace->id) {
            abort(403, 'Task not found in current workspace.');
        }
        $validated = $request->validate([
            'task_stage_id' => 'required|exists:task_stages,id'
        ]);

        $task->update($validated);

        return back()->with('success', __('Task stage updated successfully!'));
    }

    /**
     * Cross-project task overview filtered by category (web / content / general).
     * Useful for agencies that want to see all content tasks across their
     * client projects, or all web-build tasks, in one place.
     */
    public function overview(Request $request)
    {
        $this->authorizePermission('task_view_any');
        $user = auth()->user();
        $workspace = $user->currentWorkspace;
        abort_unless($workspace, 403);

        $category = $request->get('category', 'content');
        $valid    = ['web', 'content', 'general', 'all'];
        if (!in_array($category, $valid, true)) {
            $category = 'content';
        }

        $query = Task::query()
            ->whereHas('project', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->with(['project:id,title', 'taskStage:id,name', 'assignedTo:id,name'])
            ->orderBy('end_date');

        if ($category !== 'all') {
            $query->where('category', $category);
        }

        $tasks = $query->limit(500)->get();

        $counts = Task::query()
            ->whereHas('project', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->selectRaw('category, count(*) as c')
            ->groupBy('category')
            ->pluck('c', 'category');

        return view('tasks.overview', compact('tasks', 'category', 'counts', 'workspace'));
    }

    /**
     * CSV columns for the tasks import/export.
     * `assigned_to_email` is optional — if provided, must match a workspace member.
     */
    public const CSV_COLUMNS = [
        'title', 'description', 'priority', 'category',
        'start_date', 'end_date', 'assigned_to_email',
    ];

    public function tasksToolsPage()
    {
        $this->authorizePermission('task_view_any');
        $user = auth()->user();
        $workspace = $user->currentWorkspace;
        abort_unless($workspace, 403);

        $projects = Project::forWorkspace($workspace->id)
            ->orderBy('title')
            ->get(['id', 'title']);

        return view('tasks.import-export', compact('workspace', 'projects'));
    }

    public function exportTasksCsv(Request $request)
    {
        $this->authorizePermission('task_view_any');
        $user = auth()->user();
        $workspace = $user->currentWorkspace;
        abort_unless($workspace, 403);

        $projectId = $request->get('project_id');

        $query = Task::query()
            ->whereHas('project', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->with(['project:id,title', 'assignedTo:id,email'])
            ->orderBy('project_id')
            ->orderBy('title');

        if ($projectId) {
            $query->where('project_id', $projectId);
            $projectName = Project::where('id', $projectId)->where('workspace_id', $workspace->id)->value('title') ?? 'project';
            $filename = 'tasks-' . \Illuminate\Support\Str::slug($projectName) . '-' . now()->format('Y-m-d') . '.csv';
        } else {
            $filename = 'tasks-ws' . $workspace->id . '-' . now()->format('Y-m-d') . '.csv';
        }

        $tasks = $query->get();

        return response()->streamDownload(function () use ($tasks) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_merge(['project_title'], self::CSV_COLUMNS));
            foreach ($tasks as $t) {
                fputcsv($out, [
                    $t->project?->title ?? '',
                    $t->title,
                    $t->description,
                    $t->priority,
                    $t->category,
                    optional($t->start_date)->format('Y-m-d'),
                    optional($t->end_date)->format('Y-m-d'),
                    $t->assignedTo?->email ?? '',
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function downloadTasksTemplate()
    {
        $this->authorizePermission('task_view_any');
        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fputcsv($out, self::CSV_COLUMNS);
            // Example rows so the audit author knows the format.
            fputcsv($out, [
                'Fix homepage title tag',
                'Title is missing the primary keyword; rewrite to ~60 chars.',
                'high', 'content',
                now()->toDateString(),
                now()->addDays(3)->toDateString(),
                '',
            ]);
            fputcsv($out, [
                'Compress hero image (currently 2.1 MB)',
                'Resize + convert to WebP; current LCP is 4.2 s on mobile.',
                'medium', 'web',
                now()->toDateString(),
                now()->addDays(5)->toDateString(),
                '',
            ]);
            fclose($out);
        }, 'tasks-import-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function importTasksCsv(Request $request)
    {
        $this->authorizePermission('task_create');
        $user = auth()->user();
        $workspace = $user->currentWorkspace;
        abort_unless($workspace, 403);

        $data = $request->validate([
            'project_id' => 'required|exists:projects,id',
            'file'       => 'required|file|mimes:csv,txt|max:5120',
        ]);

        $project = Project::where('id', $data['project_id'])
            ->where('workspace_id', $workspace->id)
            ->first();
        abort_unless($project, 403, 'Project not in current workspace.');

        $stage = TaskStage::forWorkspace($workspace->id)->ordered()->first();
        if (!$stage) {
            return back()->withErrors(['file' => 'No task stages defined for this workspace.']);
        }

        $handle = fopen($request->file('file')->getRealPath(), 'r');
        if (!$handle) {
            return back()->withErrors(['file' => 'Could not open the uploaded file.']);
        }

        $header = fgetcsv($handle);
        if (!$header) {
            fclose($handle);
            return back()->withErrors(['file' => 'Empty file.']);
        }
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), $header);

        $validPriority = ['low', 'medium', 'high', 'critical'];
        $validCategory = ['web', 'content', 'general'];

        $created = 0; $updated = 0; $skipped = 0;
        $existingTitles = Task::where('project_id', $project->id)->pluck('id', 'title');

        // Cache workspace member emails for fast assignee lookups.
        $memberIdsByEmail = \App\Models\User::whereIn('id',
            \App\Models\WorkspaceMember::where('workspace_id', $workspace->id)->pluck('user_id')
        )->pluck('id', 'email');

        while (($row = fgetcsv($handle)) !== false) {
            if (count(array_filter($row, fn ($v) => $v !== null && $v !== '')) === 0) continue;
            $r = array_combine($header, array_pad($row, count($header), null));
            $title = trim((string) ($r['title'] ?? ''));
            if ($title === '') { $skipped++; continue; }

            // Accept either a single email or a comma/semicolon-separated list.
            $assigneeIds = [];
            if (!empty($r['assigned_to_email'])) {
                foreach (preg_split('/[,;]+/', (string) $r['assigned_to_email']) as $em) {
                    $em = strtolower(trim($em));
                    if ($em === '') continue;
                    $uid = $memberIdsByEmail->keyBy(fn ($v, $k) => strtolower($k))[$em] ?? null;
                    if ($uid) $assigneeIds[] = (int) $uid;
                }
                $assigneeIds = array_values(array_unique($assigneeIds));
            }

            $attrs = [
                'description' => $r['description'] ?? null,
                'priority'    => in_array(strtolower($r['priority'] ?? ''), $validPriority, true) ? strtolower($r['priority']) : 'medium',
                'category'    => in_array(strtolower($r['category'] ?? ''), $validCategory, true) ? strtolower($r['category']) : 'general',
                'start_date'  => !empty($r['start_date']) ? \Illuminate\Support\Carbon::parse($r['start_date']) : null,
                'end_date'    => !empty($r['end_date'])   ? \Illuminate\Support\Carbon::parse($r['end_date'])   : null,
                'assigned_to' => $assigneeIds[0] ?? null,
            ];

            if (isset($existingTitles[$title])) {
                $task = Task::find($existingTitles[$title]);
                $prev = $task->members()->pluck('users.id')->map(fn ($x) => (int) $x)->all();
                $task->update($attrs);
                $this->syncTaskAssignees($task, $assigneeIds, $prev);
                $updated++;
            } else {
                $task = Task::create($attrs + [
                    'project_id'    => $project->id,
                    'title'         => $title,
                    'task_stage_id' => $stage->id,
                    'created_by'    => $user->id,
                    'progress'      => 0,
                ]);
                $this->syncTaskAssignees($task, $assigneeIds, []);
                $created++;
            }
        }
        fclose($handle);

        return back()->with('status', "Tasks imported into '{$project->title}': {$created} created, {$updated} updated, {$skipped} skipped.");
    }
}