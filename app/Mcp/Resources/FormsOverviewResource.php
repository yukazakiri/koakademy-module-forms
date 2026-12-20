<?php

declare(strict_types=1);

namespace Modules\Forms\Mcp\Resources;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;
use Modules\Forms\Models\Form;
use Modules\Forms\Services\FormsAuthorization;

#[Name('forms-overview')]
#[Uri('module://forms/overview')]
#[MimeType('application/json')]
#[Description('School-scoped overview of draft, published, and closed forms with response totals (Admin only).')]
final class FormsOverviewResource extends Resource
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

    public function handle(Request $request): Response
    {
        $user = $this->requireAdmin($request);
        if (! app(FormsAuthorization::class)->allows($user, 'view')) {
            throw new AuthorizationException('You are not permitted to view forms overview.');
        }

        $school = $this->school();
        $tenantKey = (string) $school->id;

        $forms = Form::query()
            ->forTenant($tenantKey)
            ->withCount('responses')
            ->latest('updated_at')
            ->limit(50)
            ->get();

        $byStatus = ['draft' => 0, 'published' => 0, 'closed' => 0];
        $recent = [];
        foreach ($forms as $form) {
            $status = is_object($form->status) ? $form->status->value : (string) $form->status;
            if (isset($byStatus[$status])) {
                $byStatus[$status]++;
            }
            $recent[] = [
                'id' => $form->id,
                'title' => $form->title,
                'status' => $status,
                'responses_count' => (int) $form->responses_count,
            ];
        }

        return Response::text((string) json_encode([
            'school_id' => $school->id,
            'total_forms' => $forms->count(),
            'status_counts' => $byStatus,
            'forms' => $recent,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
