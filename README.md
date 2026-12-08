# Dunia AdeMS

Data rujukan bersama untuk modul [Dapur AdeMS](https://github.com/AdeMS/dapur): **daftar mata uang** dan **kurs harian**.
Dipakai antara lain oleh [Uang AdeMS](https://github.com/AdeMS/uang) untuk akun dalam mata uang asing.

- **Daftar mata uang ISO 4217** yang masih berlaku (156 mata uang) dengan nama bahasa Indonesia, simbol, dan jumlah
  angka desimal. Datanya dari [Unicode CLDR](https://cldr.unicode.org/) lewat paket
  [symfony/intl](https://symfony.com/doc/current/components/intl.html) (lisensi MIT), jadi tidak butuh database.
- **Kurs harian** semua mata uang terhadap rupiah, disimpan di database tersendiri, dari dua sumber otomatis:
  1. **Bank Indonesia**: kurs transaksi BI (sekitar 25 mata uang) lewat layanan web
     [wskursbi.asmx](https://www.bi.go.id/biwebservice/wskursbi.asmx). Yang disimpan adalah **kurs tengah**
     = (kurs jual + kurs beli) / 2, per 1 satuan (JPY ditulis BI per 100 yen, disimpan per 1 yen).
  2. **[Frankfurter](https://frankfurter.dev)**: kurs acuan Bank Sentral Eropa (sekitar 30 mata uang utama), sebagai
     cadangan bila BI tidak menjawab dan untuk mata uang yang tidak ada di BI.

  Keduanya terbit setiap hari kerja; Sabtu, Minggu, dan hari libur memakai kurs hari kerja sebelumnya. Kurs antara dua
  mata uang lain dihitung lewat rupiah.

  Layanan web BI adalah layanan lama yang tidak didokumentasikan resmi dan kadang menolak akses. Karena itu Dunia hanya
  meminta **satu kali per tanggal** (tanggal yang sudah tersimpan tidak diminta lagi kecuali `--ulang`), memakai nama
  klien yang jujur, dan tetap berjalan
  dengan Frankfurter bila BI menolak.

## Kenapa database tersendiri?

Kurs adalah data rujukan yang sama untuk semua instalasi (tes dan live) dan hanya ditulis oleh satu jadwal tugas.
Menyimpannya di database tersendiri membuat website cukup punya hak **baca**, dan tes tidak perlu mengambil kurs
sendiri. Karena PostgreSQL tidak bisa menggabungkan tabel dari dua database dalam satu query, Dunia membuka koneksi
kedua ([laminas-db Adapter](https://docs.laminas.dev/laminas-db/adapter/)) dan perhitungan kurs dikerjakan di PHP.

## Pemasangan

1. Tambahkan paket di `composer.local.json` inti Dapur: `"adems/dunia": "^1.0"`, lalu `composer update`.
2. Buat database dan akunnya, mis. di PostgreSQL:

   ```sql
   CREATE ROLE akun_penulis LOGIN PASSWORD '...';
   CREATE DATABASE nama_database_dunia OWNER akun_penulis ENCODING 'UTF8' TEMPLATE template0;
   GRANT CONNECT ON DATABASE nama_database_dunia TO akun_baca;
   -- tersambung ke nama_database_dunia:
   GRANT USAGE ON SCHEMA public TO akun_baca;
   ALTER DEFAULT PRIVILEGES FOR ROLE akun_penulis IN SCHEMA public GRANT SELECT ON TABLES TO akun_baca;
   ```

3. Salin `vendor/adems/dunia/config/dunia.local.php.dist` ke `config/autoload/dunia.local.php` dan isi koneksinya.
4. Pasang tabelnya, lalu ambil kurs beberapa hari terakhir:

   ```bash
   vendor/bin/dunia pasang
   vendor/bin/dunia kurs --hari=31
   vendor/bin/dunia info
   ```

5. Jadwalkan pengambilan kurs sekali sehari (cron), sesudah kurs acuan terbit (sekitar pukul 22.00 WIB). `--hari=7`
   mengisi hari yang terlewat bila server sempat mati:

   ```
   30 22 * * * cd /path/ke/dapur && php vendor/bin/dunia kurs --hari=7 >> data/log/kurs.log 2>&1
   ```

Modul yang memakai Dunia menyertakan `AdeMS\Dunia\ConfigProvider` (layanan `DaftarMataUang` dan `Kurs`). Tabel Dunia
sengaja **tidak** ikut `php dapur pasang`, karena tidak berada di database website.

## Perintah

| Perintah | Kegunaan |
|---|---|
| `vendor/bin/dunia info` | pengaturan, tanggal kurs terbaru, contoh kurs |
| `vendor/bin/dunia pasang [--periksa] [--ya]` | membuat tabel di database Dunia (koneksi penulis) |
| `vendor/bin/dunia kurs [--tanggal=YYYY-MM-DD] [--hari=N] [--ulang]` | mengambil dan menyimpan kurs (paling banyak 31 hari); tanggal yang sudah tersimpan dilewati kecuali `--ulang` |
| `vendor/bin/dunia hitung <jumlah> <dari> <ke> [--tanggal=YYYY-MM-DD]` | mis. `hitung 100 USD IDR` |

## Pemeriksaan server

Dengan [adems/dapur-database](https://github.com/AdeMS/dapur-database) 1.2 dan Dapur AdeMS 2.15, perintah
`php dapur periksa` ikut memeriksa Dunia di website yang memuat modul ini:

- `'dunia' => ['database']` sudah diatur (tanpa itu, peringatan: konversi hanya memakai kurs manual);
- database kurs bisa disambungkan dan tabel kurs sudah dipasang (`vendor/bin/dunia pasang`);
- kurs terbaru tidak lebih tua dari 5 hari (akhir pekan dan libur panjang tidak ada kurs baru); bila lebih tua,
  kemungkinan jadwal tugas `dunia kurs` tidak berjalan;
- setiap sumber di `'sumber'` punya kurs yang tidak lebih tua dari 10 hari; sumber yang tertinggal mungkin menolak
  permintaan atau berubah alamat.

## Memakai di modul lain

```php
$kurs = $container->get(AdeMS\Dunia\Kurs::class);
$kurs->tersedia();                                   // false bila database Dunia belum diatur
$kurs->nilai('USD', 'IDR', '2026-12-04');            // rupiah untuk 1 USD pada atau sebelum tanggal itu
$kurs->ubah(10_000, 'USD', 'IDR');                   // jumlah dalam perseratus satuan (sen), hasilnya juga sen

$mataUang = $container->get(AdeMS\Dunia\DaftarMataUang::class);
$mataUang->info('JPY');                              // MataUang: kode, nama 'Yen Jepang', simbol, desimal
$mataUang->untukPemilih();                           // mata uang yang sering dipakai dulu
```

Kurs untuk satu tanggal adalah kurs terakhir **pada atau sebelum** tanggal itu, jadi hari libur memakai kurs hari kerja
sebelumnya. Bila satu tanggal punya beberapa sumber, urutannya `manual`, lalu `bi`, lalu `frankfurter`. Sumber yang
diambil `dunia kurs` bisa dipilih lewat `'dunia' => ['sumber' => ['bi', 'frankfurter']]`.

## Lisensi

BSD 3-Clause. Lihat [LICENSE.md](LICENSE.md).
