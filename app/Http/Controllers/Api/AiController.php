<?php

// Ye AI setup, playground, reply drafts, auto-reply controls, knowledge base aur usage reports handle karta hai.

namespace App\Http\Controllers\Api;

use App\Exceptions\AiException;
use App\Http\Controllers\Controller;
use App\Models\AiConfig;
use App\Models\AiKnowledgeDocument;
use App\Models\AiUsageLog;
use App\Models\Conversation;
use App\Services\AiConfigService;
use App\Services\AiKnowledgeService;
use App\Services\AiProviderService;
use App\Services\AiService;
use App\Services\ConversationAssignmentService;
use App\Support\AccountContext;
use App\Support\BackendExceptionLog;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AiController extends Controller
{
    // AI setup handle karta hai.
    public function __construct(
        private AiConfigService $configs,
        private AiProviderService $providers,
        private AiKnowledgeService $knowledge,
        private AiService $ai,
        private ConversationAssignmentService $assignments,
    ) {}

    // AI configuration fetch karta hai.
    public function config(Request $request): JsonResponse
    {
        try {
            $config = $this->configs->publicConfig();

            return response()->json($request->user()->hasModuleAccess('ai_agents')
                ? $config
                : array_intersect_key($config, array_flip(['is_active', 'auto_reply_enabled'])));
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // AI configuration save karta hai.
    public function saveConfig(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'provider' => ['required', 'in:openai,anthropic,openai_compatible'],
                'model' => ['required', 'string', 'max:120'],
                'base_url' => ['nullable', 'string', 'max:255'],
                'api_key' => ['required', 'string'],
                'embeddings_api_key' => ['nullable', 'string'],
                'system_prompt' => ['nullable', 'string'],
                'is_active' => ['nullable', 'boolean'],
                'auto_reply_enabled' => ['sometimes', 'boolean'],
                'auto_reply_max_per_conversation' => ['sometimes', 'integer', 'min:1', 'max:50'],
                'handoff_agent_id' => ['sometimes', 'nullable', 'integer', Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->where(fn ($account) => $account->where('id', AccountContext::currentOwnerId())->orWhere('owner_id', AccountContext::currentOwnerId())))],
            ]);

            $current = $this->configs->current();
            $this->validateSavedKeys($data, $current);
            if ($data['api_key'] === AiConfigService::MASK && ! $current?->api_key) {
                throw ValidationException::withMessages(['api_key' => 'Enter an API key before saving.']);
            }

            $config = $this->configs->save($data, $request->user()->id);

            return response()->json($this->configs->publicConfig() + ['saved' => $config->id]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // AI configuration hata deta hai.
    public function deleteConfig(): JsonResponse
    {
        try {
            $this->configs->delete();

            return response()->json(['ok' => true]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // AI connection test karta hai.
    public function testConfig(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'provider' => ['required', 'in:openai,anthropic,openai_compatible'],
                'model' => ['required', 'string', 'max:120'],
                'base_url' => ['nullable', 'string', 'max:255'],
                'api_key' => ['required', 'string'],
            ]);

            $current = $this->configs->current();
            $this->validateSavedKeys($data, $current);
            $settings = $this->configs->settings($current);
            if ($data['api_key'] === AiConfigService::MASK) {
                $data['api_key'] = $settings['api_key'] ?? '';
            }
            $settings = array_merge($settings, $data);

            try {
                $result = $this->providers->generate($settings, [
                    ['role' => 'user', 'content' => 'Reply with exactly: OK'],
                ], ['max_tokens' => 16]);

                return response()->json(['ok' => true, 'reply' => $result['content'], 'model' => $result['model']]);
            } catch (AiException $exception) {
                BackendExceptionLog::write($exception, __METHOD__);

                return $this->aiError($exception);
            }
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Playground prompt ka response deta hai.
    public function playground(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'messages' => ['required', 'array', 'min:1', 'max:20'],
                'messages.*.role' => ['required', 'in:user,assistant'],
                'messages.*.content' => ['required', 'string', 'max:4000'],
            ]);

            try {
                return response()->json($this->ai->playground($data['messages'], $request->user()->id));
            } catch (AiException $exception) {
                BackendExceptionLog::write($exception, __METHOD__);

                return $this->aiError($exception);
            }
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Inbox ke liye reply draft banata hai.
    public function draft(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'conversation_id' => ['required', Rule::exists('conversations', 'id')->where('owner_id', AccountContext::currentOwnerId())],
            ]);

            $conversation = Conversation::findOrFail($data['conversation_id']);
            abort_unless($request->user()->isOwner() || (int) $conversation->assigned_agent_id === $request->user()->id, 404);

            try {
                return response()->json($this->ai->draft(
                    $conversation,
                    $request->user()->id,
                ));
            } catch (AiException $exception) {
                BackendExceptionLog::write($exception, __METHOD__);

                return $this->aiError($exception);
            }
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // AI usage ka report deta hai.
    public function usage(Request $request): JsonResponse
    {
        try {
            $days = min(max($request->integer('days', 30), 1), 90);
            $timezone = $request->string('tz')->toString();
            if (! in_array($timezone, timezone_identifiers_list(), true)) {
                $timezone = config('app.timezone', 'UTC');
            }

            $start = Carbon::now($timezone)->subDays($days - 1)->startOfDay()->utc();
            $logs = AiUsageLog::query()
                ->where('created_at', '>=', $start)
                ->orderBy('id')
                ->limit(10000)
                ->get();

            $daily = [];
            $byModel = [];

            foreach ($logs as $log) {
                $day = $log->created_at->copy()->setTimezone($timezone)->toDateString();
                $daily[$day] ??= ['date' => $day, 'tokens' => 0, 'calls' => 0];
                $daily[$day]['tokens'] += $log->total_tokens;
                $daily[$day]['calls']++;

                $model = $log->model ?: 'unknown';
                $byModel[$model] ??= ['model' => $model, 'tokens' => 0, 'calls' => 0];
                $byModel[$model]['tokens'] += $log->total_tokens;
                $byModel[$model]['calls']++;
            }

            return response()->json([
                'days' => $days,
                'total_tokens' => $logs->sum('total_tokens'),
                'llm_calls' => $logs->count(),
                'auto_reply' => $logs->where('mode', 'auto_reply')->count(),
                'drafts' => $logs->where('mode', 'draft')->count(),
                'daily' => array_values($daily),
                'by_model' => array_values($byModel),
                'truncated' => $logs->count() >= 10000,
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Chat ka AI auto-reply pause ya resume karta hai.
    public function updateAutoreply(Request $request, Conversation $conversation): JsonResponse
    {
        try {
            $data = $request->validate([
                'paused' => ['required', 'boolean'],
                'assign_to_me' => ['sometimes', 'boolean'],
            ]);
            $paused = (bool) $data['paused'];
            $assignToMe = $paused && ($data['assign_to_me'] ?? false);
            $updates = ['ai_autoreply_disabled' => $paused];

            if (! $paused) {
                $updates['ai_reply_count'] = 0;
                $updates['ai_handoff_summary'] = null;
            }

            $conversation->update($updates);

            if ($assignToMe || ! $paused) {
                $this->assignments->assign(
                    $conversation->fresh(),
                    $assignToMe ? (int) $request->user()->id : null,
                    $request->user(),
                );
            }

            return response()->json($conversation->fresh()->load(['contact.tags', 'assignedAgent']));
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Knowledge base ki list fetch karta hai.
    public function knowledge(): JsonResponse
    {
        try {
            return response()->json($this->knowledge->documents());
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Knowledge entry add karta hai.
    public function storeKnowledge(Request $request): JsonResponse
    {
        try {
            $data = $this->knowledgeData($request);

            return response()->json($this->knowledge->create($data), 201);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Knowledge entry update karta hai.
    public function updateKnowledge(Request $request, AiKnowledgeDocument $document): JsonResponse
    {
        try {
            return response()->json($this->knowledge->update($document, $this->knowledgeData($request)));
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Knowledge entry delete karta hai.
    public function deleteKnowledge(AiKnowledgeDocument $document): JsonResponse
    {
        try {
            $this->knowledge->delete($document);

            return response()->json(['ok' => true]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Knowledge entry ka search index dobara banata hai.
    public function reindexKnowledge(): JsonResponse
    {
        try {
            $config = $this->configs->current();
            if (! $config) {
                return $this->aiError(new AiException('Configure AI before indexing the knowledge base.', 422, 'ai_not_configured'));
            }

            $count = $this->knowledge->reindex($this->configs->settings($config));

            return response()->json(['chunks' => $count]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Knowledge form ka data validate karta hai.
    private function validateSavedKeys(array $data, ?AiConfig $current): void
    {
        if ($current === null || ($data['provider'] === $current->provider
            && rtrim((string) ($data['base_url'] ?? ''), '/') === rtrim((string) $current->base_url, '/'))) {
            return;
        }

        $errors = [];
        foreach (['api_key', 'embeddings_api_key'] as $field) {
            if (($data[$field] ?? null) === AiConfigService::MASK) {
                $errors[$field] = 'Enter this key again after changing the AI provider or base URL.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function knowledgeData(Request $request): array
    {
        try {
            return $request->validate([
                'title' => ['required', 'string', 'max:200'],
                'content' => ['required', 'string'],
                'source' => ['nullable', 'string', 'max:255'],
                'is_active' => ['nullable', 'boolean'],
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // AI error ko API response mein badalta hai.
    private function aiError(AiException $exception): JsonResponse
    {
        try {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => $exception->key ?: 'ai_provider_error',
            ], $exception->status);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
