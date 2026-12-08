<?php

declare(strict_types=1);

namespace AdeMS\Dunia;

use Laminas\Db\Adapter\Adapter;

/**
 * Pengaturan Dunia dari konfigurasi (config/autoload/dunia.local.php, lihat config/dunia.local.php.dist):
 *
 *     'dunia' => [
 *         'database'       => [...],  // koneksi baca untuk website (laminas-db, mis. driver Pdo_Pgsql)
 *         'database_tulis' => [...],  // koneksi penulis untuk `dunia pasang` dan `dunia kurs`; bawaan = 'database'
 *         'awalan_tabel'   => '',
 *         'sumber'         => ['bi', 'frankfurter'],  // sumber kurs yang diambil `dunia kurs`, urut prioritas
 *         'bi'             => 'https://www.bi.go.id/biwebservice/wskursbi.asmx',
 *         'frankfurter'    => 'https://api.frankfurter.dev/v1',
 *         'batas_waktu'    => 20,     // detik, untuk mengambil kurs dari internet
 *     ],
 *
 * Tanpa 'database', Dunia tetap bisa dipakai untuk daftar mata uang, tetapi tanpa kurs.
 */
final class Pengaturan
{
    /** @var array<string, mixed>|null */
    public readonly ?array $database;
    /** @var array<string, mixed>|null */
    public readonly ?array $databaseTulis;
    public readonly NamaTabel $tabel;
    public readonly string $frankfurter;
    public readonly string $bi;
    /** @var list<string> */
    public readonly array $sumber;
    public readonly int $batasWaktu;

    /** @param array<string, mixed> $dunia isi kunci 'dunia' konfigurasi */
    public function __construct(array $dunia = [])
    {
        $this->database      = is_array($dunia['database'] ?? null) && $dunia['database'] !== [] ? $dunia['database'] : null;
        $this->databaseTulis = is_array($dunia['database_tulis'] ?? null) && $dunia['database_tulis'] !== [] ? $dunia['database_tulis'] : $this->database;
        $this->tabel         = new NamaTabel(is_string($dunia['awalan_tabel'] ?? null) ? $dunia['awalan_tabel'] : '');
        $this->frankfurter   = is_string($dunia['frankfurter'] ?? null) && $dunia['frankfurter'] !== '' ? $dunia['frankfurter'] : Sumber\Frankfurter::ALAMAT;
        $this->bi            = is_string($dunia['bi'] ?? null) && $dunia['bi'] !== '' ? $dunia['bi'] : Sumber\BankIndonesia::ALAMAT;
        $this->batasWaktu    = max(1, min(120, (int) ($dunia['batas_waktu'] ?? 20)));
        $sumber              = is_array($dunia['sumber'] ?? null) ? $dunia['sumber'] : self::SUMBER;
        $this->sumber        = array_values(array_unique(array_filter($sumber, static fn ($s): bool => in_array($s, self::SUMBER, true))));
    }

    /** Sumber kurs yang dikenal, urut prioritas bawaan. */
    public const SUMBER = ['bi', 'frankfurter'];

    /**
     * Sumber kurs yang dipakai `dunia kurs`, urut prioritas.
     *
     * @return list<Sumber\SumberKurs>
     */
    public function sumberKurs(?Sumber\KlienHttp $http = null): array
    {
        $http ??= new Sumber\KlienBiasa($this->batasWaktu);

        return array_map(fn (string $s): Sumber\SumberKurs => match ($s) {
            'bi'          => new Sumber\BankIndonesia($http, $this->bi),
            'frankfurter' => new Sumber\Frankfurter($http, $this->frankfurter),
        }, $this->sumber);
    }

    public function adapterBaca(): ?Adapter
    {
        return $this->database === null ? null : new Adapter($this->database);
    }

    public function adapterTulis(): ?Adapter
    {
        return $this->databaseTulis === null ? null : new Adapter($this->databaseTulis);
    }
}
