<?php

// Ye file enquiry se mapped WhatsApp message bhejna ke liye hai.

namespace App\Services;

use App\Exceptions\EnquiryApiException;
use App\Exceptions\MessagingException;
use App\Models\ApiKey;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\EnquiryApiLog;
use App\Models\EnquiryTemplateMapping;
use App\Models\Message;
use App\Support\BackendExceptionLog;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class EnquiryMessagingService
{
    public function __construct(private MessagingService $messaging) {}

    public static function rules(): array
    {
        return [
            'enquiry_id' => ['required', 'string', 'max:100', 'regex:/\A[A-Za-z0-9._-]+\z/'],
            'enquiry_type' => ['required', 'string', 'max:100', 'regex:/\A[a-z0-9_-]+\z/'],
            'phone' => ['bail', 'required', 'string', 'max:50', function ($attribute, $value, $fail) {
                if (! self::phoneDigits($value)) {
                    $fail('Enter a valid WhatsApp number.');
                }
            }],
            'name' => ['nullable', 'string', 'max:255'],
            'branch' => ['nullable', 'string', 'max:255'],
            'course' => ['nullable', 'string', 'max:255'],
            'variables' => ['nullable', 'array', 'max:50'],
            'variables.*' => ['nullable', 'string', 'max:1024'],
        ];
    }

    public static function requestData(Request $request): array
    {
        return $request->validate(self::rules()) + array_filter($request->input(), function ($field) {
            return is_string($field) && $field !== 'variables'
                && ! str_contains($field, '.') && EnquiryTemplateMapping::requestField($field) !== null;
        }, ARRAY_FILTER_USE_KEY);
    }

    public function send(ApiKey $apiKey, array $data, bool $allowReplay = false): array
    {
        $log = null;
        $key = $this->messageKey($apiKey, $data['enquiry_id']);
        try {
            $attempt = ApiMessageTracking::start($apiKey, 'enquiry', $data['enquiry_id'], [
                'enquiry_type' => $data['enquiry_type'],
            ]);
            if (! $attempt->wasRecentlyCreated) {
                if (! $allowReplay || $attempt->enquiry_type !== $data['enquiry_type']) {
                    throw new EnquiryApiException('duplicate_enquiry', 'This enquiry was already processed.', 409);
                }
                if ($attempt->message_id || $attempt->whatsapp_message_id) {
                    return $this->replay($attempt, $data['phone']);
                }
                $claimed = EnquiryApiLog::query()->whereKey($attempt->id)
                    ->where('status', 'failed')->whereNull('message_id')->whereNull('whatsapp_message_id')
                    ->update(['status' => 'pending', 'error_reason' => null, 'error_code' => null, 'http_status' => null, 'status_at' => now()]);
                if (! $claimed) {
                    throw new EnquiryApiException('pending', 'This enquiry is already being processed.', 409);
                }
            }
            $log = $attempt;

            $mapping = $apiKey->mappings()->where('enquiry_type', $data['enquiry_type'])
                ->where('is_active', true)->with(['template', 'sender'])->first();
            if (! $mapping) {
                throw new EnquiryApiException('mapping_not_found', 'No active template mapping is configured for this enquiry type.');
            }

            $mapping->loadEffectiveTemplate();
            $template = $mapping->template;
            if (! $template?->isApproved() || ! EnquiryTemplateMapping::supportsHeader($template)) {
                throw new EnquiryApiException('template_unavailable', 'The mapped WhatsApp template is unavailable.');
            }
            $log->update(['template_name' => $template->name]);
            $sender = $mapping->sender;
            if ($sender?->status !== 'connected' || ! $sender->phone_number_id) {
                throw new EnquiryApiException('sender_unavailable', 'The mapped WhatsApp sender number is not connected.');
            }
            $digits = self::phoneDigits($data['phone']);
            $data['phone'] = '+'.$digits;
            $params = $this->parameters($mapping, $data);
            if ($template->mediaHeaderType() && ! $template->hasStoredHeaderMedia()) {
                throw new EnquiryApiException('template_media_unavailable', 'The mapped template needs a media file uploaded in the CRM.');
            }

            $name = ApiMessageTracking::text($this->requestValue($data, 'name'), 255);
            $conversation = DB::transaction(function () use ($digits, $apiKey, $name) {
                $contact = Contact::query()->firstOrCreate(['phone_normalized' => $digits], [
                    'owner_id' => $apiKey->owner_id,
                    'user_id' => $apiKey->created_by,
                    'phone' => '+'.$digits,
                    'name' => Contact::providedName($name, $digits),
                ]);
                $contact->fillMissingName($name);

                return Conversation::query()->firstOrCreate(['contact_id' => $contact->id], [
                    'owner_id' => $apiKey->owner_id,
                    'user_id' => $apiKey->created_by,
                    'status' => 'open',
                ]);
            }, 3);

            $message = $this->messaging->send($conversation, [
                'track_api_status' => true,
                'content_type' => 'template',
                'sender_type' => 'bot',
                'template_name' => $template->name,
                'template_language' => $mapping->template_language ?: $template->language,
                'idempotency_key' => $key,
                'meta' => [
                    'source' => 'api_enquiry',
                    'api_key_id' => $apiKey->id,
                    'enquiry_id' => $data['enquiry_id'],
                    'enquiry_type' => $data['enquiry_type'],
                ],
            ] + $params, $apiKey->created_by, $template, $sender);

            if (! $message->message_id) {
                ApiMessageTracking::finish($log, $message, null, 'pending', 409);
                $log = null;
                throw new EnquiryApiException('pending', 'The send is awaiting confirmation from WhatsApp.', 409);
            }

            ApiMessageTracking::finish($log, $message, null, null, 201);

            return [
                'status' => 201,
                'data' => [
                    'message_id' => $message->id,
                    'whatsapp_message_id' => $message->message_id,
                    'conversation_id' => $conversation->id,
                    'contact_id' => $conversation->contact_id,
                    'enquiry_id' => $data['enquiry_id'],
                    'enquiry_type' => $data['enquiry_type'],
                    'template_name' => $template->name,
                    'status' => $message->meta['api_report_initial_status'] ?? $message->status,
                ],
            ];
        } catch (EnquiryApiException $error) {
            if ($log) {
                $this->recordFailure($log, $error);
            }
            throw $error;
        } catch (MessagingException $cause) {
            BackendExceptionLog::write($cause, __METHOD__);
            $code = $cause->errorCode ?? ($cause->status >= 500 ? 'temporary_unavailable' : 'bad_request');
            $error = new EnquiryApiException($code, $this->publicMessage($code), $code === 'delivery_restriction' ? 422 : $cause->status);
            if ($log) {
                $this->recordFailure($log, $error, $cause->failedMessage);
            }
            throw $error;
        } catch (Throwable $cause) {
            BackendExceptionLog::write($cause, __METHOD__);
            $error = new EnquiryApiException('temporary_unavailable', $this->publicMessage('temporary_unavailable'), 500);
            if ($log) {
                $this->recordFailure($log, $error, idempotencyKey: $key);
            }
            throw $error;
        }
    }

    private function parameters(EnquiryTemplateMapping $mapping, array $data): array
    {
        $mapped = $mapping->mappedFields();
        $params = [];
        $missing = [];
        foreach (EnquiryTemplateMapping::requiredVariables($mapping->template) as $variable) {
            $source = (string) ($mapped[$variable['key']] ?? '');
            $field = EnquiryTemplateMapping::requestField($source);
            if ($field === null) {
                throw new EnquiryApiException('missing_template_variables', 'The selected template has unmapped request fields.');
            }

            $value = $this->requestValue($data, $source);
            $max = in_array($field, EnquiryTemplateMapping::OPTIONAL_FIELDS, true) ? 255 : 1024;
            if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $max) {
                $missing[$field] = ["Provide a text value between 1 and {$max} characters."];
                continue;
            }

            $name = $variable['name'];
            switch ($variable['component']) {
                case 'body':
                    $params['template_params'][ctype_digit($name) ? (int) $name - 1 : $name] = $value;
                    break;
                case 'header':
                    if (ctype_digit($name)) {
                        $params['header_params'][(int) $name - 1] = $value;
                    } else {
                        $params['header_params'][$name] = $value;
                    }
                    break;
                case 'button':
                    $params['button_params'][$variable['index']] = $value;
                    break;
            }
        }

        if ($missing) {
            throw new EnquiryApiException('missing_template_variables', 'Provide the required template fields.', 422, $missing);
        }

        return $params;
    }

    private function requestValue(array $data, string $source): mixed
    {
        $variables = $data['variables'] ?? [];
        if ($source === 'parent_name') {
            return $variables['parent_name'] ?? $data['parent_name'] ?? $data['name'] ?? $variables['name'] ?? null;
        }

        $field = EnquiryTemplateMapping::requestField($source);
        if ($field === 'name') {
            return $data['name'] ?? $variables['name'] ?? $data['parent_name'] ?? $variables['parent_name'] ?? null;
        }
        if (str_starts_with((string) $field, 'variables.')) {
            $name = substr($field, 10);

            return $variables[$name] ?? $data[$name] ?? null;
        }

        return $data[$field] ?? $variables[$field] ?? null;
    }

    private function recordFailure(EnquiryApiLog $log, EnquiryApiException $error, ?Message $message = null, ?string $idempotencyKey = null): void
    {
        try {
            if ($idempotencyKey !== null) {
                $message = Message::query()->where('idempotency_key', $idempotencyKey)->first();
            }
            ApiMessageTracking::finish($log, $message, $error->getMessage(), $error->errorCode, $error->status);
        } catch (Throwable $cause) {
            BackendExceptionLog::write($cause, __METHOD__);
        }
    }

    private function messageKey(ApiKey $apiKey, string $reference): string
    {
        $key = 'api-enquiry:'.$apiKey->id.':'.$reference;

        return strlen($key) <= 128 ? $key : 'api-enquiry-hash:'.hash('sha256', $key);
    }

    private function replay(EnquiryApiLog $log, string $phone): array
    {
        if (! in_array($log->status, ['accepted', 'sent', 'delivered', 'read'], true)) {
            throw new EnquiryApiException(
                $log->status === 'pending' ? 'pending' : 'message_failed',
                $log->status === 'pending'
                    ? 'This enquiry is still awaiting WhatsApp confirmation.'
                    : 'This enquiry could not be sent.',
                $log->status === 'pending' ? 409 : 422,
            );
        }

        $message = $log->message()->with('conversation.contact')->first();
        if ($message?->conversation?->contact?->phone_normalized !== self::phoneDigits($phone)) {
            throw new EnquiryApiException('duplicate_enquiry', 'This enquiry was already processed.', 409);
        }

        return [
            'status' => 200,
            'data' => [
                'message_id' => $log->message_id,
                'whatsapp_message_id' => $log->whatsapp_message_id,
                'conversation_id' => $message->conversation_id,
                'contact_id' => $message->conversation->contact_id,
                'enquiry_id' => $log->enquiry_id,
                'enquiry_type' => $log->enquiry_type,
                'template_name' => $log->template_name,
                'status' => $log->status,
            ],
        ];
    }

    private function publicMessage(string $code): string
    {
        return match ($code) {
            'delivery_restriction' => 'WhatsApp cannot deliver messages to this number right now.',
            'temporary_unavailable' => 'The messaging service could not confirm this request.',
            'template_configuration' => 'The mapped WhatsApp template is unavailable.',
            'template_media_unavailable' => 'The mapped template needs a valid media file uploaded in the CRM.',
            default => 'WhatsApp could not send the message.',
        };
    }

    public static function phoneDigits(string $phone): ?string
    {
        if (! Phone::hasNumberFormat(trim($phone))) {
            return null;
        }
        $digits = Phone::normalize($phone);

        return $digits !== null && preg_match('/\A[1-9][0-9]{6,14}\z/', $digits) ? $digits : null;
    }
}
