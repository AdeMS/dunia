<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Tempat;

use RuntimeException;

/** Pencarian tempat gagal (layanan tidak terjangkau, dibatasi, atau jawabannya tidak terbaca). */
final class GagalTempat extends RuntimeException
{
}
