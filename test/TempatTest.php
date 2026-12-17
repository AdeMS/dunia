<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Test;

use AdeMS\Dunia\Tempat\GagalTempat;
use AdeMS\Dunia\Tempat\Nominatim;
use AdeMS\Dunia\Tempat\PabrikTempat;
use AdeMS\Dunia\Tempat\PencariTempat;
use AdeMS\Dunia\Tempat\TempatTersimpan;
use PHPUnit\Framework\TestCase;

final class TempatTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/dunia-tempat-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->folder . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->folder);
    }

    public function testNominatimMengirimPermintaanYangSopanDanMerapikanHasil(): void
    {
        $terkirim = [];
        $pencari  = new Nominatim(
            'https://tempat.test/search',
            'PasarAdeMS/1.2 (https://contoh.com/)',
            'id',
            'id',
            'https://contoh.com/',
            8,
            static function (string $url, array $kepala) use (&$terkirim): array {
                $terkirim = ['url' => $url, 'kepala' => $kepala];

                return ['status' => 200, 'isi' => json_encode([
                    [
                        'lat' => '-6.2362140', 'lon' => '106.9987440', 'name' => 'Stasiun  Bekasi',
                        'display_name' => 'Stasiun Bekasi, Jalan Insinyur Haji Juanda, Bekasi, Jawa Barat, Indonesia',
                        'boundingbox' => ['-6.2372', '-6.2352', '106.9977', '106.9997'],
                        'address' => ['railway' => 'Stasiun Bekasi', 'road' => 'Jalan Insinyur Haji Juanda', 'house_number' => '1', 'village' => 'Margahayu', 'city_district' => 'Bekasi Timur', 'city' => 'Bekasi', 'state' => 'Jawa Barat'],
                    ],
                    ['lat' => '-6.25', 'lon' => '107.01', 'name' => '', 'display_name' => 'Jalan Ahmad Yani, Bekasi'],
                    ['lat' => 'x', 'lon' => '107', 'display_name' => 'Tanpa koordinat'],
                    ['lat' => '95', 'lon' => '107', 'display_name' => 'Di luar bumi'],
                    'bukan larik',
                ])];
            },
        );

        $hasil = $pencari->cari('Stasiun Bekasi', [106.9, -6.3, 107.1, -6.2]);

        parse_str((string) parse_url($terkirim['url'], PHP_URL_QUERY), $q);
        self::assertSame('Stasiun Bekasi', $q['q']);
        self::assertSame('jsonv2', $q['format']);
        self::assertSame('id', $q['countrycodes']);
        self::assertSame((string) Nominatim::JUMLAH, $q['limit']);
        // viewbox Nominatim: barat, utara, timur, selatan.
        self::assertSame('106.9000,-6.2000,107.1000,-6.3000', $q['viewbox']);
        self::assertArrayNotHasKey('bounded', $q);
        self::assertContains('User-Agent: PasarAdeMS/1.2 (https://contoh.com/)', $terkirim['kepala']);
        self::assertContains('Referer: https://contoh.com/', $terkirim['kepala']);

        self::assertCount(2, $hasil);
        self::assertSame('Stasiun Bekasi', $hasil[0]['nama']);
        self::assertSame('Jalan Insinyur Haji Juanda, Bekasi, Jawa Barat, Indonesia', $hasil[0]['keterangan']);
        self::assertSame(106.998744, $hasil[0]['x']);
        self::assertSame(-6.236214, $hasil[0]['y']);
        // Kotak: barat, selatan, timur, utara.
        self::assertSame([106.9977, -6.2372, 106.9997, -6.2352], $hasil[0]['kotak']);
        self::assertSame('Jalan Ahmad Yani', $hasil[1]['nama']);
        self::assertSame('Bekasi', $hasil[1]['keterangan']);
        self::assertNull($hasil[1]['kotak']);
        self::assertSame('1', $q['addressdetails']);
        self::assertSame('Jalan Insinyur Haji Juanda No. 1, Margahayu, Bekasi Timur', $hasil[0]['alamat']);
        self::assertSame('Bekasi', $hasil[0]['kota']);
        self::assertSame('', $hasil[1]['alamat']);
    }

    public function testBatasWilayahHanyaYangBerbatasDanAdministrasiDulu(): void
    {
        $terkirim = '';
        $isi      = json_encode([
            ['name' => 'Bekasi', 'display_name' => 'Bekasi, Jawa Barat, Indonesia', 'category' => 'place', 'addresstype' => 'city', 'geojson' => ['type' => 'Point', 'coordinates' => [107, -6]]],
            ['name' => 'Kab Bekasi', 'display_name' => 'Kab Bekasi, Jawa Barat, Indonesia', 'category' => 'boundary', 'addresstype' => 'regency', 'geojson' => ['type' => 'MultiPolygon', 'coordinates' => [[[[1, 1], [2, 1], [2, 2], [1, 1]]]]]],
            ['name' => 'Bekasi', 'display_name' => 'Bekasi, Jawa Barat, Indonesia', 'category' => 'landuse', 'addresstype' => 'city', 'geojson' => ['type' => 'Polygon', 'coordinates' => [[[1, 1], [2, 1], [2, 2], [1, 1]]]]],
        ]);
        $pencari  = new Nominatim('https://tempat.test/search', 'Agen', ambil: static function (string $url) use (&$terkirim, $isi): array {
            $terkirim = $url;

            return ['status' => 200, 'isi' => (string) $isi];
        });
        $hasil = $pencari->batas('Bekasi');
        self::assertStringContainsString('polygon_geojson=1', $terkirim);
        self::assertStringContainsString('polygon_threshold=', $terkirim);
        self::assertSame(['Kab Bekasi', 'Bekasi'], array_column($hasil, 'nama'), 'Titik dibuang; batas administrasi dulu.');
        self::assertSame(['regency', 'Jawa Barat, Indonesia'], [$hasil[0]['jenis'], $hasil[0]['keterangan']]);

        $folder = sys_get_temp_dir() . '/batas-' . bin2hex(random_bytes(4));
        $simpan = new TempatTersimpan($pencari, $folder, jeda: 0.0);
        $simpan->batas('Bekasi');
        $terkirim = '';
        self::assertCount(2, $simpan->batas('bekasi'), 'Dari tembolok.');
        self::assertSame('', $terkirim);
        array_map('unlink', glob($folder . '/*.json') ?: []);
        @unlink($folder . '/.giliran');
        @rmdir($folder);
    }

    public function testAlamatDariTitik(): void
    {
        $terkirim = '';
        $pencari  = new Nominatim('https://tempat.test/nominatim/search?email=a', 'Agen', ambil: static function (string $url) use (&$terkirim): array {
            $terkirim = $url;

            return ['status' => 200, 'isi' => json_encode([
                'lat' => '-7.7156', 'lon' => '110.3550', 'name' => '', 'display_name' => 'Jalan Kaliurang, Sinduadi, Mlati, Sleman, Daerah Istimewa Yogyakarta, Indonesia',
                'address' => ['road' => 'Jalan Kaliurang', 'village' => 'Sinduadi', 'county' => 'Sleman', 'state' => 'Daerah Istimewa Yogyakarta'],
            ])];
        });

        $t = $pencari->dariTitik(-7.71561234, 110.35501234);
        self::assertStringStartsWith('https://tempat.test/nominatim/reverse?email=a&', $terkirim);
        parse_str((string) parse_url($terkirim, PHP_URL_QUERY), $q);
        self::assertSame('-7.7156123', $q['lat']);
        self::assertSame('110.3550123', $q['lon']);
        self::assertSame('Jalan Kaliurang', $t['nama']);
        self::assertSame('Jalan Kaliurang, Sinduadi', $t['alamat']);
        self::assertSame('Sleman', $t['kota']);

        $laut = new Nominatim('https://tempat.test/search', 'Agen', ambil: static fn (): array => ['status' => 200, 'isi' => '{"error":"Unable to geocode"}']);
        self::assertNull($laut->dariTitik(-6.0, 106.5));
        self::assertNull($laut->dariTitik(95.0, 106.5));

        $sendiri = new Nominatim('https://tempat.test/search', 'Agen', alamatBalik: 'https://balik.test/r', ambil: static function (string $url) use (&$terkirim): array {
            $terkirim = $url;

            return ['status' => 200, 'isi' => '{"error":"x"}'];
        });
        $sendiri->dariTitik(1.0, 2.0);
        self::assertStringStartsWith('https://balik.test/r?', $terkirim);
    }

    public function testTembolokAlamatDariTitik(): void
    {
        $dalam = new class implements PencariTempat {
            public int $jumlah = 0;

            public function cari(string $teks, ?array $dekat = null): array
            {
                return [];
            }

            public function dariTitik(float $y, float $x): ?array
            {
                $this->jumlah++;

                return $y > 0 ? null : ['nama' => 'Jalan', 'keterangan' => '', 'x' => $x, 'y' => $y, 'kotak' => null, 'alamat' => 'Jalan', 'kota' => 'Kota'];
            }
        };
        $tempat = new TempatTersimpan($dalam, $this->folder, 3600, 0.0);
        self::assertSame('Kota', $tempat->dariTitik(-6.1754001, 106.8272001)['kota']);
        // Titik yang berbeda kurang dari satu meter memakai tembolok yang sama; hasil kosong juga disimpan.
        self::assertSame('Kota', $tempat->dariTitik(-6.1754003, 106.8272004)['kota']);
        self::assertNull($tempat->dariTitik(1.0, 1.0));
        self::assertNull($tempat->dariTitik(1.0, 1.0));
        self::assertSame(2, $dalam->jumlah);
    }

    public function testPabrikTempat(): void
    {
        self::assertNull(PabrikTempat::buat(['aktif' => false], 'Agen'));
        self::assertInstanceOf(TempatTersimpan::class, PabrikTempat::buat([], 'PasarAdeMS/1.2', 'toko.contoh.com', $this->folder));
    }

    public function testNominatimTanpaNegaraDanTanpaArea(): void
    {
        $url     = '';
        $pencari = new Nominatim('https://tempat.test/search?email=a', 'Agen', '', 'id', '', 8, static function (string $u) use (&$url): array {
            $url = $u;

            return ['status' => 200, 'isi' => '[]'];
        });

        self::assertSame([], $pencari->cari('Monas'));
        self::assertStringStartsWith('https://tempat.test/search?email=a&', $url);
        self::assertStringNotContainsString('countrycodes', $url);
        self::assertStringNotContainsString('viewbox', $url);
    }

    public function testNominatimMenolakJawabanGagal(): void
    {
        $ditolak = new Nominatim('https://tempat.test/search', 'Agen', ambil: static fn (): array => ['status' => 429, 'isi' => 'Too many']);
        try {
            $ditolak->cari('Monas');
            self::fail('Jawaban 429 seharusnya dilempar.');
        } catch (GagalTempat $e) {
            self::assertStringContainsString('429', $e->getMessage());
        }

        $rusak = new Nominatim('https://tempat.test/search', 'Agen', ambil: static fn (): array => ['status' => 200, 'isi' => '<html>']);
        $this->expectException(GagalTempat::class);
        $rusak->cari('Monas');
    }

    public function testTembolokMemakaiUlangHasilDanMembulatkanArea(): void
    {
        $dalam = new class implements PencariTempat {
            /** @var list<array{0: string, 1: ?array}> */
            public array $panggilan = [];

            public function dariTitik(float $y, float $x): ?array
            {
                return null;
            }

            public function cari(string $teks, ?array $dekat = null): array
            {
                $this->panggilan[] = [$teks, $dekat];

                return [['nama' => 'Monas', 'keterangan' => 'Jakarta', 'x' => 106.8272, 'y' => -6.1754, 'kotak' => null, 'alamat' => '', 'kota' => 'Jakarta Pusat']];
            }
        };
        $tempat = new TempatTersimpan($dalam, $this->folder, 3600, 0.0);

        $pertama = $tempat->cari('Monas', [106.71, -6.31, 106.93, -6.08]);
        // Huruf besar/kecil dan posisi peta yang sedikit berbeda memakai tembolok yang sama.
        $kedua = $tempat->cari('MONAS', [106.75, -6.25, 106.90, -6.10]);

        self::assertSame($pertama, $kedua);
        self::assertCount(1, $dalam->panggilan);
        self::assertSame([106.0, -7.0, 107.0, -6.0], $dalam->panggilan[0][1]);
        self::assertSame(106.8272, $kedua[0]['x']);

        // Teks lain dan area lain ditanyakan lagi.
        $tempat->cari('Monas', [110.1, -7.9, 110.5, -7.6]);
        $tempat->cari('Istiqlal');
        self::assertCount(3, $dalam->panggilan);
        self::assertNull($dalam->panggilan[2][1]);
    }

    public function testTembolokKedaluwarsaDitanyakanLagiDanGalatTidakDisimpan(): void
    {
        $dalam = new class implements PencariTempat {
            public int $jumlah = 0;
            public bool $gagal = false;

            public function dariTitik(float $y, float $x): ?array
            {
                return null;
            }

            public function cari(string $teks, ?array $dekat = null): array
            {
                $this->jumlah++;
                if ($this->gagal) {
                    throw new GagalTempat('Layanan mati.');
                }

                return [];
            }
        };

        $kedaluwarsa = new TempatTersimpan($dalam, $this->folder, 0, 0.0);
        $kedaluwarsa->cari('Monas');
        $kedaluwarsa->cari('Monas');
        self::assertSame(2, $dalam->jumlah);

        $tempat       = new TempatTersimpan($dalam, $this->folder, 3600, 0.0);
        $dalam->gagal = true;
        try {
            $tempat->cari('Bandung');
            self::fail('Galat layanan seharusnya diteruskan.');
        } catch (GagalTempat) {
        }
        $dalam->gagal = false;
        $tempat->cari('Bandung');
        self::assertSame(4, $dalam->jumlah);
    }

    public function testAntreanTerlaluPanjangDitolak(): void
    {
        $dalam = new class implements PencariTempat {
            public function cari(string $teks, ?array $dekat = null): array
            {
                return [];
            }

            public function dariTitik(float $y, float $x): ?array
            {
                return null;
            }
        };
        // Jeda 60 detik, sabar menunggu paling lama 0,1 detik: permintaan kedua ditolak, bukan menggantung.
        $tempat = new TempatTersimpan($dalam, $this->folder, 3600, 60.0, 0.1);
        $tempat->cari('Monas');

        $this->expectException(GagalTempat::class);
        $tempat->cari('Istiqlal');
    }
}
