<?php

declare(strict_types=1);

namespace Modules\Forms\Mcp\Tools;

use App\Mcp\Attributes\ReadOnlyActions;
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
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Modules\Forms\Models\Form;
use Modules\Forms\Models\FormField;
use Modules\Forms\Models\FormResponse;
use Modules\Forms\Services\FormInvitationService;
use Modules\Forms\Services\FormMappingService;
use Modules\Forms\Services\FormsAuthorization;

#[Name('forms-workflow-actions-tool')]
#[Description('Preview and queue form invitations or preview and apply student profile mappings for school-scoped forms (Admin only).')]
#[IsDestructive]
#[ReadOnlyActions(['preview_invitations', 'preview_mapping'])]
final class FormsWorkflowActionsTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        if (! $this->canRegisterForModuleAdmin()) {
            return false;
        }

        $user = $this->currentRegistrationUser();
        if ($user === null) {
            return true;
        }

        $auth = app(FormsAuthorization::class);

        return $auth->allows($user, 'invitations.create') || $auth->allows($user, 'apply');
    }

    public function handle(Request $request): ResponseFactory
    {
        $rawAction = mb_strtolower(mb_trim((string) $request->get('action', 'preview_invitations')));
        $isReadOnly = in_array($rawAction, ['preview_invitations', 'preview_mapping'], true);

        $user = $isReadOnly ? $this->requireAdmin($request) : $this->requireAdminWrite($request);
        $school = $this->school(forMutation: ! $isReadOnly);
        $tenantKey = (string) $school->id;
        $auth = app(FormsAuthorization::class);

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['preview_invitations', 'send_invitations', 'preview_mapping', 'apply_mapping'])],
            'form_id' => ['nullable', 'string', 'max:64'],
            'response_id' => ['nullable', 'string', 'max:64'],
            'model_ids' => ['nullable', 'array', 'max:200'],
            'model_ids.*' => ['scalar'],
            'overwrite' => ['nullable', 'boolean'],
            'confirm' => ['nullable', 'boolean'],
        ]);

        return match ($validated['action']) {
            'preview_invitations' => $this->previewInvitations($user, $auth, $tenantKey, $validated),
            'send_invitations' => $this->sendInvitations($user, $auth, $tenantKey, $validated),
            'preview_mapping' => $this->previewMapping($user, $auth, $tenantKey, $validated),
            'apply_mapping' => $this->applyMapping($user, $auth, $tenantKey, $validated),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['preview_invitations', 'send_invitations', 'preview_mapping', 'apply_mapping'])->required(),
            'form_id' => $schema->string()->max(64)->description('Form ULID for invitation actions.'),
            'response_id' => $schema->string()->max(64)->description('FormResponse ULID for mapping actions.'),
            'model_ids' => $schema->array()->items($schema->string())->description('Target recipient model IDs for send_invitations.'),
            'overwrite' => $schema->boolean()->description('Overwrite existing non-empty student attributes when applying mapping (defaults to false).'),
            'confirm' => $schema->boolean()->description('Set true after explicit confirmation for send_invitations or apply_mapping.'),
        ];
    }

    /** @param array<string, mixed> $validated */
    private function previewInvitations(\App\Models\User $user, FormsAuthorization $auth, string $tenantKey, array $validated): ResponseFactory
    {
        if (! $auth->allows($user, 'invitations.view') && ! $auth->allows($user, 'invitations.create')) {
            throw new AuthorizationException('You are not permitted to preview form invitations.');
        }

        $form = $this->findTenantForm($tenantKey, $validated['form_id'] ?? null);
        $preview = app(FormInvitationService::class)->preview($form);

        return Response::structured([
            'preview' => true,
            'requires_confirmation' => true,
            'form_id' => $form->id,
            'form_title' => $form->title,
            'candidates_count' => count($preview),
            'sample_candidates' => array_slice($preview, 0, 25),
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function sendInvitations(\App\Models\User $user, FormsAuthorization $auth, string $tenantKey, array $validated): ResponseFactory
    {
        if (! $auth->allows($user, 'invitations.create')) {
            throw new AuthorizationException('You are not permitted to send form invitations.');
        }
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Sending invitations requires confirm=true after running preview_invitations.');
        }

        $form = $this->findTenantForm($tenantKey, $validated['form_id'] ?? null);
        $modelIds = is_array($validated['model_ids'] ?? null) ? $validated['model_ids'] : [];
        if ($modelIds === []) {
            throw new InvalidArgumentException('Provide at least one target ID in model_ids.');
        }

        $result = app(FormInvitationService::class)->send($form, $modelIds, $user);

        return Response::structured([
            'queued' => true,
            'form_id' => $form->id,
            'created' => $result['created'],
            'skipped' => $result['skipped'],
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function previewMapping(\App\Models\User $user, FormsAuthorization $auth, string $tenantKey, array $validated): ResponseFactory
    {
        if (! $auth->allows($user, 'apply')) {
            throw new AuthorizationException('You are not permitted to preview or apply form response mappings.');
        }

        $response = $this->findTenantResponse($tenantKey, $validated['response_id'] ?? null);
        $response->load(['form.fields', 'links']);

        $mappedFields = $response->form->fields
            ->filter(static fn (FormField $f): bool => is_array($f->mapping) && $f->mapping !== [])
            ->map(static fn (FormField $f): array => [
                'field_key' => $f->field_key,
                'label' => $f->label,
                'mapping' => $f->mapping,
                'is_sensitive' => (bool) $f->is_sensitive,
            ])
            ->values()
            ->all();

        return Response::structured([
            'preview' => true,
            'requires_confirmation' => true,
            'response_id' => $response->id,
            'form_id' => $response->form_id,
            'current_status' => is_object($response->status) ? $response->status->value : (string) $response->status,
            'linked_records_count' => $response->links->count(),
            'mapped_fields' => $mappedFields,
            'overwrite_requested' => $this->parseBoolean($validated['overwrite'] ?? false),
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function applyMapping(\App\Models\User $user, FormsAuthorization $auth, string $tenantKey, array $validated): ResponseFactory
    {
        if (! $auth->allows($user, 'apply')) {
            throw new AuthorizationException('You are not permitted to apply form response mappings.');
        }
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Applying a form mapping requires confirm=true after running preview_mapping.');
        }

        $response = $this->findTenantResponse($tenantKey, $validated['response_id'] ?? null);
        $overwrite = $this->parseBoolean($validated['overwrite'] ?? false);
        $applied = app(FormMappingService::class)->apply($response, $overwrite, $user);

        return Response::structured([
            'applied' => true,
            'response_id' => $applied->id,
            'status' => is_object($applied->status) ? $applied->status->value : (string) $applied->status,
            'applied_at' => $applied->applied_at?->toIso8601String(),
        ]);
    }

    private function findTenantForm(string $tenantKey, mixed $rawId): Form
    {
        $id = is_string($rawId) ? mb_trim($rawId) : '';
        if ($id === '') {
            throw new InvalidArgumentException('A valid form_id (ULID) is required.');
        }

        $form = Form::query()->forTenant($tenantKey)->whereKey($id)->first();
        if (! $form instanceof Form) {
            throw new AuthorizationException("Form [{$id}] was not found in the active school.");
        }

        return $form;
    }

    private function findTenantResponse(string $tenantKey, mixed $rawId): FormResponse
    {
        $id = is_string($rawId) ? mb_trim($rawId) : '';
        if ($id === '') {
            throw new InvalidArgumentException('A valid response_id (ULID) is required.');
        }

        $response = FormResponse::query()->where('tenant_key', $tenantKey)->whereKey($id)->first();
        if (! $response instanceof FormResponse) {
            throw new AuthorizationException("Form response [{$id}] was not found in the active school.");
        }

        return $response;
    }
}
