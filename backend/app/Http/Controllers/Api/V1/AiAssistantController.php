<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Ai\AssistantContextService;
use App\Services\Ai\GeminiClientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiAssistantController extends Controller
{
    public function __construct(
        private readonly AssistantContextService $contextService,
        private readonly GeminiClientService $geminiClient,
    ) {
    }

    /**
     * Return role-tailored starter prompt suggestions.
     */
    public function suggestions(Request $request): JsonResponse
    {
        $role = $request->user()?->role?->slug ?? 'student';
        $enabled = $this->isConfiguredEnabled();

        return response()->json([
            'success' => true,
            'message' => $enabled
                ? 'Assistant suggestions retrieved.'
                : 'Attendify AI Assistant is currently disabled.',
            'data' => [
                'enabled' => $enabled,
                'role' => $role,
                'suggestions' => $enabled
                    ? $this->contextService->suggestionsForRole($role)
                    : [],
            ],
        ]);
    }

    /**
     * Answer an assistant question grounded strictly in verified read-only context.
     */
    public function ask(Request $request): JsonResponse
    {
        if (!$this->isConfiguredEnabled()) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_AI_DISABLED',
                'message' => 'Attendify AI Assistant is currently disabled.',
            ], 503);
        }

        $validated = $request->validate([
            'question' => ['required', 'string', 'min:1', 'max:500'],
            'event_id' => ['nullable', 'integer', 'min:1'],
            'history' => ['nullable', 'array', 'max:10'],
            'history.*.role' => ['required_with:history.*', 'string', 'in:user,assistant,model'],
            'history.*.content' => ['required_with:history.*', 'string', 'max:1000'],
        ], [
            'question.required' => 'Please enter a question for the assistant.',
            'question.max' => 'Please keep your question within 500 characters.',
            'history.array' => 'Conversation history must be formatted as a list of messages.',
            'history.max' => 'Only the 10 most recent conversation messages can be included.',
            'history.*.role.in' => 'Each conversation history entry must use a valid role.',
            'history.*.content.required_with' => 'Each conversation history message must include text content.',
            'history.*.content.max' => 'Each conversation history message must be 1000 characters or fewer.',
        ]);

        $user = $request->user();
        $eventId = isset($validated['event_id']) ? (int) $validated['event_id'] : null;
        $history = $validated['history'] ?? [];

        $context = $this->contextService->buildContext($user, $eventId);
        $result = $this->geminiClient->ask($validated['question'], $context, $history);

        return response()->json([
            'success' => true,
            'message' => 'Assistant response generated.',
            'data' => [
                'answer' => $result['answer'],
                'source' => $result['source'],
                'model' => $result['model'],
                'role' => $context['role'],
                'focused_event_id' => $context['focused_event']['id'] ?? null,
                'referenced_events' => $this->buildReferencedEvents($context),
                'suggestions' => $this->contextService->suggestionsForRole($context['role']),
            ],
        ]);
    }

    /**
     * Extract verified lightweight event summaries for clickable UI chips.
     */
    private function buildReferencedEvents(array $context): array
    {
        $pool = [];
        if (!empty($context['focused_event'])) {
            $pool[] = $context['focused_event'];
        }
        foreach ($context['upcoming_events'] ?? [] as $event) {
            $pool[] = $event;
        }

        $refs = [];
        $seen = [];
        foreach ($pool as $event) {
            $id = (int) ($event['id'] ?? 0);
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $refs[] = [
                'id' => $id,
                'title' => (string) ($event['title'] ?? "Event #{$id}"),
                'event_date' => $event['event_date'] ?? null,
                'venue' => $event['venue'] ?? null,
                'status' => $event['effective_status'] ?? ($event['status'] ?? null),
            ];
            if (count($refs) >= 3) {
                break;
            }
        }

        return $refs;
    }

    /**
     * Require explicit opt-in and a non-empty server API key before serving AI routes.
     */
    private function isConfiguredEnabled(): bool
    {
        $enabled = filter_var(config('services.gemini.enabled', false), FILTER_VALIDATE_BOOLEAN);
        $apiKey = trim((string) config('services.gemini.api_key', ''));

        return $enabled && $apiKey !== '';
    }
}
