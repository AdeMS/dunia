<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Sumber;

/** Sumber kurs dari luar. Semua kurs dikembalikan sebagai rupiah untuk 1 satuan mata uang. */
interface SumberKurs
{
    /** Nama pendek, disimpan di kolom sumber, mis. 'frankfurter'. */
    public function nama(): string;

    /**
     * Kurs untuk satu tanggal. Sumber boleh mengembalikan tanggal sebelumnya bila hari itu libur atau belum terbit.
     *
     * @return array{tanggal: string, kurs: array<string, float>}
     * @throws GagalAmbil
     */
    public function ambil(string $tanggal): array;
}
