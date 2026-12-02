<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'id_token_audience' => env('GOOGLE_ID_TOKEN_AUDIENCE'),
    ],

    'openmrs' => [
        'allowed_hosts' => array_filter(array_map('trim', explode(',', (string) env('OPENMRS_ALLOWED_HOSTS', '')))),
        'enforce_https' => (bool) env('OPENMRS_ENFORCE_HTTPS', false),
        'allow_local_network' => env('OPENMRS_ALLOW_LOCAL') !== null ? (bool) env('OPENMRS_ALLOW_LOCAL') : null,
        'strict_ssrf' => (bool) env('OPENMRS_STRICT_SSRF', false),

        /*
        | Automatic Patient provisioning. Remote POST hanya dikirim jika `enabled` true DAN
        | identifier type sudah diisi dengan UUID hasil verifikasi GET (lihat docs/openmrs-patient-integration.md).
        */
        'patient_provisioning' => [
            'enabled' => (bool) env('OPENMRS_PATIENT_PROVISIONING_ENABLED', false),
            'sync_demographics_on_update' => (bool) env('OPENMRS_PATIENT_SYNC_DEMOGRAPHICS', false),
            'identifier_type_uuid' => env('OPENMRS_PATIENT_IDENTIFIER_TYPE_UUID'),
            'identifier_location_uuid' => env('OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID'),
            'identifier_prefix' => env('OPENMRS_PATIENT_IDENTIFIER_PREFIX', 'MR'),
            // luhn_mod30 (idgen LuhnMod30IdentifierValidator), luhn (core LuhnIdentifierValidator), none
            'identifier_check_digit' => env('OPENMRS_PATIENT_IDENTIFIER_CHECK_DIGIT', 'luhn_mod30'),
            'queue' => env('OPENMRS_PATIENT_PROVISIONING_QUEUE', 'default'),
        ],

        /*
        | Clinical Vital Signs (Encounter & Observation) synchronization.
        | Hanya mengirim POST ke OpenMRS jika `enabled` true dan UUID concept yang relevan sudah diisi.
        */
        'vital_signs' => [
            'enabled' => (bool) env('OPENMRS_VITAL_SIGNS_SYNC_ENABLED', false),
            'encounter_type_uuid' => env('OPENMRS_VITALS_ENCOUNTER_TYPE_UUID'),
            'location_uuid' => env('OPENMRS_VITALS_LOCATION_UUID', env('OPENMRS_PATIENT_IDENTIFIER_LOCATION_UUID')),
            'require_provider' => (bool) env('OPENMRS_VITALS_REQUIRE_PROVIDER', false),
            'provider_uuid' => env('OPENMRS_VITALS_PROVIDER_UUID'),
            'encounter_role_uuid' => env('OPENMRS_VITALS_ENCOUNTER_ROLE_UUID'),
            'height_concept_uuid' => env('OPENMRS_CONCEPT_HEIGHT_UUID'),
            'weight_concept_uuid' => env('OPENMRS_CONCEPT_WEIGHT_UUID'),
            'bmi_concept_uuid' => env('OPENMRS_CONCEPT_BMI_UUID'),
            'systolic_concept_uuid' => env('OPENMRS_CONCEPT_SYSTOLIC_BP_UUID'),
            'diastolic_concept_uuid' => env('OPENMRS_CONCEPT_DIASTOLIC_BP_UUID'),
            'queue' => env('OPENMRS_VITAL_SIGNS_QUEUE', 'default'),
        ],
    ],

];
