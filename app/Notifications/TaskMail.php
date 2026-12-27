<?php

namespace App\Notifications;

use App\Models\Task;
use App\Support\Localization\Labels;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The task details shared by every task email, so each notification only
 * writes its own subject and opening line.
 */
final class TaskMail
{
    public static function describe(MailMessage $mail, Task $task): MailMessage
    {
        $mail->line(__('**Task:** :title', ['title' => $task->title]));

        if ($task->priority) {
            $mail->line(__('**Priority:** :priority', ['priority' => Labels::enum($task->priority)]));
        }

        if ($task->due_date) {
            $mail->line(__('**Due:** :date', ['date' => $task->due_date->format('Y-m-d H:i')]));
        }

        if ($task->room) {
            $mail->line(__('**Room:** :room', ['room' => $task->room->room_number]));
        }

        if ($task->guest) {
            $mail->line(__('**Guest:** :guest', ['guest' => trim("{$task->guest->first_name} {$task->guest->last_name}")]));
        }

        if ($task->description) {
            $mail->line($task->description);
        }

        return $mail;
    }
}
