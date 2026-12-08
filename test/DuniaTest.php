<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Test;

use AdeMS\Dapur\Database\KonteksSkema;
use AdeMS\Dapur\Database\Pemasang;
use AdeMS\Dunia\DaftarMataUang;
use AdeMS\Dunia\DuniaSkema;
use AdeMS\Dunia\Kurs;
use AdeMS\Dunia\NamaTabel;
use AdeMS\Dunia\Pengaturan;
use AdeMS\Dunia\PenulisKurs;
use AdeMS\Dunia\Perintah;
use AdeMS\Dunia\Sumber\Frankfurter;
use AdeMS\Dunia\Sumber\GagalAmbil;
use AdeMS\Dunia\Sumber\KlienHttp;
use AdeMS\Dunia\Sumber\SumberKurs;
use Laminas\Db\Adapter\Adapter;
use PHPUnit\Framework\TestCase;

final class DuniaTest extends TestCase
{
    private function db(): Adapter
    {
        $db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $p  = new Pemasang(new KonteksSkema($db, 'uji_'), [new DuniaSkema()]);
        $p->jalankan($p->rencana());

        return $db;
    }

    public function testDaftarMataUang(): void
    {
        $d = new DaftarMataUang();
        self::assertSame('Rupiah Indonesia', $d->info('IDR')->nama);
        self::assertSame('Rp', $d->info('idr')->simbol);
        self::assertSame(3, $d->info('KWD')->desimal);
        self::assertFalse($d->ada('HRK'), 'Kuna Kroasia sudah diganti euro');
        self::assertFalse($d->ada('XAU'), 'emas bukan mata uang');
        self::assertSame(array_slice(DaftarMataUang::UMUM, 0, 3), array_slice(array_keys($d->untukPemilih()), 0, 3));
    }

    public function testKursLewatRupiahDanTanggalSebelumnya(): void
    {
        $db = $this->db();
        $t  = new NamaTabel('uji_');
        $w  = new PenulisKurs($db, $t);
        self::assertSame(2, $w->simpan('2026-12-04', 'frankfurter', ['USD' => 16_000.0, 'EUR' => 18_000.0, 'IDR' => 1.0, 'XX1' => 2.0]));
        $w->simpan('2026-12-07', 'frankfurter', ['USD' => 16_500.0]);
        $w->simpan('2026-12-07', 'manual', ['USD' => 16_400.0]);
        // Menimpa kurs tanggal dan sumber yang sama.
        $w->simpan('2026-12-04', 'frankfurter', ['USD' => 16_100.0]);

        $k = new Kurs($db, $t);
        self::assertTrue($k->tersedia());
        self::assertSame(['nilai' => 16_400.0, 'tanggal' => '2026-12-07', 'sumber' => 'manual'], $k->keRupiah('USD'), 'manual menang di tanggal yang sama');
        self::assertSame(16_100.0, $k->keRupiah('usd', '2026-12-06')['nilai'], 'Sabtu memakai kurs Jumat');
        self::assertNull($k->keRupiah('USD', '2026-12-01'));
        self::assertSame(1.0, $k->nilai('JPY', 'JPY'));
        self::assertEqualsWithDelta(18_000 / 16_100, $k->nilai('EUR', 'USD', '2026-12-05'), 1e-9);
        self::assertSame(1_610_000_00, $k->ubah(100_00, 'USD', 'IDR', '2026-12-05'));
        self::assertNull($k->ubah(100_00, 'SAR', 'IDR'));
        self::assertSame('2026-12-07', $k->tanggalTerbaru());
        self::assertSame(['EUR', 'USD'], array_keys($k->semua()));

        self::assertFalse((new Kurs(null))->tersedia());
        self::assertNull((new Kurs(new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:'])))->keRupiah('USD'), 'tabel belum dipasang');
    }

    public function testFrankfurter(): void
    {
        $http = new class implements KlienHttp {
            public string $url = '';
            public array $jawab = ['status' => 200, 'isi' => '{"amount":1.0,"base":"IDR","date":"2026-12-04","rates":{"USD":0.0000625,"JPY":0.0087496,"bad":1}}'];

            public function ambil(string $url): array
            {
                $this->url = $url;

                return $this->jawab;
            }
        };
        $f = new Frankfurter($http, 'https://contoh.test/v1/');
        $h = $f->ambil('2026-12-06');
        self::assertSame('https://contoh.test/v1/2026-12-06?base=IDR', $http->url);
        self::assertSame('2026-12-04', $h['tanggal']);
        self::assertEqualsWithDelta(16_000.0, $h['kurs']['USD'], 1e-6);
        self::assertArrayNotHasKey('bad', $h['kurs']);

        $http->jawab = ['status' => 0, 'isi' => ''];
        $this->expectException(GagalAmbil::class);
        $f->ambil('2026-12-06');
    }

    public function testPerintahKursMenyimpanHariKerjaSekali(): void
    {
        $db     = $this->db();
        $sumber = new class implements SumberKurs {
            public function nama(): string
            {
                return 'frankfurter';
            }

            public function ambil(string $tanggal): array
            {
                // Sabtu dan Minggu dijawab dengan kurs Jumat.
                $hari = (int) date('N', strtotime($tanggal));
                $t    = $hari >= 6 ? date('Y-m-d', strtotime($tanggal . ' -' . ($hari - 5) . ' days')) : $tanggal;

                return ['tanggal' => $t, 'kurs' => ['USD' => 16_000.0 + (int) substr($t, 8)]];
            }
        };
        $atur = new Pengaturan(['awalan_tabel' => 'uji_']);
        ob_start();
        $hasil = (new Perintah($atur, new DaftarMataUang(), $sumber, null, $db, $db))->jalankan(['kurs', '--tanggal=2026-12-07', '--hari=4']);
        $teks  = (string) ob_get_clean();
        self::assertSame(0, $hasil);
        self::assertSame("2026-12-07: 1 kurs dari frankfurter disimpan.\n2026-12-04: 1 kurs dari frankfurter disimpan.\n", $teks);
        self::assertSame(16_004.0, (new Kurs($db, new NamaTabel('uji_')))->keRupiah('USD', '2026-12-06')['nilai']);

        ob_start();
        (new Perintah($atur, new DaftarMataUang(), $sumber, null, $db, $db))->jalankan(['hitung', '10', 'usd', 'idr']);
        self::assertSame("10,00 USD = 160.070,00 IDR\n", ob_get_clean());
    }
}
