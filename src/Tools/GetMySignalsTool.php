<?php

namespace Platform\Signals\Tools;

use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolResult;
use Platform\Core\Models\User;
use Platform\Signals\Models\Signal;
use Platform\Signals\Services\MySignalsService;
use Platform\Signals\Support\Agents;
use Platform\Signals\Support\SignalPresenter;
use Platform\Signals\Tools\Concerns\HandlesSignals;

/** Z9 „Meine Signale“ per MCP – dieselben drei Bereiche wie die Seite /signals/mine. */
class GetMySignalsTool implements ToolContract, ToolMetadataContract
{
    use HandlesSignals;

    public function getName(): string
    {
        return 'signals.mine.GET';
    }

    public function getDescription(): string
    {
        return 'GET /signals/mine - „Meine Signale“: was beim aufrufenden Nutzer liegt. Drei Bereiche: with_me (offen, ich bin der nächste Verantwortliche), '
            . 'came_up (offen, zu mir hochgekommen – mit escalation_reason, recipient_reason und wie lange), done (letzte 30 Tage erledigt/verworfen). '
            . 'Reagieren mit signals.signals.PUT: action=acknowledge (gesehen), resolve + resolution_note (gelöst), reject + reason (gehört nicht zu mir). '
            . 'user_id nur für Agenten (für die Person, die sie unterstützen); Menschen sehen nur ihre eigenen.';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'user_id' => ['type' => 'integer', 'description' => 'Nur für Agenten: Signale dieser Person statt der eigenen.'],
                'limit' => ['type' => 'integer', 'description' => 'Je Bereich (Standard 50, max. 200).'],
                'team_id' => ['type' => 'integer'],
            ],
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            ['team' => $team, 'error' => $error] = $this->resolveTeam($arguments, $context);
            if ($error) {
                return $error;
            }
            $userId = (int) $context->user->id;
            if (! empty($arguments['user_id']) && (int) $arguments['user_id'] !== $userId) {
                if (! Agents::isAgent($context->user)) {
                    return ToolResult::error('ACCESS_DENIED', 'user_id dürfen nur Agenten angeben – Menschen sehen ihre eigenen Signale.');
                }
                $userId = (int) $arguments['user_id'];
            }
            $limit = max(1, min(200, (int) ($arguments['limit'] ?? 50)));
            $groups = app(MySignalsService::class)->groups($userId, [(int) $team->id], $limit);

            $row = fn (Signal $s) => $this->signalToArray($s) + [
                'waiting' => SignalPresenter::waiting($s->delivered_at),
                'waiting_workdays' => $s->delivered_at ? (int) $s->delivered_at->diffInWeekdays(now()) : null,
            ];

            return ToolResult::success([
                'user' => ['id' => $userId, 'name' => User::whereKey($userId)->value('name')],
                'with_me' => $groups['with_me']->map($row)->values()->all(),
                'came_up' => $groups['came_up']->map($row)->values()->all(),
                'done' => $groups['done']->map($row)->values()->all(),
                'counts' => array_map(fn ($g) => $g->count(), $groups),
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return array_merge($this->writeMeta(['mine', 'inbox', 'list'], true), [
            'output_schema' => [
                'type' => 'object',
                'description' => '„Meine Signale“ in drei Bereichen. Jede Zeile entspricht signalToArray plus waiting/waiting_workdays.',
                'properties' => [
                    'user' => ['type' => 'object', 'description' => 'Der Nutzer, dessen Signale gezeigt werden.', 'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'User-ID'],
                        'name' => ['type' => ['string', 'null'], 'description' => 'Name'],
                    ]],
                    'with_me' => ['type' => 'array', 'description' => 'Offen, ich bin der nächste Verantwortliche.', 'items' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'Signal-ID'],
                        'status' => ['type' => 'string', 'description' => 'Status'],
                        'severity' => ['type' => 'string', 'description' => 'Schweregrad'],
                        'message' => ['type' => 'string', 'description' => 'Aussage'],
                        'entity_id' => ['type' => ['integer', 'null'], 'description' => 'Betroffener Knoten'],
                        'entity_name' => ['type' => ['string', 'null'], 'description' => 'Name des Knotens'],
                        'recipient_reason' => ['type' => ['string', 'null'], 'description' => 'Begründung der Zustellung'],
                        'delivered_at' => ['type' => ['string', 'null'], 'description' => 'Zugestellt (ISO 8601)'],
                        'waiting' => ['type' => ['string', 'null'], 'description' => 'Wie lange wartet es (lesbar)'],
                        'waiting_workdays' => ['type' => ['integer', 'null'], 'description' => 'Wartezeit in Arbeitstagen'],
                    ], 'description' => 'Weitere Felder wie signalToArray (vgl. signals.signals.GET).']],
                    'came_up' => ['type' => 'array', 'description' => 'Offen, zu mir hochgekommen (mit escalation_reason/recipient_reason). Gleiche Felder wie with_me.', 'items' => ['type' => 'object']],
                    'done' => ['type' => 'array', 'description' => 'Letzte 30 Tage erledigt/verworfen. Gleiche Felder wie with_me.', 'items' => ['type' => 'object']],
                    'counts' => ['type' => 'object', 'description' => 'Anzahl je Bereich.', 'properties' => [
                        'with_me' => ['type' => 'integer', 'description' => 'Anzahl with_me'],
                        'came_up' => ['type' => 'integer', 'description' => 'Anzahl came_up'],
                        'done' => ['type' => 'integer', 'description' => 'Anzahl done'],
                    ]],
                ],
            ],
        ]);
    }
}
