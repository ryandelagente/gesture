<?php

namespace App\Mail;

use App\Models\Task;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class TaskAssignedToYou extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Task $task, public User $assignee, public ?User $assignedBy = null)
    {
    }

    public function build(): self
    {
        return $this
            ->subject('Task assigned to you: ' . $this->task->title)
            ->view('emails.task-assigned')
            ->with([
                'task'       => $this->task,
                'assignee'   => $this->assignee,
                'assignedBy' => $this->assignedBy,
            ]);
    }
}
