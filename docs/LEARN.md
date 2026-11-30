# Sakala Learn: Kelas dan Ruang Peserta

Kelas menempel di workspace tim biasa (host) yang profil batasnya mengizinkan. Setiap peserta yang bergabung mendapat **ruang peserta**: workspace bertipe `class_seat` miliknya sendiri, dengan pengajar dan mentor kelas yang masih sah sebagai `viewer`. Karena itu batas akses proyek, deployment, log, secret, dan credential database tetap ditegakkan policy workspace yang sudah ada: staf membaca proyek peserta tanpa pernah melihat nilai secret atau credential, dan peserta tidak bisa melihat ruang peserta lain (ADR-026, keputusan maintainer 30 November 2026).

Dokumen ini adalah kontrak irisan pertama: kelas, tautan kelas, bergabung, dan menghapus kelas kosong. Penugasan, cek deployment, pengumpulan, unggah CSV, ringkasan pengajar, kelola staf, batas agregat kelas, dan siklus akhir kelas menyusul di rilis berikutnya.

Fitur ini hanya aktif bila `SAKALA_LEARN_ENABLED=true` (default mati). Selama mati, semua endpoint di bawah dijawab `404` tanpa `code`, seolah tidak ada, dan `learn.enabled` di `GET app/pilot-limits` bernilai `false`. Ruang peserta yang sudah ada tetap bisa dibuka anggotanya lewat endpoint workspace biasa.

## Menyalakan

1. Kalau perlu angka selain default ruang peserta (lihat di bawah), buat profil ruang peserta lewat API admin (`POST /api/v1/admin/limit-profiles`).
2. Buat atau ubah profil host dengan field kelas di bawah, lalu pasang ke workspace tim yang dibuka untuk kelas (`PUT admin/workspaces/{id}/limit-profile`).
3. Nyalakan `SAKALA_LEARN_ENABLED=true`.
4. Di Console, halaman gabung (`/kelas/gabung/{token}`) wajib memasang `Referrer-Policy: no-referrer`, supaya token di URL tidak terkirim sebagai `Referer` ke API (yang mencatat `Referer` di access log) atau ke situs lain.

| Field profil batas | Tipe | Arti | `null` |
| --- | --- | --- | --- |
| `max_classrooms` | integer `0..100` | Kelas `active` dan `archived` yang boleh dimiliki tim di bawah profil ini. | `SAKALA_CLASSROOM_DEFAULT_MAX_COUNT`, kosong berarti `0` |
| `max_classroom_participants` | integer `0..500` | Peserta aktif per kelas. | `SAKALA_CLASSROOM_DEFAULT_MAX_PARTICIPANTS`, kosong berarti `10` |
| `classroom_seat_limit_profile_id` | UUID profil lain | Profil yang dipasang ke setiap ruang peserta baru, dengan `limit_profile_source = classroom`. Tidak boleh profil itu sendiri. | Ruang peserta memakai default ruang peserta |
| `max_classroom_active_containers` | integer `0..1000` | Container berjalan semua ruang peserta satu kelas, dijumlah. **Disimpan, belum ditegakkan** sampai irisan batas agregat. | belum berlaku |
| `max_classroom_builds_per_hour` | integer `0..1000` | Build semua ruang peserta satu kelas per jam bergulir. **Disimpan, belum ditegakkan.** | belum berlaku |

Hanya workspace bertipe `team` yang bisa menjadi host. Workspace pribadi dan ruang peserta selalu punya batas kelas `0`, apa pun profilnya. Menghapus profil yang dipakai sebagai profil ruang peserta mengosongkan `classroom_seat_limit_profile_id` di profil host; ruang peserta yang sudah memakainya menahan penghapusan seperti biasa (`409 LIMIT_PROFILE_IN_USE`).

### Default ruang peserta

Ruang peserta tanpa profil, dan setiap field profil ruang peserta yang `null`, memakai angka pilot keputusan 30 November (design ADR-026 §17 nomor 4), **bukan** default tim atau setelan global. Angkanya ada di `PilotRuntimeLimitService::CLASS_SEAT_DEFAULT_*`.

| Batas | Default ruang peserta |
| --- | --- |
| proyek | 2 |
| container berjalan | 1 |
| deployment berjalan | 1 |
| memori per proyek | 256 MB |
| CPU per proyek | 500 milli |
| build per jam | 4 |
| tidur setelah tanpa request | 10 menit, juga saat `SAKALA_PROJECT_IDLE_SLEEP_MINUTES` mati |
| replika | 1 |
| database, bucket, Valkey, custom domain, worker, jadwal | 0 |

Admin yang melepas profil dari ruang peserta (`PUT admin/workspaces/{id}/limit-profile` dengan `null`) mengembalikannya ke profil ruang peserta kelasnya (sumber `classroom`), atau ke default di atas bila host tidak punya profil ruang peserta.

## Peran

| Peran | Disimpan di | Syarat di host | Di ruang peserta | Di endpoint kelas |
| --- | --- | --- | --- | --- |
| Pengajar (`teacher`) | `classroom_staff` | `owner` atau `member` | `viewer` | membaca, mengubah, dan menghapus kelas; membuat, membaca ulang, dan mencabut tautan |
| Mentor (`mentor`) | `classroom_staff` | anggota peran apa pun | `viewer` | membaca kelas |
| Peserta | `classroom_enrollments` (`active`) | bukan anggota | `owner` ruangnya sendiri | bergabung |

Pembuat kelas menjadi pengajar pertamanya. Hak staf mengikuti syarat host itu di dua tempat:

- **Endpoint kelas** memeriksa staf dan keanggotaan host di setiap request.
- **Ruang peserta**: saat seseorang bergabung, hanya staf yang memenuhi syarat yang ditambahkan sebagai `viewer`. Saat staf keluar dari host, dikeluarkan, atau pengajar diturunkan menjadi `viewer` di host, transaction yang sama menghapus baris `viewer`-nya di semua ruang peserta kelas host itu dan baris `classroom_staff`-nya (audit `classroom.staff_removed` dengan `reason`: `left_host`, `removed_from_host`, atau `demoted_in_host`). Mentor yang diturunkan menjadi `viewer` tetap sah. Staf yang menghapus akun kehilangan semua keanggotaan dan baris stafnya bersama akun itu.

Kalau pengajar terakhir kehilangan haknya, kelas tidak lagi punya pengajar sampai irisan kelola staf menambah jalan untuk menunjuk pengajar baru. Pemilik host yang bukan staf hanya melihat kelas di daftar, bukan isi kelasnya.

## Ruang peserta (`class_seat`)

Ruang peserta adalah workspace biasa dengan `type = class_seat`. Ia muncul di `GET app/workspaces` milik peserta (peran `owner`) dan milik staf (peran `viewer`); Console menyembunyikan ruang yang perannya `viewer` dari pemilih workspace pengajar.

- Nama: `<nama kelas> · Kursi <n>`, dengan `n` urutan bergabung di kelas itu, paling panjang 100 karakter. Nama dan username peserta tidak dipakai, karena nama workspace tampil di halaman proyek, email, dan audit. Slug dibuat dari nama itu.
- Anggota: peserta sebagai `owner`, staf yang sah sebagai `viewer`. Pengajar yang bergabung ke kelasnya sendiri sebagai peserta tetap `owner` ruangnya.
- Tidak menghitung jatah tim peserta (`SAKALA_MAX_OWNED_TEAMS_PER_USER` hanya menghitung `team`).
- Aksi kelola ditutup di dua lapis. `WorkspacePolicy` menolak ganti nama, hapus, undang, ubah atau keluarkan anggota, dan keluar untuk siapa pun (`403` generik). Action-nya sendiri juga menolak dengan `409 WORKSPACE_MANAGED_BY_CLASSROOM` bila dipanggil jalur lain. Jadi peserta tidak bisa mengeluarkan pengajar atau mengundang teman, dan pengajar tidak bisa meninggalkan ruang peserta. Membaca ruang dan daftar anggotanya tetap terbuka untuk anggotanya, tanpa alamat email siapa pun, juga untuk peserta yang menjadi `owner`.
- Proyek, variabel, dan database di ruang peserta memakai endpoint yang sudah ada. Staf sebagai `viewer` membaca proyek, deployment, event, dan log, dan selalu ditolak `403` untuk nilai secret, credential database, bucket, dan Valkey, serta semua perubahan.
- **Peserta menghapus akun**: ruang pesertanya ikut dihapus seperti workspace pribadi. Proyeknya lewat jalur hapus proyek biasa (secret langsung dihapus, baris menunggu purge tanpa workspace), database, bucket, dan Valkey-nya di-drop di node. Keanggotaannya menjadi `ended`: NIM, `user_id`, dan `seat_workspace_id` dikosongkan, barisnya tetap untuk hitungan kelas (audit `classroom.enrollment_ended`, `reason: account_deleted`). Tempatnya di kelas kosong lagi.
- **Ekspor akun** (`GET auth/account/export`) memuat `account.classroom_enrollments`: `classroom_id`, `classroom_name`, `status`, `student_number`, `joined_at`.

## Endpoint

Semua di bawah `/api/v1`. Pesan error berbahasa Indonesia; Console membaca `code`, seperti [Error Bisnis](API_CONVENTIONS.md#error-bisnis). Di endpoint `app/*`, pengguna yang bukan anggota host atau bukan staf kelas menerima `403` generik tanpa `code`; ID yang tidak ada menjadi `404` tanpa `code`.

| Method | Path | Siapa | Body | Jawaban sukses | Error bisnis |
| --- | --- | --- | --- | --- | --- |
| `GET` | `app/workspaces/{workspace}/classrooms` | anggota host | – | `200` daftar `ClassroomResource`, terbaru dulu | – |
| `POST` | `app/workspaces/{workspace}/classrooms` | `owner`, `member` host | `name`, `ends_at`, `archive_days`, `asks_student_number` | `201` `ClassroomResource` | `422 CLASSROOM_LIMIT_REACHED` |
| `GET` | `app/classrooms/{classroom}` | pengajar, mentor | – | `200` `ClassroomResource` | – |
| `PATCH` | `app/classrooms/{classroom}` | pengajar | field mana pun dari `POST` | `200` `ClassroomResource` | – |
| `DELETE` | `app/classrooms/{classroom}` | pengajar | – | `204` | `409 CLASSROOM_NOT_EMPTY` |
| `GET` | `app/classrooms/{classroom}/join-link` | pengajar | – | `200` `ClassroomJoinLinkResource` | `404 CLASSROOM_JOIN_LINK_MISSING` |
| `POST` | `app/classrooms/{classroom}/join-link` | pengajar | – | `201` `ClassroomJoinLinkResource` | `409 CLASSROOM_ARCHIVED` |
| `DELETE` | `app/classrooms/{classroom}/join-link` | pengajar | – | `204`, juga bila tidak ada tautan | – |
| `GET` | `public/classroom-invites/{token}` | siapa pun, **tanpa sesi** | – | `200` `ClassroomInviteResource` | `404 CLASSROOM_INVITE_INVALID`, `409 CLASSROOM_ARCHIVED` |
| `POST` | `app/classroom-invites/{token}/accept` | akun login, email terverifikasi | `student_number` | `201` `ClassroomEnrollmentResource` | `403 EMAIL_VERIFICATION_REQUIRED`, `404 CLASSROOM_INVITE_INVALID`, `409 CLASSROOM_ARCHIVED`, `409 CLASSROOM_ALREADY_JOINED`, `422 CLASSROOM_FULL` |

Batas permintaan (jawaban `429` bawaan Laravel):

- `GET public/classroom-invites/{token}`: `SAKALA_CLASSROOM_INVITE_RATE_LIMIT` per menit **per IP** (default `60`, cukup untuk satu kelas di balik satu NAT kampus yang membuka tautan bersamaan).
- `POST app/classroom-invites/{token}/accept`: `SAKALA_CLASSROOM_JOIN_RATE_LIMIT` per menit **per akun** (default `10`).

`{token}` hanya menerima huruf, angka, `-`, dan `_`, paling panjang 128; bentuk lain menjadi `404` route tanpa `code`.

Token ada di path, jadi nginx image API tidak menulis access log untuk path `/api/v1/(public|app)/classroom-invites/` (`docker/nginx/default.conf`, `map $request_uri`). Error log nginx tetap memuat baris request bila upstream PHP gagal, dan proxy di depan nginx (Caddy, Cloudflare) punya log sendiri; keduanya di luar repository ini.

### Body membuat dan mengubah kelas

| Field | Tipe | Wajib di `POST` | Aturan | Default |
| --- | --- | --- | --- | --- |
| `name` | string | ya | maks. 120 karakter | – |
| `ends_at` | string tanggal ISO 8601 | ya | setelah sekarang, sebelum 366 hari dari sekarang | – |
| `archive_days` | integer | tidak | `7..90`, hari data peserta disimpan setelah kelas selesai (dipakai irisan akhir kelas) | `30` |
| `asks_student_number` | boolean | tidak | bergabung meminta NIM; perubahan berlaku untuk peserta yang bergabung setelahnya | `false` |

Di `PATCH` semua field opsional; field yang tidak dikirim tidak berubah. Validasi gagal menjawab `422` dengan `errors.<field>`.

### Body bergabung

| Field | Tipe | Aturan |
| --- | --- | --- |
| `student_number` | string atau null | Huruf, angka, titik, dan tanda hubung, maks. 32 karakter. Wajib bila kelas `asks_student_number` (kosong menjawab `422` dengan `errors.student_number`), diabaikan dan disimpan `null` bila tidak. |

### `ClassroomResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `id` | string UUID | ID kelas. |
| `host_workspace_id` | string UUID | Workspace tim tempat kelas menempel. |
| `name` | string | Nama kelas. |
| `status` | `active` \| `archived` \| `purged` | Saat ini selalu `active`; dua nilai lain datang bersama irisan akhir kelas. |
| `ends_at` | string ISO 8601 | Kelas selesai. Setelah lewat, bergabung, membaca tautan publik, dan membuat tautan ditolak `CLASSROOM_ARCHIVED`. |
| `archive_days` | integer | Hari data disimpan setelah selesai. |
| `asks_student_number` | boolean | Bergabung meminta NIM. |
| `participants_count` | integer | Peserta aktif. |
| `max_participants` | integer | Peserta aktif yang boleh ada, dari profil host atau default instalasi. |
| `role` | `teacher` \| `mentor` \| null | Peran pemanggil di kelas; `null` untuk anggota host yang bukan staf. |
| `join_link_expires_at` | string ISO 8601 atau null | Kedaluwarsa tautan kelas yang berlaku; `null` bila tidak ada, sudah kedaluwarsa, atau pemanggil bukan staf. Token tidak pernah ada di sini. |
| `created_at`, `updated_at` | string ISO 8601 | Waktu dibuat dan diubah. |

### `ClassroomJoinLinkResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `classroom_id` | string UUID | Kelasnya. |
| `token` | string, 43 karakter base64url | 32 byte acak. API menyimpan hash SHA-256-nya untuk pencarian, dan token itu sendiri terenkripsi dengan `APP_KEY` (kolom tersembunyi), supaya pengajar bisa menyalinnya lagi lewat `GET .../join-link`. Console membentuk `/kelas/gabung/{token}`. |
| `expires_at` | string ISO 8601 | 14 hari sejak dibuat. |

Membuat tautan lagi menggantinya: token lama langsung dijawab `CLASSROOM_INVITE_INVALID`. Satu kelas punya satu tautan. Mengganti `APP_KEY` membuat token tersimpan tidak bisa dibaca lagi; tautannya tetap berlaku, tetapi untuk menyalin ulang pengajar harus membuat tautan baru.

### `ClassroomInviteResource` (publik)

Halaman gabung hanya **menampilkan**, dan bisa dibuka tanpa masuk. Membuka tautan tidak bergabung, jadi pemindai tautan di email atau chat tidak memasukkan siapa pun. Isinya sengaja minimal: tanpa ID, tanpa data peserta, tanpa apa pun tentang pembaca.

| Field | Tipe | Arti |
| --- | --- | --- |
| `classroom_name` | string | Nama kelas. |
| `host_name` | string | Nama workspace tim host. |
| `teacher_names` | array of string | Nama pengajar, yang paling lama dulu. Tanpa email atau username. |
| `asks_student_number` | boolean | Bergabung meminta NIM. |
| `expires_at` | string ISO 8601 | Kapan tautan ini berhenti berlaku. |

Apakah akun ini bisa bergabung (email belum terverifikasi, sudah bergabung, kelas penuh) baru diketahui dari jawaban `POST .../accept`.

### `ClassroomEnrollmentResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `id` | string UUID | ID keanggotaan peserta. |
| `classroom_id` | string UUID | Kelasnya. |
| `status` | `active` \| `ended` | Saat bergabung selalu `active`. `ended` berarti akun peserta sudah dihapus; baris seperti itu tidak lagi terhubung ke akun mana pun, jadi tidak muncul di jawaban untuk peserta. |
| `source` | `link` | Cara bergabung. `csv` dan `lti` menyusul. |
| `student_number` | string atau null | NIM yang diisi; `null` bila kelas tidak memintanya. |
| `joined_at` | string ISO 8601 | Waktu bergabung. |
| `seat_workspace` | object | `id`, `name`, `slug`, `type` (`class_seat`). |

### Error

| `code` | HTTP | Kapan | Field tambahan |
| --- | --- | --- | --- |
| `CLASSROOM_LIMIT_REACHED` | `422` | Host sudah punya `limit` kelas. Workspace pribadi, ruang peserta, dan tim tanpa profil host (dengan default `0`) menerima `limit: 0`. Dihitung di bawah row lock workspace host. | `limit`, `current` (integer) |
| `CLASSROOM_FULL` | `422` | Peserta aktif sudah `limit`. Dihitung di bawah row lock kelas, jadi dua permintaan tidak bisa sama-sama mengambil tempat terakhir. | `limit` (integer) |
| `CLASSROOM_ARCHIVED` | `409` | Kelas tidak `active` atau `ends_at` sudah lewat: bergabung, membaca tautan publik, dan membuat tautan ditolak. | – |
| `CLASSROOM_INVITE_INVALID` | `404` | Token salah, sudah diganti, dicabut, atau kedaluwarsa. Jawabannya sama untuk semua kasus, jadi mencoba token tidak memberi tahu token mana yang pernah ada. | – |
| `CLASSROOM_ALREADY_JOINED` | `409` | Akun sudah peserta aktif kelas itu. | `seat_workspace_id` (string UUID atau null) |
| `CLASSROOM_JOIN_LINK_MISSING` | `404` | Kelas tidak punya tautan yang berlaku untuk disalin ulang. | – |
| `CLASSROOM_NOT_EMPTY` | `409` | Menghapus kelas yang masih punya peserta aktif. Dihitung di bawah row lock kelas. | `participants` (integer) |
| `EMAIL_VERIFICATION_REQUIRED` | `403` | Bergabung dengan email akun yang belum terverifikasi. Diperiksa sebelum token. | – |
| `WORKSPACE_MANAGED_BY_CLASSROOM` | `409` | Action kelola workspace dipanggil untuk ruang peserta. Lewat HTTP, policy sudah menolak lebih dulu dengan `403`. | – |
| `WORKSPACE_NOT_EMPTY` | `409` | Menghapus tim yang masih menjadi host kelas (status apa pun). Hapus kelasnya dulu (`DELETE app/classrooms/{id}`). | `classrooms` (integer), selain field yang sudah ada |

## `GET app/pilot-limits`

Bertambah blok `learn` untuk workspace yang diminta:

| Field | Tipe | Arti |
| --- | --- | --- |
| `learn.enabled` | boolean | Mengikuti `SAKALA_LEARN_ENABLED`. Selama `false`, Console menyembunyikan menu Kelas. |
| `learn.max_classrooms` | integer | Kelas yang boleh dimiliki workspace ini; selalu `0` untuk workspace pribadi dan ruang peserta. |
| `learn.current_classrooms_count` | integer | Kelas `active` dan `archived` yang dimilikinya. Console menawarkan "Buat kelas" selama di bawah `max_classrooms`. |

`limit_profile.source` bisa bernilai `classroom` untuk ruang peserta, dan untuk ruang peserta `quotas` serta `project_idle_sleep_minutes` memakai default ruang peserta di atas.

## Invariant dan konkurensi

| Invariant | Ditegakkan oleh | Kunci |
| --- | --- | --- |
| Satu keanggotaan aktif per akun per kelas | index unik parsial `classroom_enrollments_active_user_unique (classroom_id, user_id) WHERE status = 'active'` | Bergabung memeriksa di bawah row lock kelas; pelanggaran index dipetakan ke `CLASSROOM_ALREADY_JOINED` |
| Satu ruang per keanggotaan | `classroom_enrollments.seat_workspace_id` unik | – |
| Token unik | `classrooms.join_token_hash` unik | – |
| Peserta tidak melewati `max_classroom_participants` | hitungan di bawah row lock kelas | `SELECT ... FOR UPDATE` pada `classrooms` lewat hash token, sehingga tautan yang diganti di tengah jalan dijawab `CLASSROOM_INVITE_INVALID` |
| Kelas tidak melewati `max_classrooms` | hitungan di bawah row lock workspace host | Lock yang sama dipakai menghapus tim dan kelas |
| Hanya staf sah yang menjadi `viewer` ruang peserta | `ClassroomStaffAccess` saat bergabung dan saat keanggotaan host berubah | Keluar, dikeluarkan, dan turun peran di host mengunci host lalu kelas; bergabung mengunci kelas, jadi salah satunya selalu melihat hasil yang lain |
| Host tidak hilang selama punya kelas | FK `classrooms.host_workspace_id` `RESTRICT`, ditambah cek di `DeleteTeamWorkspaceAction` dan `DeleteAccountAction` | – |

Urutan kunci semua jalur kelas: `users`, lalu `workspaces` (host atau ruang peserta), lalu `classrooms`, lalu `limit_profiles`.

- **Bergabung** mengunci baris akun peserta dan staf dengan `FOR KEY SHARE` (hanya bentrok dengan penghapusan akun), lalu kelas, lalu profil ruang peserta (`FOR SHARE`). Tanpa urutan ini, bergabung yang memegang kelas bisa deadlock (`40P01`) dengan pengajar yang menghapus akun, yang mengunci barisnya lalu menyentuh `classrooms.created_by`. Deadlock atau kegagalan serialisasi yang tetap terjadi diulang sampai 3 kali. Staf yang akunnya hilang sebelum kunci diambil tidak ditambahkan, jadi tidak ada pelanggaran foreign key.
- **Membuat dan menghapus kelas, keluar, dikeluarkan, dan turun peran** mengunci workspace host lalu kelas.
- **Menghapus akun** mengunci baris akun, lalu workspace pribadi dan ruang pesertanya.

Test bersamaan ada di `tests/Feature/Concurrency/ClassroomLockingTest.php` (PostgreSQL).

## Rollback migrasi

`2026_11_30_000002_create_classrooms_tables` menolak di-rollback selama masih ada workspace `class_seat` atau workspace dengan `limit_profile_source = classroom`, dengan pesan yang menyebut jumlahnya. Hapus kelas dan ruang pesertanya dulu.

## Audit dan data pribadi

| Aksi | Subjek | Metadata |
| --- | --- | --- |
| `classroom.created` | kelas | `host_workspace_id`, `asks_student_number`, `archive_days` |
| `classroom.updated` | kelas | `host_workspace_id`, `fields` (nama field yang berubah, tanpa nilainya) |
| `classroom.deleted` | kelas | `host_workspace_id` |
| `classroom.join_link_created` | kelas | `host_workspace_id`, `replaced` |
| `classroom.join_link_revoked` | kelas | `host_workspace_id` |
| `classroom.joined` | kelas | `host_workspace_id`, `enrollment_id`, `seat_workspace_id`, `source` |
| `classroom.staff_removed` | kelas | `host_workspace_id`, `member_user_id`, `role`, `reason` |
| `classroom.enrollment_ended` | kelas | `host_workspace_id`, `enrollment_id`, `reason` (`account_deleted`) |
| `workspace.created` | ruang peserta | `type` (`class_seat`), `classroom_id` |
| `workspace.deleted` | ruang peserta | `reason` (`account_deleted`), `type` (`class_seat`) |

Audit hanya memuat ID, peran, dan nama field. Nama kelas, nama orang, email, NIM, dan token tidak pernah masuk audit. Alias subjek di API admin adalah `classroom`.

Data yang disimpan untuk peserta di irisan ini: keanggotaan, NIM (bila kelas memintanya), dan waktu bergabung. Staf melihatnya bersama nama akun lewat ruang peserta. Pemberitahuan privasi untuk data ini (privasi-v5) harus berlaku sebelum fitur dinyalakan di production.

## Belum di irisan ini

- Kelola staf: menambah mentor atau pengajar lain, dan menunjuk pengajar baru setelah pengajar terakhir kehilangan haknya.
- Batas agregat kelas (`max_classroom_active_containers`, `max_classroom_builds_per_hour`) belum diperiksa saat deploy.
- Daftar `GET app/workspaces` belum berhalaman; pengajar kelas besar menerima satu baris per ruang peserta. Perlu paginasi atau penyaringan `class_seat` sebelum kelas besar.
