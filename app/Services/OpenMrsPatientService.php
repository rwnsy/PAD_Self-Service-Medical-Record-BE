<?php

namespace App\Services;

use App\Models\OpenmrsConfig;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use InvalidArgumentException;
use RuntimeException;

class OpenMrsPatientService
{
    public const ERROR_NOT_ENABLED = 'provisioning_not_enabled';

    public const ERROR_CONFIG_INCOMPLETE = 'provisioning_config_incomplete';

    public const ERROR_PROFILE_INCOMPLETE = 'profile_incomplete';

    public const ERROR_CONNECTION_FAILED = 'connection_failed';

    public const ERROR_INVALID_RESPONSE = 'invalid_response';

    public const ERROR_PATIENT_AMBIGUOUS = 'patient_ambiguous';

    private const LUHN_MOD30_CHARS = '0123456789ACDEFGHJKLMNPRTUVWXY';

    public function __construct(private readonly OpenMrsService $openMrs) {}

    /**
     * Hasilkan identifier pasien internal yang stabil dan deterministik dari ID baris mapping.
     *Mendukung algoritma check-digit OpenMRS: `luhn_mod30` (IdGen LuhnMod30IdentifierValidator),
     * `luhn` (Luhn mod-10), atau `none`.
     */
    public function generateIdentifier(int $linkId): string
    {
        if ($linkId <= 0) {
            throw new InvalidArgumentException('Link ID must be a positive integer.');
        }

        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) config('services.openmrs.patient_provisioning.identifier_prefix', 'MR')) ?: 'MR');
        $base = $prefix.str_pad((string) $linkId, 6, '0', STR_PAD_LEFT);
        $algorithm = strtolower((string) config('services.openmrs.patient_provisioning.identifier_check_digit', 'luhn_mod30'));

        return match ($algorithm) {
            'luhn_mod30' => $base.$this->computeLuhnMod30CheckDigit($base),
            'luhn' => $base.$this->computeLuhnMod10CheckDigit($base),
            'none' => $base,
            default => throw new RuntimeException(self::ERROR_CONFIG_INCOMPLETE),
        };
    }

    /**
     * Hitung check digit Luhn Mod-30 sesuai OpenMRS IdGen `LuhnMod30IdentifierValidator`
     * (base alphabet: `0123456789ACDEFGHJKLMNPRTUVWXY`).
     */
    public function computeLuhnMod30CheckDigit(string $baseIdentifier): string
    {
        $chars = self::LUHN_MOD30_CHARS;
        $baseLen = strlen($chars);
        $clean = strtoupper(trim($baseIdentifier));

        if ($clean === '') {
            throw new InvalidArgumentException('Base identifier cannot be empty.');
        }

        $factor = 2;
        $sum = 0;

        for ($i = strlen($clean) - 1; $i >= 0; $i--) {
            $codePoint = strpos($chars, $clean[$i]);
            if ($codePoint === false) {
                throw new InvalidArgumentException('Base identifier contains character outside Luhn Mod-30 alphabet.');
            }

            $addend = $factor * $codePoint;
            $factor = ($factor === 2) ? 1 : 2;
            $addend = intdiv($addend, $baseLen) + ($addend % $baseLen);
            $sum += $addend;
        }

        $remainder = $sum % $baseLen;
        $checkCodePoint = ($baseLen - $remainder) % $baseLen;

        return $chars[$checkCodePoint];
    }

    /**
     * Hitung check digit Luhn Mod-10 standar (digit numerik).
     */
    public function computeLuhnMod10CheckDigit(string $baseIdentifier): string
    {
        $digitsOnly = preg_replace('/\D/', '', $baseIdentifier);
        if (! is_string($digitsOnly) || $digitsOnly === '') {
            throw new InvalidArgumentException('Luhn Mod-10 requires at least one numeric digit.');
        }

        $factor = 2;
        $sum = 0;

        for ($i = strlen($digitsOnly) - 1; $i >= 0; $i--) {
            $addend = $factor * (int) $digitsOnly[$i];
            $factor = ($factor === 2) ? 1 : 2;
            if ($addend > 9) {
                $addend -= 9;
            }
            $sum += $addend;
        }

        $checkDigit = (10 - ($sum % 10)) % 10;

        return (string) $checkDigit;
    }

    /**
     * Periksa apakah konfigurasi provisioning OpenMRS mengizinkan pengiriman POST.
     *
     * @return array{identifier_type_uuid: string, location_uuid: string|null}
     */
    public function validateProvisioningPrerequisites(): array
    {
        $enabled = (bool) config('services.openmrs.patient_provisioning.enabled', false);
        if (! $enabled) {
            throw new RuntimeException(self::ERROR_NOT_ENABLED);
        }

        $identifierTypeUuid = trim((string) config('services.openmrs.patient_provisioning.identifier_type_uuid', ''));
        if (! $this->isValidUuid($identifierTypeUuid)) {
            throw new RuntimeException(self::ERROR_CONFIG_INCOMPLETE);
        }

        $locationRaw = config('services.openmrs.patient_provisioning.identifier_location_uuid');
        $locationUuid = is_string($locationRaw) && trim($locationRaw) !== '' ? trim($locationRaw) : null;

        if ($locationUuid !== null && ! $this->isValidUuid($locationUuid)) {
            throw new RuntimeException(self::ERROR_CONFIG_INCOMPLETE);
        }

        return [
            'identifier_type_uuid' => $identifierTypeUuid,
            'location_uuid' => $locationUuid,
        ];
    }

    /**
     * Bangun payload POST `/ws/rest/v1/patient` untuk OpenMRS 2.4.2 (nested `person` + `identifiers`).
     * Tidak menyertakan NIK, password, token, atau data internal aplikasi.
     *
     * @return array{person: array<string, mixed>, identifiers: list<array<string, mixed>>}
     */
    public function buildPatientPayload(User $user, string $identifier): array
    {
        $prereqs = $this->validateProvisioningPrerequisites();

        $fullName = trim((string) $user->name);
        $gender = strtoupper(trim((string) $user->gender));
        $birthdate = $user->date_of_birth?->format('Y-m-d');

        if ($fullName === '' || ! in_array($gender, ['MALE', 'FEMALE'], true) || ! is_string($birthdate) || $birthdate === '') {
            throw new RuntimeException(self::ERROR_PROFILE_INCOMPLETE);
        }

        [$givenName, $familyName] = $this->splitPersonName($fullName);
        $openMrsGender = $gender === 'MALE' ? 'M' : 'F';

        $identifierPayload = [
            'identifier' => $identifier,
            'identifierType' => $prereqs['identifier_type_uuid'],
            'preferred' => true,
        ];

        if ($prereqs['location_uuid'] !== null) {
            $identifierPayload['location'] = $prereqs['location_uuid'];
        }

        return [
            'person' => [
                'names' => [
                    [
                        'givenName' => $givenName,
                        'familyName' => $familyName,
                    ],
                ],
                'gender' => $openMrsGender,
                'birthdate' => $birthdate,
            ],
            'identifiers' => [
                $identifierPayload,
            ],
        ];
    }

    /**
     * Kirim POST `/ws/rest/v1/patient` ke OpenMRS dan kembalikan UUID Patient serta UUID Person (jika tersedia pada representasi).
     *
     * @return array{uuid: string, person_uuid: string|null, outcome: 'definitive'|'uncertain'}
     */
    public function createPatient(OpenmrsConfig $config, User $user, string $identifier): array
    {
        $payload = $this->buildPatientPayload($user, $identifier);
        $request = $this->openMrs->pendingRequest($config);

        try {
            $response = $request->post('/ws/rest/v1/patient', $payload);
        } catch (ConnectionException) {
            throw new RuntimeException(self::ERROR_CONNECTION_FAILED);
        }

        if ($response->redirect()) {
            throw new RuntimeException('http_'.$response->status());
        }

        if (! $response->successful()) {
            throw new RuntimeException('http_'.$response->status());
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException(self::ERROR_INVALID_RESPONSE);
        }

        $uuid = $json['uuid'] ?? null;
        if (! is_string($uuid) || ! $this->isValidUuid($uuid)) {
            throw new RuntimeException(self::ERROR_INVALID_RESPONSE);
        }

        $personUuidRaw = $json['person']['uuid'] ?? null;
        $personUuid = is_string($personUuidRaw) && $this->isValidUuid($personUuidRaw)
            ? strtolower($personUuidRaw)
            : null;

        return [
            'uuid' => strtolower($uuid),
            'person_uuid' => $personUuid,
            'outcome' => 'definitive',
        ];
    }

    /**
     * Ambil `person.uuid` dari representasi Patient OpenMRS (`GET /ws/rest/v1/patient/{patientUuid}`).
     * Tidak mengasumsikan `patient_uuid` selalu sama dengan `person_uuid`.
     */
    public function resolvePersonUuid(OpenmrsConfig $config, string $patientUuid, ?string $storedPersonUuid = null): string
    {
        if (is_string($storedPersonUuid) && $this->isValidUuid(trim($storedPersonUuid))) {
            return strtolower(trim($storedPersonUuid));
        }

        $patientUuid = strtolower(trim($patientUuid));
        if (! $this->isValidUuid($patientUuid)) {
            throw new RuntimeException(self::ERROR_CONFIG_INCOMPLETE);
        }

        $request = $this->openMrs->pendingRequest($config);

        try {
            $response = $request->get('/ws/rest/v1/patient/'.$patientUuid, [
                'v' => 'custom:(uuid,person:(uuid))',
            ]);
        } catch (ConnectionException) {
            throw new RuntimeException(self::ERROR_CONNECTION_FAILED);
        }

        if ($response->redirect() || ! $response->successful()) {
            throw new RuntimeException('http_'.$response->status());
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException(self::ERROR_INVALID_RESPONSE);
        }

        $personUuid = $json['person']['uuid'] ?? null;
        if (! is_string($personUuid) || ! $this->isValidUuid($personUuid)) {
            throw new RuntimeException(self::ERROR_INVALID_RESPONSE);
        }

        return strtolower($personUuid);
    }

    /**
     * Perbarui data demografis (`names`, `gender`, `birthdate`) pada Person OpenMRS
     * melalui `POST /ws/rest/v1/person/{personUuid}` menggunakan UUID Person yang terverifikasi,
     * tanpa membuat Patient baru.
     */
    public function updatePatientDemographics(OpenmrsConfig $config, User $user, string $personUuid): void
    {
        $personUuid = strtolower(trim($personUuid));
        if (! $this->isValidUuid($personUuid)) {
            throw new RuntimeException(self::ERROR_CONFIG_INCOMPLETE);
        }

        $fullName = trim((string) $user->name);
        $gender = strtoupper(trim((string) $user->gender));
        $birthdate = $user->date_of_birth?->format('Y-m-d');

        if ($fullName === '' || ! in_array($gender, ['MALE', 'FEMALE'], true) || ! is_string($birthdate) || $birthdate === '') {
            throw new RuntimeException(self::ERROR_PROFILE_INCOMPLETE);
        }

        [$givenName, $familyName] = $this->splitPersonName($fullName);
        $openMrsGender = $gender === 'MALE' ? 'M' : 'F';

        $payload = [
            'names' => [
                [
                    'givenName' => $givenName,
                    'familyName' => $familyName,
                ],
            ],
            'gender' => $openMrsGender,
            'birthdate' => $birthdate,
        ];

        $request = $this->openMrs->pendingRequest($config);

        try {
            $response = $request->post('/ws/rest/v1/person/'.$personUuid, $payload);
        } catch (ConnectionException) {
            throw new RuntimeException(self::ERROR_CONNECTION_FAILED);
        }

        if ($response->redirect() || ! $response->successful()) {
            throw new RuntimeException('http_'.$response->status());
        }
    }

    /**
     * Cari Patient (beserta `person.uuid` jika ada) di OpenMRS berdasarkan `patient_identifier` aplikasi.
     *
     * @return array{uuid: string, person_uuid: string|null}|null
     */
    public function findPatientIdentityByIdentifier(OpenmrsConfig $config, string $identifier): ?array
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        $request = $this->openMrs->pendingRequest($config);

        try {
            $response = $request->get('/ws/rest/v1/patient', [
                'identifier' => $identifier,
                'v' => 'custom:(uuid,person:(uuid),identifiers:(identifier,voided))',
            ]);
        } catch (ConnectionException) {
            throw new RuntimeException(self::ERROR_CONNECTION_FAILED);
        }

        if ($response->redirect() || ! $response->successful()) {
            throw new RuntimeException('http_'.$response->status());
        }

        $json = $response->json();
        if (! is_array($json) || ! is_array($json['results'] ?? null)) {
            throw new RuntimeException(self::ERROR_INVALID_RESPONSE);
        }

        $matches = [];
        foreach ($json['results'] as $patient) {
            if (! is_array($patient)) {
                continue;
            }
            $uuid = $patient['uuid'] ?? null;
            if (! is_string($uuid) || ! $this->isValidUuid($uuid)) {
                continue;
            }
            if ($this->hasExactActiveIdentifier($patient, $identifier)) {
                $personUuidRaw = $patient['person']['uuid'] ?? null;
                $personUuid = is_string($personUuidRaw) && $this->isValidUuid($personUuidRaw)
                    ? strtolower($personUuidRaw)
                    : null;

                $matches[strtolower($uuid)] = [
                    'uuid' => strtolower($uuid),
                    'person_uuid' => $personUuid,
                ];
            }
        }

        if (count($matches) > 1) {
            throw new RuntimeException(self::ERROR_PATIENT_AMBIGUOUS);
        }

        return array_values($matches)[0] ?? null;
    }

    /**
     * Cari UUID Patient di OpenMRS berdasarkan `patient_identifier` aplikasi untuk rekonsiliasi.
     */
    public function findPatientUuidByIdentifier(OpenmrsConfig $config, string $identifier): ?string
    {
        $identity = $this->findPatientIdentityByIdentifier($config, $identifier);

        return $identity['uuid'] ?? null;
    }

    /**
     * Tentukan apakah error code dari percobaan POST bersifat definitif (aman dianggap gagal tanpa
     * membuat Patient di OpenMRS) atau tidak pasti (wajib rekonsiliasi, dilarang POST ulang otomatis).
     */
    public function isDefinitivePreCreationFailure(string $errorCode): bool
    {
        return in_array($errorCode, [
            self::ERROR_NOT_ENABLED,
            self::ERROR_CONFIG_INCOMPLETE,
            self::ERROR_PROFILE_INCOMPLETE,
            'OpenMRS integration is not configured.',
            'credential_invalid',
            'endpoint_rejected',
            'http_400',
            'http_401',
            'http_403',
            'http_404',
            'http_422',
        ], true);
    }

    /**
     * Pisahkan nama lengkap menjadi `givenName` dan `familyName` yang wajib ada pada PersonName OpenMRS 2.4.2.
     * Jika user hanya memiliki satu kata nama, `familyName` diisi `-` agar validasi PersonName OpenMRS terpenuhi.
     *
     * @return array{0: string, 1: string}
     */
    public function splitPersonName(string $fullName): array
    {
        $normalized = preg_replace('/\s+/', ' ', trim($fullName)) ?: '';
        $parts = explode(' ', $normalized);

        if (count($parts) === 1) {
            return [$parts[0], '-'];
        }

        $familyName = (string) array_pop($parts);
        $givenName = implode(' ', $parts);

        return [$givenName, $familyName];
    }

    /**
     * @param  array<string, mixed>  $patient
     */
    private function hasExactActiveIdentifier(array $patient, string $identifier): bool
    {
        $identifiers = is_array($patient['identifiers'] ?? null) ? $patient['identifiers'] : [];

        foreach ($identifiers as $item) {
            if (is_array($item) && ($item['voided'] ?? false) !== true && ($item['identifier'] ?? null) === $identifier) {
                return true;
            }
        }

        return false;
    }

    private function isValidUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1
            || preg_match('/^[0-9a-f]{32,38}$/i', $value) === 1;
    }
}
