<?php

/*
 * Penulisan konfigurasi OLT ZTE lewat SNMP (App\Services\Network\ZteConfigWriter).
 *
 * Bawaan: MATI. Saat mode uji aktif, tulis per ONU hanya ke posisi di test_onus, dan tulis profil global hanya
 * untuk nama berawalan "UJI-". Format test_onus: "<id OLT>:<posisi>" dipisah koma, mis. "6:1/1/7:99".
 */
return [
    'write_enabled' => (bool) env('ZTE_WRITE_ENABLED', false),
    'write_test_only' => (bool) env('ZTE_WRITE_TEST_ONLY', true),
    'write_test_onus' => array_values(array_filter(array_map('trim', explode(',', (string) env('ZTE_WRITE_TEST_ONUS', ''))))),
    'test_profile_prefix' => 'UJI-',
    // Reboot ONU ZTE lewat SNMP: mati sampai OID reboot untuk firmware OLT terverifikasi di ONU uji
    // (OID lama .50.11.3.1.1 ditolak C320 V2.1.0 dengan genErr)
    'reboot_enabled' => (bool) env('ZTE_REBOOT_ENABLED', false),
];
