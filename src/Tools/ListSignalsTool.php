<?php

namespace Platform\Signals\Tools;

use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolResult;
use Platform\Signals\Models\Signal;
use Platform\Signals\Services\SignalEvaluationService;
use Platform\Signals\Tools\Concerns\HandlesSignals;

class ListSignalsTool implements ToolContract, ToolMetadataContract
{
    use HandlesSignals;

    public function getName(): string
    {
        return 'signals.signals.GET';
    }

    public function getDescription(): string
    {
        return 'GET /signals/signals - Ausgelöste Signale (algedonische Alarme) an Knoten. Default: nur bearbeitbare (open/acknowledged, nicht zurückgestellt), schwerste zuerst. '
            . 'Mit id: ein Signal im Detail inkl. Maßnahmen und Kommentaren. Filter: entity_id (+ include_children), status, severity, signal_set_id, signal_template_id, '
            . 'responsible_user_id (Signale, für die ein Agent zuständig ist), assignee_entity_id, unit_entity_id (verantwortliche Einheit), stage (unit | committee | escalated | strategy), committee_entity_id, source, include_snoozed.';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'entity_id' => ['type' => 'integer'],
                'include_children' => ['type' => 'boolean', 'description' => 'Mit entity_id: auch alle Unterknoten.'],
                'status' => ['type' => 'string', 'enum' => Signal::STATUSES],
                'severity' => ['type' => 'string', 'enum' => Signal::SEVERITIES],
                'source' => ['type' => 'string', 'enum' => ['rule', 'inference', 'human', 'migration']],
                'signal_set_id' => ['type' => 'integer'],
                'signal_template_id' => ['type' => 'integer'],
                'responsible_user_id' => ['type' => 'integer'],
                'assignee_entity_id' => ['type' => 'integer'],
                'unit_entity_id' => ['type' => 'integer', 'description' => 'Signale einer verantwortlichen Einheit.'],
                'stage' => ['type' => 'string', 'enum' => ['unit', 'committee', 'escalated', 'strategy']],
                'committee_entity_id' => ['type' => 'integer', 'description' => 'Signale, die in diesem Gremium liegen.'],
                'include_snoozed' => ['type' => 'boolean'],
                'limit' => ['type' => 'integer', 'description' => 'Default 50, max 200.'],
                'offset' => ['type' => 'integer'],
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
            $q = Signal::query()->where('team_id', $team->id)->with(['set:id,title', 'template:id,name,kind', 'responsible:id,name', 'actions']);

            if (! empty($arguments['id'])) {
                $s = $q->find((int) $arguments['id']);

                return $s ? ToolResult::success(['signal' => $this->signalToArray($s, true)]) : ToolResult::error('NOT_FOUND', 'Signal nicht gefunden.');
            }

            if (! empty($arguments['status'])) {
                $q->where('status', $arguments['status']);
            } elseif (empty($arguments['include_snoozed'])) {
                $q->actionable();
            } else {
                $q->whereIn('status', ['open', 'acknowledged']);
            }
            foreach (['severity', 'source', 'signal_set_id', 'signal_template_id', 'responsible_user_id', 'assignee_entity_id', 'unit_entity_id', 'stage', 'committee_entity_id'] as $f) {
                if (! empty($arguments[$f])) {
                    $q->where($f, $arguments[$f]);
                }
            }
            if (! empty($arguments['entity_id'])) {
                $id = (int) $arguments['entity_id'];
                $ids = ! empty($arguments['include_children'])
                    ? array_merge([$id], app(SignalEvaluationService::class)->descendantIds($id))
                    : [$id];
                $q->whereIn('entity_id', $ids);
            }

            $total = (clone $q)->count();
            $limit = min(200, max(1, (int) ($arguments['limit'] ?? 50)));
            $offset = max(0, (int) ($arguments['offset'] ?? 0));
            $signals = $q->orderByRaw("CASE severity WHEN 'algedonic' THEN 0 WHEN 'critical' THEN 1 WHEN 'warning' THEN 2 ELSE 3 END")
                ->orderByDesc('created_at')->skip($offset)->take($limit)->get();

            return ToolResult::success([
                'signals' => $signals->map(fn ($s) => $this->signalToArray($s))->values()->all(),
                'pagination' => ['limit' => $limit, 'offset' => $offset, 'total' => $total, 'returned' => $signals->count(), 'has_more' => $offset + $signals->count() < $total],
                'team_id' => $team->id,
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Laden der Signale: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return array_merge($this->writeMeta(['list', 'algedonic'], true), [
            'output_schema' => [
                'type' => 'object',
                'description' => 'Liste ausgelöster Signale (mit pagination) oder – bei Angabe von id – ein einzelnes Signal im Detail.',
                'properties' => [
                    'signals' => [
                        'type' => 'array',
                        'description' => 'Gefundene Signale (Listenmodus). Jedes Element entspricht signalToArray (Übersicht).',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'id' => ['type' => 'integer', 'description' => 'Signal-ID'],
                                'uuid' => ['type' => 'string', 'description' => 'UUID'],
                                'team_id' => ['type' => 'integer', 'description' => 'Team'],
                                'status' => ['type' => 'string', 'description' => 'open|acknowledged|resolved|dismissed|…'],
                                'severity' => ['type' => 'string', 'description' => 'info|warning|critical|algedonic'],
                                'message' => ['type' => 'string', 'description' => 'Diagnostische Aussage'],
                                'entity_id' => ['type' => ['integer', 'null'], 'description' => 'Betroffener Knoten'],
                                'entity_name' => ['type' => ['string', 'null'], 'description' => 'Name des Knotens'],
                                'source' => ['type' => ['string', 'null'], 'description' => 'rule|inference|human|migration'],
                                'source_type' => ['type' => ['string', 'null'], 'description' => 'Herkunftstyp'],
                                'signal_set_id' => ['type' => ['integer', 'null'], 'description' => 'Set-ID'],
                                'signal_set' => ['type' => ['string', 'null'], 'description' => 'Set-Titel'],
                                'signal_template_id' => ['type' => ['integer', 'null'], 'description' => 'Template-ID'],
                                'template' => ['type' => ['string', 'null'], 'description' => 'Template-Name'],
                                'template_kind' => ['type' => ['string', 'null'], 'description' => 'rule|inference'],
                                'unit_entity_id' => ['type' => ['integer', 'null'], 'description' => 'Verantwortliche Einheit'],
                                'unit_name' => ['type' => ['string', 'null'], 'description' => 'Name der Einheit'],
                                'stage' => ['type' => ['string', 'null'], 'description' => 'unit|committee|escalated|strategy'],
                                'committee_entity_id' => ['type' => ['integer', 'null'], 'description' => 'Gremium-Knoten'],
                                'committee_name' => ['type' => ['string', 'null'], 'description' => 'Name des Gremiums'],
                                'meeting_ref_id' => ['type' => ['integer', 'null'], 'description' => 'Verknüpfte Sitzung'],
                                'due_at' => ['type' => ['string', 'null'], 'description' => 'Fällig (ISO 8601)'],
                                'recipient_node_entity_id' => ['type' => ['integer', 'null'], 'description' => 'Empfänger-Knoten (nächster Verantwortlicher)'],
                                'recipient_node_name' => ['type' => ['string', 'null'], 'description' => 'Name des Empfänger-Knotens'],
                                'recipients' => ['type' => 'array', 'description' => 'Empfänger-Knoten mit Namen.', 'items' => ['type' => 'object', 'properties' => [
                                    'entity_id' => ['type' => 'integer', 'description' => 'Knoten-ID'],
                                    'name' => ['type' => ['string', 'null'], 'description' => 'Name'],
                                ]]],
                                'recipient_user_ids' => ['type' => 'array', 'description' => 'Empfänger-User-IDs.', 'items' => ['type' => 'integer']],
                                'recipient_reason' => ['type' => ['string', 'null'], 'description' => 'Begründung der Zustellung'],
                                'delivered_at' => ['type' => ['string', 'null'], 'description' => 'Zugestellt (ISO 8601)'],
                                'reacted_at' => ['type' => ['string', 'null'], 'description' => 'Erste Reaktion (ISO 8601)'],
                                'escalation_level' => ['type' => 'integer', 'description' => 'Eskalationsstufe'],
                                'escalation_reason' => ['type' => ['string', 'null'], 'description' => 'Eskalationsgrund'],
                                'recurrence_count' => ['type' => 'integer', 'description' => 'Wiederholungen'],
                                'delivery_state' => ['type' => ['string', 'null'], 'description' => 'Zustand im Parlan-Vorgang (null = über Lagebild)'],
                                'delivery_thread' => ['type' => ['string', 'null'], 'description' => 'Parlan-Thread-ID'],
                                'responsible_user_id' => ['type' => ['integer', 'null'], 'description' => 'Zuständiger Agent (Begleiter)'],
                                'responsible' => ['type' => ['string', 'null'], 'description' => 'Name des Agenten'],
                                'assignee_entity_id' => ['type' => ['integer', 'null'], 'description' => 'Zugewiesene Einheit'],
                                'assignee_name' => ['type' => ['string', 'null'], 'description' => 'Name der zugewiesenen Einheit'],
                                'vsm_level' => ['type' => ['string', 'null'], 'description' => 's1–s5, s3_star'],
                                'perspective_entity_id' => ['type' => ['integer', 'null'], 'description' => 'Perspektiv-Knoten'],
                                'current_owner_entity_id' => ['type' => ['integer', 'null'], 'description' => 'Aktueller Owner-Knoten'],
                                'created_by_agent_entity_id' => ['type' => ['integer', 'null'], 'description' => 'Urheber-Agent (Knoten)'],
                                'trigger_metrics' => ['type' => ['object', 'null'], 'description' => 'Auslösende Kennzahlen'],
                                'snooze_until' => ['type' => ['string', 'null'], 'description' => 'Zurückgestellt bis (ISO 8601)'],
                                'deadline_at' => ['type' => ['string', 'null'], 'description' => 'Deadline (ISO 8601)'],
                                'acknowledged_at' => ['type' => ['string', 'null'], 'description' => 'Bestätigt (ISO 8601)'],
                                'resolved_at' => ['type' => ['string', 'null'], 'description' => 'Gelöst (ISO 8601)'],
                                'resolution_note' => ['type' => ['string', 'null'], 'description' => 'Wodurch erledigt'],
                                'resolution_link' => ['type' => ['object', 'null'], 'description' => 'Verweis {type, id} auf Beschluss/Aufgabe'],
                                'dismissed_reason' => ['type' => ['string', 'null'], 'description' => 'Grund beim Verwerfen'],
                                'legacy_organization_signal_id' => ['type' => ['integer', 'null'], 'description' => 'Herkunfts-ID aus der Organisation'],
                                'created_at' => ['type' => ['string', 'null'], 'description' => 'Erstellt (ISO 8601)'],
                            ],
                        ],
                    ],
                    'signal' => [
                        'type' => 'object',
                        'description' => 'Nur bei id: ein Signal im Detail. Wie ein signals-Element plus affected_entity_ids, evidence, actions[] und comments[].',
                        'properties' => [
                            'id' => ['type' => 'integer', 'description' => 'Signal-ID'],
                            'affected_entity_ids' => ['type' => ['array', 'null'], 'description' => 'Weitere betroffene Knoten.', 'items' => ['type' => 'integer']],
                            'evidence' => ['type' => ['object', 'null'], 'description' => 'Belege'],
                            'actions' => ['type' => 'array', 'description' => 'Maßnahmen.', 'items' => ['type' => 'object', 'properties' => [
                                'id' => ['type' => 'integer', 'description' => 'Maßnahmen-ID'],
                                'position' => ['type' => 'integer', 'description' => 'Reihenfolge'],
                                'title' => ['type' => 'string', 'description' => 'Titel'],
                                'description' => ['type' => ['string', 'null'], 'description' => 'Beschreibung'],
                                'status' => ['type' => 'string', 'description' => 'pending|applied|dismissed'],
                                'decision_reason' => ['type' => ['string', 'null'], 'description' => 'Begründung der Entscheidung'],
                                'decided_at' => ['type' => ['string', 'null'], 'description' => 'Entschieden (ISO 8601)'],
                            ]]],
                            'comments' => ['type' => 'array', 'description' => 'Kommentare.', 'items' => ['type' => 'object', 'properties' => [
                                'id' => ['type' => 'integer', 'description' => 'Kommentar-ID'],
                                'parent_id' => ['type' => ['integer', 'null'], 'description' => 'Elternkommentar'],
                                'author' => ['type' => ['string', 'null'], 'description' => 'Autor-Name'],
                                'author_context' => ['type' => ['string', 'null'], 'description' => 'user|agent'],
                                'content' => ['type' => 'string', 'description' => 'Inhalt'],
                                'created_at' => ['type' => ['string', 'null'], 'description' => 'Erstellt (ISO 8601)'],
                            ]]],
                        ],
                    ],
                    'pagination' => ['type' => 'object', 'description' => 'Nur im Listenmodus.', 'properties' => [
                        'limit' => ['type' => 'integer', 'description' => 'Seitengröße'],
                        'offset' => ['type' => 'integer', 'description' => 'Offset'],
                        'total' => ['type' => 'integer', 'description' => 'Gesamtzahl'],
                        'returned' => ['type' => 'integer', 'description' => 'Zurückgegeben'],
                        'has_more' => ['type' => 'boolean', 'description' => 'Weitere vorhanden?'],
                    ]],
                    'team_id' => ['type' => 'integer', 'description' => 'Team-Kontext (Listenmodus).'],
                ],
            ],
        ]);
    }
}
