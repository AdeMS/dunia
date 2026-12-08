<?php

declare(strict_types=1);

namespace AdeMS\Dunia;

/** Satu mata uang: kode tiga huruf (ISO 4217 atau buatan sendiri), nama Indonesia, simbol, dan jumlah angka desimal. */
final class MataUang
{
    public function __construct(
        public readonly string $kode,
        public readonly string $nama,
        public readonly string $simbol,
        public readonly int $desimal = 2,
    ) {
    }

    /** @return array{kode: string, nama: string, simbol: string, desimal: int} */
    public function larik(): array
    {
        return ['kode' => $this->kode, 'nama' => $this->nama, 'simbol' => $this->simbol, 'desimal' => $this->desimal];
    }
}
