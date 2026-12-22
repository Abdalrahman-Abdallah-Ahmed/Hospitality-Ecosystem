<?php

/*
| Staff notices (spec 037): the title and body of each NotificationKind, used
| for both the in-app inbox and the email. lang/ar/notifications.php holds the
| same keys (constitution: English and Arabic). Notices are sent in English
| until a user language setting exists.
|
| Never put guest conversation text, memory contents, card data or
| credentials in a notice (FR-010).
*/

return [
    'task_assigned_title' => 'New task: :title',
    'task_assigned_body' => 'A task was assigned to you at :hotel.',

    'task_ai_created_title' => 'AI created a task: :title',
    'task_ai_created_body' => 'The AI assistant created a task at :hotel.',

    'booking_cancellation_requested_title' => 'Cancellation requested: :item (:reference)',
    'booking_cancellation_requested_body' => 'A guest asked to cancel a booking at :hotel. It stays as it is until someone answers the request.',

    'booking_approval_needed_title' => 'Booking to approve: :item (:reference)',
    'booking_approval_needed_body' => 'A guest booked an activity in chat at :hotel. It holds its places and waits until someone confirms or cancels it.',
    'booking_approval_reminder_title' => 'Still waiting for an answer: :item (:reference)',
    'booking_approval_reminder_body' => 'A guest\'s booking at :hotel has not been answered yet. It stays as it is until someone confirms or cancels it.',
    'booking_concierge_confirmed_title' => 'New booking: :item (:reference)',
    'booking_concierge_confirmed_body' => 'The concierge confirmed a guest\'s booking at :hotel. Nothing needs to be done.',
    'concierge_booking_details' => 'Guest: :guest. When: :when. Party: :pax.',
    'concierge_booking_no_date' => 'no date',

    'reservation_whatsapp_created_title' => 'New WhatsApp reservation :reference',
    'reservation_whatsapp_created_body' => 'A reservation was created through WhatsApp at :hotel.',

    'task_routing_problem_title' => 'Unassigned task at :hotel',
    'task_routing_problem_body_no_team' => 'The automatic task ":title" has no team to go to, so nobody was told about it.',
    'task_routing_problem_body_no_members' => 'The automatic task ":title" went to a team with no members, so nobody was told about it.',

    'billing_trial_ending_title' => 'Your trial ends in :days days',
    'billing_trial_ending_title_one' => 'Your trial ends tomorrow',
    'billing_trial_ending_body' => 'Choose a plan before then to keep everything running without a break.',
    'billing_trial_ended_title' => 'Your trial has ended',
    'billing_trial_ended_body' => 'Your free trial has ended, so your account is now read-only. Choose a plan to keep creating reservations and to switch your AI concierge back on.',
    'billing_trial_ending_free_body' => 'Choose a plan before then to keep every feature. Otherwise your account moves to the Free plan: your hotel keeps running, the AI concierge gets a small monthly allowance, and the AI advisor, insights and recommendations stop.',

    'guest_escalated_title' => 'A guest needs a person',
    'guest_escalated_body' => ':guest asked for staff help at :hotel.',

    'guest_memory_request_title' => 'Guest memory request',
    'guest_memory_request_body_see' => ':guest asked to see what :hotel remembers about them.',
    'guest_memory_request_body_forget' => ':guest asked :hotel to forget something it remembers about them.',

    'task_overdue_title' => 'Task overdue: :title',
    'task_overdue_body_assignee' => 'Your task at :hotel was due :due and is still open.',
    'task_overdue_body_supervisors' => 'A task at :hotel was due :due and is still open two hours later.',

    'import_failed_title' => 'Reservation import failed',
    'import_failed_body' => 'Your import of :file at :hotel stopped: :reason',

    'import_completed_title' => 'Reservation import finished',
    'import_completed_body' => 'Your import of :file at :hotel finished. Rows by outcome: :counts.',

    'voucher_email_failed_title' => 'Voucher email failed: :reference',
    'voucher_email_failed_body' => 'The voucher email for reservation :reference at :hotel could not be delivered.',

    'account_admin_changed_title' => 'Admin access changed',
    'account_admin_changed_body_promoted' => ':user is now an admin of your account.',
    'account_admin_changed_body_demoted' => ':user is no longer an admin of your account.',
    'account_admin_changed_body_removed' => ':user, an admin of your account, was removed.',
    'account_admin_changed_body_owner_changed' => 'The account owner role of :user changed.',

    'knowledge_blocked_title' => 'Knowledge document not indexed',
    'knowledge_blocked_body' => '":name" at :hotel was not indexed because the account has no AI credits left or its subscription is not active.',

    'knowledge_failed_title' => 'Knowledge document failed',
    'knowledge_failed_body' => '":name" at :hotel could not be indexed. :reason',

    'insights_ready_title' => 'New AI insights',
    'insights_ready_body' => 'New AI insights are ready for :hotel.',

    'summary_arrivals_without_room_title' => 'Arrivals without a room',
    'summary_arrivals_without_room_body' => 'Arrivals today at :hotel with no room assigned: :count.',

    'summary_proactive_skipped_title' => 'Guest messages not sent',
    'summary_proactive_skipped_body' => 'Planned guest messages at :hotel not sent yesterday: :count.',

    'task_completed_title' => 'Task completed: :title',
    'task_completed_body' => ':user completed a task you created at :hotel.',

    'account_access_changed_title' => 'Your access changed',
    'account_access_changed_body' => 'Your access changed. You now have the :role role.',
    'account_access_changed_body_default' => 'Your access changed. You now have the default employee access.',
    'account_access_changed_body_permissions' => 'The permissions of your :role role changed.',

    'billing_statement_title' => 'Your monthly account statement',
    'billing_statement_body' => 'From :from to :to your account used :used AI credits, bought :topups top-ups and recorded :payments payments.',

    'account_support_session_title' => 'A support session started on your account',
    'account_support_session_body' => 'Platform support started a session as you at :time. It lasts up to 30 minutes, and every action in it is recorded.',

    // Spec 039: the AI concierge's daily message cap.
    'ai_cap_near_title' => 'The AI concierge is close to its daily limit',
    'ai_cap_near_body' => 'The AI concierge at :hotel has sent :used of its :cap messages for today.',
    'ai_cap_reached_title' => 'The AI concierge reached its daily limit',
    'ai_cap_reached_body' => 'The AI concierge at :hotel has sent its :cap messages for today. Guests who write now are handed to staff until tomorrow, or until the limit is raised.',

    // Spec 039: a hotel's monthly credit limit.
    'credit_limit_near_title' => ':hotel is close to its monthly credit limit',
    'credit_limit_near_body' => ':hotel has used :used of its :limit AI credits for this period.',
    'credit_limit_reached_title' => ':hotel reached its monthly credit limit',
    'credit_limit_reached_body' => ':hotel has used its :limit AI credits for this period. Its AI has stopped and guests are handed to staff until the next period, or until the owner raises the limit.',

    // Spec 039: the mail greeting, in the recipient's language.
    'greeting' => 'Hello :name,',

    // Spec 039: account security.
    'login_alert_title' => 'New sign-in to your account',
    'login_alert_body' => 'Your account was signed in from a new device: :device, from IP :ip, at :time. If this was not you, change your password and sign out your other sessions.',
    'unknown_device' => 'an unknown device',
    'two_factor_reset_title' => 'Your two-factor login was reset',
    'two_factor_reset_body' => ':name turned off two-factor login for your account. Set it up again from your security settings.',
];
