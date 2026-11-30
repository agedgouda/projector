<?php

namespace App\Services\Ai\Drivers;

use App\Contracts\LlmDriver;
use App\Contracts\VectorDriver;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OpenAiLlmDriver implements LlmDriver, VectorDriver
{
    /**
     * Matches the documents.embedding and org_documents.embedding columns.
     */
    private const EMBEDDING_DIMENSIONS = 1536;

    public function call(string $systemPrompt, string $userPrompt, ?array $responseSchema = null): array
    {
        $useCustomSchema = $responseSchema !== null;

        if ($useCustomSchema) {
            $jsonSchema = [
                'name' => 'custom_extraction',
                'strict' => false,
                'schema' => $responseSchema,
            ];
        } else {
            preg_match('/"([^"]+)", and "criteria"/', $userPrompt, $matches);
            $dynamicKey = $matches[1] ?? 'content';

            // The prompt only asks for "assignee_name" when the caller found @-mentioned
            // candidates to match against — mirror that here so the strict schema below
            // actually has room for it. Without this, OpenAI's structured-output mode
            // rejects (or silently drops) any key not declared here, regardless of what
            // the prompt text says.
            $includeAssignee = str_contains($userPrompt, '"assignee_name"');
            // Same reasoning as $includeAssignee: the prompt only asks for "image_ids" when
            // the caller found uploaded images to match against, and strict structured-output
            // mode drops any field not declared here regardless of what the prompt text says.
            $includeImageIds = str_contains($userPrompt, '"image_ids"');
            // Same reasoning as $includeAssignee: the prompt only asks for "tag_names" when
            // the project has tags to choose from.
            $includeTags = str_contains($userPrompt, '"tag_names"');
            // Same reasoning: the prompt only asks for "predecessor" for task output in orgs
            // that track task start dates (see ProjectAiService::callLlm()).
            $includePredecessor = str_contains($userPrompt, '"predecessor"');

            $properties = [
                'title' => [
                    'type' => 'string',
                    'description' => 'A short, descriptive name for this item.',
                ],
                $dynamicKey => [
                    'type' => 'string',
                    'description' => 'The main content or body of the item.',
                ],
                'criteria' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
                'due_date' => [
                    'type' => ['string', 'null'],
                    'description' => 'ISO 8601 date (YYYY-MM-DD) extracted from deadline or delivery language, or null.',
                ],
                'start_date' => [
                    'type' => ['string', 'null'],
                    'description' => 'ISO 8601 date (YYYY-MM-DD) the item begins, for something that spans a range of dates (e.g. a calendar event), or null.',
                ],
                'priority' => [
                    'type' => 'string',
                    'enum' => ['low', 'medium', 'high'],
                    'description' => "The item's priority level.",
                ],
            ];
            $required = ['title', $dynamicKey, 'criteria', 'due_date', 'start_date', 'priority'];

            if ($includeAssignee) {
                $properties['assignee_name'] = [
                    'type' => ['string', 'null'],
                    'description' => 'The exact name of the person this item is assigned to, from the candidate names given in the prompt, or null if none clearly applies.',
                ];
                $required[] = 'assignee_name';
            }

            if ($includeImageIds) {
                $properties['image_ids'] = [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                    'description' => 'Numbers of any uploaded images from the source document, given in the prompt, that clearly belong with this item — or an empty array if none do.',
                ];
                $required[] = 'image_ids';
            }

            if ($includeTags) {
                $properties['tag_names'] = [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Zero or more exact tag names from the candidate list given in the prompt that clearly apply to this item — or an empty array if none do.',
                ];
                $required[] = 'tag_names';
            }

            if ($includePredecessor) {
                $properties['predecessor'] = [
                    'type' => ['string', 'null'],
                    'description' => 'The exact title of the task this item can only start after (another item in this response, or an existing task named in the prompt), or null.',
                ];
                $required[] = 'predecessor';
            }

            $jsonSchema = [
                'name' => 'document_extraction',
                'strict' => true,
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'items' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => $properties,
                                'required' => $required,
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                    'required' => ['items'],
                    'additionalProperties' => false,
                ],
            ];
        }

        $model = config()->string('services.openai.model');

        $response = Http::withToken(config('services.openai.key'))
            ->timeout(240)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
                'response_format' => [
                    'type' => 'json_schema',
                    'json_schema' => $jsonSchema,
                ],
                ...$this->samplingOptions($model),
            ]);

        if ($response->failed()) {
            return ['status' => 'error', 'message' => $response->body()];
        }

        $decoded = json_decode($response->json('choices.0.message.content'), true);
        $usage = $response->json('usage') ?? [];

        return [
            'status' => 'success',
            'content' => $useCustomSchema ? ($decoded ?? []) : ($decoded['items'] ?? []),
            'input_tokens' => $usage['prompt_tokens'] ?? 0,
            'output_tokens' => $usage['completion_tokens'] ?? 0,
            'driver' => 'openai',
            'model' => $model,
        ];
    }

    public function completeFreeform(string $systemPrompt, string $userPrompt): array
    {
        $model = config()->string('services.openai.model');

        $response = Http::withToken(config('services.openai.key'))
            ->timeout(240)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
                ...$this->samplingOptions($model),
            ]);

        if ($response->failed()) {
            return ['status' => 'error', 'message' => $response->body()];
        }

        $usage = $response->json('usage') ?? [];

        return [
            'status' => 'success',
            'content' => (string) $response->json('choices.0.message.content'),
            'input_tokens' => $usage['prompt_tokens'] ?? 0,
            'output_tokens' => $usage['completion_tokens'] ?? 0,
            'driver' => 'openai',
            'model' => $model,
        ];
    }

    /**
     * Newer models reason by default, and OpenAI says not to send a temperature when they do.
     *
     * @return array{temperature?: float}
     */
    private function samplingOptions(string $model): array
    {
        return str_starts_with($model, 'gpt-4') || str_starts_with($model, 'gpt-3.5') ? ['temperature' => 0.7] : [];
    }

    public function getEmbedding(string $text): array
    {
        /** @var string|null $apiKey */
        $apiKey = config('services.openai.embed_key') ?? config('services.openai.key');
        $model = config()->string('services.openai.embed_model');

        $response = Http::withToken((string) $apiKey)
            ->post('https://api.openai.com/v1/embeddings', [
                'model' => $model,
                'input' => $text,
                // Only the text-embedding-3 models accept a size
                ...(str_starts_with($model, 'text-embedding-3') ? ['dimensions' => self::EMBEDDING_DIMENSIONS] : []),
            ]);

        if ($response->failed()) {
            Log::error('OpenAI Embedding Failed', ['body' => $response->body()]);

            return [];
        }

        return $response->json('data.0.embedding');
    }
}
