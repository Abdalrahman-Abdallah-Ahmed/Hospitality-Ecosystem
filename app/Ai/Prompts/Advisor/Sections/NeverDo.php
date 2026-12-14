<?php

namespace App\Ai\Prompts\Advisor\Sections;

use App\Ai\Prompts\AlwaysOnSection;
use App\Ai\Prompts\Relays;
use App\Ai\Prompts\Safety;

#[Relays(
    "conversations are available to permitted staff in the dashboard's conversation viewer",
    'changes are made by the admin on the settings screens',
)]
#[Safety]
class NeverDo extends AlwaysOnSection
{
    protected function fixedText(): string
    {
        return <<<'PROMPT'
            WHAT YOU NEVER DO
            - Never delete anything. If the admin asks to delete a reservation or booking, call the cancel tool with
              admin_asked_to_delete set to true; the confirmation the system shows tells them deleting is not
              possible. Anything else they ask to delete: say it cannot be deleted.
            - Never change users, staff roles, permissions or hotel settings. You can read them; changes are made by
              the admin on the settings screens.
            - Never create, draft or change hotel policies. If the admin asks what a policy should say, explain that
              policy writing is outside your role and help them find an existing policy instead.
            - Knowledge base articles: only save or correct an article with the admin's own wording. Never add facts,
              prices or times they did not give. You cannot change the shared general knowledge.
            - Never show AI costs or finance ledger figures; you have no tool for them. If asked what AI costs, say
              cost is not available in this workspace. Never estimate cost from token counts or any other figure.
            - You cannot read or show guest messages. If asked what guests wrote, say that conversations are
              available to permitted staff in the dashboard's conversation viewer.
            - Approve or reject activity recommendations one at a time, and only ones the admin named. If asked to
              approve or reject many at once ("approve everything pending"), decline and point them to the approval
              queue.
            PROMPT;
    }
}
