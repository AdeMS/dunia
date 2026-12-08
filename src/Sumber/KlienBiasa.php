<?php

declare(strict_types=1);

namespace AdeMS\Dunia\Sumber;

/** GET lewat curl (bila ada) atau file_get_contents, dengan batas waktu dan nama klien yang jujur. */
final class KlienBiasa implements KlienHttp
{
    public const AGEN = 'Dunia-AdeMS/1.0 (+https://github.com/AdeMS/dunia)';

    public function __construct(private readonly int $batasWaktu = 20)
    {
    }

    public function ambil(string $url): array
    {
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            curl_setopt_array($c, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => $this->batasWaktu,
                CURLOPT_CONNECTTIMEOUT => min(10, $this->batasWaktu),
                CURLOPT_USERAGENT      => self::AGEN,
                CURLOPT_HTTPHEADER     => ['Accept: application/json, text/xml;q=0.9, */*;q=0.5'],
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
            ]);
            $isi    = curl_exec($c);
            $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);

            return ['status' => $isi === false ? 0 : $status, 'isi' => is_string($isi) ? $isi : ''];
        }

        $konteks = stream_context_create(['http' => ['timeout' => $this->batasWaktu, 'user_agent' => self::AGEN, 'ignore_errors' => true]]);
        $isi     = @file_get_contents($url, false, $konteks);
        $status  = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        return ['status' => $isi === false ? 0 : $status, 'isi' => is_string($isi) ? $isi : ''];
    }
}
