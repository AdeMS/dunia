<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Test;

use AdeMS\Dapur\Database\KonteksSkema;
use AdeMS\Dapur\Database\Pemasang;
use AdeMS\Dapur\Database\Periksa\Hasil;
use AdeMS\Dapur\Database\Periksa\KonteksPeriksa;
use AdeMS\Dunia\DuniaSkema;
use AdeMS\Dunia\Kurs;
use AdeMS\Dunia\NamaTabel;
use AdeMS\Dunia\PemeriksaanDunia;
use AdeMS\Dunia\Pengaturan;
use AdeMS\Dunia\PenulisKurs;
use Laminas\Db\Adapter\Adapter;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** `php dapur periksa`: pengaturan, tabel, dan kurs harian masih baru per sumber. */
final class PemeriksaanDuniaTest extends TestCase
{
    /** @param array<string, object> $isi */
    private static function konteks(array $isi): KonteksPeriksa
    {
        $c = new class ($isi) implements ContainerInterface {
            /** @param array<string, object> $isi */
            public function __construct(private array $isi)
            {
            }

            public function get(string $id): mixed
            {
                return $this->isi[$id];
            }

            public function has(string $id): bool
            {
                return isset($this->isi[$id]);
            }
        };

        return new KonteksPeriksa('/x', null, [], '/x/data', null, '?', 'uji', [], $c);
    }

    /** @return array<string, string> uraian => status */
    private static function hasil(KonteksPeriksa $k, string $hariIni): array
    {
        $h = [];
        foreach ((new PemeriksaanDunia($hariIni))->periksa($k) as $x) {
            self::assertSame(PemeriksaanDunia::BAGIAN, $x->bagian);
            $h[$x->uraian] = $x->status;
        }

        return $h;
    }

    public function testTanpaDatabaseHanyaPeringatan(): void
    {
        $h = self::hasil(self::konteks([Pengaturan::class => new Pengaturan()]), '2026-12-08');
        self::assertSame([Hasil::PERINGATAN], array_values($h));
        self::assertStringContainsString("'dunia' => ['database']", array_key_first($h));
    }

    public function testTabelBelumDipasang(): void
    {
        $atur = new Pengaturan(['database' => ['driver' => 'Pdo_Sqlite', 'database' => ':memory:']]);
        $h    = self::hasil(self::konteks([Pengaturan::class => $atur, Kurs::class => new Kurs($atur->adapterBaca())]), '2026-12-08');
        self::assertSame(Hasil::OK, $h['database kurs tersambung']);
        self::assertSame(Hasil::GAGAL, $h['Tabel kurs belum dipasang.']);
    }

    public function testKursLamaDanSumberTertinggal(): void
    {
        $db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $p  = new Pemasang(new KonteksSkema($db, ''), [new DuniaSkema()]);
        $p->jalankan($p->rencana());
        $w = new PenulisKurs($db, new NamaTabel());
        $w->simpan('2026-12-07', 'bi', ['USD' => 16_400.0]);
        $w->simpan('2026-11-20', 'frankfurter', ['USD' => 16_300.0]);
        $atur = new Pengaturan(['database' => ['driver' => 'Pdo_Sqlite', 'database' => ':memory:']]);
        $k    = self::konteks([Pengaturan::class => $atur, Kurs::class => new Kurs($db)]);

        $h = self::hasil($k, '2026-12-08');
        self::assertSame(Hasil::OK, $h['kurs terbaru 2026-12-07 (1 hari lalu)']);
        self::assertSame(Hasil::PERINGATAN, $h["Sumber kurs 'frankfurter' terakhir 2026-11-20 (18 hari lalu); sumber itu mungkin menolak atau berubah."]);
        self::assertSame(['bi' => '2026-12-07', 'frankfurter' => '2026-11-20'], (new Kurs($db))->terbaruPerSumber());

        // Seminggu tanpa kurs baru: jadwal tugas `dunia kurs` mungkin berhenti.
        $h = self::hasil($k, '2026-12-14');
        self::assertSame(Hasil::PERINGATAN, $h['Kurs terbaru 2026-12-07 (7 hari lalu); jadwal tugas `dunia kurs` mungkin tidak berjalan.']);
    }
}
