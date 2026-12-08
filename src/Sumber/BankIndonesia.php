<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Sumber;

use DOMDocument;

/**
 * Kurs transaksi Bank Indonesia lewat layanan web BI (wskursbi.asmx, operasi getSubKursLokal2): sekitar 25 mata uang
 * terhadap rupiah, terbit setiap hari kerja. Yang disimpan adalah KURS TENGAH = (kurs jual + kurs beli) / 2, dibagi
 * satuannya (mis. JPY ditulis per 100 yen).
 *
 * Hari tanpa terbitan (Sabtu, Minggu, libur) dijawab BI dengan data kosong: sumber ini melempar {@see TidakTerbit},
 * bukan galat, dan pembaca kurs memakai hari kerja sebelumnya. Layanan ini lama dan tidak didokumentasikan resmi, jadi
 * bila BI menolak atau tidak menjawab, sumber berikutnya (mis. Frankfurter) tetap dipakai.
 */
final class BankIndonesia implements SumberKurs
{
    public const ALAMAT = 'https://www.bi.go.id/biwebservice/wskursbi.asmx';

    public function __construct(
        private readonly KlienHttp $http = new KlienBiasa(),
        private readonly string $alamat = self::ALAMAT,
    ) {
    }

    public function nama(): string
    {
        return 'bi';
    }

    public function ambil(string $tanggal): array
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) !== 1) {
            throw new GagalAmbil('Tanggal tidak sah: ' . $tanggal);
        }
        $jawab = $this->http->ambil(rtrim($this->alamat, '/') . '/getSubKursLokal2?tgl=' . $tanggal);
        if ($jawab['status'] !== 200) {
            throw new GagalAmbil('BI menjawab ' . ($jawab['status'] === 0 ? 'tidak terhubung' : 'HTTP ' . $jawab['status']) . '.');
        }

        return ['tanggal' => $tanggal, 'kurs' => self::baca($jawab['isi'], $tanggal)];
    }

    /**
     * Membaca jawaban XML BI menjadi kode => rupiah untuk 1 satuan.
     *
     * @return array<string, float>
     * @throws GagalAmbil bila jawaban bukan data kurs (mis. halaman penolakan)
     * @throws TidakTerbit bila tanggal itu tidak punya kurs
     */
    public static function baca(string $xml, string $tanggal): array
    {
        if (! str_contains($xml, '<DataSet')) {
            $tolak = stripos($xml, 'Akses Ditolak') !== false || stripos($xml, 'Authorized Users') !== false;

            throw new GagalAmbil($tolak ? 'BI menolak akses (halaman penolakan).' : 'Jawaban BI tidak dikenali.');
        }
        $dom = new DOMDocument();
        $lama = libxml_use_internal_errors(true);
        $ok   = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($lama);
        if (! $ok) {
            throw new GagalAmbil('Jawaban BI tidak dikenali.');
        }

        $kurs = [];
        foreach ($dom->getElementsByTagName('Table') as $baris) {
            $isi = [];
            foreach ($baris->childNodes as $n) {
                if ($n->nodeType === XML_ELEMENT_NODE) {
                    $isi[$n->localName] = trim($n->textContent);
                }
            }
            $kode   = strtoupper($isi['mts_subkurslokal'] ?? '');
            $satuan = (float) ($isi['nil_subkurslokal'] ?? 0);
            $jual   = (float) ($isi['jual_subkurslokal'] ?? 0);
            $beli   = (float) ($isi['beli_subkurslokal'] ?? 0);
            // Hanya baris untuk tanggal yang diminta.
            if (substr($isi['tgl_subkurslokal'] ?? '', 0, 10) !== $tanggal) {
                continue;
            }
            if (preg_match('/^[A-Z]{3}$/', $kode) !== 1 || $kode === 'IDR' || $satuan <= 0 || $jual <= 0 || $beli <= 0) {
                continue;
            }
            $kurs[$kode] = ($jual + $beli) / 2 / $satuan;
        }
        if ($kurs === []) {
            throw new TidakTerbit("BI tidak menerbitkan kurs untuk {$tanggal}.");
        }

        return $kurs;
    }
}
