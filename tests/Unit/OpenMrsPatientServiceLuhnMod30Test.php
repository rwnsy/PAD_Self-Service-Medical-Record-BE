<?php

use App\Services\OpenMrsPatientService;
use App\Services\OpenMrsService;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

test('computeLuhnMod30CheckDigit computes the expected check character and full identifier', function (
    string $body,
    string $expectedCheck,
    string $expectedFullIdentifier,
) {
    $service = new OpenMrsPatientService(new OpenMrsService);

    $check = $service->computeLuhnMod30CheckDigit($body);

    expect($check)->toBe($expectedCheck)
        ->and($body.$check)->toBe($expectedFullIdentifier);
})->with([
    'server known vector 10001' => ['10001', 'V', '10001V'],
    'MR000001' => ['MR000001', 'N', 'MR000001N'],
    'MR000002' => ['MR000002', 'L', 'MR000002L'],
]);

test('generateIdentifier produces MR000001N for ID 1 with prefix MR and luhn_mod30 without HTTP or DB', function () {
    $container = Container::getInstance();
    $hadConfig = $container->bound('config');
    $previousConfig = $hadConfig ? $container->make('config') : null;

    $container->instance('config', new Repository([
        'services' => [
            'openmrs' => [
                'patient_provisioning' => [
                    'identifier_prefix' => 'MR',
                    'identifier_check_digit' => 'luhn_mod30',
                ],
            ],
        ],
    ]));

    try {
        $service = new OpenMrsPatientService(new OpenMrsService);

        expect($service->generateIdentifier(1))->toBe('MR000001N');
    } finally {
        if ($hadConfig) {
            $container->instance('config', $previousConfig);
        } else {
            $container->forgetInstance('config');
            unset($container['config']);
        }
    }
});
