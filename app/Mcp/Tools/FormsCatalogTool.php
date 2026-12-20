<?php

declare(strict_types=1);

namespace Modules\Forms\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Forms\Models\Form;
use Modules\Forms\Models\FormField;
use Modules\Forms\Services\FormsAuthorization;
use Modules\Forms\Services\FormTemplateService;

#[Name('forms-catalog-tool')]
#[Description('List school-scoped forms, inspect form fields and settings, or browse available form templates (Admin only).')]
#[IsReadOnly]
final class FormsCatalogTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        if (! $this->canRegisterForModuleAdmin()) {
            return false;
        }

        $user = $this->currentRegistrationUser();

        return $user === null || app(FormsAuthorization::class)->allows($user, 'view');
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        if (! app(FormsAuthorization::class)->allows($user, 'view')) {
            throw new AuthorizationException('You are not permitted to view forms.');
        }

        $school = $this->school();
        $tenantKey = (string) $school->id;

        $validated = $request->validate([
            'action' => ['nullable', 'string', Rule::in(['list_forms', 'get_form', 'list_templates'])],
            'form_id' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'string', Rule::in(['draft', 'published', 'closed'])],
            'query' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $action = (string) ($validated['action'] ?? 'list_forms');

        if ($action === 'list_templates') {
            $catalog = app(FormTemplateService::class)->catalog();

            return Response::structured([
                'school_id' => $school->id,
                'count' => count($catalog),
                'templates' => $catalog,
            ]);
        }

        if ($action === 'get_form') {
            $formId = mb_trim((string) ($validated['form_id'] ?? ''));
            if ($formId === '') {
                throw new InvalidArgumentException('A form_id (ULID) is required for get_form.');
            }

            $form = Form::query()
                ->forTenant($tenantKey)
                ->with(['fields' => static fn ($q) => $q->orderBy('position')])
                ->withCount('responses')
                ->whereKey($formId)
                ->first();

            if (! $form instanceof Form) {
                throw new AuthorizationException("Form [{$formId}] was not found in the active school.");
            }

            return Response::structured([
                'form' => [
                    'id' => $form->id,
                    'title' => $form->title,
                    'slug' => $form->slug,
                    'description' => $form->description,
                    'status' => is_object($form->status) ? $form->status->value : (string) $form->status,
                    'access_mode' => is_object($form->access_mode) ? $form->access_mode->value : (string) $form->access_mode,
                    'identity_type' => $form->identity_type,
                    'version' => $form->version,
                    'is_open' => $form->isOpen(),
                    'responses_count' => (int) $form->responses_count,
                    'published_at' => $form->published_at?->toIso8601String(),
                    'closes_at' => $form->closes_at?->toIso8601String(),
                    'fields' => $form->fields->map(static fn (FormField $f): array => [
                        'id' => $f->id,
                        'field_key' => $f->field_key,
                        'label' => $f->label,
                        'type' => $f->type,
                        'section' => $f->section,
                        'required' => (bool) $f->required,
                        'is_sensitive' => (bool) $f->is_sensitive,
                        'has_mapping' => is_array($f->mapping) && $f->mapping !== [],
                        'position' => (int) $f->position,
                    ])->values()->all(),
                ],
            ]);
        }

        $query = Form::query()
            ->forTenant($tenantKey)
            ->withCount(['fields', 'responses'])
            ->latest('updated_at');

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (isset($validated['query']) && mb_trim((string) $validated['query']) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_trim((string) $validated['query'])).'%';
            $query->where(static function ($b) use ($like): void {
                $b->where('title', 'like', $like)->orWhere('description', 'like', $like);
            });
        }

        $forms = $query->limit((int) ($validated['limit'] ?? 20))->get()->map(static fn (Form $form): array => [
            'id' => $form->id,
            'title' => $form->title,
            'slug' => $form->slug,
            'status' => is_object($form->status) ? $form->status->value : (string) $form->status,
            'access_mode' => is_object($form->access_mode) ? $form->access_mode->value : (string) $form->access_mode,
            'is_open' => $form->isOpen(),
            'fields_count' => (int) $form->fields_count,
            'responses_count' => (int) $form->responses_count,
            'published_at' => $form->published_at?->toIso8601String(),
            'closes_at' => $form->closes_at?->toIso8601String(),
        ])->values()->all();

        return Response::structured([
            'school_id' => $school->id,
            'count' => count($forms),
            'forms' => $forms,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list_forms', 'get_form', 'list_templates'])->description('Read operation (defaults to list_forms).'),
            'form_id' => $schema->string()->max(64)->description('Form ULID for get_form.'),
            'status' => $schema->string()->enum(['draft', 'published', 'closed'])->description('Optional status filter for list_forms.'),
            'query' => $schema->string()->max(120)->description('Optional search text for list_forms.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Maximum forms to return (1-50, default 20).'),
        ];
    }
}
