# Sakala Learn: Kelas dan Ruang Peserta

Kelas menempel di workspace tim biasa (host) yang profil batasnya mengizinkan. Setiap peserta yang bergabung mendapat **ruang peserta**: workspace bertipe `class_seat` miliknya sendiri, dengan pengajar dan mentor kelas sebagai `viewer`. Karena itu batas akses proyek, deployment, log, secret, dan credential database tetap ditegakkan policy workspace yang sudah ada: staf membaca proyek peserta tanpa pernah melihat nilai secret atau credential, dan peserta tidak bisa melihat ruang peserta lain (ADR-026, keputusan maintainer 30 November 2026).

Dokumen ini adalah kontrak irisan pertama: kelas, tautan kelas, dan bergabung. Penugasan, cek deployment, pengumpulan, unggah CSV, ringkasan pengajar, kelola staf, batas agregat kelas, dan siklus akhir kelas menyusul di rilis berikutnya.

Fitur ini hanya aktif bila `SAKALA_LEARN_ENABLED=true` (default mati). Selama mati, semua endpoint di bawah dijawab `404` tanpa `code`, seolah tidak ada, dan `learn.enabled` di `GET app/pilot-limits` bernilai `false`. Ruang peserta yang sudah ada tetap bisa dibuka anggotanya lewat endpoint workspace biasa.

## Menyalakan

1. Buat profil untuk ruang peserta lewat API admin (`POST /api/v1/admin/limit-profiles`). Usulan pilot di design ADR-026: 2 proyek, 1 container, 256 MB, 500 milli CPU, 4 build per jam, tidur 10 menit, database, Valkey, bucket, worker, jadwal, dan custom domain `0`.
2. Buat atau ubah profil host dengan field kelas di bawah, lalu pasang ke workspace tim yang dibuka untuk kelas (`PUT admin/workspaces/{id}/limit-profile`).
3. Nyalakan `SAKALA_LEARN_ENABLED=true`.

| Field profil batas | Tipe | Arti | `null` |
| --- | --- | --- | --- |
| `max_classrooms` | integer `0..100` | Kelas `active` dan `archived` yang boleh dimiliki tim di bawah profil ini. | `SAKALA_CLASSROOM_DEFAULT_MAX_COUNT`, kosong berarti `0` |
| `max_classroom_participants` | integer `0..500` | Peserta aktif per kelas. | `SAKALA_CLASSROOM_DEFAULT_MAX_PARTICIPANTS`, kosong berarti `10` |
| `classroom_seat_limit_profile_id` | UUID profil lain | Profil yang dipasang ke setiap ruang peserta baru, dengan `limit_profile_source = classroom`. Tidak boleh profil itu sendiri. | Ruang peserta memakai default tipe `class_seat`, yaitu default tim tanpa profil (`SAKALA_TEAM_*`) |
| `max_classroom_active_containers` | integer `0..1000` | Container berjalan semua ruang peserta satu kelas, dijumlah. **Disimpan, belum ditegakkan** sampai irisan batas agregat. | belum berlaku |
| `max_classroom_builds_per_hour` | integer `0..1000` | Build semua ruang peserta satu kelas per jam bergulir. **Disimpan, belum ditegakkan.** | belum berlaku |

Hanya workspace bertipe `team` yang bisa menjadi host. Workspace pribadi dan ruang peserta selalu punya batas kelas `0`, apa pun profilnya. Menghapus profil yang dipakai sebagai profil ruang peserta mengosongkan `classroom_seat_limit_profile_id` di profil host; ruang peserta yang sudah memakainya menahan penghapusan seperti biasa (`409 LIMIT_PROFILE_IN_USE`).

## Peran

| Peran | Disimpan di | Di host | Di ruang peserta | Di endpoint kelas |
| --- | --- | --- | --- | --- |
| Pengajar (`teacher`) | `classroom_staff` | `owner` atau `member` | `viewer` | membaca dan mengubah kelas, membuat dan mencabut tautan |
| Mentor (`mentor`) | `classroom_staff` | anggota peran apa pun | `viewer` | membaca kelas |
| Peserta | `classroom_enrollments` (`active`) | bukan anggota | `owner` ruangnya sendiri | membaca tautan dan bergabung |

Pembuat kelas menjadi pengajar pertamanya. Hak staf diperiksa ulang di setiap request: staf yang tidak lagi menjadi anggota host (pengajar: `owner` atau `member`) langsung ditolak `403` di endpoint kelas. Pemilik host yang bukan staf hanya melihat kelas di daftar, bukan isi kelasnya. Menambah mentor atau pengajar lain, dan menyinkronkan peran `viewer` di ruang peserta saat staf berubah, menyusul di irisan kelola staf.

## Ruang peserta (`class_seat`)

Ruang peserta adalah workspace biasa dengan `type = class_seat`. Ia muncul di `GET app/workspaces` milik peserta (peran `owner`) dan milik staf (peran `viewer`); Console menyembunyikan ruang yang perannya `viewer` dari pemilih workspace pengajar.

- Nama: `<nama kelas> · <nama peserta>`, dipotong 100 karakter. Slug dibuat dari nama kelas dan username peserta.
- Anggota: peserta sebagai `owner`, setiap staf kelas sebagai `viewer`. Pengajar yang bergabung ke kelasnya sendiri sebagai peserta tetap `owner` ruangnya.
- Tidak menghitung jatah tim peserta (`SAKALA_MAX_OWNED_TEAMS_PER_USER` hanya menghitung `team`).
- Aksi kelola ditutup di dua lapis. `WorkspacePolicy` menolak ganti nama, hapus, undang, ubah atau keluarkan anggota, dan keluar untuk siapa pun (`403` generik). Action-nya sendiri juga menolak dengan `409 WORKSPACE_MANAGED_BY_CLASSROOM` bila dipanggil jalur lain. Jadi peserta tidak bisa mengeluarkan pengajar atau mengundang teman, dan pengajar tidak bisa meninggalkan ruang peserta. Membaca ruang dan daftar anggotanya tetap terbuka untuk anggotanya, tanpa alamat email siapa pun, juga untuk peserta yang menjadi `owner`.
- Proyek, variabel, dan database di ruang peserta memakai endpoint yang sudah ada. Staf sebagai `viewer` membaca proyek, deployment, event, dan log, dan selalu ditolak `403` untuk nilai secret, credential database, bucket, dan Valkey, serta semua perubahan.

## Endpoint

Semua di bawah `/api/v1/app`, butuh sesi Console (`auth:web`). Pesan error berbahasa Indonesia; Console membaca `code`, seperti [Error Bisnis](API_CONVENTIONS.md#error-bisnis). Pengguna yang bukan anggota host atau bukan staf kelas menerima `403` generik tanpa `code`; ID yang tidak ada menjadi `404` tanpa `code`.

| Method | Path | Siapa | Body | Jawaban sukses | Error bisnis |
| --- | --- | --- | --- | --- | --- |
| `GET` | `workspaces/{workspace}/classrooms` | anggota host | – | `200` daftar `ClassroomResource`, terbaru dulu | – |
| `POST` | `workspaces/{workspace}/classrooms` | `owner`, `member` host | `name`, `ends_at`, `archive_days`, `asks_student_number` | `201` `ClassroomResource` | `422 CLASSROOM_LIMIT_REACHED` |
| `GET` | `classrooms/{classroom}` | pengajar, mentor | – | `200` `ClassroomResource` | – |
| `PATCH` | `classrooms/{classroom}` | pengajar | field mana pun dari `POST` | `200` `ClassroomResource` | – |
| `POST` | `classrooms/{classroom}/join-link` | pengajar | – | `201` `ClassroomJoinLinkResource` | `409 CLASSROOM_ARCHIVED` |
| `DELETE` | `classrooms/{classroom}/join-link` | pengajar | – | `204`, juga bila tidak ada tautan | – |
| `GET` | `classroom-invites/{token}` | akun login mana pun | – | `200` `ClassroomInviteResource` | `404 CLASSROOM_INVITE_INVALID` |
| `POST` | `classroom-invites/{token}/accept` | akun login, email terverifikasi | `student_number` | `201` `ClassroomEnrollmentResource` | `403 EMAIL_VERIFICATION_REQUIRED`, `404 CLASSROOM_INVITE_INVALID`, `409 CLASSROOM_ARCHIVED`, `409 CLASSROOM_ALREADY_JOINED`, `422 CLASSROOM_FULL` |

Dua endpoint `classroom-invites` dibatasi `SAKALA_CLASSROOM_JOIN_RATE_LIMIT` request per menit per akun (default `10`, jawaban `429` bawaan Laravel). `{token}` hanya menerima huruf, angka, `-`, dan `_`, paling panjang 128; bentuk lain menjadi `404` route tanpa `code`.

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
| `ends_at` | string ISO 8601 | Kelas selesai. Setelah lewat, bergabung dan membuat tautan ditolak `CLASSROOM_ARCHIVED`. |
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
| `token` | string, 43 karakter base64url | 32 byte acak. **Hanya ada di jawaban ini**: API menyimpan hash SHA-256-nya saja, jadi tautan yang hilang tidak bisa dibaca ulang dan harus dibuat baru (tautan lama langsung mati). Console membentuk `/kelas/gabung/{token}`. |
| `expires_at` | string ISO 8601 | 14 hari sejak dibuat. |

Membuat tautan lagi menggantinya: token lama langsung dijawab `CLASSROOM_INVITE_INVALID`. Satu kelas punya satu tautan.

### `ClassroomInviteResource`

Halaman gabung hanya **menampilkan**. Membuka tautan tidak bergabung, jadi pemindai tautan di email atau chat tidak memasukkan siapa pun. Akun yang emailnya belum terverifikasi tetap bisa membaca.

| Field | Tipe | Arti |
| --- | --- | --- |
| `classroom` | object | `id` (UUID), `name`, `ends_at` (ISO 8601), `asks_student_number` (boolean). |
| `host_name` | string | Nama workspace tim host. |
| `teacher_names` | array of string | Nama pengajar, yang paling lama dulu. Tanpa email, username, atau data peserta. |
| `seat_workspace_id` | string UUID atau null | Ruang peserta pemanggil bila sudah bergabung. |
| `can_join` | boolean | `true` bila bergabung sekarang akan berhasil. |
| `join_error_code` | `EMAIL_VERIFICATION_REQUIRED` \| `CLASSROOM_ARCHIVED` \| `CLASSROOM_ALREADY_JOINED` \| `CLASSROOM_FULL` \| null | Kode yang akan dijawab bergabung saat ini, diperiksa dalam urutan itu. Bergabung memeriksa ulang di bawah kunci. |

### `ClassroomEnrollmentResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `id` | string UUID | ID keanggotaan peserta. |
| `classroom_id` | string UUID | Kelasnya. |
| `status` | `active` | Status keanggotaan. Status lain (diundang, keluar) datang bersama CSV dan keluarkan peserta. |
| `source` | `link` | Cara bergabung. `csv` dan `lti` menyusul. |
| `student_number` | string atau null | NIM yang diisi; `null` bila kelas tidak memintanya. |
| `joined_at` | string ISO 8601 | Waktu bergabung. |
| `seat_workspace` | object | `id`, `name`, `slug`, `type` (`class_seat`). |

### Error

| `code` | HTTP | Kapan | Field tambahan |
| --- | --- | --- | --- |
| `CLASSROOM_LIMIT_REACHED` | `422` | Host sudah punya `limit` kelas. Workspace pribadi, ruang peserta, dan tim tanpa profil host (dengan default `0`) menerima `limit: 0`. Dihitung di bawah row lock workspace host. | `limit`, `current` (integer) |
| `CLASSROOM_FULL` | `422` | Peserta aktif sudah `limit`. Dihitung di bawah row lock kelas, jadi dua permintaan tidak bisa sama-sama mengambil tempat terakhir. | `limit` (integer) |
| `CLASSROOM_ARCHIVED` | `409` | Kelas tidak `active` atau `ends_at` sudah lewat: bergabung dan membuat tautan ditolak. | – |
| `CLASSROOM_INVITE_INVALID` | `404` | Token salah, sudah diganti, dicabut, atau kedaluwarsa. Jawabannya sama untuk semua kasus, jadi mencoba token tidak memberi tahu token mana yang pernah ada. | – |
| `CLASSROOM_ALREADY_JOINED` | `409` | Akun sudah peserta aktif kelas itu. | `seat_workspace_id` (string UUID atau null) |
| `EMAIL_VERIFICATION_REQUIRED` | `403` | Bergabung dengan email akun yang belum terverifikasi. Diperiksa sebelum token. | – |
| `WORKSPACE_MANAGED_BY_CLASSROOM` | `409` | Action kelola workspace dipanggil untuk ruang peserta. Lewat HTTP, policy sudah menolak lebih dulu dengan `403`. | – |
| `WORKSPACE_NOT_EMPTY` | `409` | Menghapus tim yang masih menjadi host kelas (status apa pun). | `classrooms` (integer), selain field yang sudah ada |

## `GET app/pilot-limits`

Bertambah blok `learn` untuk workspace yang diminta:

| Field | Tipe | Arti |
| --- | --- | --- |
| `learn.enabled` | boolean | Mengikuti `SAKALA_LEARN_ENABLED`. Selama `false`, Console menyembunyikan menu Kelas. |
| `learn.max_classrooms` | integer | Kelas yang boleh dimiliki workspace ini; selalu `0` untuk workspace pribadi dan ruang peserta. |
| `learn.current_classrooms_count` | integer | Kelas `active` dan `archived` yang dimilikinya. Console menawarkan "Buat kelas" selama di bawah `max_classrooms`. |

`limit_profile.source` bisa bernilai `classroom` untuk ruang peserta.

## Invariant dan konkurensi

| Invariant | Ditegakkan oleh | Kunci |
| --- | --- | --- |
| Satu keanggotaan aktif per akun per kelas | index unik parsial `classroom_enrollments_active_user_unique (classroom_id, user_id) WHERE status = 'active'` | Bergabung memeriksa di bawah row lock kelas; pelanggaran index dipetakan ke `CLASSROOM_ALREADY_JOINED` |
| Satu ruang per keanggotaan | `classroom_enrollments.seat_workspace_id` unik | – |
| Token unik | `classrooms.join_token_hash` unik | – |
| Peserta tidak melewati `max_classroom_participants` | hitungan di bawah row lock kelas | `SELECT ... FOR UPDATE` pada `classrooms` lewat hash token, sehingga tautan yang diganti di tengah jalan dijawab `CLASSROOM_INVITE_INVALID` |
| Kelas tidak melewati `max_classrooms` | hitungan di bawah row lock workspace host | Lock yang sama dipakai menghapus tim |
| Host tidak hilang selama punya kelas | FK `classrooms.host_workspace_id` `RESTRICT`, ditambah cek di `DeleteTeamWorkspaceAction` dan `DeleteAccountAction` | – |

Urutan kunci bergabung: `classrooms`, lalu `limit_profiles` profil ruang peserta (shared, seperti memasang profil). Membuat kelas hanya mengunci `workspaces`. Tidak ada jalur yang mengunci keduanya dalam urutan terbalik. Test bersamaan ada di `tests/Feature/Concurrency/ClassroomLockingTest.php` (PostgreSQL).

## Audit dan data pribadi

| Aksi | Subjek | Metadata |
| --- | --- | --- |
| `classroom.created` | kelas | `host_workspace_id`, `asks_student_number`, `archive_days` |
| `classroom.updated` | kelas | `host_workspace_id`, `fields` (nama field yang berubah, tanpa nilainya) |
| `classroom.join_link_created` | kelas | `host_workspace_id`, `replaced` |
| `classroom.join_link_revoked` | kelas | `host_workspace_id` |
| `classroom.joined` | kelas | `host_workspace_id`, `enrollment_id`, `seat_workspace_id`, `source` |
| `workspace.created` | ruang peserta | `type` (`class_seat`), `classroom_id` |

Audit hanya memuat ID, peran, dan nama field. Nama kelas, nama orang, email, NIM, dan token tidak pernah masuk audit. Alias subjek di API admin adalah `classroom`.

Data yang disimpan untuk peserta di irisan ini: keanggotaan, NIM (bila kelas memintanya), dan waktu bergabung. Staf melihatnya bersama nama akun lewat ruang peserta. Pemberitahuan privasi untuk data ini (privasi-v5) harus berlaku sebelum fitur dinyalakan di production.

## Belum di irisan ini

- Hapus akun peserta belum punya cabang untuk ruang peserta: keanggotaannya terhapus, ruangnya tertinggal dengan staf sebagai `viewer` saja, dan `classroom_enrollments.user_id` menjadi `null`. Cabang ini datang bersama siklus akhir kelas.
- Menghapus akun pengajar menghapus baris staf-nya (`cascade`), termasuk pengajar terakhir. Aturan "pengajar terakhir tidak bisa keluar" datang bersama kelola staf.
- Batas agregat kelas (`max_classroom_active_containers`, `max_classroom_builds_per_hour`) belum diperiksa saat deploy.
