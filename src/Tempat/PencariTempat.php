<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Tempat;

/**
 * Pencari tempat untuk peta: nama gedung, alamat, dan nama tempat menjadi koordinat, dan sebaliknya alamat dari satu
 * titik.
 *
 * Bawaannya Nominatim (OpenStreetMap). Layanan lain (pencari sendiri, penyedia berbayar) cukup menerapkan interface
 * ini dan didaftarkan sebagai layanan PencariTempat::class di container; PabrikTempat memakainya lebih dulu.
 *
 * Setiap hasil berisi:
 * - nama, keterangan: judul hasil dan sisa alamat lengkapnya (untuk daftar pilihan)
 * - x, y: bujur dan lintang
 * - kotak: batas tempat (barat, selatan, timur, utara) atau null
 * - alamat, kota: alamat jalan dan kota/kabupaten untuk mengisi form (boleh kosong)
 *
 * @phpstan-type Tempat array{nama: string, keterangan: string, x: float, y: float, kotak: array{0: float, 1: float, 2: float, 3: float}|null, alamat: string, kota: string}
 */
interface PencariTempat
{
    /**
     * @param array{0: float, 1: float, 2: float, 3: float}|null $dekat area peta yang sedang dilihat (barat, selatan,
     *        timur, utara); hasil di sekitarnya didahulukan, tetapi hasil di luar area tetap boleh muncul
     *
     * @return list<Tempat>
     *
     * @throws GagalTempat bila layanan tidak bisa dihubungi atau jawabannya tidak terbaca
     */
    public function cari(string $teks, ?array $dekat = null): array;

    /**
     * Alamat di sekitar satu titik (lintang $y, bujur $x), atau null bila tidak ada yang dikenal di sana.
     *
     * @return Tempat|null
     *
     * @throws GagalTempat
     */
    public function dariTitik(float $y, float $x): ?array;
}
