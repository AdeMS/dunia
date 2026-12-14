<?php

declare(strict_types=1);

namespace AdeMS\Dunia;

/**
 * Layanan Dunia untuk modul lain: DaftarMataUang (selalu ada) dan Kurs (butuh 'dunia' => ['database']). Tidak ada
 * halaman dan tidak ada tabel di database website; tabel kurs dipasang dengan `vendor/bin/dunia pasang`. Ikut
 * mendaftarkan pemeriksaan untuk `php dapur periksa`. Pencari tempat dibuat modul lewat Tempat\PabrikTempat (tidak
 * didaftarkan di sini agar layanan PencariTempat::class tetap bebas diisi pencari sendiri).
 */
final class ConfigProvider
{
    /** @return array<string, mixed> */
    public function __invoke(): array
    {
        return [
            'dependencies' => [
                'factories' => array_fill_keys([Pengaturan::class, DaftarMataUang::class, Kurs::class], PabrikLayanan::class),
            ],
            // `php dapur periksa` (adems/dapur-database 1.2): pengaturan, koneksi, tabel, dan kurs harian masih baru.
            'dapur' => ['periksa' => [PemeriksaanDunia::class]],
        ];
    }
}
