<?php

namespace Platform\Signals\Services;

use Platform\Core\Models\User;
use Platform\Signals\Models\Signal;

/**
 * Persönliche Schreib-Naht (user-scoped) für die Werkbank in home — Gegenstück zu PersonSignalSummary.
 *
 * Jede Aktion ist ownership-geprüft: das Signal muss dem User zugestellt sein (recipient_user_ids).
 * Rückgabe false, wenn nicht gefunden, fremd oder im falschen Status. Die Zustandsübergänge laufen
 * über SignalService::transition — gleiche Wirkung wie MCP signals.signals.PUT.
 */
class PersonSignalActions
{
    public function __construct(private SignalService $signals) {}

    /** Offen → bestätigt. */
    public function acknowledge(int $userId, int $signalId): bool
    {
        $signal = $this->ownedSignal($userId, $signalId, ['open']);
        $user = $signal ? User::find($userId) : null;
        if (! $signal || ! $user) {
            return false;
        }

        $this->signals->transition($signal, 'acknowledge', $user);

        return true;
    }

    /** Offen oder bestätigt → gelöst, optional mit Notiz. */
    public function resolve(int $userId, int $signalId, ?string $note = null): bool
    {
        $signal = $this->ownedSignal($userId, $signalId, ['open', 'acknowledged']);
        $user = $signal ? User::find($userId) : null;
        if (! $signal || ! $user) {
            return false;
        }

        $this->signals->transition($signal, 'resolve', $user, ['resolution_note' => (string) $note]);

        return true;
    }

    /** @param  string[]  $statuses */
    private function ownedSignal(int $userId, int $signalId, array $statuses): ?Signal
    {
        return Signal::query()
            ->whereKey($signalId)
            ->forRecipient($userId)
            ->whereIn('status', $statuses)
            ->first();
    }
}
