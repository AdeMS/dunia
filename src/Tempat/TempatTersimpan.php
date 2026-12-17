<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Tempat;

/**
 * Pembungkus pencari tempat: tembolok berkas dan pembatas laju untuk seluruh website.
 *
 * - Hasil pencarian yang sama dipakai ulang selama $umur detik (bawaan 7 hari), jadi layanan luar tidak ditanya
 *   berulang-ulang. Alamat dari titik disimpan menurut titik yang dibulatkan ke sekitar satu meter.
 * - Permintaan ke layanan luar diberi jarak paling sedikit $jeda detik untuk semua user sekaligus (kunci berkas),
 *   sesuai aturan satu permintaan per detik. Bila antrean lebih lama dari $tungguMaks detik, pencarian ditolak.
 *
 * Folder tembolok tidak berisi data pribadi selain teks dan titik yang dicari.
 */
final class TempatTersimpan implements PencariTempat, PencariBatas
{
    public function __construct(
        private readonly PencariTempat $dalam,
        private readonly string $folder,
        private readonly int $umur = 604800,
        private readonly float $jeda = 1.1,
        private readonly float $tungguMaks = 4.0,
    ) {
    }

    public function cari(string $teks, ?array $dekat = null): array
    {
        // Area dibulatkan ke satu derajat: cukup untuk mendahulukan hasil terdekat, dan pencarian yang sama dari
        // posisi peta yang sedikit berbeda tetap memakai tembolok yang sama.
        $bulat = $dekat === null ? null : [floor($dekat[0]), floor($dekat[1]), ceil($dekat[2]), ceil($dekat[3])];
        $kunci = sha1(mb_strtolower($teks, 'UTF-8') . '|' . ($bulat === null ? '' : implode(',', $bulat)));

        $hasil = $this->simpanan($kunci, fn (): array => ['isi' => $this->dalam->cari($teks, $bulat)]);

        return is_array($hasil) ? $hasil : [];
    }

    /** @throws GagalTempat bila pencari di dalamnya tidak bisa mencari batas wilayah */
    public function batas(string $nama): array
    {
        if (! $this->dalam instanceof PencariBatas) {
            throw new GagalTempat('Pencari tempat ini tidak bisa mengambil batas wilayah.');
        }
        $dalam = $this->dalam;
        $hasil = $this->simpanan(sha1('batas|' . mb_strtolower(trim($nama), 'UTF-8')), static fn (): array => ['isi' => $dalam->batas($nama)]);

        return is_array($hasil) ? $hasil : [];
    }

    public function dariTitik(float $y, float $x): ?array
    {
        $y     = round($y, 5);
        $x     = round($x, 5);
        $kunci = sha1('titik|' . number_format($y, 5, '.', '') . ',' . number_format($x, 5, '.', ''));
        $hasil = $this->simpanan($kunci, fn (): array => ['isi' => $this->dalam->dariTitik($y, $x)]);

        return is_array($hasil) ? $hasil : null;
    }

    /**
     * Isi tembolok untuk kunci ini, atau hasil $tanya() (sesudah menunggu giliran) yang lalu disimpan.
     *
     * @param callable(): array{isi: mixed} $tanya
     */
    private function simpanan(string $kunci, callable $tanya): mixed
    {
        $berkas = $this->folder . '/' . $kunci . '.json';
        if (is_file($berkas) && time() - (int) @filemtime($berkas) < $this->umur) {
            $data = json_decode((string) @file_get_contents($berkas), true);
            // Bentuk lama (Kabel AdeMS): daftar hasil langsung.
            if (is_array($data) && array_key_exists('isi', $data)) {
                return $data['isi'];
            }
            if (is_array($data) && array_is_list($data)) {
                return $data;
            }
        }

        $this->siapkanFolder();
        $this->tungguGiliran();
        $data = $tanya();

        @file_put_contents($berkas, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), LOCK_EX);
        @chmod($berkas, 0660);
        if (random_int(1, 50) === 1) {
            $this->bersihkan();
        }

        return $data['isi'];
    }

    private function siapkanFolder(): void
    {
        if (! is_dir($this->folder) && ! @mkdir($this->folder, 0770, true) && ! is_dir($this->folder)) {
            throw new GagalTempat('Folder tembolok pencarian tempat tidak bisa dibuat.');
        }
    }

    /** Memberi jarak antar permintaan ke layanan luar, untuk semua proses PHP sekaligus. */
    private function tungguGiliran(): void
    {
        $h = @fopen($this->folder . '/.giliran', 'c+');
        if ($h === false) {
            return;
        }
        try {
            if (! flock($h, LOCK_EX)) {
                return;
            }
            $terakhir = (float) stream_get_contents($h);
            $tunggu   = $terakhir + $this->jeda - microtime(true);
            if ($tunggu > $this->tungguMaks) {
                throw new GagalTempat('Pencarian tempat sedang ramai. Coba lagi sebentar.');
            }
            if ($tunggu > 0) {
                usleep((int) ($tunggu * 1_000_000));
            }
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, sprintf('%.3F', microtime(true)));
            fflush($h);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** Membuang tembolok yang sudah lewat umurnya. */
    private function bersihkan(): void
    {
        foreach (glob($this->folder . '/*.json') ?: [] as $f) {
            if (time() - (int) @filemtime($f) >= $this->umur) {
                @unlink($f);
            }
        }
    }
}
