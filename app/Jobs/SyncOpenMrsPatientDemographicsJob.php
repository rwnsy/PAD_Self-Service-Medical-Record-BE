<?php

namespace App\Jobs;

use App\Models\OpenmrsPatientLink;
use App\Models\User;
use App\Services\OpenMrsPatientService;
use App\Services\OpenMrsService;
use App\Services\PatientProvisioningService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

class SyncOpenMrsPatientDemographicsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 120;

    public function __construct(public readonly int $userId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'openmrs-sync-demographics-user-'.$this->userId;
    }

    public function handle(
        OpenMrsService $openMrs,
        OpenMrsPatientService $patientService,
        PatientProvisioningService $provisioningService,
    ): void {
        $user = User::query()->find($this->userId);
        if ($user === null) {
            return;
        }

        if (! $provisioningService->hasOpenMrsConsent($user) || ! $provisioningService->isDemographicProfileComplete($user)) {
            return;
        }

        $link = OpenmrsPatientLink::query()
            ->where('user_id', $user->user_id)
            ->first();

        if ($link === null || $link->status !== OpenmrsPatientLink::StatusLinked || ! is_string($link->patient_uuid) || $link->patient_uuid === '') {
            return;
        }

        if (! (bool) config('services.openmrs.patient_provisioning.enabled', false)) {
            return;
        }

        try {
            $config = $openMrs->getActiveConfig();
            $personUuid = $patientService->resolvePersonUuid($config, $link->patient_uuid, $link->person_uuid);

            if ($link->person_uuid !== $personUuid) {
                $link->forceFill(['person_uuid' => $personUuid])->save();
            }

            $patientService->updatePatientDemographics($config, $user, $personUuid);
            $openMrs->logIntegration($user, 'patient_demographic_sync', 'SUCCESS');
        } catch (Throwable $e) {
            $errorCode = $e instanceof RuntimeException && preg_match('/^[a-z0-9_]{2,64}$/', $e->getMessage()) === 1
                ? $e->getMessage()
                : 'unexpected_error';
            $openMrs->logIntegration($user, 'patient_demographic_sync', 'ERROR', $errorCode);
        }
    }
}
