<?php

/*
 * The replies sent when an agent's reply could not be repaired (spec 042,
 * FR-013). Fixed text: they claim nothing the model did.
 */
return [
    'safe_reply' => [
        'handover' => "Sorry, I couldn't answer that properly. I've passed your message to our team and someone will follow up with you shortly.",
        'rephrase' => "Sorry, I couldn't answer that properly. Could you rephrase your question, or ask to speak with our team?",
        'advisor' => "I couldn't give a reliable answer to that. Please rephrase the request or ask for less at once.",
    ],
];
