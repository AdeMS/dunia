<?php

declare(strict_types=1);

namespace AdeMS\Dunia;

use Psr\Container\ContainerInterface;
use RuntimeException;

final class PabrikLayanan
{
    public function __invoke(ContainerInterface $c, string $nama): object
    {
        return match ($nama) {
            Pengaturan::class     => new Pengaturan(is_array($c->get('config')['dunia'] ?? null) ? $c->get('config')['dunia'] : []),
            DaftarMataUang::class => new DaftarMataUang(),
            Kurs::class           => new Kurs($c->get(Pengaturan::class)->adapterBaca(), $c->get(Pengaturan::class)->tabel),
            default               => throw new RuntimeException("Layanan Dunia tidak dikenal: {$nama}"),
        };
    }
}
