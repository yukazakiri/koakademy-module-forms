<?php

declare(strict_types=1);

namespace Modules\Forms\Mcp\Prompts;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;
use Modules\Forms\Services\FormsAuthorization;

#[Name('forms-campaign-assistant-prompt')]
#[Description('End-to-end admin workflow to create a form from a template, publish it, preview/queue invitations, summarize responses, and safely apply student record mappings.')]
final class FormsCampaignAssistantPrompt extends Prompt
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

    /**
     * @return list<Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('goal', 'Goal (e.g. launch student survey, review responses, apply profile mapping).', required: false),
        ];
    }

    /**
     * @return list<Response>
     */
    public function handle(Request $request): array
    {
        $this->requireAdmin($request);
        $goal = is_scalar($request->get('goal')) ? mb_trim((string) $request->get('goal')) : 'Manage school forms';

        return [
            Response::text(
                "Assist the administrator with KoAkademy Forms (goal: {$goal}):\n"
                ."1. Read `module://forms/overview` or call `forms-catalog-tool` (`list_forms` / `list_templates`).\n"
                ."2. Before publishing, closing, sending invitations, or applying student profile mappings, always run the corresponding `preview_*` action first.\n"
                ."3. Never expose anonymous respondent identities or raw invitation tokens; sensitive fields remain masked in response listings.\n"
                .'4. Only execute mutations with `confirm: true` after explicit administrator approval.'
            )->asAssistant(),
        ];
    }
}
