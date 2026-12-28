# Sakala Learn: Kelas dan Ruang Peserta

Kelas menempel di workspace tim biasa (host) yang profil batasnya mengizinkan. Setiap peserta yang bergabung mendapat **ruang peserta**: workspace bertipe `class_seat` miliknya sendiri, dengan pengajar dan mentor kelas yang masih sah sebagai `viewer`. Karena itu batas akses proyek, deployment, log, secret, dan credential database tetap ditegakkan policy workspace yang sudah ada: staf membaca proyek peserta tanpa pernah melihat nilai secret atau credential, dan peserta tidak bisa melihat ruang peserta lain (ADR-026, keputusan maintainer 30 November 2026).

Dokumen ini adalah kontrak irisan Learn: kelas, tautan kelas, bergabung, menghapus kelas kosong (A1); kelola staf, daftar peserta, unggah CSV dengan undangan email, kirim ulang dan cabut undangan, serta penyapu undangan kedaluwarsa (A2); lalu penugasan, cek deployment, pengumpulan, dan ringkasan pengajar (A3, [Penugasan](#penugasan-irisan-a3)); lalu batas container dan build bersama per kelas (A4, [Batas agregat kelas](#batas-agregat-kelas-irisan-a4)); lalu akhir kelas, mengeluarkan peserta, dan memindahkan proyek ke workspace pribadi (A5, [Akhir kelas](#akhir-kelas-irisan-a5)); lalu snapshot tenggat, survei pengajar, ekspor akun, dan alat admin (A6, [Metrik pilot dan admin](#metrik-pilot-dan-admin-irisan-a6)).

Fitur ini hanya aktif bila `SAKALA_LEARN_ENABLED=true` (default mati). Selama mati, semua endpoint di bawah dijawab `404` tanpa `code`, seolah tidak ada, dan `learn.enabled` di `GET app/pilot-limits` bernilai `false`. Ruang peserta yang sudah ada tetap bisa dibuka anggotanya lewat endpoint workspace biasa. Dua hal sengaja tetap berjalan saat fitur mati: penyapu `classrooms:sweep` dan `POST app/projects/{project}/move-to-personal` ([alasannya](#saat-learn-dimatikan)).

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
| `max_classroom_active_containers` | integer `0..1000` | Container berjalan semua ruang peserta satu kelas, dijumlah ([Batas agregat kelas](#batas-agregat-kelas-irisan-a4)). `0`: tidak ada container ruang peserta yang boleh berjalan. | `SAKALA_CLASSROOM_DEFAULT_MAX_ACTIVE_CONTAINERS`, kosong berarti `3` |
| `max_classroom_builds_per_hour` | integer `0..1000` | Build semua ruang peserta satu kelas dalam 60 menit bergulir. `0`: tanpa batas kelas (batas build ruang peserta sendiri tetap berlaku). | `SAKALA_CLASSROOM_DEFAULT_MAX_BUILDS_PER_HOUR`, kosong berarti `20` |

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

Proyek yang dibuat di ruang peserta juga mulai dengan `search_hidden: true`, supaya tugas kelas tidak muncul di mesin pencari. Pesertanya boleh mengizinkannya lewat pengaturan proyek, dan pindah ke workspace pribadi tidak mengubah pilihannya. Lihat [Mesin pencari](API_CONVENTIONS.md#mesin-pencari).

Admin yang melepas profil dari ruang peserta (`PUT admin/workspaces/{id}/limit-profile` dengan `null`) mengembalikannya ke profil ruang peserta kelasnya (sumber `classroom`), atau ke default di atas bila host tidak punya profil ruang peserta.

## Peran

| Peran | Disimpan di | Syarat di host | Di ruang peserta | Di endpoint kelas |
| --- | --- | --- | --- | --- |
| Pengajar (`teacher`) | `classroom_staff` | `owner` atau `member` | `viewer` | membaca, mengubah, dan menghapus kelas; membuat, membaca ulang, dan mencabut tautan; menambah, mengubah, dan mencabut staf; mengunggah CSV; mengirim ulang dan mencabut undangan |
| Mentor (`mentor`) | `classroom_staff` | anggota peran apa pun | `viewer` | membaca kelas, daftar staf, dan daftar peserta |
| Peserta | `classroom_enrollments` (`active`) | bukan anggota | `owner` ruangnya sendiri | bergabung lewat tautan atau undangan |

Pembuat kelas menjadi pengajar pertamanya. Hak staf mengikuti syarat host itu di dua tempat:

- **Endpoint kelas** memeriksa staf dan keanggotaan host di setiap request.
- **Ruang peserta**: saat seseorang bergabung, hanya staf yang memenuhi syarat yang ditambahkan sebagai `viewer`. Saat staf keluar dari host, dikeluarkan, atau pengajar diturunkan menjadi `viewer` di host, transaction yang sama menghapus baris `viewer`-nya di semua ruang peserta kelas host itu dan baris `classroom_staff`-nya (audit `classroom.staff_removed` dengan `reason`: `left_host`, `removed_from_host`, atau `demoted_in_host`). Mentor yang diturunkan menjadi `viewer` tetap sah. Staf yang menghapus akun kehilangan semua keanggotaan dan baris stafnya bersama akun itu.

Pemilik host yang bukan staf hanya melihat kelas di daftar, bukan isi kelasnya, dan tidak bisa mengangkat dirinya menjadi staf: hanya pengajar kelas yang menambah staf.

### Kelas selalu punya pengajar

Setiap kelas yang belum `purged` punya minimal satu pengajar, kecuali admin sengaja mencabut pengajar terakhirnya ([Alat admin](#alat-admin)), dengan pola yang sama seperti `LAST_WORKSPACE_OWNER` untuk pemilik tim. Semua jalan yang membuat pengajar terakhir berhenti menjadi pengajar ditolak `409 CLASSROOM_LAST_TEACHER`, dan tidak ada yang berubah:

| Jalan | Endpoint |
| --- | --- |
| Dicabut dari staf, termasuk mencabut diri sendiri | `DELETE app/classrooms/{classroom}/staff/{staff}` |
| Diubah menjadi mentor | `PATCH app/classrooms/{classroom}/staff/{staff}` |
| Keluar dari host | `POST app/workspaces/{workspace}/leave` |
| Dikeluarkan dari host | `DELETE app/workspaces/{workspace}/members/{member}` |
| Diturunkan menjadi `viewer` di host | `PATCH app/workspaces/{workspace}/members/{member}` |
| Menghapus akun | `DELETE auth/account` |

`classroom_ids` di jawaban menyebut semua kelas yang akan kehilangan pengajar terakhirnya. Jalan keluarnya: tambahkan pengajar lain dulu, atau hapus kelasnya kalau belum ada peserta aktif (`DELETE app/classrooms/{id}`). Endpoint workspace dan akun di atas juga bisa menjawab `409 LAST_WORKSPACE_OWNER` seperti sebelumnya; dokumen OpenAPI belum memuat kode itu (kekurangan lama, di luar Learn), jadi Console membaca `code` dari body, bukan dari tipe yang dihasilkan.

Aturan ini sengaja memilih menolak, bukan menunjuk pengganti otomatis (misalnya pemilik host): pemilik host yang bukan staf tidak boleh melihat peserta tanpa diangkat oleh pengajar (design ADR-026 §4). Kalau pengajar terakhir tidak bisa dihubungi, admin yang menangani: menunjuk pengajar pengganti dari anggota host (`POST admin/classrooms/{classroom}/teachers`), mencabut pengajar terakhir (`POST admin/classrooms/{classroom}/staff/{staff}/revoke`, satu-satunya jalan yang boleh membuat kelas tanpa pengajar), atau mengakhiri kelasnya (`POST admin/classrooms/{classroom}/end`). Lihat [Alat admin](#alat-admin).

**Mematikan Learn setelah dipakai.** Aturan ini tetap berlaku saat `SAKALA_LEARN_ENABLED=false`, karena dijaga di jalan workspace dan akun yang tidak ikut mati. Selama fitur mati, endpoint staf dan kelas dijawab `404`, jadi pengajar terakhir yang ingin keluar dari tim atau menghapus akun tidak punya jalan sendiri untuk menunjuk pengganti atau menghapus kelasnya. Sebelum mematikan Learn di instalasi yang sudah punya kelas, hapus kelas yang tidak dipakai lagi selagi fitur masih menyala. Setelah fitur mati, admin menanganinya lewat [Alat admin](#alat-admin), yang sengaja tetap menyala saat `SAKALA_LEARN_ENABLED=false`.

## Ruang peserta (`class_seat`)

Ruang peserta adalah workspace biasa dengan `type = class_seat`. Ia muncul di `GET app/workspaces` milik peserta (peran `owner`) dan milik staf (peran `viewer`); Console menyembunyikan ruang yang perannya `viewer` dari pemilih workspace pengajar.

### Menemukan kelas dari ruang peserta

`WorkspaceResource` (`GET app/workspaces`, `GET app/workspaces/{workspace}`, dan jawaban workspace lainnya) punya field `classroom`, **selalu ada**:

| Field | Tipe | Arti |
| --- | --- | --- |
| `classroom` | object atau null | Untuk `type = class_seat`: kelas pemilik ruang itu. `null` untuk `personal` dan `team`, termasuk tim host kelas. |
| `classroom.id` | string UUID | ID kelas. Peserta membuka `GET app/classrooms/{id}/me/assignments`; staf membuka halaman kelas. |
| `classroom.name` | string | Nama kelas saat ini. Jangan menebaknya dari nama ruang (`<kelas> · Kursi <n>`), yang terpotong di 100 karakter dan tidak ikut berubah saat kelas diganti namanya. |
| `classroom.status` | `ClassroomStatus`: `active` \| `archived` \| `purged` | Status kelas ([Akhir kelas](#akhir-kelas-irisan-a5)). |
| `classroom.ends_at` | string ISO 8601 | Akhir kelas. Setelah lewat, semua penulisan peserta dan pengajar dijawab `409 CLASSROOM_ARCHIVED`, jadi Console bisa menonaktifkan tombolnya lebih dulu. |
| `classroom.purge_at` | string ISO 8601 atau null | Kapan data peserta kelas dihapus (`ends_at` + `archive_days`); `null` selama kelas berjalan. |
| `classroom.seat_status` | `active` \| `removed` | `removed` bila pengajar mengeluarkan peserta pemilik ruang ini: deploy dan proyek baru di ruang ini ditolak `409 CLASSROOM_PARTICIPANT_REMOVED`. Skema OpenAPI-nya `ClassroomEnrollmentStatus`, tetapi ruang yang masih ada hanya pernah `active` atau `removed`. |
| `classroom.seat_deletes_at` | string ISO 8601 atau null | Kapan ruang ini dan proyeknya dihapus kalau tidak dipindahkan dulu: `purge_at` kelas, atau untuk `removed` 14 hari setelah dikeluarkan (atau `purge_at` bila lebih cepat). `null` selama ruang tidak akan dihapus. Bahan banner "Kelas selesai" di Console. |

Resource ini hanya dikirim ke anggota workspace itu: peserta pemiliknya dan staf kelas sebagai `viewer`. Peserta lain, staf kelas lain, dan pemilik host yang bukan staf mendapat `403` di `GET app/workspaces/{workspace}` dan tidak melihat ruangnya di daftar, jadi tidak pernah menerima field ini. Daftar workspace memuat kelas semua ruang peserta dengan satu query (relasi `Workspace::seatClassroom()` lewat `classroom_enrollments.seat_workspace_id`), dan tanpa query tambahan bila tidak ada ruang peserta; jumlah query daftar sama untuk 1 atau banyak ruang (`ClassroomDiscoveryTest`).

Tidak ada `GET app/me/classrooms`. Daftar kelas peserta adalah ruang di `GET app/workspaces` dengan `type = class_seat` dan `role = owner`, beserta `classroom`-nya; Console sudah memuat daftar itu di setiap halaman, jadi menu "Kelas" bekerja di browser mana pun tanpa menyimpan apa pun di browser. Satu sumber untuk kursi dan kelas juga menghindari dua daftar yang bisa berbeda.

- Nama: `<nama kelas> · Kursi <n>`, dengan `n` urutan bergabung di kelas itu, paling panjang 100 karakter. Nama dan username peserta tidak dipakai, karena nama workspace tampil di halaman proyek, email, dan audit. Slug dibuat dari nama itu.
- Anggota: peserta sebagai `owner`, staf yang sah sebagai `viewer`. Pengajar yang bergabung ke kelasnya sendiri sebagai peserta tetap `owner` ruangnya.
- Tidak menghitung jatah tim peserta (`SAKALA_MAX_OWNED_TEAMS_PER_USER` hanya menghitung `team`).
- Aksi kelola ditutup di dua lapis. `WorkspacePolicy` menolak ganti nama, hapus, undang, ubah atau keluarkan anggota, dan keluar untuk siapa pun (`403` generik). Action-nya sendiri juga menolak dengan `409 WORKSPACE_MANAGED_BY_CLASSROOM` bila dipanggil jalur lain. Jadi peserta tidak bisa mengeluarkan pengajar atau mengundang teman, dan pengajar tidak bisa meninggalkan ruang peserta. Membaca ruang dan daftar anggotanya tetap terbuka untuk anggotanya, tanpa alamat email siapa pun, juga untuk peserta yang menjadi `owner`.
- Proyek, variabel, dan database di ruang peserta memakai endpoint yang sudah ada. Staf sebagai `viewer` membaca proyek, deployment, event, dan log, dan selalu ditolak `403` untuk nilai secret, credential database, bucket, dan Valkey, serta semua perubahan.
- **Peserta menghapus akun**: ruang pesertanya (juga ruang yang sudah `removed`) ikut dihapus seperti workspace pribadi. Proyeknya lewat jalur hapus proyek biasa (secret langsung dihapus, baris menunggu purge tanpa workspace), database, bucket, dan Valkey-nya di-drop di node (`WorkspaceContentEraser`, jalur yang sama dengan purge kelas). Keanggotaannya menjadi `ended`: NIM, nama dan alamat CSV, `user_id`, dan `seat_workspace_id` dikosongkan, submission dan hasil ceknya dihapus, barisnya tetap untuk hitungan kelas (audit `classroom.enrollment_ended`, `reason: account_deleted`). Tempatnya di kelas kosong lagi.
- **Ekspor akun** (`GET auth/account/export`) memuat data Learn milik akun itu sendiri, lihat [Ekspor akun](#ekspor-akun).

## Endpoint

Semua di bawah `/api/v1`. Pesan error berbahasa Indonesia; Console membaca `code`, seperti [Error Bisnis](API_CONVENTIONS.md#error-bisnis). Di endpoint `app/*`, pengguna yang bukan anggota host atau bukan staf kelas menerima `403` generik tanpa `code`; ID yang tidak ada menjadi `404` tanpa `code` dengan body `{"message": "Data tidak ditemukan."}`, sama untuk semua resource API dan tanpa nama model atau ID ([Resource tidak ditemukan](API_CONVENTIONS.md#resource-tidak-ditemukan)).

| Method | Path | Siapa | Body | Jawaban sukses | Error bisnis |
| --- | --- | --- | --- | --- | --- |
| `GET` | `app/workspaces/{workspace}/classrooms` | anggota host | – | `200` daftar `ClassroomResource`, terbaru dulu | – |
| `POST` | `app/workspaces/{workspace}/classrooms` | `owner`, `member` host | `name`, `ends_at`, `archive_days`, `asks_student_number` | `201` `ClassroomResource` | `422 CLASSROOM_LIMIT_REACHED` |
| `GET` | `app/classrooms/{classroom}` | pengajar, mentor | – | `200` `ClassroomResource` | – |
| `PATCH` | `app/classrooms/{classroom}` | pengajar | field mana pun dari `POST` | `200` `ClassroomResource` | `409 CLASSROOM_ENDED_BY_ADMIN` (mengubah `ends_at` kelas yang diakhiri admin), `409 CLASSROOM_PURGED`, `409 CLASSROOM_PURGE_STARTED`, `422 errors.archive_days` ([Memperpanjang](#mengakhiri-lebih-awal-dan-memperpanjang)) |
| `POST` | `app/classrooms/{classroom}/end` | pengajar | – | `200` `ClassroomResource` (`archived`) | `409 CLASSROOM_ARCHIVED`, `409 CLASSROOM_PURGED` |
| `DELETE` | `app/classrooms/{classroom}` | pengajar | – | `204` | `409 CLASSROOM_NOT_EMPTY`, `409 CLASSROOM_REMOVED_SEATS_PENDING` ([Menghapus kelas dengan peserta yang dikeluarkan](#menghapus-kelas-dengan-peserta-yang-dikeluarkan)) |
| `GET` | `app/classrooms/{classroom}/join-link` | pengajar | – | `200` `ClassroomJoinLinkResource` | `404 CLASSROOM_JOIN_LINK_MISSING` |
| `POST` | `app/classrooms/{classroom}/join-link` | pengajar | – | `201` `ClassroomJoinLinkResource` | `409 CLASSROOM_ARCHIVED` |
| `DELETE` | `app/classrooms/{classroom}/join-link` | pengajar | – | `204`, juga bila tidak ada tautan | – |
| `GET` | `public/classroom-invites/{token}` | siapa pun, **tanpa sesi** | – | `200` `ClassroomInviteResource` | `404 CLASSROOM_INVITE_INVALID`, `409 CLASSROOM_ARCHIVED` |
| `POST` | `app/classroom-invites/{token}/accept` | akun login, email terverifikasi | `student_number` | `201` `ClassroomEnrollmentResource` | `403 EMAIL_VERIFICATION_REQUIRED`, `404 CLASSROOM_INVITE_INVALID`, `409 CLASSROOM_ARCHIVED`, `409 CLASSROOM_ALREADY_JOINED`, `409 CLASSROOM_PARTICIPANT_REMOVED` (hanya lewat tautan kelas), `422 CLASSROOM_FULL` (hanya lewat tautan kelas) |
| `GET` | `app/classrooms/{classroom}/staff` | pengajar, mentor | – | `200` daftar `ClassroomStaffResource`, pengajar dulu, lalu yang paling lama | – |
| `POST` | `app/classrooms/{classroom}/staff` | pengajar | `user_id`, `role` | `201` `ClassroomStaffResource` | `422 CLASSROOM_STAFF_NOT_ELIGIBLE`, `409 CLASSROOM_ALREADY_STAFF` |
| `PATCH` | `app/classrooms/{classroom}/staff/{staff}` | pengajar | `role` | `200` `ClassroomStaffResource` | `422 CLASSROOM_STAFF_NOT_ELIGIBLE`, `409 CLASSROOM_LAST_TEACHER` |
| `DELETE` | `app/classrooms/{classroom}/staff/{staff}` | pengajar | – | `204` | `409 CLASSROOM_LAST_TEACHER` |
| `GET` | `app/classrooms/{classroom}/participants` | pengajar, mentor | query `status`, `page`, `per_page` | `200` halaman `ClassroomParticipantResource` | – |
| `POST` | `app/classrooms/{classroom}/roster/preview` | pengajar | multipart `file` | `200` `ClassroomRosterPreviewResource` | `422 CLASSROOM_ROSTER_INVALID`, `409 CLASSROOM_ARCHIVED` |
| `POST` | `app/classrooms/{classroom}/roster/import` | pengajar | multipart `file` | `200` `ClassroomRosterImportResource` | `422 CLASSROOM_ROSTER_INVALID`, `422 CLASSROOM_FULL`, `409 CLASSROOM_ARCHIVED`, `429 CLASSROOM_INVITE_RATE_LIMITED`, `503 EMAIL_DELIVERY_UNAVAILABLE` |
| `POST` | `app/classrooms/{classroom}/invitations/{invitation}/resend` | pengajar | – | `200` `ClassroomParticipantResource` | `422 CLASSROOM_FULL`, `409 CLASSROOM_ARCHIVED`, `429 CLASSROOM_INVITE_RATE_LIMITED`, `503 EMAIL_DELIVERY_UNAVAILABLE` |
| `DELETE` | `app/classrooms/{classroom}/invitations/{invitation}` | pengajar | – | `204` | `429` bawaan Laravel (batas permintaan) |
| `DELETE` | `app/classrooms/{classroom}/participants/{enrollment}` | pengajar | – | `200` `ClassroomParticipantResource` (`removed`) | `404` tanpa `code` bila bukan peserta aktif kelas itu; `429` bawaan Laravel |
| `POST` | `app/projects/{project}/move-to-personal` | `owner` ruang peserta, **juga saat fitur mati** | – | `200` `ProjectResource` | `403`, `409 PROJECT_MOVE_BLOCKED`, `409 PROJECT_MOVED`, `422 PROJECT_MOVE_QUOTA_EXCEEDED` |

`{staff}`, `{invitation}`, dan `{enrollment}` dicari lewat kelasnya (scoped binding), jadi ID milik kelas lain menjadi `404` tanpa `code`. `{enrollment}` mengeluarkan hanya peserta `active`; undangan, baris yang sudah `removed` atau `ended`, juga `404`. `{invitation}` hanya cocok dengan undangan yang belum diterima, hidup atau kedaluwarsa; baris yang sudah `active` juga `404` di sana. Semua `404` itu, juga untuk `{workspace}` dan `{classroom}`, memakai body generik yang sama, jadi Console tidak bisa (dan tidak perlu) membedakan ID salah dari baris yang sudah diterima atau dicabut. Validasi gagal menjawab `422` dengan `errors.<field>`.

Batas permintaan (jawaban `429` bawaan Laravel):

- `GET public/classroom-invites/{token}`: `SAKALA_CLASSROOM_INVITE_RATE_LIMIT` per menit **per IP** (default `60`, cukup untuk satu kelas di balik satu NAT kampus yang membuka tautan bersamaan).
- `POST app/classroom-invites/{token}/accept`: `SAKALA_CLASSROOM_JOIN_RATE_LIMIT` per menit **per akun** (default `10`).
- `roster/preview`, `roster/import`, `invitations/{invitation}/resend`, `DELETE invitations/{invitation}`, dan `DELETE participants/{enrollment}`: `SAKALA_CLASSROOM_ROSTER_RATE_LIMIT` per menit **per akun** (default `10`). Email undangan punya batas harian sendiri, di [Email undangan](#email-undangan).

`{token}` hanya menerima huruf, angka, `-`, dan `_`, paling panjang 128; bentuk lain menjadi `404` route tanpa `code`.

Token ada di path, jadi nginx image API tidak menulis access log untuk path `/api/v1/(public|app)/classroom-invites/` (`docker/nginx/default.conf`, `map $request_uri`). Error log nginx tetap memuat baris request bila upstream PHP gagal, dan proxy di depan nginx (Caddy, Cloudflare) punya log sendiri; keduanya di luar repository ini.

### Body membuat dan mengubah kelas

| Field | Tipe | Wajib di `POST` | Aturan | Default |
| --- | --- | --- | --- | --- |
| `name` | string | ya | maks. 120 karakter | – |
| `ends_at` | string tanggal-waktu ISO 8601 | ya | setelah sekarang, sebelum 366 hari dari sekarang. Offset dihormati dan disimpan dalam UTC (`10:00+07:00` menjadi `03:00Z`); tanpa offset dibaca UTC, lihat [konvensi waktu](API_CONVENTIONS.md#waktu) | – |
| `archive_days` | integer | tidak | `7..90`, hari data peserta disimpan setelah kelas selesai (dipakai irisan akhir kelas) | `30` |
| `asks_student_number` | boolean | tidak | bergabung meminta NIM; perubahan berlaku untuk peserta yang bergabung setelahnya | `false` |

Di `PATCH` semua field opsional; field yang tidak dikirim tidak berubah. Validasi gagal menjawab `422` dengan `errors.<field>`.

### Body bergabung

| Field | Tipe | Aturan |
| --- | --- | --- |
| `student_number` | string atau null | Huruf, angka, titik, dan tanda hubung, maks. 32 karakter. Wajib bila kelas `asks_student_number` (kosong menjawab `422` dengan `errors.student_number`), diabaikan dan disimpan `null` bila tidak. |

### Body staf

| Field | Tipe | Wajib | Aturan |
| --- | --- | --- | --- |
| `user_id` | integer | ya, di `POST` | `user.id` dari `GET app/workspaces/{host}/members`. Akun yang tidak ada dijawab sama dengan yang bukan anggota: `422 CLASSROOM_STAFF_NOT_ELIGIBLE`. |
| `role` | `teacher` \| `mentor` | ya | Pengajar harus `owner` atau `member` host; mentor anggota peran apa pun. |

Menambah staf langsung memasang `viewer` di semua ruang peserta kelas itu, dan mencabutnya langsung menghapus baris itu, di transaction yang sama. Staf yang juga peserta tetap `owner` ruangnya sendiri. Mengubah peran tidak mengubah ruang peserta (keduanya `viewer`).

### `ClassroomStaffResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `id` | string UUID | ID baris staf, untuk `PATCH` dan `DELETE`. |
| `role` | `teacher` \| `mentor` | Peran di kelas. |
| `added_at` | string ISO 8601 atau null | Kapan menjadi staf kelas ini. |
| `user` | object | `id` (integer), `name`, `username`, `avatar_url` (string atau null). Tanpa email. |

### Unggah CSV

Dua langkah, file yang sama dikirim dua kali sebagai `multipart/form-data` dengan field `file`: `roster/preview` memeriksa tanpa mengubah apa pun, `roster/import` memeriksa ulang di bawah row lock kelas lalu mengundang baris yang siap. Tidak ada yang disimpan di antara keduanya.

| Aturan file | Nilai |
| --- | --- |
| Ukuran | paling besar 256 KB (`422` dengan `errors.file`) |
| Encoding | UTF-8, dengan atau tanpa BOM. Selain itu `CLASSROOM_ROSTER_INVALID` `reason: encoding` (di Excel: simpan sebagai "CSV UTF-8") |
| Pemisah | koma atau titik koma, dipilih dari baris judul |
| Baris judul | baris pertama, tidak peka huruf besar: `nama` atau `name`, `email` atau `e-mail`, dan opsional `nim`, `npm`, atau `nomor`. Kolom lain diabaikan. Tanpa `nama` dan `email`: `reason: header` |
| Baris | paling banyak 200 baris data (`reason: too_many_rows`); baris kosong dilewati tetapi tetap menghitung nomor baris; tanpa baris data: `reason: empty` |
| Kutipan | RFC 4180: nilai berkutip boleh berisi pemisah, kutip ganda (`""`), atau baris baru; sel berbaris banyak tetap satu nomor baris, seperti di spreadsheet. Dibaca dengan [`league/csv`](https://csv.thephpleague.com/) (MIT, The PHP League) |
| Kolom lain | diabaikan, termasuk kolom judul kosong atau bernama sama (ekspor SIAKAD sering begitu): hanya kolom nama, email, dan NIM yang dipetakan menurut posisinya |

Setiap baris data mendapat satu hasil:

| `status` | Arti | `issues` yang mungkin |
| --- | --- | --- |
| `ready` | sah dan baru; impor mengundangnya | kosong |
| `skipped` | sudah ada di daftar kelas; impor membiarkannya | `already_invited` (undangan hidup atau kedaluwarsa dengan alamat ini; kirim ulang lewat endpoint undangan), `already_participant` (peserta aktif yang diundang dari CSV dengan alamat ini) |
| `invalid` | ada masalah; impor melewatinya | `malformed` (sel lebih banyak dari kolom judul, biasanya koma di nama tanpa kutip), `name_missing`, `name_too_long` (lebih dari 120 karakter), `name_invalid` (memuat karakter kontrol, baris baru, tab, atau tanda format tak terlihat seperti penanda arah teks `U+202E`; Unicode `Cc`, `Cf`, `U+2028`, `U+2029`), `email_missing`, `email_invalid` (gagal `email:rfc`, lebih dari 254 karakter, atau domain tanpa titik, berakhiran titik, atau berupa alamat IP seperti `[10.0.0.1]` dan `10.0.0.1`; hanya sintaks, tanpa cek DNS), `student_number_invalid` (bukan 1 sampai 32 huruf, angka, titik, atau tanda hubung), `duplicate_email` dan `duplicate_student_number` (nilai sama di dua baris file: **kedua baris** dilewati), `student_number_taken` (NIM sudah dipakai peserta atau undangan kelas ini, dan bukan milik baris CSV dengan alamat yang sama) |

Alamat dibandingkan setelah `trim` dan huruf kecil, **hanya dengan alamat yang pernah diundang lewat CSV** (`invited_email`). Email akun peserta tidak pernah dibandingkan, supaya pratinjau tidak bisa dipakai menebak apakah sebuah alamat adalah email akun peserta: jawaban untuk alamat itu sama persis dengan alamat yang tidak dipakai siapa pun. Akibatnya peserta yang bergabung lewat tautan bisa diundang lagi bila CSV menyebut alamat akunnya; undangan itu ditolak `409 CLASSROOM_ALREADY_JOINED` saat diterima, dan pengajar bisa mencabutnya. NIM hanya diperiksa dan disimpan bila kelas `asks_student_number`; bila tidak, kolom NIM diabaikan.

Impor bersifat semua atau tidak sama sekali: kalau baris siap lebih banyak dari tempat tersisa, jawabannya `422 CLASSROOM_FULL` dan tidak ada yang diundang (pesannya untuk pengajar, lihat [Error](#error)); kalau email melewati batas harian, `429 CLASSROOM_INVITE_RATE_LIMITED`. Mengimpor file yang sama lagi tidak menggandakan apa pun: baris yang sudah diundang menjadi `skipped`.

### `ClassroomRosterPreviewResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `delimiter` | `,` \| `;` | Pemisah yang dipakai file. |
| `rows_count` | integer | Baris data yang terbaca, tanpa baris kosong. |
| `ready_count`, `skipped_count`, `invalid_count` | integer | Jumlah per `status`. |
| `places_left` | integer | Tempat tersisa sekarang: batas kelas dikurangi peserta aktif dan undangan hidup. |
| `fits` | boolean | Semua baris siap muat. Kalau `false`, impor menjawab `CLASSROOM_FULL`. |
| `rows` | array | Semua baris data sesuai urutan file. |
| `rows[].line` | integer | Nomor baris seperti di spreadsheet (judul = 1). |
| `rows[].status` | `ready` \| `skipped` \| `invalid` | Hasilnya. |
| `rows[].issues` | array of string | Enum di atas; kosong bila `ready`. Di OpenAPI berupa `$ref` ke skema `ClassroomRosterIssue` (dan `status` ke `ClassroomRosterRowStatus`), yang dibuat langsung dari enum PHP, jadi nilai baru seperti `name_invalid` tidak bisa tertinggal dari dokumen. Console menampilkan nilai yang tidak dikenal sebagai masalah umum. |
| `rows[].name`, `rows[].email` | string | Nilai dari file apa adanya (email huruf kecil), juga yang diawali `=`, `+`, `-`, `@`, tab, atau `'`. JSON bukan spreadsheet, jadi nilai seperti `=HYPERLINK("x")` hanya teks di sini, dan Console wajib me-render-nya sebagai teks (interpolasi Svelte `{value}` sudah begitu; jangan `{@html}`). Pengaman formula (`SpreadsheetCell::neutralize()`, `EscapeFormula` dari `league/csv`) hanya dipakai saat menulis file CSV, misalnya ekspor daftar peserta nanti. |
| `rows[].student_number` | string atau null | NIM dari file apa adanya; `null` bila kelas tidak meminta NIM atau sel kosong. |

### `ClassroomRosterImportResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `invited_count` | integer | Baris yang diundang; setiap alamat menerima satu email setelah request selesai. |
| `skipped_count`, `invalid_count` | integer | Baris yang dibiarkan dan dilewati. Pratinjau menyebut rinciannya. |

### Undangan

Setiap baris yang diimpor menjadi baris `classroom_enrollments` berstatus `invited` dengan `source = csv`: nama dan alamat dari CSV, NIM (bila kelas memintanya), hash SHA-256 token, dan kedaluwarsa **14 hari**. Tokennya 32 byte acak base64url, hanya ada di email, dan halaman Console-nya sama dengan tautan kelas: `/kelas/gabung/{token}`.

- **Membaca** `GET public/classroom-invites/{token}` menjawab `ClassroomInviteResource` dengan `kind: invitation`, tanpa nama, alamat, atau NIM dari CSV. `student_number_provided` hanya memberi tahu apakah baris CSV-nya punya NIM, bukan NIM-nya.
- **Menerima** `POST app/classroom-invites/{token}/accept` mengubah baris yang sama menjadi `active`, membuat ruang peserta seperti bergabung lewat tautan, dan menghapus hash tokennya (sekali pakai). Undangan yang hidup sudah memegang tempatnya, jadi menerima tidak pernah dijawab `CLASSROOM_FULL`.
- **Bergabung lewat tautan kelas dengan alamat undangan.** Akun yang email terverifikasinya sama persis (huruf kecil) dengan undangan hidup di kelas itu, lalu bergabung lewat tautan kelas, memakai undangan itu: barisnya menjadi `active` (`source` tetap `csv`, NIM dari CSV menang), tokennya mati, dan hanya satu tempat terpakai. Varian alamat seperti `nama+kelas@...` atau titik di Gmail dianggap alamat lain dan bergabung sebagai baris `link` baru; undangan aslinya tetap memegang tempat sampai kedaluwarsa atau dicabut. Undangan yang sudah kedaluwarsa tidak dipakai.
- **Akun yang menerima boleh memakai email lain** (design §5, keputusan nomor 7). Token membuktikan akses ke kotak surat itu; pengajar melihat akun penerima di samping baris CSV-nya (`account` di daftar peserta), jadi undangan yang diteruskan ke orang lain terlihat. Akun yang sudah aktif di kelas dijawab `409 CLASSROOM_ALREADY_JOINED` dan undangan itu tetap menunggu.
- **NIM** dari CSV menang atas yang diketik saat bergabung. Kalau kelas meminta NIM dan baris CSV tidak punya, `student_number` wajib diisi saat bergabung. Console meminta NIM hanya bila `asks_student_number` bernilai `true` dan `student_number_provided` bukan `true`.
- **NIM yang diketik berbeda dari CSV diabaikan, tidak ditolak** (keputusan 1 Desember 2026). Yang disimpan dan dijawab di `ClassroomEnrollmentResource.student_number` adalah NIM dari CSV, jadi peserta melihat NIM mana yang dipakai. Alasannya: daftar dari pengajar adalah catatan resminya; jalur bergabung lewat tautan kelas dengan alamat undangan tidak bisa memberi tahu klien bahwa ada undangan, jadi di sana NIM ketikan memang harus diabaikan, dan aturan yang sama di kedua jalur lebih mudah dipahami; menolak hanya saat berbeda membuat pemegang token bisa mencoba NIM satu per satu sampai lolos.
- **Kedaluwarsa**: setelah 14 hari token dijawab `404 CLASSROOM_INVITE_INVALID` seperti token salah, barisnya tampil `expired` dan tidak lagi memegang tempat.
- **Kirim ulang** membuat token dan kedaluwarsa baru; token lama langsung mati. Undangan yang sudah kedaluwarsa memegang tempat lagi, jadi butuh tempat kosong (`422 CLASSROOM_FULL`, dengan pesan untuk pengajar).
- **Cabut** menghapus baris beserta nama, alamat, dan NIM-nya; tokennya mati dan tempatnya kosong.
- **Penyapu** `classrooms:prune-invitations` (per jam) menghapus undangan yang kedaluwarsa lebih dari **30 hari** beserta nama, alamat, dan NIM-nya. Ia berjalan walaupun `SAKALA_LEARN_ENABLED` mati, karena hanya menghapus data pribadi yang sudah lewat masa simpan.

#### Email undangan

Email `classroom-invitation` ([EMAIL.md](EMAIL.md)) berisi teks tetap: nama kelas, nama tim host, nama pengajar yang mengimpor atau mengirim ulang, satu tombol ke `/kelas/gabung/{token}`, dan masa berlaku. Nama, NIM, dan isi CSV lain tidak pernah masuk email, dan pengajar tidak bisa menambah teks bebas. Email dikirim lewat queue setelah transaction selesai, jadi impor yang gagal tidak mengirim apa pun.

| Batas harian | Variabel | Default | Berlaku untuk |
| --- | --- | --- | --- |
| per kelas | `SAKALA_CLASSROOM_INVITE_EMAILS_PER_CLASS_PER_DAY` | `200` | impor dan kirim ulang |
| seluruh instalasi | `SAKALA_CLASSROOM_INVITE_EMAILS_PER_DAY` | `300` | impor dan kirim ulang |
| per alamat | `SAKALA_CLASSROOM_INVITE_EMAILS_PER_ADDRESS_PER_DAY` | `3` | impor dan kirim ulang, di semua kelas |

Batas ini terpisah dari kuota email reset kata sandi. Impor yang akan melewati salah satunya, termasuk batas per alamat untuk **satu saja** baris siapnya, ditolak seluruhnya dengan `429 CLASSROOM_INVITE_RATE_LIMITED`: `remaining` adalah jumlah email dari permintaan itu yang masih bisa keluar sekarang (di dalam batas kelas dan instalasi, dan hanya ke alamat yang belum mencapai batasnya), dan `retry_after` detik sampai batas yang tercapai mulai lagi. Karena impor ikut menghitung per alamat, pola cabut lalu impor ulang tidak bisa mengirim lebih dari 3 email per alamat per hari, dan cabut undangan juga dibatasi `SAKALA_CLASSROOM_ROSTER_RATE_LIMIT`. Penghitung naik di dalam transaction, di bawah row lock kelas, jadi hitungan per kelas tepat; kalau transaction gagal (misalnya database menolak baris), penghitungnya dikembalikan dan tidak ada kuota yang terpakai. Dua kelas yang mengimpor bersamaan bisa melewati batas instalasi paling banyak satu impor. Alamat dihitung sebagai hash SHA-256 di cache. Selama instalasi tidak bisa mengirim email (`SAKALA_EMAIL_DELIVERY_ENABLED`), impor dan kirim ulang dijawab `503 EMAIL_DELIVERY_UNAVAILABLE` sebelum file dibaca; pratinjau tetap jalan, dan tautan kelas tidak butuh email.

### `ClassroomParticipantResource`

Satu baris daftar peserta, untuk pengajar dan mentor kelas itu. Urutan: baris yang paling dulu dibuat. Halaman standar Laravel (`data`, `links`, `meta`), `per_page` 1 sampai 100, default 25. Query `status` menyaring per keadaan.

| Field | Tipe | Arti |
| --- | --- | --- |
| `id` | string UUID | ID enrollment; pada undangan juga `{invitation}` untuk kirim ulang dan cabut. |
| `status` | `invited` \| `expired` \| `active` \| `removed` \| `ended` | `invited`: undangan masih berlaku. `expired`: undangan lewat kedaluwarsa, bisa dikirim ulang. `active`: sudah bergabung. `removed`: dikeluarkan pengajar; ruangnya tidur sampai `seat_deletes_at`. `ended`: akun peserta dihapus, atau kelas sudah di-purge. Dihitung saat dibaca, jadi tepat tanpa menunggu penyapu. |
| `source` | `link` \| `csv` | Bergabung lewat tautan kelas, atau diundang dari CSV. |
| `invited_name` | string atau null | Nama di baris CSV; `null` untuk baris tautan dan setelah `ended`. |
| `invited_email` | string atau null | Alamat di baris CSV, huruf kecil; `null` untuk baris tautan dan setelah `ended`. Disebut di design §7 ("email, hanya baris CSV"). |
| `student_number` | string atau null | NIM; `null` bila kelas sekarang tidak meminta NIM atau belum diisi. |
| `account` | object atau null | Akun yang bergabung atau menerima undangan: `id` (integer), `name`, `username`, `github_username` (string atau null, dari login GitHub). `null` sebelum diterima dan setelah `ended`. **Email akun tidak pernah ada.** |
| `seat_workspace_id` | string UUID atau null | Ruang peserta, untuk membuka proyeknya sebagai `viewer`; `null` sebelum bergabung. |
| `invited_at` | string ISO 8601 atau null | Kapan email undangan terakhir dikirim; `null` untuk baris tautan. |
| `invite_expires_at` | string ISO 8601 atau null | Kedaluwarsa undangan yang belum diterima; `null` setelah diterima dan untuk baris tautan. |
| `joined_at` | string ISO 8601 atau null | Kapan bergabung; `null` untuk undangan. |
| `removed_at` | string ISO 8601 atau null | Kapan pengajar mengeluarkannya; `null` untuk baris lain. |
| `seat_deletes_at` | string ISO 8601 atau null | Kapan ruang dan proyeknya dihapus: untuk `removed` 14 hari setelah `removed_at` atau `purge_at` kelas bila lebih cepat; untuk `active` `purge_at` kelas setelah kelas selesai. `null` tanpa ruang dan selama kelas berjalan. |

### `ClassroomResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `id` | string UUID | ID kelas. |
| `host_workspace_id` | string UUID | Workspace tim tempat kelas menempel. |
| `name` | string | Nama kelas. |
| `status` | `active` \| `archived` \| `purged` | `active`: berjalan. `archived`: selesai; proyek peserta tidur, deploy ditolak, data disimpan sampai `purge_at`. `purged`: data peserta sudah dihapus; baris kelas, penugasan, dan jumlahnya tetap. |
| `ends_at` | string ISO 8601 | Kelas selesai. Setelah lewat, bergabung, membaca tautan publik, dan membuat tautan ditolak `CLASSROOM_ARCHIVED`. Mengakhiri lebih awal memindahkannya ke saat itu. |
| `ended_by_admin_at` | string ISO 8601 atau null | Admin Sakala mengakhiri kelas ini ([Alat admin](#alat-admin)). Selama terisi, mengubah `ends_at` lewat `PATCH` dijawab `409 CLASSROOM_ENDED_BY_ADMIN`; Console menonaktifkan tanggal selesai dan menyebut bahwa admin yang membukanya lagi. |
| `archive_days` | integer | Hari data disimpan setelah selesai. |
| `archived_at` | string ISO 8601 atau null | Kapan kelas menjadi `archived`; `null` selama berjalan. |
| `purge_at` | string ISO 8601 atau null | Kapan ruang peserta dan data peserta dihapus (`ends_at` + `archive_days`), ditetapkan saat kelas selesai; `null` sebelumnya. |
| `purged_at` | string ISO 8601 atau null | Kapan data peserta dihapus; `null` sampai `purged`. |
| `asks_student_number` | boolean | Bergabung meminta NIM. |
| `participants_count` | integer | Peserta aktif. |
| `invitations_count` | integer | Undangan CSV yang belum diterima dan belum kedaluwarsa. Masing-masing memegang satu tempat. |
| `expired_invitations_count` | integer | Undangan CSV yang sudah lewat kedaluwarsa, belum diterima, dan belum dihapus penyapu (paling lama 30 hari setelah kedaluwarsa). Tidak memegang tempat; pengajar bisa mengirim ulang atau mencabutnya. Dihitung saat dibaca dari `invite_expires_at`, sama seperti status `expired` di daftar peserta, jadi tepat tanpa menunggu penyapu. Di daftar kelas dihitung di query yang sama (satu subquery per hitungan), jadi jumlah query tidak bertambah dengan jumlah kelas. |
| `max_participants` | integer | Tempat di kelas, dari profil host atau default instalasi: peserta aktif ditambah undangan hidup tidak melewatinya. |
| `role` | `teacher` \| `mentor` \| null | Peran pemanggil di kelas; `null` untuk anggota host yang bukan staf. |
| `join_link_expires_at` | string ISO 8601 atau null | Kedaluwarsa tautan kelas yang berlaku; `null` bila tidak ada, sudah kedaluwarsa, kelas sudah selesai, atau pemanggil bukan staf. Token tidak pernah ada di sini. |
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
| `kind` | `link` \| `invitation` | Token tautan kelas, atau token dari email undangan. Keduanya diterima dengan `POST .../accept` yang sama. |
| `expires_at` | string ISO 8601 | Kapan tautan atau undangan ini berhenti berlaku. |
| `student_number_provided` | boolean atau null, selalu ada | Untuk `kind: invitation`: `true` bila baris CSV undangan ini membawa NIM, yang dipakai saat bergabung menggantikan NIM ketikan; `false` bila tidak. Selalu `null` untuk `kind: link`, karena tautan kelas tidak tahu siapa yang membukanya. NIM-nya sendiri tidak pernah ada di jawaban ini. |

Apakah akun ini bisa bergabung (email belum terverifikasi, sudah bergabung, kelas penuh) baru diketahui dari jawaban `POST .../accept`.

### `ClassroomEnrollmentResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `id` | string UUID | ID keanggotaan peserta. |
| `classroom_id` | string UUID | Kelasnya. |
| `status` | `active` \| `ended` | Saat bergabung selalu `active`. `ended` berarti akun peserta sudah dihapus; baris seperti itu tidak lagi terhubung ke akun mana pun, jadi tidak muncul di jawaban untuk peserta. |
| `source` | `link` \| `csv` | Cara bergabung: tautan kelas, atau undangan dari CSV. `lti` menyusul. |
| `student_number` | string atau null | NIM yang diisi; `null` bila kelas tidak memintanya. |
| `joined_at` | string ISO 8601 | Waktu bergabung. |
| `seat_workspace` | object | `id`, `name`, `slug`, `type` (`class_seat`). |

### Error

| `code` | HTTP | Kapan | Field tambahan |
| --- | --- | --- | --- |
| `CLASSROOM_LIMIT_REACHED` | `422` | Host sudah punya `limit` kelas. Workspace pribadi, ruang peserta, dan tim tanpa profil host (dengan default `0`) menerima `limit: 0`. Dihitung di bawah row lock workspace host. | `limit`, `current` (integer) |
| `CLASSROOM_FULL` | `422` | Peserta aktif ditambah undangan hidup sudah `limit` (bergabung lewat tautan, kirim ulang undangan kedaluwarsa), atau baris siap sebuah impor tidak muat. Dihitung di bawah row lock kelas, jadi dua permintaan tidak bisa sama-sama mengambil tempat terakhir. `code` sama di semua jalur; `message` menyapa pemanggilnya: saat bergabung "Kelas ini sudah penuh. Hubungi pengajarmu.", saat impor dan kirim ulang kalimat untuk pengajar (kurangi baris, cabut undangan yang tidak dipakai, atau minta admin Sakala menaikkan batas peserta kelas). | `limit` (integer) |
| `CLASSROOM_ARCHIVED` | `409` | Kelas tidak `active` atau `ends_at` sudah lewat: bergabung, membaca tautan publik, membuat tautan, menambah, mengubah, dan mengurutkan penugasan, menautkan proyek, dan mengumpulkan ditolak; juga deploy (`POST .../deployments`, redeploy, rollback) dan membuat proyek, database, bucket, atau Valkey di ruang peserta kelas itu, dan `POST .../end` pada kelas yang sudah selesai. Bangun, baca, dan pindah proyek tetap jalan. | – |
| `CLASSROOM_PARTICIPANT_REMOVED` | `409` | Deploy, atau membuat proyek, database, bucket, atau Valkey di ruang peserta yang pemiliknya sudah dikeluarkan pengajar; bangun, baca, dan pindah proyek tetap jalan sampai ruangnya dihapus. Juga akun yang dikeluarkan yang mencoba bergabung lagi lewat **tautan kelas**; `message` di jalur ini meminta peserta menghubungi pengajar untuk diundang lagi. Undangan baru dari pengajar tetap bisa diterima. | – |
| `CLASSROOM_PURGE_STARTED` | `409` | `PATCH` yang mengubah `ends_at` atau `archive_days`, atau `POST admin/classrooms/{classroom}/reopen`, pada kelas `archived` yang `purge_at`-nya sudah lewat: penyapu sedang (atau akan) menghapus ruang pesertanya, jadi kelas tidak bisa dibuka kembali. Nama dan `asks_student_number` tetap bisa diubah. | – |
| `CLASSROOM_PURGED` | `409` | `PATCH`, `POST .../end`, atau `POST admin/classrooms/{classroom}/reopen` pada kelas yang sudah `purged`. Kelasnya masih bisa dibaca dan dihapus. | – |
| `PROJECT_MOVE_QUOTA_EXCEEDED` | `422` | Workspace pribadi tidak muat untuk proyek beserta yang ikut pindah. Tidak ada yang dipindahkan. | `resources`: array of `{resource, limit, in_use, needed}` (lihat [Pindah ke workspace pribadi](#pindah-ke-workspace-pribadi)) |
| `PROJECT_MOVE_BLOCKED` | `409` | Pindah tidak bisa sekarang. Tidak ada yang dipindahkan. | `reason` (`deployment_in_progress`, `resource_shared`, `name_taken`), `resource_type` (`database`, `bucket`, `valkey`, atau null), `resource_name` (string atau null) |
| `PROJECT_MOVED` | `409` | Deploy yang membaca proyek sebelum proyek dipindahkan. Tidak ada deployment dibuat; ulangi request-nya. | – |
| `CLASSROOM_INVITE_INVALID` | `404` | Token salah, sudah diganti, dicabut, atau kedaluwarsa. Jawabannya sama untuk semua kasus, jadi mencoba token tidak memberi tahu token mana yang pernah ada. | – |
| `CLASSROOM_ALREADY_JOINED` | `409` | Akun sudah peserta aktif kelas itu. Console membuka kelas (`classroom_id`) atau ruangnya (`seat_workspace_id`); nama kelas sudah ada dari `GET public/classroom-invites/{token}`. | `classroom_id` (string UUID, selalu ada), `seat_workspace_id` (string UUID atau null; `null` hanya bila dua permintaan bergabung bersamaan dan index unik yang menolak) |
| `CLASSROOM_JOIN_LINK_MISSING` | `404` | Kelas tidak punya tautan yang berlaku untuk disalin ulang. | – |
| `CLASSROOM_NOT_EMPTY` | `409` | Menghapus kelas yang masih punya peserta aktif. Dihitung di bawah row lock kelas. | `participants` (integer) |
| `CLASSROOM_REMOVED_SEATS_PENDING` | `409` | Menghapus kelas tanpa peserta aktif, tetapi ruang peserta yang dikeluarkan masih berisi proyek, database, bucket, atau Valkey. Ruang `removed` yang sudah kosong sudah dihapus. Kelas tidak dihapus. | `seats` (integer), `deletes_at` (string ISO 8601 atau null: `seat_deletes_at` paling akhir dari ruang itu) |
| `CLASSROOM_LAST_TEACHER` | `409` | Perubahan akan membuat kelas tanpa pengajar ([Kelas selalu punya pengajar](#kelas-selalu-punya-pengajar)). | `classroom_ids` (array of string UUID) |
| `CLASSROOM_STAFF_NOT_ELIGIBLE` | `422` | Akun bukan anggota host, atau `viewer` host yang diminta menjadi pengajar. | – |
| `CLASSROOM_ALREADY_STAFF` | `409` | Akun sudah staf kelas ini; ubah perannya dengan `PATCH`. Dijaga juga oleh index unik `(classroom_id, user_id)`. | – |
| `CLASSROOM_ROSTER_INVALID` | `422` | File CSV tidak bisa dibaca. Tidak ada yang diimpor. | `reason`: `encoding`, `header`, `empty`, `too_many_rows` |
| `CLASSROOM_INVITE_RATE_LIMITED` | `429` | Email undangan akan melewati batas harian kelas, instalasi, atau salah satu alamatnya. Tidak ada yang diundang atau dikirim. | `retry_after` (detik), `remaining` (email dari permintaan ini yang masih bisa keluar sekarang) |
| `EMAIL_DELIVERY_UNAVAILABLE` | `503` | Impor atau kirim ulang saat instalasi tidak bisa mengirim email. | – |
| `EMAIL_VERIFICATION_REQUIRED` | `403` | Bergabung dengan email akun yang belum terverifikasi. Diperiksa sebelum token. | – |
| `WORKSPACE_MANAGED_BY_CLASSROOM` | `409` | Action kelola workspace dipanggil untuk ruang peserta. Lewat HTTP, policy sudah menolak lebih dulu dengan `403`. | – |
| `WORKSPACE_NOT_EMPTY` | `409` | Menghapus tim yang masih menjadi host kelas (status apa pun). Hapus kelasnya dulu (`DELETE app/classrooms/{id}`). | `classrooms` (integer), selain field yang sudah ada |
| `ASSIGNMENT_LIMIT_REACHED` | `422` | Kelas sudah punya `limit` penugasan (50). Dihitung di bawah row lock kelas. | `limit` (integer) |
| `ASSIGNMENT_PROJECT_INVALID` | `422` | Proyek bukan di ruang peserta pemanggil untuk kelas ini (ruang lain, workspace pribadi atau tim, dihapus, atau tidak ada). Jawabannya sama untuk semua kasus. | – |
| `ASSIGNMENT_PROJECT_TAKEN` | `409` | Proyek sudah ditautkan ke penugasan lain. Dijaga juga oleh index unik `assignment_submissions.project_id`. | `assignment_id` (string UUID) |
| `ASSIGNMENT_PROJECT_MISSING` | `409` | Mengumpulkan tanpa proyek tertaut, atau proyeknya sudah dihapus. | – |
| `ASSIGNMENT_NOTHING_DEPLOYED` | `409` | Proyek tertaut tidak punya deployment aktif atau yang sedang antre/build. | – |
| `ASSIGNMENT_PAST_DUE` | `409` | `due_at` sudah lewat dan `allows_late` `false`. Pengumpulan sebelumnya tetap. | `due_at` (string ISO 8601) |
| `ASSIGNMENT_CHECK_RATE_LIMITED` | `429` | "Periksa ulang" melewati batas per proyek atau per kelas. Tidak ada yang diantrekan. | `retry_after` (integer, detik) |
| `CLASSROOM_CONTAINER_LIMIT` | `422` | Deploy, rollback, atau bangunkan dari Console akan membuat container semua ruang peserta kelas melewati `max_classroom_active_containers` ([Batas agregat kelas](#batas-agregat-kelas-irisan-a4)). Dihitung di bawah row lock kelas. | `limit`, `in_use` (integer) |
| `CLASSROOM_BUILD_LIMIT` | `429` | Ruang peserta kelas sudah memulai `limit` build dalam 60 menit terakhir. | `limit`, `in_use`, `retry_after` (integer, detik) |
| `CLASSROOM_ENDED_BY_ADMIN` | `409` | Pengajar mengubah `ends_at` kelas yang diakhiri admin. Seluruh request ditolak, field lain juga tidak berubah. Hanya admin yang membuka kelas lagi (`POST admin/classrooms/{classroom}/reopen`). | – |
| `CLASSROOM_NOT_ENDED` | `409` | Admin membuka lagi kelas yang masih berjalan. | – |
| `CLASSROOM_SURVEY_NOT_ELIGIBLE` | `409` | Pengajar yang baru menjadi pengajar setelah `ends_at` kelas (misalnya ditunjuk admin setelah kelas selesai) menjawab survei. Tidak ada yang disimpan. | – |
| `CLASSROOM_SURVEY_NOT_OPEN` | `409` | Menjawab survei pengajar sebelum kelas selesai (masih `active` dan `ends_at` belum lewat). Tidak ada yang disimpan. | `opens_at` (string ISO 8601, sama dengan `ends_at` kelas) |

## Batas agregat kelas (irisan A4)

Selain batas ruang peserta masing-masing, semua ruang peserta satu kelas berbagi dua batas dari profil host (design ADR-026 §4 dan §10, keputusan nomor 5): container yang berjalan bersamaan dan build per jam. Gunanya menjaga satu kelas tidak menghabiskan node yang dipakai semua pengguna. Pengajar tidak mengatur angkanya; admin memasangnya lewat profil host.

| Batas | Field profil host | `null` di profil, atau host tanpa profil | Default bawaan |
| --- | --- | --- | --- |
| Container berjalan semua ruang peserta kelas | `max_classroom_active_containers` | `SAKALA_CLASSROOM_DEFAULT_MAX_ACTIVE_CONTAINERS` | `3` |
| Build semua ruang peserta kelas per 60 menit bergulir | `max_classroom_builds_per_hour` | `SAKALA_CLASSROOM_DEFAULT_MAX_BUILDS_PER_HOUR` | `20` |

Variabel yang kosong (`KEY=`) berarti default bawaan, bukan `0`. `0` mengikuti batas workspace yang sejenis: `0` container berarti tidak ada container ruang peserta yang boleh berjalan (seperti `max_active_containers`), dan `0` build berarti batas build kelas mati (seperti `max_builds_per_hour`). Default bawaan sama dengan keputusan pilot (10 peserta, 3 container, 20 build per jam) dan sengaja kecil untuk self-host: node 2 vCPU dan 4 GB menjalankan sekitar 5 container 256 MB untuk semua pengguna. Instalasi dengan mesin yang lebih besar menaikkan kedua variabel itu, atau field profil host per kelas.

**Kapan diperiksa.** Hanya untuk proyek di workspace `class_seat`, setelah batas ruang peserta itu sendiri (jadi kode batas workspace yang sudah ada tetap dijawab lebih dulu), di `PilotRuntimeLimitService`:

| Jalur | Batas container kelas | Batas build kelas |
| --- | --- | --- |
| Deploy, redeploy, push otomatis, deploy ulang setelah rotasi credential atau database siap, rollback (`CreateDeploymentAction`) | ya, kalau deployment butuh container lebih banyak dari yang dipegang proyek sekarang | ya, kecuali deployment yang memakai ulang image (`build.mode = reused`) |
| Bangunkan dari Console (`POST app/projects/{id}/wake`) dan dari halaman tidur (`POST public/projects/{slug}/wake`) | ya, untuk semua replika dan worker deployment yang tidur | – |
| Buka penangguhan oleh admin (`unsuspend`) | ya; kalau penuh, proyek dibuka tanpa dinyalakan (`wake = container_limit_reached`), seperti batas workspace | – |
| Restart (`POST app/projects/{id}/restart`) | tidak perlu: restart hanya untuk proyek `running` atau `crashed`, yang containernya sudah terhitung di batas kelas | – |

Container yang dihitung sama dengan batas workspace (`Project::heldContainers()`): replika dan worker setiap proyek ruang peserta kelas itu yang sedang melayani (termasuk `crashed`), atau yang deployment-nya masih berjalan, atau yang `WakeProject`-nya masih antre atau berjalan (proyek itu masih `sleeping` sampai node melapor, tetapi slotnya sudah dipegang; wake yang gagal, kedaluwarsa, atau dibatalkan melepasnya). Proyek yang tidur tanpa wake terbuka tidak dihitung. Aturan wake terbuka ini berlaku untuk batas workspace juga ([API_CONVENTIONS](API_CONVENTIONS.md)). Ruang peserta yang keanggotaannya sudah `ended` tetap dihitung selama proyeknya berjalan. Build yang dihitung juga sama dengan batas workspace: deployment proyek ruang peserta kelas itu (proyek yang sudah dihapus ikut) yang dibuat dalam 60 menit terakhir dan membangun image, apa pun statusnya.

Admin yang men-deploy tidak dibatasi, sama seperti batas workspace. Bangunkan berlaku untuk semua orang, admin juga, karena bisa datang dari pengunjung anonim. Batas berlaku selama ruang peserta ada, juga saat `SAKALA_LEARN_ENABLED` mati, supaya kelas yang fiturnya dimatikan tetap tidak menghabiskan node.

**Jawaban.** `422 CLASSROOM_CONTAINER_LIMIT` dan `429 CLASSROOM_BUILD_LIMIT` (tabel [Error](#error)). Tidak ada deployment atau command yang dibuat. Contoh:

```json
{
  "message": "Kelas sedang menjalankan 3 dari 3 aplikasi. Coba deploy lagi beberapa menit lagi; aplikasi yang tidak dibuka tidur sendiri setelah 10 menit.",
  "code": "CLASSROOM_CONTAINER_LIMIT",
  "limit": 3,
  "in_use": 3
}
```

```json
{
  "message": "Kelas ini sudah menjalankan 20 build dalam 60 menit terakhir, dan itu batas kelas. Coba deploy sekitar 12 menit lagi.",
  "code": "CLASSROOM_BUILD_LIMIT",
  "limit": 20,
  "in_use": 20,
  "retry_after": 712
}
```

| Field | Tipe | Arti |
| --- | --- | --- |
| `limit` | integer, selalu ada | Batas kelas yang berlaku saat itu. |
| `in_use` | integer, selalu ada | Container: yang sedang dijalankan semua ruang peserta kelas, termasuk container proyek ini sendiri kalau ia sudah berjalan. Build: build kelas dalam 60 menit terakhir. Bisa lebih besar dari `limit` kalau admin menurunkan batas. |
| `retry_after` | integer detik, hanya di `CLASSROOM_BUILD_LIMIT` | Sampai build tertua yang dihitung keluar dari jendela, paling kecil `1`. Nilai yang sama dikirim sebagai header `Retry-After`. |

`message` menyesuaikan diri: bangunkan memakai "Proyek ini belum bisa dibangunkan.", proyek dengan lebih dari satu container menyebut jumlahnya, dan bagian "tidur sendiri setelah N menit" memakai menit tidur ruang peserta itu (tidak ditulis kalau tidur otomatis mati). Console membaca `code`, bukan `message`. `CLASSROOM_BUILD_LIMIT` memakai `retry_after` seperti kode Learn lain, bukan `retry_after_seconds` milik `BUILD_RATE_LIMIT_EXCEEDED`.

Halaman tidur (`POST public/projects/{slug}/wake`) tidak pernah menjawab `CLASSROOM_CONTAINER_LIMIT`. Kelas yang penuh dijawab sama persis dengan workspace yang penuh, `409 PROJECT_WAKE_LIMIT_EXCEEDED` tanpa angka, supaya jawaban publik tidak membuka bahwa proyek itu milik kelas. Push GitHub yang ditolak batas kelas dilewati dengan alasan yang sudah ada (`active_container_limit` atau `build_rate_limit` di audit `project.auto_deploy_skipped`) dan notifikasi yang menyebut kelas; deploy ulang otomatis setelah rotasi credential memakai `skipped_reason` yang sama. Penolakan dicatat sebagai usage signal `rejected_limits` dengan `scope` `classroom` dan `limit_name` `max_classroom_active_containers` atau `max_classroom_builds_per_hour`.

**Posisi antrean.** Saat jam tenggat, deployment peserta bisa antre lama di node (design §10). `DeploymentResource.queue_position` (umum untuk semua pengguna, [API_CONVENTIONS](API_CONVENTIONS.md)) memberi perkiraan tempatnya di antrean build node selama `queue_state` `assigned`. Halaman penugasan peserta membaca deployment terbaru lewat `GET app/projects/{project}/deployments/{deployment}`.

**Kunci.** Deploy, bangunkan, dan buka penangguhan mengunci workspace (`FOR NO KEY UPDATE`), lalu baris kelas ruang peserta (`FOR NO KEY UPDATE`), lalu proyek (`ContainerSlotLock`). Kelas yang dikunci dipakai ulang untuk semua cek di transaction itu, jadi kelas dicari sekali per deploy. Dua ruang peserta di kelas yang sama dihitung bergantian, jadi slot terakhir hanya didapat satu. Build kelas juga dihitung di bawah kunci kelas itu (desain mengizinkan tanpa kunci; karena kunci sudah diambil untuk container, hitungannya jadi tepat). Kunci ruang peserta sengaja `FOR NO KEY UPDATE`, bukan `FOR UPDATE`: menambah staf memegang kelas lalu menulis baris `viewer` ke setiap ruang peserta, dan foreign key-nya mengambil `FOR KEY SHARE` pada baris ruang peserta. Dengan `FOR UPDATE`, deploy yang memegang ruang peserta lalu menunggu kelas akan deadlock dengan tambah staf (test `ClassroomCapacityLockingTest` membuktikannya gagal dengan `FOR UPDATE`). Semua penulis lain yang menghitung kuota workspace tetap bentrok dengan kunci ini.

## Penugasan (irisan A3)

Penugasan adalah apa yang diminta kelas: judul, deskripsi teks biasa, template GitHub opsional, satu syarat deployment ("path ini menjawab 2xx"), dan tenggat. Sakala mengecek syarat itu sekali setiap deployment proyek peserta yang tertaut berhasil, dan pengajar atau mentor bisa meminta cek ulang. Peserta menautkan satu proyek dari ruang pesertanya sendiri, lalu menekan "Kumpulkan". **Tidak ada nilai, skor, atau komentar penilaian di tabel, respons, atau audit mana pun** (design ADR-026 §4, keputusan 8 dan 9 tanggal 30 November 2026).

### Endpoint penugasan

Semua di bawah `/api/v1`, di balik `SAKALA_LEARN_ENABLED` (mati: `404`), dengan aturan `403` dan `404` yang sama seperti endpoint kelas di atas. "Peserta" berarti akun dengan keanggotaan `active` dan ruang peserta di kelas penugasan itu; "staf" berarti pengajar atau mentor kelas itu yang masih sah di host. Pemilik host yang bukan staf ditolak `403` di semua endpoint ini. Endpoint peserta tidak pernah menerima ID peserta lain: keanggotaan selalu dicari dari akun sesi.

| Method | Path | Siapa | Body | Jawaban sukses | Error bisnis |
| --- | --- | --- | --- | --- | --- |
| `GET` | `app/classrooms/{classroom}/assignments` | pengajar, mentor | – | `200` daftar `AssignmentResource`, menurut `position` | – |
| `POST` | `app/classrooms/{classroom}/assignments` | pengajar | [Body penugasan](#body-penugasan) | `201` `AssignmentResource` | `422 ASSIGNMENT_LIMIT_REACHED`, `409 CLASSROOM_ARCHIVED` |
| `PUT` | `app/classrooms/{classroom}/assignments/order` | pengajar | `assignment_ids`: setiap ID penugasan kelas tepat sekali, dalam urutan baru | `204` | `422` `errors.assignment_ids` bila daftar tidak lengkap atau ganda, `409 CLASSROOM_ARCHIVED` |
| `GET` | `app/assignments/{assignment}` | pengajar, mentor, peserta | – | `200` `AssignmentResource` | – |
| `PATCH` | `app/assignments/{assignment}` | pengajar | field mana pun dari [Body penugasan](#body-penugasan) | `200` `AssignmentResource` | `409 CLASSROOM_ARCHIVED` |
| `DELETE` | `app/assignments/{assignment}` | pengajar, juga setelah kelas selesai | – | `204`; submission dan cek ikut terhapus, proyek peserta tetap | – |
| `GET` | `app/assignments/{assignment}/summary` | pengajar, mentor | – | `200` `AssignmentSummaryResource` | – |
| `GET` | `app/assignments/{assignment}/participants` | pengajar, mentor | query `status`, `page`, `per_page` | `200` halaman `AssignmentParticipantResource` | – |
| `GET` | `app/assignments/{assignment}/participants/{enrollment}` | pengajar, mentor | – | `200` `AssignmentParticipantResource`, baris yang sama seperti di daftar | – |
| `GET` | `app/assignments/{assignment}/participants/{enrollment}/checks` | pengajar, mentor | – | `200` daftar `AssignmentCheckResource`, terbaru dulu | – |
| `POST` | `app/assignments/{assignment}/checks` | pengajar, mentor | `enrollment_id` (opsional) | `202` daftar `AssignmentCheckRequestResource` | `429 ASSIGNMENT_CHECK_RATE_LIMITED` |
| `GET` | `app/classrooms/{classroom}/me/assignments` | peserta | – | `200` daftar `ParticipantAssignmentResource`, menurut `position` | – |
| `GET` | `app/assignments/{assignment}/submission` | peserta | – | `200` `AssignmentProgressResource` miliknya | – |
| `PUT` | `app/assignments/{assignment}/project` | peserta | `project_id` (UUID) | `200` `AssignmentProgressResource` | `422 ASSIGNMENT_PROJECT_INVALID`, `409 ASSIGNMENT_PROJECT_TAKEN`, `409 CLASSROOM_ARCHIVED` |
| `POST` | `app/assignments/{assignment}/submission` | peserta | – | `200` `AssignmentProgressResource` | `409 ASSIGNMENT_PROJECT_MISSING`, `409 ASSIGNMENT_PAST_DUE`, `409 ASSIGNMENT_NOTHING_DEPLOYED`, `409 CLASSROOM_ARCHIVED` |
| `GET` | `app/assignments/{assignment}/submission/checks` | peserta | – | `200` daftar `AssignmentCheckResource` miliknya, terbaru dulu | – |

`{enrollment}` di `participants/{enrollment}`, `participants/{enrollment}/checks`, dan `enrollment_id` di `POST .../checks` dicari di kelas penugasan itu; ID dari kelas lain menjadi `404` generik. `participants/{enrollment}` dan `POST .../checks` juga menjawab `404` untuk keanggotaan yang tidak aktif (undangan, `ended`), sama dengan isi daftar peserta. Kelas dianggap selesai saat `ends_at` lewat, seperti di atas: membaca tetap terbuka, menulis ditolak `CLASSROOM_ARCHIVED` kecuali menghapus penugasan.

Di `POST app/classrooms/{classroom}/assignments` dan `PATCH app/assignments/{assignment}`, kelas yang sudah selesai menjawab `409 CLASSROOM_ARCHIVED` **sebelum validasi body**, setelah otorisasi: pengajar kelas itu menerima `409`, siapa pun yang lain tetap `403`. Tanpa urutan ini setiap `due_at` untuk kelas yang selesai jatuh setelah `ends_at` dan jawabannya menjadi `422 errors.due_at`. Action-nya memeriksa lagi di bawah row lock kelas.

### Body penugasan

| Field | Tipe | Wajib di `POST` | Aturan | Default |
| --- | --- | --- | --- | --- |
| `title` | string | ya | maks. 120 karakter, tanpa karakter kontrol atau tanda format tak terlihat (Unicode `Cc`, `Cf`, `U+2028`, `U+2029`) | – |
| `description` | string atau null | tidak | teks biasa, maks. 2.000 karakter, tanpa karakter kontrol selain tab dan baris baru. `null` atau kosong menghapusnya. **Console me-render-nya sebagai teks**, jangan sebagai HTML atau Markdown | `null` |
| `template_repository` | string atau null | tidak | alamat repository GitHub dalam bentuk apa pun yang diterima form proyek (`owner/repo`, URL-nya, halaman branch, bentuk SSH), dibaca dengan parser yang sama (`RepositoryParser`); disimpan sebagai `owner/repo`. `null` atau kosong menghapusnya | `null` |
| `check_path` | string | tidak | lihat [Path cek](#path-cek) | `/` |
| `due_at` | string tanggal-waktu ISO 8601 | ya | setelah sekarang, dan tidak setelah `ends_at` kelas. Offset dihormati dan disimpan dalam UTC; tanpa offset dibaca UTC, lihat [konvensi waktu](API_CONVENTIONS.md#waktu) | – |
| `allows_late` | boolean | tidak | pengumpulan setelah `due_at` diterima dan ditandai `late` | `true` |

Di `PATCH` semua field opsional; field yang tidak dikirim tidak berubah. Mengubah `due_at` atau `allows_late` tidak mengubah `late` pengumpulan yang sudah ada. Satu kelas paling banyak punya **50** penugasan (`AssignmentRules::MAX_PER_CLASSROOM`), supaya ringkasan dan putaran cek tetap terbatas. Validasi gagal menjawab `422` dengan `errors.<field>`.

### Path cek

`check_path` adalah kendali SSRF (design §12): API sendiri yang mengirim request, jadi path hanya boleh menunjuk tempat di host proyek itu. Aturannya di `App\Support\Learn\AssignmentCheckPath`:

- diawali tepat satu `/`, paling panjang **200** karakter (design §12);
- hanya huruf dan angka ASCII serta `-._~!$&'()*+,;=:/`, ditambah percent-encoding (`%` dan dua digit heksadesimal);
- tidak ada segmen kosong (`//` di mana pun) dan tidak ada segmen `.` atau `..`;
- setelah di-decode sekali, tidak boleh muncul `/` baru, `\`, `@`, `?`, `#`, `%`, spasi, atau karakter kontrol. Jadi `%2e%2e`, `%2f`, `%5c`, `%00`, `%20`, `%40`, `%3f`, `%23`, dan `%25` (encode ganda) ditolak;
- **query string tidak diterima.** `?` ditolak, mentah maupun ter-encode. Path kesehatan tidak butuh query, dan menolaknya membuat aturan lebih pendek dan mudah diuji. Kalau pilot butuh query, aturannya diperluas di irisan berikutnya;
- fragmen (`#`), skema (`http://...`), dan kredensial (`user@host`) tidak mungkin lolos karena aturan di atas.

Contoh diterima: `/`, `/health`, `/api/v1/status`, `/.well-known/health`, `/caf%C3%A9`. Contoh ditolak: `//evil.example/x`, `/@evil`, `/a\b`, `/a b`, `/health?x=1`, `/health#top`, `/a//b`, `/..`, `/%2e%2e/admin`, `/a%2fb`, `/a%00`, `/%252e`, `/100%`. Daftar lengkap kasus ada di `tests/Unit/Support/AssignmentCheckPathTest.php`.

**URL cek tidak pernah berasal dari masukan.** `AssignmentCheckUrl` membentuknya dari slug proyek dan domain proyek instalasi: `<scheme>://<slug>.<SAKALA_PROJECT_DEFAULT_DOMAIN>[:<port>]<check_path>`, dengan scheme dan port yang sama seperti `public_url` (`SAKALA_PROJECT_URL_SCHEME`, `SAKALA_PROJECT_URL_PORT`). Custom domain proyek tidak pernah dipakai, begitu juga `default_domain` yang tersimpan. Setelah dirakit, URL di-parse ulang (league/uri lewat `Illuminate\Support\Uri`) dan ditolak bila host atau path-nya bukan yang dimasukkan, atau ada kredensial, query, atau fragmen. Path lama yang tersimpan dicek ulang sebelum setiap request; yang tidak lolos tidak pernah diminta.

### Cek otomatis setelah deploy

Setiap kali deployment proyek yang tertaut ke penugasan berhasil dan menjadi deployment aktif proyek itu, API mengantrekan satu `RunAssignmentCheckJob`, dari `TransitionDeploymentAction` di tempat status `succeeded` diset. Pencarian submission dan pengiriman job berjalan **setelah transaction deploy commit** (`DB::afterCommit`), dan error apa pun di sana dilaporkan lalu ditelan, seperti email notifikasi: Learn tidak pernah menggagalkan atau membatalkan deployment. Job itu:

1. diam bila `SAKALA_LEARN_ENABLED` mati, submission atau proyeknya sudah tidak ada, deployment itu bukan lagi deployment aktif proyek (deployment yang lebih baru punya cek sendiri), atau proyek tidak `active` dan `running`. **Cek tidak pernah membangunkan proyek**;
2. mengirim satu `GET` ke URL cek dengan `User-Agent: Sakala-Learn-Check/1`, batas sambung **3 detik** dan batas **10 detik untuk seluruh request**, **tanpa mengikuti redirect**, dan tanpa mengunduh body. Request memakai handler cURL Guzzle (`CURLOPT_TIMEOUT_MS`), bukan stream handler yang batasnya hanya per jeda baca: server yang mengirim header sedikit demi sedikit tetap diputus di 10 detik. Status diambil di callback `on_headers`, yang langsung menghentikan transfer;
3. kalau jawabannya `404`, `502`, atau `503`, tidak mencatat apa pun dan mengantrekan dirinya lagi dengan jeda 2, 4, 8, lalu 16 detik (`AssignmentRules::DEPLOY_CHECK_RETRY_DELAYS_SECONDS`, total 30 detik, empat kali coba lagi). Deploy pertama proyek baru selesai beberapa detik sebelum Edge menyajikan route-nya, karena Edge membaca tabel route setiap beberapa detik dan API tidak tahu kapan route itu mulai dilayani; sampai saat itu Edge menjawab `404`, dan aplikasi yang belum siap di belakangnya `502` atau `503`. Coba ulang berhenti begitu jawabannya lain, dan percobaan terakhir dicatat apa pun jawabannya, jadi path yang memang `404` tetap tercatat `failed`, sekitar 30 detik lebih lambat. Setiap percobaan memeriksa ulang syarat di langkah 1, jadi deployment yang sudah digantikan berhenti tanpa request. Job tidak menunggu di worker: jedanya lewat `delay` antrean. "Periksa ulang" tidak dicoba ulang;
4. mencatat satu baris `assignment_checks` dan menyimpan paling banyak **20** cek terbaru per submission. Sebelum mencatat, deployment aktif proyek dibaca ulang di dalam transaction; kalau selama request berjalan deployment lain menjadi aktif, hasil cek ini dibuang, karena deployment baru punya ceknya sendiri.

| `result` | Arti | `http_status` |
| --- | --- | --- |
| `passed` | menjawab 2xx | statusnya |
| `failed` | menjawab selain 2xx, termasuk 3xx (redirect dicatat sebagai hasil, tidak diikuti) | statusnya |
| `unreachable` | gagal sambung, timeout, DNS, atau TLS | `null` |

Deployment proyek yang disuspend admin, deployment lama yang selesai terlambat, dan proyek yang dihapus tidak dicek. Kalau worker antrean mati, cek tidak tercatat dan peserta berstatus `unchecked` sampai dicek ulang (design §11).

**Antrean.** Job dikirim ke antrean `SAKALA_LEARN_CHECK_QUEUE` (config `sakala.learn.check_queue`, default `default`, jadi instalasi self-host tidak berubah). Satu cek bisa memegang worker sampai sekitar 10 detik. Untuk hosted, pakai `SAKALA_LEARN_CHECK_QUEUE=learn-checks` dan worker `php artisan queue:work --queue=default,learn-checks`: worker selalu mengambil email dan job lain di `default` lebih dulu, dan satu cek paling lama menunda job berikutnya sekitar 10 detik. Mengubah perintah worker di compose deployment adalah pekerjaan terpisah di `sakala-deployment`. `$timeout` job 15 detik (10 detik request ditambah 5 detik untuk memuat dan mencatat).

**Self-host dan domain internal.** URL cek selalu `<slug>.<SAKALA_PROJECT_DEFAULT_DOMAIN>`. Kalau instalasi self-host mengarahkan domain proyek itu ke alamat internal, pengajar bisa membuat API mengirim GET ke host di bawah domain itu dengan path pilihannya. Yang kembali ke pengajar hanya hasil (`passed`, `failed`, `unreachable`), status HTTP, dan durasi; body tidak pernah dibaca atau disimpan. Request cek melewati Edge dan router node seperti pengunjung biasa, jadi kemungkinan besar ikut dihitung sebagai aktivitas dan menunda tidur otomatis proyek itu satu kali (belum dibuktikan di staging).

### "Periksa ulang"

`POST app/assignments/{assignment}/checks` dengan `enrollment_id` memeriksa satu peserta; tanpa `enrollment_id` (atau `null`) memeriksa semua peserta aktif penugasan itu. Jawabannya `202` dengan satu baris per peserta yang diminta, dan request HTTP-nya berjalan di `RunAssignmentCheckJob` (trigger `manual`), jadi hasilnya dibaca kemudian lewat daftar cek atau ringkasan.

| `outcome` | `reason` | Arti |
| --- | --- | --- |
| `queued` | `null` | cek diantrekan untuk deployment aktif proyek itu |
| `skipped` | `sleeping` | proyek sedang tidur; tidak ada request, tidak dibangunkan |
| `skipped` | `not_running` | proyek tidak `running` (belum pernah deploy, berhenti, gagal, crash, sedang deploy) atau tidak `active` (disuspend) |
| `skipped` | `no_project` | belum ada proyek tertaut |
| `skipped` | `rate_limited` | hanya di putaran: proyek ini sudah dicek ulang dalam batas per proyeknya (misalnya lewat cek satu peserta semenit sebelumnya) |

Yang dilewati tidak dicatat di `assignment_checks`. Batasnya (design §12), dihitung di cache lewat `RateLimiter` dengan kunci per proyek dan per kelas:

| Batas | Variabel | Default |
| --- | --- | --- |
| cek satu proyek | `SAKALA_ASSIGNMENT_RECHECK_RATE_LIMIT` | 1 per menit per proyek |
| putaran semua peserta | `SAKALA_ASSIGNMENT_RECHECK_ROUND_RATE_LIMIT` | 1 per 10 menit per kelas (semua penugasan kelas itu bersama) |

Cek satu peserta yang melewati batas per proyek, dan putaran yang melewati batas per kelas, menjawab `429 ASSIGNMENT_CHECK_RATE_LIMITED` dengan `retry_after` (detik), dan tidak ada yang diantrekan. Di dalam putaran, proyek yang sudah melewati batas per proyeknya dilewati dengan `rate_limited`, jadi putaran tidak bisa mengenai satu proyek lebih sering daripada cek satu peserta. Setiap percobaan dihitung dengan satu increment cache yang atomik (nilai balik `RateLimiter::hit()`), jadi dua permintaan bersamaan tidak bisa sama-sama memakai jatah terakhir. Percobaan yang ditolak tetap dihitung di jendela yang sama.

### Menautkan proyek dan "Kumpulkan"

**Tautkan** (`PUT .../project`): proyek dicari di ruang peserta milik keanggotaan sesi, bukan di workspace yang disebut klien. Proyek di ruang peserta lain, di workspace pribadi, di tim, yang sudah dihapus, atau yang tidak ada mendapat jawaban yang sama, `422 ASSIGNMENT_PROJECT_INVALID`. Satu proyek hanya untuk satu penugasan (index unik `assignment_submissions.project_id`): proyek yang sudah tertaut ke penugasan lain mendapat `409 ASSIGNMENT_PROJECT_TAKEN` dengan `assignment_id`. Menautkan proyek yang sama lagi tidak mengubah apa pun. Menautkan proyek lain **mengosongkan pengumpulan yang sudah ada**, karena pengumpulan itu menunjuk deployment proyek sebelumnya; peserta menekan "Kumpulkan" lagi. Proyek yang dihapus peserta membuat statusnya `not_started` lagi, dan proyek lain bisa ditautkan.

**Kumpulkan** (`POST .../submission`, keputusan 9):

- butuh proyek tertaut (`409 ASSIGNMENT_PROJECT_MISSING`);
- mencatat deployment proyek saat itu: **deployment terbaru yang masih antre atau sedang build/start kalau ada**, kalau tidak deployment aktifnya (`409 ASSIGNMENT_NOTHING_DEPLOYED` bila keduanya tidak ada), beserta commit-nya dan **waktu request diterima** (`submitted_at`);
- `late` = `submitted_at` setelah `due_at`. Deployment yang masih antre saat tenggat tidak membuat pekerjaan terlambat, karena yang dihitung waktu tekan tombol;
- setelah `due_at`, bila `allows_late` `false`, ditolak `409 ASSIGNMENT_PAST_DUE` (dengan `due_at`), dan pengumpulan sebelumnya tetap;
- diterima walaupun cek terakhir gagal; Console menulis satu kalimat soal itu dari `status`;
- mengumpulkan lagi menimpa baris yang sama; setiap pengumpulan tercatat di audit (`assignment.submitted` dengan `resubmitted`);
- proyek tetap bisa di-deploy setelah dikumpulkan: staf melihat `submitted_commit_sha` dan `running_commit_sha` berdampingan.

`submitted_commit_sha` dari deployment yang masih antre bisa `null` saat ditekan (commit baru diketahui setelah checkout); respons lalu menampilkan commit deployment itu begitu ada. **Sisa risiko yang diterima (design §6):** deployment yang masih antre baru menentukan commit saat checkout, yaitu commit terbaru di branch saat itu. Jadi push yang dibuat setelah tenggat, sebelum deployment antre itu mulai, bisa ikut tercatat sebagai pengumpulan tepat waktu. Pengajar tetap melihat commit dan waktu deployment, dan GitHub mencatat waktu push.

### Status turunan

Status peserta dihitung saat dibaca dari data deployment dan cek, tidak disimpan (`AssignmentProgress::statusOf()`). "Deployment terbaru" adalah deployment proyek tertaut dengan `sequence` tertinggi yang tidak `cancelled`.

| `status` | Label di design | Aturan |
| --- | --- | --- |
| `not_started` | Belum mulai | belum ada proyek tertaut, atau proyeknya belum punya deployment |
| `moved` | Dipindahkan peserta | peserta memindahkan proyek tertaut ke workspace pribadinya (A5); yang sudah dikumpulkan tetap tampil, menautkan proyek lain memulai lagi |
| `in_progress` | Berjalan | deployment terbaru `queued` atau sedang build/start (status apa pun yang belum selesai) |
| `failed` | Gagal build | deployment terbaru `failed`; `failure_category` dari `DeploymentFailureClassifier` (sama dengan ringkasan admin), `unknown` tanpa kode |
| `unchecked` | (tambahan) | deployment terbaru berhasil, tetapi belum ada cek untuk deployment itu: cek masih antre, atau worker antrean mati |
| `unhealthy` | Tidak sehat | deployment terbaru berhasil, dan cek terbarunya untuk deployment itu `failed` atau `unreachable` |
| `healthy` | Sehat | deployment terbaru berhasil, dan cek terbarunya untuk deployment itu `passed` |

Status membaca **cek terbaru milik deployment terbaru**, bukan sekadar baris cek terbaru. Cek dari deployment yang lebih lama tidak pernah dipakai untuk deployment yang lebih baru: deployment baru yang belum dicek tampil `unchecked`, dan cek lambat deployment lama yang tercatat belakangan tidak menutupi hasil deployment baru. `last_check` tetap menampilkan cek terbaru dari deployment mana pun.

### `AssignmentResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `id` | string UUID | ID penugasan. |
| `classroom_id` | string UUID | Kelasnya. |
| `title` | string | Judul. |
| `description` | string atau null | Teks biasa; render sebagai teks. |
| `template_repository` | string atau null | `owner/repo` di GitHub. |
| `template_url` | string atau null | `https://github.com/<owner>/<repo>`. |
| `template_generate_url` | string atau null | Halaman "Use this template" GitHub, `https://github.com/<owner>/<repo>/generate`, untuk langkah "Buat repo dari template". Sakala tidak membuat repo atas nama peserta. |
| `check_path` | string | Path yang harus menjawab 2xx. |
| `due_at` | string ISO 8601 | Tenggat. |
| `allows_late` | boolean | Pengumpulan terlambat diterima dan ditandai. |
| `position` | integer | Urutan di kelas, mulai 1. |
| `created_at`, `updated_at` | string ISO 8601 | Waktu dibuat dan diubah. |

### `AssignmentProgressResource`

Posisi satu peserta pada satu penugasan. Untuk peserta lewat `GET .../submission`, `PUT .../project`, `POST .../submission`, dan `progress` di `ParticipantAssignmentResource`; untuk staf sebagai `progress` di `AssignmentParticipantResource`. Semua field selalu ada.

| Field | Tipe | Arti |
| --- | --- | --- |
| `status` | `not_started` \| `moved` \| `in_progress` \| `failed` \| `unchecked` \| `unhealthy` \| `healthy` | [Status turunan](#status-turunan). |
| `failure_category` | `DeploymentFailureCategory` atau null | Hanya untuk `failed`: `checkout`, `build`, `release`, `start`, `health`, `route`, `timeout`, `resource`, `node`, `scheduling`, `unknown`. |
| `submission_id` | string UUID atau null | `null` sebelum ada proyek tertaut. |
| `project` | object atau null | `id`, `name`, `public_url` (alamat yang dibuka orang), `runtime_status` (`RuntimeStatus`, misalnya `running` atau `sleeping`), `repository_url` (string, `https://github.com/owner/repo`, tidak pernah memuat credential) dan `branch` (string): repository dan branch yang di-deploy, sama seperti `ProjectResource` yang sudah terbuka untuk semua anggota ruang peserta. Semua field ini selalu ada bila `project` bukan `null`. Tidak ada variabel, perintah build atau start, atau hasil inspeksi. `null` tanpa proyek tertaut atau bila proyeknya dihapus. |
| `check_url` | string atau null | URL persis yang diminta cek. |
| `latest_deployment` | object atau null | Deployment terbaru yang tidak dibatalkan: `id`, `sequence` (integer), `status` (`DeploymentStatus`), `commit_sha` (string atau null), `created_at` dan `finished_at` (ISO 8601 atau null). Waktu deployment terakhir untuk ringkasan. |
| `running_commit_sha` | string atau null | Commit deployment aktif yang sedang melayani proyek. |
| `submitted` | boolean | Sudah menekan "Kumpulkan" (dan belum dikosongkan karena menautkan proyek lain). |
| `submitted_at` | string ISO 8601 atau null | Waktu tekan terakhir. |
| `submitted_deployment_id` | string UUID atau null | Deployment yang dicatat saat itu. |
| `submitted_commit_sha` | string atau null | Commit-nya; `null` sampai diketahui. |
| `late` | boolean atau null | Dikumpulkan setelah `due_at`; `null` sebelum mengumpulkan. |
| `project_moved_at` | string ISO 8601 atau null | Kapan peserta memindahkan proyek tertaut ke workspace pribadinya (`status` `moved`); `null` selain itu. |
| `last_check` | `AssignmentCheckResource` atau null | Cek terbaru submission ini, dari deployment mana pun. |

### `AssignmentCheckResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `id` | integer | ID cek. |
| `deployment_id` | string UUID atau null | Deployment yang melayani saat cek; `null` setelah deployment itu dihapus. |
| `trigger` | `deploy` \| `manual` | Setelah deploy berhasil, atau "Periksa ulang". |
| `result` | `passed` \| `failed` \| `unreachable` | Lihat tabel di [Cek otomatis](#cek-otomatis-setelah-deploy). Status teknis, bukan nilai. |
| `http_status` | integer atau null | Status yang dijawab, termasuk 3xx; `null` bila tidak terjangkau. |
| `duration_ms` | integer | Lama request, milidetik. |
| `checked_at` | string ISO 8601 | Waktu cek. |

### `AssignmentSummaryResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `assignment_id` | string UUID | Penugasannya. |
| `participants_count` | integer | Peserta aktif kelas. |
| `counts` | object | Jumlah peserta per status: `not_started`, `moved`, `in_progress`, `failed`, `unchecked`, `unhealthy`, `healthy` (integer, selalu ketujuhnya, jumlahnya sama dengan `participants_count`). |
| `failure_categories` | array of `{category, count}` | Kategori dari peserta `failed`, terbanyak dulu (seri mengikuti urutan enum), kategori bernilai 0 tidak ditampilkan. Design §6 menambahkan "cek gagal" ke daftar ini; di API angkanya adalah `counts.unhealthy`, dan Console yang menampilkannya berdampingan. |
| `submitted_count` | integer | Peserta yang sudah menekan "Kumpulkan". |
| `late_count` | integer | Dari mereka, yang terlambat. |

### `AssignmentParticipantResource`

Satu peserta aktif di daftar staf, urut waktu bergabung. Halaman standar Laravel (`data`, `links`, `meta`), `per_page` 1 sampai 100, default 25; query `status` menyaring satu status turunan. `GET .../participants/{enrollment}` memberi satu baris yang sama dalam `data`, untuk memperbarui satu baris atau membuka halaman peserta langsung.

| Field | Tipe | Arti |
| --- | --- | --- |
| `enrollment_id` | string UUID | ID keanggotaan; dipakai `enrollment_id` "Periksa ulang" dan daftar cek peserta. |
| `seat_workspace_id` | string UUID atau null | Ruang peserta, untuk membuka proyek, deployment, dan log sebagai `viewer`. |
| `account` | object atau null | `id` (integer), `name`, `username`. Tanpa email. |
| `student_number` | string atau null | NIM; `null` bila kelas tidak memintanya. |
| `progress` | `AssignmentProgressResource` | Posisinya pada penugasan. |

### `ParticipantAssignmentResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `assignment` | `AssignmentResource` | Penugasannya. |
| `progress` | `AssignmentProgressResource` | Posisi pemanggil sendiri; `not_started` dengan nilai `null` sebelum menautkan proyek. |

### `AssignmentCheckRequestResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `enrollment_id` | string UUID | Pesertanya. |
| `submission_id` | string UUID atau null | `null` bila belum pernah menautkan proyek. |
| `outcome` | `queued` \| `skipped` | Lihat ["Periksa ulang"](#periksa-ulang). |
| `reason` | `sleeping` \| `not_running` \| `no_project` \| `rate_limited` \| null | Alasan dilewati; `null` untuk `queued`. |

Semua enum di atas di dokumen OpenAPI berupa `$ref` ke skema yang dibuat dari enum PHP-nya (`AssignmentParticipantStatus`, `AssignmentCheckResult`, `AssignmentCheckTrigger`, `AssignmentCheckOutcome`, `AssignmentCheckSkipReason`, `DeploymentFailureCategory`, `DeploymentStatus`, `RuntimeStatus`), dan `ClassroomOpenApiEnumTest` mencocokkannya. Console menampilkan nilai yang tidak dikenal sebagai keadaan umum.

## Akhir kelas (irisan A5)

Kelas berakhir dalam beberapa langkah tertulis (design ADR-026 §8, keputusan 10 tanggal 30 November 2026). Peserta selalu diberi tahu dulu, dan sampai ruangnya dihapus ia bisa memindahkan proyek yang ingin disimpan ke workspace pribadinya.

### Garis waktu dan penyapu

`classrooms:sweep` berjalan setiap jam (`withoutOverlapping`, `onOneServer`). Setiap langkah dicatat di kolom baris kelas di bawah row lock kelas, jadi penyapu yang diulang, atau dua yang berjalan bersamaan, tidak mengirim atau menghapus dua kali. Satu kelas atau ruang yang gagal dilaporkan dan dicoba lagi di putaran berikutnya tanpa menghentikan yang lain; perintahnya keluar dengan kode gagal bila ada langkah yang gagal.

| Waktu | Kolom yang dicatat | Yang terjadi |
| --- | --- | --- |
| 7 hari sebelum `ends_at` | `end_reminded_at` | Peserta aktif menerima notifikasi dan email "Kelas segera selesai": tanggal selesai, tanggal ruang dihapus, cara memindahkan proyek. Kelas yang dibuat kurang dari 7 hari sebelum selesai menerimanya di putaran pertama. |
| `ends_at` | `archived_at`, `purge_at` | `status` menjadi `archived`, `purge_at` = `ends_at` + `archive_days`. Proyek yang sedang berjalan di semua ruang peserta (aktif maupun `removed`) ditidurkan. Deploy dan proyek baru di ruang itu ditolak `409 CLASSROOM_ARCHIVED`; tautan kelas dan undangan dijawab `409 CLASSROOM_ARCHIVED`. Peserta aktif menerima "Kelas sudah selesai". |
| 14 hari sebelum `purge_at` | `purge_reminded_14_days_at` | Peserta (aktif atau `removed`) yang **masih punya proyek** di ruangnya menerima "Ruang pesertamu segera dihapus". |
| 3 hari sebelum `purge_at` | `purge_reminded_3_days_at` | Sama, pengingat terakhir. Kelas yang sudah melewati kedua ambang sekaligus (misalnya masa arsip diperpendek) menerima satu pengingat saja. |
| `purge_at` | `purged_at` | Snapshot tenggat yang belum diambil penyapu snapshot diambil lebih dulu ([Snapshot tenggat](#snapshot-tenggat)). Lalu setiap ruang peserta dihapus (lihat di bawah). Setelah tidak ada ruang tersisa: undangan dihapus, semua keanggotaan kehilangan NIM, nama dan alamat CSV, token undangan, akun, dan ruangnya (`active` menjadi `ended`, `removed` tetap), submission dan hasil cek dihapus, tautan kelas dikosongkan, `status` menjadi `purged`. |
| 14 hari setelah `removed_at` | – (`seat_workspace_id` menjadi `null`) | Ruang peserta yang dikeluarkan dihapus dengan cara yang sama, kecuali purge kelas sudah lebih dulu. Baris `removed` menyimpan tautan ke akun (`user_id`) sampai purge kelas, supaya tautan kelas tetap menolaknya; NIM, nama, dan email-nya sudah dikosongkan. |

**Menghapus satu ruang peserta** (`ClassSeatEraser`, jalur yang sama dengan hapus akun lewat `WorkspaceContentEraser`, hanya untuk workspace bertipe `class_seat`): proyeknya lewat `DeleteProjectAction` (container dihentikan, soft delete, baris di-purge 30 hari kemudian seperti proyek lain, secret langsung dihapus, proyek dilepas dari workspace); database, bucket, dan Valkey ruang itu di-drop di node lewat action hapus yang sudah ada (aktor `scheduler:classrooms-sweep`, `reason` `classroom_purged` atau `participant_removed`); lalu ruang dan keanggotaannya dihapus, dan baris keanggotaan dikosongkan dari data pribadi. Daftar proyek dan resource ruang dibaca tanpa kunci, jadi setiap penghapusan memeriksa lagi di bawah row lock-nya bahwa barisnya masih di ruang itu: proyek, database, bucket, atau Valkey yang baru saja dipindahkan peserta ke workspace pribadinya dibiarkan. Database yang pembuatannya sedang dijalankan node menjawab `DATABASE_BUSY` (begitu juga bucket dan Valkey); ruang itu ditunda ke putaran berikutnya dan kelas tetap `archived` sampai semua ruangnya hilang.

**Yang tetap setelah purge:** baris kelas (nama, tanggal, status, `purged_at`), penugasannya, baris staf, dan baris keanggotaan tanpa data pribadi untuk hitungan. Tidak ada foreign key yang menahan purge; snapshot agregat (A6) nanti merujuk penugasan, bukan peserta. Kelas `purged` hanya bisa dibaca dan dihapus (`PATCH` dan `POST .../end` dijawab `409 CLASSROOM_PURGED`); setelah dihapus, timnya juga bisa dihapus.

**Masa simpan paling lama:** `archive_days` (bawaan 30, paling lama 90) setelah kelas selesai, ditambah 30 hari untuk proyek yang dihapus, ditambah sekitar 14 hari salinan backup.

**Tidur karena kelas selesai** memakai perintah `SleepProject` yang sudah ada dengan `request_context.reason` `idle` dan aktor sistem `learn:classroom-sleep`, bukan penangguhan. Artinya proyek tetap memegang deployment aktifnya dan tampil `sleeping`, node melayani halaman "sedang dibangunkan", dan kunjungan atau tombol bangun di Console membangunkannya lagi di bawah batas container kelas, supaya staf masih bisa meninjau. Audit-nya `project.classroom_sleep_requested` dengan `reason` `classroom_ended` atau `participant_removed`. Proyek yang dibangunkan tertidur lagi lewat penyapu tidur otomatis setelah jendela tidur ruang peserta. Proyek yang sedang di-deploy saat kelas selesai dibiarkan selesai dan tertidur lewat penyapu tidur otomatis.

### Tombol darurat: menjeda purge

`SAKALA_CLASSROOM_PURGE_PAUSED=true` membuat penyapu melewati purge kelas dan penghapusan ruang peserta yang dikeluarkan, mencatat peringatan di log setiap putaran (`classrooms:sweep` juga menulis peringatan), dan tetap menjalankan pengingat dan arsip. Pakai hanya untuk menghentikan penghapusan yang salah (misalnya bug, atau data yang perlu diperiksa dulu), dan matikan lagi secepatnya: selama jeda, data peserta disimpan lebih lama dari masa simpan yang sudah diberitahukan ke peserta di email dan pemberitahuan privasi. Kelas yang `purge_at`-nya lewat selama jeda di-purge di putaran pertama setelah tombol dimatikan, tanpa pengingat tambahan; perubahan `ends_at` dan `archive_days` pada kelas itu tetap ditolak `CLASSROOM_PURGE_STARTED`. Lihat `docs/CONFIGURATION.md`.

### Saat Learn dimatikan

Penyapu tetap berjalan walaupun `SAKALA_LEARN_ENABLED=false`, sama seperti penyapu undangan (A2). Alasannya privasi: peserta sudah diberi tahu tanggal datanya dihapus, dan mematikan fitur tidak boleh menahan data itu lebih lama, juga tidak boleh menghapusnya tanpa pengingat. Karena purge tetap berjalan, jalan keluar peserta juga tetap terbuka: `POST app/projects/{project}/move-to-personal` tidak berada di balik flag. Endpoint kelas lainnya (`end`, keluarkan peserta, `PATCH`) tetap `404` selama fitur mati, jadi admin yang mematikan Learn di tengah kelas sebaiknya menunggu atau menangani kelas yang tersisa lebih dulu.

### Mengakhiri lebih awal dan memperpanjang

- `POST app/classrooms/{classroom}/end` (pengajar): `ends_at` menjadi saat itu, lalu langkah "`ends_at`" di atas langsung dijalankan dengan kode yang sama (`ClassroomLifecycle::archive()`), jadi `purge_at` dihitung `archive_days` dari sekarang. Kelas yang sudah selesai dijawab `409 CLASSROOM_ARCHIVED`.
- `PATCH app/classrooms/{classroom}` dengan `ends_at` baru (harus di masa depan, paling jauh 366 hari) pada kelas `archived` yang `purge_at`-nya belum lewat **membuka kembali** kelasnya: `status` `active`, `archived_at`, `purge_at`, dan kedua pengingat purge dikosongkan, dan penyapu mengakhirinya lagi di tanggal baru (audit `classroom.reopened`). Proyek peserta tetap tidur sampai dibangunkan atau di-deploy. Tautan kelas lama hidup lagi kalau belum kedaluwarsa. Peserta yang sudah `removed` tetap `removed`.
- Setiap `ends_at` baru mengosongkan `end_reminded_at`, jadi peserta diberi tahu tanggal barunya sekali: langsung di putaran berikutnya bila tanggal itu sudah di dalam jendela 7 hari, atau 7 hari sebelumnya.
- Begitu `purge_at` lewat, `ends_at` dan `archive_days` tidak bisa diubah lagi (`409 CLASSROOM_PURGE_STARTED`), juga saat purge tertahan resource yang masih dibuat node atau saat purge dijeda: sebagian ruang mungkin sudah terhapus, dan kelas yang dibuka kembali akan berjalan tanpa ruang itu.
- `archive_days` baru pada kelas `archived` memindahkan `purge_at` ke `ends_at` + `archive_days`. `purge_at` baru harus di masa depan; kalau tidak, `422` dengan `errors.archive_days`, karena purge tanpa pengingat melanggar janji ke peserta. Pengingat yang ambangnya kini di depan lagi dikirim ulang.

### Mengeluarkan peserta

`DELETE app/classrooms/{classroom}/participants/{enrollment}` (pengajar) memperlakukan ruang peserta itu seperti kelas yang selesai: keanggotaan menjadi `removed` dengan `removed_at`, proyek yang berjalan di ruangnya ditidurkan, deploy dan proyek baru di sana dijawab `409 CLASSROOM_PARTICIPANT_REMOVED`, dan peserta menerima notifikasi serta email dengan tanggal ruangnya dihapus. Peserta tetap `owner` ruangnya, jadi masih bisa membangunkan dan memindahkan proyek sampai `seat_deletes_at`; staf tetap `viewer` sampai ruangnya dihapus. Tempatnya di kelas langsung kosong (`participants_count` hanya menghitung `active`). Ia tidak lagi bisa membaca penugasan kelas (`403`).

#### Menghapus kelas dengan peserta yang dikeluarkan

Ruang peserta yang dikeluarkan dihapus penyapu lewat baris keanggotaannya, dan baris itu ikut terhapus bersama kelas. Karena itu `DELETE app/classrooms/{classroom}` tidak pernah meninggalkan ruang itu tanpa kelas (sebelum 11 Desember 2026 ruangnya tertinggal, dan pemiliknya tidak bisa menghapus atau keluar darinya):

- ruang `removed` yang **sudah kosong** (tanpa proyek, database, bucket, atau Valkey; proyek yang sudah dihapus tidak dihitung) dihapus dulu dengan jalan yang sama seperti penyapu (`ClassSeatEraser`, audit `classroom.seat_deleted` dengan `reason: classroom_deleted` dan `workspace.deleted`), lalu kelasnya;
- ruang `removed` yang **masih berisi** tetap sampai `seat_deletes_at` yang sudah diberitahukan ke pemiliknya, dan kelas ditolak `409 CLASSROOM_REMOVED_SEATS_PENDING` dengan jumlah ruang dan tanggal paling akhirnya. Setelah penyapu menghapus ruang itu, atau pemiliknya memindahkan atau menghapus semua isinya, kelas bisa dihapus.

Peserta aktif tetap diperiksa lebih dulu (`409 CLASSROOM_NOT_EMPTY`), sebelum ruang mana pun disentuh. Selama `SAKALA_CLASSROOM_PURGE_PAUSED=true` tidak ada ruang yang dihapus di sini juga, jadi setiap ruang `removed` menahan kelas dengan `409 CLASSROOM_REMOVED_SEATS_PENDING`. `deletes_at` di jawaban itu tanggal yang dijanjikan; penyapu menghapus ruangnya paling lambat sekitar satu jam setelahnya (lebih lama selama jeda). Penghapusan ruang kosong dicatat atas nama pengajar yang menghapus kelas.

`php artisan classrooms:delete-orphan-seats` membereskan ruang peserta yang sudah tertinggal sebelum perbaikan ini: ruang `class_seat` yang tidak ditunjuk keanggotaan mana pun dihapus seperti ruang lain di akhir kelas (proyek lewat jalur hapus biasa, database, bucket, dan Valkey di-drop di node, audit `workspace.deleted` dengan `reason: orphan_class_seat`, actor `artisan:classrooms-delete-orphan-seats`). Ruang kosong langsung dihapus. Ruang yang masih berisi menunggu `seat_deletes_at` yang diberitahukan ke pemiliknya saat dikeluarkan (dibaca dari audit `classroom.participant_removed`), kecuali dengan `--force`; ruang tanpa catatan tanggal itu dihapus. `--dry-run` mencetak ID, apakah ruangnya masih berisi, dan tanggalnya, tanpa menghapus apa pun. Selama `SAKALA_CLASSROOM_PURGE_PAUSED=true` perintah ini tidak menghapus apa pun. Ruang dengan database, bucket, atau Valkey yang masih dibuat node (BUSY) tetap ada sampai perintah dijalankan lagi; perintah ini aman diulang.

Peserta yang dikeluarkan **tidak bisa bergabung lagi lewat tautan kelas** (`409 CLASSROOM_PARTICIPANT_REMOVED`, dengan kalimat yang memintanya menghubungi pengajar), juga setelah ruangnya dihapus, karena baris `removed` menyimpan tautan ke akunnya sampai purge kelas. Jadi mengeluarkan orang yang masuk lewat tautan yang bocor tetap berlaku tanpa harus mengganti tautan. Pengajar yang ingin memasukkannya lagi mengirim undangan baru dari CSV; undangan itu diterima seperti biasa dan memberi ruang baru, juga bila ia memakainya lewat tautan kelas dengan alamat yang sama. Undangan CSV lama yang dulu ia terima tidak bisa dipakai lagi (tokennya sudah dikosongkan saat diterima, jadi `404 CLASSROOM_INVITE_INVALID`).

### Pindah ke workspace pribadi

`POST app/projects/{project}/move-to-personal`, tanpa body. Hanya `owner` ruang peserta (pesertanya sendiri), dan tujuannya selalu workspace pribadi pemanggil, jadi tidak ada tujuan yang bisa dipilih. Pengajar, mentor, peserta lain, admin, dan proyek di workspace pribadi atau tim mendapat `403` generik; ini tidak lewat `ProjectPolicy`, yang memberi admin semua hak. Bisa dipakai selama kelas berjalan, setelah selesai, dan setelah dikeluarkan, sampai ruangnya dihapus.

Yang pindah: proyek dengan ID, slug, URL, deployment, variabel, proses, jadwal, dan custom domain-nya; database, bucket, dan Valkey yang terpasang ke proyek itu. Hanya `workspace_id` yang berubah. Container yang sedang berjalan tetap melayani dengan batas yang dipakainya saat mulai; deployment berikutnya memakai batas workspace pribadi.

**Database, bucket, dan Valkey cukup dipindah di API, tanpa perintah ke node.** Node mengenal database lewat `pg_database` dan `pg_role`, bucket lewat nama bucket dan `access_key_id`, dan Valkey lewat `valkey_id` (payload di `sakala-agent/examples/commands/*-commands.json` dan `DatabaseCommandService`, `BucketCommandService`, `ValkeyCommandService`); semua dibuat acak atau dari ID resource, tidak satu pun dari workspace. Kode agent (Rust) tidak punya konsep workspace Sakala sama sekali: kata `workspace` di sana hanya direktori build dan workspace paket JavaScript. Variabel koneksi di payload deploy juga dibangun dari resource, bukan workspace. Karena itu yang berubah hanya baris di control plane.

Semua pindah atau tidak sama sekali. Ditolak dengan `422 PROJECT_MOVE_QUOTA_EXCEEDED` bila workspace pribadi tidak muat, dengan **semua** batas yang tidak muat di `resources`:

| `resources[].resource` | Batas workspace pribadi | `needed` |
| --- | --- | --- |
| `projects` | `max_projects` | 1 |
| `active_containers` | `max_active_containers` | container yang sedang dijalankan proyek (replika dan worker); 0 bila tidur |
| `worker_containers` | `max_worker_containers` | container worker yang sedang berjalan |
| `schedules` | `max_schedules` | jadwal aktif proyek |
| `custom_domains` | `max_custom_domains` | custom domain proyek |
| `databases` | `max_databases` | 1 bila ada database terpasang |
| `database_storage_mb` | `max_database_storage_mb` | ukuran database dari heartbeat terakhir, dibulatkan ke atas (dibandingkan dalam byte) |
| `buckets` | `max_buckets` | 1 bila ada bucket terpasang |
| `bucket_storage_mb` | `max_bucket_storage_mb` | kuota yang dipesan bucket itu |
| `valkeys` | `max_valkeys` | 1 bila ada Valkey terpasang |
| `valkey_memory_mb` | `max_valkey_memory_mb` | memori yang dipesan Valkey itu |

Setiap item berisi `resource` (string enum di atas), `limit`, `in_use`, dan `needed` (integer), dengan `in_use + needed > limit`. Peserta yang ingin memindahkan proyek tanpa database-nya melepas database itu dulu; database itu tetap di ruang peserta dan ikut terhapus saat purge.

`409 PROJECT_MOVE_BLOCKED` dengan `reason`:

- `deployment_in_progress`: ada deployment proyek yang antre atau berjalan. Coba lagi setelah selesai.
- `resource_shared`: database, bucket, atau Valkey yang terpasang juga dipakai proyek lain di ruang itu. Lepaskan dari proyek lain itu dulu.
- `name_taken`: workspace pribadi sudah punya database, bucket, atau Valkey dengan nama yang sama. Ganti salah satu namanya. Index unik nama per workspace tetap menjadi lapis terakhir.

**Tautan ke penugasan dilepas.** Setiap submission yang menautkan proyek itu mendapat `project_id` `null` dan `project_moved_at`; staf melihat status `moved` ("Dipindahkan peserta") dan apa yang sudah dikumpulkan sebelumnya, tetapi tidak lagi bisa membuka proyeknya (`403`), karena proyek itu sudah bukan di ruang peserta. Menautkan proyek lain mengosongkan `project_moved_at`.

Audit: `project.moved` (subjek proyek: `from_workspace_id`, `to_workspace_id`, `database_id`, `bucket_id`, `valkey_id`, `released_submissions`) dan `classroom.project_moved` per submission yang dilepas.

### Email dan notifikasi

Setiap langkah yang memberi tahu peserta mengirim notifikasi in-app (kategori `workspace`, wajib, `workspace_id` ruang pesertanya) dan email `ClassroomLifecycleNotification`, keduanya setelah transaction commit, dan email hanya selama instalasi bisa mengirim email. Teksnya tetap dan berbahasa Indonesia, tanpa teks dari pengajar selain nama kelas: `classroom-ending-soon`, `classroom-ended`, `classroom-purge-soon`, `classroom-participant-removed` (`php artisan mail:preview`). Staf tidak menerima email akhir kelas.

## Metrik pilot dan admin (irisan A6)

Bahan metrik pilot (design ADR-026 §13) dan alat admin untuk kelas. Snapshot dan survei di bawah `app/*` dijawab `404` selama `SAKALA_LEARN_ENABLED=false`; endpoint `admin/*` tidak.

### Snapshot tenggat

Penyapu `assignments:snapshot` berjalan **setiap menit** (`routes/console.php`) dan mencatat satu baris `assignment_snapshots` untuk setiap penugasan yang `due_at`-nya sudah lewat dan belum punya snapshot untuk tenggat itu. Isinya angka yang sama dengan [`AssignmentSummaryResource`](#assignmentsummaryresource) pada saat itu, dari [status turunan](#status-turunan) yang sama (`AssignmentProgress`): peserta aktif, jumlah per status (termasuk `unchecked`), kategori kegagalan, yang sudah mengumpulkan, dan yang terlambat. Paling banyak 100 penugasan per putaran, tenggat paling lama dulu.

- **Tanpa data peserta.** Tidak ada kolom enrollment, akun, NIM, nama, proyek, atau ruang peserta, di tabel maupun di JSON. Nama kelas dan judul penugasan disalin saat diambil.
- **Kelas kecil hanya disimpan jumlahnya (k = 5).** Bila peserta aktif kurang dari 5 (`AssignmentSnapshot::MIN_PARTICIPANTS`), snapshot hanya menyimpan `participants_count`, `due_at`, dan `taken_at`, dengan `suppressed = true`; `status_counts`, `failure_categories`, `submitted_count`, dan `late_count` bernilai `null` di database, bukan sekadar disembunyikan di JSON. Alasannya: di kelas satu orang, "1 gagal" adalah hasil orang itu, dan audit `classroom.joined` menyebut siapa yang bergabung. Angka ini konstanta, bukan setelan, karena menurunkannya mengubah snapshot menjadi data per orang yang tidak tercakup pemberitahuan privasi.
- **Waktu.** Angka diambil di putaran pertama setelah `due_at`, biasanya kurang dari satu menit kemudian (`taken_at`). Deploy yang selesai di antara `due_at` dan `taken_at` ikut terhitung. Penyapu yang mati lebih lama membuat `taken_at` lebih jauh dari `due_at`; selisihnya terlihat di baris.
- **Idempoten.** Unik `(assignment_id, due_at)` dengan `INSERT ... ON CONFLICT DO NOTHING`: putaran yang diulang atau tumpang tindih tidak mencatat dua kali. Tenggat yang dimundurkan setelah snapshot diambil mendapat snapshot kedua di tenggat baru; yang pertama tetap sebagai fakta tenggat pertama.
- **Bertahan.** `assignment_id`, `classroom_id`, dan `host_workspace_id` menjadi `null` saat penugasan, kelas, atau tim host dihapus; barisnya tetap.
- **Kelas `purged` dilewati**, karena data pesertanya sudah tidak ada. Karena itu purge kelas (`classrooms:sweep`) mengambil snapshot tenggat yang terlewat untuk kelas itu lebih dulu, sebelum ruang peserta dan submission dihapus; kalau gagal, purge diulang di putaran berikutnya tanpa menghapus apa pun.
- **Tetap berjalan saat `SAKALA_LEARN_ENABLED=false`.** Tenggat yang lewat tanpa dihitung tidak bisa dihitung lagi nanti, dan penyapu akhir kelas juga tetap berjalan saat fitur mati. Snapshot tidak memuat data pribadi, jadi menjalankannya tidak menahan data siapa pun.
- Penugasan tanpa peserta tetap mendapat snapshot, dengan `participants_count = 0` dan `suppressed = true`.

`GET app/classrooms/{classroom}/assignment-snapshots` (pengajar dan mentor kelas itu; selain itu `403` generik) mengembalikan semua snapshot kelas, tenggat paling awal dulu, termasuk milik penugasan yang sudah dihapus. Tidak berhalaman: paling banyak 50 penugasan per kelas.

#### `AssignmentSnapshotResource`

Semua field selalu ada.

| Field | Tipe | Arti |
| --- | --- | --- |
| `id` | string UUID | ID snapshot. |
| `assignment_id` | string UUID atau null | Penugasannya; `null` setelah penugasan dihapus. |
| `classroom_id` | string UUID atau null | Kelasnya; `null` setelah kelas dihapus. |
| `host_workspace_id` | string UUID atau null | Tim host; `null` setelah tim dihapus. |
| `classroom_name` | string | Nama kelas saat diambil. |
| `assignment_title` | string | Judul penugasan saat diambil. |
| `due_at` | string ISO 8601 | Tenggat yang dihitung. |
| `taken_at` | string ISO 8601 | Waktu angka diambil. |
| `participants_count` | integer | Peserta aktif saat itu. Selalu ada, juga saat `suppressed`. |
| `suppressed` | boolean | `true` bila peserta kurang dari 5: empat field di bawah `null`. Console menulis "Kelas terlalu kecil untuk ringkasan". |
| `counts` | object atau null | Jumlah per status, kuncinya sama dengan `AssignmentSummaryResource.counts` (`not_started`, `moved`, `in_progress`, `failed`, `unchecked`, `unhealthy`, `healthy`), integer, selalu ketujuhnya, jumlahnya sama dengan `participants_count`. Status yang ditambahkan API setelah snapshot diambil bernilai `0`. `null` saat `suppressed`. |
| `failure_categories` | array of `{category, count}` atau null | `category` adalah `DeploymentFailureCategory`; terbanyak dulu, kategori bernilai 0 tidak ditampilkan. `null` saat `suppressed`. |
| `submitted_count` | integer atau null | Peserta yang sudah menekan "Kumpulkan". `null` saat `suppressed`. |
| `late_count` | integer atau null | Dari mereka, yang terlambat. `null` saat `suppressed`. |

Metrik pilot "persentase peserta dengan aplikasi sehat sebelum tenggat" adalah `counts.healthy / participants_count`, dari snapshot yang tidak `suppressed`.

### Survei pengajar

Tiga pertanyaan untuk pengajar saat kelas selesai (§13): mau memakai lagi semester depan, pertanyaan teknis dibanding kelas lalu, dan satu kolom saran. Jawabannya disimpan sebagai baris `feedbacks` milik akun pengajar dengan `category = learn_pilot` dan `classroom_id` kelas itu.

| Method | Path | Siapa | Body | Jawaban sukses | Error bisnis |
| --- | --- | --- | --- | --- | --- |
| `GET` | `app/classrooms/{classroom}/survey` | pengajar kelas itu | – | `200` `ClassroomSurveyResource` | – |
| `PUT` | `app/classrooms/{classroom}/survey` | pengajar kelas itu | `reuse`, `technical_questions`, `suggestion` | `200` `ClassroomSurveyResource` | `409 CLASSROOM_SURVEY_NOT_OPEN` |

Mentor, pemilik host yang bukan staf, peserta, dan pengajar kelas lain menerima `403` generik, juga sebelum validasi body. Pengajar kelas itu yang baru menjadi pengajar setelah `ends_at` (ditunjuk admin setelah kelas selesai, atau mentor yang dinaikkan setelahnya) menerima `409 CLASSROOM_SURVEY_NOT_ELIGIBLE`: ia tidak mengajar kelas itu. Yang dibaca adalah `classroom_staff.teacher_since`, waktu baris itu terakhir menjadi pengajar.

- **Kapan terbuka**: begitu kelas selesai, yaitu tidak `active` lagi atau `ends_at` sudah lewat. Kelas yang diakhiri lebih awal (pengajar mengubah `ends_at`, atau admin mengakhirinya) langsung membuka survei. Tidak ada batas akhir; kelas `purged` tetap bisa dijawab.
- **Satu jawaban per pengajar per kelas, boleh diubah.** `PUT` berikutnya mengganti jawaban di baris yang sama (`answered_at` tetap, `updated_at` berubah); `status` yang sudah diubah admin tidak disentuh. Ini dijaga index unik parsial, bukan hanya kode.
- `consent` selalu `false`: survei tidak menanyakan izin dihubungi.
- `POST app/feedback` menolak `category = learn_pilot` dengan `422 errors.category`, jadi kategori itu hanya berisi jawaban survei.
- Menghapus kelas mengosongkan `classroom_id` jawabannya; jawabannya tetap.

| Field body | Tipe | Aturan |
| --- | --- | --- |
| `reuse` | `LearnSurveyReuse`: `yes` \| `maybe` \| `no` | wajib; "Ya", "Mungkin", "Tidak" |
| `technical_questions` | `LearnSurveyQuestionTrend`: `fewer` \| `same` \| `more` | wajib; "Lebih sedikit", "Sama", "Lebih banyak" |
| `suggestion` | string atau null | opsional, maks. 2.000 karakter; spasi di awal dan akhir dibuang; kosong disimpan sebagai tidak ada saran |

#### `ClassroomSurveyResource`

Semua field selalu ada.

| Field | Tipe | Arti |
| --- | --- | --- |
| `classroom_id` | string UUID | Kelasnya. |
| `opens_at` | string ISO 8601 | `ends_at` kelas. |
| `is_open` | boolean | `true` setelah kelas selesai. |
| `eligible` | boolean | Pemanggil sudah menjadi pengajar kelas itu pada `ends_at`. Console menampilkan survei hanya bila `is_open` dan `eligible`. |
| `answered` | boolean | Pemanggil sudah menjawab. |
| `reuse` | `LearnSurveyReuse` atau null | `null` sebelum menjawab. |
| `technical_questions` | `LearnSurveyQuestionTrend` atau null | `null` sebelum menjawab. |
| `suggestion` | string atau null | `null` sebelum menjawab atau bila kosong. Render sebagai teks. |
| `answered_at` | string ISO 8601 atau null | Pertama kali menjawab. |
| `updated_at` | string ISO 8601 atau null | Terakhir mengubah jawaban. |

Admin membaca jawabannya di `GET admin/feedback?category=learn_pilot`: `AdminFeedbackResource` mendapat `survey` (`null` untuk kategori lain) berisi `classroom_id`, `classroom_name` (keduanya `null` setelah kelas dihapus), `reuse`, dan `technical_questions`; saran ada di `message`, bisa string kosong.

Jawaban survei tidak dihitung di `pilot_feedback_count` (`GET admin/metrics/pilot-validation`), yang hanya menghitung kategori masukan umum (`FeedbackCategory::general()`).

### Ekspor akun

`GET auth/account/export` memuat data Learn milik akun itu sendiri:

| Field | Isi |
| --- | --- |
| `account.classroom_enrollments[]` | `classroom_id`, `classroom_name`, `status`, `student_number` (NIM akun itu sendiri), `joined_at`, dan `submissions[]`: `assignment_id`, `assignment_title`, `due_at`, `project_id`, `submitted_at`, `submitted_deployment_id`, `submitted_commit_sha`, `late`, serta `checks[]` (`deployment_id`, `trigger`, `result`, `http_status`, `duration_ms`, `checked_at`; paling banyak 20 per submission, sesuai yang disimpan). |
| `account.classroom_staff[]` | Kelas yang diajar atau dimentori: `classroom_id`, `classroom_name`, `host_workspace_id`, `classroom_status`, `ends_at`, `role`, `added_at`. Tanpa peserta. |
| `feedback[]` | Bertambah `classroom_id`, `survey_reuse`, dan `survey_technical_questions` (ketiganya `null` selain jawaban survei). |

Ekspor tidak pernah memuat NIM, nama, akun, enrollment, submission, atau proyek peserta lain, juga untuk pengajar. Proyek di ruang peserta tidak masuk `projects` (yang hanya memuat workspace pribadi); `project_id` di submission menunjuknya.

### Alat admin

Semua di bawah `admin/*` (`can:admin`), **tetap menyala saat `SAKALA_LEARN_ENABLED=false`**: kelas, staf, dan aturan pengajar terakhir tetap ada setelah fitur dimatikan, jadi admin tetap harus bisa membereskannya. Setiap perubahan wajib `reason` (string, maks. 500) yang masuk audit. Tidak ada peserta, NIM, atau alamat CSV di jawaban mana pun.

| Method | Path | Body | Jawaban sukses | Error bisnis |
| --- | --- | --- | --- | --- |
| `GET` | `admin/classrooms` | query `page`, `per_page` (1..100, default 25), `search` (nama kelas), `status` (`ClassroomStatus`), `host_workspace_id` | `200` halaman `AdminClassroomResource`, terbaru dulu | – |
| `GET` | `admin/classrooms/{classroom}` | – | `200` `AdminClassroomResource` | – |
| `POST` | `admin/classrooms/{classroom}/end` | `reason` | `200` `AdminClassroomResource` | – |
| `POST` | `admin/classrooms/{classroom}/reopen` | `ends_at` (setelah sekarang, paling jauh 366 hari), `reason` | `200` `AdminClassroomResource` | `409 CLASSROOM_NOT_ENDED`, `409 CLASSROOM_PURGE_STARTED`, `409 CLASSROOM_PURGED` |
| `POST` | `admin/classrooms/{classroom}/teachers` | `user_id`, `reason` | `200` `AdminClassroomResource` | `422 CLASSROOM_STAFF_NOT_ELIGIBLE` |
| `POST` | `admin/classrooms/{classroom}/staff/{staff}/revoke` | `reason` | `200` `AdminClassroomResource` | – |
| `GET` | `admin/assignment-snapshots` | query `page`, `per_page`, `classroom_id`, `host_workspace_id` | `200` halaman `AssignmentSnapshotResource`, tenggat terbaru dulu | – |
| `GET` | `admin/assignment-snapshots/totals` | query `classroom_id`, `host_workspace_id` | `200` `AdminAssignmentSnapshotTotalsResource` | – |

- **Akhiri paksa** memakai jalur yang sama dengan pengajar yang mengakhiri kelas ([Mengakhiri lebih awal](#mengakhiri-lebih-awal-dan-memperpanjang)) untuk kelas yang masih `active`: `ends_at` menjadi sekarang (atau tetap bila sudah lewat tetapi penyapu belum mengarsipkannya), `status` menjadi `archived` dengan `archived_at` dan `purge_at` dihitung dari akhir kelas, proyek yang berjalan di ruang peserta ditidurkan, dan peserta aktif diberi tahu; audit `classroom.archived` menyebut admin sebagai aktor. Lalu `ended_by_admin_at` diisi. Sejak itu bergabung, tautan, deploy, dan penulisan penugasan dijawab `409 CLASSROOM_ARCHIVED`, survei pengajar terbuka, dan pengajar tidak bisa membukanya lagi dengan memindah `ends_at` (`409 CLASSROOM_ENDED_BY_ADMIN`). Kelas yang sudah `archived` atau `purged` tetap dengan tanggalnya dan hanya diberi penanda, supaya pengajarnya juga tidak bisa membukanya lagi. Kelas yang sudah diakhiri admin dikembalikan apa adanya tanpa audit, jadi request yang diulang tidak mengubah apa pun.
- **Buka kembali** hanya lewat admin: `ends_at` baru di masa depan, `ended_by_admin_at` dikosongkan, dan pengajar kembali mengatur tanggal selesai. Aturannya sama dengan pengajar yang memindah `ends_at` (`ClassroomLifecycle::applyNewDates()`): kelas `archived` kembali `active` dengan `archived_at`, `purge_at`, dan pengingat purge dikosongkan; begitu `purge_at` lewat ditolak `409 CLASSROOM_PURGE_STARTED`, dan kelas `purged` ditolak `409 CLASSROOM_PURGED`. Proyek peserta tetap tidur sampai dibangunkan atau di-deploy. Tautan kelas dan undangan tidak dipulihkan; pengajar membuat tautan baru bila perlu.
- **Tunjuk pengajar pengganti**: `user_id` harus `owner` atau `member` host (akun lain, `viewer`, atau ID yang tidak ada: `422 CLASSROOM_STAFF_NOT_ELIGIBLE`). Mentor naik menjadi pengajar di baris yang sama; akun lain menjadi staf baru dan `viewer` di semua ruang peserta dalam transaction yang sama. Yang sudah pengajar dibiarkan, tanpa audit. Setelah itu pengajar lama bisa dikeluarkan dari tim atau menghapus akunnya seperti biasa.
- **Cabut staf**, termasuk pengajar terakhir. Baris `viewer`-nya di semua ruang peserta ikut hilang. `{staff}` harus milik kelas itu (`404` generik). Bila yang dicabut pengajar terakhir di kelas yang belum selesai, transaction yang sama juga menutup pintu masuk, karena tidak ada lagi yang meninjau ruang peserta baru: tautan kelas dikosongkan (token lama menjadi `404 CLASSROOM_INVITE_INVALID`), dan semua undangan yang belum diterima, hidup maupun kedaluwarsa, dicabut beserta nama, alamat, dan NIM-nya. Audit `classroom.admin_staff_revoked` mencatat `join_link_revoked` dan `revoked_invitation_ids`. Peserta yang sudah aktif tetap di kelas. Kelas tanpa pengajar berjalan sampai selesai; hanya admin yang bisa menunjuk pengajar baru, dan menunjuk pengajar tidak membuat tautan otomatis: pengajar baru yang membuatnya.

#### `AdminClassroomResource`

| Field | Tipe | Arti |
| --- | --- | --- |
| `id`, `name` | string | Kelas. |
| `status` | `ClassroomStatus` | Status tersimpan. Kelas yang lewat `ends_at` tetap `active` sampai penyapu akhir kelas memindahkannya. |
| `has_ended` | boolean | Kelas sudah selesai: bukan `active`, atau `ends_at` sudah lewat. |
| `ends_at` | string ISO 8601 | Akhir kelas. |
| `ended_by_admin_at` | string ISO 8601 atau null | Waktu admin mengakhiri kelas; `null` bila tidak, atau setelah admin membukanya lagi. |
| `archive_days` | integer | Hari data peserta disimpan setelah selesai. |
| `purge_at` | string ISO 8601 atau null | Diisi penyapu akhir kelas. |
| `asks_student_number` | boolean | Bergabung meminta NIM. |
| `created_at` | string ISO 8601 atau null | Waktu dibuat. |
| `host` | object | `id`, `name`, `slug` tim host. |
| `participants_count` | integer | Peserta aktif. |
| `invitations_count` | integer | Undangan CSV yang hidup. |
| `assignments_count` | integer | Penugasan. |
| `snapshots_count` | integer | Snapshot tenggat kelas, termasuk milik penugasan yang sudah dihapus. |
| `staff` | array of `ClassroomStaffResource` | Pengajar dulu, lalu mentor, paling lama dulu. Daftar tanpa `teacher` berarti tidak ada yang mengelola kelas. |

Daftar kelas memakai jumlah query yang sama untuk satu atau banyak kelas (test di `AdminClassroomTest`).

#### `AdminAssignmentSnapshotTotalsResource`

Jumlah semua snapshot yang cocok dengan filter dan tidak `suppressed`. Snapshot `suppressed` tidak punya angka untuk dijumlah, jadi hanya dihitung terpisah. Peserta dihitung sekali per snapshot: satu orang di kelas dengan tiga penugasan dihitung tiga kali.

| Field | Tipe | Arti |
| --- | --- | --- |
| `snapshots_count` | integer | Snapshot yang cocok dan dijumlah. |
| `suppressed_snapshots_count` | integer | Snapshot yang cocok tetapi dilewati karena `suppressed` (kelas di bawah 5 peserta). |
| `classrooms_count` | integer | Kelas berbeda di antaranya yang masih ada; snapshot kelas yang dihapus tetap masuk angka lain. |
| `participants_count` | integer | Jumlah `participants_count`. |
| `counts` | object | Jumlah per status, kunci sama dengan `AssignmentSnapshotResource.counts`. |
| `failure_categories` | array of `{category, count}` | Dijumlah, terbanyak dulu. |
| `submitted_count`, `late_count` | integer | Dijumlah. |

Profil host tidak berubah di irisan ini: field host sudah ada di `LimitProfileResource` sejak A1, dan daftar kelas admin dengan filter `host_workspace_id` menjawab "kelas apa saja di tim ini".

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
| Peserta aktif ditambah undangan hidup tidak melewati `max_classroom_participants` | hitungan di bawah row lock kelas (bergabung, impor, kirim ulang) | `SELECT ... FOR UPDATE` pada `classrooms` lewat hash token, sehingga tautan yang diganti di tengah jalan dijawab `CLASSROOM_INVITE_INVALID` |
| Satu undangan atau peserta aktif per alamat per kelas | index unik parsial `classroom_enrollments_invited_email_unique (classroom_id, invited_email) WHERE invited_email IS NOT NULL AND status IN ('invited', 'active')` | Impor memeriksa ulang di bawah row lock kelas, jadi dua impor bersamaan berjalan bergantian dan yang kedua melewati baris yang sudah diundang |
| Token undangan unik | `classroom_enrollments.invite_token_hash` unik | – |
| Satu baris staf per orang per kelas | index unik `classroom_staff (classroom_id, user_id)` | Tambah staf memeriksa di bawah row lock kelas; pelanggaran index dipetakan ke `CLASSROOM_ALREADY_STAFF` |
| Kelas selalu punya pengajar | cek di bawah row lock host lalu kelas di semua jalan (`ClassroomStaffAccess`) | Dua pengajar yang mundur bersamaan mengantre di baris host, jadi yang kedua melihat hasil yang pertama dan ditolak |
| Kelas tidak melewati `max_classrooms` | hitungan di bawah row lock workspace host | Lock yang sama dipakai menghapus tim dan kelas |
| Hanya staf sah yang menjadi `viewer` ruang peserta | `ClassroomStaffAccess` saat bergabung, saat staf ditambah atau dicabut, dan saat keanggotaan host berubah | Tambah, ubah, dan cabut staf, juga keluar, dikeluarkan, dan turun peran di host mengunci host lalu kelas; bergabung mengunci kelas, jadi salah satunya selalu melihat hasil yang lain |
| Host tidak hilang selama punya kelas | FK `classrooms.host_workspace_id` `RESTRICT`, ditambah cek di `DeleteTeamWorkspaceAction` dan `DeleteAccountAction` | – |
| Satu submission per penugasan per peserta | index unik `assignment_submissions (assignment_id, enrollment_id)` | Tautkan dan kumpulkan mengunci baris keanggotaan peserta (`FOR UPDATE`), jadi dua klik berjalan bergantian |
| Satu proyek untuk satu penugasan | index unik `assignment_submissions.project_id` (NULL tidak bentrok) | Dicek di bawah kunci keanggotaan; pelanggaran index dipetakan ke `ASSIGNMENT_PROJECT_TAKEN` lewat savepoint |
| Kelas tidak melewati 50 penugasan, posisi tidak ganda | hitungan dan `MAX(position)` di bawah row lock kelas | Buat, ubah, urutkan, dan hapus penugasan mengunci baris kelas |
| Container semua ruang peserta kelas tidak melewati `max_classroom_active_containers` | hitungan di bawah row lock kelas (deploy, rollback, bangunkan, buka penangguhan), dengan wake yang belum selesai ikut dihitung | Deploy, bangunkan, dan buka penangguhan mengunci ruang peserta, lalu kelas, lalu proyek |
| Build ruang peserta kelas tidak melewati `max_classroom_builds_per_hour` | hitungan di bawah row lock kelas yang sama | – |
| Satu snapshot per penugasan per tenggat | index unik `assignment_snapshots_assignment_due_unique (assignment_id, due_at)` | Penyapu memakai `INSERT ... ON CONFLICT DO NOTHING`; dua penyapu bersamaan menyisakan satu baris |
| Satu jawaban survei per pengajar per kelas | index unik parsial `feedbacks_learn_pilot_unique (user_id, classroom_id) WHERE category = 'learn_pilot'` | Menjawab mengunci baris jawaban yang ada (`FOR UPDATE`); dua jawaban pertama bersamaan: yang kalah menunggu index, lalu diulang sekali dan mengubah baris pemenang |
| Paling banyak 20 cek per submission | `RunAssignmentCheckAction` memangkas di transaction yang sama dengan cek baru | Dua cek bersamaan bisa menyisakan 21 sebentar; cek berikutnya memangkasnya lagi |
| Setiap langkah akhir kelas sekali | kolom langkah di `classrooms` (`end_reminded_at`, `archived_at`, `purge_reminded_*`, `purged_at`) dibaca ulang dan ditulis di bawah row lock kelas | Penyapu yang tumpang tindih atau diulang menemukan kolom sudah terisi; perintah sleep memakai idempotency key `classroom-sleep:<kelas atau keanggotaan>:<proyek>:<deployment>` |
| Kelas `purged` tanpa ruang peserta tersisa | purge kelas hanya ditulis bila tidak ada keanggotaan dengan `seat_workspace_id`, di bawah row lock kelas | Ruang yang belum bisa dihapus menunda purge ke putaran berikutnya |
| Ruang dihapus hanya bila kosong | `WorkspaceContentEraser::holdsContent()` di bawah row lock ruang, sama seperti hapus akun; FK `projects.workspace_id` `RESTRICT` | Membuat proyek atau resource mengunci workspace yang sama, jadi yang muncul belakangan menunda penghapusan |
| Yang sudah dipindahkan tidak ikut terhapus bersama ruang | `DeleteProjectAction`, `DeleteDatabaseAction`, `DeleteBucketAction`, dan `DeleteValkeyAction` menerima workspace yang diharapkan dan melewati baris yang `workspace_id`-nya sudah lain, diputuskan di bawah row lock baris itu | Pindah mengunci baris yang sama `FOR UPDATE`, jadi hapus menunggu lalu melihat workspace baru |
| Proyek yang baru pindah tidak bisa ditautkan ke penugasan | tautkan mengunci proyek `FOR SHARE` setelah baris keanggotaan, lalu membandingkan `workspace_id` dengan ruang peserta | Pindah memegang proyek `FOR UPDATE`, jadi tautkan menunggu lalu ditolak `ASSIGNMENT_PROJECT_INVALID` |
| Tambah staf tidak gagal pada ruang yang sedang dihapus | `ClassroomStaffAccess::grantSeats()` mengunci ruang `FOR KEY SHARE` dulu dan melewati yang sudah hilang | Penghapusan ruang memegang ruang `FOR UPDATE`, jadi tambah staf menunggu lalu melewatinya |
| Proyek pindah utuh, dihitung di workspace yang terkunci | kedua workspace dikunci (urut ID), lalu resource terpasang, lalu proyek; deploy menolak `PROJECT_MOVED` bila `workspace_id` berubah sejak dibaca | Index unik nama resource per workspace menjadi lapis terakhir `name_taken` |
| Peserta yang dikeluarkan tidak lagi mengumpulkan | keluarkan peserta mengunci kelas lalu baris keanggotaan; kumpul mengunci baris keanggotaan dan hanya `active` | Kumpul yang sedang berjalan selesai lebih dulu, atau ditolak setelahnya |

Urutan kunci semua jalur kelas: `users`, lalu `workspaces` (host atau ruang peserta), lalu `classrooms`, lalu `limit_profiles`, lalu `projects`. Baris keanggotaan (`classroom_enrollments`) datang setelah `classrooms`. Database, bucket, dan Valkey datang di antara `workspaces` dan `projects`, urutan yang sudah dipakai jalur pasang resource (resource dulu, lalu proyek). Ditulis di `ClassroomCapacity` dan `ClassroomStaffAccess`.

- **Deploy** (semua jalur `CreateDeploymentAction`), **bangunkan**, dan **buka penangguhan** mengunci workspace dengan `FOR NO KEY UPDATE`, lalu kelas ruang peserta dengan `FOR NO KEY UPDATE`, lalu proyek (`ContainerSlotLock`). Restart tidak mengunci kelas.

- **Bergabung** mengunci baris akun peserta dan staf dengan `FOR KEY SHARE` (hanya bentrok dengan penghapusan akun), lalu kelas, lalu profil ruang peserta (`FOR SHARE`). Tanpa urutan ini, bergabung yang memegang kelas bisa deadlock (`40P01`) dengan pengajar yang menghapus akun, yang mengunci barisnya lalu menyentuh `classrooms.created_by`. Deadlock atau kegagalan serialisasi yang tetap terjadi diulang sampai 3 kali. Staf yang akunnya hilang sebelum kunci diambil tidak ditambahkan, jadi tidak ada pelanggaran foreign key.
- **Bergabung yang mendapati staf baru** (ditambah setelah baris akun dikunci, sebelum kelas dikunci) membatalkan transaction-nya dan mengulang dari awal, sehingga staf baru ikut dikunci dan dipasang sebagai `viewer`. Paling banyak 5 percobaan.
- **Menerima undangan** mengunci akun, lalu kelas, lalu baris undangannya.
- **Membuat dan menghapus kelas, tambah, ubah, dan cabut staf, keluar, dikeluarkan, dan turun peran** mengunci workspace host lalu kelas. Tambah staf mengunci baris akun staf baru dengan `FOR KEY SHARE` lebih dulu. Menghapus kelas lebih dulu menghapus ruang `removed` yang kosong, masing-masing di transaction-nya sendiri (ruang, lalu keanggotaan, seperti penyapu), sebelum mengambil kunci host dan kelas; kunci kelas tidak pernah dipegang sambil mengunci ruang.
- **Impor, kirim ulang, dan cabut undangan** mengunci kelas, lalu baris undangan. Tidak ada foreign key ke `users` yang ditulis, jadi tidak perlu kunci akun.
- **Menghapus akun** mengunci baris akun, lalu workspace pribadi dan ruang pesertanya, lalu host dan kelas tempat akun itu menjadi pengajar.
- **Penugasan** (buat, ubah, urutkan, hapus) mengunci kelas saja.
- **Tautkan proyek dan kumpulkan** mengunci baris keanggotaan peserta (setelah `classrooms` di urutan di atas, seperti menerima undangan); tautkan lalu mengunci proyeknya `FOR SHARE` (sejak A5). Tidak ada kelas atau workspace yang dikunci; insert submission hanya mengambil `FOR KEY SHARE` foreign key ke proyek dan penugasan, yang tidak bentrok dengan update proyek oleh deploy.
- **Mengakhiri kelas** (penyapu di `ends_at` dan `POST .../end`) mengunci kelas, lalu proyek yang berjalan di ruang pesertanya (urut ID). Pengingat dan purge kelas mengunci kelas saja.
- **Menghapus satu ruang peserta** mengunci ruang itu, lalu baris keanggotaannya. Hapus proyek, database, bucket, dan Valkey berjalan lebih dulu di transaction masing-masing, seperti hapus akun.
- **Mengeluarkan peserta** mengunci kelas, lalu baris keanggotaan, lalu proyek yang berjalan di ruangnya.
- **Memindahkan proyek** mengunci workspace sumber dan workspace pribadi (urut ID), lalu database, bucket, dan Valkey yang terpasang, lalu proyek. Deploy mengunci workspace yang dibacanya sebelum transaction lalu proyek, dan menolak `PROJECT_MOVED` bila proyek sudah pindah di antaranya, jadi batasnya tidak pernah dihitung di workspace yang tidak terkunci. Pemeriksaan "ruang peserta masih terbuka" di deploy memakai kelas yang sudah dikunci `ContainerSlotLock` (`FOR NO KEY UPDATE`, bentrok dengan `FOR UPDATE` milik mengakhiri kelas): deploy yang menunggu pengajar mengakhiri kelas lalu ditolak `CLASSROOM_ARCHIVED`, dan deploy yang lebih dulu membuat pengakhiran menunggu; deployment itu sudah diterima sebelum kelas selesai, berjalan, lalu tertidur lewat penyapu tidur otomatis. Buat proyek, database, bucket, dan Valkey membaca kelas tanpa kunci; karena `ends_at` yang lewat sudah berarti selesai, penyapu tidak membuka celah.
- **Snapshot tenggat** menghitung tanpa kunci, lalu di transaction pendek mengambil `FOR KEY SHARE` pada host, kelas, dan penugasan (urutan `workspaces`, `classrooms`, lalu barisnya) sebelum insert, supaya foreign key tidak mengambil kunci yang sama dengan urutannya sendiri. Menghapus kelas (host lalu kelas `FOR UPDATE`) jadi menunggu snapshot, atau snapshot menunggu penghapusan lalu tidak mencatat apa pun. Test PostgreSQL di `tests/Feature/Concurrency/AssignmentSnapshotLockingTest.php`.
- **Alat admin**: akhiri kelas mengunci kelas, lalu proyek yang berjalan di ruang pesertanya, seperti mengakhiri kelas oleh pengajar; buka kembali mengunci kelas saja; cabut pengajar terakhir mengunci host, kelas, lalu baris undangan, seperti cabut undangan; tunjuk pengajar mengunci akun (`FOR KEY SHARE`), host, lalu kelas, seperti tambah staf; cabut staf mengunci host lalu kelas, seperti cabut staf oleh pengajar.
- **Cek** tidak mengunci apa pun selama request HTTP; hanya membaca ulang deployment aktif, mencatat hasil, dan memangkas di transaction pendek setelahnya, tanpa kunci baris. Pemicunya di jalur deploy berjalan setelah transaction deploy commit, jadi jalur deploy tidak mendapat kunci atau query baru di dalam transaction-nya.

Test bersamaan ada di `tests/Feature/Concurrency/ClassroomLockingTest.php` (PostgreSQL): dua impor bersamaan, tambah dan cabut staf bersamaan dengan bergabung (termasuk staf yang ditambah di antara kunci akun dan kunci kelas), dua pengajar yang mundur bersamaan, dan menerima undangan yang sedang dicabut. Untuk penugasan di `tests/Feature/Concurrency/AssignmentLockingTest.php`: satu proyek ditautkan ke dua penugasan bersamaan, dua pengumpulan bersamaan, dan dua penugasan dibuat bersamaan. Untuk batas agregat di `tests/Feature/Concurrency/ClassroomCapacityLockingTest.php`: dua ruang peserta men-deploy ke slot terakhir bersamaan (tepat satu lolos), bangunkan bersamaan dengan deploy, lalu tanpa deadlock bersama tambah staf, bergabung, serta tautkan dan kumpulkan. Untuk akhir kelas di `tests/Feature/Concurrency/ClassroomLifecycleLockingTest.php`: pindah proyek bersamaan dengan deploy (dua arah), mengakhiri kelas bersamaan dengan bergabung (dua arah), dengan deploy (dua arah), dan dengan kumpul, mengeluarkan peserta bersamaan dengan kumpul (dua arah), pindah proyek bersamaan dengan tautkan penugasan dan dengan hapus ruang, serta tambah staf bersamaan dengan hapus ruang. Jalur lain berjalan di proses PHP terpisah (`tests/Support/Concurrency/learn.php`) dan test memeriksa transaction-nya tidak diulang.

## Rollback migrasi

`2026_11_30_000002_create_classrooms_tables` menolak di-rollback selama masih ada workspace `class_seat` atau workspace dengan `limit_profile_source = classroom`, dengan pesan yang menyebut jumlahnya. Hapus kelas dan ruang pesertanya dulu.

`2026_11_30_000003_add_classroom_invitations` menambah kolom `invited_name`, `invited_email`, `invite_token_hash` (unik), `invite_expires_at`, dan `invited_at` di `classroom_enrollments`, index `(status, invite_expires_at)` untuk penyapu, dan index unik parsial per alamat. Semua kolom nullable dan tabelnya kecil (fitur mati di production), jadi kuncinya singkat (`lock_timeout` 5 detik di PostgreSQL). Rollback menolak selama masih ada baris `invited` atau baris dengan `source = csv` (peserta yang datang dari CSV, aktif maupun `ended`), dengan pesan yang menyebut kedua jumlahnya, karena irisan pertama tidak mengenal nilai `csv`. Cabut undangannya dan hapus kelas peserta itu dulu; selama peserta CSV masih aktif, rollback memang tidak bisa dijalankan.

`2026_12_01_000001_create_assignments_tables` membuat `assignments`, `assignment_submissions`, dan `assignment_checks` (tabel baru, `lock_timeout` 5 detik di PostgreSQL). Rollback menolak selama masih ada penugasan, dengan pesan yang menyebut jumlahnya; hapus penugasannya dulu (`DELETE app/assignments/{id}`), submission dan cek ikut terhapus.

`2026_12_01_000002_add_classroom_lifecycle` menambah kolom langkah di `classrooms` (`end_reminded_at`, `archived_at`, `purge_reminded_14_days_at`, `purge_reminded_3_days_at`, `purged_at`) dengan index `(status, ends_at)` dan `(status, purge_at)` untuk penyapu, `classroom_enrollments.removed_at` dengan index `(status, removed_at)`, dan `assignment_submissions.project_moved_at`. Semua nullable dan tabelnya kecil (`lock_timeout` 5 detik di PostgreSQL). Rollback menolak selama masih ada keanggotaan `removed` atau kelas `archived` atau `purged`, dengan pesan yang menyebut kedua jumlahnya, karena catatan langkah yang sudah berjalan akan hilang.

`2026_12_01_000003_create_assignment_snapshots_and_learn_survey` membuat `assignment_snapshots`, menambah `classroom_id`, `survey_reuse`, dan `survey_question_trend` di `feedbacks` dengan index unik parsial `feedbacks_learn_pilot_unique`, index `assignments (due_at)`, `classrooms.ended_by_admin_at`, dan `classroom_staff.teacher_since` (diisi `created_at` untuk pengajar yang sudah ada). Rollback menolak selama masih ada snapshot atau jawaban survei `learn_pilot`, dengan pesan yang menyebut kedua jumlahnya: angka pilot dan jawaban survei tidak bisa diminta ulang, jadi ekspor dulu (`GET admin/assignment-snapshots`, `GET admin/feedback?category=learn_pilot`), baru hapus. Migrasi ini harus di-rollback sebelum migrasi penugasan, karena snapshot merujuk `assignments`.

## Audit dan data pribadi

| Aksi | Subjek | Metadata |
| --- | --- | --- |
| `classroom.created` | kelas | `host_workspace_id`, `asks_student_number`, `archive_days` |
| `classroom.updated` | kelas | `host_workspace_id`, `fields` (nama field yang berubah, tanpa nilainya) |
| `classroom.deleted` | kelas | `host_workspace_id` |
| `classroom.join_link_created` | kelas | `host_workspace_id`, `replaced` |
| `classroom.join_link_revoked` | kelas | `host_workspace_id` |
| `classroom.joined` | kelas | `host_workspace_id`, `enrollment_id`, `seat_workspace_id`, `source` |
| `classroom.staff_removed` | kelas | `host_workspace_id`, `member_user_id`, `role`, `reason` (`left_host`, `removed_from_host`, `demoted_in_host`, `removed_by_teacher`, `left_classroom`) |
| `classroom.enrollment_ended` | kelas | `host_workspace_id`, `enrollment_id`, `reason` (`account_deleted`) |
| `classroom.end_reminded` | kelas | `host_workspace_id`, `days_before` (7), `recipients` (jumlah); aktor `system` |
| `classroom.archived` | kelas | `host_workspace_id`, `early`, `purge_at`, `sleep_commands` (jumlah); aktor pengajar, atau `system` dari penyapu |
| `classroom.reopened` | kelas | `host_workspace_id`, `ends_at` |
| `classroom.purge_reminded` | kelas | `host_workspace_id`, `days_before` (14 atau 3), `recipients` (jumlah); aktor `system` |
| `classroom.purged` | kelas | `host_workspace_id`, `enrollments`, `invitations_deleted` (jumlah); aktor `system` |
| `classroom.seat_deleted` | kelas | `host_workspace_id`, `enrollment_id`, `seat_workspace_id`, `reason` (`classroom_purged`, `participant_removed`); aktor `system` |
| `classroom.participant_removed` | kelas | `host_workspace_id`, `enrollment_id`, `seat_workspace_id`, `seat_deletes_at`, `sleep_commands` |
| `classroom.project_moved` | kelas | `host_workspace_id`, `enrollment_id`, `assignment_id`, `project_id` |
| `project.moved` | proyek | `from_workspace_id`, `to_workspace_id`, `database_id`, `bucket_id`, `valkey_id`, `released_submissions` |
| `project.classroom_sleep_requested` | proyek | `command_id`, `deployment_id`, `agent_node_id`, `reason` (`classroom_ended`, `participant_removed`); aktor sistem `learn:classroom-sleep` |
| `classroom.staff_added` | kelas | `host_workspace_id`, `member_user_id`, `role` |
| `classroom.staff_role_changed` | kelas | `host_workspace_id`, `member_user_id`, `from`, `to` |
| `classroom.roster_imported` | kelas | `host_workspace_id`, `invited`, `skipped`, `invalid` (jumlah saja) |
| `classroom.invitation_resent` | kelas | `host_workspace_id`, `enrollment_id` |
| `classroom.invitation_revoked` | kelas | `host_workspace_id`, `enrollment_id` |
| `classroom.invitations_pruned` | kelas | `host_workspace_id`, `count`; aktor `system` |
| `assignment.created` | kelas | `host_workspace_id`, `assignment_id`, `allows_late`, `has_template` |
| `assignment.updated` | kelas | `host_workspace_id`, `assignment_id`, `fields` (nama field yang berubah, tanpa nilainya) |
| `assignment.deleted` | kelas | `host_workspace_id`, `assignment_id`, `submissions` (jumlah yang sudah dikumpulkan) |
| `assignment.reordered` | kelas | `host_workspace_id`, `assignment_ids` (urutan baru) |
| `assignment.project_linked` | kelas | `host_workspace_id`, `assignment_id`, `enrollment_id`, `project_id`, `previous_project_id`, `submission_cleared` |
| `assignment.submitted` | kelas | `host_workspace_id`, `assignment_id`, `enrollment_id`, `deployment_id`, `late`, `resubmitted` |
| `assignment.checks_requested` | kelas | `host_workspace_id`, `assignment_id`, `enrollment_id` (`null` untuk semua peserta), `queued` (jumlah) |
| `classroom.admin_ended` | kelas | `reason`, `host_workspace_id`, `previous_ends_at`, `already_ended`; aktor admin, dengan IP dan user agent |
| `classroom.admin_reopened` | kelas | `reason`, `host_workspace_id`, `previous_ends_at`, `was_ended_by_admin`, `was_archived` (kelas `archived` kembali `active`); aktor admin |
| `classroom.admin_teacher_appointed` | kelas | `reason`, `host_workspace_id`, `member_user_id`, `previous_role` (`mentor` atau `null`); aktor admin |
| `classroom.admin_staff_revoked` | kelas | `reason`, `host_workspace_id`, `member_user_id`, `role`, `was_last_teacher`, `join_link_revoked`, `revoked_invitation_ids` (ID baris undangan yang dicabut, tanpa nama atau alamat); aktor admin |
| `workspace.created` | ruang peserta | `type` (`class_seat`), `classroom_id` |
| `workspace.deleted` | ruang peserta | `reason` (`account_deleted`, `classroom_purged`, `participant_removed`), `type` (`class_seat`) |

Audit hanya memuat ID, peran, flag, jumlah, dan nama field. Nama kelas, judul dan deskripsi penugasan, nama orang, email, NIM, dan token tidak pernah masuk audit. Hasil cek tidak masuk audit; tabelnya hanya memuat status HTTP dan durasi, bukan isi response. Alias subjek di API admin adalah `classroom`.

Catatan masa simpan: `classroom.joined` menautkan ID akun ke ID kelas dan tetap ada setelah purge kelas, karena audit belum punya penyapu. Bersama angka agregat, itu bisa menunjuk orang di kelas kecil; karena itu snapshot di bawah 5 peserta tidak menyimpan angka per status. Masa simpan audit kelas menjadi bahan privasi-v5, belum diubah di sini.

Data yang disimpan untuk peserta: keanggotaan, NIM (bila kelas memintanya), waktu bergabung, dan untuk baris CSV nama serta alamat email dari file. Staf kelas melihatnya di daftar peserta bersama nama, username, dan username GitHub akun yang bergabung, tetapi tidak pernah email akun. Nama, alamat, dan NIM dari CSV tidak masuk audit, log aplikasi, atau email undangan. Undangan yang kedaluwarsa lebih dari 30 hari dihapus penyapu; menghapus akun peserta mengosongkan nama dan alamat CSV di barisnya; purge kelas dan penghapusan ruang peserta yang dikeluarkan mengosongkan semuanya ([Akhir kelas](#akhir-kelas-irisan-a5)). Pemberitahuan privasi untuk data ini (privasi-v5) harus berlaku sebelum fitur dinyalakan di production.

Sisa risiko: email undangan dikirim lewat queue, jadi payload job (alamat dan token) ada di tabel `jobs`, dan di `failed_jobs` bila pengiriman gagal, sama seperti undangan workspace. Pesan error transport SMTP yang dilaporkan bisa memuat alamat penerima.

## Belum di irisan ini

- Syarat deployment selain "path menjawab 2xx" (teks di halaman, `{nim}`), query string di path cek.
- Run job terjadwal (ADR-022) tidak masuk batas kelas, karena tidak dihitung sebagai container berjalan. Ini aman selama default ruang peserta untuk jadwal (`max_schedules`) dan worker (`max_worker_containers`) tetap `0`; profil ruang peserta yang membukanya perlu batas kelas untuk job lebih dulu.
- Angka pemakaian kelas (container berjalan, build dalam satu jam) belum ada di `GET app/pilot-limits` atau ringkasan kelas; Console hanya melihatnya saat ditolak.
- Pengingat tambahan untuk ruang peserta yang dikeluarkan selain pemberitahuan saat dikeluarkan (14 hari).
- Pindah proyek ke workspace tim, atau memindahkan database tanpa proyeknya.
- Daftar `GET app/workspaces` belum berhalaman; pengajar kelas besar menerima satu baris per ruang peserta. Perlu paginasi atau penyaringan `class_seat` sebelum kelas besar.
