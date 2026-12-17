<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Tempat;

use Closure;

/**
 * Pencari tempat lewat Nominatim, layanan pencari alamat OpenStreetMap.
 *
 * Server Nominatim umum dijalankan sukarela dan punya aturan pemakaian
 * (https://operations.osmfoundation.org/policies/nominatim/): paling banyak satu permintaan per detik, hasil disimpan
 * di tembolok, pencarian saat mengetik (auto-complete) dilarang, dan aplikasi harus memperkenalkan diri lewat
 * User-Agent. Kelas ini hanya mengirim satu permintaan per panggilan; pembatas laju dan tembolok ada di
 * TempatTersimpan, dan halaman baru mencari sesudah user menekan Enter (atau berhenti mengetik sejenak).
 */
final class Nominatim implements PencariTempat, PencariBatas
{
    public const ALAMAT = 'https://nominatim.openstreetmap.org/search';
    public const JUMLAH = 6;

    /** @var Closure(string, list<string>): array{status: int, isi: string} */
    private readonly Closure $ambil;

    private readonly string $alamatBalik;

    /**
     * @param string $alamat alamat pencarian (…/search)
     * @param string $negara kode negara dua huruf dipisah koma (mis. "id"); kosong = seluruh dunia
     * @param string $alamatBalik alamat pencarian dari titik (…/reverse); kosong = diturunkan dari $alamat
     * @param (Closure(string, list<string>): array{status: int, isi: string})|null $ambil pengganti permintaan HTTP (uji)
     */
    public function __construct(
        private readonly string $alamat,
        private readonly string $agen,
        private readonly string $negara = 'id',
        private readonly string $bahasa = 'id',
        private readonly string $perujuk = '',
        int $batasWaktu = 8,
        ?Closure $ambil = null,
        string $alamatBalik = '',
    ) {
        $this->ambil       = $ambil ?? static fn (string $url, array $kepala): array => self::ambilCurl($url, $kepala, $batasWaktu);
        $this->alamatBalik = $alamatBalik !== '' ? $alamatBalik : self::turunkanBalik($alamat);
    }

    /** Ketelitian batas wilayah (derajat): makin besar makin sedikit titiknya. Sekitar 50 m. */
    public const KETELITIAN_BATAS = 0.0005;

    public function batas(string $nama): array
    {
        $q = [
            'q'                 => $nama,
            'format'            => 'jsonv2',
            'limit'             => self::JUMLAH,
            'accept-language'   => $this->bahasa,
            'polygon_geojson'   => 1,
            'polygon_threshold' => self::KETELITIAN_BATAS,
            'dedupe'            => 1,
        ];
        if ($this->negara !== '') {
            $q['countrycodes'] = $this->negara;
        }
        $data = $this->minta($this->alamat, $q);
        if (! array_is_list($data)) {
            throw new GagalTempat('Jawaban layanan pencari tempat tidak terbaca.');
        }
        $hasil = [];
        foreach ($data as $d) {
            $g = is_array($d) && is_array($d['geojson'] ?? null) ? $d['geojson'] : null;
            if ($g === null || ! in_array($g['type'] ?? '', ['Polygon', 'MultiPolygon'], true)) {
                continue;
            }
            $nama  = (string) ($d['name'] ?? '');
            $semua = (string) ($d['display_name'] ?? '');
            $hasil[] = [
                'nama'       => $nama !== '' ? $nama : $semua,
                'keterangan' => mb_substr(ltrim((string) preg_replace('/^' . preg_quote($nama, '/') . ',?/u', '', $semua), ' ,'), 0, 200, 'UTF-8'),
                'jenis'      => (string) ($d['addresstype'] ?? $d['type'] ?? ''),
                'geometri'   => $g,
                'urut'       => ($d['category'] ?? '') === 'boundary' ? 0 : 1,
            ];
        }
        usort($hasil, static fn (array $a, array $b): int => $a['urut'] <=> $b['urut']);

        return array_map(static fn (array $h): array => array_diff_key($h, ['urut' => 1]), $hasil);
    }

    public function cari(string $teks, ?array $dekat = null): array
    {
        $q = [
            'q'               => $teks,
            'format'          => 'jsonv2',
            'limit'           => self::JUMLAH,
            'accept-language' => $this->bahasa,
            'addressdetails'  => 1,
            'dedupe'          => 1,
        ];
        if ($this->negara !== '') {
            $q['countrycodes'] = $this->negara;
        }
        if ($dekat !== null) {
            // Area yang sedang dilihat hanya mendahulukan hasil di sekitarnya (tanpa bounded=1).
            $q['viewbox'] = implode(',', array_map(static fn (float $n): string => number_format($n, 4, '.', ''), [$dekat[0], $dekat[3], $dekat[2], $dekat[1]]));
        }

        $data = $this->minta($this->alamat, $q);
        if (! array_is_list($data)) {
            throw new GagalTempat('Jawaban layanan pencari tempat tidak terbaca.');
        }

        $hasil = [];
        foreach ($data as $d) {
            $t = is_array($d) ? self::tempat($d) : null;
            if ($t !== null) {
                $hasil[] = $t;
            }
        }

        return $hasil;
    }

    public function dariTitik(float $y, float $x): ?array
    {
        if (abs($y) > 90 || abs($x) > 180) {
            return null;
        }
        $data = $this->minta($this->alamatBalik, [
            'lat'             => number_format($y, 7, '.', ''),
            'lon'             => number_format($x, 7, '.', ''),
            'format'          => 'jsonv2',
            'zoom'            => 18,
            'addressdetails'  => 1,
            'accept-language' => $this->bahasa,
        ]);
        // Titik di laut atau di luar data: Nominatim menjawab {"error": "Unable to geocode"}.
        if (isset($data['error'])) {
            return null;
        }

        return self::tempat($data);
    }

    /**
     * @param array<string, mixed> $q
     *
     * @return array<mixed>
     */
    private function minta(string $alamat, array $q): array
    {
        $kepala = ['User-Agent: ' . $this->agen, 'Accept: application/json'];
        if ($this->perujuk !== '') {
            $kepala[] = 'Referer: ' . $this->perujuk;
        }
        $jawab = ($this->ambil)($alamat . (str_contains($alamat, '?') ? '&' : '?') . http_build_query($q), $kepala);
        if ($jawab['status'] !== 200) {
            throw new GagalTempat('Layanan pencari tempat menjawab ' . $jawab['status'] . '.');
        }
        $data = json_decode($jawab['isi'], true);
        if (! is_array($data)) {
            throw new GagalTempat('Jawaban layanan pencari tempat tidak terbaca.');
        }

        return $data;
    }

    /**
     * Satu hasil Nominatim menjadi tempat, atau null bila koordinat atau namanya tidak sah.
     *
     * @param array<mixed> $d
     *
     * @return array{nama: string, keterangan: string, x: float, y: float, kotak: array{0: float, 1: float, 2: float, 3: float}|null, alamat: string, kota: string}|null
     */
    private static function tempat(array $d): ?array
    {
        if (! is_numeric($d['lat'] ?? null) || ! is_numeric($d['lon'] ?? null)) {
            return null;
        }
        $y = (float) $d['lat'];
        $x = (float) $d['lon'];
        if (abs($y) > 90 || abs($x) > 180) {
            return null;
        }
        $lengkap = self::rapikan((string) ($d['display_name'] ?? ''));
        $nama    = self::rapikan((string) ($d['name'] ?? ''));
        if ($nama === '') {
            $nama = self::rapikan(explode(',', $lengkap)[0]);
        }
        if ($nama === '') {
            return null;
        }
        // Keterangan = alamat lengkap tanpa mengulang nama di depannya.
        $keterangan = str_starts_with($lengkap, $nama . ',') ? ltrim(substr($lengkap, strlen($nama) + 1)) : ($lengkap === $nama ? '' : $lengkap);

        $kotak = null;
        $b     = $d['boundingbox'] ?? null;
        if (is_array($b) && count($b) === 4 && array_filter($b, 'is_numeric') === $b) {
            // Nominatim: selatan, utara, barat, timur.
            $kotak = [(float) $b[2], (float) $b[0], (float) $b[3], (float) $b[1]];
        }
        [$alamat, $kota] = self::bagianAlamat(is_array($d['address'] ?? null) ? $d['address'] : []);

        return [
            'nama'       => mb_substr($nama, 0, 150, 'UTF-8'),
            'keterangan' => mb_substr($keterangan, 0, 300, 'UTF-8'),
            'x'          => round($x, 7),
            'y'          => round($y, 7),
            'kotak'      => $kotak,
            'alamat'     => mb_substr($alamat, 0, 250, 'UTF-8'),
            'kota'       => mb_substr($kota, 0, 150, 'UTF-8'),
        ];
    }

    /**
     * Rincian alamat Nominatim (addressdetails) menjadi alamat jalan dan kota.
     *
     * Alamat: jalan dan nomornya, lalu desa/kelurahan dan kecamatan. Kota: kota, lalu kabupaten (county) bila tidak ada.
     *
     * @param array<mixed> $a
     *
     * @return array{0: string, 1: string}
     */
    public static function bagianAlamat(array $a): array
    {
        $ambil = static function (string ...$kunci) use ($a): string {
            foreach ($kunci as $k) {
                if (is_string($a[$k] ?? null) && self::rapikan($a[$k]) !== '') {
                    return self::rapikan($a[$k]);
                }
            }

            return '';
        };
        $jalan = $ambil('road', 'pedestrian', 'footway', 'path');
        $nomor = $ambil('house_number');
        if ($jalan !== '' && $nomor !== '') {
            $jalan .= ' No. ' . $nomor;
        }
        $kota = $ambil('city', 'town', 'municipality', 'county', 'state_district');
        $bagian = [];
        foreach ([$jalan, $ambil('village', 'suburb', 'neighbourhood', 'hamlet', 'quarter'), $ambil('city_district', 'district')] as $s) {
            if ($s !== '' && $s !== $kota && ! in_array($s, $bagian, true)) {
                $bagian[] = $s;
            }
        }

        return [implode(', ', $bagian), $kota];
    }

    private static function turunkanBalik(string $alamat): string
    {
        $dasar = (string) preg_replace('/[?#].*$/', '', $alamat);
        $kueri = str_contains($alamat, '?') ? substr($alamat, (int) strpos($alamat, '?')) : '';

        return (preg_match('#/search(\.php)?$#', $dasar) === 1 ? (string) preg_replace('#/search(\.php)?$#', '/reverse', $dasar) : rtrim($dasar, '/') . '/reverse') . $kueri;
    }

    private static function rapikan(string $teks): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $teks));
    }

    /**
     * @param list<string> $kepala
     *
     * @return array{status: int, isi: string}
     */
    private static function ambilCurl(string $url, array $kepala, int $batasWaktu): array
    {
        if (! function_exists('curl_init')) {
            throw new GagalTempat('Ekstensi PHP curl tidak tersedia.');
        }
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $kepala,
            CURLOPT_CONNECTTIMEOUT => min(5, $batasWaktu),
            CURLOPT_TIMEOUT        => $batasWaktu,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        $isi    = curl_exec($c);
        $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $galat  = curl_error($c);
        if (! is_string($isi)) {
            throw new GagalTempat('Layanan pencari tempat tidak bisa dihubungi' . ($galat === '' ? '.' : ': ' . $galat));
        }

        return ['status' => $status, 'isi' => $isi];
    }
}
