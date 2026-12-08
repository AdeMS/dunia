<?php

declare(strict_types=1);

namespace AdeMS\Dunia;

use Symfony\Component\Intl\Currencies;

/**
 * Daftar mata uang ISO 4217 yang masih berlaku, dengan nama bahasa Indonesia, simbol, dan jumlah desimal dari data
 * Unicode CLDR yang dibawa paket symfony/intl (lisensi MIT); tidak butuh database. Mata uang lama yang sudah diganti
 * (mis. Gulden Belanda, Kuna Kroasia) dan kode khusus (logam mulia, kode uji) tidak ikut.
 */
final class DaftarMataUang
{
    /** Mata uang yang sering dipakai, ditampilkan paling atas di pemilih. */
    public const UMUM = ['IDR', 'USD', 'EUR', 'SGD', 'MYR', 'JPY', 'CNY', 'SAR', 'AUD', 'GBP', 'HKD', 'KRW', 'THB'];

    /** Kode ISO 4217 yang masih berlaku (daftar A.1), diperbarui bila ada mata uang baru atau yang diganti. */
    public const BERLAKU = [
        'AED', 'AFN', 'ALL', 'AMD', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN', 'BAM', 'BBD', 'BDT', 'BGN', 'BHD', 'BIF', 'BMD',
        'BND', 'BOB', 'BRL', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD', 'CAD', 'CDF', 'CHF', 'CLP', 'CNY', 'COP', 'CRC', 'CUP',
        'CVE', 'CZK', 'DJF', 'DKK', 'DOP', 'DZD', 'EGP', 'ERN', 'ETB', 'EUR', 'FJD', 'FKP', 'GBP', 'GEL', 'GHS', 'GIP',
        'GMD', 'GNF', 'GTQ', 'GYD', 'HKD', 'HNL', 'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'IQD', 'IRR', 'ISK', 'JMD', 'JOD',
        'JPY', 'KES', 'KGS', 'KHR', 'KMF', 'KPW', 'KRW', 'KWD', 'KYD', 'KZT', 'LAK', 'LBP', 'LKR', 'LRD', 'LSL', 'LYD',
        'MAD', 'MDL', 'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR', 'MVR', 'MWK', 'MXN', 'MYR', 'MZN', 'NAD', 'NGN',
        'NIO', 'NOK', 'NPR', 'NZD', 'OMR', 'PAB', 'PEN', 'PGK', 'PHP', 'PKR', 'PLN', 'PYG', 'QAR', 'RON', 'RSD', 'RUB',
        'RWF', 'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD', 'SHP', 'SLE', 'SOS', 'SRD', 'SSP', 'STN', 'SVC', 'SYP', 'SZL',
        'THB', 'TJS', 'TMT', 'TND', 'TOP', 'TRY', 'TTD', 'TWD', 'TZS', 'UAH', 'UGX', 'USD', 'UYU', 'UZS', 'VED', 'VES',
        'VND', 'VUV', 'WST', 'XAF', 'XCD', 'XCG', 'XOF', 'XPF', 'YER', 'ZAR', 'ZMW', 'ZWG',
    ];

    /** Simbol yang lebih dikenal di Indonesia daripada simbol CLDR. */
    private const SIMBOL = ['IDR' => 'Rp', 'USD' => 'US$', 'MYR' => 'RM', 'SGD' => 'S$', 'SAR' => 'SR'];

    /** @var array<string, MataUang>|null */
    private ?array $semua = null;

    /** @return array<string, MataUang> kode => mata uang, urut menurut nama */
    public function semua(): array
    {
        if ($this->semua !== null) {
            return $this->semua;
        }
        $hasil = [];
        foreach (self::BERLAKU as $kode) {
            $nama = Currencies::exists($kode) ? Currencies::getName($kode, 'id') : $kode;
            $hasil[$kode] = new MataUang(
                $kode,
                self::hurufAwal($nama),
                self::SIMBOL[$kode] ?? (Currencies::exists($kode) ? Currencies::getSymbol($kode, 'id') : $kode),
                Currencies::exists($kode) ? Currencies::getFractionDigits($kode) : 2,
            );
        }
        uasort($hasil, static fn (MataUang $a, MataUang $b): int => strcasecmp($a->nama, $b->nama));

        return $this->semua = $hasil;
    }

    /** @return array<string, MataUang> mata uang UMUM dulu, lalu sisanya menurut nama */
    public function untukPemilih(): array
    {
        $semua = $this->semua();
        $umum  = [];
        foreach (self::UMUM as $k) {
            if (isset($semua[$k])) {
                $umum[$k] = $semua[$k];
            }
        }

        return $umum + $semua;
    }

    public function ada(string $kode): bool
    {
        return isset($this->semua()[strtoupper($kode)]);
    }

    public function info(string $kode): ?MataUang
    {
        return $this->semua()[strtoupper($kode)] ?? null;
    }

    private static function hurufAwal(string $nama): string
    {
        return mb_strtoupper(mb_substr($nama, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($nama, 1, null, 'UTF-8');
    }
}
