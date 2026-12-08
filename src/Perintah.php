<?php

declare(strict_types=1);

namespace AdeMS\Dunia;

use AdeMS\Dapur\Database\KonteksSkema;
use AdeMS\Dapur\Database\Pemasang;
use AdeMS\Dapur\Database\Perintah as PerintahPasang;
use AdeMS\Dunia\Sumber\GagalAmbil;
use AdeMS\Dunia\Sumber\SumberKurs;
use AdeMS\Dunia\Sumber\TidakTerbit;
use DateTimeImmutable;
use Laminas\Db\Adapter\Adapter;
use Throwable;

/**
 * Perintah `vendor/bin/dunia`:
 *
 *   info                              pengaturan dan kurs terbaru
 *   pasang [--periksa] [--ya]          buat tabel Dunia di database Dunia (koneksi penulis)
 *   kurs [--tanggal=YYYY-MM-DD] [--hari=N] [--ulang]   ambil kurs dari semua sumber (Bank Indonesia, Frankfurter)
 *                                     dan simpan; tanggal lampau yang sudah tersimpan dilewati kecuali --ulang
 *   hitung <jumlah> <dari> <ke> [--tanggal=YYYY-MM-DD]   ubah jumlah antar mata uang, mis. hitung 100 USD IDR
 */
final class Perintah
{
    public const KELUAR_BERHASIL = 0;
    public const KELUAR_GAGAL    = 1;

    public const HARI_MAKS = 31;

    /** @var list<SumberKurs> */
    private readonly array $sumber;

    /**
     * @param SumberKurs|list<SumberKurs> $sumber sumber kurs, urut prioritas
     * @param (callable(string): string)|null $tanya pertanyaan [y/N] di terminal untuk `pasang`
     */
    public function __construct(
        private readonly Pengaturan $atur,
        private readonly DaftarMataUang $mataUang,
        SumberKurs|array $sumber,
        private $tanya = null,
        private readonly ?Adapter $tulis = null,
        private readonly ?Adapter $baca = null,
    ) {
        $this->sumber = $sumber instanceof SumberKurs ? [$sumber] : array_values($sumber);
    }

    /** @param list<string> $argv argumen sesudah nama program */
    public function jalankan(array $argv): int
    {
        $opsi  = [];
        $bebas = [];
        foreach ($argv as $a) {
            if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m) === 1) {
                $opsi[$m[1]] = $m[2] ?? true;
            } else {
                $bebas[] = $a;
            }
        }

        try {
            return match ($bebas[0] ?? '') {
                'info'   => $this->info(),
                'pasang' => $this->pasang($argv),
                'kurs'   => $this->kurs($opsi),
                'hitung' => $this->hitung(array_slice($bebas, 1), $opsi),
                default  => $this->bantuan(),
            };
        } catch (Throwable $e) {
            fwrite(STDERR, 'Gagal: ' . $e->getMessage() . PHP_EOL);

            return self::KELUAR_GAGAL;
        }
    }

    private function bantuan(): int
    {
        echo <<<TEKS
            Dunia AdeMS: daftar mata uang dan kurs.

              vendor/bin/dunia info
              vendor/bin/dunia pasang [--periksa] [--ya]
              vendor/bin/dunia kurs [--tanggal=YYYY-MM-DD] [--hari=N] [--ulang]
              vendor/bin/dunia hitung <jumlah> <dari> <ke> [--tanggal=YYYY-MM-DD]

            TEKS;

        return self::KELUAR_GAGAL;
    }

    private function info(): int
    {
        printf("Mata uang ISO 4217 : %d\n", count($this->mataUang->semua()));
        if ($this->atur->database === null) {
            echo "Database Dunia     : belum diatur ('dunia' => ['database' => ...] di config/autoload/dunia.local.php)\n";

            return self::KELUAR_BERHASIL;
        }
        $kurs = $this->bacaKurs();
        printf("Database Dunia     : %s %s\n", (string) ($this->atur->database['driver'] ?? '?'), (string) ($this->atur->database['database'] ?? ''));
        printf("Sumber kurs        : %s\n", implode(', ', array_map(static fn (SumberKurs $s): string => $s->nama(), $this->sumber)) ?: '-');
        printf("Tabel kurs         : %s\n", $kurs->tersedia() ? $this->atur->tabel->kurs : 'belum dipasang (jalankan: vendor/bin/dunia pasang)');
        if ($kurs->tersedia()) {
            printf("Kurs terbaru       : %s (%d mata uang)\n", $kurs->tanggalTerbaru() ?? 'belum ada', count($kurs->semua()));
            foreach (['USD', 'EUR', 'SGD', 'JPY'] as $k) {
                $r = $kurs->keRupiah($k);
                if ($r !== null) {
                    printf("  1 %s = Rp%s (%s, %s)\n", $k, number_format($r['nilai'], 2, ',', '.'), $r['tanggal'], $r['sumber']);
                }
            }
        }

        return self::KELUAR_BERHASIL;
    }

    /** @param list<string> $argv */
    private function pasang(array $argv): int
    {
        $db = $this->tulis ?? $this->atur->adapterTulis();
        if ($db === null) {
            throw new \RuntimeException("database Dunia belum diatur ('dunia' => ['database' => ...]).");
        }
        $sisa = array_values(array_filter($argv, static fn (string $a): bool => $a !== 'pasang'));

        return (new PerintahPasang(new Pemasang(new KonteksSkema($db, $this->atur->tabel->awalan), [new DuniaSkema()]), $this->tanya))->jalankan($sisa);
    }

    /** @param array<string, string|true> $opsi */
    private function kurs(array $opsi): int
    {
        $db = $this->tulis ?? $this->atur->adapterTulis();
        if ($db === null) {
            throw new \RuntimeException("database Dunia belum diatur ('dunia' => ['database' => ...]).");
        }
        $akhir = $this->tanggalOpsi($opsi) ?? gmdate('Y-m-d');
        $hari  = isset($opsi['hari']) ? (int) $opsi['hari'] : 1;
        if ($hari < 1 || $hari > self::HARI_MAKS) {
            throw new \InvalidArgumentException('--hari harus 1 sampai ' . self::HARI_MAKS . '.');
        }

        $penulis = new PenulisKurs($db, $this->atur->tabel);
        $ulang    = isset($opsi['ulang']);
        $hariIni  = gmdate('Y-m-d');
        $disimpan = 0;
        $gagal    = 0;
        foreach ($this->sumber as $sumber) {
            $sudah = [];
            for ($i = 0; $i < $hari; $i++) {
                $t = (new DateTimeImmutable($akhir))->modify("-{$i} days")->format('Y-m-d');
                // Tanggal lampau yang sudah tersimpan tidak ditanya lagi (sopan terhadap sumber).
                if (! $ulang && $t < $hariIni && $penulis->ada($t, $sumber->nama())) {
                    continue;
                }
                try {
                    $hasil = $sumber->ambil($t);
                } catch (TidakTerbit) {
                    // Sabtu, Minggu, libur: bukan galat; pembaca kurs memakai hari kerja sebelumnya.
                    printf("%s: %s tidak menerbitkan kurs (hari libur).\n", $t, $sumber->nama());
                    continue;
                } catch (GagalAmbil $e) {
                    fwrite(STDERR, "{$t}: {$sumber->nama()}: {$e->getMessage()}" . PHP_EOL);
                    $gagal++;
                    // Sumber yang menolak atau tidak menjawab tidak ditanya lagi untuk tanggal lain.
                    break;
                }
                // Hari libur dijawab dengan tanggal kerja sebelumnya: cukup disimpan sekali.
                if (isset($sudah[$hasil['tanggal']])) {
                    continue;
                }
                $sudah[$hasil['tanggal']] = true;
                $n = $penulis->simpan($hasil['tanggal'], $sumber->nama(), $hasil['kurs']);
                $disimpan++;
                printf("%s: %d kurs dari %s disimpan.\n", $hasil['tanggal'], $n, $sumber->nama());
            }
        }

        return $gagal > 0 && $disimpan === 0 ? self::KELUAR_GAGAL : self::KELUAR_BERHASIL;
    }

    /**
     * @param list<string> $arg
     * @param array<string, string|true> $opsi
     */
    private function hitung(array $arg, array $opsi): int
    {
        [$jumlah, $dari, $ke] = $arg + [null, null, null];
        if (! is_numeric($jumlah) || ! is_string($dari) || ! is_string($ke)) {
            return $this->bantuan();
        }
        $dari = strtoupper($dari);
        $ke   = strtoupper($ke);
        foreach ([$dari, $ke] as $k) {
            if (! $this->mataUang->ada($k)) {
                throw new \InvalidArgumentException("mata uang {$k} tidak dikenal.");
            }
        }
        $tanggal = $this->tanggalOpsi($opsi);
        $n       = $this->bacaKurs()->nilai($dari, $ke, $tanggal);
        if ($n === null) {
            throw new \RuntimeException("kurs {$dari} atau {$ke} belum ada.");
        }
        printf("%s %s = %s %s\n", number_format((float) $jumlah, 2, ',', '.'), $dari, number_format((float) $jumlah * $n, 2, ',', '.'), $ke);

        return self::KELUAR_BERHASIL;
    }

    /** @param array<string, string|true> $opsi */
    private function tanggalOpsi(array $opsi): ?string
    {
        if (! isset($opsi['tanggal'])) {
            return null;
        }
        $t = $opsi['tanggal'];
        if (! is_string($t) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $t) !== 1 || DateTimeImmutable::createFromFormat('!Y-m-d', $t)?->format('Y-m-d') !== $t) {
            throw new \InvalidArgumentException('--tanggal harus YYYY-MM-DD.');
        }

        return $t;
    }

    private function bacaKurs(): Kurs
    {
        return new Kurs($this->baca ?? $this->atur->adapterBaca(), $this->atur->tabel);
    }
}
