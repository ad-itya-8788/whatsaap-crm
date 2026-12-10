<?php

namespace App\Services\Automation;

use App\Models\MessageTemplate;
use App\Models\Tag;
use App\Models\User;
use App\Models\WhatsappConfig;
use App\Services\TemplateSendBuilder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FlowGraph
{
    public const TYPES = ['start', 'text', 'buttons', 'list', 'template', 'image', 'video', 'document', 'input',
        'condition', 'delay', 'tag', 'agent', 'handover', 'end'];

    public const TRIGGERS = ['incoming', 'first', 'exact', 'contains', 'button', 'list', 'template_reply', 'manual'];

    public static function validate(array $graph): array
    {
        $graph = Validator::make($graph, [
            'connection_id' => ['nullable', 'integer', 'min:1'],
            'priority' => ['required', 'integer', 'between:1,1000'],
            'fallback' => ['nullable', 'string', 'max:4096'],
            'timeout_minutes' => ['required', 'integer', 'between:1,10080'],
            'trigger' => ['required', 'array:type,value'],
            'trigger.type' => ['required', Rule::in(self::TRIGGERS)],
            'trigger.value' => ['nullable', 'string', 'max:200'],
            'nodes' => ['required', 'array', 'list', 'min:2', 'max:50'],
            'viewport' => ['nullable', 'array:x,y,zoom'],
            'viewport.x' => ['required_with:viewport', 'numeric', 'between:-50000,50000'],
            'viewport.y' => ['required_with:viewport', 'numeric', 'between:-50000,50000'],
            'viewport.zoom' => ['required_with:viewport', 'numeric', 'between:0.16,2.6'],
            'nodes.*' => ['required', 'array:id,type,x,y,config,edges,name'],
            'nodes.*.name' => ['nullable', 'string', 'max:100'],
            'nodes.*.id' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/', 'distinct:strict'],
            'nodes.*.type' => ['required', Rule::in(self::TYPES)],
            'nodes.*.x' => ['required', 'numeric', 'between:-8000,8000'],
            'nodes.*.y' => ['required', 'numeric', 'between:-8000,8000'],
            'nodes.*.config' => ['present', 'array'],
            'nodes.*.edges' => ['present', 'array', 'max:10'],
            'nodes.*.edges.*' => ['required', 'string', 'max:64'],
        ])->validate();

        if (! empty($graph['connection_id']) && ! WhatsappConfig::where('status', 'connected')->find($graph['connection_id'])) {
            self::error('Select a connected WhatsApp account in this workspace.');
        }
        if (in_array($graph['trigger']['type'], ['exact', 'contains'], true) && blank($graph['trigger']['value'] ?? null)) {
            self::error('Enter a keyword for the selected trigger.');
        }
        $nodes = array_column($graph['nodes'], null, 'id');
        $starts = array_filter($nodes, fn ($node) => $node['type'] === 'start');
        if (count($starts) !== 1) {
            self::error('Add exactly one Start node.');
        }
        foreach ($nodes as $id => $node) {
            $config = Validator::make($node['config'], self::rules($node['type']))->validate();
            $ports = self::ports($node['type'], $config);
            $allowedPorts = $node['type'] === 'handover' ? ['next'] : $ports;
            if (array_diff($ports, array_keys($node['edges'])) || array_diff(array_keys($node['edges']), $allowedPorts)) {
                self::error("Connect every output on node $id.");
            }
            foreach ($node['edges'] as $target) {
                if (! isset($nodes[$target]) || $nodes[$target]['type'] === 'start') {
                    self::error("Node $id has an invalid destination.");
                }
            }
            self::validateReferences($node['type'], $config);
            $nodes[$id]['config'] = $config;
        }

        $visiting = $visited = [];
        $walk = function (string $id) use (&$walk, &$visiting, &$visited, $nodes): void {
            if (isset($visiting[$id])) {
                self::error('Remove circular connections. Automations must reach an end or a handover.');
            }
            if (isset($visited[$id])) {
                return;
            }
            $visiting[$id] = true;
            foreach ($nodes[$id]['edges'] as $target) {
                $walk($target);
            }
            unset($visiting[$id]);
            $visited[$id] = true;
        };
        $walk((string) array_key_first($starts));
        if (count($visited) !== count($nodes)) {
            self::error('Connect every node to the Start node.');
        }
        $graph['nodes'] = array_values($nodes);

        return $graph;
    }

    public static function ports(string $type, array $config): array
    {
        return match ($type) {
            'end', 'handover' => [],
            'condition' => ['yes', 'no'],
            'buttons', 'list' => array_column($config['options'] ?? [], 'key'),
            default => ['next'],
        };
    }

    private static function rules(string $type): array
    {
        $text = ['required', 'string', 'max:4096'];
        $variable = ['required', 'string', 'regex:/\A[A-Za-z_][A-Za-z0-9_]{0,39}\z/'];
        return match ($type) {
            'text' => ['text' => $text],
            'buttons', 'list' => [
                'text' => ['required', 'string', 'max:1024'],
                'label' => [$type === 'list' ? 'required' : 'nullable', 'string', 'max:20'],
                'options' => ['required', 'array', 'list', 'min:1', $type === 'buttons' ? 'max:3' : 'max:10'],
                'options.*' => ['array:key,title,description'],
                'options.*.key' => ['required', 'string', 'regex:/\A[A-Za-z][A-Za-z0-9_-]{0,24}\z/', 'distinct:strict'],
                'options.*.title' => ['required', 'string', $type === 'buttons' ? 'max:20' : 'max:24'],
                'options.*.description' => ['nullable', 'string', 'max:72'],
            ],
            'template' => [
                'template_id' => ['required', 'integer'],
                'body' => ['nullable', 'array', 'max:30'], 'body.*' => $text,
                'header' => ['nullable', 'array', 'max:10'], 'header.*' => $text,
                'buttons' => ['nullable', 'array', 'max:10'], 'buttons.*' => $text,
            ],
            'image', 'video', 'document' => ['url' => ['required', 'url:https', 'max:2048'], 'text' => ['nullable', 'string', 'max:1024']],
            'input' => ['key' => [...$variable, 'not_in:name,phone'], 'text' => ['nullable', 'string', 'max:4096']],
            'condition' => ['key' => $variable, 'operator' => ['required', 'in:equals,contains,exists'], 'value' => ['nullable', 'string', 'max:1024']],
            'delay' => ['seconds' => ['required', 'integer', 'between:1,86400']],
            'tag' => ['tag_id' => ['required', 'integer']],
            'agent' => ['agent_id' => ['required', 'integer']],
            'handover' => ['agent_id' => ['required', 'integer']],
            default => [],
        };
    }

    private static function validateReferences(string $type, array $config): void
    {
        if ($type === 'condition' && $config['operator'] !== 'exists' && blank($config['value'] ?? null)) {
            self::error('Enter a comparison value for the condition.');
        }
        if ($type === 'template') {
            $template = MessageTemplate::approved()->find($config['template_id']);
            if (! $template || ($template->mediaHeaderType() && ! $template->hasStoredHeaderMedia())) {
                self::error('Template nodes need an approved workspace template and any required stored header media.');
            }
            try {
                app(TemplateSendBuilder::class)->validateParameters($template, [
                    'body' => $config['body'] ?? [],
                    'header_params' => $config['header'] ?? null,
                    'button_params' => $config['buttons'] ?? [],
                ]);
            } catch (\RuntimeException) {
                self::error('Fill the required body, header and button parameters for the selected template.');
            }
        }
        if ($type === 'tag' && ! Tag::find($config['tag_id'])) {
            self::error('Select a tag from this workspace.');
        }
        if (in_array($type, ['agent', 'handover'], true)) {
            $agent = User::query()->inWorkspace(\App\Support\AccountContext::currentOwnerId())->find($config['agent_id']);
            if (! $agent?->is_active || ! $agent->hasModuleAccess('inbox')) {
                self::error('Select an active workspace member with Inbox access.');
            }
        }
    }

    private static function error(string $message): never
    {
        throw ValidationException::withMessages(['graph' => $message]);
    }
}
