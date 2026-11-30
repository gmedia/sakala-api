# Verifikasi Email Kampus

Akun yang membuktikan dirinya memegang email kampus mendapat profil batas "Kampus terverifikasi" di workspace pribadinya (ADR-025). Buktinya kode 6 digit yang dikirim ke alamat kampus lalu diketik di Console, bukan tautan, karena pemindai tautan di layanan email kampus bisa membuka tautan tanpa orangnya. Verifikasi berlaku 12 bulan, lalu ada masa tenggang 30 hari. Setelah itu profil dilepas dan database yang tidak muat di batas akun biasa dikunci oleh sapuan kuota yang sudah ada. Tidak ada yang dihapus otomatis.

Fitur ini hanya aktif bila `SAKALA_CAMPUS_VERIFICATION_ENABLED=true` (default mati). Selama mati, semua endpoint di bawah dijawab `404`, `institutions:sweep-verifications` tidak melakukan apa-apa, dan profil yang sudah terpasang tetap terpasang: pencabutannya menunggu flag menyala lagi atau admin melepasnya. Production menunggu pemberitahuan privasi v4 berlaku.

## Menyalakan

1. Pasang profilnya sekali: `php artisan institutions:install-campus-profile --reason="..."`. Perintah ini membuat profil "Kampus terverifikasi" dengan angka keputusan 30 November 2026: 1 database terkelola, total 256 MB, Valkey 0, bucket 0, dan field lain `null` (mengikuti akun biasa). Menjalankannya lagi tidak mengubah apa pun, termasuk angka yang sudah diubah admin. Profil ini ditandai `limit_profiles.automatic_grant = 'campus_email'` dan diubah lewat halaman profil admin seperti profil lain.
2. Isi `SAKALA_CAMPUS_EMAIL_SUFFIXES` (hosted: `ac.id`) dan `SAKALA_CAMPUS_VERIFICATION_MAX_ACTIVE` (production awal `20`, staging `5`).
3. Nyalakan `SAKALA_CAMPUS_VERIFICATION_ENABLED=true`. Pengiriman email harus aktif (`SAKALA_EMAIL_DELIVERY_ENABLED`); di staging, `MAIL_MAILER=log` dengan `SAKALA_EMAIL_DELIVERY_ENABLED=true` mencetak kode ke log API tanpa mengirim email.

Tanpa profil terpasang, permintaan kode dijawab `503 CAMPUS_VERIFICATION_UNAVAILABLE` sebelum email apa pun dikirim. Variabel lainnya ada di [Configuration](CONFIGURATION.md#aplikasi).

## Alamat yang diterima

1. Normalisasi: trim, huruf kecil, dipisah di `@` terakhir, host diubah ke ASCII (IDNA). Alamat yang ditolak aturan `email` Laravel (misalnya titik di akhir) dijawab `422` dengan `errors.email`.
2. Host diurai dengan bagian ICANN Public Suffix List (salinan di `resources/data`, parser yang sama dengan custom domain). Alamat diterima bila public suffix-nya, atau domain terdaftarnya, ada di `SAKALA_CAMPUS_EMAIL_SUFFIXES`, dan domain terdaftarnya ada. Jadi `x@ac.id`, `x@kampus.ac.id.contoh.com`, dan `x@kampusac.id` ditolak, sedangkan `x@mhs.kampus.ac.id` diterima. Entri berupa domain terdaftar (`kampus.ac.id`) membatasi instalasi ke satu kampus.
3. Institusi adalah domain terdaftar: `x@student.kampus.ac.id` dan `y@mhs.kampus.ac.id` sama-sama `kampus.ac.id`.
4. Blokir mencocokkan host dan setiap akhirannya, dari `SAKALA_CAMPUS_EMAIL_BLOCKED_DOMAINS` atau tabel `institution_domains` yang diatur admin. Memblokir `alumni.kampus.ac.id` tidak memblokir `kampus.ac.id`. Blokir menolak permintaan dan konfirmasi baru; klaim yang sudah `verified` tetap sampai berakhir atau dicabut admin.

Bentuk kanonik alamat adalah bagian lokal tanpa `+tag`, lalu `@host`. Satu bentuk kanonik hanya boleh aktif di satu akun.

## Status klaim

| Status | Arti | Alamat dipegang | Profil |
| --- | --- | --- | --- |
| `pending` | Kode sudah diminta, belum dikonfirmasi. Satu per akun; permintaan baru menggantinya | tidak | tidak berubah |
| `verified` | Kode benar. Berlaku sampai `verified_until` (12 bulan) | ya | dipasang, kecuali ada profil admin |
| `grace` | Lewat `verified_until`, atau dilepas pengguna. Berlaku sampai `grace_ends_at` (30 hari) | ya | tetap |
| `expired` | Tenggang habis. Alamat dikosongkan | tidak | dilepas bila dipasang verifikasi |
| `released` | Diganti klaim baru akun yang sama, di transaction yang sama | tidak | tidak berubah |
| `revoked` | Dicabut admin, tanpa tenggang. Alamat dikosongkan | tidak | dilepas bila dipasang verifikasi |

## Endpoint

Semua di bawah `/api/v1/auth`, butuh sesi (`auth:web`), dan tanpa ID di path: selalu akun yang sedang login. Pesan error berbahasa Indonesia; Console membaca `code`, seperti [Error Bisnis](API_CONVENTIONS.md#error-bisnis). `POST`, `POST confirm`, dan `DELETE` dibatasi `SAKALA_CAMPUS_VERIFICATION_RATE_LIMIT` per menit per akun (default 10, jawaban `429` bawaan Laravel).

| Method | Path | Body | Jawaban sukses | Error |
| --- | --- | --- | --- | --- |
| `GET` | `institution-verification` | – | `200` status | – |
| `POST` | `institution-verification` | `email` (string, wajib, maks 254) | `202` status | `422 CAMPUS_EMAIL_NOT_ELIGIBLE`, `422 CAMPUS_EMAIL_DOMAIN_BLOCKED`, `422 CAMPUS_VERIFICATION_FULL`, `429 CAMPUS_VERIFICATION_RATE_LIMITED` (dengan `retry_after_seconds`), `503 EMAIL_DELIVERY_UNAVAILABLE`, `503 CAMPUS_VERIFICATION_UNAVAILABLE`, `422` validasi `errors.email` |
| `POST` | `institution-verification/confirm` | `code` (string 6 digit; spasi dibuang) | `200` status | `422 CAMPUS_VERIFICATION_CODE_INVALID`, `409 CAMPUS_EMAIL_TAKEN`, `422 CAMPUS_EMAIL_DOMAIN_BLOCKED`, `422 CAMPUS_VERIFICATION_FULL`, `503 CAMPUS_VERIFICATION_UNAVAILABLE`, `422` validasi `errors.code` |
| `DELETE` | `institution-verification` | – | `200` status | – |

Semua jawaban sukses memakai bentuk status yang sama (`data`):

| Field | Tipe | Arti |
| --- | --- | --- |
| `status` | `none` \| `verified` \| `grace` \| `expired` \| `revoked` | Klaim yang berlaku atau terakhir berlaku; klaim aktif menang atas klaim berakhir yang lebih baru. Kode yang menunggu ada di `pending` |
| `email` | string \| null | Alamat yang terverifikasi; `null` untuk `none`, `expired`, dan `revoked` |
| `institution` | `{domain: string, name: string \| null}` \| null | Domain terdaftar, dan nama dari admin bila ada |
| `verified_at`, `verified_until`, `grace_ends_at`, `ended_at` | string ISO 8601 \| null | Garis waktu klaim. `grace_ends_at` terisi sejak `grace` |
| `revoked_reason` | string \| null | Alasan admin; hanya untuk `revoked` |
| `pending` | `{email, institution, code_sent_at, code_expires_at}` \| null | Kode yang menunggu diketik. Selama ini klaim aktif lama tetap berlaku |
| `profile_applied` | boolean | Profil kampus berlaku di workspace pribadi sekarang. `false` selama profil admin terpasang |
| `profile_source` | `admin` \| `institution` \| null | Siapa yang memasang profil workspace pribadi |

Aturan tiap endpoint:

- **Kirim kode** (`POST`). Penolakan terjadi sebelum apa pun disimpan atau dikirim. Kode berlaku 30 menit, disimpan sebagai HMAC-SHA256 berkunci `APP_KEY`, dan permintaan baru mengganti kode lama. Bila alamat sedang `verified` atau `grace` di akun lain, jawabannya tetap `202` dengan bentuk yang sama, klaim `pending` tetap dibuat tanpa kode, dan alamat itu menerima email pemberitahuan, bukan kode. Mengonfirmasinya selalu `CAMPUS_VERIFICATION_CODE_INVALID`. Email utama `.ac.id` tetap dikirimi kode.
- **Konfirmasi**. Satu jawaban untuk kode salah, kedaluwarsa, habis percobaan (5 per kode), dan tidak ada klaim `pending`. Percobaan salah tetap tercatat walaupun request gagal. Mengirim kode benar yang sama lagi setelah berhasil dijawab `200` dengan status sekarang, selama kode itu belum kedaluwarsa. `409 CAMPUS_EMAIL_TAKEN` hanya muncul bila akun lain mengonfirmasi alamat yang sama lebih dulu. Klaim aktif sebelumnya (ganti alamat atau perpanjangan) menjadi `released` di transaction yang sama, tanpa celah. Masa berlaku baru dihitung dari tanggal konfirmasi; API tidak membatasi kapan perpanjangan boleh dilakukan.
- **Lepas** (`DELETE`). Klaim `verified` langsung masuk `grace` 30 hari; profil tetap berlaku dan alamat tetap dipegang, supaya satu email tidak bisa dipindah-pindah untuk melipatgandakan kuota. Kode yang menunggu dibuang. Melepas lagi tidak mengubah apa pun.

Batas pengiriman email kode (`CampusCodeThrottle`), dihitung hanya saat email akan dikirim, termasuk email pemberitahuan alamat terpakai: 3 per jam per akun, 3 per 24 jam per alamat kanonik, 30 per jam per institusi, dan 200 per hari untuk seluruh instalasi. Semuanya bisa diubah lewat env.

`GET /api/v1/app/pilot-limits` memuat `campus_verification.enabled` dan `limit_profile.source` (`admin`, `institution`, atau `null`), supaya Console tahu kapan menampilkan tab Kampus dan dari mana profilnya.

## Profil dan admin yang menang

`workspaces.limit_profile_source` mencatat siapa yang memasang profil. Verifikasi hanya menyentuh workspace pribadi akunnya (dicari lewat `personal_user_id`), tidak pernah workspace tim.

| Kejadian | Workspace tanpa profil | Profil dari verifikasi | Profil dari admin |
| --- | --- | --- | --- |
| Verifikasi berhasil atau diperpanjang | profil kampus, sumber `institution` | tetap | tidak berubah |
| Admin memasang profil (termasuk profil kampus) | sumber `admin` | diganti, sumber `admin` | diganti, sumber `admin` |
| Admin melepas profil | – | – | profil kampus dipasang lagi bila akun punya klaim `verified` atau `grace`; kalau tidak, kosong |
| Tenggang habis, atau admin mencabut klaim | – | profil dilepas | tidak berubah |

Profil yang terpasang tanpa sumber (ditulis langsung, di luar `AssignLimitProfileAction`) dianggap profil admin. Migrasi mengisi `admin` untuk semua workspace yang sudah punya profil. Setiap perubahan tercatat sebagai `workspace.limit_profile_changed` dengan `source`.

Lima field dasar profil (`max_projects`, `max_active_containers`, `max_active_deployments`, `max_memory_mb`, `max_cpu_millis`) sekarang boleh `null`: nilainya mengikuti default tipe workspace, sama seperti workspace tanpa profil.

## Garis waktu dan penyapu

`institutions:sweep-verifications` berjalan setiap jam di satu server. Setiap langkah membaca ulang klaim di bawah row lock akun lalu klaim, dan mencatat hasilnya di klaim, jadi menjalankannya ulang atau dua kali bersamaan tidak mengirim apa pun dua kali.

1. Pengingat 30 dan 7 hari sebelum `verified_until`, ke email akun dan alamat kampus. Klaim yang sudah melewati kedua batas sekaligus mendapat satu pengingat.
2. `verified` yang lewat `verified_until` masuk `grace` sampai 30 hari setelah `verified_until`. Email dan notifikasi in-app ke akun.
3. `grace` yang lewat `grace_ends_at` menjadi `expired`: alamat dikosongkan, profil kampus dilepas bila dipasang verifikasi. `databases:enforce-storage-quota` (setiap menit) lalu mengunci database workspace yang tidak muat di batas tanpa profil: role `NOLOGIN`, backup tetap berjalan, kunci terbuka sendiri setelah verifikasi lagi. Email dan notifikasi in-app menyebut apakah database dikunci. Notifikasi kunci untuk kuota 0 berjudul "Database dikunci karena workspace tidak punya kuota database".
4. Klaim `pending` yang kodenya kedaluwarsa lebih dari 24 jam dihapus bersama alamatnya, dan hash kode klaim yang sudah dikonfirmasi dikosongkan setelah masa berlaku kodenya lewat.

Proyek yang memakai database tetap berjalan setelah database dikunci; aplikasinya gagal saat membuka koneksi.

## Admin

Semua di bawah `/api/v1/admin` (`can:admin`), `404` selama flag mati. Mutasi wajib `reason` dan tercatat di audit.

- `GET institution-verifications`: klaim semua akun, terbaru dulu, dengan `search` (alamat atau domain), `status`, `domain`, `user_id`, dan `stale` (`true`: `expired` atau `revoked` lebih dari 90 hari, untuk meninjau database yang masih terkunci; tidak ada hapus otomatis).
- `POST institution-verifications/{id}/revoke`: mencabut klaim `pending`, `verified`, atau `grace` tanpa tenggang. Profil kampus dilepas, pengguna menerima alasannya lewat email dan notifikasi. `409 INSTITUTION_VERIFICATION_NOT_ACTIVE` (dengan `status`) untuk klaim yang sudah berakhir.
- `GET institution-domains`, `POST institution-domains` (`domain`, `name`, `blocked`, `blocked_reason`; selalu `200`: domain yang sudah ada diubah di tempat, jadi aman dikirim ulang), `PATCH institution-domains/{id}` (`name`, `blocked`, `blocked_reason`). Membuka blokir mengosongkan alasannya.
- `GET users/{id}` memuat `campus_verification`: klaim aktif, atau klaim terbaru.
- Admin mendapat notifikasi in-app saat klaim aktif mencapai 80 % `SAKALA_CAMPUS_VERIFICATION_MAX_ACTIVE`, dan saat satu institusi mendapat 10 verifikasi baru dalam 24 jam.

## Audit dan privasi

Audit (`institution_verification.*`, subjek `institution_verification`) menyimpan ID akun, domain institusi, dan status, tidak pernah alamat email. Event: `requested` (dengan `address_in_use`), `verified` (dengan `renewal` dan `profile_applied`), `code_rejected` (percobaan kelima), `released`, `grace_started`, `reminded`, `expired`, `revoked`. Perubahan domain oleh admin tercatat sebagai `institution_domain.created` dan `institution_domain.updated`.

Alamat disimpan selama klaim `pending`, `verified`, atau `grace`, dan dikosongkan saat `expired`, `released`, atau `revoked`. Hash kode disimpan paling lama sampai masa berlaku kodenya lewat. Ekspor akun memuat klaim di `account.institution_verifications`, dan menghapus akun menghapus klaimnya lewat foreign key.

## Konkurensi

| Invariant | Ditegakkan oleh | Penulis |
| --- | --- | --- |
| Satu alamat kanonik aktif di satu akun | partial unique `institution_verifications_active_email_unique` (`canonical_email WHERE status IN ('verified','grace')`); konfirmasi yang kalah dijawab `409 CAMPUS_EMAIL_TAKEN` | konfirmasi |
| Satu klaim aktif per akun | partial unique `institution_verifications_active_user_unique` | konfirmasi (klaim lama dilepas dulu di transaction yang sama) |
| Satu klaim `pending` per akun | partial unique `institution_verifications_pending_user_unique`, dan row lock akun | kirim kode |
| Batas klaim aktif tidak terlewati | hitungan di bawah row lock profil kampus | konfirmasi |
| Percobaan kode tidak hilang | percobaan salah di-commit, error dilempar setelah transaction | konfirmasi |
| Penyapu idempoten | baca ulang di bawah row lock, kolom `reminded_*_days_at` dan status | penyapu |

Urutan lock di semua jalur campus: baris akun, klaim, workspace, lalu profil. `AssignLimitProfileAction` mengunci workspace lalu profil (shared), jadi urutannya searah. Test PostgreSQL ada di `tests/Feature/Concurrency/CampusVerificationLockingTest.php`.
