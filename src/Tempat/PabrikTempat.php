<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Tempat;

use Psr\Container\ContainerInterface;

/**
 * Membuat pencari tempat untuk modul lain (Kabel, Pasar, ...).
 *
 * Urutan: layanan PencariTempat::class di container (pencari sendiri), lalu Nominatim menurut pengaturan
 * 'dunia' => ['tempat' => [...]]:
 *
 *     'dunia' => ['tempat' => [
 *         'aktif'        => true,                                   // false = pencarian tempat dimatikan
 *         'alamat'       => 'https://nominatim.contoh.com/search',  // server Nominatim sendiri
 *         'alamat_balik' => 'https://nominatim.contoh.com/reverse', // bawaan diturunkan dari 'alamat'
 *         'negara'       => 'id',                                   // kode negara dipisah koma; '' = seluruh dunia
 *         'bahasa'       => 'id',
 *         'kontak'       => 'admin@contoh.com',                     // pengenal aplikasi untuk layanan luar
 *         'folder'       => '/path/ke/tembolok',                    // bawaan data/cache/dunia-tempat
 *     ]],
 *
 * Modul boleh memberi pengaturan tambahan yang menimpa pengaturan itu (mis. 'kabel' => ['tempat' => ...] lama).
 */
final class PabrikTempat
{
    /**
     * @param string $aplikasi nama aplikasi untuk User-Agent, mis. 'PasarAdeMS/1.2'
     * @param array<string, mixed> $tambahan pengaturan yang menimpa 'dunia' => ['tempat']
     * @param string|null $website nama host website ini (untuk kontak dan Referer bawaan)
     */
    public static function dari(ContainerInterface $c, string $aplikasi, array $tambahan = [], ?string $website = null): ?PencariTempat
    {
        if ($c->has(PencariTempat::class)) {
            $p = $c->get(PencariTempat::class);

            return $p instanceof PencariTempat ? $p : null;
        }
        $config = $c->has('config') ? $c->get('config') : [];
        $atur   = is_array($config) && is_array($config['dunia']['tempat'] ?? null) ? $config['dunia']['tempat'] : [];

        return self::buat($tambahan + $atur, $aplikasi, $website);
    }

    /** @param array<string, mixed> $atur */
    public static function buat(array $atur, string $aplikasi, ?string $website = null, ?string $folder = null): ?PencariTempat
    {
        if (($atur['aktif'] ?? true) === false) {
            return null;
        }
        $teks = static fn (string $k, string $bawaan): string => is_string($atur[$k] ?? null) ? trim($atur[$k]) : $bawaan;

        // Layanan luar mewajibkan aplikasi memperkenalkan diri: nama aplikasi, lalu kontak atau alamat website.
        $situs  = $website === null || $website === '' ? '' : 'https://' . $website . '/';
        $kontak = $teks('kontak', '') !== '' ? $teks('kontak', '') : $situs;
        $agen   = $aplikasi . ($kontak === '' ? '' : ' (' . preg_replace('/[^\x20-\x7E]|[()]/', '', $kontak) . ')');

        return new TempatTersimpan(
            new Nominatim(
                $teks('alamat', '') !== '' ? $teks('alamat', '') : Nominatim::ALAMAT,
                $agen,
                $teks('negara', 'id'),
                $teks('bahasa', '') !== '' ? $teks('bahasa', '') : 'id',
                $situs,
                8,
                null,
                $teks('alamat_balik', ''),
            ),
            $folder ?? ($teks('folder', '') !== '' ? rtrim($teks('folder', ''), '/') : getcwd() . '/data/cache/dunia-tempat'),
        );
    }
}
