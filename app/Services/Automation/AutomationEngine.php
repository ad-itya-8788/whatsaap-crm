<?php

namespace App\Services\Automation;

use App\Jobs\RunAutomation;
use App\Models\AutomationEvent;
use App\Models\AutomationFlow;
use App\Models\AutomationSession;
use App\Models\AutomationVersion;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\Tag;
use App\Models\User;
use App\Models\WhatsappConfig;
use App\Services\ConversationAssignmentService;
use App\Services\MessagingService;
use App\Support\AccountContext;
use App\Support\InteractiveMessage;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class AutomationEngine
{
    public function __construct(private MessagingService $messaging, private ConversationAssignmentService $assignments) {}

    // CRM aur queue ek transaction mein commit hote hain.
    public static function enqueue(RunAutomation $job, int $seconds = 0): void
    {
        if ((config('queue.connections.database.connection') ?: DB::getDefaultConnection()) !== DB::getDefaultConnection()) {
            throw new \LogicException('Automation requires the database queue on the CRM connection.');
        }

        app(Dispatcher::class)->dispatch($job->onConnection('database')->beforeCommit()->delay($seconds ?: null));
    }

    public static function signal(int $owner): void
    {
        if (! in_array(config('broadcasting.default'), ['reverb', 'pusher'], true)) {
            return;
        }
        DB::afterCommit(function () use ($owner): void {
            try {
                if (Cache::add("automations:signal:$owner", true, 2)) {
                    event(new \App\Events\AutomationChanged($owner));
                }
            } catch (\Throwable $error) {
                \App\Support\BackendExceptionLog::write($error, __METHOD__);
            }
        });
    }

    public static function receives(int $conversation, int $connection): bool
    {
        return AutomationSession::where('conversation_id', $conversation)->where('slot', 1)->exists()
            || AutomationFlow::where('active', true)->whereNotNull('published_version_id')->where('trigger_type', '!=', 'manual')
                ->where(fn ($query) => $query->whereNull('connection_id')->orWhere('connection_id', $connection))->exists();
    }

    public function run(RunAutomation $job, User $owner): string
    {
        return DB::transaction(function () use ($job, $owner): string {
            $conversation = Conversation::query()->lockForUpdate()->find($job->conversation);
            $sender = WhatsappConfig::where('status', 'connected')->find($job->whatsappConnection);
            $incoming = $job->inbound ? Message::where('conversation_id', $job->conversation)
                ->where('sender_type', 'customer')->find($job->inbound) : null;
            if (! $conversation || ($job->inbound && ! $incoming)) {
                return 'handled';
            }
            $session = AutomationSession::where('conversation_id', $conversation->id)->where('slot', 1)->lockForUpdate()->first();
            if ($job->session && (! $session || $session->id !== $job->session || (int) $session->step !== $job->step)) {
                return 'handled';
            }
            if (! $owner->hasModuleAccess('automations') || ! $sender
                || ($session && $session->phone_number_id !== (string) $sender->phone_number_id)) {
                if ($session && $session->status !== 'handover') {
                    $this->finish($session, 'terminated', 'automation_or_sender_unavailable');
                }
                return $session ? 'handled' : 'unmatched';
            }
            if ($incoming && (($incoming->meta['phone_number_id'] ?? null) !== (string) $sender->phone_number_id
                || AutomationEvent::where('inbound_id', $incoming->id)->exists())) {
                return 'handled';
            }
            if ($session?->expires_at?->isPast()) {
                $this->finish($session, 'expired', 'session_expired');
                $session = null;
            }
            if ($session?->status === 'handover') {
                return 'handled';
            }
            if ($incoming && $session && (int) $session->last_inbound_id >= $incoming->id) {
                $this->record($session, 'ignored', 'out_of_order_inbound', $incoming->id);
                return 'handled';
            }
            if ($session?->status === 'sending') {
                if (! $this->outboundReady($session, $incoming === null)) {
                    return $incoming ? 'busy' : 'handled';
                }
                if (! $session->slot) {
                    return 'handled';
                }
            }
            if ($session?->status === 'delayed') {
                if ($incoming || (int) ($session->state['due'] ?? 0) > now()->timestamp) {
                    return 'handled';
                }
                $session->update(['status' => 'active', 'state' => null]);
            }

            if ($incoming) {
                if (! $session) {
                    if ($conversation->assigned_agent_id || $conversation->status === 'closed' || $this->isGeneratedReply($incoming)) {
                        return 'handled';
                    }
                    $version = $this->match($conversation, $sender, $incoming);
                    if (! $version) {
                        $this->record(null, 'unmatched', inbound: $incoming->id);
                        return 'unmatched';
                    }
                    $session = $this->open($conversation, $sender, $version);
                }
                $session->update(['last_inbound_id' => $incoming->id]);
                $this->record($session, 'inbound', inbound: $incoming->id);
                if ($session->step >= 150) {
                    $this->finish($session, 'failed', 'step_limit');
                    return 'handled';
                }
                if ($session->status === 'waiting') {
                    if (! $this->acceptInput($session, $incoming)) {
                        $this->record($session, 'ignored', 'unexpected_or_expired_reply');
                        $fallback = $session->version->graph['fallback'] ?? null;
                        if (filled($fallback) && ($session->state['last_fallback'] ?? 0) < now()->subSeconds(15)->timestamp) {
                            $state = $session->state;
                            $state['last_fallback'] = now()->timestamp;
                            try {
                                $text = $this->render($fallback, $this->variables($session, $conversation), 4096);
                                $this->step($session);
                                $this->queueMessage($session, $conversation, $sender, [
                                    'content_type' => 'text', 'content_text' => $text,
                                ], ['status' => 'waiting', 'node' => $session->node, 'state' => $state]);
                            } catch (\DomainException|\App\Exceptions\MessagingException) {
                                $this->record($session, 'failed', 'fallback_unavailable');
                            }
                        }

                        return 'handled';
                    }
                }
            }
            if ($session?->status === 'active') {
                $this->advance($session, $conversation, $sender, $owner);
            }

            return 'handled';
        }, 3);
    }

    public function start(int $conversationId, AutomationFlow $flow): AutomationSession
    {
        return DB::transaction(function () use ($conversationId, $flow): AutomationSession {
            $conversation = Conversation::lockForUpdate()->findOrFail($conversationId);
            $flow = AutomationFlow::lockForUpdate()->findOrFail($flow->id);
            abort_unless($flow->active && $flow->published, 422, 'Activate a published flow before starting it.');
            abort_if(AutomationSession::where('conversation_id', $conversation->id)->where('slot', 1)->exists(), 409, 'This conversation already has an active or held session.');
            $sender = WhatsappConfig::where('status', 'connected')->when($flow->connection_id, fn ($query, $id) => $query->whereKey($id))->first();
            abort_unless($sender, 422, 'Connect a WhatsApp account first.');
            $session = $this->open($conversation, $sender, $flow->published);
            $this->record($session, 'manual_start');
            $this->schedule($session);

            return $session;
        }, 3);
    }

    public function manage(AutomationSession $session, string $action): void
    {
        DB::transaction(function () use ($session, $action): void {
            Conversation::lockForUpdate()->findOrFail($session->conversation_id);
            $session = AutomationSession::lockForUpdate()->findOrFail($session->id);
            abort_unless($session->slot, 409, 'This session has already ended.');
            if ($action === 'terminate') {
                $this->finish($session, 'terminated', 'operator_terminated');
                return;
            }
            abort_unless($session->status === 'handover' && $session->node, 409, 'This session has no resumable step.');
            $previous = $session->state['resume'] ?? ['status' => 'active', 'node' => $session->node, 'state' => null];
            $session->update($previous + ['expires_at' => now()->addMinutes($session->version->graph['timeout_minutes'])]);
            $this->record($session, 'resume');
            $this->schedule($session, max(0, (int) ($session->state['due'] ?? 0) - now()->timestamp));
        }, 3);
    }

    // Agent ke reply se bot hold par jata hai, isi chat lock ke andar.
    public function humanReply(Conversation $conversation, int $connection): void
    {
        if (! self::receives((int) $conversation->id, $connection)) {
            return;
        }
        Conversation::lockForUpdate()->findOrFail($conversation->id);
        $session = AutomationSession::where('conversation_id', $conversation->id)->where('slot', 1)->lockForUpdate()->first();
        if (! $session || $session->status === 'handover') {
            return;
        }
        $resume = ['status' => $session->status, 'node' => $session->node, 'state' => $session->state];
        if ($session->status === 'sending') {
            $outbound = Message::find($session->state['outbound'] ?? null);
            $resume = $outbound?->message_id ? $session->state['after'] : ['status' => 'active', 'node' => $session->node, 'state' => null];
            if ($outbound?->status === 'pending') {
                $resume = $session->state['after'];
            }
        }
        $this->cancelOutbound($session);
        $session->update(['status' => 'handover', 'node' => $resume['node'], 'state' => ['resume' => $resume], 'expires_at' => null]);
        $this->record($session, 'handover', 'human_reply');
    }

    public function submit(Message $message, \Closure $send): array
    {
        return DB::transaction(function () use ($message, $send): array {
            Conversation::lockForUpdate()->findOrFail($message->conversation_id);
            $session = AutomationSession::find($message->meta['automation_session_id'] ?? null);
            $owner = User::find($message->owner_id);
            if (! $session || $session->status !== 'sending' || $session->expires_at?->isPast()
                || (int) ($session->state['outbound'] ?? 0) !== $message->id
                || ! $owner?->is_active || ! $owner->hasModuleAccess('automations')) {
                throw new \App\Exceptions\MessagingException('Automation message was cancelled before submission.', 409, errorCode: 'automation_cancelled');
            }

            return $send();
        });
    }

    public function notifyOutbound(Message $message): void
    {
        $session = AutomationSession::find($message->meta['automation_session_id'] ?? null);
        if ($session?->status === 'sending' && (int) ($session->state['outbound'] ?? 0) === $message->id) {
            $this->schedule($session);
        }
    }

    public function jobFailed(RunAutomation $job): void
    {
        DB::transaction(function () use ($job): void {
            Conversation::lockForUpdate()->find($job->conversation);
            $session = AutomationSession::where('conversation_id', $job->conversation)->where('slot', 1)->first();
            if ($job->session && $session?->id === $job->session && (int) $session->step === $job->step && $session->status !== 'handover') {
                $this->finish($session, 'failed', 'worker_retries_exhausted');
            } elseif ($job->inbound && ! AutomationEvent::where('inbound_id', $job->inbound)->exists()) {
                $this->record($session, 'failed', 'inbound_worker_retries_exhausted', $job->inbound);
            }
        });
    }

    public function expireDue(): void
    {
        AutomationSession::withoutGlobalScope('account')->where('slot', 1)->where('expires_at', '<=', now())
            ->select(['id', 'owner_id', 'conversation_id'])->chunkById(100, function ($sessions): void {
                foreach ($sessions as $row) {
                    AccountContext::runFor((int) $row->owner_id, fn () => DB::transaction(function () use ($row): void {
                        Conversation::lockForUpdate()->find($row->conversation_id);
                        $session = AutomationSession::find($row->id);
                        if ($session?->slot && $session->expires_at?->isPast()) {
                            $this->finish($session, 'expired', 'session_expired');
                        }
                    }, 3));
                }
            });
    }

    private function match(Conversation $conversation, WhatsappConfig $sender, Message $incoming): ?AutomationVersion
    {
        $flows = AutomationFlow::where('active', true)->whereNotNull('published_version_id')->where('trigger_type', '!=', 'manual')
            ->where(fn ($query) => $query->whereNull('connection_id')->orWhere('connection_id', $sender->id))
            ->orderBy('priority')->orderBy('id')->get(['id', 'published_version_id', 'trigger_type', 'trigger_value']);
        $text = Str::lower(trim((string) $incoming->content_text));
        $id = $incoming->interactive_reply_id ?? data_get($incoming->meta, 'button.payload');
        $first = null;
        foreach ($flows as $flow) {
            $value = trim($flow->trigger_value ?? '');
            $matches = match ($flow->trigger_type) {
                'incoming' => true,
                'first' => $first ??= ! Message::where('conversation_id', $conversation->id)->where('sender_type', 'customer')->where('id', '<', $incoming->id)->exists(),
                'exact' => $incoming->content_type === 'text' && $text === Str::lower($value),
                'contains' => $incoming->content_type === 'text' && str_contains($text, Str::lower($value)),
                'button' => data_get($incoming->meta, 'interactive.type') === 'button_reply' && ($value === '' || $value === $id),
                'list' => data_get($incoming->meta, 'interactive.type') === 'list_reply' && ($value === '' || $value === $id),
                'template_reply' => $incoming->content_type === 'button' && filled($id) && ($value === '' || $value === $id),
                default => false,
            };
            if ($matches) {
                $current = AutomationFlow::where('active', true)->where('published_version_id', $flow->published_version_id)
                    ->lockForUpdate()->find($flow->id);
                if ($current) {
                    return AutomationVersion::find($flow->published_version_id);
                }
            }
        }

        return null;
    }

    private function open(Conversation $conversation, WhatsappConfig $sender, AutomationVersion $version): AutomationSession
    {
        $start = collect($version->graph['nodes'])->firstWhere('type', 'start');
        $session = AutomationSession::create([
            'conversation_id' => $conversation->id, 'connection_id' => $sender->id,
            'phone_number_id' => (string) $sender->phone_number_id, 'version_id' => $version->id,
            'status' => 'active', 'slot' => 1, 'node' => $start['id'], 'variables' => [],
            'expires_at' => now()->addMinutes($version->graph['timeout_minutes']),
        ]);
        $session->setRelation('version', $version);
        $this->record($session, 'started');

        return $session;
    }

    private function isGeneratedReply(Message $message): bool
    {
        return str_starts_with((string) $message->interactive_reply_id, 'wa_');
    }

    private function acceptInput(AutomationSession $session, Message $message): bool
    {
        $state = $session->state ?? [];
        $target = null;
        $port = 'next';
        if (isset($state['choices'])) {
            $reply = $message->interactive_reply_id ?? '';
            $target = $state['choices'][$reply] ?? null;
            $port = $state['choice_ports'][$reply] ?? null;
        } elseif (isset($state['input']) && $message->content_type === 'text' && filled($message->content_text)) {
            $variables = $session->variables ?? [];
            $variables[$state['input']] = Str::limit(trim($message->content_text), 1024, '');
            $session->variables = $variables;
            $target = $state['next'];
        }
        if (! $target) {
            return false;
        }
        if ($port !== null) {
            $this->record($session, 'branch', 'branch:'.$port);
        }
        $session->update([
            'status' => 'active', 'node' => $target, 'state' => null,
            'expires_at' => now()->addMinutes($session->version->graph['timeout_minutes']),
        ]);

        return true;
    }

    private function advance(AutomationSession $session, Conversation $conversation, WhatsappConfig $sender, User $owner): void
    {
        $nodes = array_column($session->version->graph['nodes'], null, 'id');
        for ($index = 0; $index < 50 && $session->status === 'active'; $index++) {
            $node = $nodes[$session->node] ?? null;
            if (! $node || $session->step >= 150) {
                $this->finish($session, 'failed', 'invalid_node_or_step_limit');
                return;
            }
            $this->step($session);
            try {
                DB::transaction(fn () => $this->execute($session, $conversation, $sender, $owner, $node));
            } catch (\Illuminate\Database\QueryException $failure) {
                throw $failure;
            } catch (\Throwable $failure) {
                $reason = match (true) {
                    $failure instanceof \App\Exceptions\MessagingException && $failure->status < 500 => 'message_validation_or_service_window',
                    $failure instanceof \Illuminate\Validation\ValidationException => 'invalid_rendered_parameters',
                    $failure instanceof \DomainException => $failure->getMessage(),
                    $failure instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface => 'workspace_resource_unavailable',
                    default => 'node_execution_failed',
                };
                $this->finish($session->refresh(), 'failed', $reason);
                return;
            }
        }
        if ($session->status === 'active') {
            $this->finish($session, 'failed', 'step_limit');
        }
    }

    private function execute(AutomationSession $session, Conversation $conversation, WhatsappConfig $sender, User $owner, array $node): void
    {
        $config = $node['config'];
        $next = $node['edges']['next'] ?? null;
        $type = $node['type'];
        $vars = fn () => $this->variables($session, $conversation);
        $after = ['status' => 'active', 'node' => $next, 'state' => null];

        switch ($type) {
            case 'end':
                $conversation->update(['status' => 'closed', 'closed_at' => now()]);
                DB::afterCommit(fn () => app(\App\Services\RealtimeBroadcaster::class)->conversationUpdated($conversation));
                $this->finish($session, 'completed');
                return;
            case 'handover':
                $this->assignments->assign($conversation, (int) $config['agent_id'], $owner);
                $session->update(['status' => 'handover', 'node' => $next, 'state' => null, 'expires_at' => null]);
                $this->record($session, 'handover');
                return;
            case 'agent':
                $this->assignments->assign($conversation, (int) $config['agent_id'], $owner);
                break;
            case 'tag':
                $tag = Tag::find($config['tag_id']) ?? throw new \DomainException('tag_unavailable');
                $conversation->contact->tags()->syncWithoutDetaching([$tag->id]);
                break;
            case 'condition':
                $port = $this->condition($config, $vars()) ? 'yes' : 'no';
                $next = $node['edges'][$port];
                $this->record($session, 'branch', 'branch:'.$port);
                break;
            case 'delay':
                $seconds = (int) $config['seconds'];
                $this->record($session, 'delayed');
                $session->update([
                    'status' => 'delayed', 'node' => $next, 'state' => ['due' => now()->addSeconds($seconds)->timestamp],
                    'expires_at' => now()->addSeconds($seconds)->addMinutes($session->version->graph['timeout_minutes']),
                ]);
                $this->schedule($session, $seconds);
                return;
            case 'input':
                $after = ['status' => 'waiting', 'node' => $node['id'], 'state' => ['input' => $config['key'], 'next' => $next]];
                if (blank($config['text'] ?? null)) {
                    $session->update($after);
                    $this->record($session, 'waiting');
                    return;
                }
                $this->queueMessage($session, $conversation, $sender, [
                    'content_type' => 'text', 'content_text' => $this->render($config['text'], $vars(), 4096),
                ], $after);
                return;
            case 'text':
                $this->queueMessage($session, $conversation, $sender, ['content_type' => 'text', 'content_text' => $this->render($config['text'], $vars(), 4096)], $after);
                return;
            case 'buttons':
            case 'list':
                $payload = $this->interactive($node, $vars(), $choices, $choicePorts);
                $this->queueMessage($session, $conversation, $sender, [
                    'content_type' => 'interactive', 'content_text' => $payload['body'], 'interactive_payload' => $payload,
                ], ['status' => 'waiting', 'node' => $node['id'], 'state' => ['choices' => $choices, 'choice_ports' => $choicePorts]]);
                return;
            case 'image':
            case 'video':
            case 'document':
                $text = $this->render($config['text'] ?? '', $vars(), 1024);
                $media = ['link' => $config['url']] + ($text === '' ? [] : ['caption' => $text]);
                $this->queueMessage($session, $conversation, $sender, [
                    'content_type' => $type, 'content_text' => $text, 'payload' => ['type' => $type, $type => $media],
                    'meta' => ['external_media_url' => $config['url']],
                ], $after);
                return;
            case 'template':
                $template = MessageTemplate::approved()->find($config['template_id']) ?? throw new \DomainException('template_unavailable');
                $params = $this->templateParameters($config, $vars());
                $this->queueMessage($session, $conversation, $sender, [
                    'content_type' => 'template', 'template_name' => $template->name, 'template_language' => $template->language,
                    'template_params' => $params['body'], 'header_params' => $params['header_params'], 'button_params' => $params['button_params'],
                ], $after, $template);
                return;
        }

        $this->record($session, 'node');
        $session->update(['node' => $next]);
    }

    private function condition(array $config, array $variables): bool
    {
        $value = $variables[$config['key']] ?? null;
        return match ($config['operator']) {
            'exists' => filled($value),
            'contains' => $value !== null && str_contains(Str::lower($value), Str::lower($config['value'] ?? '')),
            default => $value !== null && Str::lower($value) === Str::lower($config['value'] ?? ''),
        };
    }

    public function simulate(array $graph, array $input): array
    {
        $started = hrtime(true);
        if (isset($input['incoming']) && in_array($graph['trigger']['type'], ['exact', 'contains'], true)) {
            $text = Str::lower(trim($input['incoming']));
            $keyword = Str::lower(trim($graph['trigger']['value']));
            $matched = $graph['trigger']['type'] === 'exact' ? $text === $keyword : str_contains($text, $keyword);
            if (! $matched) {
                return ['steps' => [], 'waiting' => null, 'variables' => [], 'duration_ms' => (hrtime(true) - $started) / 1e6, 'matched' => false];
            }
        }
        $nodes = array_column($graph['nodes'], null, 'id');
        $node = collect($nodes)->firstWhere('type', 'start');
        $values = ['name' => $input['name'] ?? null, 'phone' => $input['phone'] ?? null];
        $replies = $input['replies'] ?? [];
        $steps = [];
        $waiting = null;
        while ($node) {
            $config = $node['config'];
            $type = $node['type'];
            $next = $node['edges']['next'] ?? null;
            $step = ['node' => $node['id'], 'type' => $type, 'branch' => $next ? 'next' : null];
            try {
                if (filled($config['text'] ?? null)) {
                    $step['text'] = $this->render($config['text'], $values, in_array($type, ['buttons', 'list', 'image', 'video', 'document'], true) ? 1024 : 4096);
                }
                if (in_array($type, ['buttons', 'list'], true)) {
                    $payload = $this->interactive($node, $values, $choices);
                    $rendered = $type === 'buttons' ? $payload['buttons'] : $payload['sections'][0]['rows'];
                    $step['options'] = array_map(fn ($configured, $option) => array_merge($configured, [
                        'title' => $option['title'], 'description' => $option['description'] ?? null,
                    ]), $config['options'], $rendered);
                    $reply = array_shift($replies);
                    $next = $node['edges'][$reply ?? ''] ?? null;
                    $step['branch'] = $next ? $reply : null;
                    $step['reply'] = $next ? collect($step['options'])->firstWhere('key', $reply)['title'] : null;
                    if (! $next) {
                        $waiting = ['type' => 'choice', 'options' => $step['options']];
                    }
                } elseif ($type === 'input') {
                    $reply = array_shift($replies);
                    if (blank($reply)) {
                        $waiting = ['type' => 'text', 'key' => $config['key']];
                        $next = null;
                    } else {
                        $values[$config['key']] = $reply;
                        $step['reply'] = $reply;
                    }
                } elseif ($type === 'condition') {
                    $step['branch'] = $this->condition($config, $values) ? 'yes' : 'no';
                    $next = $node['edges'][$step['branch']];
                } elseif ($type === 'template') {
                    $template = MessageTemplate::approved()->findOrFail($config['template_id']);
                    $params = $this->templateParameters($config, $values);
                    try {
                        app(\App\Services\TemplateSendBuilder::class)->validateParameters($template, $params);
                    } catch (\RuntimeException) {
                        throw new \DomainException('invalid_rendered_parameters');
                    }
                    $step['text'] = \App\Services\TemplateSendBuilder::renderText($template->body_text, $params['body']);
                    $step['template'] = $template->name.' ('.$template->language.')';
                } elseif ($type === 'delay') {
                    $step['seconds'] = $config['seconds'];
                } elseif ($type === 'handover') {
                    $next = null;
                }
                $step['target'] = $next;
                $step['status'] = $waiting ? 'waiting' : ($type === 'handover' ? 'handover' : 'completed');
            } catch (\DomainException|\Illuminate\Validation\ValidationException $failure) {
                $step['status'] = 'failed';
                $step['branch'] = null;
                $step['error'] = $failure instanceof \DomainException ? $failure->getMessage() : 'invalid_rendered_parameters';
                $steps[] = $step;

                return ['steps' => $steps, 'waiting' => null, 'variables' => $values,
                    'duration_ms' => (hrtime(true) - $started) / 1e6, 'matched' => true, 'error' => $step['error']];
            }
            $steps[] = $step;
            $node = $nodes[$next] ?? null;
        }

        return ['steps' => $steps, 'waiting' => $waiting, 'variables' => $values,
            'duration_ms' => (hrtime(true) - $started) / 1e6, 'matched' => true];
    }

    private function templateParameters(array $config, array $values): array
    {
        $render = fn (array $fields) => array_map(fn ($value) => $this->render($value, $values, 1024), $fields);

        return [
            'body' => $render($config['body'] ?? []),
            'header_params' => isset($config['header']) ? $render($config['header']) : null,
            'button_params' => $render($config['buttons'] ?? []),
        ];
    }

    private function interactive(array $node, array $vars, ?array &$choices, ?array &$choicePorts = null): array
    {
        $config = $node['config'];
        $kind = $node['type'];
        $choices = [];
        $choicePorts = [];
        $options = [];
        $token = Str::random(13);
        foreach ($config['options'] as $index => $option) {
            $id = 'wa_'.$token.'_'.$index;
            $options[] = ['id' => $id, 'title' => $this->render($option['title'], $vars, $kind === 'buttons' ? 20 : 24)]
                + ($kind === 'list' ? ['description' => $this->render($option['description'] ?? '', $vars, 72)] : []);
            $choices[$id] = $node['edges'][$option['key']];
            $choicePorts[$id] = $option['key'];
        }
        $payload = ['kind' => $kind, 'body' => $this->render($config['text'], $vars, 1024)]
            + ($kind === 'buttons' ? ['buttons' => $options] : [
                'button_label' => $this->render($config['label'], $vars, 20), 'sections' => [['rows' => $options]],
            ]);
        InteractiveMessage::validate($payload)->validate();

        return $payload;
    }

    private function variables(AutomationSession $session, Conversation $conversation): array
    {
        $conversation->loadMissing('contact');
        return ['name' => $conversation->contact?->name, 'phone' => $conversation->contact?->phone] + ($session->variables ?? []);
    }

    private function render(string $text, array $variables, int $max): string
    {
        $rendered = preg_replace_callback('/\{\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*\}\}/', function ($match) use ($variables) {
            if (blank($variables[$match[1]] ?? null)) {
                throw new \DomainException('required_variable_missing');
            }
            return (string) $variables[$match[1]];
        }, $text);

        if (mb_strlen($rendered) > $max) {
            throw new \DomainException('rendered_message_too_long');
        }

        return $rendered;
    }

    private function queueMessage(AutomationSession $session, Conversation $conversation, WhatsappConfig $sender, array $payload, array $after, ?MessageTemplate $template = null): void
    {
        $payload['meta'] = ($payload['meta'] ?? []) + ['source' => 'automation', 'automation_session_id' => $session->id];
        $message = $this->messaging->send($conversation, $payload + [
            'sender_type' => 'bot', 'idempotency_key' => "automation:{$session->id}:{$session->step}",
        ], null, $template, $sender, queued: true);
        $session->update(['status' => 'sending', 'state' => ['outbound' => $message->id, 'after' => $after, 'polls' => 0]]);
        $this->record($session, 'queued', outbound: $message->id);
        $this->schedule($session, 35);
    }

    private function outboundReady(AutomationSession $session, bool $reconcile): bool
    {
        $state = $session->state;
        $message = Message::find($state['outbound'] ?? null);
        if ($message?->message_id && in_array($message->status, ['sent', 'delivered', 'read'], true)) {
            $this->record($session, 'sent', outbound: $message->id);
            $session->update($state['after']);
            return true;
        }
        if ($message && in_array($message->status, ['queued', 'sending'], true) && ($state['polls'] ?? 0) < 12) {
            if ($reconcile) {
                $state['polls']++;
                $session->update(['state' => $state]);
                $this->schedule($session, 35);
            }
            return false;
        }
        $this->finish($session, 'failed', $message?->status === 'pending' ? 'provider_outcome_unconfirmed' : 'message_delivery_failed');

        return true;
    }

    private function step(AutomationSession $session): void
    {
        $session->increment('step');
    }

    private function schedule(AutomationSession $session, int $seconds = 0): void
    {
        self::enqueue(new RunAutomation((int) $session->owner_id, (int) $session->conversation_id, (int) $session->connection_id,
            session: (int) $session->id, step: (int) $session->step), $seconds);
    }

    private function finish(AutomationSession $session, string $status, ?string $reason = null): void
    {
        $outbound = $session->state['outbound'] ?? null;
        $this->cancelOutbound($session);
        $session->update(['status' => $status, 'slot' => null, 'expires_at' => null, 'state' => null]);
        $this->record($session, $status, $reason, outbound: $outbound);
    }

    private function cancelOutbound(AutomationSession $session): void
    {
        if ($session->status === 'sending' && isset($session->state['outbound'])) {
            Message::whereKey($session->state['outbound'])->whereIn('status', ['queued', 'sending'])->whereNull('message_id')
                ->update(['status' => 'cancelled', 'queue_retry_data' => null, 'queue_processed_at' => now()]);
        }
    }

    private function record(?AutomationSession $session, string $event, ?string $reason = null, ?int $inbound = null, ?int $outbound = null): void
    {
        AutomationEvent::create([
            'session_id' => $session?->id, 'event' => $event, 'node' => $session?->node, 'reason' => $reason,
            'inbound_id' => $inbound, 'outbound_id' => $outbound,
        ]);
        if ($session && ! in_array($event, ['unmatched', 'inbound', 'node'], true)) {
            self::signal((int) $session->owner_id);
        }
    }
}
