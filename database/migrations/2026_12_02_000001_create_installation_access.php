<?php

declare(strict_types=1);

use App\Enums\PrincipalTypeEnum;
use App\Models\Principal;
use App\Services\Access\OrganisationPerimeterService;
use App\Services\Access\ResourceAccessGovernanceService;
use Illuminate\Database\Migrations\Migration;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Resources\WriteResourceGrantAction;

/** Provisions the reviewed instance administration and instance API grants through Access. */
return new class extends Migration
{
    private const string SOURCE = '00000000-0000-4000-8000-000000000002';

    public function up(): void
    {
        $principals = app(PrincipalDirectoryContract::class);
        $service = $principals->instance(PrincipalTypeEnum::InstanceService->value, 'Instance Admin API');
        $ceiling = Principal::unguarded(fn (): Principal => Principal::query()->createOrFirst(
            ['type' => 'ceiling', 'organisation_id' => null],
            ['name' => 'Instance Admin API ceiling'],
        ));
        $grants = app(WriteResourceGrantAction::class);

        app(ResourceAccessGovernanceService::class)->provision(null, ['provision-create'], function () use ($service, $ceiling, $grants): void {
            foreach ([
                [GrantSubjectEnum::Audience, OrganisationPerimeterService::PLATFORM_AUDIENCE, 'administer'],
                [GrantSubjectEnum::Principal, $service->id, 'api'],
                [GrantSubjectEnum::Principal, $ceiling->id, 'api'],
            ] as $slot => [$kind, $subject, $action]) {
                $grants->create(new ResourceGrantData(
                    $kind,
                    $subject,
                    null,
                    OrganisationPerimeterService::INSTALLATION,
                    new ResourceScopeData('boundary'),
                    $action,
                    GrantEffectEnum::Allow,
                    source: OrganisationPerimeterService::BOOTSTRAP_SOURCE,
                    sourcePublicId: self::SOURCE,
                    sourceSlot: $slot,
                    sourceRevision: 1,
                ), isProvisioning: true);
            }
        });
    }

    public function down(): void
    {
        // The package migration rolls back the registry, grants and profiles immediately after this migration.
    }
};
