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
        
        $query = Task::with(['project', 'taskStage', 'assignedTo', 'creator', 'milestone'])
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
            'assigned_to' => 'nullable|exists:users,id'
        ]);
        $validated['category'] = $validated['category'] ?? 'general';

        // Ensure project belongs to current workspace
        $project = Project::find($validated['project_id']);
        if (!$project || $project->workspace_id !== $workspace->id) {
            abort(403, 'Project not found in current workspace.');
        }

        // Get first stage for the workspace
        $firstStage = TaskStage::forWorkspace(auth()->user()->current_workspace_id)
            ->ordered()
            ->first();

        $task = Task::create([
            ...$validated,
            'task_stage_id' => $firstStage->id,
            'created_by' => auth()->id(),
            'progress' => 0
        ]);

        // Notify the assignee if one was set.
        if ($task->assigned_to) {
            $this->sendTaskAssignedEmail($task, $task->assigned_to);
        }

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
            'milestone_id' => 'nullable|exists:project_milestones,id'
        ]);

        $previousAssignee = $task->assigned_to;
        $task->update($validated);

        // Email only when the assignee actually changed to a different user.
        if (
            array_key_exists('assigned_to', $validated)
            && $validated['assigned_to']
            && (int) $validated['assigned_to'] !== (int) $previousAssignee
        ) {
            $this->sendTaskAssignedEmail($task->fresh(), (int) $validated['assigned_to']);
        }

        return back()->with('success', __('Task updated successfully!'));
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
}