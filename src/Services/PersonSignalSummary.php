<?php

namespace Platform\Signals\Services;

use Illuminate\Support\Facades\Route;
use Platform\Signals\Models\Signal;
use Platform\Signals\Support\SignalPresenter;

/**
 * Persönliche Signal-Zusammenfassung (user-scoped) für die persönliche Sicht (home).
 *
 * Kontrakt für „meine offenen Signale" — analog zu PersonTaskSummary (planner) und
 * PersonTimeSummary (organization). Kapselt MySignalsService + die Team-Familie, damit
 * Konsumenten (home) weder am Modell noch an der Team-Logik hängen. Geliefert werden die
 * offenen, mir zugestellten Signale (bei mir + zu mir hochgekommen) als flache Arrays,
 * dringendste zuerst.
 */
class PersonSignalSummary
{
    public function __construct(private MySignalsService $mine) {}

    /**
     * @return array{
     *   items: array<int, array<string,mixed>>,
     *   total: int, came_up: int, critical: int
     * }
     */
    public function openForUser(int $userId): array
    {
        $teamIds = $this->teamFamilyFor($userId);
        if ($teamIds === []) {
            return ['items' => [], 'total' => 0, 'came_up' => 0, 'critical' => 0];
        }

        $groups = $this->mine->groups($userId, $teamIds);

        $items = collect($groups['with_me'])->map(fn (Signal $s) => $this->toItem($s, false))
            ->merge(collect($groups['came_up'])->map(fn (Signal $s) => $this->toItem($s, true)))
            ->values()
            ->all();

        return [
            'items'    => $items,
            'total'    => count($items),
            'came_up'  => count(array_filter($items, fn ($i) => $i['came_up'])),
            'critical' => count(array_filter($items, fn ($i) => in_array($i['severity'], ['critical', 'algedonic'], true))),
        ];
    }

    private function toItem(Signal $s, bool $cameUp): array
    {
        return [
            'id'               => (int) $s->id,
            'message'          => (string) $s->message,
            'severity'         => (string) $s->severity,
            'severity_label'   => SignalPresenter::SEVERITY_LABELS[$s->severity] ?? (string) $s->severity,
            'severity_variant' => SignalPresenter::severityVariant($s->severity),
            'entity'           => $s->entity?->name,
            'set'              => $s->set?->title,
            'came_up'          => $cameUp,
            'escalation_level' => (int) $s->escalation_level,
            'since_label'      => SignalPresenter::waiting($s->delivered_at ?? $s->created_at),
            'url'              => Route::has('signals.signals.show') ? route('signals.signals.show', $s->id) : null,
        ];
    }

    /** Team-Familie (Root + Kind-Teams) des Users — wie ResolvesTeamFamily in der Signals-UI. */
    private function teamFamilyFor(int $userId): array
    {
        $user = \Platform\Core\Models\User::find($userId);
        $current = $user?->currentTeam;
        if (! $current) {
            return [];
        }

        $root = $current->getRootTeam();
        $ids = [$root->id];
        $walker = function ($team) use (&$walker, &$ids) {
            foreach ($team->childTeams()->get() as $child) {
                $ids[] = $child->id;
                $walker($child);
            }
        };
        $walker($root);

        return array_values(array_unique($ids));
    }
}
