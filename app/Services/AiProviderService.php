<?php

// Ye file AI provider ko model aur embedding requests bhejna ke liye hai.

namespace App\Services;

use App\Exceptions\AiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

class AiProviderService
{
    public function __construct(private OutboundWebhookTarget $targets) {}

    public function generate(array $settings, array $messages, array $options = []): array
    {
        try {
            $provider = $settings['provider'] ?? 'openai';
            $timeout = max((int) config('ai.timeout_ms', 30000), 1000) / 1000;

            try {
                if ($provider === 'anthropic') {
                    $url = $this->endpoint($settings, 'anthropic', '/v1/messages');
                    $system = collect($messages)
                        ->where('role', 'system')
                        ->pluck('content')
                        ->implode("\n\n");

                    $conversation = collect($messages)
                        ->whereIn('role', ['user', 'assistant'])
                        ->values()
                        ->map(fn (array $message) => [
                            'role' => $message['role'],
                            'content' => $message['content'],
                        ])
                        ->all();

                    $response = Http::withOptions($this->requestOptions($url))->withHeaders([
                        'x-api-key' => $settings['api_key'],
                        'anthropic-version' => '2023-06-01',
                        'Content-Type' => 'application/json',
                    ])->timeout($timeout)->post($url, array_filter([
                        'model' => $settings['model'],
                        'max_tokens' => $options['max_tokens'] ?? (int) config('ai.max_output_tokens', 1024),
                        'system' => $system ?: null,
                        'messages' => $conversation,
                    ]))->throw()->json();

                    $content = collect($response['content'] ?? [])
                        ->where('type', 'text')
                        ->pluck('text')
                        ->implode('');

                    return [
                        'content' => trim($content),
                        'prompt_tokens' => (int) ($response['usage']['input_tokens'] ?? 0),
                        'completion_tokens' => (int) ($response['usage']['output_tokens'] ?? 0),
                        'model' => $response['model'] ?? $settings['model'],
                    ];
                }

                $url = $this->endpoint($settings, 'openai', '/v1/chat/completions');
                $response = Http::withOptions($this->requestOptions($url))->withToken($settings['api_key'])
                    ->timeout($timeout)
                    ->post($url, [
                        'model' => $settings['model'],
                        'messages' => array_values($messages),
                        'max_tokens' => $options['max_tokens'] ?? (int) config('ai.max_output_tokens', 1024),
                        'temperature' => 0.3,
                    ])
                    ->throw()
                    ->json();

                return [
                    'content' => trim((string) data_get($response, 'choices.0.message.content', '')),
                    'prompt_tokens' => (int) ($response['usage']['prompt_tokens'] ?? 0),
                    'completion_tokens' => (int) ($response['usage']['completion_tokens'] ?? 0),
                    'model' => $response['model'] ?? $settings['model'],
                ];
            } catch (ConnectionException $exception) {
                \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                throw new AiException('The AI provider could not be reached. Check the base URL and try again.', 502);
            } catch (RequestException $exception) {
                \App\Support\BackendExceptionLog::write($exception, __METHOD__);
                $body = $exception->response->json();
                $message = data_get($body, 'error.message') ?: data_get($body, 'message');

                throw new AiException($message ?: 'The AI provider rejected the request.', $exception->response->status());
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function embed(array $settings, array $texts): ?array
    {
        try {
            if (empty($settings['embeddings_api_key']) || ! in_array($settings['provider'] ?? 'openai', ['openai', 'openai_compatible'], true)) {
                return null;
            }

            $timeout = max((int) config('ai.timeout_ms', 30000), 1000) / 1000;
            $url = $this->endpoint($settings, 'openai', '/v1/embeddings');

            try {
                $response = Http::withOptions($this->requestOptions($url))->withToken($settings['embeddings_api_key'])
                    ->timeout($timeout)
                    ->post($url, [
                        'model' => 'text-embedding-3-small',
                        'input' => array_values($texts),
                    ])
                    ->throw()
                    ->json();

                $vectors = collect($response['data'] ?? [])
                    ->sortBy('index')
                    ->pluck('embedding')
                    ->all();

                return count($vectors) === count($texts) ? $vectors : null;
            } catch (ConnectionException|RequestException $caughtException) {
                \App\Support\BackendExceptionLog::write($caughtException, __METHOD__);
                return null;
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function endpoint(array $settings, string $provider, string $path): string
    {
        try {
            $defaults = [
                'openai' => 'https://api.openai.com',
                'anthropic' => 'https://api.anthropic.com',
            ];

            $base = rtrim(trim((string) ($settings['base_url'] ?? '')), '/');
            $base = $base ?: ($defaults[$provider] ?? '');
            $parts = parse_url($base);

            if (! $parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
                throw new AiException('Enter a public HTTPS AI base URL without credentials, a query, or a fragment.', 422);
            }

            $version = '/v1';
            if (str_ends_with($parts['path'] ?? '', $version) && str_starts_with($path, $version.'/')) {
                $path = substr($path, strlen($version));
            }

            return $base.$path;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function requestOptions(string $url): array
    {
        if (! extension_loaded('curl')) {
            throw new AiException('The server HTTP client is unavailable.', 503);
        }

        $curl = $this->targets->resolve($url);
        if ($curl === null) {
            throw new AiException('The AI provider must resolve to a public HTTPS address on port 443.', 422);
        }

        return ['allow_redirects' => false, 'proxy' => '', 'curl' => $curl];
    }
}
