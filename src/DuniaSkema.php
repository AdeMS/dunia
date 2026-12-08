<?php

declare(strict_types=1);

namespace AdeMS\Dunia;

use AdeMS\Dapur\Database\KonteksSkema;
use AdeMS\Dapur\Database\SkemaModul;

/**
 * Tabel Dunia di database rujukan bersama (mis. adems_dunia), BUKAN database website: dipasang dengan
 * `vendor/bin/dunia pasang`, bukan `php dapur pasang`.
 *
 * - dunia_kurs: kurs harian setiap mata uang terhadap rupiah (nilai = rupiah untuk 1 satuan mata uang itu), per sumber
 *   (mis. frankfurter). Kurs antar dua mata uang lain dihitung lewat rupiah.
 */
final class DuniaSkema implements SkemaModul
{
    public const NAMA = 'dunia';

    public function nama(): string
    {
        return self::NAMA;
    }

    public function paket(): string
    {
        return 'adems/dunia';
    }

    public function butuh(): array
    {
        return [];
    }

    public function tabel(KonteksSkema $k): array
    {
        $t     = new NamaTabel($k->awalan);
        $mysql = $k->platform !== KonteksSkema::SQLITE;
        $id    = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $akhir = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        $q     = static fn (string $n): string => $k->kutip($n);

        return [
            $t->kurs => $k->tabelSql("CREATE TABLE {$q($t->kurs)} (
                id {$id},
                tanggal DATE NOT NULL,
                kode CHAR(3) NOT NULL,
                nilai DECIMAL(30,12) NOT NULL,
                sumber VARCHAR(20) NOT NULL,
                diambil_pada DATETIME NOT NULL,
                CONSTRAINT {$q($t->kurs . '_unik')} UNIQUE (tanggal, kode, sumber)
            ){$akhir}"),
        ];
    }

    public function kolom(KonteksSkema $k): array
    {
        return [];
    }

    public function indeks(KonteksSkema $k): array
    {
        $t = new NamaTabel($k->awalan);

        return [
            $t->kurs . '_kode_idx' => sprintf('CREATE INDEX %s ON %s (kode, tanggal)', $k->kutip($t->kurs . '_kode_idx'), $k->kutip($t->kurs)),
        ];
    }

    public function langkah(KonteksSkema $k): array
    {
        return [];
    }
}
