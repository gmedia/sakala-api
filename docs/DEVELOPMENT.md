# Development

## Sail

```bash
cp .env.example .env
composer install
php artisan key:generate
./vendor/bin/sail up -d
./vendor/bin/sail artisan migrate
```

Services: API `:8000`, PostgreSQL `:5432`, Valkey `:6379` (diakses lewat client Redis Laravel, `REDIS_HOST=valkey`), Mailpit UI `:8025`, dan port Reverb `:8081`. Jalankan worker/Reverb pada terminal terpisah saat dibutuhkan.

### Upgrade checkout lama dari Redis ke Valkey

Runtime lokal sebelumnya memakai service `redis`. `.env.example` sudah menunjuk ke Valkey, tetapi `.env` yang sudah ada tidak berubah otomatis dan container Redis lama menjadi *orphan* yang tidak dihapus `sail down` biasa — bila masih hidup ia menahan port `6379` sehingga Valkey gagal start. Setelah menarik perubahan ini:

1. Ubah `.env`: `REDIS_HOST=valkey`.
2. Bila `FORWARD_REDIS_PORT` pernah dikustom, ganti namanya menjadi `FORWARD_VALKEY_PORT` (nilai sama).
3. `./vendor/bin/sail down --remove-orphans` untuk menghentikan dan menghapus container Redis lama.
4. `./vendor/bin/sail up -d`.
5. Volume `sail-redis` hanya berisi cache dan boleh dihapus: `docker volume rm sakala-api_sail-redis` (nama prefix mengikuti nama direktori project; lihat `docker volume ls`).

## Akun admin

Endpoint admin hanya menerima akun dengan role `admin`: `/api/v1/admin/*` (stop, suspend, dan unsuspend proyek, metrik pilot, usage signal) dan `/api/agent/v1/agents/*` (daftar, rotate, revoke, drain, dan cleanup node). Console belum punya halaman admin, jadi endpoint ini dipanggil lewat API dengan session akun admin. Registrasi publik selalu membuat role `user`, jadi admin dibuat, dipromosikan, atau diturunkan lewat Artisan, bukan tinker:

```bash
# Promosikan akun yang sudah terdaftar (lewat form, GitHub, atau Google)
php artisan user:admin dosen@kampus.ac.id --reason="Maintainer baru"

# Buat akun admin baru; kata sandi dan alasan ditanyakan di terminal
php artisan user:admin ops@kampus.ac.id --create --name="Tim Ops"

# Tanpa terminal interaktif (skrip, CI): kata sandi acak dicetak sekali
php artisan user:admin ops@kampus.ac.id --create --generate-password --reason="Bootstrap server" --no-interaction

# Turunkan admin menjadi user biasa
php artisan user:admin dosen@kampus.ac.id --demote --reason="Selesai bertugas"
```

Perilakunya sengaja konservatif:

- Tanpa `--create`, email yang belum terdaftar ditolak, jadi salah ketik tidak membuat akun baru.
- Akun yang sudah ada hanya diubah role-nya. Kata sandi dan metode login-nya tidak disentuh. Menjalankan ulang pada akun yang sudah admin (atau `--demote` pada akun yang bukan admin) tidak mengubah apa pun dan tidak menulis audit.
- `--demote` menolak admin terakhir, sama seperti API admin (`LAST_ADMIN`). Berbeda dengan API, perintah ini boleh menurunkan akun mana pun, karena operator server tidak login sebagai akun tertentu. `--demote` tidak bisa digabung dengan `--create`, `--name`, atau `--generate-password`.
- Akun baru langsung terverifikasi emailnya, karena operator yang menjamin alamatnya. Persetujuan syarat dan onboarding tetap ditanyakan saat login pertama.
- Kata sandi mengikuti aturan yang sama dengan registrasi (minimal 8 karakter). Kata sandi dari `--generate-password` hanya muncul sekali di output, jadi simpan saat itu juga, atau ganti setelah login.

Setiap perubahan ditulis ke `audit_events`, seperti perubahan peran lewat API admin. Promosi dan penurunan mencatat `user.role_changed`, pembuatan akun mencatat `user.admin_created`. Pelakunya `actor_type` `system` dengan `actor_id` `cli`, jadi muncul di `GET /api/v1/admin/audit-events?actor_type=system&actor_id=cli`. Metadata berisi `reason`, `reason_provided`, `from` dan `to` (role lama dan baru, `from` bernilai `null` untuk akun baru), serta `os_user`, yaitu user sistem operasi yang menjalankan perintah (dari `posix_getpwuid`, atau `uid:<angka>` bila user itu tidak punya entri di `/etc/passwd`, yang umum di container). Email, kata sandi, alamat IP, dan user agent tidak dicatat.

Alasan diambil dari `--reason` (maks. 500 karakter). Bila tidak diberikan dan perintah berjalan di terminal, alasan ditanyakan dan tidak boleh kosong. Hanya run non-interaktif (`--no-interaction`, atau stdin bukan TTY) yang boleh tanpa alasan; audit-nya lalu mencatat `reason` kosong dan `reason_provided: false`.

Dengan Sail, ganti `php artisan` dengan `./vendor/bin/sail artisan`. Di server, jalankan lewat container API, misalnya `docker compose exec api php artisan user:admin ...`.

Selama `SAKALA_TWO_FACTOR_ENABLED` menyala, admin yang belum mendaftar verifikasi dua langkah belum bisa memakai route admin; perintah ini mengatakannya setelah mengangkat atau membuat akun. Admin satu-satunya yang kehilangan perangkatnya dipulihkan dengan `php artisan user:reset-two-factor <email> --reason="..."` ([Menyalakan di production](AUTHENTICATION.md#menyalakan-di-production)).

### Output JSON

Untuk skrip (installer self-host, otomasi), tambahkan `--json`. Perintah lalu mencetak **tepat satu baris JSON** ke stdout, diakhiri satu newline, tanpa teks lain di stdout. Dengan `--json` perintah tidak pernah bertanya: alasan diambil dari `--reason` (atau kosong, seperti run non-interaktif), dan akun baru wajib memakai `--generate-password`. Ini kontrak stabil: field dan kode error boleh bertambah, tetapi yang sudah ada tidak diganti nama, dihapus, atau diubah tipenya.

```bash
php artisan user:admin ops@kampus.ac.id --create --generate-password --reason="Bootstrap server" --json
```

Exit code `0` berarti berhasil, termasuk saat tidak ada yang perlu diubah. Barisnya:

```json
{"email":"ops@kampus.ac.id","username":"ops","role":"admin","created":true,"changed":true,"password":"Zx8#example-not-real-24"}
```

| Field | Tipe | Arti |
| --- | --- | --- |
| `email` | string | Email akun, dinormalkan (huruf kecil, tanpa spasi). |
| `username` | string | Username akun. |
| `role` | `"admin"` \| `"user"` | Role akun setelah perintah selesai. `user` hanya setelah `--demote`. |
| `created` | boolean | `true` bila akun baru dibuat oleh run ini. |
| `changed` | boolean | `true` bila run ini membuat akun atau mengubah role-nya (dan menulis audit). `false` bila akun sudah dalam role tujuan. |
| `password` | string \| `null` | Selalu ada. Berisi kata sandi acak (24 karakter) hanya bila run ini membuat akun dengan `--generate-password`; selain itu `null`. Hanya muncul di baris ini, tidak pernah di log atau audit, jadi simpan saat itu juga. |

Contoh akun yang sudah admin, dijalankan ulang:

```json
{"email":"ops@kampus.ac.id","username":"ops","role":"admin","created":false,"changed":false,"password":null}
```

Exit code `1` berarti tidak ada yang berubah. Barisnya berisi `error.code` (stabil, untuk dibaca skrip) dan `error.message` (teks bahasa Inggris untuk manusia, boleh berubah):

```json
{"error":{"code":"user_not_found","message":"No user has the email typo@kampus.ac.id. Check the address, or pass --create to create a new admin account."}}
```

| `error.code` | Arti |
| --- | --- |
| `invalid_email` | Argumen email bukan alamat yang valid. |
| `invalid_options` | `--demote` digabung dengan `--create`, `--name`, atau `--generate-password`. |
| `user_not_found` | Tidak ada akun dengan email itu, dan `--create` tidak diberikan (atau memakai `--demote`). |
| `password_required` | Akun baru tanpa `--generate-password`. `--json` tidak pernah menanyakan kata sandi. |
| `reason_invalid` | `--reason` lebih dari 500 karakter. |
| `last_admin` | `--demote` pada admin terakhir. |

Kegagalan yang tidak terduga (misalnya database tidak bisa dihubungi) keluar dengan exit code bukan `0` dan bisa tanpa baris JSON; pesannya ada di stderr. Jadi periksa exit code lebih dulu, lalu baca stdout, misalnya `password=$(... --json | jq -r '.password // empty')`. Bentuk ini dikunci oleh `tests/Feature/Console/MakeAdminUserJsonOutputTest.php`, yang juga memeriksa contoh JSON di bagian ini.

## Scheduler

Beberapa proses control plane berjalan lewat scheduler Laravel (`agent:assign-commands`, `agent:expire-commands`, `agent:mark-offline-nodes`, `edge:check-health`, `platform:heartbeat`, prune/usage signals). Jalankan `php artisan schedule:work` (atau `sail artisan schedule:work`) di terminal terpisah saat menguji alur agent secara lokal.

## Tanpa Docker

Sesuaikan host PostgreSQL/Valkey (atau Redis)/Mail di `.env`, lalu jalankan `composer dev`. PHP extension yang dibutuhkan harus tersedia pada host.

## Quality

```bash
composer lint
composer analyse
composer docs:analyse
composer test
composer audit --locked
```

Dokumentasi API lokal tersedia di `/docs/api`. Jalankan `composer docs:export` untuk menghasilkan `api.json`; file export bersifat generated dan tidak di-commit.

Test memakai SQLite in-memory agar cepat dan terisolasi (`composer test`). CI juga menjalankan suite yang sama di PostgreSQL (job `quality-pgsql`), jadi test tidak boleh bergantung pada kelonggaran SQLite (mis. presisi detik pada timestamp, `DROP TABLE` tanpa memperhatikan foreign key).

Test concurrency multi-sesi (`FOR UPDATE`, `lock_timeout`, proses paralel) berada di `tests/Feature/Concurrency`, group Pest `concurrency`. Mereka tidak memakai `RefreshDatabase` — baris harus ter-commit agar terlihat sesi kedua — sehingga skema dibuat ulang (`migrate:fresh`) sebelum tiap test dan group ini **dikecualikan** dari `composer test`. Jalankan terpisah di PostgreSQL:

```bash
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_DATABASE=sakala_test DB_USERNAME=sail DB_PASSWORD=password \
  composer test:concurrency
```

Di luar PostgreSQL group ini otomatis `skipped` — dan `phpunit.xml` memaksa SQLite in-memory, sehingga perintah `sail artisan test` biasa **tidak** menjalankannya. Dengan Sail, override koneksi secara eksplisit ke database `testing` yang dibuat Sail (jangan arahkan ke database development, karena `migrate:fresh` menghapus isinya):

```bash
sail exec -e DB_CONNECTION=pgsql -e DB_HOST=pgsql -e DB_DATABASE=testing \
  -e DB_USERNAME=sail -e DB_PASSWORD=password laravel.test composer test:concurrency
```

Output yang benar menampilkan semua test `passed`; bila semuanya `skipped` berarti koneksi PostgreSQL belum terpasang.

## Realtime Lokal

`BROADCAST_CONNECTION=log` adalah default yang tidak butuh apa pun, tetapi console tidak menerima event realtime. Untuk realtime, set `BROADCAST_CONNECTION=reverb`, isi `REVERB_APP_ID`, `REVERB_APP_KEY`, dan `REVERB_APP_SECRET`, lalu jalankan `composer reverb` dan `composer queue`. Di console, `PUBLIC_REVERB_PORT` harus sama dengan port yang terbuka di host: `8080` secara default, baik lewat `composer reverb` maupun Sail (`FORWARD_REVERB_PORT`). File `.env` lama yang masih berisi `FORWARD_REVERB_PORT=8081` perlu disamakan.

## Menjalankan Suite di PostgreSQL

`phpunit.xml` menaikkan `memory_limit` test ke 2G, jadi `composer test` tidak lagi berhenti pada batas 128M bawaan PHP. Jalankan suite pada database kosong yang dibuat khusus, bukan database development.

Grup `concurrency` meng-commit baris dan menjalankan `migrate:fresh`. Karena itu `tests/Pest.php` mereset status migrasi setelah tiap test di grup ini, sehingga `pest` tanpa `--exclude-group` tetap aman. Jangan menjalankan dua suite bersamaan pada database yang sama.
