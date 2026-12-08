<?php

declare(strict_types=1);

namespace AdeMS\Dunia;

use AdeMS\Dapur\Database\Periksa\Hasil;
use AdeMS\Dapur\Database\Periksa\KonteksPeriksa;
use AdeMS\Dapur\Database\Periksa\Pemeriksaan;
use DateTimeImmutable;
use Throwable;

/**
 * Pemeriksaan Dunia untuk `php dapur periksa` (adems/dapur-database 1.2): pengaturan 'dunia' => ['database'], koneksi
 * ke database kurs, tabel kurs sudah dipasang, dan kurs harian masih baru (tanda `dunia kurs` di jadwal tugas server
 * berjalan). Hanya membaca.
 */
final class PemeriksaanDunia implements Pemeriksaan
{
    public const BAGIAN = 'Dunia (mata uang dan kurs)';

    /** Kurs terbaru boleh setua ini (hari): akhir pekan dan libur panjang tidak ada kurs baru. */
    public const HARI_KURS_MAKS = 5;

    /** Satu sumber yang diatur boleh tertinggal setua ini (hari) sebelum dilaporkan. */
    public const HARI_SUMBER_MAKS = 10;

    public function __construct(private readonly ?string $hariIni = null)
    {
    }

    public function periksa(KonteksPeriksa $k): iterable
    {
        $c = $k->container;
        if ($c === null || ! $c->has(Pengaturan::class)) {
            return;
        }
        $atur = $c->get(Pengaturan::class);
        if ($atur->database === null) {
            yield Hasil::peringatan(
                self::BAGIAN,
                "Database kurs belum diatur ('dunia' => ['database']); konversi mata uang memakai kurs manual saja.",
                'cp vendor/adems/dunia/config/dunia.local.php.dist config/autoload/dunia.local.php  # lalu isi dan chmod 640',
            );

            return;
        }

        try {
            $atur->adapterBaca()?->getDriver()->getConnection()->connect();
        } catch (Throwable $e) {
            yield Hasil::gagal(
                self::BAGIAN,
                'Database kurs tidak bisa disambungkan: ' . self::satuBaris($e->getMessage()),
                "periksa 'dunia' => ['database'] di config/autoload/dunia.local.php",
            );

            return;
        }
        yield Hasil::ok(self::BAGIAN, 'database kurs tersambung');

        $kurs = $c->get(Kurs::class);
        if (! $kurs->tersedia()) {
            yield Hasil::gagal(self::BAGIAN, 'Tabel kurs belum dipasang.', 'php vendor/bin/dunia pasang');

            return;
        }

        $per = $kurs->terbaruPerSumber();
        if ($per === []) {
            yield Hasil::peringatan(self::BAGIAN, 'Belum ada kurs tersimpan.', 'php vendor/bin/dunia kurs --hari=31');

            return;
        }

        $hari    = new DateTimeImmutable($this->hariIni ?? gmdate('Y-m-d'));
        $umur    = static fn (string $t): int => (int) (new DateTimeImmutable($t))->diff($hari)->format('%r%a');
        $terbaru = max($per);
        $u       = $umur($terbaru);
        if ($u > self::HARI_KURS_MAKS) {
            yield Hasil::peringatan(
                self::BAGIAN,
                "Kurs terbaru {$terbaru} ({$u} hari lalu); jadwal tugas `dunia kurs` mungkin tidak berjalan.",
                'php vendor/bin/dunia kurs',
            );
        } else {
            yield Hasil::ok(self::BAGIAN, "kurs terbaru {$terbaru}" . ($u > 0 ? " ({$u} hari lalu)" : ' (hari ini)'));
        }

        foreach ($atur->sumber as $s) {
            if (! isset($per[$s])) {
                yield Hasil::peringatan(self::BAGIAN, "Sumber kurs '{$s}' diatur, tetapi belum ada kursnya.", 'php vendor/bin/dunia kurs --hari=7');
            } elseif ($umur($per[$s]) > self::HARI_SUMBER_MAKS) {
                yield Hasil::peringatan(
                    self::BAGIAN,
                    "Sumber kurs '{$s}' terakhir {$per[$s]} ({$umur($per[$s])} hari lalu); sumber itu mungkin menolak atau berubah.",
                    'php vendor/bin/dunia kurs --hari=3',
                );
            }
        }
        if (isset($per['manual'])) {
            yield Hasil::ok(self::BAGIAN, "kurs manual terakhir {$per['manual']}");
        }
    }

    private static function satuBaris(string $teks): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $teks));
    }
}
