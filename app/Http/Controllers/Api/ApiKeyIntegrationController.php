<?php

// Ye API key ke liye enquiry templates map karta hai aur integration options, test requests aur logs handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\EnquiryApiLog;
use App\Models\EnquiryTemplateMapping;
use App\Models\MessageTemplate;
use App\Models\WhatsappConfig;
use App\Services\TemplateSendBuilder;
use App\Support\AccountContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ApiKeyIntegrationController extends Controller
{
    // Integration form ke options fetch karta hai.
    public function options(): JsonResponse
    {
        $templates = MessageTemplate::query()->approved()->orderBy('name')->orderBy('language')->get();
        $senders = $this->connectedSenders((int) AccountContext::currentOwnerId())
            ->latest('id')->get(['id', 'phone_number_id']);

        return response()->json(['data' => [
            'templates' => $templates->map(fn (MessageTemplate $template) => $this->templateOption($template)),
            'sender_available' => $senders->isNotEmpty(),
            'senders' => $senders->map(fn (WhatsappConfig $config) => [
                'id' => $config->id,
                'label' => $config->phone_number_id,
            ]),
        ]]);
    }

    // Enquiry mappings ki list deta hai.
    public function mappings(ApiKey $apiKey): JsonResponse
    {
        $mappings = $apiKey->mappings()->with(['template', 'sender:id,phone_number_id,status,access_token'])->latest('id')->get();

        return response()->json(['data' => $mappings->map(fn (EnquiryTemplateMapping $mapping) => $this->mapping($mapping))]);
    }

    // API key ke liye enquiry mapping banata hai.
    public function storeMapping(Request $request, ApiKey $apiKey): JsonResponse
    {
        $data = $this->validateMapping($request, $apiKey);
        try {
            $mapping = $apiKey->mappings()->create($data);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['enquiry_type' => 'A mapping already exists for this enquiry type.']);
        }

        return response()->json(['data' => $this->mapping($mapping)], 201);
    }

    // Enquiry mapping update karta hai.
    public function updateMapping(Request $request, ApiKey $apiKey, EnquiryTemplateMapping $mapping): JsonResponse
    {
        $this->ownedMapping($apiKey, $mapping);
        $data = array_keys($request->all()) === ['is_active']
            ? $request->validate(['is_active' => ['required', 'boolean']])
            : $this->validateMapping($request, $apiKey, $mapping);
        try {
            $mapping->update($data);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['enquiry_type' => 'A mapping already exists for this enquiry type.']);
        }

        return response()->json(['data' => $this->mapping($mapping->refresh())]);
    }

    // Enquiry mapping delete karta hai.
    public function destroyMapping(ApiKey $apiKey, EnquiryTemplateMapping $mapping): JsonResponse
    {
        $this->ownedMapping($apiKey, $mapping);
        $mapping->delete();

        return response()->json(['data' => ['ok' => true]]);
    }

    // Integration requests ke logs fetch karta hai.
    public function enquiryStatus(ApiKey $apiKey, int $message): JsonResponse
    {
        $log = $apiKey->enquiryLogs()->where('source', 'enquiry')->where('message_id', $message)->firstOrFail();

        return response()->json(['data' => $log->only(['status', 'status_at', 'error_reason', 'whatsapp_message_id'])])
            ->header('Cache-Control', 'private, no-store');
    }

    public function logs(Request $request, ApiKey $apiKey): JsonResponse
    {
        $encoded = $request->validate(['cursor' => ['nullable', 'string', 'max:256']])['cursor'] ?? null;
        $cursor = null;
        if ($encoded !== null) {
            $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
            $parameters = $decoded === false ? null : json_decode($decoded, true);
            if (! is_int($parameters['id'] ?? null) || $parameters['id'] < 1
                || ! is_bool($parameters['_pointsToNextItems'] ?? null)) {
                throw ValidationException::withMessages(['cursor' => 'Invalid API logs page.']);
            }
            $cursor = new Cursor(['id' => $parameters['id']], $parameters['_pointsToNextItems']);
        }
        $page = $apiKey->enquiryLogs()->latest('id')->cursorPaginate(25, [
            'id', 'application_name', 'enquiry_id', 'enquiry_type', 'phone', 'template_name', 'status',
            'http_status', 'message_id', 'whatsapp_message_id', 'error_reason', 'error_code',
            'request_method', 'request_endpoint', 'duration_ms', 'created_at', 'source', 'recipient_name',
        ], 'cursor', $cursor);
        $logs = $page->through(fn (EnquiryApiLog $log) => [
            'id' => $log->id,
            'application_name' => $log->application_name,
            'enquiry_id' => $log->enquiry_id,
            'enquiry_type' => $log->enquiry_type,
            'phone' => $log->phone ?: null,
            'template_name' => $log->template_name,
            'status' => $log->status,
            'http_status' => $log->http_status,
            'message_id' => $log->message_id,
            'whatsapp_message_id' => $log->whatsapp_message_id,
            'error_reason' => $log->source === 'integration_test'
                || ($log->source === 'enquiry' && ! $log->message_id && ! $log->recipient_name) ? $log->error_reason : null,
            'error_code' => $log->error_code,
            'request_method' => $log->request_method,
            'request_endpoint' => $log->request_endpoint,
            'duration_ms' => $log->duration_ms,
            'created_at' => $log->created_at,
        ]);

        return response()->json([
            'data' => $logs->items(),
            'next_cursor' => $logs->nextCursor()?->encode(),
            'previous_cursor' => $logs->previousCursor()?->encode(),
        ])->header('Cache-Control', 'private, no-store');
    }

    // Enquiry mapping ka data validate karta hai.
    private function validateMapping(Request $request, ApiKey $apiKey, ?EnquiryTemplateMapping $existing = null): array
    {
        $unique = Rule::unique('enquiry_template_mappings', 'enquiry_type')
            ->where(fn ($query) => $query->where('api_key_id', $apiKey->id));
        if ($existing) {
            $unique->ignore($existing->id);
        }

        $data = $request->validate([
            'enquiry_type' => ['required', 'string', 'max:100', 'regex:/\A[a-z0-9_-]+\z/', $unique],
            'message_template_id' => ['required', 'integer'],
            'whatsapp_config_id' => ['sometimes', 'required', 'integer'],
            'template_language' => ['nullable', 'string', 'max:16'],
            'variable_map' => ['sometimes', 'array', 'max:50'],
            'variable_map.*' => ['nullable', 'string', 'max:74'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $template = MessageTemplate::query()->approved()->find($data['message_template_id']);
        if (! $template) {
            throw ValidationException::withMessages(['message_template_id' => 'Choose an approved template.']);
        }
        $language = ($data['template_language'] ?? null) ?: $template->language;
        if ($language !== $template->language) {
            $variant = MessageTemplate::query()->approved()->where('name', $template->name)->where('language', $language)->first();
            if ($variant) {
                $template = $variant;
            } elseif ($existing?->template_language !== $language || (int) $existing?->message_template_id !== (int) $template->id) {
                throw ValidationException::withMessages(['template_language' => 'Choose an approved template in this language.']);
            }
        }

        $fields = $data['variable_map'] ?? ($existing?->message_template_id === $template->id ? $existing->variable_map : []) ?? [];
        $supportedKeys = array_column(EnquiryTemplateMapping::requiredVariables($template), 'key');
        if (! array_is_list($fields) && array_diff(array_keys($fields), $supportedKeys)) {
            throw ValidationException::withMessages(['variable_map' => 'Only map variables from the selected template.']);
        }
        foreach ($fields as $field) {
            if ($field !== null && EnquiryTemplateMapping::requestField($field) === null) {
                throw ValidationException::withMessages(['variable_map' => 'Enter a request field such as name or variables.course. Upload header files in the CRM.']);
            }
        }

        return [
            'enquiry_type' => $data['enquiry_type'],
            'message_template_id' => $template->id,
            'whatsapp_config_id' => $this->resolveSender($apiKey, $data['whatsapp_config_id'] ?? null),
            'template_name' => $template->name,
            'template_language' => $language,
            'variable_map' => $fields,
            'is_active' => $data['is_active'] ?? $existing?->is_active ?? true,
        ];
    }

    private function connectedSenders(int $ownerId): Builder
    {
        return WhatsappConfig::query()->where('owner_id', $ownerId)
            ->where('status', 'connected')->whereNotNull('access_token')
            ->whereNotNull('phone_number_id')->where('phone_number_id', '<>', '');
    }

    // Selected application ke workspace ki single connected WhatsApp config use karta hai.
    private function resolveSender(ApiKey $key, int|string|null $requestedId): int
    {
        $id = $this->connectedSenders((int) $key->owner_id)->value('id');
        if (! $id) {
            throw ValidationException::withMessages(['whatsapp_config_id' => 'Connect WhatsApp in Settings before saving a mapping.']);
        }
        if ($requestedId !== null && (int) $requestedId !== (int) $id) {
            throw ValidationException::withMessages(['whatsapp_config_id' => 'The WhatsApp connection is unavailable in this workspace.']);
        }

        return (int) $id;
    }

    // Current API key ki mapping fetch karta hai.
    private function ownedMapping(ApiKey $apiKey, EnquiryTemplateMapping $mapping): void
    {
        abort_unless((int) $mapping->api_key_id === (int) $apiKey->id && (int) $mapping->owner_id === (int) $apiKey->owner_id, 404);
    }

    // Mapping ko response ke liye format karta hai.
    private function mapping(EnquiryTemplateMapping $mapping): array
    {
        $mapping->loadMissing(['template', 'sender:id,phone_number_id,status,access_token']);
        $mapping->loadEffectiveTemplate();
        $missing = $mapping->missingRequirements();

        return [
            'id' => $mapping->id,
            'enquiry_type' => $mapping->enquiry_type,
            'template_name' => $mapping->template_name,
            'template_language' => $mapping->template_language,
            'message_template_id' => $mapping->message_template_id,
            'whatsapp_config_id' => $mapping->whatsapp_config_id,
            'variable_map' => $mapping->variable_map ?? [],
            'is_active' => $mapping->is_active,
            'template' => $mapping->template ? $this->templateOption($mapping->template) : null,
            'sender' => $mapping->sender?->only(['id', 'phone_number_id']),
            'mapped_fields' => (object) $mapping->mappedFields(),
            'api_fields' => $mapping->apiFields(),
            'missing_requirements' => $missing,
            'ready' => $missing === [],
        ];
    }

    // Template ko select option ke liye format karta hai.
    private function templateOption(MessageTemplate $template): array
    {
        return $template->only([
            'id', 'name', 'language', 'body_text', 'header_type', 'header_content', 'footer_text', 'buttons', 'sample_values',
            'header_media_stored', 'header_media_preview_url', 'header_media_filename',
        ]) + [
            'required_variables' => EnquiryTemplateMapping::requiredVariables($template),
            'variables' => count(TemplateSendBuilder::placeholders($template->body_text)),
        ];
    }
}
