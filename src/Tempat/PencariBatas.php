<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Tempat;

/**
 * Pencari batas wilayah (kota, kabupaten, provinsi, kecamatan, ...) menurut namanya, misalnya untuk menggambar region
 * dari nama wilayah. Batas dari OpenStreetMap: belum tentu sama persis dengan batas resmi pemerintah.
 */
interface PencariBatas
{
    /**
     * Wilayah yang cocok dengan nama itu, yang punya batas (Polygon atau MultiPolygon), wilayah administrasi dulu.
     *
     * @return list<array{nama: string, keterangan: string, jenis: string, geometri: array<string, mixed>}>
     * @throws GagalTempat
     */
    public function batas(string $nama): array;
}
