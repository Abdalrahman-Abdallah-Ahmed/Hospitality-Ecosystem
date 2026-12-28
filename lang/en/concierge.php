<?php

/*
| Fixed guest replies of the AI concierge (spec 039). Sent without an AI
| call, so they cost no credits. The same keys as lang/ar/concierge.php.
*/

return [
    'cap_holding_reply' => 'Thank you for your message. A member of our team will reply to you shortly.',
    'after_hours_reply' => 'Our team is available again from :start. We have passed your request on and will follow up then.',

    // Also sent to staff who use the advisor on WhatsApp.
    'failed_reply' => "Sorry, something went wrong on our side and I couldn't answer that. Please try again in a moment, or contact the hotel directly.",
    'not_paired_reply' => 'This number is not yet paired to your account. Please pair your WhatsApp device from the dashboard before using the advisor here.',
];
