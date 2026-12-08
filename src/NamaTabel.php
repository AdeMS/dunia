<?php

declare(strict_types=1);

namespace AdeMS\Dunia;

/** Nama tabel Dunia dengan awalan instalasi ('dunia' => ['awalan_tabel']), mis. dunia_kurs. */
final class NamaTabel
{
    public readonly string $kurs;

    public function __construct(public readonly string $awalan = '')
    {
        if (preg_match('/^[A-Za-z0-9_]{0,32}$/', $awalan) !== 1) {
            throw new \InvalidArgumentException('Awalan tabel hanya boleh huruf, angka, dan garis bawah (paling panjang 32).');
        }
        $this->kurs = $awalan . 'dunia_kurs';
    }
}
