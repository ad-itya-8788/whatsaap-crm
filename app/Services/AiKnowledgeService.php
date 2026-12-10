<?php

// Ye file AI knowledge chunks, embeddings aur context search ke liye hai.

namespace App\Services;

use App\Models\AiKnowledgeChunk;
use App\Models\AiKnowledgeDocument;
use Illuminate\Support\Facades\DB;

class AiKnowledgeService
{
    public function __construct(private AiProviderService $provider) {}

    public function documents()
    {
        try {
            return AiKnowledgeDocument::query()->latest()->orderByDesc('id')->paginate(25);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function create(array $data): AiKnowledgeDocument
    {
        try {
            return AiKnowledgeDocument::create($data);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function update(AiKnowledgeDocument $document, array $data): AiKnowledgeDocument
    {
        try {
            $document->update($data);

            return $document->refresh();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function delete(AiKnowledgeDocument $document): void
    {
        try {
            $document->delete();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function reindex(array $settings): int
    {
        try {
            $count = 0;

            AiKnowledgeDocument::query()->where('is_active', true)->each(function (AiKnowledgeDocument $document) use ($settings, &$count) {
                try {
                    $contents = $this->chunk($document->content);
                    $vectors = $this->provider->embed($settings, $contents);

                    DB::transaction(function () use ($document, $contents, $vectors) {
                        $document->chunks()->delete();
                        foreach ($contents as $index => $content) {
                            AiKnowledgeChunk::create([
                                'document_id' => $document->id,
                                'chunk_index' => $index,
                                'content' => $content,
                                'embedding' => isset($vectors[$index]) ? json_encode($vectors[$index]) : null,
                            ]);
                        }
                    });
                    $count += count($contents);
                } catch (\Throwable $unexpectedError) {
                    \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });

            return $count;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function search(array $settings, string $query, int $limit = 5): array
    {
        try {
            $chunks = AiKnowledgeChunk::query()
                ->with('document:id,title')
                ->whereHas('document', fn ($query) => $query->where('is_active', true))
                ->get();

            if ($chunks->isEmpty()) {
                return [];
            }

            $queryVector = $this->provider->embed($settings, [$query])[0] ?? null;

            $scored = $chunks->map(function (AiKnowledgeChunk $chunk) use ($query, $queryVector) {
                try {
                    $semantic = 0.0;
                    if ($queryVector && $chunk->embedding) {
                        $vector = json_decode($chunk->embedding, true);
                        if (is_array($vector)) {
                            $semantic = $this->cosine($queryVector, $vector);
                        }
                    }

                    $lexical = 0;
                    foreach ($this->tokens($query) as $token) {
                        $lexical += substr_count(mb_strtolower($chunk->content), $token);
                    }

                    return [
                        'title' => $chunk->document?->title,
                        'content' => $chunk->content,
                        'score' => ($semantic * 10) + $lexical,
                    ];
                } catch (\Throwable $unexpectedError) {
                    \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            })
                ->filter(fn (array $item) => $item['score'] > 0)
                ->sortByDesc('score')
                ->take($limit)
                ->values()
                ->all();

            return $scored;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function context(array $settings, string $query): string
    {
        try {
            $results = $this->search($settings, $query);
            if (! $results) {
                return '';
            }

            return collect($results)
                ->map(fn (array $item, int $index) => '['.($index + 1).'] '.$item['title']."\n".$item['content'])
                ->implode("\n\n");
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function chunk(string $text, int $size = 1200, int $overlap = 150): array
    {
        try {
            $text = preg_replace('/\s+/u', ' ', trim($text)) ?: '';
            $length = mb_strlen($text);

            if ($length <= $size) {
                return $length ? [$text] : [];
            }

            $chunks = [];
            $start = 0;

            while ($start < $length) {
                $chunks[] = mb_substr($text, $start, $size);
                if ($start + $size >= $length) {
                    break;
                }
                $start += $size - $overlap;
            }

            return $chunks;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function tokens(string $text): array
    {
        try {
            return collect(preg_split('/\W+/u', mb_strtolower($text)) ?: [])
                ->filter(fn ($token) => mb_strlen($token) >= 3)
                ->unique()
                ->values()
                ->all();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function cosine(array $a, array $b): float
    {
        try {
            $dot = 0.0;
            $normA = 0.0;
            $normB = 0.0;
            $length = min(count($a), count($b));

            for ($i = 0; $i < $length; $i++) {
                $x = (float) $a[$i];
                $y = (float) $b[$i];
                $dot += $x * $y;
                $normA += $x * $x;
                $normB += $y * $y;
            }

            if ($normA === 0.0 || $normB === 0.0) {
                return 0.0;
            }

            return $dot / (sqrt($normA) * sqrt($normB));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
