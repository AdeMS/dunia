<?php

declare(strict_types=1);

namespace AdeMS\Dunia;

use Laminas\Db\Adapter\Adapter;

/** Menyimpan kurs satu tanggal dari satu sumber (menimpa kurs tanggal dan sumber yang sama). */
final class PenulisKurs
{
    private readonly string $tabel;

    public function __construct(
        private readonly Adapter $db,
        NamaTabel $t = new NamaTabel(),
    ) {
        $this->tabel = $db->getPlatform()->quoteIdentifier($t->kurs);
    }

    /** Apakah tanggal itu sudah punya kurs dari sumber itu. */
    public function ada(string $tanggal, string $sumber): bool
    {
        foreach ($this->db->query("SELECT 1 FROM {$this->tabel} WHERE tanggal = ? AND sumber = ? LIMIT 1", [$tanggal, $sumber]) as $r) {
            return true;
        }

        return false;
    }

    /**
     * @param array<string, float> $kurs kode => rupiah untuk 1 satuan
     * @return int jumlah kurs yang disimpan
     */
    public function simpan(string $tanggal, string $sumber, array $kurs): int
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) !== 1 || preg_match('/^[a-z0-9_]{1,20}$/', $sumber) !== 1) {
            throw new \InvalidArgumentException('Tanggal atau sumber kurs tidak sah.');
        }
        $koneksi = $this->db->getDriver()->getConnection();
        $koneksi->beginTransaction();
        try {
            $n = 0;
            foreach ($kurs as $kode => $nilai) {
                $kode = strtoupper((string) $kode);
                if (preg_match('/^[A-Z]{3}$/', $kode) !== 1 || $kode === Kurs::DASAR || ! is_finite($nilai) || $nilai <= 0) {
                    continue;
                }
                $this->db->query("DELETE FROM {$this->tabel} WHERE tanggal = ? AND kode = ? AND sumber = ?", [$tanggal, $kode, $sumber]);
                $this->db->query(
                    "INSERT INTO {$this->tabel} (tanggal, kode, nilai, sumber, diambil_pada) VALUES (?, ?, ?, ?, ?)",
                    [$tanggal, $kode, sprintf('%.12F', $nilai), $sumber, gmdate('Y-m-d H:i:s')],
                );
                $n++;
            }
            $koneksi->commit();

            return $n;
        } catch (\Throwable $e) {
            $koneksi->rollback();

            throw $e;
        }
    }
}
