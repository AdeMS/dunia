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
use AdeMS\Dunia\Sumber\BankIndonesia;
use AdeMS\Dunia\Sumber\Frankfurter;
use AdeMS\Dunia\Sumber\GagalAmbil;
use AdeMS\Dunia\Sumber\KlienHttp;
use AdeMS\Dunia\Sumber\SumberKurs;
use AdeMS\Dunia\Sumber\TidakTerbit;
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

        // Riwayat untuk grafik: satu nilai per tanggal yang punya kurs, manual didahulukan.
        $r = new Kurs($db, $t);
        self::assertSame(['2026-12-04' => 16_100.0, '2026-12-07' => 16_400.0], $r->riwayat('USD', '2026-12-01', '2026-12-08'));
        self::assertSame([], $r->riwayat('IDR', '2026-12-01', '2026-12-08'));
        self::assertSame(16_100.0, $r->keRupiah('USD', '2026-12-06')['nilai'], 'Minggu memakai kurs Jumat dari tembolok riwayat');
        self::assertNull($r->keRupiah('USD', '2026-12-02'), 'sebelum kurs pertama');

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

    private const XML_BI = <<<'XML'
        <?xml version="1.0" encoding="utf-8"?>
        <DataSet xmlns="http://tempuri.org/">
          <xs:schema id="NewDataSet" xmlns="" xmlns:xs="http://www.w3.org/2001/XMLSchema"><xs:element name="NewDataSet"/></xs:schema>
          <diffgr:diffgram xmlns:msdata="urn:schemas-microsoft-com:xml-msdata" xmlns:diffgr="urn:schemas-microsoft-com:xml-diffgram-v1">
            <NewDataSet xmlns="">
              <Table diffgr:id="Table1" msdata:rowOrder="0"><id_subkurslokal>1</id_subkurslokal><lnk_subkurslokal>44</lnk_subkurslokal><nil_subkurslokal>1.00</nil_subkurslokal><beli_subkurslokal>18324.92</beli_subkurslokal><jual_subkurslokal>18509.08</jual_subkurslokal><tgl_subkurslokal>2026-12-07T00:00:00+07:00</tgl_subkurslokal><mts_subkurslokal>USD </mts_subkurslokal></Table>
              <Table diffgr:id="Table2" msdata:rowOrder="1"><id_subkurslokal>2</id_subkurslokal><lnk_subkurslokal>20</lnk_subkurslokal><nil_subkurslokal>100.00</nil_subkurslokal><beli_subkurslokal>11385.47</beli_subkurslokal><jual_subkurslokal>11502.75</jual_subkurslokal><tgl_subkurslokal>2026-12-07T00:00:00+07:00</tgl_subkurslokal><mts_subkurslokal>JPY </mts_subkurslokal></Table>
              <Table diffgr:id="Table3" msdata:rowOrder="2"><id_subkurslokal>3</id_subkurslokal><lnk_subkurslokal>9</lnk_subkurslokal><nil_subkurslokal>1.00</nil_subkurslokal><beli_subkurslokal>0</beli_subkurslokal><jual_subkurslokal>0</jual_subkurslokal><tgl_subkurslokal>2026-12-07T00:00:00+07:00</tgl_subkurslokal><mts_subkurslokal>XYZ </mts_subkurslokal></Table>
            </NewDataSet>
          </diffgr:diffgram>
        </DataSet>
        XML;

    public function testBankIndonesiaKursTengahPerSatuan(): void
    {
        $http = new class implements KlienHttp {
            public string $url = '';
            public array $jawab = ['status' => 200, 'isi' => ''];

            public function ambil(string $url): array
            {
                $this->url = $url;

                return $this->jawab;
            }
        };
        $http->jawab['isi'] = self::XML_BI;
        $bi = new BankIndonesia($http, 'https://contoh.test/ws.asmx/');
        $h  = $bi->ambil('2026-12-07');
        self::assertSame('https://contoh.test/ws.asmx/getSubKursLokal2?tgl=2026-12-07', $http->url);
        self::assertSame('2026-12-07', $h['tanggal']);
        self::assertEqualsWithDelta(18_417.0, $h['kurs']['USD'], 1e-6);
        self::assertEqualsWithDelta(114.4411, $h['kurs']['JPY'], 1e-6, 'JPY ditulis per 100 yen');
        self::assertArrayNotHasKey('XYZ', $h['kurs']);

        // Baris tanggal lain diabaikan; tanpa baris = tidak terbit (bukan galat).
        try {
            $bi->ambil('2026-12-06');
            self::fail('Minggu harus TidakTerbit');
        } catch (TidakTerbit) {
        }

        // Halaman penolakan WAF dan galat jaringan = GagalAmbil biasa.
        $http->jawab = ['status' => 200, 'isi' => '<html><body>Akses Ditolak. Authorized Users only</body></html>'];
        try {
            $bi->ambil('2026-12-07');
            self::fail('penolakan harus GagalAmbil');
        } catch (TidakTerbit) {
            self::fail('penolakan bukan TidakTerbit');
        } catch (GagalAmbil $e) {
            self::assertStringContainsString('menolak', $e->getMessage());
        }
        $http->jawab = ['status' => 503, 'isi' => ''];
        $this->expectException(GagalAmbil::class);
        $bi->ambil('2026-12-07');
    }

    public function testPerintahKursDariBeberapaSumberDanBiDidahulukan(): void
    {
        $db = $this->db();
        $buat = static fn (string $nama, ?float $usd, bool $tolak = false) => new class ($nama, $usd, $tolak) implements SumberKurs {
            public int $tanya = 0;

            public function __construct(private string $n, private ?float $usd, private bool $tolak)
            {
            }

            public function nama(): string
            {
                return $this->n;
            }

            public function ambil(string $tanggal): array
            {
                $this->tanya++;
                if ($this->tolak) {
                    throw new GagalAmbil('ditolak');
                }
                if ($this->usd === null || (int) date('N', strtotime($tanggal)) >= 6) {
                    throw new TidakTerbit('libur');
                }

                return ['tanggal' => $tanggal, 'kurs' => ['USD' => $this->usd]];
            }
        };
        $atur = new Pengaturan(['awalan_tabel' => 'uji_']);
        ob_start();
        $hasil = (new Perintah($atur, new DaftarMataUang(), [$buat('bi', 16_500.0), $buat('frankfurter', 16_400.0)], null, $db, $db))
            ->jalankan(['kurs', '--tanggal=2026-12-07', '--hari=2']);
        $teks = (string) ob_get_clean();
        self::assertSame(0, $hasil);
        self::assertStringContainsString('2026-12-06: bi tidak menerbitkan kurs (hari libur).', $teks);
        $k = new Kurs($db, new NamaTabel('uji_'));
        self::assertSame(['nilai' => 16_500.0, 'tanggal' => '2026-12-07', 'sumber' => 'bi'], $k->keRupiah('USD'), 'BI didahulukan atas Frankfurter');

        // Tanggal lampau yang sudah tersimpan tidak ditanya lagi, kecuali --ulang.
        $lagi = $buat('bi', 16_600.0);
        ob_start();
        (new Perintah($atur, new DaftarMataUang(), [$lagi], null, $db, $db))->jalankan(['kurs', '--tanggal=2026-12-07']);
        (new Perintah($atur, new DaftarMataUang(), [$lagi], null, $db, $db))->jalankan(['kurs', '--tanggal=2026-12-07', '--ulang']);
        ob_end_clean();
        self::assertSame(1, $lagi->tanya);
        self::assertSame(16_600.0, $k->keRupiah('USD', '2026-12-07')['nilai'] ?? null);

        // BI menolak: hanya ditanya sekali, Frankfurter tetap tersimpan, perintah berhasil.
        $tolak = $buat('bi', null, true);
        ob_start();
        $hasil = (new Perintah($atur, new DaftarMataUang(), [$tolak, $buat('frankfurter', 16_300.0)], null, $db, $db))
            ->jalankan(['kurs', '--tanggal=2026-12-04', '--hari=3']);
        ob_end_clean();
        self::assertSame(0, $hasil);
        self::assertSame(1, $tolak->tanya);
        self::assertSame('frankfurter', $k->keRupiah('USD', '2026-12-04')['sumber'] ?? null);

        self::assertSame(['bi', 'frankfurter'], array_map(static fn (SumberKurs $s): string => $s->nama(), (new Pengaturan())->sumberKurs()));
        self::assertSame(['frankfurter'], array_map(static fn (SumberKurs $s): string => $s->nama(), (new Pengaturan(['sumber' => ['frankfurter', 'x']]))->sumberKurs()));
    }
}
