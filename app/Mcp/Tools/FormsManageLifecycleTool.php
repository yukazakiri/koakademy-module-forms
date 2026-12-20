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
use Modules\Forms\Services\FormLifecycleService;
use Modules\Forms\Services\FormsAuthorization;
use Modules\Forms\Services\FormTemplateService;

#[Name('forms-manage-lifecycle-tool')]
#[Description('Create draft forms (optionally from a template), update form metadata, preview publish/close impact, or publish/close forms within the active school (Admin only).')]
#[IsDestructive]
#[ReadOnlyActions(['preview_publish', 'preview_close'])]
final class FormsManageLifecycleTool extends Tool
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

        return $auth->allows($user, 'create')
            || $auth->allows($user, 'update')
            || $auth->allows($user, 'publish');
    }

    public function handle(Request $request): ResponseFactory
    {
        $rawAction = mb_strtolower(mb_trim((string) $request->get('action', 'preview_publish')));
        $isReadOnly = in_array($rawAction, ['preview_publish', 'preview_close'], true);

        $user = $isReadOnly ? $this->requireAdmin($request) : $this->requireAdminWrite($request);
        $school = $this->school(forMutation: ! $isReadOnly);
        $tenantKey = (string) $school->id;
        $auth = app(FormsAuthorization::class);

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['create_from_template', 'update', 'preview_publish', 'publish', 'preview_close', 'close'])],
            'form_id' => ['nullable', 'string', 'max:64'],
            'template_key' => ['nullable', 'string', 'max:120'],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'access_mode' => ['nullable', 'string', Rule::in(['authenticated', 'guest_identifier', 'anonymous', 'invitation'])],
            'closes_at' => ['nullable', 'date'],
            'confirm' => ['nullable', 'boolean'],
        ]);

        return match ($validated['action']) {
            'create_from_template' => $this->createFromTemplate($user, $auth, $validated),
            'update' => $this->updateForm($user, $auth, $tenantKey, $validated),
            'preview_publish' => $this->previewTransition($user, $auth, $tenantKey, $validated, 'publish'),
            'publish' => $this->publishForm($user, $auth, $tenantKey, $validated),
            'preview_close' => $this->previewTransition($user, $auth, $tenantKey, $validated, 'close'),
            'close' => $this->closeForm($user, $auth, $tenantKey, $validated),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create_from_template', 'update', 'preview_publish', 'publish', 'preview_close', 'close'])->required(),
            'form_id' => $schema->string()->max(64)->description('Target form ULID.'),
            'template_key' => $schema->string()->max(120)->description('Template key from forms-catalog-tool (action="list_templates").'),
            'title' => $schema->string()->max(255)->description('Form title.'),
            'description' => $schema->string()->max(5000)->description('Form description.'),
            'access_mode' => $schema->string()->enum(['authenticated', 'guest_identifier', 'anonymous', 'invitation']),
            'closes_at' => $schema->string()->description('Optional ISO-8601 close date/time.'),
            'confirm' => $schema->boolean()->description('Set true after explicit confirmation for mutating actions.'),
        ];
    }

    /** @param array<string, mixed> $validated */
    private function createFromTemplate(\App\Models\User $user, FormsAuthorization $auth, array $validated): ResponseFactory
    {
        if (! $auth->allows($user, 'create')) {
            throw new AuthorizationException('You are not permitted to create forms.');
        }
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Creating a form requires confirm=true.');
        }

        $templateKey = mb_trim((string) ($validated['template_key'] ?? ''));
        if ($templateKey === '') {
            throw new InvalidArgumentException('A template_key is required for create_from_template.');
        }

        $templates = app(FormTemplateService::class);
        $definition = $templates->definition($templateKey);
        if (! is_array($definition)) {
            throw new InvalidArgumentException("Form template [{$templateKey}] was not found.");
        }

        $payload = [
            ...$definition,
            'template_id' => $templates->templateId($templateKey),
            'title' => mb_trim((string) ($validated['title'] ?? ($definition['title'] ?? $templateKey))),
            'description' => $validated['description'] ?? ($definition['description'] ?? null),
            'access_mode' => $validated['access_mode'] ?? ($definition['access_mode'] ?? 'authenticated'),
            'closes_at' => $validated['closes_at'] ?? null,
        ];

        $form = app(FormLifecycleService::class)->create($payload, $user);

        return Response::structured([
            'created' => true,
            'form_id' => $form->id,
            'title' => $form->title,
            'slug' => $form->slug,
            'status' => is_object($form->status) ? $form->status->value : (string) $form->status,
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function updateForm(\App\Models\User $user, FormsAuthorization $auth, string $tenantKey, array $validated): ResponseFactory
    {
        if (! $auth->allows($user, 'update')) {
            throw new AuthorizationException('You are not permitted to update forms.');
        }
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Updating a form requires confirm=true.');
        }

        $form = $this->findTenantForm($tenantKey, $validated['form_id'] ?? null);
        $payload = [];
        foreach (['title', 'description', 'access_mode', 'closes_at'] as $field) {
            if (array_key_exists($field, $validated)) {
                $payload[$field] = $validated[$field];
            }
        }
        if ($payload === []) {
            throw new InvalidArgumentException('Provide at least one updatable field.');
        }

        $updated = app(FormLifecycleService::class)->update($form, $payload);

        return Response::structured([
            'updated' => true,
            'form_id' => $updated->id,
            'title' => $updated->title,
            'status' => is_object($updated->status) ? $updated->status->value : (string) $updated->status,
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function previewTransition(\App\Models\User $user, FormsAuthorization $auth, string $tenantKey, array $validated, string $target): ResponseFactory
    {
        if (! $auth->allows($user, 'publish')) {
            throw new AuthorizationException('You are not permitted to publish or close forms.');
        }

        $form = $this->findTenantForm($tenantKey, $validated['form_id'] ?? null);
        $form->loadCount(['fields', 'responses']);

        return Response::structured([
            'preview' => true,
            'target_action' => $target,
            'requires_confirmation' => true,
            'form_id' => $form->id,
            'title' => $form->title,
            'current_status' => is_object($form->status) ? $form->status->value : (string) $form->status,
            'access_mode' => is_object($form->access_mode) ? $form->access_mode->value : (string) $form->access_mode,
            'fields_count' => (int) $form->fields_count,
            'responses_count' => (int) $form->responses_count,
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function publishForm(\App\Models\User $user, FormsAuthorization $auth, string $tenantKey, array $validated): ResponseFactory
    {
        if (! $auth->allows($user, 'publish')) {
            throw new AuthorizationException('You are not permitted to publish forms.');
        }
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Publishing a form requires confirm=true after running preview_publish.');
        }

        $form = $this->findTenantForm($tenantKey, $validated['form_id'] ?? null);
        $published = app(FormLifecycleService::class)->publish($form);

        return Response::structured([
            'published' => true,
            'form_id' => $published->id,
            'status' => is_object($published->status) ? $published->status->value : (string) $published->status,
            'published_at' => $published->published_at?->toIso8601String(),
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function closeForm(\App\Models\User $user, FormsAuthorization $auth, string $tenantKey, array $validated): ResponseFactory
    {
        if (! $auth->allows($user, 'publish')) {
            throw new AuthorizationException('You are not permitted to close forms.');
        }
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Closing a form requires confirm=true after running preview_close.');
        }

        $form = $this->findTenantForm($tenantKey, $validated['form_id'] ?? null);
        $closed = app(FormLifecycleService::class)->close($form);

        return Response::structured([
            'closed' => true,
            'form_id' => $closed->id,
            'status' => is_object($closed->status) ? $closed->status->value : (string) $closed->status,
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
}
