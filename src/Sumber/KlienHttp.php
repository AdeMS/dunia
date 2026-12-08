<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Sumber;

interface KlienHttp
{
    /** @return array{status: int, isi: string} status 0 bila tidak terhubung */
    public function ambil(string $url): array;
}
