<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Sumber;

/**
 * Kurs acuan Bank Sentral Eropa (ECB) lewat layanan terbuka Frankfurter (https://frankfurter.dev): sekitar 30 mata uang
 * utama termasuk rupiah, terbit setiap hari kerja sekitar pukul 16.00 waktu Eropa Tengah. Mata uang di luar daftar ECB
 * (mis. riyal Saudi) diisi lewat kurs manual di modul yang memakainya.
 */
final class Frankfurter implements SumberKurs
{
    public const ALAMAT = 'https://api.frankfurter.dev/v1';

    public function __construct(
        private readonly KlienHttp $http = new KlienBiasa(),
        private readonly string $alamat = self::ALAMAT,
    ) {
    }

    public function nama(): string
    {
        return 'frankfurter';
    }

    public function ambil(string $tanggal): array
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) !== 1) {
            throw new GagalAmbil('Tanggal tidak sah: ' . $tanggal);
        }
        $jawab = $this->http->ambil(rtrim($this->alamat, '/') . '/' . $tanggal . '?base=IDR');
        if ($jawab['status'] !== 200) {
            throw new GagalAmbil('Frankfurter menjawab ' . ($jawab['status'] === 0 ? 'tidak terhubung' : 'HTTP ' . $jawab['status']) . '.');
        }
        $data = json_decode($jawab['isi'], true);
        if (! is_array($data) || ! is_array($data['rates'] ?? null) || ! is_string($data['date'] ?? null)
            || preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['date']) !== 1) {
            throw new GagalAmbil('Jawaban Frankfurter tidak dikenali.');
        }
        $kurs = [];
        foreach ($data['rates'] as $kode => $per) {
            // Jawaban: berapa mata uang itu untuk 1 rupiah; disimpan sebaliknya (rupiah untuk 1 satuan).
            if (is_string($kode) && preg_match('/^[A-Z]{3}$/', $kode) === 1 && is_numeric($per) && (float) $per > 0) {
                $kurs[$kode] = 1 / (float) $per;
            }
        }

        return ['tanggal' => $data['date'], 'kurs' => $kurs];
    }
}
