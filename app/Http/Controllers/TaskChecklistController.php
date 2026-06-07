<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Models\TaskChecklist;
use Illuminate\Http\Request;

class TaskChecklistController extends Controller
{
    public function store(Request $request, Task $task)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'assigned_to' => 'nullable|exists:users,id',
            'due_date' => 'nullable|date'
        ]);

        $maxOrder = $task->checklists()->max('order') ?? 0;

        TaskChecklist::create([
            'task_id' => $task->id,
            'title' => $validated['title'],
            'assigned_to' => $validated['assigned_to'],
            'due_date' => $validated['due_date'],
            'order' => $maxOrder + 1,
            'is_completed' => false,
            'created_by' => auth()->id()
        ]);

        return back();
    }

    public function bulkStore(Request $request, Task $task)
    {
        $validated = $request->validate([
            'titles' => 'required|array|min:1',
            'titles.*' => 'required|string|max:255',
        ]);

        // Trim, drop blanks, and cap the batch to a sane size.
        $titles = collect($validated['titles'])
            ->map(fn ($t) => trim($t))
            ->filter()
            ->take(200)
            ->values();

        if ($titles->isEmpty()) {
            return back()->withErrors(['titles' => __('No valid items provided.')]);
        }

        $maxOrder = (int) ($task->checklists()->max('order') ?? 0);
        $now = now();

        $rows = $titles->map(fn ($title, $i) => [
            'task_id' => $task->id,
            'title' => $title,
            'is_completed' => false,
            'order' => $maxOrder + $i + 1,
            'assigned_to' => null,
            'due_date' => null,
            'created_by' => auth()->id(),
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        // Single bulk insert (skips model events, so we recalc progress below).
        TaskChecklist::insert($rows);

        // New items are incomplete; recalculation keeps progress correct.
        $task->update(['progress' => $task->calculateProgress()]);

        return back()->with('success', __(':n checklist items added', ['n' => count($rows)]));
    }

    public function update(Request $request, TaskChecklist $taskChecklist)
    {
        // Check if user can update checklist
        if (!$taskChecklist->canBeUpdatedBy(auth()->user())) {
            abort(403);
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'assigned_to' => 'nullable|exists:users,id',
            'due_date' => 'nullable|date'
        ]);

        $taskChecklist->update($validated);

        return back();
    }

    public function destroy(TaskChecklist $taskChecklist)
    {
        // Check if user can delete checklist
        if (!$taskChecklist->canBeDeletedBy(auth()->user())) {
            abort(403);
        }

        $taskChecklist->delete();

        // Update parent task progress
        $taskChecklist->task->update([
            'progress' => $taskChecklist->task->calculateProgress()
        ]);

        return back();
    }

    public function toggle(TaskChecklist $taskChecklist)
    {
        $taskChecklist->toggle();

        return back();
    }
}