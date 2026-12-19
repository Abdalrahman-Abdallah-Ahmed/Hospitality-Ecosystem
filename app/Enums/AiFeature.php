<?php

namespace App\Enums;

/**
 * An AI feature a plan can include (spec 044). Every agent belongs to one,
 * so the AI entry point can refuse what the account's plan does not include.
 */
enum AiFeature: string
{
    case CONCIERGE = 'concierge';
    case ADMIN_ADVISOR = 'admin_advisor';
    case INSIGHTS = 'insights';
    case RECOMMENDATIONS = 'recommendations';
    case PROACTIVE = 'proactive';

    /**
     * The feature an agent's run belongs to. The concierge's supporting work
     * (turn classification, guest memory, knowledge indexing and document
     * reading) counts as the concierge. Unattributed runs are not gated.
     */
    public static function forAgent(AiAgentName $agent): ?self
    {
        return match ($agent) {
            AiAgentName::CONCIERGE, AiAgentName::TURN_SIGNAL, AiAgentName::GUEST_MEMORY,
            AiAgentName::KNOWLEDGE, AiAgentName::DOCUMENT_VISION => self::CONCIERGE,
            AiAgentName::ADMIN_ADVISOR => self::ADMIN_ADVISOR,
            AiAgentName::INSIGHTS => self::INSIGHTS,
            AiAgentName::RECOMMENDATION => self::RECOMMENDATIONS,
            AiAgentName::UNATTRIBUTED => null,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
