<?php

declare(strict_types=1);

namespace Modules\Forms\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use App\Models\Student;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Forms\Models\FormInvitation;

#[Name('forms-my-invitations-tool')]
#[Description('List pending or completed form invitations assigned strictly to the authenticated student within the active school. Never exposes invitation tokens or peer responses.')]
#[IsReadOnly]
final class FormsMyInvitationsTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleStudent(requireSelfService: false);
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);
        $school = $this->school();
        $student = $this->resolveStudentForCaller($user);

        $validated = $request->validate([
            'include_completed' => ['nullable', 'boolean'],
        ]);

        $includeCompleted = $this->parseBoolean($validated['include_completed'] ?? false);

        $query = FormInvitation::query()
            ->where('model_type', Student::class)
            ->where('model_id', (string) $student->id)
            ->whereHas('form', static fn ($q) => $q->where('tenant_key', (string) $school->id))
            ->with('form')
            ->latest('created_at');

        if (! $includeCompleted) {
            $query->whereIn('status', ['pending', 'sent']);
        }

        $invitations = $query->limit(30)->get()->map(static fn (FormInvitation $inv): array => [
            'invitation_id' => $inv->id,
            'form_id' => $inv->form_id,
            'form_title' => $inv->form?->title,
            'form_description' => $inv->form?->description,
            'status' => $inv->status,
            'is_usable' => $inv->isUsable(),
            'expires_at' => $inv->expires_at?->toIso8601String(),
            'completed_at' => $inv->completed_at?->toIso8601String(),
        ])->values()->all();

        return Response::structured([
            'school_id' => $school->id,
            'student_id' => $student->id,
            'count' => count($invitations),
            'invitations' => $invitations,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'include_completed' => $schema->boolean()->description('Include already completed invitations (defaults to false).'),
        ];
    }
}
