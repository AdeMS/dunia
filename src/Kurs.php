<?php

declare(strict_types=1);

namespace AdeMS\Dunia;

use Laminas\Db\Adapter\Adapter;
use Throwable;

/**
 * Membaca kurs dari tabel dunia_kurs. Semua kurs disimpan terhadap rupiah; kurs dua mata uang lain dihitung lewat
 * rupiah. Kurs untuk satu tanggal = kurs terakhir pada atau sebelum tanggal itu (hari libur memakai hari kerja
 * sebelumnya). Bila database Dunia belum diatur atau tabelnya belum dipasang, tersedia() false dan semua kurs null.
 */
final class Kurs
{
    public const DASAR = 'IDR';

    /**
     * Urutan sumber bila satu tanggal punya kurs dari beberapa sumber: kurs manual, lalu Bank Indonesia (kurs tengah
     * transaksi BI), lalu kurs acuan Bank Sentral Eropa lewat Frankfurter.
     */
    public const SUMBER = ['manual', 'bi', 'frankfurter'];

    /** @var array<string, array{nilai: float, tanggal: string, sumber: string}|null> */
    private array $cache = [];
    private ?bool $tersedia = null;
    private readonly string $tabel;

    public function __construct(
        private readonly ?Adapter $db,
        NamaTabel $t = new NamaTabel(),
    ) {
        $this->tabel = $t->kurs;
    }

    public function tersedia(): bool
    {
        if ($this->tersedia === null) {
            try {
                $this->tersedia = $this->db !== null && is_array($this->baris('SELECT kode FROM ' . $this->q() . ' WHERE 1 = 0'));
            } catch (Throwable) {
                $this->tersedia = false;
            }
        }

        return $this->tersedia;
    }

    /**
     * Rupiah untuk 1 satuan $kode, pada atau sebelum $tanggal (null = terbaru).
     *
     * @return array{nilai: float, tanggal: string, sumber: string}|null
     */
    public function keRupiah(string $kode, ?string $tanggal = null): ?array
    {
        $kode = strtoupper($kode);
        if ($kode === self::DASAR) {
            return ['nilai' => 1.0, 'tanggal' => $tanggal ?? gmdate('Y-m-d'), 'sumber' => 'dasar'];
        }
        $kunci = $kode . '|' . ($tanggal ?? '');
        if (array_key_exists($kunci, $this->cache)) {
            return $this->cache[$kunci];
        }
        if (! $this->tersedia()) {
            return $this->cache[$kunci] = null;
        }
        $sql   = 'SELECT tanggal, nilai, sumber FROM ' . $this->q() . ' WHERE kode = ?' . ($tanggal === null ? '' : ' AND tanggal <= ?')
            . ' ORDER BY tanggal DESC LIMIT 10';
        $baris = $this->baris($sql, $tanggal === null ? [$kode] : [$kode, $tanggal]);
        if ($baris === []) {
            return $this->cache[$kunci] = null;
        }
        $terbaru = (string) $baris[0]['tanggal'];
        $calon   = array_filter($baris, static fn (array $b): bool => (string) $b['tanggal'] === $terbaru);
        usort($calon, static fn (array $a, array $b): int => self::urutan((string) $a['sumber']) <=> self::urutan((string) $b['sumber']));

        return $this->cache[$kunci] = ['nilai' => (float) $calon[0]['nilai'], 'tanggal' => substr($terbaru, 0, 10), 'sumber' => (string) $calon[0]['sumber']];
    }

    /**
     * Riwayat kurs satu mata uang dalam rentang tanggal (mis. untuk grafik): rupiah untuk 1 satuan pada setiap tanggal
     * yang punya kurs, sumber diurutkan seperti keRupiah(). Sekaligus mengisi tembolok keRupiah() untuk setiap hari dalam
     * rentang itu (hari tanpa kurs memakai kurs sebelumnya), jadi nilai()/ubah() sesudahnya tidak membuka query lagi.
     *
     * @return array<string, float> 'YYYY-MM-DD' => rupiah, urut tanggal
     */
    public function riwayat(string $kode, string $dari, string $sampai): array
    {
        $kode = strtoupper($kode);
        if ($kode === self::DASAR || ! $this->tersedia() || $dari > $sampai) {
            return [];
        }
        // Kurs terakhir sebelum rentang (untuk hari-hari awal sebelum kurs pertama di rentang).
        $sebelum = $this->keRupiah($kode, (new \DateTimeImmutable($dari))->modify('-1 day')->format('Y-m-d'));

        $perTanggal = [];
        foreach ($this->baris('SELECT tanggal, nilai, sumber FROM ' . $this->q() . ' WHERE kode = ? AND tanggal >= ? AND tanggal <= ?'
            . ' ORDER BY tanggal', [$kode, $dari, $sampai]) as $b) {
            $t = substr((string) $b['tanggal'], 0, 10);
            if (! isset($perTanggal[$t]) || self::urutan((string) $b['sumber']) < self::urutan($perTanggal[$t]['sumber'])) {
                $perTanggal[$t] = ['nilai' => (float) $b['nilai'], 'tanggal' => $t, 'sumber' => (string) $b['sumber']];
            }
        }

        $berlaku = $sebelum;
        for ($h = new \DateTimeImmutable($dari), $akhir = new \DateTimeImmutable($sampai); $h <= $akhir; $h = $h->modify('+1 day')) {
            $t       = $h->format('Y-m-d');
            $berlaku = $perTanggal[$t] ?? $berlaku;
            $this->cache[$kode . '|' . $t] = $berlaku;
        }

        return array_map(static fn (array $k): float => $k['nilai'], $perTanggal);
    }

    /** Berapa $ke untuk 1 $dari, pada atau sebelum $tanggal (null = terbaru); null bila salah satu belum punya kurs. */
    public function nilai(string $dari, string $ke, ?string $tanggal = null): ?float
    {
        if (strtoupper($dari) === strtoupper($ke)) {
            return 1.0;
        }
        $a = $this->keRupiah($dari, $tanggal);
        $b = $this->keRupiah($ke, $tanggal);

        return $a === null || $b === null || $b['nilai'] <= 0 ? null : $a['nilai'] / $b['nilai'];
    }

    /**
     * Mengubah jumlah (dalam perseratus satuan, seperti sen) dari satu mata uang ke mata uang lain.
     */
    public function ubah(int $jumlah, string $dari, string $ke, ?string $tanggal = null): ?int
    {
        $n = $this->nilai($dari, $ke, $tanggal);

        return $n === null ? null : (int) round($jumlah * $n);
    }

    /** Tanggal kurs terbaru yang tersimpan, atau null. */
    public function tanggalTerbaru(): ?string
    {
        if (! $this->tersedia()) {
            return null;
        }
        $b = $this->baris('SELECT MAX(tanggal) AS t FROM ' . $this->q());

        return ($b[0]['t'] ?? null) === null ? null : substr((string) $b[0]['t'], 0, 10);
    }

    /**
     * Tanggal kurs terbaru per sumber (mis. untuk `php dapur periksa`).
     *
     * @return array<string, string> sumber => 'YYYY-MM-DD'
     */
    public function terbaruPerSumber(): array
    {
        if (! $this->tersedia()) {
            return [];
        }
        $hasil = [];
        foreach ($this->baris('SELECT sumber, MAX(tanggal) AS t FROM ' . $this->q() . ' GROUP BY sumber') as $b) {
            $hasil[(string) $b['sumber']] = substr((string) $b['t'], 0, 10);
        }
        uksort($hasil, static fn (string $a, string $b): int => self::urutan($a) <=> self::urutan($b));

        return $hasil;
    }

    /**
     * Kurs terbaru semua mata uang yang tersimpan.
     *
     * @return array<string, array{nilai: float, tanggal: string, sumber: string}> kode => kurs ke rupiah
     */
    public function semua(?string $tanggal = null): array
    {
        if (! $this->tersedia()) {
            return [];
        }
        $hasil = [];
        foreach ($this->baris('SELECT DISTINCT kode FROM ' . $this->q() . ' ORDER BY kode') as $b) {
            $k = $this->keRupiah((string) $b['kode'], $tanggal);
            if ($k !== null) {
                $hasil[(string) $b['kode']] = $k;
            }
        }

        return $hasil;
    }

    private static function urutan(string $sumber): int
    {
        $i = array_search($sumber, self::SUMBER, true);

        return $i === false ? count(self::SUMBER) : (int) $i;
    }

    private function q(): string
    {
        return $this->db?->getPlatform()->quoteIdentifier($this->tabel) ?? $this->tabel;
    }

    /**
     * @param list<mixed> $nilai
     * @return list<array<string, mixed>>
     */
    private function baris(string $sql, array $nilai = []): array
    {
        if ($this->db === null) {
            return [];
        }
        $hasil = [];
        foreach ($this->db->query($sql, $nilai === [] ? Adapter::QUERY_MODE_EXECUTE : $nilai) as $r) {
            $hasil[] = is_array($r) ? $r : (array) $r->getArrayCopy();
        }

        return $hasil;
    }
}
