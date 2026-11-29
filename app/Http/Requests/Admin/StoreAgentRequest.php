<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Data\AgentData;
use App\Enums\PrincipalTypeEnum;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Admin → Agents: a new agent or service principal (#317) with a name, a kind, the organisation
 * it acts in and, optionally, the email of the member who owns it. Membership of the owner is
 * checked by CreateAgentAction, under its transaction.
 */
final class StoreAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', Principal::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', Rule::in(PrincipalTypeEnum::agentValues())],
            'organisation_id' => ['required', 'uuid', Rule::exists('organizations', 'id')->whereNull('deleted_at')],
            'owner_email' => ['nullable', 'string', 'email', 'max:255', Rule::exists('users', 'email')],
        ];
    }

    public function agentData(): AgentData
    {
        $ownerEmail = $this->validated('owner_email');
        $ownerUserId = is_string($ownerEmail) && $ownerEmail !== ''
            ? User::query()->where('email', $ownerEmail)->value('id')
            : null;

        return new AgentData(
            name: (string) $this->validated('name'),
            type: PrincipalTypeEnum::from((string) $this->validated('type')),
            organisationId: (string) $this->validated('organisation_id'),
            ownerUserId: is_numeric($ownerUserId) ? (int) $ownerUserId : null,
        );
    }
}
