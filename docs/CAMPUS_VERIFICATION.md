# Verifikasi Email Kampus

Akun yang membuktikan dirinya memegang email kampus mendapat profil batas "Kampus terverifikasi" di workspace pribadinya (ADR-025). Buktinya kode 6 digit yang dikirim ke alamat kampus lalu diketik di Console, bukan tautan, karena pemindai tautan di layanan email kampus bisa membuka tautan tanpa orangnya. Satu pengecualian, di balik flag sendiri: [akun yang mendaftar dengan email kampus](#pendaftaran-dengan-email-kampus). Verifikasi berlaku 12 bulan, lalu ada masa tenggang 30 hari. Setelah itu profil dilepas dan database yang tidak muat di batas akun biasa dikunci oleh sapuan kuota yang sudah ada. Tidak ada yang dihapus otomatis.

Fitur ini hanya aktif bila `SAKALA_CAMPUS_VERIFICATION_ENABLED=true` (default mati). Selama mati, semua endpoint di bawah dijawab `404`, `institutions:sweep-verifications` tidak melakukan apa-apa, dan profil yang sudah terpasang tetap terpasang: pencabutannya menunggu flag menyala lagi atau admin melepasnya. Production menunggu pemberitahuan privasi v4 berlaku.

## Menyalakan

1. Pasang profilnya sekali: `php artisan institutions:install-campus-profile --reason="..."`. Perintah ini membuat profil "Kampus terverifikasi" dengan angka keputusan 30 November 2026: 1 database terkelola, total 256 MB, Valkey 0, bucket 0, dan field lain `null` (mengikuti akun biasa). Menjalankannya lagi tidak mengubah apa pun, termasuk angka yang sudah diubah admin. Profil ini ditandai `limit_profiles.automatic_grant = 'campus_email'` dan diubah lewat halaman profil admin seperti profil lain.

   Angka profil ini tetap, tidak mengikuti setelan instalasi, jadi bisa lebih kecil dari batas akun biasa. Contohnya instalasi yang tidak mengisi `SAKALA_DATABASE_DEFAULT_*` (staging, self-host): akun biasa mendapat 2 database dan 512 MB dari bawaan kode, sehingga verifikasi kampus justru menurunkannya menjadi 1 database dan 256 MB. Karena itu perintah ini menolak memasang profil bila batas akun biasa (workspace pribadi tanpa profil, dibaca dari `PilotRuntimeLimitService` yang sama dengan runtime) lebih besar di salah satu field: database, penyimpanan database, Valkey, memori Valkey, bucket, penyimpanan bucket, atau field dasar yang diisi profil. Pesannya menyebut field, angka bawaan, dan angka profil, dan tidak ada yang berubah. Cara mengatasinya:

   - Samakan atau turunkan batas akun biasa lewat env: `SAKALA_DATABASE_DEFAULT_MAX_COUNT` dan `SAKALA_DATABASE_DEFAULT_MAX_STORAGE_MB` (production memakai `0`), `SAKALA_VALKEY_DEFAULT_*`, atau `SAKALA_BUCKET_DEFAULT_*`, lalu jalankan lagi.
   - Atau pasang dengan `--force` (peringatan dan daftar field tetap dicetak), lalu naikkan angka profil di halaman profil admin.

   Bila profil sudah terpasang, perintah ini tetap tidak mengubahnya, tetapi mencetak peringatan yang sama kalau angkanya di bawah batas akun biasa. Perilaku runtime tidak berubah: workspace dengan profil kampus memakai angka profil, berapa pun bawaan instalasinya.
2. Isi `SAKALA_CAMPUS_EMAIL_SUFFIXES` (hosted: `ac.id`) dan `SAKALA_CAMPUS_VERIFICATION_MAX_ACTIVE` (production awal `20`, staging `5`).
3. Nyalakan `SAKALA_CAMPUS_VERIFICATION_ENABLED=true`. Pengiriman email harus aktif (`SAKALA_EMAIL_DELIVERY_ENABLED`).

Untuk uji tanpa email sungguhan (staging dengan `MAIL_MAILER=log`), kode tidak otomatis terlihat di log. Transport `log` Laravel menulis email di level `debug`, jadi dengan `LOG_LEVEL=info` atau lebih tinggi emailnya dibuang. Ada dua cara membaca kode:

- Turunkan `LOG_LEVEL=debug` sementara (atau arahkan `MAIL_LOG_CHANNEL` ke channel ber-level `debug`), minta kode, lalu kembalikan. Selama itu log memuat isi email lengkap, termasuk alamat kampus dan kodenya, jadi hapus baris itu dari log setelah uji.
- Atau tanpa menyentuh env: di `php artisan tinker`, jalankan `config(['mail.default' => 'array', 'queue.default' => 'sync'])` (hanya berlaku di proses tinker itu), panggil `RequestCampusVerificationAction` untuk akun uji, lalu baca subjek email terakhir dari transport `array` (`Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getSubject()`). Subjeknya memuat kode. Kode dari permintaan ini menggantikan kode yang diminta lewat Console.

Tanpa profil terpasang, permintaan kode dijawab `503 CAMPUS_VERIFICATION_UNAVAILABLE` sebelum email apa pun dikirim. Variabel lainnya ada di [Configuration](CONFIGURATION.md#aplikasi).

## Alamat yang diterima

1. Normalisasi: trim, huruf kecil, dipisah di `@` terakhir, host diubah ke ASCII (IDNA). Alamat yang ditolak aturan `email` Laravel (misalnya titik di akhir atau titik ganda) dijawab `422` dengan `errors.email`. Bagian lokal harus dot-atom ASCII: tanda kutip (`"rani"@`), komentar (`rani(x)@`), dan huruf non-ASCII ditolak `CAMPUS_EMAIL_NOT_ELIGIBLE` dengan `reason: "address"`, supaya satu kotak surat hanya punya satu bentuk kanonik. Host yang bukan domain juga `reason: "address"`.
2. Host diurai dengan bagian ICANN Public Suffix List (salinan di `resources/data`, parser yang sama dengan custom domain). Alamat diterima bila public suffix-nya, atau domain terdaftarnya, ada di `SAKALA_CAMPUS_EMAIL_SUFFIXES`, dan domain terdaftarnya ada. Jadi `x@ac.id`, `x@kampus.ac.id.contoh.com`, dan `x@kampusac.id` ditolak `CAMPUS_EMAIL_NOT_ELIGIBLE` dengan `reason: "domain"`, sedangkan `x@mhs.kampus.ac.id` diterima. Entri berupa domain terdaftar (`kampus.ac.id`) membatasi instalasi ke satu kampus.
3. Institusi adalah domain terdaftar: `x@student.kampus.ac.id` dan `y@mhs.kampus.ac.id` sama-sama `kampus.ac.id`.
4. Blokir mencocokkan host dan setiap akhirannya, dari `SAKALA_CAMPUS_EMAIL_BLOCKED_DOMAINS` atau tabel `institution_domains` yang diatur admin. Memblokir `alumni.kampus.ac.id` tidak memblokir `kampus.ac.id`. Blokir menolak permintaan dan konfirmasi baru; klaim yang sudah `verified` tetap sampai berakhir atau dicabut admin.

Bentuk kanonik alamat adalah bagian lokal tanpa `+tag`, lalu `@host`. Satu bentuk kanonik hanya boleh aktif di satu akun.

## Status klaim

| Status | Arti | Alamat dipegang | Profil |
| --- | --- | --- | --- |
| `pending` | Kode sudah diminta, belum dikonfirmasi. Satu per akun; permintaan baru menggantinya | tidak | tidak berubah |
| `verified` | Kode benar, atau tombol verifikasi email akun baru ditekan. Berlaku sampai `verified_until` (12 bulan) | ya | dipasang, kecuali ada profil admin |
| `grace` | Lewat `verified_until`, atau dilepas pengguna. Berlaku sampai `grace_ends_at` (30 hari) | ya | tetap |
| `expired` | Tenggang habis. Alamat dikosongkan | tidak | dilepas bila dipasang verifikasi |
| `released` | Diganti klaim baru akun yang sama, di transaction yang sama | tidak | tidak berubah |
| `revoked` | Dicabut admin, tanpa tenggang. Alamat dikosongkan | tidak | dilepas bila dipasang verifikasi |

## Endpoint

Semua di bawah `/api/v1/auth`, butuh sesi (`auth:web`), dan tanpa ID di path: selalu akun yang sedang login. Pesan error berbahasa Indonesia; Console membaca `code`, seperti [Error Bisnis](API_CONVENTIONS.md#error-bisnis). `POST`, `POST confirm`, dan `DELETE` dibatasi `SAKALA_CAMPUS_VERIFICATION_RATE_LIMIT` per menit per akun (default 10, jawaban `429` bawaan Laravel).

| Method | Path | Body | Jawaban sukses | Error |
| --- | --- | --- | --- | --- |
| `GET` | `institution-verification` | – | `200` status | – |
| `POST` | `institution-verification` | `email` (string, wajib, maks 254) | `202` status | `403 CAMPUS_VERIFICATION_ACCOUNT_UNVERIFIED`, `422 CAMPUS_EMAIL_NOT_ELIGIBLE` (dengan `reason`: `domain` atau `address`), `422 CAMPUS_EMAIL_DOMAIN_BLOCKED`, `422 CAMPUS_EMAIL_REVOKED`, `422 CAMPUS_VERIFICATION_FULL`, `429 CAMPUS_VERIFICATION_RATE_LIMITED` (dengan `retry_after_seconds`), `503 EMAIL_DELIVERY_UNAVAILABLE`, `503 CAMPUS_VERIFICATION_UNAVAILABLE`, `422` validasi `errors.email` |
| `POST` | `institution-verification/confirm` | `code` (string 6 digit; spasi dibuang) | `200` status | `422 CAMPUS_VERIFICATION_CODE_INVALID`, `409 CAMPUS_EMAIL_TAKEN`, `422 CAMPUS_EMAIL_DOMAIN_BLOCKED`, `422 CAMPUS_EMAIL_REVOKED`, `422 CAMPUS_VERIFICATION_FULL`, `503 CAMPUS_VERIFICATION_UNAVAILABLE`, `422` validasi `errors.code` |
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
| `account_email_offer` | `{max_databases: integer, max_database_storage_mb: integer}` \| null | Selalu ada. Yang didapat workspace pribadi bila email akun ini sendiri diverifikasi, untuk [ajakan di Console](#ajakan-untuk-email-akun). `max_databases` jumlah database terkelola, `max_database_storage_mb` total ukurannya dalam MB; keduanya lebih dari 0. `null` berarti tidak ada yang perlu ditawarkan |

Aturan tiap endpoint:

- **Kirim kode** (`POST`). Hanya untuk akun yang email akunnya sudah terverifikasi (`403 CAMPUS_VERIFICATION_ACCOUNT_UNVERIFIED`), supaya akun sekali pakai tidak bisa menghabiskan batas bersama. Penolakan terjadi sebelum apa pun disimpan atau dikirim. Kode berlaku 30 menit, disimpan sebagai HMAC-SHA256 berkunci `APP_KEY`, dan permintaan baru mengganti kode lama. Bila alamat sedang `verified` atau `grace` di akun lain, jawabannya tetap `202` dengan bentuk yang sama, klaim `pending` tetap dibuat tanpa kode, dan alamat itu menerima email pemberitahuan, bukan kode. Bila kotak surat itu sudah menerima 10 email hari ini dari semua akun, jawabannya juga `202` yang sama, klaim disimpan tanpa kode, dan tidak ada email yang dikirim. Mengonfirmasinya selalu `CAMPUS_VERIFICATION_CODE_INVALID`. Email utama `.ac.id` tetap dikirimi kode.
- **Konfirmasi**. Satu jawaban untuk kode salah, kedaluwarsa, habis percobaan (5 per kode), dan tidak ada klaim `pending`. Percobaan salah tetap tercatat walaupun request gagal. Mengirim kode benar yang sama lagi setelah berhasil dijawab `200` dengan status sekarang, selama kode itu belum kedaluwarsa. `409 CAMPUS_EMAIL_TAKEN` hanya muncul bila akun lain mengonfirmasi alamat yang sama lebih dulu. Klaim aktif sebelumnya (ganti alamat atau perpanjangan) menjadi `released` di transaction yang sama, tanpa celah. Masa berlaku baru dihitung dari tanggal konfirmasi; API tidak membatasi kapan perpanjangan boleh dilakukan.
- **Setelah dicabut admin**, akun itu tidak bisa meminta atau mengonfirmasi alamat kanonik yang sama (`422 CAMPUS_EMAIL_REVOKED`) sampai admin membukanya. Akun lain dan alamat lain tidak terpengaruh.
- **Lepas** (`DELETE`). Klaim `verified` langsung masuk `grace` 30 hari; profil tetap berlaku dan alamat tetap dipegang, supaya satu email tidak bisa dipindah-pindah untuk melipatgandakan kuota. Kode yang menunggu dibuang. Melepas lagi tidak mengubah apa pun.

### Ajakan untuk email akun

`account_email_offer` terisi hanya bila kode untuk email akun bisa diminta sekarang (di luar batas pengiriman kode, jadi `POST` masih bisa menjawab `429`) dan ada gunanya: email akun sudah terverifikasi, termasuk alamat kampus yang diterima, tidak diblokir, dan tidak dicabut untuk akun ini; akun tidak punya klaim `verified` atau `grace`; tidak ada profil admin di workspace pribadinya; profil kampus terpasang, memberi ruang database lebih besar dari akun biasa tanpa menurunkan batas lain, dan batas total belum penuh; dan pengiriman email menyala. Angkanya dibaca dari profil yang terpasang. Klaim `pending`, `expired`, dan yang dicabut dari alamat lain tidak mengosongkannya, jadi client yang hanya ingin mengajak akun yang belum pernah verifikasi juga membaca `status: none` dan `pending: null`.

Field ini tidak menyebut kalau alamatnya sedang dipegang akun lain. `POST` juga tidak menyebutnya; pemberitahuannya dikirim ke kotak surat itu.

Email verifikasi pendaftaran menambah satu kalimat tentang verifikasi kampus dengan syarat yang sama, dihitung saat email dibuat. Bedanya, kalimat itu tidak ada kalau alamatnya sedang dipegang akun lain, karena hanya pemilik kotak surat yang membacanya. Tidak ada email tambahan, dan akun yang sudah ada tidak dikirimi apa pun. Bila tombolnya juga menyalakan verifikasi kampus (lihat di bawah), kalimatnya menyebut itu.

### Pendaftaran dengan email kampus

Dengan `SAKALA_CAMPUS_SIGNUP_VERIFICATION_ENABLED=true` (default mati), akun yang mendaftar dengan email dan kata sandi memakai alamat kampus tidak perlu kode. Tombol yang memverifikasi email akunnya ([Tombol Konfirmasi Tautan Email](AUTHENTICATION.md#tombol-konfirmasi-tautan-email)) sekaligus membuat klaim `verified`. Flag ini tidak berpengaruh bila verifikasi kampus atau tombol konfirmasinya mati, karena membuka tautan saja tidak membuktikan apa pun. Di sakala.app flag ini tetap mati sampai privasi-v7 berlaku.

- Halaman tombol dibuka dengan `campus=1` (ikut ditandatangani) bila klaimnya akan dicoba, dan halaman serta emailnya menyebut itu. Tanpa `campus=1`, tombolnya tidak pernah membuat klaim.
- Klaimnya lewat `ConfirmCampusVerificationAction`, yang juga memproses kode, jadi lock, batas total, keunikan, blokir, pencabutan, aturan profil admin, dan audit sama. Audit `verified` membedakannya di `proof`: `code` atau `login_email`.
- Verifikasi email di-commit lebih dulu. Bila klaimnya ditolak (penuh, dipakai akun lain, diblokir, dicabut), email akun tetap terverifikasi, jawabannya `campus_verification: "refused"`, dan tidak ada klaim yang tersimpan.
- Hanya klik yang mengubah email akun dari belum menjadi terverifikasi yang membuat klaim. Klik ulang tidak menghidupkan lagi klaim yang sudah dilepas.
- Tetap memakai kode: akun dari GitHub atau Google, akun yang emailnya sudah terverifikasi sebelumnya, email yang terverifikasi lewat reset kata sandi, dan ganti email ke alamat kampus.

Batas pengiriman kode (`CampusCodeThrottle`). Batas yang menjawab `429 CAMPUS_VERIFICATION_RATE_LIMITED` dihitung per akun atau per kelompok besar, tidak pernah per alamat orang lain:

| Batas | Default | Dihitung | Bila lewat |
| --- | --- | --- | --- |
| Per akun | 3 per jam | setiap permintaan yang lolos penolakan | `429` |
| Per akun dan alamat (kanonik) | 3 per 24 jam | sama | `429` |
| Per institusi | 30 per jam | hanya yang benar-benar mengirim email | `429`, dan admin diberi tahu sekali per jendela |
| Total instalasi | 200 per 24 jam | sama | `429`, dan admin diberi tahu sekali per jendela |
| Per kotak surat, semua akun | 10 per 24 jam | sama | `202` yang sama, tidak ada email |

Batas per kotak surat sengaja tidak menjawab `429`. Dengan `429`, akun mana pun bisa mengunci pemilik alamat selama sehari dan sekaligus tahu bahwa alamat itu baru diminta orang lain. Dengan `202` yang sama, penanya tidak belajar apa pun, pemilik tetap bisa meminta kode lagi besoknya, dan kotak suratnya tidak dibanjiri. Harganya: pada hari kotak surat itu sedang dibanjiri, pemilik sungguhan juga tidak menerima kode; batas per institusi, syarat akun terverifikasi, dan notifikasi admin membuat banjir seperti itu mahal dan terlihat. Semua angka bisa diubah lewat env.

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

Lima field dasar profil (`max_projects`, `max_active_containers`, `max_active_deployments`, `max_memory_mb`, `max_cpu_millis`) boleh `null` di database: nilainya mengikuti default tipe workspace, sama seperti workspace tanpa profil. Hanya profil kampus dari `institutions:install-campus-profile` yang memakainya. `POST admin/limit-profiles` tetap mewajibkan kelimanya, jadi kontrak admin tidak berubah; tetapi `LimitProfileResource` bisa menjawab `null` untuk profil kampus, dan Console perlu menampilkannya sebagai "ikuti akun biasa".

## Garis waktu dan penyapu

`institutions:sweep-verifications` berjalan setiap jam di satu server. Setiap langkah membaca ulang klaim di bawah row lock akun lalu klaim, dan mencatat hasilnya di klaim, jadi menjalankannya ulang atau dua kali bersamaan tidak mengirim apa pun dua kali.

1. Pengingat 30 dan 7 hari sebelum `verified_until`, ke email akun dan alamat kampus. Klaim yang sudah melewati kedua batas sekaligus mendapat satu pengingat.
2. `verified` yang lewat `verified_until` masuk `grace` sampai 30 hari setelah `verified_until`. Email dan notifikasi in-app ke akun. Bila profil admin yang mengatur batas workspace pribadi, keduanya hanya menyebut sampai kapan alamat tetap tercatat dan bahwa batasnya tidak berubah, bukan bahwa batas kampus masih berlaku.
3. `grace` yang lewat `grace_ends_at` menjadi `expired`: alamat dikosongkan, profil kampus dilepas bila dipasang verifikasi. `databases:enforce-storage-quota` (setiap menit) lalu mengunci database workspace yang tidak muat di batas tanpa profil: role `NOLOGIN`, backup tetap berjalan, kunci terbuka sendiri setelah verifikasi lagi. Email dan notifikasi in-app menyebut apakah database dikunci. Bila profil admin yang mengatur batas, tidak ada yang dilepas, dan keduanya menyebut batasnya tidak berubah, bukan "kembali memakai batas akun biasa". Notifikasi kunci untuk kuota 0 berjudul "Database dikunci karena workspace tidak punya kuota database".
4. Klaim `pending` yang kodenya kedaluwarsa lebih dari 24 jam dihapus bersama alamatnya, dan hash kode klaim yang sudah dikonfirmasi dikosongkan setelah masa berlaku kodenya lewat.

Proyek yang memakai database tetap berjalan setelah database dikunci; aplikasinya gagal saat membuka koneksi.

## Mengajak akun yang sudah ada

`institutions:invite-campus-accounts` mengirim satu email ajakan ke akun yang email akunnya alamat kampus. Perintah ini dijalankan maintainer, tidak dijadwalkan. Aturannya mengikuti teks `privasi-v6`:

- Penerima: email akunnya sendiri berada di bawah `.ac.id` dan sudah terverifikasi sebagai email akun, dan akunnya belum pernah memakai verifikasi kampus. Klaim dengan status apa pun dihitung pernah, termasuk `pending` selama barisnya masih ada. Akun yang hanya pernah meminta kode dan klaimnya sudah dihapus penyapu dihitung belum pernah.
- Dilewati juga: domain institusi yang diblokir, alamat yang sedang dipegang akun lain, akun yang workspace pribadinya memakai profil batas apa pun, dan akun yang proyek pribadinya sedang ditangguhkan.
- Paling banyak satu email per akun. Barisnya di `campus_invitations` ditulis sebelum email diantrekan (`queued_at`), dan `sent_at` diisi sekali tepat sebelum email diserahkan ke server email. Job yang diulang, juga lewat `queue:retry`, tidak mengirim apa pun bila `sent_at` sudah terisi. Kalau worker atau server email gagal di tengah jalan, akun itu tidak menerima ajakan, bukan menerima dua.
- Ditolak sebelum 5 Januari 2027 00.00 WIB, dan selama pemberitahuan privasi yang berlaku masih `privasi-v5` atau lebih lama. Ditolak juga saat pengiriman email mati, dan saat verifikasi kampus mati, profilnya tidak terpasang, tidak memberi ruang database lebih besar dari akun biasa, atau menurunkan batas lain, atau batas totalnya penuh. Bila batas itu penuh di tengah jalan, pengiriman berhenti. Email yang ditahan di antrean karena alasan sementara, misalnya batas penuh, menghapus barisnya, jadi perintah berikutnya bisa mengajak akun itu.
- Email ini tidak termasuk kategori di pengaturan notifikasi. Keberatan dikirim pengguna ke `SAKALA_PRIVACY_EMAIL` dan dicatat dengan `--leave-out`, kapan saja, juga sebelum 5 Januari. Email yang masih di antrean ikut ditahan, karena semua syarat di atas diperiksa lagi tepat sebelum dikirim.

```bash
php artisan institutions:invite-campus-accounts --leave-out=42   # catat keberatan akun dengan ID 42, tidak mengirim apa pun
php artisan institutions:invite-campus-accounts --dry-run        # hitung saja, tanpa alamat email
php artisan institutions:invite-campus-accounts --limit=20       # kirim sebagian, misalnya sebanyak "Places left"
```

Kolom `Not sent yet` adalah akun yang emailnya sudah diantrekan tetapi belum keluar. Angka yang tidak turun setelah antrean kosong berarti emailnya hilang bersama job-nya, dan akun itu tidak diajak lagi. Kolom `Places left` adalah sisa batas total. Mengajak jauh lebih banyak akun daripada sisa itu membuat sebagian orang mendapat jawaban `CAMPUS_VERIFICATION_FULL`. Baca kotak masuk `SAKALA_PRIVACY_EMAIL` dan catat keberatan yang ada sebelum mengirim.

## Admin

Semua di bawah `/api/v1/admin` (`can:admin`), `404` selama flag mati. Mutasi wajib `reason` dan tercatat di audit.

- `GET institution-verifications`: klaim semua akun, terbaru dulu, dengan `search` (alamat atau domain), `status`, `domain`, `user_id`, dan `stale` (`true`: `expired` atau `revoked` lebih dari 90 hari, untuk meninjau database yang masih terkunci; tidak ada hapus otomatis).
- `POST institution-verifications/{id}/revoke`: mencabut klaim `pending`, `verified`, atau `grace` tanpa tenggang. Profil kampus dilepas (bila dipasang verifikasi), dan pengguna menerima alasannya lewat email dan notifikasi in-app ("Verifikasi kampus dicabut", pesannya diawali "Alasan dari admin: ..."). Di transaction yang sama, kode lain akun itu yang masih menunggu dibuang, dan klaim menyimpan HMAC-SHA256 (`APP_KEY`) alamat kanoniknya (`revoked_email_hash`, tidak pernah ditampilkan), sehingga akun itu tidak bisa mengklaim alamat yang sama lagi (`blocks_reclaim: true`). `409 INSTITUTION_VERIFICATION_NOT_ACTIVE` (dengan `status`) untuk klaim yang sudah berakhir.
- `POST institution-verifications/{id}/allow-reclaim` (dengan `reason`): mengizinkan akun klaim yang dicabut memakai alamat itu lagi. Klaim tetap `revoked`, `blocks_reclaim` menjadi `false`, `reclaim_allowed_at` terisi, dan tercatat sebagai `institution_verification.reclaim_allowed`. `409 INSTITUTION_VERIFICATION_NOT_BLOCKING` bila klaim tidak sedang menahan alamatnya.
- `GET institution-domains`, `POST institution-domains` (`domain`, `name`, `blocked`, `blocked_reason`; selalu `200`: domain yang sudah ada diubah di tempat, jadi aman dikirim ulang), `PATCH institution-domains/{id}` (`name`, `blocked`, `blocked_reason`). Membuka blokir mengosongkan alasannya.
- `GET users/{id}` memuat `campus_verification`: klaim aktif, atau klaim terbaru.
- Admin mendapat notifikasi in-app, paling banyak sekali per 24 jam untuk tiap jenis, saat klaim aktif mencapai atau melewati 80 % `SAKALA_CAMPUS_VERIFICATION_MAX_ACTIVE`, saat satu institusi mendapat 10 atau lebih verifikasi baru dalam 24 jam (perpanjangan dan ganti alamat, `is_renewal`, tidak dihitung), dan saat batas email kode per institusi atau total tercapai (sekali per jendela batas itu). Penanda "sudah diberi tahu" ada di cache (`Cache::add`).
- `DELETE limit-profiles/{id}` untuk profil kampus dijawab `409 LIMIT_PROFILE_AUTOMATIC` (dengan `automatic_grant`): tanpa profil itu verifikasi menjawab `503`.

## Audit dan privasi

Audit (`institution_verification.*`, subjek `institution_verification`) menyimpan ID akun, domain institusi, dan status, tidak pernah alamat email. Event: `requested` (dengan `delivery`: `code`, `in_use_notice`, atau `nothing`), `verified` (dengan `renewal`, `profile_applied`, dan `proof`: `code` atau `login_email`), `code_rejected` (percobaan kelima), `released`, `grace_started`, `reminded`, `expired`, `revoked`, `reclaim_allowed` (dengan alasan admin). Perubahan domain oleh admin tercatat sebagai `institution_domain.created` dan `institution_domain.updated`.

Penolakan bisnis (semua kode di atas) tidak dilaporkan sebagai error dan tidak masuk log. Image API memasang `zend.exception_ignore_args=On`, jadi trace exception yang tidak terduga juga tidak memuat argumen fungsi seperti alamat email. Satu jalur sengaja menulis alamat ke log: transport `log` di level `debug` saat uji (lihat [Menyalakan](#menyalakan)).

Alamat disimpan selama klaim `pending`, `verified`, atau `grace`, dan dikosongkan saat `expired`, `released`, atau `revoked`. Hash kode disimpan paling lama sampai masa berlaku kodenya lewat. Ekspor akun memuat klaim di `account.institution_verifications` dan waktu ajakan di `account.campus_invitation_sent_at` (keberatannya di `account.campus_invitation_opted_out_at`), dan menghapus akun menghapus klaimnya lewat foreign key.

## Konkurensi

| Invariant | Ditegakkan oleh | Penulis |
| --- | --- | --- |
| Satu alamat kanonik aktif di satu akun | partial unique `institution_verifications_active_email_unique` (`canonical_email WHERE status IN ('verified','grace')`); konfirmasi yang kalah dijawab `409 CAMPUS_EMAIL_TAKEN` | konfirmasi |
| Satu klaim aktif per akun | partial unique `institution_verifications_active_user_unique` | konfirmasi (klaim lama dilepas dulu di transaction yang sama) |
| Satu klaim `pending` per akun | partial unique `institution_verifications_pending_user_unique`, dan row lock akun | kirim kode |
| Klaim `pending` yang sedang diperbarui tidak dihapus penyapu | kirim kode mengunci baris pending (`FOR UPDATE`); `DELETE` penyapu menunggu lalu memeriksa ulang `code_expires_at` | kirim kode, penyapu |
| Akun yang dicabut tidak mengklaim alamat yang sama | `revoked_email_hash` tanpa `reclaim_allowed_at`, diperiksa saat kirim kode dan konfirmasi di bawah row lock akun; revoke membuang pending akun itu di transaction yang sama | revoke, kirim kode, konfirmasi |
| Batas klaim aktif tidak terlewati | hitungan di bawah row lock profil kampus | konfirmasi |
| Percobaan kode tidak hilang | percobaan salah di-commit, error dilempar setelah transaction | konfirmasi |
| Penyapu idempoten | baca ulang di bawah row lock, kolom `reminded_*_days_at` dan status | penyapu |

Urutan lock di semua jalur campus: baris akun, klaim, workspace, lalu profil. `AssignLimitProfileAction` mengunci workspace lalu profil (shared), jadi urutannya searah. Test PostgreSQL ada di `tests/Feature/Concurrency/CampusVerificationLockingTest.php`.
