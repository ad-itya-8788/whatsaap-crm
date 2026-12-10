<?php

// Ye external integrations ke liye API key se contacts, chats, messages, enquiries aur broadcasts access karwata hai.

namespace App\Http\Controllers\Api;

use App\Exceptions\EnquiryApiException;
use App\Exceptions\MessagingException;
use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\Broadcast;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\EnquiryApiLog;
use App\Models\EnquiryTemplateMapping;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\Tag;
use App\Services\BroadcastService;
use App\Services\ApiMessageTracking;
use App\Services\EnquiryMessagingService;
use App\Services\MessagingService;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PublicApiController extends Controller
{
    // API key se jude workspace ki details deta hai.
    public function me(Request $request): JsonResponse
    {
        try {
            $key = $this->key($request);

            return $this->data([
                'account' => ['id' => 'default', 'name' => config('app.name')],
                'key' => $key->only(['id', 'name', 'scopes']),
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // External client ko workspace contacts ki list deta hai.
    public function contacts(Request $request): JsonResponse
    {
        try {
            $filters = $request->validate([
                'search' => ['nullable', 'string', 'max:255'],
                'tag' => ['nullable', 'integer', 'min:1'],
            ]);
            $query = Contact::query()->with('tags:id,name,color')
                ->when($filters['search'] ?? null, function (Builder $query, string $search) {
                    try {
                        $query->where(fn (Builder $row) => $row->where('name', 'like', '%'.$search.'%')
                                ->orWhere('phone', 'like', '%'.$search.'%'));
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                })
                ->when($filters['tag'] ?? null, fn (Builder $query, int $id) => $query->whereHas('tags', fn (Builder $tag) => $tag->whereKey($id)));

            return $this->page($request, $query, $this->contact(...));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // External client ke liye selected contact fetch karta hai.
    public function showContact(Contact $contact): JsonResponse
    {
        try {
            return $this->data($this->contact($contact));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // API request se workspace contact create karta hai.
    public function storeContact(Request $request): JsonResponse
    {
        try {
            $attributes = $request->validate($this->contactRules() + ['phone' => ['required', 'string', 'max:50']]);
            $digits = $this->internationalPhone($attributes['phone']);
            if (! $digits) {
                throw ValidationException::withMessages(['phone' => 'Enter an international phone number beginning with +.']);
            }

            $contact = DB::transaction(function () use ($request, $attributes, $digits) {
                $contact = Contact::firstOrCreate(['phone_normalized' => $digits], [
                    'owner_id' => $this->key($request)->owner_id,
                    'phone' => '+'.$digits,
                    'name' => $attributes['name'] ?? null,
                    'email' => $attributes['email'] ?? null,
                    'company' => $attributes['company'] ?? null,
                ]);
                if ($contact->wasRecentlyCreated && isset($attributes['tags'])) {
                    $this->syncTags($contact, $attributes['tags']);
                }

                return $contact;
            });

            return $this->data($this->contact($contact), $contact->wasRecentlyCreated ? 201 : 200);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // API request se contact details update karta hai.
    public function updateContact(Request $request, Contact $contact): JsonResponse
    {
        try {
            $attributes = $request->validate($this->contactRules());
            DB::transaction(function () use ($contact, $attributes) {
                $contact->update(array_diff_key($attributes, ['tags' => true]));
                if (array_key_exists('tags', $attributes)) {
                    $this->syncTags($contact, $attributes['tags']);
                }
            });

            return $this->data($this->contact($contact));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // External client ko workspace conversations ki list deta hai.
    public function conversations(Request $request): JsonResponse
    {
        try {
            $filters = $request->validate([
                'status' => ['nullable', 'in:open,pending,closed'],
                'contact_id' => ['nullable', 'integer', 'min:1'],
            ]);
            $query = Conversation::query()->with('contact.tags:id,name,color')->where(array_filter($filters));

            return $this->page($request, $query, $this->conversation(...));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // External client ke liye selected conversation fetch karta hai.
    public function showConversation(Conversation $conversation): JsonResponse
    {
        try {
            return $this->data($this->conversation($conversation));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Conversation ki messages external client ko deta hai.
    public function messages(Request $request, Conversation $conversation): JsonResponse
    {
        try {
            return $this->page($request, $conversation->messages()->getQuery(), fn (Message $message) => $message->only([
                'id', 'conversation_id', 'content_type', 'content_text', 'status', 'template_name', 'created_at',
            ]) + [
                'direction' => $message->sender_type === 'customer' ? 'inbound' : 'outbound',
                'whatsapp_message_id' => $message->message_id,
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // API request se WhatsApp message bhejta hai.
    public function sendMessage(Request $request, MessagingService $messaging): JsonResponse
    {
        try {
            $key = $this->key($request);
            $requestId = $request->header('Idempotency-Key');
            $reference = 'message:'.($requestId ? hash('sha256', $requestId) : Str::uuid());
            $log = ApiMessageTracking::start($key, 'message', $reference, $this->reportFields($request, 'to', '/api/v1/messages'));

            try {
                return $this->sendTrackedMessage($request, $messaging, $key, $log);
            } catch (ValidationException $error) {
                \App\Support\BackendExceptionLog::write($error, __METHOD__);
                if ($log->wasRecentlyCreated) {
                    ApiMessageTracking::finish($log, null, $error->getMessage(), 'bad_request', 400);
                }
                throw $error;
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Message bhejkar API request ka status track karta hai.
    private function sendTrackedMessage(Request $request, MessagingService $messaging, ApiKey $key, EnquiryApiLog $log): JsonResponse
    {
        try {
            $data = $request->validate([
                'to' => ['required', 'string', 'max:50'],
                'name' => ['nullable', 'string', 'max:255'],
                'type' => ['sometimes', 'in:text,template,image,video,document,audio'],
                'text' => ['required_without:type', 'required_if:type,text', 'nullable', 'string', 'max:4096'],
                'media_url' => ['required_if:type,image,video,document,audio', 'nullable', 'url:https', 'max:2048'],
                'filename' => ['nullable', 'string', 'max:255'],
                'template.name' => ['required_if:type,template', 'string', 'max:255'],
                'template.language' => ['nullable', 'string', 'max:16'],
                'template.params' => ['nullable', 'array', 'max:20'],
                'template.header_media_url' => ['nullable', 'url:https', 'max:2048'],
                'template.header_filename' => ['nullable', 'string', 'max:255'],
            ]);
            $digits = $this->internationalPhone($data['to']);
            if (! $digits) {
                throw ValidationException::withMessages(['to' => 'Enter an international phone number beginning with +.']);
            }

            [$contact, $conversation] = DB::transaction(function () use ($digits, $key, $data, $log) {
                $contact = Contact::firstOrCreate(['phone_normalized' => $digits], [
                    'owner_id' => $key->owner_id,
                    'phone' => '+'.$digits,
                    'name' => Contact::providedName($data['name'] ?? null, $digits),
                ]);
                if ($log->wasRecentlyCreated) {
                    $log->update(['phone' => '+'.$digits, 'recipient_name' => $data['name'] ?? $contact->name]);
                }

                $conversation = Conversation::firstOrCreate(['contact_id' => $contact->id], ['owner_id' => $key->owner_id, 'user_id' => $key->created_by]);

                return [$contact, $conversation];
            });
            $type = $data['type'] ?? 'text';
            $params = $data['template']['params'] ?? [];
            $values = array_is_list($params) ? ['body' => $params] : $params;
            $values = validator($values, [
                'body' => ['sometimes', 'array', 'list', 'max:20'],
                'body.*' => ['nullable', 'string', 'max:1024'],
                'headerText' => ['nullable', 'string', 'max:1024'],
                'buttonParams' => ['nullable', 'array', 'max:10'],
                'buttonParams.*' => ['nullable', 'string', 'max:1024'],
            ])->validate();
            $payload = [
                'track_api_status' => true,
                'content_type' => $type,
                'content_text' => $data['text'] ?? null,
                'template_name' => $data['template']['name'] ?? null,
                'template_language' => $data['template']['language'] ?? null,
                'template_params' => $values['body'] ?? [],
                'header_text' => $values['headerText'] ?? null,
                'button_params' => $values['buttonParams'] ?? [],
                'header_media_url' => $data['template']['header_media_url'] ?? null,
                'header_filename' => $data['template']['header_filename'] ?? null,
            ];
            if ($requestId = $request->header('Idempotency-Key')) {
                $payload['idempotency_key'] = 'api:'.$key->id.':'.hash('sha256', $requestId);
            }
            if (in_array($type, ['image', 'video', 'document', 'audio'], true)) {
                $media = ['link' => $data['media_url']];
                if ($type !== 'audio' && ! empty($data['text'])) {
                    $media['caption'] = $data['text'];
                }
                if ($type === 'document' && ! empty($data['filename'])) {
                    $media['filename'] = $data['filename'];
                }
                $payload['payload'] = ['type' => $type, $type => $media];
                $payload['meta'] = ['external_media_url' => $data['media_url']];
                $payload['filename'] = $data['filename'] ?? null;
            }

            try {
                $message = $messaging->send($conversation, $payload, $key->created_by);
            } catch (MessagingException $error) {
                \App\Support\BackendExceptionLog::write($error, __METHOD__);
                if ($log->wasRecentlyCreated || $error->failedMessage) {
                    ApiMessageTracking::finish($log, $error->failedMessage, $error->getMessage(), $error->status >= 500 ? 'meta_error' : 'bad_request', $error->status);
                }
                return response()->json(['error' => [
                    'code' => $error->status >= 500 ? 'meta_error' : 'bad_request',
                    'message' => $error->getMessage(),
                ]], $error->status);
            }
            $status = $message->wasRecentlyCreated ? 201 : 200;
            ApiMessageTracking::finish($log, $message, null, null, $message->message_id ? $status : 409);
            if (! $message->message_id) {
                return response()->json(['error' => ['code' => 'pending', 'message' => 'The send is awaiting confirmation.', 'message_id' => $message->id]], 409);
            }

            return $this->data([
                'message_id' => $message->id,
                'whatsapp_message_id' => $message->message_id,
                'conversation_id' => $conversation->id,
                'contact_id' => $contact->id,
                'contact_created' => $contact->wasRecentlyCreated,
            ], $status);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // API key ke configured enquiry types fetch karta hai.
    public function enquiryTypes(Request $request): JsonResponse
    {
        try {
            $application = $request->attributes->get(\App\Support\AdminEnquiryApplication::class);
            if ($application instanceof \App\Support\AdminEnquiryApplication) {
                $mappings = app(\App\Services\AdminEnquiryForm::class)->mappings($application->ownerId, $application->keyId)->sortKeys();

                return response()->json([
                    'data' => $mappings->keys(),
                    'fields' => (object) $mappings->map(fn ($mapping) => $mapping->apiFields())->all(),
                ]);
            }
            $query = $this->key($request)->mappings()->where('is_active', true)->orderBy('enquiry_type');
            if ($request->query('include') !== 'fields') {
                return response()->json(['data' => $query->pluck('enquiry_type')]);
            }

            $mappings = $query->with('template')->get();
            $fields = $mappings->mapWithKeys(function ($mapping): array {
                $mapping->loadEffectiveTemplate();

                return [$mapping->enquiry_type => $mapping->apiFields()];
            });

            return response()->json(['data' => $mappings->pluck('enquiry_type'), 'fields' => (object) $fields->all()]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function templateMappings(): JsonResponse
    {
        $mappings = EnquiryTemplateMapping::query()
            ->with('template:id,name,language,body_text')
            ->orderBy('enquiry_type')
            ->orderBy('id')
            ->get(['id', 'enquiry_type', 'message_template_id', 'template_name', 'template_language', 'is_active'])
            ->map(function (EnquiryTemplateMapping $mapping): array {
                $mapping->loadEffectiveTemplate();

                return [
                    'id' => $mapping->id,
                    'name' => $mapping->enquiry_type,
                    'template_name' => $mapping->template_name,
                    'template_content' => $mapping->template?->body_text,
                    'template_language' => $mapping->template_language,
                    'is_active' => $mapping->is_active,
                ];
            });

        return response()->json(['data' => $mappings])->header('Cache-Control', 'private, no-store');
    }

    // Workspace ke approved templates aur unke parameters deta hai.
    public function templates(): JsonResponse
    {
        $templates = MessageTemplate::query()->approved()->orderBy('name')->orderBy('id')
            ->get();

        return response()->json([
            'data' => $templates->map(fn (MessageTemplate $template) => $template->only([
                'id', 'name', 'language', 'body_text', 'header_type', 'header_content', 'footer_text', 'buttons',
                'header_media_stored',
            ]) + ['required_variables' => EnquiryTemplateMapping::requiredVariables($template)]),
            'meta' => ['page' => 1, 'last_page' => 1, 'total' => $templates->count()],
        ])->header('Cache-Control', 'private, no-store');
    }

    // Isi API application se bheje gaye message ka latest provider status deta hai.
    public function messageStatus(Request $request): JsonResponse
    {
        $data = $request->validate(['message_id' => ['required', 'integer', 'min:1']]);
        $message = $this->key($request)->enquiryLogs()->where('message_id', $data['message_id'])
            ->where('source', '!=', 'integration_test')->latest('id')->first();

        if (! $message) {
            return response()->json(['error' => ['code' => 'message_not_found', 'message' => 'Message not found for this API application.']], 404);
        }

        return $this->data($message->only(['message_id', 'whatsapp_message_id', 'status', 'status_at', 'error_code']));
    }

    public function enquiryStatus(Request $request, string $enquiryId): JsonResponse
    {
        $log = $this->key($request)->enquiryLogs()->where('source', 'enquiry')
            ->where('enquiry_id', $enquiryId)->whereNotNull('message_id')->first();
        if (! $log) {
            return response()->json(['error' => ['code' => 'enquiry_not_found', 'message' => 'Enquiry not found for this API application.']], 404);
        }

        return $this->data($log->only(['enquiry_id', 'message_id', 'whatsapp_message_id', 'status', 'status_at', 'error_code', 'error_reason']));
    }

    // Incoming enquiry ko configured template se process karta hai.
    public function storeEnquiry(Request $request, EnquiryMessagingService $enquiries): JsonResponse
    {
        try {
            try {
                $data = EnquiryMessagingService::requestData($request);
            } catch (ValidationException $error) {
                $this->recordRejectedEnquiry($request, 'The enquiry request failed validation.', 'bad_request', 400);
                throw $error;
            }

            try {
                $result = $enquiries->send(
                    $this->key($request),
                    $data,
                    $request->attributes->get('crm.internal_public_api') !== null,
                );
            } catch (EnquiryApiException $error) {
                $this->recordRejectedEnquiry($request, $error->getMessage(), $error->errorCode, $error->status);

                return response()->json(['error' => $error->responseError()], $error->status);
            }

            return $this->data($result['data'], $result['status']);
        } catch (ValidationException $error) {
            throw $error;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);

            return response()->json(['error' => [
                'code' => 'temporary_unavailable', 'message' => 'The enquiry service could not confirm this request.',
            ]], 500);
        }
    }

    private function recordRejectedEnquiry(Request $request, string $reason, string $code, int $status): void
    {
        try {
            $phone = $request->input('phone');
            $digits = is_string($phone) && mb_strlen($phone) <= 50
                ? EnquiryMessagingService::phoneDigits($phone)
                : null;
            $log = ApiMessageTracking::start($this->key($request), 'enquiry', 'rejected:'.Str::uuid(), [
                'enquiry_type' => ApiMessageTracking::text($request->input('enquiry_type'), 100) ?? '',
                'phone' => $digits === null ? '' : '+'.$digits,
            ]);
            ApiMessageTracking::finish($log, null, $reason, $code, $status);
        } catch (\Throwable $trackingError) {
            \App\Support\BackendExceptionLog::write($trackingError, __METHOD__);
        }
    }

    // Message report ke fields request se nikalta hai.
    private function reportFields(Request $request, string $phoneField, string $endpoint): array
    {
        try {
            return [
                'recipient_name' => ApiMessageTracking::text($request->input('name'), 255),
                'phone' => ApiMessageTracking::text($request->input($phoneField), 50) ?? '',
                'enquiry_type' => ApiMessageTracking::text($request->input('enquiry_type'), 100) ?? '',
                'template_name' => ApiMessageTracking::text($request->input('template.name'), 255),
                'request_method' => $request->method(),
                'request_endpoint' => $endpoint,
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // API request se broadcast create karta hai.
    public function storeBroadcast(Request $request, BroadcastService $service): JsonResponse
    {
        try {
            try {
                return $this->storeTrackedBroadcast($request, $service);
            } catch (ValidationException $error) {
                \App\Support\BackendExceptionLog::write($error, __METHOD__);
                $rows = $request->input('recipients');
                $this->recordRejectedBroadcast(
                    $this->key($request),
                    is_array($rows) && count($rows) <= 1000 ? array_column($rows, 'to') : [],
                    ApiMessageTracking::text($request->input('template_name'), 255),
                    $error->getMessage(),
                    'bad_request',
                    422,
                );
                throw $error;
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Broadcast create karke API request ka status track karta hai.
    private function storeTrackedBroadcast(Request $request, BroadcastService $service): JsonResponse
    {
        try {
            $data = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'template_name' => ['required', 'string', 'max:255'],
                'template_language' => ['nullable', 'string', 'max:16'],
                'header_text' => ['nullable', 'string', 'max:1024'],
                'button_params' => ['nullable', 'array', 'max:10'],
                'button_params.*' => ['nullable', 'string', 'max:1024'],
                'opt_in_confirmed' => ['required', 'accepted'],
                'recipients' => ['required', 'array', 'list', 'max:1000'],
                'recipients.*' => ['array'],
                'recipients.*.to' => ['nullable', 'string', 'max:50'],
                'recipients.*.name' => ['nullable', 'string', 'max:255'],
                'recipients.*.params' => ['nullable', 'array', 'list', 'max:20'],
                'recipients.*.params.*' => ['nullable', 'string', 'max:1024'],
            ]);
            $template = MessageTemplate::query()->where('owner_id', $this->key($request)->owner_id)->where('name', $data['template_name'])
                ->where('language', $data['template_language'] ?? 'en_US')
                ->approved()
                ->first();
            if (! $template) {
                throw ValidationException::withMessages(['template_name' => 'Choose an approved template in the requested language.']);
            }
            $recipients = [];
            $names = [];
            $invalid = [];
            foreach ($data['recipients'] as $recipient) {
                $phone = $this->internationalPhone($recipient['to'] ?? '');
                if ($phone && ! array_key_exists($phone, $recipients)) {
                    $recipients[$phone] = $recipient['params'] ?? [];
                    $names[$phone] = $recipient['name'] ?? null;
                } elseif (! $phone) {
                    $invalid[] = $recipient['to'] ?? '';
                }
            }
            if (! $recipients) {
                throw ValidationException::withMessages(['recipients' => 'Enter at least one valid recipient.']);
            }

            $key = $this->key($request);
            if ($invalid) {
                $this->recordRejectedBroadcast($key, $invalid, $template->name, 'Enter a valid international phone number.', 'bad_request', 422);
            }
            try {
                $broadcast = $service->sendToPhones($template, $data['name'], $recipients, $key->created_by, [
                    'header_text' => $data['header_text'] ?? null,
                    'button_params' => $data['button_params'] ?? [],
                ], $key, $names, (bool) $data['opt_in_confirmed']);
            } catch (MessagingException $error) {
                \App\Support\BackendExceptionLog::write($error, __METHOD__);
                $this->recordRejectedBroadcast($key, array_map(fn ($phone) => '+'.$phone, array_keys($recipients)),
                    $template->name, $error->getMessage(), $error->status >= 500 ? 'meta_error' : 'bad_request', $error->status);
                return response()->json(['error' => [
                    'code' => $error->status >= 500 ? 'meta_error' : 'bad_request',
                    'message' => $error->getMessage(),
                ]], $error->status);
            }

            return $this->data([
                'broadcast_id' => $broadcast->id,
                'status' => $broadcast->status,
                'total_recipients' => $broadcast->total,
                'accepted' => $broadcast->total,
                'rejected' => count($data['recipients']) - $broadcast->total,
            ], 202);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Rejected broadcast request ka report save karta hai.
    private function recordRejectedBroadcast(ApiKey $key, array $phones, ?string $template, string $reason, string $code, int $httpStatus = 422): void
    {
        try {
            $reference = 'broadcast-failed:'.Str::uuid();
            $now = now();
            $rows = [];
            foreach ($phones ?: [''] as $index => $phone) {
                $rows[] = [
                    'api_key_id' => $key->id, 'application_name' => $key->name,
                    'source' => 'broadcast', 'enquiry_id' => $reference.':'.$index, 'enquiry_type' => '',
                    'phone' => ApiMessageTracking::text($phone, 50) ?? '', 'template_name' => $template,
                    'status' => 'failed', 'error_reason' => $reason, 'error_code' => $code,
                    'http_status' => $httpStatus, 'request_method' => 'POST',
                    'request_endpoint' => '/api/v1/broadcasts',
                    'created_at' => $now, 'updated_at' => $now, 'status_at' => $now,
                ];
            }
            DB::transaction(function () use ($rows) {
                foreach (array_chunk($rows, 50) as $chunk) {
                    EnquiryApiLog::insert($chunk);
                }
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // External client ke liye selected broadcast fetch karta hai.
    public function showBroadcast(Broadcast $broadcast): JsonResponse
    {
        try {
            return $this->data([
                'broadcast_id' => $broadcast->id,
                'name' => $broadcast->name,
                'status' => $broadcast->status,
                'total_recipients' => $broadcast->total,
                'sent_count' => $broadcast->sent,
                'delivered_count' => $broadcast->delivered,
                'read_count' => $broadcast->read,
                'failed_count' => $broadcast->failed,
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Request se authenticated API key leta hai.
    private function key(Request $request): ApiKey
    {
        try {
            return $request->attributes->get(ApiKey::class);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // API pagination ka page size tay karta hai.
    private function page(Request $request, Builder $query, callable $serialize): JsonResponse
    {
        try {
            $data = $request->validate(['limit' => ['nullable', 'integer', 'between:1,100'], 'cursor' => ['nullable', 'string', 'max:512']]);
            $page = $query->orderByDesc('id')->cursorPaginate($data['limit'] ?? 50);

            return response()->json(['data' => array_map($serialize, $page->items()), 'meta' => [
                'next_cursor' => $page->nextCursor()?->encode(),
            ]]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Records ko paginated API response mein deta hai.
    private function data(mixed $data, int $status = 200): JsonResponse
    {
        try {
            return response()->json(['data' => $data], $status);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // API key ke workspace se contact resolve karta hai.
    private function contact(Contact $contact): array
    {
        try {
            return $contact->only(['id', 'phone', 'name', 'email', 'company', 'avatar_url', 'created_at', 'updated_at']) + [
                'tags' => $contact->loadMissing('tags:id,name,color')->tags->map->only(['id', 'name', 'color']),
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // API key ke workspace se conversation resolve karta hai.
    private function conversation(Conversation $conversation): array
    {
        try {
            return $conversation->only(['id', 'contact_id', 'status', 'last_message_at', 'last_message_text', 'created_at', 'updated_at']) + [
                'contact' => $this->contact($conversation->loadMissing('contact')->contact),
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Contact payload ke validation rules deta hai.
    private function contactRules(): array
    {
        try {
            return [
                'name' => ['nullable', 'string', 'max:255'],
                'email' => ['nullable', 'email', 'max:255'],
                'company' => ['nullable', 'string', 'max:255'],
                'tags' => ['sometimes', 'array', 'list', 'max:100'],
                'tags.*' => ['required', 'string', 'max:60', 'distinct'],
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // API se aaye tags contact ke saath sync karta hai.
    private function syncTags(Contact $contact, array $names): void
    {
        try {
            $contact->tags()->sync(array_map(fn (string $name) => Tag::firstOrCreate(['owner_id' => $contact->owner_id, 'name' => $name])->id, $names));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Phone number ko international format mein normalize karta hai.
    private function internationalPhone(string $phone): ?string
    {
        try {
            $digits = Phone::normalize($phone);

            return preg_match('/\A\+[1-9][0-9 ()-]*\z/', $phone) && $digits && strlen($digits) >= 7 && strlen($digits) <= 15
                ? $digits
                : null;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
