# Sakala Learn: Kelas dan Ruang Peserta

Kelas menempel di workspace tim biasa (host) yang profil batasnya mengizinkan. Setiap peserta yang bergabung mendapat **ruang peserta**: workspace bertipe `class_seat` miliknya sendiri, dengan pengajar dan mentor kelas yang masih sah sebagai `viewer`. Karena itu batas akses proyek, deployment, log, secret, dan credential database tetap ditegakkan policy workspace yang sudah ada: staf membaca proyek peserta tanpa pernah melihat nilai secret atau credential, dan peserta tidak bisa melihat ruang peserta lain (ADR-026, keputusan maintainer 30 November 2026).

Dokumen ini adalah kontrak dua irisan pertama: kelas, tautan kelas, bergabung, menghapus kelas kosong (A1), lalu kelola staf, daftar peserta, unggah CSV dengan undangan email, kirim ulang dan cabut undangan, serta penyapu undangan kedaluwarsa (A2). Penugasan, cek deployment, pengumpulan, ringkasan pengajar, batas agregat kelas, dan siklus akhir kelas menyusul di rilis berikutnya.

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
| Pengajar (`teacher`) | `classroom_staff` | `owner` atau `member` | `viewer` | membaca, mengubah, dan menghapus kelas; membuat, membaca ulang, dan mencabut tautan; menambah, mengubah, dan mencabut staf; mengunggah CSV; mengirim ulang dan mencabut undangan |
| Mentor (`mentor`) | `classroom_staff` | anggota peran apa pun | `viewer` | membaca kelas, daftar staf, dan daftar peserta |
| Peserta | `classroom_enrollments` (`active`) | bukan anggota | `owner` ruangnya sendiri | bergabung lewat tautan atau undangan |

Pembuat kelas menjadi pengajar pertamanya. Hak staf mengikuti syarat host itu di dua tempat:

- **Endpoint kelas** memeriksa staf dan keanggotaan host di setiap request.
- **Ruang peserta**: saat seseorang bergabung, hanya staf yang memenuhi syarat yang ditambahkan sebagai `viewer`. Saat staf keluar dari host, dikeluarkan, atau pengajar diturunkan menjadi `viewer` di host, transaction yang sama menghapus baris `viewer`-nya di semua ruang peserta kelas host itu dan baris `classroom_staff`-nya (audit `classroom.staff_removed` dengan `reason`: `left_host`, `removed_from_host`, atau `demoted_in_host`). Mentor yang diturunkan menjadi `viewer` tetap sah. Staf yang menghapus akun kehilangan semua keanggotaan dan baris stafnya bersama akun itu.

Pemilik host yang bukan staf hanya melihat kelas di daftar, bukan isi kelasnya, dan tidak bisa mengangkat dirinya menjadi staf: hanya pengajar kelas yang menambah staf.

### Kelas selalu punya pengajar

Setiap kelas yang belum `purged` punya minimal satu pengajar, dengan pola yang sama seperti `LAST_WORKSPACE_OWNER` untuk pemilik tim. Semua jalan yang membuat pengajar terakhir berhenti menjadi pengajar ditolak `409 CLASSROOM_LAST_TEACHER`, dan tidak ada yang berubah:

| Jalan | Endpoint |
| --- | --- |
| Dicabut dari staf, termasuk mencabut diri sendiri | `DELETE app/classrooms/{classroom}/staff/{staff}` |
| Diubah menjadi mentor | `PATCH app/classrooms/{classroom}/staff/{staff}` |
| Keluar dari host | `POST app/workspaces/{workspace}/leave` |
| Dikeluarkan dari host | `DELETE app/workspaces/{workspace}/members/{member}` |
| Diturunkan menjadi `viewer` di host | `PATCH app/workspaces/{workspace}/members/{member}` |
| Menghapus akun | `DELETE auth/account` |

`classroom_ids` di jawaban menyebut semua kelas yang akan kehilangan pengajar terakhirnya. Jalan keluarnya: tambahkan pengajar lain dulu, atau hapus kelasnya kalau belum ada peserta aktif (`DELETE app/classrooms/{id}`). Endpoint workspace dan akun di atas juga bisa menjawab `409 LAST_WORKSPACE_OWNER` seperti sebelumnya; dokumen OpenAPI belum memuat kode itu (kekurangan lama, di luar Learn), jadi Console membaca `code` dari body, bukan dari tipe yang dihasilkan.

Aturan ini sengaja memilih menolak, bukan menunjuk pengganti otomatis (misalnya pemilik host): pemilik host yang bukan staf tidak boleh melihat peserta tanpa diangkat oleh pengajar (design ADR-026 §4). Kalau pengajar terakhir tidak bisa dihubungi, admin yang menangani.

**Mematikan Learn setelah dipakai.** Aturan ini tetap berlaku saat `SAKALA_LEARN_ENABLED=false`, karena dijaga di jalan workspace dan akun yang tidak ikut mati. Selama fitur mati, endpoint staf dan kelas dijawab `404`, jadi pengajar terakhir yang ingin keluar dari tim atau menghapus akun tidak punya jalan sendiri untuk menunjuk pengganti atau menghapus kelasnya. Sebelum mematikan Learn di instalasi yang sudah punya kelas, hapus kelas yang tidak dipakai lagi selagi fitur masih menyala. Setelah fitur mati, permintaan seperti itu butuh penanganan admin langsung di database sampai endpoint admin kelas tersedia (irisan A6).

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

Semua di bawah `/api/v1`. Pesan error berbahasa Indonesia; Console membaca `code`, seperti [Error Bisnis](API_CONVENTIONS.md#error-bisnis). Di endpoint `app/*`, pengguna yang bukan anggota host atau bukan staf kelas menerima `403` generik tanpa `code`; ID yang tidak ada menjadi `404` tanpa `code` dengan body `{"message": "Data tidak ditemukan."}`, sama untuk semua resource API dan tanpa nama model atau ID ([Resource tidak ditemukan](API_CONVENTIONS.md#resource-tidak-ditemukan)).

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
| `POST` | `app/classroom-invites/{token}/accept` | akun login, email terverifikasi | `student_number` | `201` `ClassroomEnrollmentResource` | `403 EMAIL_VERIFICATION_REQUIRED`, `404 CLASSROOM_INVITE_INVALID`, `409 CLASSROOM_ARCHIVED`, `409 CLASSROOM_ALREADY_JOINED`, `422 CLASSROOM_FULL` (hanya lewat tautan kelas) |
| `GET` | `app/classrooms/{classroom}/staff` | pengajar, mentor | – | `200` daftar `ClassroomStaffResource`, pengajar dulu, lalu yang paling lama | – |
| `POST` | `app/classrooms/{classroom}/staff` | pengajar | `user_id`, `role` | `201` `ClassroomStaffResource` | `422 CLASSROOM_STAFF_NOT_ELIGIBLE`, `409 CLASSROOM_ALREADY_STAFF` |
| `PATCH` | `app/classrooms/{classroom}/staff/{staff}` | pengajar | `role` | `200` `ClassroomStaffResource` | `422 CLASSROOM_STAFF_NOT_ELIGIBLE`, `409 CLASSROOM_LAST_TEACHER` |
| `DELETE` | `app/classrooms/{classroom}/staff/{staff}` | pengajar | – | `204` | `409 CLASSROOM_LAST_TEACHER` |
| `GET` | `app/classrooms/{classroom}/participants` | pengajar, mentor | query `status`, `page`, `per_page` | `200` halaman `ClassroomParticipantResource` | – |
| `POST` | `app/classrooms/{classroom}/roster/preview` | pengajar | multipart `file` | `200` `ClassroomRosterPreviewResource` | `422 CLASSROOM_ROSTER_INVALID`, `409 CLASSROOM_ARCHIVED` |
| `POST` | `app/classrooms/{classroom}/roster/import` | pengajar | multipart `file` | `200` `ClassroomRosterImportResource` | `422 CLASSROOM_ROSTER_INVALID`, `422 CLASSROOM_FULL`, `409 CLASSROOM_ARCHIVED`, `429 CLASSROOM_INVITE_RATE_LIMITED`, `503 EMAIL_DELIVERY_UNAVAILABLE` |
| `POST` | `app/classrooms/{classroom}/invitations/{invitation}/resend` | pengajar | – | `200` `ClassroomParticipantResource` | `422 CLASSROOM_FULL`, `409 CLASSROOM_ARCHIVED`, `429 CLASSROOM_INVITE_RATE_LIMITED`, `503 EMAIL_DELIVERY_UNAVAILABLE` |
| `DELETE` | `app/classrooms/{classroom}/invitations/{invitation}` | pengajar | – | `204` | `429` bawaan Laravel (batas permintaan) |

`{staff}` dan `{invitation}` dicari lewat kelasnya (scoped binding), jadi ID milik kelas lain menjadi `404` tanpa `code`. `{invitation}` hanya cocok dengan undangan yang belum diterima, hidup atau kedaluwarsa; baris yang sudah `active` juga `404` di sana. Semua `404` itu, juga untuk `{workspace}` dan `{classroom}`, memakai body generik yang sama, jadi Console tidak bisa (dan tidak perlu) membedakan ID salah dari baris yang sudah diterima atau dicabut. Validasi gagal menjawab `422` dengan `errors.<field>`.

Batas permintaan (jawaban `429` bawaan Laravel):

- `GET public/classroom-invites/{token}`: `SAKALA_CLASSROOM_INVITE_RATE_LIMIT` per menit **per IP** (default `60`, cukup untuk satu kelas di balik satu NAT kampus yang membuka tautan bersamaan).
- `POST app/classroom-invites/{token}/accept`: `SAKALA_CLASSROOM_JOIN_RATE_LIMIT` per menit **per akun** (default `10`).
- `roster/preview`, `roster/import`, `invitations/{invitation}/resend`, dan `DELETE invitations/{invitation}`: `SAKALA_CLASSROOM_ROSTER_RATE_LIMIT` per menit **per akun** (default `10`). Email undangan punya batas harian sendiri, di [Email undangan](#email-undangan).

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
| `status` | `invited` \| `expired` \| `active` \| `ended` | `invited`: undangan masih berlaku. `expired`: undangan lewat kedaluwarsa, bisa dikirim ulang. `active`: sudah bergabung. `ended`: akun peserta dihapus. Dihitung saat dibaca, jadi tepat tanpa menunggu penyapu. |
| `source` | `link` \| `csv` | Bergabung lewat tautan kelas, atau diundang dari CSV. |
| `invited_name` | string atau null | Nama di baris CSV; `null` untuk baris tautan dan setelah `ended`. |
| `invited_email` | string atau null | Alamat di baris CSV, huruf kecil; `null` untuk baris tautan dan setelah `ended`. Disebut di design §7 ("email, hanya baris CSV"). |
| `student_number` | string atau null | NIM; `null` bila kelas sekarang tidak meminta NIM atau belum diisi. |
| `account` | object atau null | Akun yang bergabung atau menerima undangan: `id` (integer), `name`, `username`, `github_username` (string atau null, dari login GitHub). `null` sebelum diterima dan setelah `ended`. **Email akun tidak pernah ada.** |
| `seat_workspace_id` | string UUID atau null | Ruang peserta, untuk membuka proyeknya sebagai `viewer`; `null` sebelum bergabung. |
| `invited_at` | string ISO 8601 atau null | Kapan email undangan terakhir dikirim; `null` untuk baris tautan. |
| `invite_expires_at` | string ISO 8601 atau null | Kedaluwarsa undangan yang belum diterima; `null` setelah diterima dan untuk baris tautan. |
| `joined_at` | string ISO 8601 atau null | Kapan bergabung; `null` untuk undangan. |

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
| `invitations_count` | integer | Undangan CSV yang belum diterima dan belum kedaluwarsa. Masing-masing memegang satu tempat. |
| `expired_invitations_count` | integer | Undangan CSV yang sudah lewat kedaluwarsa, belum diterima, dan belum dihapus penyapu (paling lama 30 hari setelah kedaluwarsa). Tidak memegang tempat; pengajar bisa mengirim ulang atau mencabutnya. Dihitung saat dibaca dari `invite_expires_at`, sama seperti status `expired` di daftar peserta, jadi tepat tanpa menunggu penyapu. Di daftar kelas dihitung di query yang sama (satu subquery per hitungan), jadi jumlah query tidak bertambah dengan jumlah kelas. |
| `max_participants` | integer | Tempat di kelas, dari profil host atau default instalasi: peserta aktif ditambah undangan hidup tidak melewatinya. |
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
| `CLASSROOM_ARCHIVED` | `409` | Kelas tidak `active` atau `ends_at` sudah lewat: bergabung, membaca tautan publik, dan membuat tautan ditolak. | – |
| `CLASSROOM_INVITE_INVALID` | `404` | Token salah, sudah diganti, dicabut, atau kedaluwarsa. Jawabannya sama untuk semua kasus, jadi mencoba token tidak memberi tahu token mana yang pernah ada. | – |
| `CLASSROOM_ALREADY_JOINED` | `409` | Akun sudah peserta aktif kelas itu. | `seat_workspace_id` (string UUID atau null) |
| `CLASSROOM_JOIN_LINK_MISSING` | `404` | Kelas tidak punya tautan yang berlaku untuk disalin ulang. | – |
| `CLASSROOM_NOT_EMPTY` | `409` | Menghapus kelas yang masih punya peserta aktif. Dihitung di bawah row lock kelas. | `participants` (integer) |
| `CLASSROOM_LAST_TEACHER` | `409` | Perubahan akan membuat kelas tanpa pengajar ([Kelas selalu punya pengajar](#kelas-selalu-punya-pengajar)). | `classroom_ids` (array of string UUID) |
| `CLASSROOM_STAFF_NOT_ELIGIBLE` | `422` | Akun bukan anggota host, atau `viewer` host yang diminta menjadi pengajar. | – |
| `CLASSROOM_ALREADY_STAFF` | `409` | Akun sudah staf kelas ini; ubah perannya dengan `PATCH`. Dijaga juga oleh index unik `(classroom_id, user_id)`. | – |
| `CLASSROOM_ROSTER_INVALID` | `422` | File CSV tidak bisa dibaca. Tidak ada yang diimpor. | `reason`: `encoding`, `header`, `empty`, `too_many_rows` |
| `CLASSROOM_INVITE_RATE_LIMITED` | `429` | Email undangan akan melewati batas harian kelas, instalasi, atau salah satu alamatnya. Tidak ada yang diundang atau dikirim. | `retry_after` (detik), `remaining` (email dari permintaan ini yang masih bisa keluar sekarang) |
| `EMAIL_DELIVERY_UNAVAILABLE` | `503` | Impor atau kirim ulang saat instalasi tidak bisa mengirim email. | – |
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
| Peserta aktif ditambah undangan hidup tidak melewati `max_classroom_participants` | hitungan di bawah row lock kelas (bergabung, impor, kirim ulang) | `SELECT ... FOR UPDATE` pada `classrooms` lewat hash token, sehingga tautan yang diganti di tengah jalan dijawab `CLASSROOM_INVITE_INVALID` |
| Satu undangan atau peserta aktif per alamat per kelas | index unik parsial `classroom_enrollments_invited_email_unique (classroom_id, invited_email) WHERE invited_email IS NOT NULL AND status IN ('invited', 'active')` | Impor memeriksa ulang di bawah row lock kelas, jadi dua impor bersamaan berjalan bergantian dan yang kedua melewati baris yang sudah diundang |
| Token undangan unik | `classroom_enrollments.invite_token_hash` unik | – |
| Satu baris staf per orang per kelas | index unik `classroom_staff (classroom_id, user_id)` | Tambah staf memeriksa di bawah row lock kelas; pelanggaran index dipetakan ke `CLASSROOM_ALREADY_STAFF` |
| Kelas selalu punya pengajar | cek di bawah row lock host lalu kelas di semua jalan (`ClassroomStaffAccess`) | Dua pengajar yang mundur bersamaan mengantre di baris host, jadi yang kedua melihat hasil yang pertama dan ditolak |
| Kelas tidak melewati `max_classrooms` | hitungan di bawah row lock workspace host | Lock yang sama dipakai menghapus tim dan kelas |
| Hanya staf sah yang menjadi `viewer` ruang peserta | `ClassroomStaffAccess` saat bergabung, saat staf ditambah atau dicabut, dan saat keanggotaan host berubah | Tambah, ubah, dan cabut staf, juga keluar, dikeluarkan, dan turun peran di host mengunci host lalu kelas; bergabung mengunci kelas, jadi salah satunya selalu melihat hasil yang lain |
| Host tidak hilang selama punya kelas | FK `classrooms.host_workspace_id` `RESTRICT`, ditambah cek di `DeleteTeamWorkspaceAction` dan `DeleteAccountAction` | – |

Urutan kunci semua jalur kelas: `users`, lalu `workspaces` (host atau ruang peserta), lalu `classrooms`, lalu `limit_profiles`.

- **Bergabung** mengunci baris akun peserta dan staf dengan `FOR KEY SHARE` (hanya bentrok dengan penghapusan akun), lalu kelas, lalu profil ruang peserta (`FOR SHARE`). Tanpa urutan ini, bergabung yang memegang kelas bisa deadlock (`40P01`) dengan pengajar yang menghapus akun, yang mengunci barisnya lalu menyentuh `classrooms.created_by`. Deadlock atau kegagalan serialisasi yang tetap terjadi diulang sampai 3 kali. Staf yang akunnya hilang sebelum kunci diambil tidak ditambahkan, jadi tidak ada pelanggaran foreign key.
- **Bergabung yang mendapati staf baru** (ditambah setelah baris akun dikunci, sebelum kelas dikunci) membatalkan transaction-nya dan mengulang dari awal, sehingga staf baru ikut dikunci dan dipasang sebagai `viewer`. Paling banyak 5 percobaan.
- **Menerima undangan** mengunci akun, lalu kelas, lalu baris undangannya.
- **Membuat dan menghapus kelas, tambah, ubah, dan cabut staf, keluar, dikeluarkan, dan turun peran** mengunci workspace host lalu kelas. Tambah staf mengunci baris akun staf baru dengan `FOR KEY SHARE` lebih dulu.
- **Impor, kirim ulang, dan cabut undangan** mengunci kelas, lalu baris undangan. Tidak ada foreign key ke `users` yang ditulis, jadi tidak perlu kunci akun.
- **Menghapus akun** mengunci baris akun, lalu workspace pribadi dan ruang pesertanya, lalu host dan kelas tempat akun itu menjadi pengajar.

Test bersamaan ada di `tests/Feature/Concurrency/ClassroomLockingTest.php` (PostgreSQL): dua impor bersamaan, tambah dan cabut staf bersamaan dengan bergabung (termasuk staf yang ditambah di antara kunci akun dan kunci kelas), dua pengajar yang mundur bersamaan, dan menerima undangan yang sedang dicabut.

## Rollback migrasi

`2026_11_30_000002_create_classrooms_tables` menolak di-rollback selama masih ada workspace `class_seat` atau workspace dengan `limit_profile_source = classroom`, dengan pesan yang menyebut jumlahnya. Hapus kelas dan ruang pesertanya dulu.

`2026_11_30_000003_add_classroom_invitations` menambah kolom `invited_name`, `invited_email`, `invite_token_hash` (unik), `invite_expires_at`, dan `invited_at` di `classroom_enrollments`, index `(status, invite_expires_at)` untuk penyapu, dan index unik parsial per alamat. Semua kolom nullable dan tabelnya kecil (fitur mati di production), jadi kuncinya singkat (`lock_timeout` 5 detik di PostgreSQL). Rollback menolak selama masih ada baris `invited` atau baris dengan `source = csv` (peserta yang datang dari CSV, aktif maupun `ended`), dengan pesan yang menyebut kedua jumlahnya, karena irisan pertama tidak mengenal nilai `csv`. Cabut undangannya dan hapus kelas peserta itu dulu; selama peserta CSV masih aktif, rollback memang tidak bisa dijalankan.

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
| `classroom.staff_added` | kelas | `host_workspace_id`, `member_user_id`, `role` |
| `classroom.staff_role_changed` | kelas | `host_workspace_id`, `member_user_id`, `from`, `to` |
| `classroom.roster_imported` | kelas | `host_workspace_id`, `invited`, `skipped`, `invalid` (jumlah saja) |
| `classroom.invitation_resent` | kelas | `host_workspace_id`, `enrollment_id` |
| `classroom.invitation_revoked` | kelas | `host_workspace_id`, `enrollment_id` |
| `classroom.invitations_pruned` | kelas | `host_workspace_id`, `count`; aktor `system` |
| `workspace.created` | ruang peserta | `type` (`class_seat`), `classroom_id` |
| `workspace.deleted` | ruang peserta | `reason` (`account_deleted`), `type` (`class_seat`) |

Audit hanya memuat ID, peran, dan nama field. Nama kelas, nama orang, email, NIM, dan token tidak pernah masuk audit. Alias subjek di API admin adalah `classroom`.

Data yang disimpan untuk peserta: keanggotaan, NIM (bila kelas memintanya), waktu bergabung, dan untuk baris CSV nama serta alamat email dari file. Staf kelas melihatnya di daftar peserta bersama nama, username, dan username GitHub akun yang bergabung, tetapi tidak pernah email akun. Nama, alamat, dan NIM dari CSV tidak masuk audit, log aplikasi, atau email undangan. Undangan yang kedaluwarsa lebih dari 30 hari dihapus penyapu; menghapus akun peserta mengosongkan nama dan alamat CSV di barisnya. Pemberitahuan privasi untuk data ini (privasi-v5) harus berlaku sebelum fitur dinyalakan di production.

Sisa risiko: email undangan dikirim lewat queue, jadi payload job (alamat dan token) ada di tabel `jobs`, dan di `failed_jobs` bila pengiriman gagal, sama seperti undangan workspace. Pesan error transport SMTP yang dilaporkan bisa memuat alamat penerima.

## Belum di irisan ini

- Penugasan, cek deployment, pengumpulan, dan ringkasan pengajar (irisan A3).
- Mengeluarkan peserta aktif, siklus akhir kelas, dan pindah proyek ke workspace pribadi (irisan A5).
- Batas agregat kelas (`max_classroom_active_containers`, `max_classroom_builds_per_hour`) belum diperiksa saat deploy.
- Daftar `GET app/workspaces` belum berhalaman; pengajar kelas besar menerima satu baris per ruang peserta. Perlu paginasi atau penyaringan `class_seat` sebelum kelas besar.
