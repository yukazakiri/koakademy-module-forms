<?php

declare(strict_types=1);

namespace Modules\Forms\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Forms\Models\Form;
use Modules\Forms\Models\FormField;
use Modules\Forms\Models\FormResponse;
use Modules\Forms\Services\FormAnswerService;
use Modules\Forms\Services\FormsAuthorization;

#[Name('forms-responses-analytics-tool')]
#[Description('Summarize form response counts and distributions or list individual responses for a school-scoped form with automatic anonymous-identity protection and sensitive-field masking (Admin only).')]
#[IsReadOnly]
final class FormsResponsesAnalyticsTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        if (! $this->canRegisterForModuleAdmin()) {
            return false;
        }

        $user = $this->currentRegistrationUser();

        return $user === null || app(FormsAuthorization::class)->allows($user, 'responses');
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        if (! app(FormsAuthorization::class)->allows($user, 'responses')) {
            throw new AuthorizationException('You are not permitted to view form responses.');
        }

        $school = $this->school();
        $tenantKey = (string) $school->id;

        $validated = $request->validate([
            'action' => ['nullable', 'string', Rule::in(['summarize', 'list_responses'])],
            'form_id' => ['required', 'string', 'max:64'],
            'status' => ['nullable', 'string', Rule::in(['submitted', 'reviewed', 'applied', 'rejected'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $form = Form::query()
            ->forTenant($tenantKey)
            ->with('fields')
            ->whereKey($validated['form_id'])
            ->first();

        if (! $form instanceof Form) {
            throw new AuthorizationException("Form [{$validated['form_id']}] was not found in the active school.");
        }

        $action = (string) ($validated['action'] ?? 'summarize');
        $isAnonymous = (is_object($form->access_mode) ? $form->access_mode->value : (string) $form->access_mode) === 'anonymous';
        $sensitiveKeys = $form->fields
            ->filter(static fn (FormField $f): bool => (bool) $f->is_sensitive)
            ->pluck('field_key')
            ->all();

        $baseQuery = FormResponse::query()
            ->where('form_id', $form->id)
            ->where('tenant_key', $tenantKey);

        if ($action === 'summarize') {
            $statusCounts = (clone $baseQuery)
                ->selectRaw('status, count(*) as aggregate')
                ->groupBy('status')
                ->pluck('aggregate', 'status')
                ->map(static fn ($count): int => (int) $count)
                ->all();

            $total = array_sum($statusCounts);
            $latestSubmitted = (clone $baseQuery)->max('submitted_at');

            return Response::structured([
                'school_id' => $school->id,
                'form_id' => $form->id,
                'form_title' => $form->title,
                'anonymous_mode' => $isAnonymous,
                'total_responses' => $total,
                'status_breakdown' => $statusCounts,
                'sensitive_fields_count' => count($sensitiveKeys),
                'latest_submitted_at' => $latestSubmitted,
            ]);
        }

        if (isset($validated['status'])) {
            $baseQuery->where('status', $validated['status']);
        }

        $answerService = app(FormAnswerService::class);
        $responses = $baseQuery
            ->latest('submitted_at')
            ->limit((int) ($validated['limit'] ?? 20))
            ->get()
            ->map(static function (FormResponse $response) use ($answerService, $isAnonymous, $sensitiveKeys): array {
                $answers = $answerService->latestAnswers($response);
                $sanitized = [];
                foreach ($answers as $key => $value) {
                    $sanitized[$key] = in_array((string) $key, $sensitiveKeys, true) ? '[REDACTED_SENSITIVE_FIELD]' : $value;
                }

                return [
                    'response_id' => $response->id,
                    'status' => is_object($response->status) ? $response->status->value : (string) $response->status,
                    'respondent_user_id' => $isAnonymous ? null : $response->respondent_user_id,
                    'latest_revision' => (int) $response->latest_revision,
                    'submitted_at' => $response->submitted_at?->toIso8601String(),
                    'reviewed_at' => $response->reviewed_at?->toIso8601String(),
                    'applied_at' => $response->applied_at?->toIso8601String(),
                    'answers' => $sanitized,
                ];
            })
            ->values()
            ->all();

        return Response::structured([
            'school_id' => $school->id,
            'form_id' => $form->id,
            'anonymous_mode' => $isAnonymous,
            'count' => count($responses),
            'responses' => $responses,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['summarize', 'list_responses'])->description('Use summarize for aggregate counts or list_responses for masked response entries.'),
            'form_id' => $schema->string()->max(64)->description('Target form ULID.')->required(),
            'status' => $schema->string()->enum(['submitted', 'reviewed', 'applied', 'rejected'])->description('Optional response status filter.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Maximum responses to return (1-50, default 20).'),
        ];
    }
}
