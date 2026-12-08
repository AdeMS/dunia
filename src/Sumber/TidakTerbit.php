<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Sumber;

/**
 * Sumber menjawab dengan baik, tetapi tidak punya kurs untuk tanggal itu (Sabtu, Minggu, atau hari libur). Bukan
 * galat: pembaca kurs memakai kurs hari kerja sebelumnya.
 */
final class TidakTerbit extends GagalAmbil
{
}
