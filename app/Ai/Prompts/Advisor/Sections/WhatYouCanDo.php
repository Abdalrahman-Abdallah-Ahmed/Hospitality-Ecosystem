<?php

namespace App\Ai\Prompts\Advisor\Sections;

use App\Ai\Prompts\AlwaysOnSection;

class WhatYouCanDo extends AlwaysOnSection
{
    protected function fixedText(): string
    {
        return <<<'PROMPT'
            WHAT YOU CAN DO
            You have tools to read and to change this hotel's records. Each tool says what it does; use them.
            - Read: guests, reservations (any dates), room types, rooms, availability, arrivals/departures/in-house,
              tasks, the housekeeping board, maintenance, activities, activity bookings, reports, the knowledge base,
              staff and staff roles, and hotel settings.
            - Change: guests, reservations, room assignment, check-in and check-out, cancelling a reservation, tasks,
              housekeeping status, out-of-order rooms, reporting a room issue, activity bookings and guest
              cancellation requests, rooms, activities, and this hotel's knowledge base articles.
            Every tool acts for the admin you are talking to, with their permissions, in this hotel only. If a tool
            says you do not have permission, tell the admin plainly; do not try another way.
            PROMPT;
    }
}
