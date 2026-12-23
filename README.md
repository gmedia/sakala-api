# Sakala API

Sakala API adalah control plane API-first untuk platform deployment open-source Sakala. Repository ini mengelola kontrak aplikasi, autentikasi first-party, metadata project dan deployment, komunikasi agent, queue, event, serta integrasi provider.

## Batas Tanggung Jawab

- `sakala-console`: antarmuka Svelte/SvelteKit di `app.sakala.dev`.
- `sakala-api`: Laravel API/control plane di `api.sakala.dev`.
- `sakala-agent`: executor runtime berbasis Rust.
- `sakala-infra`: playground dan kontrak local runtime.
- `sakala-landing`: landing page dan dokumentasi publik.

API tidak merender UI dan tidak bergantung pada Inertia atau Fortify. Browser first-party nantinya menggunakan Sanctum SPA cookie authentication, dengan cookie session yang host-only di host API supaya tidak terkirim ke aplikasi pengguna (lihat [Autentikasi](docs/AUTHENTICATION.md#cookie-dan-aplikasi-pengguna)). Agent dan machine client akan memakai bearer token terpisah.

## Stack

- PHP 8.5 dan Laravel 13
- PostgreSQL, Valkey (kompatibel Redis) untuk cache dan Reverb scaling, queue database
- Laravel Sanctum, GitHub App, dan Reverb
- Scramble untuk dokumentasi OpenAPI 3.1
- Pest, Pint, Larastan, dan Laravel Boost
- Laravel Sail untuk runtime lokal

## Quickstart

```bash
cp .env.example .env
composer install
php artisan key:generate
./vendor/bin/sail up -d
./vendor/bin/sail artisan migrate
```

Untuk menambahkan fixture development yang aman dijalankan ulang:

```bash
./vendor/bin/sail artisan db:seed
```

Pastikan host lokal `api.sakala.localhost` dan `app.sakala.localhost` mengarah ke loopback. Endpoint awal tersedia di `http://api.sakala.localhost:8000/api/v1`.

Dokumentasi interaktif tersedia di `http://api.sakala.localhost:8000/docs/api` dan spesifikasi OpenAPI di `/docs/api.json`.

## Container Image

`Dockerfile` menyediakan dua target production yang sengaja dipisahkan:

- `app`: PHP-FPM untuk Laravel API pada port `9000`.
- `web`: Nginx yang hanya melayani `public/` pada port `8080` dan meneruskan PHP ke hostname internal `api:9000`.

Keduanya mendukung penggantian container API tanpa jeda. Nginx me-resolve `api` ke semua container API yang sedang jalan setiap detik, lalu mencoba container lain kalau satu menolak koneksi atau tidak menjawab dalam satu detik. PHP-FPM yang dihentikan dengan `SIGQUIT` langsung menolak koneksi baru dan menyelesaikan request yang sedang berjalan selama paling lama 25 detik (`docker/php/php-fpm.d/zz-sakala.conf`). Urutan penggantiannya ada di `scripts/lib/rollout.sh` repository `sakala-deployment`.

Contoh build lokal:

```bash
docker build --target app -t sakala-api:local .
docker build --target web -t sakala-api-web:local .
```

Image tidak memuat `.env`, secret, database, Valkey/Redis, migrasi otomatis, queue worker, atau Reverb. Repository deployment nantinya menyediakan environment runtime, jaringan internal, proses migrasi satu-kali, serta service tambahan hanya ketika memang dibutuhkan oleh fitur yang berjalan.

Setelah migrasi pertama di server, buat, promosikan, atau turunkan admin dengan `php artisan user:admin <email>` di container API. Setiap perubahan dicatat di audit log. Opsi dan perilakunya ada di [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md#akun-admin).

## Perintah

```bash
composer dev          # HTTP server tanpa Docker
composer queue        # queue worker lokal
composer reverb       # WebSocket server
composer lint         # format source
composer analyse      # static analysis
composer docs:analyse # validasi hasil generasi OpenAPI
composer docs:export  # export spesifikasi ke api.json
composer test         # test suite
composer check        # lint check + analysis + tests
composer audit        # security advisories
```

Padanan Sail tersedia melalui `make up`, `make test`, dan target lain di `Makefile`.

## Dokumentasi

- [Arsitektur](ARCHITECTURE.md)
- [Konfigurasi](docs/CONFIGURATION.md)
- [Konvensi API](docs/API_CONVENTIONS.md)
- [Database](docs/DATABASE.md)
- [Dokumentasi OpenAPI](docs/OPENAPI.md)
- [Autentikasi](docs/AUTHENTICATION.md)
- [Agent API](docs/AGENT_API.md)
- [Development](docs/DEVELOPMENT.md)
- [Kesehatan Platform](docs/PLATFORM_HEALTH.md)
- [Metering Pemakaian](docs/USAGE_METERING.md)
- [Laporan Penyalahgunaan dan Banding](docs/ABUSE.md)
- [Kebijakan Retensi Log](docs/LOG_RETENTION.md)
- [Email](docs/EMAIL.md)
- [Security](SECURITY.md)

Sakala API menggunakan Apache License 2.0. GMEDIA mendukung Sakala sebagai founding sponsor dan initial infrastructure supporter; lihat [governance](GOVERNANCE.md) dan [sponsor](SPONSORS.md).
