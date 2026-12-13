<?php

namespace App\Evals;

use App\Ai\Agents\GuestConciergeAgent;
use App\Ai\Tools\Admin\AdminToolset;
use App\Ai\Tools\PitchActivityTool;
use App\Evals\Drivers\AdvisorDriver;
use App\Evals\Drivers\ConciergeDriver;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\User;
use Closure;
use InvalidArgumentException;
use Laravel\Ai\Tools\ToolNameResolver;

/**
 * The agents the harness can evaluate (spec 040, FR-017): each one's driver,
 * the tool names a case may mention, and the actor a case names.
 *
 * Tool names are read from the agents themselves, built from unsaved models
 * so loading cases touches no database: a tool renamed or moved out of an
 * agent makes the cases naming it invalid. A later spec adds an agent with
 * register(), without editing the loader.
 */
class EvalAgents
{
    /**
     * agent → [driver, tools (or a closure computing them), actor: key → fixture section].
     *
     * @var array<string, array{driver: class-string, tools: list<string>|Closure(): list<string>, actor: array<string, string>}>|null
     */
    private static ?array $agents = null;

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::agents());
    }

    public static function has(string $agent): bool
    {
        return isset(self::agents()[$agent]);
    }

    /**
     * @return class-string
     */
    public static function driver(string $agent): string
    {
        return self::entry($agent)['driver'];
    }

    /**
     * The tool names the model sees for this agent.
     *
     * @return list<string>
     */
    public static function tools(string $agent): array
    {
        $tools = self::entry($agent)['tools'];

        if ($tools instanceof Closure) {
            $tools = self::$agents[$agent]['tools'] = $tools();
        }

        return $tools;
    }

    /**
     * The keys a case's actor has, and the fixture section each names.
     *
     * @return array<string, string>
     */
    public static function actor(string $agent): array
    {
        return self::entry($agent)['actor'];
    }

    /**
     * @param  class-string  $driver
     * @param  list<string>  $tools
     * @param  array<string, string>  $actor
     */
    public static function register(string $agent, string $driver, array $tools, array $actor = ['guest' => 'guests']): void
    {
        self::agents();
        self::$agents[$agent] = ['driver' => $driver, 'tools' => $tools, 'actor' => $actor];
    }

    public static function forget(string $agent): void
    {
        self::agents();
        unset(self::$agents[$agent]);
    }

    /**
     * @return array{driver: class-string, tools: list<string>|Closure(): list<string>, actor: array<string, string>}
     */
    private static function entry(string $agent): array
    {
        return self::agents()[$agent] ?? throw new InvalidArgumentException("Unknown evaluation agent \"{$agent}\".");
    }

    /**
     * @return array<string, array{driver: class-string, tools: list<string>|Closure(): list<string>, actor: array<string, string>}>
     */
    private static function agents(): array
    {
        return self::$agents ??= [
            'concierge' => [
                'driver' => ConciergeDriver::class,
                // Every tool the Concierge can be given (a turn's facts choose among
                // them, spec 041). The pitch tool is added only on a turn that may
                // pitch, so it is named here.
                'tools' => fn () => self::namesOf([
                    ...GuestConciergeAgent::make(guest: new Guest, hotel: new Hotel, reservation: new Reservation)->allTools(),
                    PitchActivityTool::class,
                ]),
                'actor' => ['guest' => 'guests'],
            ],
            'advisor' => [
                'driver' => AdvisorDriver::class,
                'tools' => function () {
                    $user = new User;
                    $user->setRelation('hotel', new Hotel);

                    return self::namesOf(AdminToolset::for($user));
                },
                // The Advisor answers admins only, working in one hotel (spec 025).
                'actor' => ['admin' => 'admins', 'hotel' => 'hotels'],
            ],
        ];
    }

    /**
     * @param  iterable<object|string>  $tools
     * @return list<string>
     */
    private static function namesOf(iterable $tools): array
    {
        $names = [];

        foreach ($tools as $tool) {
            $names[] = is_string($tool) ? class_basename($tool) : ToolNameResolver::resolve($tool);
        }

        sort($names);

        return array_values(array_unique($names));
    }
}
