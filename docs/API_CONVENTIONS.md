# API Conventions

## Versioning

Endpoint publik aplikasi dimulai dari `/api/v1`. Breaking change memakai versi mayor baru; penambahan field kompatibel tetap berada pada versi aktif.

Jalur token `/api/token/v1` (CLI, CI, dan agent AI dengan personal access token) diversikan terpisah dan kontraknya ada di [Token API](TOKEN_API.md). Route di sana memakai controller, Form Request, dan Resource yang sama dengan Console, jadi menghapus atau mempersempit field Console yang juga muncul di jalur token adalah breaking change untuk klien token; job CI `token-api-contract` (oasdiff) menahannya.

## Representation

Response sukses wajib dibentuk melalui Laravel API Resource dan memakai object `data`. Collection memakai `Resource::collection()` sehingga dapat menambahkan `links` dan `meta`. Controller tidak boleh membangun payload domain dengan `response()->json()`. Satu-satunya pengecualian envelope adalah `POST /api/agent/v1/commands/{command}/repository-credential`, yang oleh kontrak agent mengembalikan object `{ "username", "token" }` langsung (Resource dengan `$wrap = null`); lihat [Agent API](AGENT_API.md#repository-credential).

Endpoint yang menerima body, query, atau input kompleks wajib menggunakan Form Request. Letakkan class di `app/Http/Requests/Api/V1/<Domain>`; jangan memanggil `$request->validate()` atau `Validator` langsung dari controller. Authorization berbasis resource tetap menggunakan Policy.

```json
{
  "data": {
    "service": "Sakala API",
    "status": "ok",
    "api_version": "v1"
  }
}
```

Gunakan ISO 8601 untuk waktu, UUID/ULID bila identifier publik membutuhkan non-sequential ID, dan idempotency key pada operasi deployment atau project control yang berisiko diduplikasi.

### Waktu

- Respons memakai ISO 8601 dalam UTC (`+00:00` atau `Z`).
- Input tanggal-waktu boleh membawa offset apa pun (`2026-12-20T10:00:00+07:00`, `2026-12-20T03:00:00Z`). API menyimpan dan membandingkan instant yang dimaksud, dalam UTC, jadi kedua contoh itu sama.
- Input tanpa offset (`2026-12-20T10:00:00`) dibaca sebagai UTC, zona waktu aplikasi, bukan WIB. Klien yang mengirim jam lokal wajib menyertakan offset-nya. Console selalu mengirim UTC.
- Pengecualian yang disebut di tempatnya: `from`/`to` berformat `Y-m-d` dengan `range=custom` di endpoint admin yang memakai rentang waktu adalah hari penuh WIB, dan `timezone` jadwal hanya menentukan cara membaca ekspresi cron.

## Agent deployment reports

Endpoint machine agent berada di `/api/agent/v1` dan memakai `Authorization: Bearer <agent-token>` serta `X-Agent-Id`. Hanya agent yang tercatat sebagai `agent_node_id` pada command yang berstatus `Claimed` atau `Running` yang boleh melaporkan data:

- `POST /commands/{command}/events` menerima payload event tunggal yang kompatibel dengan agent saat ini, atau batch `{ "events": [...] }`.
- `POST /commands/{command}/logs` menerima payload log tunggal yang kompatibel dengan agent saat ini, atau batch `{ "logs": [...] }`.

Batch dibatasi oleh `pilot_limits.log_bounds`. `max_request_bytes` membatasi ukuran body setiap request dan ditolak dengan `413`; `max_line_length` dihitung dalam byte; `max_total_bytes` adalah budget kumulatif log untuk satu command. Field protocol yang tidak valid atau budget command yang habis ditolak dengan `422`. Saat pencarian log runtime menyala, baris runtime memakai budget harian project, bukan budget command, dan baris di atas budget itu diterima lalu dibuang tanpa `422`; lihat [Log Runtime](#log-runtime). Server menetapkan `sequence` secara monotonik per deployment dan tidak menyediakan endpoint update/delete untuk record append-only ini.

Header `Idempotency-Key` bersifat opsional. Tanpa header, setiap request dianggap report baru dan append-only. Bila dikirim, key berlaku untuk command, jenis report, dan index item dalam batch. Retry dengan key dan payload logical yang sama mengembalikan range sequence yang sama dan menandai item sebagai duplicate; penggunaan key yang sama untuk payload logical berbeda menghasilkan `409`. Payload logical untuk idempotency dihitung sebelum redaction, sedangkan payload yang disimpan selalu diredaksi. Replay identik dengan key tetap dapat mengembalikan acknowledgement setelah command terminal; report baru pada command terminal tetap menghasilkan `409`.

Response sukses berbentuk Resource berikut:

```json
{
  "data": {
    "accepted_count": 2,
    "duplicate_count": 0,
    "first_sequence": 1,
    "last_sequence": 2
  }
}
```

Message dan metadata event selalu melewati redaction defense-in-depth API sebelum disimpan atau dibroadcast. Agent tetap wajib melakukan redaction lebih awal. Secret tidak pernah dikembalikan pada acknowledgement atau error response.

Untuk ketentuan lengkap durasi retensi, batasan akses (owner, admin, machine agent), keterbatasan teknis redaksi, serta mekanisme pembersihan log, lihat [Pilot Log Retention Policy](LOG_RETENTION.md).

## HTTP

Gunakan method dan status code sesuai semantik HTTP. Validation error memakai `422`, unauthenticated `401`, forbidden `403`, missing resource `404`, dan conflict `409` bila state tidak memungkinkan operasi.

### Resource tidak ditemukan

ID yang tidak ada, atau tidak bisa dicapai lewat route itu (scoped binding, misalnya deployment milik project lain atau undangan kelas yang sudah diterima), dijawab `404` tanpa `code` dengan body yang sama untuk semua resource:

```json
{ "message": "Data tidak ditemukan." }
```

Sebelum 1 Desember 2026 pesannya pesan bawaan Laravel, `No query results for model [App\Models\<Model>] <id>`, yang terkirim juga saat `APP_DEBUG=false`: nama class internal dan ID yang diminta ikut keluar. Sekarang `ModelNotFoundException` dipetakan sekali di `bootstrap/app.php` (`App\Support\Http\MissingModel`), jadi route baru otomatis mengikuti. Path yang tidak cocok dengan route mana pun dan fitur yang dimatikan flag tetap memakai `404` bawaan framework. Console tidak menampilkan `message` dari `404` tanpa `code`.

## Error Bisnis

Error aturan bisnis yang dilihat console selalu memuat `code` yang stabil untuk dibaca mesin dan `message` berbahasa Indonesia untuk ditampilkan ke pengguna. Console memilih perilaku dari `code`, bukan dari isi `message`, karena teksnya boleh berubah. Pesan menyapa pengguna dengan `kamu` dan menyebut `proyek`, sedangkan istilah teknis seperti `deployment`, `repository`, dan `branch` tetap bahasa Inggris.

Error bisnis adalah jawaban, bukan kegagalan, jadi tidak dilaporkan: kelasnya memakai `Illuminate\Contracts\Debug\ShouldntReport`, dan penolakan seperti kuota habis tidak menulis baris `ERROR` atau stack trace ke log. Yang tetap dilaporkan adalah exception dengan jawaban `5xx` karena layanan lain bermasalah (GitHub, penyimpanan avatar, pengiriman email). `tests/Unit/Exceptions/BusinessRuleReportingTest.php` memaksa setiap exception baru di `app/Exceptions` memilih salah satunya.

| `code` | HTTP | Kapan | Field tambahan |
| --- | --- | --- | --- |
| `PROJECT_LIMIT_EXCEEDED` | `422` | Kuota project workspace habis. | `limit`, `current` |
| `ACTIVE_DEPLOYMENT_LIMIT_EXCEEDED` | `422` | Batas deployment yang sedang berjalan tercapai. | `scope` (`project`, `user` untuk workspace pribadi, atau `workspace` untuk tim), `limit`, `current` |
| `ACTIVE_CONTAINER_LIMIT_EXCEEDED` | `422` | Deploy akan melewati batas container berjalan workspace: project yang belum melayani butuh slot untuk semua replika dan container worker-nya, dan project yang melayani hanya untuk tambahannya. Redeploy dengan container sama atau lebih sedikit tidak pernah kena. | `limit`, `current` (container yang berjalan di workspace, termasuk milik project ini), `requested` (replika dan container worker deployment ini), `workers` (container worker di antaranya) |
| `WORKER_CONTAINER_LIMIT_EXCEEDED` | `422` | Deploy akan membuat container worker yang berjalan di workspace melewati `max_worker_containers`. Lihat [Proses Worker](#proses-worker). | `limit`, `current` (container worker project lain), `requested` (container worker project ini) |
| `BUILD_RATE_LIMIT_EXCEEDED` | `422` | Workspace sudah membuat deployment yang mem-build sebanyak batas build per jamnya dalam 60 menit terakhir. Setiap deployment yang mem-build dihitung, apa pun statusnya; deployment yang memakai ulang image tidak dihitung dan tidak pernah ditolak dengan kode ini. Lihat [Batas Workspace](#batas-workspace). | `limit`, `current` (deployment workspace yang mem-build dalam 60 menit terakhir, termasuk milik project yang dihapus; bisa lebih dari `limit` bila admin menurunkan batasnya), `retry_after_seconds` (detik sampai ada slot kosong, minimal `1`) |
| `RESOURCE_LIMIT_EXCEEDED` | `422` | Resource yang diminta di luar batas pilot. | `resource`, `requested`, `maximum` |
| `PROJECT_SUSPENDED` | `409` | Deploy, rollback, restart, inspeksi ulang, atau membangunkan lewat Console project yang ditangguhkan admin. | - |
| `PROJECT_NOT_SLEEPING` | `409` | Membangunkan lewat Console project yang `runtime_status`-nya bukan `sleeping`. | `runtime_status` |
| `PROJECT_WAKE_LIMIT_EXCEEDED` | `409` | Membangunkan project, dengan semua replika dan container worker deployment yang tidur, akan melewati batas container berjalan workspace, atau container worker-nya akan melewati `max_worker_containers`. Endpoint publik tidak menyertakan angkanya. | `limit`, `current` (container project lain), `requested` (container yang dinyalakan); hanya lewat Console |
| `PROJECT_REPLICAS_UNSUPPORTED` | `409` | Deploy project dengan lebih dari 1 replika yang tidak bisa dijalankan node mana pun: node-nya belum punya capability `replicas`, atau batas replika per project node itu lebih kecil. Lihat [Replika](#replika). | `replicas`, `node_maximum` (batas terbesar yang dilaporkan node, atau `null` bila tidak ada node yang bisa menjalankan replika) |
| `PROJECT_RELEASE_COMMAND_UNSUPPORTED` | `409` | Deploy project dengan `release_command` yang tidak bisa dijalankan node mana pun: node tempat project berjalan, atau untuk project baru semua node aktif, belum punya capability `release-command`. Kosongkan `release_command` atau tunggu operator memperbarui agent. Lihat [Perintah Rilis](#perintah-rilis). | - |
| `PROJECT_WORKER_PROCESSES_UNSUPPORTED` | `409` | Deploy project yang punya definisi worker, sementara tidak ada node yang bisa menjalankannya: node tempat project berjalan, atau untuk project baru semua node aktif, belum punya capability `worker-processes`. Hapus worker atau tunggu operator memperbarui agent. Lihat [Proses Worker](#proses-worker). | - |
| `SCHEDULE_LIMIT_EXCEEDED` | `422` | Membuat atau mengaktifkan jadwal saat workspace sudah punya jadwal aktif sebanyak `max_schedules`. Jadwal nonaktif selalu bisa disimpan. Lihat [Jadwal](#jadwal). | `limit`, `current` |
| `SCHEDULE_RUN_REFUSED` | `409` | Run now saat sebuah slot akan dilewati: run jadwal itu masih terbuka, proyek ditangguhkan, belum ada deployment live, node-nya belum punya capability `scheduled-jobs`, atau deployment live disajikan sebagai file statis tanpa container. Tidak ada yang dicatat. | `reason`: `overlap`, `project_suspended`, `no_live_deployment`, `node_unsupported`, `static_files` |
| `SCHEDULE_RUN_NOT_OPEN` | `409` | Stop run pada run yang sudah selesai. | - |
| `PROJECT_REGION_UNAVAILABLE` | `409` | Deploy project yang harus berjalan di region (miliknya sendiri atau default profil workspace) yang tidak punya node yang diizinkan menerima pekerjaan sama sekali. Node region itu yang hanya offline ditunggu. Lihat [Region dan Penempatan](#region-dan-penempatan). | `region` |
| `DEPLOYMENT_ALREADY_FINISHED` | `409` | Membatalkan deployment yang sudah `succeeded` atau `failed`. | `status` |
| `DEPLOYMENT_NOT_ROLLBACK_TARGET` | `409` | Rollback ke deployment yang tidak bisa dijadikan tujuan. Lihat [Rollback dan jeda auto-deploy](#rollback-dan-jeda-auto-deploy). | `reason`: `not_succeeded` (deployment itu tidak `succeeded`), `already_active` (deployment itu yang sedang melayani), `no_commit` (tidak mencatat commit), `branch_changed` (branch-nya bukan branch project sekarang), `settings_unavailable` (pengaturan yang dipakainya tidak tercatat) |
| `PROJECT_NOT_RUNNING` | `409` | Restart project yang tidak punya deployment aktif, atau yang `runtime_status`-nya bukan `running` atau `crashed`. Lihat [Restart](#restart). | `runtime_status` |
| `STATIC_FILES_NEVER_SLEEP` | `409` | Membangunkan lewat Console project yang deployment aktifnya disajikan router node sebagai file statis tanpa container (`serving_mode: files`): tidak pernah tidur, jadi tidak ada yang dibangunkan. Endpoint bangun publik menjawab `202` untuk project seperti ini. Lihat [Situs Statis tanpa Container](#situs-statis-tanpa-container). | - |
| `STATIC_FILES_NO_CONTAINER` | `409` | Restart, atau rekonsiliasi admin, project yang deployment aktifnya disajikan sebagai file statis tanpa container: tidak ada container untuk dinyalakan ulang atau direkonsiliasi, dan tidak ada command yang dibuat. | - |
| `PROJECT_RUNTIME_BUSY` | `409` | Restart saat ada deployment project yang `queued` atau sedang berjalan, atau `RestartProject`, `StopProject`, `SleepProject`, atau `WakeProject` project itu belum selesai. Aman diulang setelahnya. | - |
| `GITHUB_RATE_LIMITED` | `503` | GitHub membatasi permintaan Sakala dan tidak ada jawaban tersimpan. Header `Retry-After` berisi detik tunggu. | `retry_after` |
| `GITHUB_UNAVAILABLE` | `503` | GitHub menjawab error (misalnya `5xx`), jawabannya tidak bisa dibaca, atau tidak bisa dihubungi saat membaca repository, branch, atau commit. Masalahnya bukan di repository kamu; aman diulang. Lihat [Pembacaan GitHub Publik](#pembacaan-github-publik). | - |
| `AVATAR_STORAGE_UNAVAILABLE` | `503` | Foto profil tidak bisa disimpan karena penyimpanan tidak tersedia. | - |
| `EMAIL_DELIVERY_UNAVAILABLE` | `503` | Endpoint yang tugasnya mengirim email dipanggil saat pengiriman email mati. Lihat [Autentikasi](AUTHENTICATION.md#pengiriman-email). | - |
| `REPOSITORY_ACCESS_REVOKED` | `409` | Deploy project GitHub App saat orang yang menjadi sandaran aksesnya tidak lagi punya akses ke repository atau sudah keluar dari tim. Lihat [Akses GitHub untuk project tim](#akses-github-untuk-project-tim). | - |
| `LOG_SEARCH_TOO_BROAD` | `422` | Pencarian log runtime berjalan lebih lama dari `SAKALA_LOG_SEARCH_TIMEOUT_MS` dan dihentikan. Persempit rentang waktu atau pakai `q` yang lebih khas. Lihat [Log Runtime](#log-runtime). | `suggested_window_hours` (integer, 24) |
| `invalid_reset_token` | `422` | Token reset kata sandi salah atau kedaluwarsa, atau emailnya tidak dikenal. | - |
| `email_not_verified` | `403` | Login dengan kata sandi benar, tetapi email belum diverifikasi. Lihat [Autentikasi](AUTHENTICATION.md). | - |
| `LEGAL_ACCEPTANCE_REQUIRED` | `403` | Membuat proyek, membuat database, bucket, atau Valkey, inspeksi ulang, deploy, rollback, atau restart sebelum menyetujui versi terbaru. Lihat [Persetujuan Dokumen](AUTHENTICATION.md#persetujuan-dokumen). | - |
| `REAUTHENTICATION_REQUIRED` | `403` | Akun tanpa kata sandi menghapus akun tanpa login baru di provider. Lihat [Menghapus Akun](AUTHENTICATION.md#menghapus-akun). | - |
| `REAUTHENTICATION_REQUIRED` | `403` | Mendaftar, mematikan, atau membuat ulang kode cadangan verifikasi dua langkah tanpa login atau konfirmasi baru, atau mengirim bukti yang salah jenisnya ke `auth/confirm`. Lihat [Konfirmasi baru](AUTHENTICATION.md#konfirmasi-baru). | `methods` (`password`, `totp`, `recovery_code`, atau `login`) |
| `TWO_FACTOR_CODE_INVALID` | `422` | Kode autentikator atau kode cadangan salah, terlalu lama, atau sudah pernah dipakai. Lihat [Verifikasi Dua Langkah](AUTHENTICATION.md#verifikasi-dua-langkah), juga untuk kode berikut. | - |
| `TWO_FACTOR_CHALLENGE_EXPIRED` | `409` | Session ini tidak punya proses masuk yang menunggu kode. Masuk lagi dari awal. | - |
| `TWO_FACTOR_ENROLMENT_EXPIRED` | `409` | Tidak ada secret yang menunggu kode pertama. | - |
| `TWO_FACTOR_ALREADY_ENABLED` | `409` | Mendaftar saat verifikasi dua langkah sudah aktif. | - |
| `TWO_FACTOR_NOT_ENABLED` | `409` | Mematikan, membuat ulang kode cadangan, atau mereset akun lain saat verifikasi dua langkah tidak aktif. | - |
| `TWO_FACTOR_REQUIRED_FOR_ADMIN` | `403` | Akun admin harus mendaftar verifikasi dua langkah sebelum memakai route admin. Lihat [Wajib untuk admin](AUTHENTICATION.md#wajib-untuk-admin). | - |
| `TWO_FACTOR_DISABLE_REFUSED` | `409` | Mematikan verifikasi dua langkah di akun yang wajib memakainya. | `required_by`, `workspaces` |
| `WORKSPACE_TWO_FACTOR_REQUIRED` | `403` | Workspace mewajibkan verifikasi dua langkah dan anggota ini belum mengaktifkannya. Bisa muncul di semua endpoint workspace dan isinya. Lihat [Wajib di tim](AUTHENTICATION.md#wajib-di-tim), juga untuk dua kode berikut. | `workspace_id`, `workspace_name` |
| `TWO_FACTOR_NEEDED_TO_REQUIRE` | `422` | Owner harus mengaktifkannya di akunnya sendiri sebelum mewajibkannya untuk tim. | - |
| `TWO_FACTOR_UNAVAILABLE` | `409` | Tim tidak bisa mulai mewajibkannya selama fiturnya mati di instalasi ini. | - |
| `TWO_FACTOR_SELF_RESET` | `409` | Admin mereset verifikasi dua langkah akunnya sendiri. | - |
| `TWO_FACTOR_RESET_TARGET_IS_ADMIN` | `409` | Akun yang direset masih admin; cabut perannya dulu. | - |
| `ABUSE_REPORT_CLOSED`, `ABUSE_REPORT_NOT_MATCHED`, `ABUSE_REPORT_MATCH_CHANGED`, `ABUSE_TARGET_STATE` | `409` | Tindakan admin pada laporan penyalahgunaan yang sudah ditutup, belum terhubung ke project, sudah dihubungkan ke project lain, atau yang sasarannya sudah dikunci. Lihat [ABUSE.md](ABUSE.md#antrean-admin), juga untuk kode berikut. | `status` atau `target_status` |
| `ABUSE_REPORT_IS_APPEAL`, `ABUSE_REPORT_NOT_APPEAL` | `409` | Admin menutup banding seperti laporan biasa, atau memutuskan laporan yang bukan banding. | - |
| `APPEAL_ALREADY_OPEN`, `APPEAL_NOT_AVAILABLE` | `409` | Mengajukan banding saat yang sebelumnya belum diputuskan, atau saat tidak ada penangguhan yang bisa dibanding. Lihat [ABUSE.md](ABUSE.md#banding). | - |
| `ABUSE_REASON_NAMES_REPORTER` | `422` | `reason` memuat nama atau email pelapor. | - |
| `ADMIN_ACCOUNT_CANNOT_BE_DELETED` | `409` | Admin menghapus akunnya sendiri. | - |
| `ACCOUNT_DELETION_CONFLICT` | `409` | Proyek baru terus muncul selama akun dihapus. Aman diulang. | - |
| `WORKSPACE_IS_PERSONAL` | `409` | Mengganti nama, menghapus, meninggalkan, atau mengundang ke workspace pribadi. | - |
| `WORKSPACE_MANAGED_BY_CLASSROOM` | `409` | Action kelola anggota, ganti nama, hapus, atau keluar dipanggil untuk ruang peserta (`class_seat`, ADR-026). Lewat HTTP, `WorkspacePolicy` sudah menolaknya dengan `403` generik. Lihat [Sakala Learn](LEARN.md). | - |
| `LAST_WORKSPACE_OWNER` | `409` | Pemilik terakhir tim keluar, dikeluarkan, atau diturunkan perannya, atau menghapus akun selagi timnya masih punya proyek, database, bucket, Valkey, atau kelas. | `workspaces` (`id`, `name`, `slug`) |
| `CLASSROOM_LAST_TEACHER` | `409` | Pengajar terakhir kelas yang belum `purged` keluar dari host, dikeluarkan, diturunkan menjadi `viewer` di host, dicabut dari staf, diubah menjadi mentor, atau menghapus akun (ADR-026). Lihat [Sakala Learn](LEARN.md#kelas-selalu-punya-pengajar). | `classroom_ids` |
| `WORKSPACE_NOT_EMPTY` | `409` | Menghapus tim yang masih punya proyek, database, bucket, Valkey, atau kelas (ADR-026, status apa pun; kelas tanpa peserta aktif bisa dihapus pengajarnya). Database, bucket, dan Valkey yang sedang dihapus tidak dihitung. | `projects`, `databases`, `buckets`, `valkeys`, `classrooms` (integer, selalu ada) |
| `TEAM_LIMIT_EXCEEDED` | `422` | Menjadi owner satu tim lagi akan melewati batas tim yang dimiliki: membuat tim, menerima undangan owner, atau dijadikan owner. | `limit`, `current` |
| `INVITATION_EMAIL_MISMATCH` | `403` | Menerima undangan sebagai `owner` dari akun yang email terverifikasinya bukan alamat undangan, walaupun membawa token. Saat membaca undangan, kode ini muncul di `accept_error_code`, bukan sebagai error. | - |
| `EMAIL_VERIFICATION_REQUIRED` | `403` | Membuat atau bergabung ke tim, atau bergabung ke kelas (ADR-026), dengan email yang belum diverifikasi. | - |
| `ALREADY_WORKSPACE_MEMBER` | `409` | Mengundang alamat milik anggota, atau menerima undangan saat sudah menjadi anggota. | - |
| `INVITATION_EXPIRED` | `409` | Membaca, menerima, atau menolak undangan yang sudah kedaluwarsa, dengan bukti yang benar. | - |
| `INVITATION_ALREADY_ACCEPTED` | `409` | Membaca, menerima, atau menolak undangan yang sudah diterima, dengan bukti yang benar. | - |
| `INVITATION_DECLINED` | `409` | Membaca, menerima, atau menolak undangan yang sudah ditolak, dengan bukti yang benar. | - |
| `INVITATION_REVOKED` | `409` | Membaca, menerima, atau menolak undangan yang dicabut owner, diganti undangan baru ke alamat yang sama, atau ikut dicabut karena pengundangnya kehilangan peran owner, dengan bukti yang benar. | - |
| `ORIGIN_NOT_ALLOWED` | `403` | `/broadcasting/auth` dari origin selain Console. Lihat [Autentikasi](AUTHENTICATION.md#cookie-dan-aplikasi-pengguna). | - |
| `ADMIN_SELF_DEMOTION` | `409` | Admin mencabut peran admin dari akunnya sendiri lewat API admin. | - |
| `LAST_ADMIN` | `409` | Mencabut peran admin akan membuat Sakala tanpa admin. | - |
| `LIMIT_PROFILE_IN_USE` | `409` | Menghapus profil batas yang masih dipakai workspace. | `workspaces` |
| `DATABASE_LIMIT_EXCEEDED` | `422` | Workspace sudah punya database sebanyak `max_databases` efektifnya. `limit` `0` berarti workspace itu belum boleh membuat database sama sekali. Lihat [Database](#database). | `limit`, `current` |
| `DATABASE_STORAGE_LIMIT_EXCEEDED` | `422` | Membuat database saat ukuran database workspace sudah mencapai `max_database_storage_mb`; database baru akan langsung dikunci. | `limit_mb`, `current_bytes` |
| `DATABASE_REGION_UNAVAILABLE` | `409` | Membuat database di region yang tidak punya node `managed-postgres` yang diizinkan menerima pekerjaan, atau di mana pun bila `region` `null`. | `region` (string atau `null`) |
| `DATABASE_CROSS_REGION_UNSUPPORTED` | `409` | Memasang database ke proyek yang berjalan, atau harus berjalan, di region lain, atau membuat database untuk proyek itu (`project_id`) dengan `region` lain. | `database_region`, `project_region` |
| `DATABASE_NOT_READY` | `409` | Memasang, membaca kredensial, atau merotasi password database yang masih `provisioning`, `failed`, atau `deleting`. Juga deploy proyek yang database terpasangnya masih `provisioning` atau `failed`; push webhook dilewati dengan `reason` `database_not_ready`. Lihat [Membuat Database untuk Proyek](#membuat-database-untuk-proyek). | `status` |
| `DATABASE_LOCKED` | `409` | Memasang database yang `locked` karena penyimpanan workspace penuh. | - |
| `DATABASE_IN_USE` | `409` | Menghapus database yang masih terpasang ke proyek. | `projects` (`id`, `name`, `slug`) |
| `DATABASE_BUSY` | `409` | Merotasi password saat rotasi sebelumnya belum selesai, atau menghapus database yang sedang dibuat node. Aman diulang setelahnya. | - |
| `PROJECT_DATABASE_ALREADY_ATTACHED` | `409` | Memasang database ke proyek, atau membuat database untuk proyek (`project_id`), yang sudah memakai database lain. | `database` (`id`, `name`) |
| `DATABASE_UNAVAILABLE` | `409` | Membuat database untuk proyek (`project_id`) saat tidak ada server database yang bisa menerima database baru (`databases.available` `false`). Membuat database tanpa proyek tidak kena. | - |
| `DATABASE_ENDPOINT_UNAVAILABLE` | `409` | Deploy proyek yang database terpasangnya ada di node yang belum melaporkan alamatnya (`metadata.database.endpoint`). | `database` (`id`, `name`) |
| `BUCKET_LIMIT_EXCEEDED` | `422` | Workspace sudah punya bucket sebanyak `max_buckets` efektifnya. `limit` `0` berarti workspace itu belum boleh membuat bucket. Lihat [Bucket](#bucket). | `limit`, `current` (integer) |
| `BUCKET_STORAGE_LIMIT_EXCEEDED` | `422` | Membuat bucket atau menaikkan kuotanya akan membuat total kuota yang dicadangkan bucket workspace melewati `max_bucket_storage_mb`. | `limit_mb`, `current_mb` (MB yang dicadangkan bucket lain, tanpa bucket ini), `requested_mb` (integer) |
| `BUCKET_REGION_UNAVAILABLE` | `409` | Membuat bucket di region yang tidak punya node `managed-s3` yang diizinkan menerima pekerjaan, atau di mana pun bila `region` `null`. | `region` (string atau `null`) |
| `BUCKET_CAPACITY_UNAVAILABLE` | `409` | Ada node `managed-s3` di region itu, tetapi tidak satu pun punya sisa alokasi untuk kuota yang diminta. Sisa kapasitas tidak disebutkan. | - |
| `BUCKET_NOT_READY` | `409` | Memasang, membaca kredensial, merotasi key, atau mengubah kuota bucket yang masih `provisioning`, `failed`, atau `deleting`. Juga deploy proyek yang bucket terpasangnya masih `provisioning` atau `failed`; push webhook dilewati dengan `reason` `bucket_not_ready`. | `status` |
| `BUCKET_LOCKED` | `409` | Memasang bucket yang dikunci admin. | - |
| `BUCKET_IN_USE` | `409` | Menghapus bucket yang masih terpasang ke proyek. | `projects` (`id`, `name`, `slug`) |
| `BUCKET_BUSY` | `409` | Merotasi key atau mengubah kuota saat permintaan sebelumnya belum selesai, merotasi key saat `CreateBucket` masih berjalan, menghapus bucket yang `CreateBucket`-nya sudah diambil node, atau menghapus akun saat itu terjadi. Aman diulang setelahnya. | - |
| `PROJECT_BUCKET_ALREADY_ATTACHED` | `409` | Memasang bucket ke proyek, atau membuat bucket untuk proyek (`project_id`), yang sudah memakai bucket lain. | `bucket` (`id`, `name`) |
| `BUCKET_UNAVAILABLE` | `409` | Membuat bucket untuk proyek (`project_id`) saat `buckets.available` `false`. Membuat bucket tanpa proyek tidak kena. | - |
| `BUCKET_KEY_ROTATING` | `409` | Deploy proyek yang bucket terpasangnya sedang dalam jendela key tidak pasti, atau membaca kredensial bucket itu. Lihat [Rotasi key](#rotasi-key). Push webhook dilewati dengan `reason` `bucket_key_rotating`. | `bucket` (`id`, `name`) |
| `BUCKET_ENDPOINT_UNAVAILABLE` | `409` | Deploy proyek yang bucket terpasangnya ada di node yang belum melaporkan object storage-nya (`metadata.object_storage`); push webhook dilewati dengan `reason` `bucket_endpoint_unavailable`. | `bucket` (`id`, `name`) |
| `CUSTOM_DOMAIN_LIMIT_EXCEEDED` | `422` | Menambah custom domain saat klaim workspace (`pending`, `verified`, `failed`, `disabled`) sudah sebanyak `max_custom_domains` efektifnya. `limit` `0` berarti workspace itu belum boleh memakai custom domain. Lihat [Custom Domain](#custom-domain). | `limit`, `current` (integer) |
| `DOMAIN_TAKEN` | `409` | Menambah custom domain yang sedang `verified` di project lain. Klaim `pending` di project lain tidak pernah menghalangi. | `hostname` (bentuk akhir) |
| `VALKEY_LIMIT_EXCEEDED` | `422` | Workspace sudah punya Valkey sebanyak `max_valkeys` efektifnya. `limit` `0` berarti workspace itu belum boleh membuat Valkey. Lihat [Valkey](#valkey). | `limit`, `current` (integer) |
| `VALKEY_MEMORY_LIMIT_EXCEEDED` | `422` | Membuat Valkey atau memperbesarnya akan membuat jumlah `maxmemory` Valkey workspace melewati `max_valkey_memory_mb`. | `limit_mb`, `current_mb` (MB Valkey lain, tanpa yang ini), `requested_mb` (integer) |
| `VALKEY_UNAVAILABLE` | `409` | Tidak ada node `managed-valkey` yang boleh menerima Valkey ini: tidak ada di region itu, atau node tempat proyek (`project_id`) berjalan tidak punya peran Valkey. | - |
| `VALKEY_CAPACITY_UNAVAILABLE` | `409` | Ada node `managed-valkey` yang cocok, tetapi anggaran memorinya (`metadata.valkey.capacity_mb`) tidak cukup untuk ukuran yang diminta, juga untuk admin. Sisa anggaran tidak disebutkan. | - |
| `VALKEY_NOT_READY` | `409` | Memasang, membaca kredensial, merotasi password, atau mengubah ukuran Valkey yang masih `provisioning`, `failed`, atau `deleting`. Juga deploy proyek yang Valkey terpasangnya belum siap; push webhook dilewati dengan `reason` `valkey_not_ready`. | `status` |
| `VALKEY_LOCKED` | `409` | Memasang Valkey yang dikunci. | - |
| `VALKEY_IN_USE` | `409` | Menghapus Valkey yang masih terpasang ke proyek. | `projects` (`id`, `name`, `slug`) |
| `VALKEY_BUSY` | `409` | Merotasi password atau mengubah ukuran saat permintaan sebelumnya belum selesai, saat `CreateValkey` masih berjalan, atau menghapus Valkey yang `CreateValkey`-nya sudah diambil node. Aman diulang setelahnya. | - |
| `PROJECT_VALKEY_ALREADY_ATTACHED` | `409` | Memasang Valkey ke proyek, atau membuat Valkey untuk proyek (`project_id`), yang sudah memakai Valkey lain. | `valkey` (`id`, `name`) |
| `VALKEY_NODE_MISMATCH` | `409` | Memasang Valkey ke proyek, atau deploy proyek, yang berjalan (atau wajib berjalan karena region-nya) di node lain dari node Valkey itu. Push webhook dilewati dengan `reason` `valkey_node_mismatch`. | `valkey` (`id`, `name`) |
| `VALKEY_PASSWORD_ROTATING` | `409` | Deploy proyek yang Valkey terpasangnya sedang dalam jendela password tidak pasti, atau membaca kredensial Valkey itu. Push webhook dilewati dengan `reason` `valkey_password_rotating`. | `valkey` (`id`, `name`) |
| `API_TOKEN_LIMIT_EXCEEDED` | `422` | Membuat token API, atau membuat ulang token yang sudah berakhir, saat akun sudah memegang token belum berakhir sebanyak `SAKALA_API_TOKENS_MAX_PER_USER` (default 10), di semua workspace. Token yang sudah berakhir tidak dihitung. Lihat [Authentication](AUTHENTICATION.md#token-api). | `limit`, `current` (integer) |
| `TOKEN_INVALID` | `401` | Request ke `/api/token/v1` tanpa token yang bisa dipakai: tidak dikirim, tidak dikenal, kedaluwarsa, dicabut, tanpa workspace, atau pemiliknya bukan lagi anggota workspace token. Pesannya "Token tidak valid atau sudah berakhir. Buat token baru di Console." `401` di route Console tetap tanpa `code`. Lihat [Token API](TOKEN_API.md#error). | - |
| `TOKEN_SCOPE_MISSING` | `403` | Token tidak punya scope yang diperlukan route di `/api/token/v1`. | `required_scopes` (array of string) |
| `API_TOKEN_SCOPE_NOT_ALLOWED` | `422` | Membuat token API dengan scope di atas peran akun saat ini di workspace token itu, misalnya `deploy` oleh pengamat (`viewer`). | `scopes` (scope yang ditolak), `role` (`owner`, `member`, atau `viewer`) |
| `TOKEN_VARIABLE_RESERVED` | `422` | Hanya lewat token API: menambah, mengubah, atau menghapus variabel yang menentukan apa yang dijalankan atau dimuat build dan container (`RAILPACK_*`, `LD_*`, `NODE_OPTIONS`, dan sejenisnya, `TokenReservedVariable`). Console tetap bisa. Lihat [Token API](TOKEN_API.md#variabel). | `key` (nama variabel), `errors.key` |

Anggota workspace project yang ditangguhkan dan admin menerima `409 PROJECT_SUSPENDED`. Pengguna lain tetap menerima `403` generik tanpa `code`, sehingga tidak bisa mengetahui status project orang lain.

## Bahasa

Locale default adalah `id` (`APP_LOCALE`), dengan fallback `en`. Pesan validasi berasal dari `lang/id/validation.php`, dan nama kolom yang dilihat pengguna diatur di `attributes` pada file yang sama. Bentuk error validasi tetap `{ "message", "errors": { "<kolom>": ["..."] } }`. Pesan yang disusun oleh framework di luar katalog itu, seperti `Unauthenticated.` dan `Too Many Attempts.`, tetap berbahasa Inggris; console memetakannya dari status HTTP.

## Endpoint Implementation

Urutan dependency yang disarankan:

```text
Route -> Controller -> Form Request -> Action -> Model/Service
                    \-> API Resource -> JSON
```

Gunakan DTO di `app/Data/<Domain>` ketika payload melintasi lebih dari satu layer atau memerlukan type yang stabil. Jangan memakai array bebas sebagai kontrak internal untuk workflow domain.

## OpenAPI

Scramble menginfer dokumentasi dari route, validation rules pada Form Request, return type controller, dan API Resource. Jalankan `composer docs:analyse` setiap menambah atau mengubah endpoint. Lihat [panduan OpenAPI](OPENAPI.md).

## GitHub

`GET /api/v1/app/github/installations/{installation}/repositories` menerima `page`, `per_page` (maks. 100), dan `search`, dengan `meta` dan `links` pagination standar. GitHub tidak bisa memfilter endpoint ini, jadi `search` berjalan di API dan hanya memeriksa 1000 repository pertama.

Instalasi GitHub App selalu kembali ke `/projects/new` di console: `?github_installation=connected` saat berhasil, atau `?github_installation=error&error=<kode>` dengan kode `github_app_not_configured`, `github_invalid_state`, `github_invalid_installation`, `github_access_denied`, atau `github_provider_failure`. Tamu diarahkan ke `/login` di console, bukan ke halaman error API.

Webhook `push` membuat deployment untuk project yang `auto_deploy`-nya aktif bila repository, installation, dan branch cocok, memakai commit dari payload dengan `trigger = webhook`. Deployment itu atas nama pemilik workspace pribadi, atau di tim atas nama pembuat project selama ia masih owner atau member, lalu owner tim yang paling lama. Signature diverifikasi lebih dulu, dan `X-GitHub-Delivery` membuat pengiriman ulang tidak melakukan apa-apa. Project yang ditangguhkan, yang kena batas deployment aktif, yang workspace-nya sudah mencapai batas build per jam, atau yang `release_command`-nya tidak bisa dijalankan node mana pun dilewati: webhook tetap `200`, tindakan dicatat di audit (`project.auto_deploy_skipped`, dengan `reason` seperti `build_rate_limit`, `release_command_unsupported`, atau `database_not_ready`), dan owner serta member workspace mendapat notifikasi `project_issue`. Notifikasi batas build menyebut kapan bisa deploy lagi. Pengiriman yang dilewati tidak dicoba ulang. GitHub App harus berlangganan event `push`.

Webhook juga membaca project yang auto-deploy-nya dijeda setelah rollback (`auto_deploy_pause` tidak `null`, `auto_deploy` `false`). Push yang akan men-deploy project itu tidak di-deploy, tetapi dicatat sebagai push yang dilewati dengan `reason` `auto_deploy_paused` (lihat [Push di Monorepo](#push-di-monorepo) untuk bentuk catatannya), tanpa notifikasi dan tanpa email. Push yang memang tidak menyangkut project itu (aturan monorepo) tetap dicatat dengan `no_changes_in_root_directory`. Lihat [Rollback dan jeda auto-deploy](#rollback-dan-jeda-auto-deploy).

Deployment dari push mencatat siapa yang push di `deployments.triggered_by_name`: `pusher.name` dari payload, lalu `sender.login` bila kosong, dipangkas spasinya dan paling panjang 255 karakter; `null` bila keduanya tidak ada. Nama ini yang tampil di `triggered_by` deployment, bukan anggota workspace yang menjadi sandaran deployment-nya.

### URL Repository Publik

`repository.url` (atau `repository_url`) di `POST /api/v1/app/projects`, serta `repository_url` di `POST /api/v1/app/github/repositories/validate` dan `GET /api/v1/app/github/repositories/branches`, menerima bentuk yang sama dengan Console. Semuanya disimpan dan dijawab sebagai satu alamat kanonik `https://github.com/<owner>/<repo>`, dengan huruf besar-kecil seperti yang diketik:

| Bentuk | Contoh |
| --- | --- |
| Alamat repository, dengan atau tanpa `www.`, `/` di akhir, atau `.git` | `https://github.com/owner/repo.git` |
| Tanpa skema, atau dengan `http://` | `github.com/owner/repo` |
| Halaman di dalam repository (branch, file, issue), dengan query atau hash | `https://github.com/owner/repo/tree/main`, `.../blob/main/README.md?plain=1#L3` |
| SSH dari tombol Code | `git@github.com:owner/repo.git`, `ssh://git@github.com/owner/repo.git` |
| Singkatan | `owner/repo` |

Owner mengikuti aturan GitHub (huruf, angka, dan `-`, tidak diawali `-`, paling panjang 39 karakter), dan nama repository huruf, angka, `.`, `_`, dan `-` (paling panjang 100, tidak boleh hanya titik). Host selain `github.com`, port selain bawaan, skema selain `http`/`https`, dan username, password, atau token di dalam URL ditolak dengan `422` di field itu. Aturan ini dikunci oleh fixture `tests/Fixtures/contracts/github-repository-urls.json`, yang juga dipakai test Console.

Alamat halaman branch (`.../tree/<branch>`) mengisi `branch` bila request tidak mengirim `branch` atau mengirimnya kosong. Branch dibaca dari semua segmen setelah `tree` (`.../tree/feat/login` menjadi `feat/login`), jadi untuk alamat folder di dalam branch, kirim `branch` sendiri. `branch` yang dikirim selalu menang. Nama yang tidak mungkin jadi nama branch git (misalnya berisi `..`) diabaikan.

`branch` pada pembuatan dan `PATCH` project harus nama branch yang diterima Git (`GitBranchName`, aturan `git check-ref-format --branch`): tidak ada komponen yang diawali `.` atau diakhiri `.lock`, tanpa `..`, `//`, `@{`, bukan `@` saja, tidak diawali `/` atau `-`, tidak diakhiri `/` atau `.`, dan tanpa spasi, karakter kontrol, `~ ^ : ? * [ \`; paling panjang 255 karakter. Yang lain dijawab `422` pada `branch`. Branch buatan GitHub selalu memenuhi aturan ini. Branch yang tersimpan sebelum aturan ini tidak dimigrasi; ia hanya ditolak saat dipakai di path URL GitHub (deploy commit tertentu).

### Push di Monorepo

Beberapa project di satu workspace boleh memakai repository dan branch yang sama, masing-masing dengan `root_directory` sendiri (misalnya `apps/web`, `apps/api`, `apps/landing`). Push hanya men-deploy project yang terkena perubahan, supaya perubahan di satu folder tidak mengantrekan build semua aplikasi. Belum ada setelan untuk aturan ini; daftar path yang diawasi (watch paths) sengaja ditunda.

Aturannya:

- File yang berubah adalah gabungan `added`, `removed`, dan `modified` dari semua `commits[]` di payload push.
- Setiap project di workspace yang sama dengan repository (`github_repository_id`) dan branch yang sama memiliki folder `root_directory`-nya, apa pun setelan `auto_deploy`-nya. Project yang sudah dihapus, project di branch lain, dan project di workspace lain tidak memiliki folder di sini. `root_directory` dinormalkan tanpa `./` di depan dan tanpa `/` di depan atau belakang.
- Sebuah file milik root yang paling spesifik yang memuatnya: dengan `apps/web` dan `apps/web/admin`, file `apps/web/admin/x.ts` milik `apps/web/admin`. Pencocokan per segmen path, jadi `apps/webhooks/x.ts` bukan milik `apps/web`.
- File yang tidak berada di folder project mana pun adalah file bersama, misalnya lockfile, `README.md` di root, `turbo.json`, atau `packages/ui`.
- Project ber-`auto_deploy` di-deploy bila ada file yang berubah di foldernya sendiri atau ada file bersama yang berubah.
- Project tanpa `root_directory` (null, kosong, atau `.`) membangun seluruh repository: selalu di-deploy, dan tidak memiliki folder, jadi tidak membuat file lain berhenti menjadi file bersama.

Kalau ragu, push di-deploy seperti sebelumnya (fail-open). Itu berlaku untuk seluruh push bila `forced` atau `created` bernilai `true`, `commits` tidak ada atau kosong, jumlah `commits` mencapai 2048 (GitHub menulis bahwa array itu memuat paling banyak 2048 commit), satu commit mencapai 3000 file di `added`, `removed`, dan `modified` (batas file per commit yang ditulis GitHub), ada commit tanpa salah satu daftar file itu, isinya bukan daftar string, atau tidak ada file yang berubah sama sekali (commit kosong yang sering dipakai untuk memicu deploy). Push juga di-deploy untuk satu project bila project itu belum pernah punya deployment `succeeded`, deployment terbarunya `failed`, `cancelled`, berasal dari branch lain, atau menjalankan commit yang dipilih, bukan head branch saat itu (`deployments.commit_pinned`: rollback, [deploy commit tertentu](#deploy-commit-tertentu), dan redeploy rotasi password atau secret key yang mempertahankan commit salah satunya; rollback dari sebelum kolom itu dikenali dari `trigger` `rollback`), karena deployment seperti itu bisa tertinggal dari branch, atau ada push yang dilewati karena batas (`project.auto_deploy_skipped`) atau ditahan jeda auto-deploy (`reason` `auto_deploy_paused`) sejak deployment terbarunya, karena versi yang berjalan mungkin belum memuat perubahan sebelumnya. Deploy manual, redeploy, dan trigger lain tidak terpengaruh.

Push yang dilewati karena aturan ini dicatat sebagai audit event `project.push_skipped` (actor `github_app`, subjek project) di transaksi yang sama dengan catatan delivery, jadi pengiriman ulang dengan `X-GitHub-Delivery` yang sama tidak mencatatnya dua kali. Catatan itu bukan deployment: tidak memakai nomor urut, tidak dihitung dalam batas build per jam atau batas deployment aktif, tidak masuk metrik, tidak mengubah deployment terbaru project, dan tidak mengirim notifikasi atau email. Webhook tetap `200`.

`GET /api/v1/app/projects/{project}/skipped-pushes` menampilkan catatan itu, terbaru dulu, dengan hak yang sama seperti melihat project: owner, member, dan viewer workspace, serta admin. Selain itu `403`, dan tanpa sesi `401`. Pagination standar (`data`, `links`, `meta`).

| Query | Nilai | Keterangan |
| --- | --- | --- |
| `page` | integer ≥ 1 | Opsional, default 1. Nomor yang tidak masuk akal besarnya `422` pada `page`. |
| `per_page` | integer 1 sampai 100 | Opsional, default 20. Di luar itu `422` pada `per_page`. |
| `since` | tanggal-waktu ISO 8601 | Opsional. Hanya push yang dilewati pada atau setelah waktu ini. Nilai yang bukan tanggal `422` pada `since`. |

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `delivery_id` | string (UUID), selalu ada | `X-GitHub-Delivery` push yang dilewati. Unik per project. |
| `reason` | string enum, selalu ada | `no_changes_in_root_directory`: semua file yang berubah ada di folder project lain. `auto_deploy_paused`: push itu akan men-deploy project, tetapi auto-deploy dijeda setelah rollback, jadi push ditahan (lihat [Rollback dan jeda auto-deploy](#rollback-dan-jeda-auto-deploy)). Nilai baru bisa ditambahkan; tampilkan yang tidak dikenal sebagai push yang dilewati. |
| `commit_sha` | string, 40 karakter heksadesimal, selalu ada | Commit `after` dari push. |
| `commit_message` | string atau `null` | Baris pertama pesan `head_commit`, paling panjang 500 karakter, sama seperti `commit_message` deployment. `null` bila tidak ada. |
| `branch` | string, selalu ada | Branch push. |
| `root_directory` | string, selalu ada | `root_directory` project saat push datang, sudah dinormalkan. Tidak pernah kosong untuk `no_changes_in_root_directory`; `""` untuk `auto_deploy_paused` pada project tanpa root directory. |
| `changed_path_count` | integer ≥ 0, selalu ada | Jumlah file berbeda yang berubah di push itu. Paling sedikit 1 untuk `no_changes_in_root_directory`. Untuk `auto_deploy_paused` bernilai 0 bila payload mungkin tidak memuat semua file (force push, branch baru, commit kosong, dan kasus fail-open lain di atas). |
| `example_paths` | array string, 0 sampai 5 item | Contoh file yang berubah, urut abjad. Untuk `no_changes_in_root_directory` semuanya milik project lain dan selalu ada paling sedikit satu; untuk `auto_deploy_paused` bisa `[]` dengan alasan yang sama seperti `changed_path_count`. |
| `after_deployment_id` | string (UUID), selalu ada | Deployment terbaru project (urutan `sequence`) saat push datang. Console menaruh catatan ini tepat di atas deployment itu di riwayat. |
| `created_at` | string tanggal-waktu ISO 8601, selalu ada | Kapan push dilewati. |

Console memanggilnya dengan `since` berisi `created_at` deployment tertua di halaman riwayat yang sedang tampil, lalu mengelompokkan hasilnya per `after_deployment_id`.

## Project Preview

`ProjectResource` dan `CreateProjectResource` menyertakan `preview_status` (`pending` | `succeeded` | `failed` | `unavailable`), `inspection` (hanya saat `succeeded`: `repository_url`, `commit_sha`, `dockerfile_found`, `env_example_found`, `compose_found`, `manifests`, `package_manager`, `inspected_at`, `env_example`, `database_hint`; dua yang terakhir dijelaskan di "Inspeksi"), dan `inspection_error_code`. Preview diminta otomatis saat project dibuat dan tidak pernah menggagalkan pembuatan; `unavailable` dengan kode `branch_not_found`, `repository_access_denied`, atau `github_unavailable` berarti tidak ada command inspeksi yang dibuat. Inspeksi ulang tersedia lewat `POST /api/v1/app/projects/{project}/inspection`; lihat "Inspeksi".

## Deployment Representation

`DeploymentResource` menyertakan `agent_node_id` (node target yang dipin control plane), `applied_resources` (resource yang benar-benar diterapkan agent, `null` sampai command selesai), serta `finalization_deferred` dan `finalization_deferred_reason` (`grace_elapsed` atau `runtime_error`) bila agent men-commit route tetapi tidak sempat merapikan workload lama; control plane lalu mengirim `StopProject` untuk workload tersebut. `image_reference` diisi dari metadata event `deployment.runtime.ready`, event yang tidak lagi mengubah `status`.

`DeploymentResource` juga menyertakan `is_active` (boolean): `true` hanya untuk deployment yang sedang melayani project, yaitu `projects.active_deployment_id`. Klaim seperti "perubahan sudah live" harus memakai `is_active` bersama `runtime_status` project, bukan `status = succeeded`, karena deployment yang sudah tergantikan atau dihentikan tetap `succeeded`.

`failure` bernilai `null` selama `failure_code` kosong. Bila terisi:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `code` | string | Error code asli dari agent atau control plane. |
| `category` | enum | `checkout`, `build`, `release`, `start`, `health`, `route`, `timeout`, `resource`, `node`, `scheduling`, `unknown`. Nilainya stabil; kategori baru bisa ditambahkan, jadi tampilkan nilai yang tidak dikenal sebagai kegagalan umum. |
| `summary` | string | Apa yang terjadi, dalam bahasa Indonesia. |
| `recovery_hint` | string | Apa yang bisa dilakukan pengguna. |
| `user_fixable` | boolean | `true` bila perbaikannya ada di repository atau akses GitHub milik pengguna; `false` bila gangguan ada di sisi Sakala dan cukup deploy ulang. |
| `detail` | string atau `null` | Pesan agent yang sudah diredaksi, paling panjang 500 karakter. `null` bila deployment ditutup control plane atau gagal sebelum field ini ada. |
| `stage` | enum atau `null` | Tahap saat gagal: `queued`, `cloning`, `analyzing`, `building`, `deploying`, `routing`, `health_checking`. `queued` berarti gagal sebelum tahap pertama dilaporkan. `null` hanya untuk deployment yang gagal sebelum field ini ada. |

`detail` dan `stage` disimpan pada `deployments`, jadi tetap terbaca setelah event dan log dipangkas oleh retensi 7 hari. Kategori `release` mencakup `release_command_failed` dan `release_command_timeout` (lihat [Perintah Rilis](#perintah-rilis)). Kategori `start` mencakup `runtime_app_host_blocked`: aplikasi menjawab, tetapi framework-nya menolak domain project (server preview atau dev Vite menjawab 403, halaman debug Django menjawab 400), jadi setiap pengunjung akan ditolak. Kode ini `user_fixable: true`, versi sebelumnya tetap melayani, dan `detail` memuat domain, framework, dan perbaikan dari agent. `recovery_hint` menyebut `preview.allowedHosts` (atau `server.allowedHosts`) dengan `.` diikuti `SAKALA_PROJECT_DEFAULT_DOMAIN`, mengosongkan Start command supaya hasil build disajikan sebagai situs statis (di monorepo dengan Root directory folder package), dan `ALLOWED_HOSTS` untuk Django. Kategori `node` mencakup runtime node yang tidak siap dan deployment yang dibatalkan (`runtime_cancelled`), `timeout` mencakup `command_lease_expired` (node tidak menyelesaikan command sebelum lease habis), dan `scheduling` mencakup `command_expired` (command tidak diambil node sebelum batas ketersediaan) dan `inspection_timeout` (inspeksi yang ditunggu deployment belum selesai, lihat [Deployment yang menunggu inspeksi](#deployment-yang-menunggu-inspeksi)). `inspection_failed` masuk kategori `checkout`.

### Pemicu deployment

`DeploymentResource` menyertakan `triggered_by` (object, selalu ada) supaya riwayat bisa menampilkan siapa yang memicu deployment:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `kind` | string enum, selalu ada | `user` untuk `trigger` `manual`, `redeploy`, dan `rollback`; `github_push` untuk `webhook`; `system` untuk `system`, `database_password_rotated`, `database_ready`, `bucket_key_rotated`, dan `valkey_password_rotated`. |
| `name` | string atau `null` | `user`: nama anggota yang meminta, nama saat ini (bukan saat deploy); `null` setelah akunnya dihapus. `github_push`: nama GitHub yang push (`pusher.name`, lalu `sender.login`), paling panjang 255 karakter; `null` untuk deployment dari sebelum nama ini dicatat. `system`: selalu `null`. Teks dari GitHub, tampilkan sebagai teks. |
| `user_id` | integer atau `null` | ID user anggota itu, hanya untuk `user`; `null` setelah akunnya dihapus. Selalu `null` untuk `github_push` (anggota yang menjadi sandaran push tidak pernah tampil) dan `system`. |

`trigger` sendiri tidak berubah dan mendapat nilai baru `rollback`.

### Rollback dan jeda auto-deploy

`POST /api/v1/app/projects/{project}/deployments/{deployment}/rollback` mengembalikan project ke deployment sebelumnya yang berhasil. Tanpa body. Otorisasinya sama dengan deploy (`ProjectPolicy::deploy`: owner, admin, dan member workspace, serta admin Sakala); viewer dan pengguna lain `403` tanpa `code`, anggota project yang ditangguhkan `409 PROJECT_SUSPENDED`, dan pengguna yang belum menyetujui dokumen terbaru `403 LEGAL_ACCEPTANCE_REQUIRED`. Deployment milik project lain dijawab `404` (scoped binding).

Jawabannya `201` dengan `DeploymentResource` deployment baru (`trigger` `rollback`). Deployment itu memakai:

- `branch`, `commit_sha`, dan `commit_message` deployment tujuan;
- pengaturan yang tercatat di deployment tujuan: `root_directory`, `build_command`, `start_command`, dan `release_command` dari payload `DeployProject`-nya, serta `container_port`-nya;
- yang lain dari project saat ini: environment variable, variabel koneksi database terpasang, resource, `replicas`, dan domain.

Image: bila node yang dipilih adalah node deployment tujuan dan punya capability `image-reuse`, deployment memakai ulang image yang dibuat deployment tujuan (`build.mode` `reused`, `build.image_source_deployment_id` = deployment yang mem-build image itu) dan tidak mem-build apa pun. Selain itu, atau bila deployment tujuan dari sebelum image reuse (tanpa build fingerprint), commit itu di-build ulang. Bila node ternyata sudah tidak punya image-nya, agent mem-build dan `build.fallback_reason` terisi seperti redeploy tanpa build biasa (lihat [Redeploy tanpa build](#redeploy-tanpa-build)). Hanya rollback yang mem-build yang dihitung dalam batas build per jam. Fingerprint konfigurasi deployment rollback adalah milik project saat ini, jadi `redeploy_required` tidak langsung menyala setelah rollback walaupun pengaturan yang berjalan adalah pengaturan lama. Redeploy setelah rotasi password database untuk project yang sedang menjalankan rollback memakai pengaturan tercatat yang sama, supaya tetap memakai image yang live. Deploy manual atau push berikutnya kembali memakai pengaturan project.

`Idempotency-Key` opsional dengan aturan yang sama seperti deploy: key yang sama dari user yang sama untuk tujuan yang sama mengembalikan deployment yang sama (`201`); key yang sama untuk tujuan lain, atau untuk deploy biasa, dijawab `409` tanpa `code`. Semua error `POST .../deployments` juga berlaku, ditambah `409 DEPLOYMENT_NOT_ROLLBACK_TARGET` dengan `reason` (lihat [Error Bisnis](#error-bisnis)). Syaratnya diperiksa di bawah lock project, bersama deployment aktif dan branch saat itu.

Setelah rollback, push berikutnya tidak boleh langsung menimpanya. Karena itu:

- bila `auto_deploy` project `true`, rollback mengubahnya menjadi `false` dan menjeda auto-deploy (`auto_deploy_pause` terisi, dengan rollback ini sebagai penyebab);
- bila sudah dijeda, jedanya pindah ke rollback yang baru; `paused_at` tetap waktu jeda dimulai, jadi `held_push_count` tetap menghitung semua push yang tertahan;
- bila `auto_deploy` memang sudah `false` dan tidak dijeda, tidak ada yang berubah.

Rollback dicatat sebagai audit event `deployment.rollback_requested` (actor user, subjek deployment baru) dengan `project_id`, `target_deployment_id`, `target_sequence`, `build_mode`, dan `auto_deploy_paused` (apakah rollback ini menjeda atau memindahkan jeda).

`DeploymentResource` menyertakan:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `rollback` | object atau `null` | Hanya untuk `trigger` `rollback`: `target_deployment_id` (UUID atau `null`) dan `target_sequence` (integer atau `null`) deployment tujuannya. Keduanya `null` bila deployment itu sudah dihapus. `null` untuk trigger lain. |
| `rollback_target` | object atau `null` | Tidak `null` bila project bisa dikembalikan ke deployment ini sekarang: `succeeded`, bukan deployment aktif project, punya `commit_sha`, `branch`-nya sama dengan branch project, dan project tidak `suspended`. Berisi `image_expected` (boolean). |
| `rollback_target.image_expected` | boolean | `true` bila node diperkirakan masih menyimpan image deployment ini, jadi rollback tidak mem-build: image-nya adalah image deployment aktif atau image `previous` (deployment yang mem-build-nya sama dengan milik deployment aktif atau `previous_active_deployment_id` project), deployment ini berjalan di node deployment aktif, node itu punya capability `image-rollback` dan `image-reuse`, dan deployment ini punya build fingerprint. Ini perkiraan: bila image ternyata hilang, agent mem-build dan `build.fallback_reason` menjelaskannya. |

`rollback_target` tidak memeriksa apakah pengaturan tercatat masih ada (`settings_unavailable`); itu hanya terjadi pada baris yang tidak pernah dibuat lewat jalur deploy normal, karena command disimpan sampai project di-purge. Daftar deployment memuat semua yang dibutuhkan kolom-kolom ini dengan eager loading, tanpa query per baris.

`projects.previous_active_deployment_id` adalah cermin control plane untuk image `previous` di node (capability `image-rollback`, lihat [Agent API](AGENT_API.md)): saat `active_deployment_id` berpindah dari deployment A ke D dan deployment yang mem-build image D berbeda dari milik A, nilainya menjadi A. Aktivasi pertama, aktivasi ulang deployment yang sama, dan redeploy yang memakai ulang image yang live tidak mengubahnya. Setelah rollback dari v5 ke v3, `previous` adalah v5, jadi maju lagi ke v5 juga tanpa build.

`ProjectResource` menyertakan `auto_deploy_pause`:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `auto_deploy_pause` | object atau `null` | Tidak `null` hanya selama auto-deploy dijeda setelah rollback. Selama itu `auto_deploy` `false`. |
| `auto_deploy_pause.paused_at` | string ISO 8601 | Kapan jeda dimulai. |
| `auto_deploy_pause.reason` | string enum | Saat ini hanya `rollback`. |
| `auto_deploy_pause.deployment_id` | UUID atau `null` | Deployment rollback yang menjeda (yang terbaru bila jedanya pindah). `null` bila deployment itu sudah dihapus. |
| `auto_deploy_pause.deployment_sequence` | integer atau `null` | `sequence` deployment itu, dengan aturan `null` yang sama. |
| `auto_deploy_pause.held_push_count` | integer ≥ 0 | Push yang dicatat dengan `reason` `auto_deploy_paused` sejak `paused_at`. Push itu bisa dibaca di `GET .../skipped-pushes`. |

Jeda berakhir lewat `PATCH /api/v1/app/projects/{project}` dengan `auto_deploy` (hak `update`: owner, member, admin): `true` menyalakan lagi auto-deploy, `false` membiarkannya mati tanpa jeda. Field lain tidak pernah menyentuh jeda, dan menyalakan lagi tidak men-deploy apa pun; push berikutnya yang men-deploy (dengan aturan monorepo di atas: selama deployment terbaru masih menjalankan commit yang dipilih (rollback atau deploy commit tertentu), atau ada push yang tertahan sejak deployment terbaru, push di-deploy walaupun hanya mengubah folder project lain). Deploy manual selama jeda tetap boleh dan men-deploy head branch, atau commit yang dipilih (lihat [Deploy commit tertentu](#deploy-commit-tertentu)); jedanya tetap.

### Deploy commit tertentu

`POST /api/v1/app/projects/{project}/deployments` menerima `commit_sha` (opsional) untuk men-deploy commit itu, bukan head branch. Otorisasi, `branch` (tetap wajib dan harus branch project), batas, `Idempotency-Key`, dan `force_build` sama dengan deploy biasa; `trigger` tetap `manual` dan `triggered_by` menyebut anggota yang meminta.

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `commit_sha` | string atau `null`, opsional | SHA Git, 7 sampai 40 karakter heksadesimal (`CommitReference::PATTERN`); huruf besar dan spasi di ujung dinormalkan. `null` atau tidak dikirim berarti head branch, seperti sebelumnya. Response `commit_sha` selalu SHA lengkap 40 karakter huruf kecil, satu-satunya bentuk yang di-fetch agent. |

Sebelum deployment dibuat, API membaca head branch seperti deploy biasa (lihat [Branch project](#branch-project)), lalu bertanya ke GitHub `GET /repos/{owner}/{repo}/compare/{sha_head}...{commit_sha}` (alur publik lewat `GithubPublicReader`, project GitHub App dengan token installation). `commit_sha` lengkap yang sama dengan head tidak perlu dibandingkan. Commit diterima hanya bila `status` `identical` (head branch) atau `behind` (leluhur head), jadi commit yang ada di repository tetapi tidak pernah masuk branch, misalnya commit pull request dari fork yang tetap bisa di-fetch dengan SHA, ditolak. SHA lengkap dan subjek pesan commit diambil dari `merge_base_commit`.

| Kondisi | Jawaban |
| --- | --- |
| Format salah (bukan string, kurang dari 7 atau lebih dari 40 karakter, bukan heksadesimal) | `422` pada `commit_sha`, sebelum GitHub ditanya. |
| Branch project bukan nama branch Git yang sah (`GitBranchName`, hanya mungkin untuk branch yang disimpan sebelum aturan itu) | `422` pada `branch`, sebelum GitHub ditanya. |
| Branch project tidak ada, akses repository dicabut, atau GitHub gagal saat head dibaca | Sama dengan deploy biasa, lihat [Branch project](#branch-project). |
| GitHub menjawab perbandingan dengan `404` atau `422` (commit tidak dikenal) | `422` pada `commit_sha`: "Commit ... tidak ditemukan di repository." |
| `status` `ahead` atau `diverged` | `422` pada `commit_sha`: "Commit ... bukan bagian dari branch ...". |
| GitHub gagal | `503 GITHUB_UNAVAILABLE`. |
| GitHub membatasi | Di alur publik, jawaban tersimpan `GithubPublicReader` (sampai 24 jam) dipakai bila ada; alur GitHub App tidak punya cache. Tanpa jawaban tersimpan, commit diterima hanya bila sama dengan, atau singkatan unik dari, commit yang pernah di-deploy project ini dari branch yang sama (pesannya diambil dari deployment itu). Selain itu `503 GITHUB_RATE_LIMITED`. |

Pemeriksaan ini terjadi saat deployment dibuat. Bila commit hilang dari branch setelahnya (force push), agent tetap mencoba mengambil SHA itu. GitHub masih bisa menyajikan objek yang tidak lagi terjangkau dari branch mana pun lewat SHA-nya, jadi fetch itu tidak pasti gagal. Risiko yang tercatat: selama GitHub membatasi, commit yang dulu pernah di-deploy project ini dari branch yang sama diterima tanpa bertanya, dan di alur publik jawaban compare yang tersimpan sampai 24 jam juga bisa dipakai, sehingga commit yang sudah di-force-push keluar dari branch masih bisa ter-deploy. Bila GitHub tidak lagi menyajikannya, deployment gagal di tahap `cloning` dengan kategori `checkout`.

Image dipakai ulang dengan aturan [Redeploy tanpa build](#redeploy-tanpa-build): commit yang sedang live memakai image deployment aktif, dan commit deployment `previous` (lihat `previous_active_deployment_id` di atas) memakai image yang disimpan node sebagai `previous`, keduanya hanya bila build fingerprint dengan pengaturan project sekarang sama. Commit lain di-build dan diperiksa terhadap batas build per jam seperti biasa. Berbeda dengan rollback, deployment ini memakai pengaturan project sekarang (bukan pengaturan tercatat), dan **tidak mengubah auto-deploy**: bila auto-deploy menyala, push berikutnya men-deploy head branch seperti biasa; bila sedang dijeda setelah rollback, jedanya tetap.

`Idempotency-Key` yang sama dengan `commit_sha` yang tidak cocok dengan commit deployment yang sudah ada (perbandingan awalan, jadi SHA lengkap dan singkatannya dianggap sama) dijawab `409`. Tanpa `commit_sha`, key yang sama tetap mengembalikan deployment yang ada.

Setiap deployment dengan `commit_sha` dicatat sebagai audit event `deployment.commit_requested` (actor user, subjek deployment baru) dengan `project_id`, `branch`, `commit_sha` (lengkap), dan `build_mode`. Deploy head branch tidak diaudit, sama seperti sebelumnya.

### Redeploy tanpa build

Deployment yang hanya mengubah konfigurasi runtime tidak perlu mem-build ulang image. `POST /api/v1/app/projects/{project}/deployments` menerima `force_build` (boolean, opsional, default `false`; nilai selain boolean dijawab `422` pada `force_build`, otorisasinya sama dengan deploy biasa sehingga viewer tetap `403`). `true` selalu mem-build. Itu bukan "hapus cache build": setiap build agent memang sudah tanpa layer cache (`docker buildx build --no-cache --pull`, demi isolasi antar project), dan yang tetap dipakai antar build satu project hanya cache mount milik project itu (`cache-key` Railpack dan `BUILDKIT_CACHE_MOUNT_NS` Dockerfile, misalnya cache npm atau pip). `force_build` tidak mengosongkan cache mount itu. Tanpa itu, deployment baru memakai ulang image deployment aktif project bila **semua** syarat ini terpenuhi (`PlanDeploymentBuildAction`, satu-satunya tempat keputusan ini dibuat, di bawah row lock project):

1. `force_build` tidak `true`;
2. project punya deployment aktif (`active_deployment_id`), apa pun status runtime-nya: melayani, tidur, atau crash, image-nya masih ada di node. Bila commit deployment aktif berbeda dari commit deployment baru tetapi commit deployment `previous` (`previous_active_deployment_id`) sama, dan node yang dipilih punya capability `image-rollback` (yang menyimpan image itu), deployment `previous` yang menjadi kandidat untuk syarat 3 sampai 6. Ini yang membuat [Deploy commit tertentu](#deploy-commit-tertentu) ke versi sebelumnya tanpa build;
3. `commit_sha` kandidat sama dengan commit deployment baru;
4. build fingerprint kandidat ada dan sama dengan yang baru (lihat di bawah), dan tidak ada variabel build-time yang ditulis lewat token API sejak image kandidat dibuat, apa pun nilainya; untuk variabel yang pernah ditulis token, tulisan dari Console juga dihitung (lihat [Authentication](AUTHENTICATION.md#token-api));
5. deployment baru dipin ke node kandidat, dan node itu mengiklankan capability `image-reuse`;
6. deployment yang mem-build image itu diketahui: kandidat sendiri, atau sumbernya bila kandidat juga memakai ulang image, sehingga rantai pakai ulang selalu menunjuk deployment yang mem-build.

Selain itu deployment di-build seperti biasa. Jadi deploy ulang setelah rotasi password database (`database_password_rotated`), setelah memasang atau melepas database, setelah mengubah variabel runtime server biasa, dan tombol Redeploy selagi head branch masih commit yang live, memakai ulang image. Commit baru, perubahan yang memengaruhi build, atau `force_build: true` mem-build. Pemanggil lain (deploy ulang setelah rotasi, webhook `push`) tidak mengirim `force_build` dan ikut keputusan otomatis ini.

Yang memengaruhi build, dan masuk build fingerprint (`deployments.build_fingerprint`, HMAC-SHA256 dengan `APP_KEY` seperti fingerprint konfigurasi): `root_directory`, `build_command`, `start_command` (Railpack menanamnya di image; string kosong sama dengan tidak diisi), dan variabel build-time project beserta nilainya. Variabel mana yang build-time bergantung pada stack project, lihat [Variabel yang memengaruhi build](#variabel-yang-memengaruhi-build). Menambah, mengubah, atau menghapus variabel build-time membuat deployment berikutnya mem-build. Project yang menanam variabel lain ke image saat build memakai "Build ulang dari awal" (`force_build: true`). `builder` di payload selalu `auto`, dan tidak ada setelan path Dockerfile, jadi keduanya tidak ikut. Deployment dari sebelum image reuse (v0.9.0) tidak punya build fingerprint, sehingga redeploy konfigurasi pertama setelah upgrade ke versi itu mem-build sekali.

#### Variabel yang memengaruhi build

Satu kelas memutuskan ini, `VariableBuildPolicy`, dari data yang sudah disimpan API. Ada lima aturan:

1. **Situs statis** (`static_site`): disajikan sebagai file tanpa proses server, jadi semua variabel dibaca saat build. Perubahan variabel project apa pun mem-build.
2. **Framework prerender** (`prerender_framework`): framework yang bisa membuat halaman saat build, misalnya Astro `import.meta.env.X`, Next.js `getStaticProps`, Nuxt generate, SvelteKit `$env/static/*`, atau Gatsby. Perubahan variabel project apa pun mem-build.
3. **Server biasa**: variabel dibaca saat runtime dan image dipakai ulang, kecuali variabel yang key-nya diawali `NEXT_PUBLIC_`, `NUXT_PUBLIC_`, `VITE_`, `REACT_APP_`, `VUE_APP_`, `GATSBY_`, `EXPO_PUBLIC_`, `PUBLIC_` (SvelteKit, Astro), atau `RAILPACK_`, atau tepat `NODE_ENV` (`BuildTimeVariable`, peka huruf besar-kecil). Framework menanam awalan itu ke hasil build, `RAILPACK_` mengatur builder, dan `NODE_ENV` mengubah cara project JavaScript di-build.
4. **Variabel koneksi database** yang disuntikkan Sakala dari database terkelola yang terpasang (`DATABASE_URL`, `DB_*`; termasuk memasang, melepas, dan rotasi password) tidak pernah memengaruhi build, untuk stack apa pun. Build memang tidak bisa menjangkau database: `pg_hba` host database hanya menerima jaringan runtime, bukan jaringan build, jadi variabel itu runtime-only sejak awal. Variabel project yang di-set user sendiri dengan nama yang sama tetap variabel project dan mengikuti aturan 1 sampai 3 atau 5.
5. **Stack tidak dikenal** (`unknown_stack`): tanpa inspeksi yang bisa dipakai, atau stack yang tidak bisa diklasifikasikan, semua variabel dianggap build-time. Kalau ragu, build.

Klasifikasi hanya membaca `projects.inspection`, dan hanya bila inspeksi itu bisa dipakai menurut aturan yang sama dengan `stack` (status `succeeded` dan `root_directory`-nya sama dengan milik project); selain itu `unknown_stack`. Sinyalnya ada dua. Pertama, `inspection.frameworks`: framework yang ditemukan agent di `dependencies` dan `devDependencies` `package.json` direktori yang diinspeksi (lihat [Agent API](AGENT_API.md#inspectproject)), disaring ulang ke enum `DetectedFramework` (`next`, `nuxt`, `astro`, `sveltekit`, `gatsby`, `remix`, `react-router`, `tanstack-start`, `eleventy`, `docusaurus`, `vitepress`); nilai lain dibuang. Kedua, Railpack v0.23.0, versi yang di-pin agent: `railpack.detectedProviders[0]` (provider), serta `railpack.metadata.nodeRuntime`, `nodeSPAFramework`, dan `nodeIsSPA` (string `"true"`/`"false"`; boolean juga diterima), dibaca dengan sanitasi dan huruf kecil yang sama dengan `stack`. Urutan evaluasinya:

| Urutan | Kondisi | Hasil |
| --- | --- | --- |
| a | `inspection.dockerfile_found` `true` (builder `dockerfile`) | Server biasa (aturan 3). Sakala tidak pernah mengirim variabel sebagai build arg; Dockerfile hanya melihat variabel lewat `RUN --mount=type=secret,id=NAME` yang eksplisit. Awalan build-time tetap berlaku. |
| b | `start_command` project kosong, dan salah satu dari: `nodeIsSPA` true; provider `staticfile`; `nodeRuntime` `static`; `inspection.workspace.static_output_directory` terisi (agent menyajikan paket Vite di workspace JavaScript sebagai file) | `static_site`. `start_command` yang terisi mematikan baris ini, karena Railpack tidak menyajikan SPA lewat Caddy bila start command di-set; evaluasi lanjut ke c. |
| b2 | `inspection.frameworks` memuat minimal satu nilai `DetectedFramework` | `prerender_framework`, apa pun provider dan `nodeRuntime`-nya. Baris ini menangkap framework yang dilaporkan Railpack sebagai `node` biasa: Gatsby, Astro mode server, Eleventy, Docusaurus, VitePress, dan SvelteKit tanpa config Vite. `[]` (agent tidak menemukan framework) atau field yang tidak ada (agent sebelum field ini) lanjut ke c. |
| c | Provider `node`, dan `nodeRuntime` atau `nodeSPAFramework` salah satu dari `next`, `nuxt`, `remix`, `react-router`, `tanstack-start`, `astro`, `vite` | `prerender_framework`. `vite` tanpa SPA mencakup SvelteKit, yang dilaporkan Railpack sebagai vite, dan `vite preview`. |
| d | Provider `node` dengan `nodeRuntime` `node`, `bun`, atau tanpa `nodeRuntime`; atau provider `php`, `golang`, `java`, `rust`, `ruby`, `elixir`, `python`, `deno`, `dotnet`, `gleam`, `cpp` | Server biasa (aturan 3). |
| e | Selain itu: provider `shell`, provider tidak dikenal, atau tanpa provider | `unknown_stack`. |

Celah yang tersisa hanya untuk inspeksi oleh agent sebelum `frameworks`: tanpa field itu, Gatsby dan Astro mode server terlihat seperti `node` biasa dan masuk aturan 3. Inspeksi ulang dengan agent yang mengirim `frameworks` menutupnya; sampai saat itu, "Build ulang dari awal" tetap jalan keluarnya. `variable_changes` dan `stack` tidak berubah bentuk: `stack.framework` tetap hanya dari Railpack, jadi untuk project seperti itu Console menyebut "framework aplikasi ini".

Build fingerprint mengikuti keputusan ini. Untuk situs statis, framework prerender, dan stack tidak dikenal, fingerprint meng-hash semua variabel project (key dan nilai plaintext, urut menurut key) dengan penanda scope tersendiri. Untuk server biasa, input fingerprint persis sama dengan v0.9.0, jadi deployment server biasa yang sedang live tetap cocok dan tidak di-build tanpa perlu setelah upgrade. Fingerprint situs statis, framework prerender, dan stack tidak dikenal berubah sekali, sehingga redeploy pertama mereka setelah upgrade ke rilis ini mem-build sekali (sengaja, demi aman). Hal yang sama terjadi bila inspeksi ulang memindahkan project ke kelas lain. Variabel koneksi database tidak pernah masuk fingerprint (aturan 4).

Deployment yang dibuat sebelum stack-nya diketahui (inspeksi masih `pending`, atau masih menggambarkan root directory lain, misalnya Redeploy langsung setelah mengganti root directory) menyimpan fingerprint stack tidak dikenal. Begitu inspeksi itu sukses, deployment dari commit yang diinspeksi yang fingerprint-nya persis fingerprint stack tidak dikenal atas setelan dan variabel project saat itu mendapat fingerprint hasil klasifikasi (`ClassifyFallbackBuildFingerprintsAction`, di bawah row lock project yang sama dengan pembuatan deployment). Untuk server biasa, redeploy berikutnya yang hanya mengubah variabel runtime memakai ulang image-nya, termasuk lewat rollback ke deployment itu. Situs statis, framework prerender, dan stack yang tetap tidak dikenal tidak berubah, jadi perubahan variabel tetap mem-build. Deployment dari commit lain, atau yang variabelnya sudah berubah sejak dibuat, tetap memakai fingerprint lamanya dan redeploy berikutnya mem-build.

`ProjectResource.variable_changes` selalu ada, supaya Console bisa memberi tahu sebelum user menyimpan perubahan variabel apakah redeploy berikutnya akan mem-build. Daftar project dan response pembuatan project tidak memuatnya.

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `requires_build` | boolean | `true` bila perubahan apa pun pada variabel project membuat deployment berikutnya mem-build (aturan 1, 2, 5). `false` untuk server biasa (aturan 3). |
| `reason` | enum `static_site`, `prerender_framework`, `unknown_stack`, atau `null` | Alasan `requires_build` bernilai `true`; `null` bila `false`. Enum OpenAPI `VariableBuildReason` juga memuat `build_time_prefix`, yang tidak pernah muncul di sini: itu alasan per variabel yang ditampilkan Console untuk server biasa. |
| `build_time_prefixes` | array string | Awalan aturan 3, sama dan seurutan dengan `BuildTimeVariable::PREFIXES`. Dicocokkan peka huruf besar-kecil di awal key. |
| `build_time_keys` | array string | Key aturan 3 yang build-time secara utuh, saat ini `["NODE_ENV"]`. |

Untuk server biasa, Console menentukan sendiri apakah satu key build-time dari dua daftar itu, lalu menampilkan alasan `build_time_prefix`. Variabel koneksi database tidak pernah didaftarkan; Console menganggapnya runtime-only.

```json
"variable_changes": {
  "requires_build": true,
  "reason": "static_site",
  "build_time_prefixes": ["NEXT_PUBLIC_", "NUXT_PUBLIC_", "VITE_", "REACT_APP_", "VUE_APP_", "GATSBY_", "EXPO_PUBLIC_", "PUBLIC_", "RAILPACK_"],
  "build_time_keys": ["NODE_ENV"]
}
```

Deployment yang memakai ulang image tetap menjalankan `release_command` (memasang database baru berarti migrasinya harus berjalan di database itu), health check, semua replika, dan pergantian tanpa downtime seperti biasa, dan tetap tunduk pada batas deployment berjalan dan container berjalan. Agent melewati checkout, analisis, dan build, jadi `status` melompat dari `queued` ke `deploying`, dan timeline memuat event `deployment.image.reused`.

Bila image itu ternyata tidak ada lagi di node (dipangkas, node lain, atau tidak pernah ada), labelnya tidak cocok, atau dibuat agent sebelum label metadata ada, agent mem-build seperti biasa dan melaporkan `deployment.image.reuse_skipped`. Itu bukan kegagalan: `build.mode` menjadi `built`, `build.fallback_reason` terisi, dan sumbernya tetap disebut. Tidak ada retensi image tambahan untuk fitur ini.

Batas build per jam hanya menghitung deployment yang mem-build: deployment yang direncanakan memakai ulang image tidak diperiksa terhadap batas itu dan tidak dihitung di jendelanya. Bila ia jatuh ke build, ia dihitung sejak saat itu, tetapi tidak diperiksa ulang. Pengiriman ulang dengan `Idempotency-Key` yang sama mengembalikan deployment yang sudah ada, apa pun nilai `force_build`-nya.

`DeploymentResource.build` selalu ada:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `mode` | enum `built` atau `reused` | `reused` untuk pakai ulang yang direncanakan atau sudah dikonfirmasi agent. `built` untuk deployment yang di-build, termasuk setelah fallback dan semua deployment dari sebelum rilis ini. |
| `image_source_deployment_id` | string UUID atau `null` | Deployment yang mem-build image yang diminta dipakai ulang, selalu deployment project yang sama. `null` bila pakai ulang tidak pernah direncanakan, atau bila deployment sumber sudah dihapus (foreign key `ON DELETE SET NULL`; hanya terjadi saat project dihapus permanen). Tetap terisi setelah fallback. |
| `image_source_sequence` | integer atau `null` | `sequence` deployment sumber itu, untuk ditampilkan sebagai `#N`. `null` bersamaan dengan `image_source_deployment_id`. |
| `fallback_reason` | enum atau `null` | Hanya terisi bila pakai ulang direncanakan dan agent mem-build: `image_missing` (image tidak ada di node), `image_not_owned` (label image menyebut project atau deployment lain), `image_metadata_missing` (image dibuat agent sebelum rilis ini), `invalid_reference` (referensi yang dikirim tidak valid), atau `image_unavailable` (alasan lain yang tidak dikenal API ini). |

Daftar deployment memuat sumbernya sekaligus (eager load), jadi `build` tidak menambah query per baris.

## Branch project

Setiap pembacaan head branch (inspeksi, deploy manual, deploy setelah database siap, deploy ulang setelah rotasi kredensial bila branch project berubah, dan head untuk [commit tertentu](#deploy-commit-tertentu)) memakai satu panggilan `GET /repos/{owner}/{repo}/branches/{branch}`. SHA dan pesan commit diambil dari jawaban yang sama, jadi commit yang di-deploy adalah head dari branch yang baru diperiksa.

Yang menentukan adalah keberadaan branch, bukan bentuk namanya. GitHub mengikuti rename branch dan mengabaikan awalan `refs/heads/` di endpoint ini, jadi API hanya menerima jawaban yang `name`-nya persis sama dengan branch project. Nama lama dari branch yang di-rename dijawab sebagai branch yang tidak ada.

| Kondisi | Deploy | `inspection_error_code` |
| --- | --- | --- |
| Tidak ada branch dengan nama itu | `422` pada `branch`: "Branch yang dipilih tidak ditemukan di repository. ..." | `branch_not_found` |
| Nama yang disimpan tidak sah untuk Git | `422` pada `branch`, sebelum GitHub ditanya | `branch_not_found` |
| GitHub App tidak lagi punya akses (`404` untuk branch dan untuk `GET /repos/{owner}/{repo}`) | `409` | `repository_access_denied` |
| GitHub gagal atau jawabannya tidak bisa dibaca | `503 GITHUB_UNAVAILABLE` | `github_unavailable` |
| GitHub membatasi | Lihat [Pembacaan GitHub Publik](#pembacaan-github-publik) | `github_rate_limited` |

Membuat project dan mengganti branch di pengaturan tidak menolak nama yang belum ada di GitHub: branch boleh di-push belakangan. Auto-deploy memakai branch dan SHA dari event push `refs/heads/*`, yang hanya dikirim untuk branch repository itu sendiri.

## Pembacaan GitHub Publik

Alur URL publik memakai satu kuota GitHub untuk semua user, jadi jawabannya disimpan di cache: repository 5 menit, daftar branch 2 menit, branch head 30 detik, dan 404 30 detik. Setelah itu API bertanya ulang dengan `ETag`. Membuat deployment selalu bertanya ulang, supaya deployment tepat setelah push mendapat commit itu.

Saat GitHub membatasi, API memakai jawaban terakhir (disimpan sampai 24 jam). Deployment yang tidak punya jawaban tersimpan memakai commit deployment terakhir di branch yang sama, dan `commit_sha` menunjukkan commit yang dijalankan. Bila itu pun tidak ada, API menjawab `503 GITHUB_RATE_LIMITED`. Inspeksi tidak pernah menggagalkan pembuatan project: `preview_status` menjadi `unavailable` dengan `inspection_error_code = github_rate_limited`.

`GITHUB_PUBLIC_API_TOKEN` menaikkan kuota. Token installation GitHub App sengaja tidak dipakai di sini, karena token itu juga bisa membaca repository private milik pemasang App, dan alur ini menerima URL dari user mana pun.

Bila GitHub menolak token itu sendiri, API mengulang permintaan yang sama sekali tanpa token dan memakai jawabannya. Penolakan itu berupa `401` (token dicabut atau kedaluwarsa) atau `403` yang bukan rate limit, misalnya organisasi melarang fine-grained token yang masa berlakunya lebih dari 366 hari, atau mewajibkan SAML SSO. `403` atau `429` karena rate limit (header `X-RateLimit-Remaining: 0`, `Retry-After`, atau pesan rate limit) tidak diulang tanpa token, karena kuota anonim lebih kecil; jawabannya tetap `GITHUB_RATE_LIMITED`. Penolakan token dicatat sebagai warning paling sering sekali per 5 menit untuk setiap pesan GitHub, tanpa token. Error lain dari GitHub dijawab `503 GITHUB_UNAVAILABLE`, bukan `500`.

## Log Deployment

`GET /api/v1/app/projects/{project}/deployments/{deployment}/logs` memakai cursor pagination dengan parameter berikut:

| Parameter | Nilai | Default | Keterangan |
| --- | --- | --- | --- |
| `per_page` | 1 sampai 200 | 6 | Baris per halaman. |
| `order` | `asc`, `desc` | `asc` | `desc` mulai dari baris terbaru, dan `next_cursor` berjalan ke baris yang lebih lama. Baca isi halaman terbalik untuk menampilkannya berurutan. |
| `cursor` | string | - | Dari `meta.next_cursor`. Pakai bersama `order` yang sama dengan halaman sebelumnya. Cursor lain dijawab `422` pada `cursor`, juga di daftar event, run jadwal, dan output run. |
| `process` | nama worker, `job`, atau `web` | - | Hanya baris satu proses (ADR-022). `web` berarti baris milik deployment sendiri yang tidak membawa proses: build, perintah rilis, dan web. Tanpa parameter ini semua baris dikirim, seperti sebelumnya. Nilai yang tidak sesuai pola nama proses dijawab `422`; nama yang sesuai pola tetapi tidak dipakai proyek ini menghasilkan daftar kosong. |
| `source` | `build` | - | `build` hanya mengirim log build: output build, perintah rilis, dan keterangan deployment. Output container yang berjalan (web maupun worker, `runtime` di `deployment_logs`) dan output run jadwal (`job`) tidak ikut. Tanpa parameter ini semua baris dikirim. Baris runtime dari sebelum 5 Desember 2026 belum ditandai, jadi masih ikut selama belum dihapus oleh retensi. |

Klien yang tidak mengirim `order` tetap menerima urutan lama. Endpoint ini memakai limiter `api` (`SAKALA_API_RATE_LIMIT`, default 240 request per menit per user), jadi `order=desc&per_page=200` menjangkau baris terakhir log gagal dalam satu request. Bila kena limit, response `429` membawa `Retry-After`, dan header itu terbaca lintas origin lewat `exposed_headers` di `config/cors.php`. Endpoint event tetap paling banyak 10 per halaman tanpa `order`.

Broadcast `deployment.log.created` membawa `sequence` untuk urutan semua event realtime deployment, dan `log_sequence` yang sama dengan `sequence` di endpoint ini. Pakai `log_sequence` untuk membuang baris yang sudah diambil.

Setiap baris, di endpoint maupun broadcast, membawa `process`: nama worker untuk output container worker, `job` untuk output run jadwal (yang disimpan di log deployment live), dan `null` untuk baris deployment sendiri.

## Log Runtime

Log runtime adalah output container yang sedang berjalan: baris yang dikirim follower log agent di bawah command `DeployProject`, dengan pesan berawalan `[runtime] ` dan `process` selain `job` (awalan itu kontrak wire, lihat [Agent API](AGENT_API.md)). Setiap baris log menyimpan `project_id` dan `runtime` sejak migrasi ini, baik fitur menyala maupun mati; baris lama tidak diisi ulang, jadi tidak pernah muncul di pencarian.

Fitur ini dikendalikan `SAKALA_RUNTIME_LOG_SEARCH_ENABLED` (default mati). Saat mati, endpoint di bawah menjawab `404`, budget dan retensi log persis seperti sebelumnya, dan `DeployProject` tidak membawa `log_bounds.runtime_max_bytes_per_day`. `pilot-limits.runtime_log_search` (`enabled`, `retention_days`, `daily_bytes`, `max_window_days`) selalu ada.

### Budget harian

Saat menyala, baris runtime dihitung terhadap budget project per hari UTC (`SAKALA_RUNTIME_LOG_DAILY_BYTES`, default 4 MB), bukan `reported_log_bytes` atau `process_log_bytes` command:

- Baris yang melewati budget diterima tetapi tidak disimpan. Response tetap `200` dengan `accepted_count` sama dengan jumlah item; `first_sequence` dan `last_sequence` diambil dari baris yang disimpan, atau dari `sequence` terakhir deployment itu bila tidak ada yang disimpan. Acknowledgement tidak mendapat field baru, dan baris runtime tidak pernah ditolak `422` karena budget.
- Begitu satu baris tidak muat, semua baris runtime project itu sampai akhir hari UTC (07.00 WIB) dibuang, dan sekali saja API menyimpan baris `system` runtime: "[sakala] Log runtime proyek ini mencapai batas 4 MB hari ini. Baris berikutnya tidak disimpan sampai 07.00 WIB."
- Log build, perintah rilis, dan job tetap memakai budget command dan `422`-nya.
- Pemakaian dicatat di `project_runtime_log_days` (lihat [Database](DATABASE.md)).

`DeployProject.log_bounds.runtime_max_bytes_per_day` membawa budget yang sama ke agent, supaya agent dengan capability `runtime-log-window` memberi follower-nya reporter sendiri tanpa batas seumur command. `RunJob` tidak membawanya.

### Pencarian

`GET /api/v1/app/projects/{project}/runtime-logs` (owner, member, dan viewer workspace, serta admin; selain itu `403`). Limiter `log-search`: `SAKALA_LOG_SEARCH_RATE_LIMIT` (default 30) per menit per user; lewat dari itu `429` dengan `Retry-After`.

| Query | Nilai | Default | Keterangan |
| --- | --- | --- | --- |
| `q` | string, di-trim, sampai 200 karakter | - | Substring tanpa membedakan huruf besar kecil. `%`, `_`, dan `\` dibaca apa adanya. Kosong sama dengan tidak dikirim: semua baris. |
| `since` | ISO 8601 | `until` dikurangi 24 jam | Dimajukan ke batas retensi (sekarang dikurangi `retention_days`) bila lebih tua. Nilai efektifnya kembali di `meta.window.since`. |
| `until` | ISO 8601, setelah `since` | sekarang | Rentang setelah `since` dimajukan paling lama `max_window_days` (7); lebih dari itu `422` pada `since`. |
| `process` | `web` atau nama worker | semua | `web` berarti baris tanpa `process`. Nilai yang tidak sesuai pola nama proses `422`. |
| `stream` | `stdout`, `stderr`, `system` | semua | |
| `deployment_id` | uuid | semua | Deployment project lain menghasilkan daftar kosong. |
| `include_probes` | boolean | `false` | Saat `false`, baris yang memuat `sakala-uptime` (User-Agent probe uptime) tidak ikut. |
| `per_page` | 1 sampai 200 | 100 | |
| `cursor` | string | - | Dari `meta.next_cursor`, dengan filter yang sama. Keyset pada `recorded_at desc, id desc`. |

Response:

```json
{
  "data": [
    {
      "id": 812345,
      "deployment_id": "0193a9c2-5d1e-7a40-9c11-2f6a8b3e4d51",
      "deployment_sequence": 12,
      "sequence": 4410,
      "stream": "stderr",
      "process": null,
      "message": "[runtime] Error: connect ECONNREFUSED 10.0.0.5:5432",
      "recorded_at": "2026-12-05T08:00:02.000000Z"
    }
  ],
  "meta": {
    "per_page": 100,
    "next_cursor": null,
    "window": { "since": "2026-12-04T08:10:00.000000Z", "until": "2026-12-05T08:10:00.000000Z" },
    "retention_days": 7,
    "today": { "day": "2026-12-05", "limit_bytes": 4194304, "used_bytes": 120394, "dropped_lines": 0 }
  }
}
```

Baris diurutkan dari yang terbaru. `deployment_sequence` adalah nomor deployment di riwayat project, dan `sequence` posisi baris di log deployment itu (untuk tautan `#L{sequence}`). `meta.today` menunjukkan budget hari UTC ini: `dropped_lines` adalah baris yang diterima tetapi dibuang. Angka ini perkiraan, karena retry batch yang barisnya dibuang menghitungnya lagi (baris yang dibuang tidak disimpan, jadi tidak dikenali sebagai duplikat).

Query berjalan di dalam transaksi dengan `SET LOCAL statement_timeout` (`SAKALA_LOG_SEARCH_TIMEOUT_MS`, default 5000) dan dibatasi project serta rentang waktu (index `deployment_logs_runtime_search_idx`). Bila timeout tercapai (SQLSTATE `57014`), API menjawab `422 LOG_SEARCH_TOO_BROAD` dengan `suggested_window_hours: 24`; error ini tidak dilaporkan sebagai kegagalan.

### Retensi log runtime

Saat menyala, baris runtime disimpan bergulir selama retensi log (`SAKALA_LOG_RETENTION_DAYS`, default 7 hari) dihitung dari `recorded_at`, juga untuk deployment yang masih live, dan aturan deployment terminal tidak lagi menghapusnya. Lihat [Pilot Log Retention Policy](LOG_RETENTION.md#31-log-runtime-saat-pencarian-log-runtime-menyala).

## Membatalkan Deployment

`POST /api/v1/app/projects/{project}/deployments/{deployment}/cancel` (owner atau member workspace, atau admin; tetap boleh saat project ditangguhkan, karena hanya menghentikan pekerjaan).

| Keadaan | Response | Hasil |
| --- | --- | --- |
| Belum ada node yang mengambil | `200` | Command `Cancelled`, deployment `cancelled`, kuota deployment aktif langsung kembali. |
| Node sedang mengerjakan | `202` | `cancel_requested_at` terisi, `status` belum berubah. Agent mengetahuinya dari poll berikutnya; lihat [Agent API](AGENT_API.md#pembatalan-command). |
| Sudah `cancelled` | `200` | Idempoten. |
| Sudah `succeeded` atau `failed` | `409` | `DEPLOYMENT_ALREADY_FINISHED` dengan `status`. |

Mengulang saat `202` tetap `202` dengan `cancel_requested_at` pertama. `202` bukan janji: agent yang sudah melewati cutover route boleh tetap menyelesaikan deployment menjadi `succeeded`, dan console harus mengikuti `status`. Bila node mati setelah diminta batal, deployment berakhir `cancelled` saat lease habis.

`queue_state` hanya terisi selama `status = queued`: `waiting_for_inspection` berarti deployment menunggu inspeksi project (lihat di bawah); `waiting_for_node` berarti belum ada node yang bisa mengambilnya, entah belum ada target atau targetnya sedang offline atau draining, dan deployment menunggu tanpa batas waktu; `assigned` berarti node yang siap sudah memegangnya. `waiting_for_inspection` didahulukan dari keduanya. Console memakai ini untuk menjelaskan antrean dan menawarkan pembatalan. Klien lama yang belum mengenal `waiting_for_inspection` boleh memperlakukannya seperti `queued` biasa.

`queue_position` (integer atau `null`, selalu ada) adalah perkiraan tempat deployment di antrean build node yang memegangnya, hanya selama `queue_state` `assigned`; selain itu `null`. `1` berarti tidak ada build lain di node itu yang di depannya, `2` berarti satu (build yang sedang berjalan ikut dihitung), dan seterusnya. Yang dihitung di depan: deployment akun mana pun yang dipasang ke node yang sama, dibuat lebih dulu (waktu sama diurutkan menurut ID, yang berurutan waktu), membangun image (bukan `build.mode` `reused`), tidak sedang menunggu inspeksi, dan belum selesai build (`queued`, `cloning`, `analyzing`, `building`). Angka ini perkiraan, bukan janji: node mengambil command dari yang paling lama, tetapi menjalankan beberapa sekaligus (`SAKALA_MAX_CONCURRENT_COMMANDS`) dan membangun `SAKALA_MAX_CONCURRENT_BUILDS` sekaligus (default 1), yang tidak diketahui API, dan deployment di depan bisa memakai ulang image atau dibatalkan. Angkanya bisa turun dan, bila deployment lain dipindah ke node ini, naik. Daftar deployment menghitung semua baris dalam satu query (`DeploymentQueuePosition`), dan tidak ada query tambahan bila tidak ada baris yang antre. `LatestDeploymentResource` di `ProjectResource` belum memuatnya. Risiko yang diterima (review #237, 1 Desember 2026): karena angkanya agregat semua akun di node itu, anggota workspace bisa memperkirakan berapa build akun lain yang sedang antre atau berjalan di node yang sama. Tidak ada ID, nama, atau proyek yang terbuka, dan node bersama memang sudah terlihat dari lamanya deploy.

### Deployment yang menunggu inspeksi

Port deployment (`container_port`) ditetapkan sekali, dari `configured_port`, lalu `detected_port`, lalu 3000, dan `detected_port` hanya diketahui dari inspeksi (`EXPOSE` di Dockerfile). Supaya klien bisa men-deploy langsung setelah membuat project tanpa menunggu inspeksi, deployment yang dibuat saat `configured_port` kosong dan `preview_status` masih `pending` tetap dijawab `201` dengan `status` `queued` dan `queue_state` `waiting_for_inspection`, tetapi command-nya ditahan dari node. Semua jalur pembuatan deployment mengikuti aturan ini: tombol deploy, push webhook, dan deploy setelah database siap (`deploy_when_ready`), jadi deployment yang menunggu database lalu inspeksi menunggu keduanya. Variabel, konfigurasi build, dan fingerprint tetap diambil saat deployment dibuat; hanya port yang menunggu.

| Hasil inspeksi | Deployment |
| --- | --- |
| Selesai, atau `configured_port` diisi sementara itu | Dilepas dengan port yang berlaku saat itu. `container_port` diperbarui, `queue_state` berganti ke `assigned` atau `waiting_for_node`. |
| Gagal | `failed` di tahap `queued`. `failure.code` memakai kode inspeksi bila dikenali (misalnya `repository_not_found`), selain itu `inspection_failed`; `failure.detail` menyebut kode inspeksinya. |
| Belum selesai setelah `SAKALA_DEPLOYMENT_INSPECTION_WAIT_SECONDS` (default 900 detik) | `failed` dengan `failure.code` `inspection_timeout`. |

Pelepasan berjalan dari job antrean tepat setelah hasil inspeksi tercatat, dan `deployments:settle-inspection-holds` tiap menit menangani batas waktu serta job yang hilang. Membatalkan deployment yang sedang menunggu langsung `200` seperti deployment yang belum diambil node. Inspeksi yang digantikan inspeksi lebih baru (misalnya `root_directory` diganti) tidak melepas apa pun; yang terbaru yang menentukan.

Rollback tidak pernah ditahan, begitu juga redeploy setelah rotasi password database yang membawa pengaturan tercatat sebuah rollback: port-nya diambil dari `container_port` deployment yang pengaturannya dipakai, bukan dari inspeksi, jadi tidak ada yang perlu ditunggu, dan melepasnya dengan port project akan menimpa port yang tercatat. Deployment seperti itu langsung `assigned` atau `waiting_for_node` walaupun inspeksi project sedang `pending`. Deployment lain tetap ditahan seperti biasa. Deployment yang sedang ditahan berstatus `queued`, jadi restart selama itu dijawab `409 PROJECT_RUNTIME_BUSY`; restart sendiri tidak pernah ditahan.

## Project Runtime

`ProjectResource` menyertakan:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `active_deployment_id` | UUID atau `null` | Deployment yang sedang melayani: terakhir `succeeded` dan belum dihentikan. Tetap terisi saat redeploy gagal, saat `crashed`, dan saat `sleeping` (container-nya disimpan node dan bangun lagi dari situ); kosong setelah stop atau sleep karena suspend selesai. |
| `detected_port` | integer atau `null` | Port dari inspeksi terakhir, diisi hanya bila Dockerfile di direktori itu mengekspos tepat satu port TCP lewat `EXPOSE`. `null` bila tidak ada, ada beberapa, agent belum melaporkannya, atau `root_directory` berubah sesudah inspeksi. |
| `configured_port` | integer atau `null` | Port yang diisi pemilik, 1 sampai 65535. |
| `effective_port` | integer | Nilai `PORT` untuk aplikasi: `configured_port`, lalu `detected_port`, lalu 3000. Sama dengan `container_port` deployment berikutnya. |
| `serving_port` | integer atau `null` | Port yang sedang dipakai deployment aktif. Bisa berbeda dari `effective_port` sampai deployment berikutnya. `null` bila tidak ada yang melayani, termasuk saat `crashed` dan `sleeping`, dan untuk deployment lama yang port-nya tidak tercatat. |
| `replicas` | integer | Jumlah container yang dijalankan deployment berikutnya di belakang router node, 1 sampai `max_replicas`. Default 1. Lihat [Replika](#replika). |
| `max_replicas` | integer | Replika terbanyak per project di workspace ini, dari `max_replicas` profil batasnya; 1 bila profilnya tidak mengisi atau workspace tanpa profil. |
| `serving_replicas` | integer atau `null` | Replika yang dijalankan deployment aktif: laporan node, atau jumlah yang diminta sampai node melapor. Bisa berbeda dari `replicas` sampai deployment berikutnya. `null` kapan pun `serving_port` `null`. |
| `replicas_ready` | integer atau `null` | Replika deployment aktif yang lolos health check router, dari heartbeat. `null` bila tidak ada yang melayani atau node belum melapor (agent tanpa capability `replicas` tidak pernah melapor). |
| `region` | string atau `null` | Region tempat project dijalankan, salah satu dari `GET /api/v1/app/regions`. `null` mengikuti `default_region` profil batas workspace, atau region mana pun bila profilnya juga kosong. Lihat [Region dan Penempatan](#region-dan-penempatan). |
| `build_command`, `start_command` | string atau `null` | Satu baris, paling panjang 1000 karakter. Dijalankan agent hanya di dalam build atau container. |
| `release_command` | string atau `null` | Perintah yang dijalankan sekali per deployment sebelum versi baru menerima traffic, misalnya migrasi database. Aturannya sama dengan `start_command`. `null` berarti tidak ada. Lihat [Perintah Rilis](#perintah-rilis). |
| `root_directory` | string atau `null` | Path relatif di dalam repository, misalnya `apps/web`. |
| `auto_deploy` | boolean | `true` membuat push ke branch project membuat deployment baru. Default `false`. Hanya untuk project dari GitHub App; project dari URL publik dijawab `422` karena webhook-nya tidak pernah datang. `false` selama auto-deploy dijeda setelah rollback; mengirim field ini (`true` atau `false`) mengakhiri jeda itu. |
| `auto_deploy_pause` | object atau `null` | Terisi selama auto-deploy dijeda setelah rollback. Lihat [Rollback dan jeda auto-deploy](#rollback-dan-jeda-auto-deploy). |
| `restart` | object atau `null` | Terisi selama restart yang diminta anggota masih antre atau berjalan di node. Lihat [Restart](#restart). |
| `public_url` | string | Alamat publik project untuk instalasi ini, dari `SAKALA_PROJECT_URL_SCHEME` dan `SAKALA_PROJECT_URL_PORT`. Console memakai ini, bukan menyusun sendiri. Ada juga di `GET /api/v1/app/projects`. |
| `latest_deployment` | object atau `null` | Deployment dengan `sequence` terbesar, apa pun hasilnya, atau `null` bila belum pernah ada. Bisa berbeda dari `active_deployment_id`. Ada juga di `GET /api/v1/app/projects`, jadi daftar project tidak perlu request per kartu. Lihat tabel di bawah. |
| `suspension` | object atau `null` | Terisi selama `status` bernilai `suspended`, dan `null` di luar itu, termasuk setelah penangguhan dibuka. Ada juga di `GET /api/v1/app/projects`. Lihat "Pemberitahuan dan Membuka Penangguhan". |
| `redeploy_required` | boolean | `true` bila deployment aktif dibuat dengan konfigurasi yang relevan untuk deploy yang berbeda dari sekarang: `branch`, port (`effective_port`), konfigurasi build (`build_command`, `start_command`, `release_command`, `root_directory`), `replicas`, environment variable (key dan nilai), atau database terpasang (pasang, lepas, dan password yang dirotasi). Mengembalikan nilainya seperti semula membuatnya `false` lagi. `name`, `thumbnail_url`, `auto_deploy`, `region`, dan `is_secret` tidak pernah membuatnya `true`. Selalu `false` bila tidak ada deployment aktif. |
| `pending_changes` | object atau `null` | Apa yang akan diterapkan redeploy, menurut nama dan jenis, tanpa nilai. `null` selama `redeploy_required` bernilai `false`, bila deployment aktif dibuat sebelum rilis fitur ini, dan bila tidak ada daftar yang berisi. Hanya di resource satu project (`GET`, `POST`, dan `PATCH` project), tidak di daftar. Lihat [Perubahan yang menunggu deploy](#perubahan-yang-menunggu-deploy). |
| `stack` | object atau `null` | Lihat "Inspeksi". |
| `variable_changes` | object | Apakah perubahan variabel project membuat redeploy berikutnya mem-build, dan kenapa. Selalu ada. Lihat [Variabel yang memengaruhi build](#variabel-yang-memengaruhi-build). |
| `databases` | array | Database terkelola yang terpasang, paling banyak satu: `id`, `name`, `status`, `region`, `variables` (nama variabel yang diterima deployment berikutnya dari database itu, tanpa nilai), dan `overridden_variables` (nama yang di-set proyek sendiri, sehingga nilai proyek yang dipakai; Console sebaiknya memperingatkannya). `[]` tanpa database. Daftar project (`GET /api/v1/app/projects`) memuat versi ringan dengan `id`, `name`, dan `status` saja, supaya dialog pemasangan bisa menandai proyek yang sudah memakai database. Lihat [Database](#database). |
| `workspace` | object atau `null` | Workspace pemilik project: `id`, `name`, `slug`, `type` (`personal` atau `team`). Ada juga di daftar project dan respons pembuatan project. `null` hanya untuk project yang sedang menunggu purge tanpa workspace. Peran pemanggil ada di `GET /api/v1/app/workspaces`. |

Isi `latest_deployment`:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `id` | UUID | Sama dengan `id` di `GET .../deployments/{deployment}`. |
| `sequence` | integer | Nomor urut per project. |
| `status` | string | Nilai `DeploymentStatus`. |
| `branch` | string | Branch saat deployment dibuat. |
| `commit_sha` | string atau `null` | SHA 40 karakter. |
| `commit_message` | string atau `null` | Baris pertama pesan commit, paling panjang 500 karakter, tanpa karakter kontrol. Asalnya dari GitHub saat deployment dibuat: `head_commit` pada webhook push, atau head branch pada deploy manual. Agent tidak terlibat. `null` bila GitHub tidak memberikannya. Teks ini ditulis siapa pun yang membuat commit dan markup di dalamnya tidak diubah, jadi tampilkan sebagai teks, jangan sebagai HTML. |
| `created_at` | string ISO 8601 | Waktu deployment dibuat. |
| `finished_at` | string ISO 8601 atau `null` | `null` selama belum selesai. |

Nilai `runtime_status` dan yang menuliskannya:

| Nilai | Arti | Ditulis oleh |
| --- | --- | --- |
| `not_deployed` | Belum pernah ada deployment. | Default kolom. |
| `deploying` | Ada deployment yang sudah melewati `queued`. Versi lama bisa tetap melayani: lihat `active_deployment_id`. | Transisi deployment. |
| `running` | `active_deployment_id` sedang melayani. | Deployment, restart (lihat [Restart](#restart)), atau wake sukses; redeploy gagal saat versi lama masih melayani; heartbeat yang tidak lagi melaporkan crash. |
| `stopped` | Dihentikan dengan sengaja, tidak ada yang melayani. | Stop atau sleep karena suspend sukses. |
| `sleeping` | Ditidurkan karena sepi. Container `active_deployment_id` disimpan di node, dan request berikutnya membangunkannya. Ini perilaku normal, bukan error. | Sleep karena sepi sukses; redeploy yang gagal atau dibatalkan saat versi aktifnya sedang tidur. Lihat [Tidur Otomatis](#tidur-otomatis). |
| `failed` | Deployment terakhir gagal dan tidak ada versi yang melayani. | Deployment gagal tanpa `active_deployment_id`. |
| `crashed` | Workload aktif berhenti sendiri. | Heartbeat (lihat [Agent API](AGENT_API.md#heartbeat)). |

Mengganti port tidak mengubah workload yang sedang berjalan: `PORT` dan route baru berlaku pada deployment berikutnya, dan `redeploy_required` menandainya sampai saat itu. Ini termasuk port baru yang ditemukan inspeksi selama `configured_port` kosong, karena `effective_port` ikut berubah. Aplikasi harus membaca `PORT`. Bila project sendiri punya environment variable `PORT` dengan nilai lain, deployment gagal dengan `runtime_port_conflict`.

Field konfigurasi diterima pada `POST` dan `PATCH /api/v1/app/projects`. Pada `PATCH`, field yang tidak dikirim tidak berubah dan `null` mengosongkannya. `thumbnail_url` belum punya generator, jadi console memakai gambar cadangannya bila kosong.

### Perubahan yang menunggu deploy

`pending_changes` menyebut apa yang berbeda antara konfigurasi project sekarang dan konfigurasi saat deployment aktif dibuat, supaya Console bisa menulis "2 variabel diubah, 1 database dipasang sejak deployment #6" alih-alih hanya "perlu redeploy". Setiap deployment menyimpan `config_snapshot`: bagian-bagian konfigurasi yang sama dengan `config_fingerprint`, satu per satu. Setiap variabel dan setiap proses worker disimpan sebagai HMAC-SHA256 berkunci `APP_KEY` yang juga mengikat ID project, jadi variabel dengan key dan nilai yang sama di dua project menghasilkan HMAC yang berbeda. Pengaturan disimpan apa adanya karena bukan secret dan sudah terbaca di resource project, sedangkan resource terpasang disimpan sebagai `id` dan fingerprint-nya. Perbandingannya per bagian, jadi perubahan yang dikembalikan ke nilai semula tidak lagi disebut, sama seperti `redeploy_required`.

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `deployment_id` | UUID | Deployment aktif yang menjadi pembanding, sama dengan `active_deployment_id`. |
| `deployment_sequence` | integer | Nomor urut deployment itu, untuk "sejak deployment #6". |
| `variables` | object | `added`, `changed`, `removed`: array nama variabel project, urut menurut nama. Tidak pernah memuat nilai, termasuk untuk variabel secret. Mengubah `is_secret` saja tidak dihitung. Variabel koneksi dari database, bucket, atau Valkey tidak ada di sini; perubahannya tampil di `resources`. |
| `settings` | array string | Pengaturan yang berbeda, dalam urutan tetap: `branch`, `port` (`effective_port`, termasuk port baru dari inspeksi selama `configured_port` kosong), `build_command`, `start_command`, `release_command`, `root_directory`, `replicas`. |
| `processes` | object | `added`, `changed`, `removed`: nama proses worker. Selalu tiga array kosong selama `SAKALA_WORKERS_ENABLED` mati. |
| `resources` | array object | `{type, change}` per resource yang berubah, urut database, bucket, Valkey. `type`: `database`, `bucket`, `valkey` (hanya selama `SAKALA_VALKEY_ENABLED` menyala). `change`: `attached` (dipasang), `detached` (dilepas), `replaced` (resource lain sejenis yang terpasang sekarang), `updated` (resource yang sama dengan password atau key yang dirotasi, atau Valkey yang alamatnya berubah). |

Contoh, setelah satu variabel ditambah, `TOKEN` diubah, dan database dipasang:

```json
{
  "deployment_id": "0193f0c2-5b7a-7c1e-9a51-3f2d8e6b4a10",
  "deployment_sequence": 6,
  "variables": { "added": ["MAIL_FROM"], "changed": ["TOKEN"], "removed": [] },
  "settings": [],
  "processes": { "added": [], "changed": [], "removed": [] },
  "resources": [{ "type": "database", "change": "attached" }]
}
```

`null` dalam empat keadaan: `redeploy_required` bernilai `false`; tidak ada deployment aktif; deployment aktif dibuat sebelum rilis fitur ini, sehingga tidak punya `config_snapshot` versi yang sekarang; atau tidak ada satu pun daftar yang berisi. Keadaan terakhir terjadi bila `SAKALA_WORKERS_ENABLED` atau `SAKALA_VALKEY_ENABLED` dimatikan setelah deployment yang membawa proses worker atau Valkey: `redeploy_required` tetap `true` karena fingerprint-nya berbeda, tetapi tidak ada yang bisa disebut. Pada tiga keadaan terakhir Console menampilkan pemberitahuan biasa; untuk deployment lama, deployment berikutnya mengisi snapshot-nya. Mengganti `APP_KEY` mengubah HMAC variabel dan proses worker, sehingga semua variabel dan proses disebut `changed` satu kali, sama seperti anjuran redeploy yang tidak perlu dari `environment_fingerprint`. Pengaturan dan resource tidak ikut disebut karena keduanya tidak ditandatangani ulang dengan kunci baru.

Snapshot mencatat konfigurasi project saat deployment dibuat, juga untuk rollback, sama seperti `config_fingerprint`. Penyimpanannya dijelaskan di [DATABASE.md](DATABASE.md#concurrency-dan-idempotensi).

### Replika

Project bisa berjalan sebagai beberapa container (replika) di node yang sama. Router node membagi request ke replika yang lolos health check, jadi satu replika yang mati tidak memutus aplikasi. Replika hanya cocok untuk aplikasi stateless: file yang ditulis ke disk container dan sesi yang disimpan di memori tidak terbagi antar-replika, jadi simpan keduanya di layanan luar seperti database atau object storage.

`replicas` diubah lewat `PATCH /api/v1/app/projects/{project}` dengan hak yang sama seperti deploy: owner dan member workspace, viewer `403`. Nilainya bilangan bulat 1 sampai `max_replicas`; di luar itu dijawab `422` pada `replicas`. Perubahan tidak menyentuh deployment yang sedang berjalan: replika baru berlaku pada deployment berikutnya, dan `redeploy_required` menandainya sampai saat itu. Wake dan restart menyalakan semua replika deployment yang disimpan node, berapa pun nilai `replicas` sekarang. Bila admin menurunkan `max_replicas` profil, nilai project tidak diubah, tetapi deployment berikutnya menjalankan paling banyak `max_replicas`.

Deployment dengan lebih dari 1 replika hanya dikirim ke node yang mengiklankan capability `replicas` dan batas replika per project-nya cukup (agent lama mengabaikan field itu dan menjalankan satu container). Bila tidak ada node yang bisa menjalankannya, yaitu node tempat project berjalan, atau untuk project baru semua node aktif, deploy langsung ditolak `409 PROJECT_REPLICAS_UNSUPPORTED` dengan `replicas` dan `node_maximum`; turunkan `replicas` sampai `node_maximum` (atau 1 bila `null`) atau tunggu node diperbarui. Bila node yang sanggup hanya sedang offline, deployment menunggu di antrean (`queue_state` `waiting_for_node`). Agent yang menolak karena batasnya lebih kecil menggagalkan deployment dengan `failure.code` `runtime_replicas_exceeded`. `max_replicas` yang ditampilkan tetap dari profil batas, tidak dari batas node.

Setiap replika dihitung sebagai satu container berjalan untuk batas workspace (lihat [Batas Workspace](#batas-workspace)). Deploy project yang belum melayani atau sedang tidur butuh slot untuk semua replikanya; redeploy project yang melayani hanya butuh slot untuk replika tambahan, jadi naik dari 1 ke 3 replika butuh 2 slot kosong. Deploy bergulir sebentar menjalankan replika lama dan baru bersamaan di node; batas workspace menghitung jumlah setelah deploy selesai, sedangkan kapasitas node diperiksa agent sendiri.

### Perintah Rilis

`release_command` dijalankan agent sekali per deployment, sebelum versi baru menerima traffic. Cocok untuk migrasi database, misalnya `php artisan migrate --force`. Perintahnya harus selesai sendiri: jangan menjalankan server atau menunggu input. Field ini diterima pada `POST` dan `PATCH /api/v1/app/projects` dengan hak yang sama seperti field konfigurasi lain, viewer `403`. Nilainya satu baris tanpa karakter kontrol, paling panjang 1000 karakter; di luar itu `422` pada `release_command`. `null` atau string kosong mengosongkannya. Perubahan berlaku pada deployment berikutnya, dan `redeploy_required` menandainya sampai saat itu. Wake, restart, dan reconcile tidak pernah menjalankannya.

Deployment dengan `release_command` hanya dikirim ke node yang mengiklankan capability `release-command`, karena agent lama akan mengabaikan field itu dan menjalankan versi baru tanpa migrasinya. Bila tidak ada node yang bisa menjalankannya, yaitu node tempat project berjalan, atau untuk project baru semua node aktif, deploy langsung ditolak `409 PROJECT_RELEASE_COMMAND_UNSUPPORTED`; kosongkan `release_command` untuk deploy sekarang, atau tunggu operator memperbarui agent. Bila node yang sanggup hanya sedang offline, deployment menunggu di antrean (`queue_state` `waiting_for_node`). Project yang juga meminta lebih dari 1 replika butuh satu node yang sanggup keduanya; bila tidak ada node yang sanggup menjalankan replikanya, jawabannya `PROJECT_REPLICAS_UNSUPPORTED`.

Perintah rilis yang keluar dengan kode selain 0 menggagalkan deployment dengan `failure.code` `release_command_failed`, dan yang melewati batas waktu dengan `release_command_timeout`. Keduanya berkategori `release` dan `user_fixable: true`; `failure.detail` memuat pesan agent yang sudah diredaksi, termasuk kode keluar perintahnya. Versi baru tidak menerima traffic, dan versi sebelumnya, kalau ada, tetap melayani. Log perintah rilis ada di log deployment.

### Proses Worker

Proses worker (ADR-022) adalah container tambahan dari image dan variabel deployment yang sama dengan `web`, yang menjalankan perintah lain tanpa route, misalnya `php artisan queue:work`. Fitur ini hanya aktif bila `SAKALA_WORKERS_ENABLED=true`; selama mati, endpoint di bawah dijawab `404`, deployment tidak membawa worker, dan definisi yang tersimpan tidak berpengaruh apa pun, termasuk ke `redeploy_required`. `GET app/pilot-limits` memberi tahu Console lewat `workers.enabled`.

| Method | Path | Keterangan |
| --- | --- | --- |
| `GET` | `/api/v1/app/projects/{project}/processes` | Definisi worker, urut nama. Semua anggota workspace. Setiap item membawa `crash` bila node melaporkan worker itu crash pada deployment yang melayani, atau `null`. |
| `POST` | `/api/v1/app/projects/{project}/processes` | Tambah definisi, `201`. Owner dan member; viewer `403`. |
| `PATCH` | `/api/v1/app/projects/{project}/processes/{process}` | Ubah sebagian field. |
| `DELETE` | `/api/v1/app/projects/{project}/processes/{process}` | Hapus, `204`. |

Field: `name` (huruf kecil, angka, dan `-`, diawali huruf, paling panjang 30, unik di proyek; `web`, `release`, dan `job` dicadangkan), `command` (satu baris 1 sampai 1000 karakter, dijalankan `sh -c` di dalam container), `replicas` (0 sampai `max_replicas` workspace, default 1; `0` menyimpan definisi tanpa menjalankan apa pun), `memory_mb` dan `cpu_millis` (per container, sampai batas per container workspace; `null` mengikuti deployment). Satu proyek paling banyak punya 5 definisi, dan jumlah `replicas` semua worker proyek tidak boleh melebihi `max_worker_containers` workspace; keduanya dijawab `422`. Jawaban `POST` dan `PATCH` membawa `redeploy_required`.

Perubahan berlaku mulai deployment berikutnya, seperti replika: payload `DeployProject` membawa `processes`, dan deployment yang hanya mengubah worker memakai ulang image live tanpa build. Rollback menjalankan worker yang direkam deployment tujuan, jadi worker yang ditambahkan setelahnya tidak ikut. Deployment dengan worker hanya dikirim ke node yang mengiklankan `worker-processes`; bila tidak ada, deploy ditolak `409 PROJECT_WORKER_PROCESSES_UNSUPPORTED`, dan bila node itu hanya offline, deployment menunggu. Worker yang keluar sebelum route pindah menggagalkan deployment dengan `failure.code` `worker_start_failed`, kategori `start`, `user_fixable: true`; versi sebelumnya tetap melayani bersama worker-nya.

Setiap container worker dihitung sebagai satu container berjalan untuk `max_active_containers`, saat deploy dan saat wake, dan juga untuk `max_worker_containers` (lihat [Batas Workspace](#batas-workspace)). Proyek tidur sebagai satu kesatuan: idle sleep menghentikan web dan worker bersama, worker yang sibuk tidak membuat proyek tetap bangun, dan wake menyalakan keduanya. Workspace yang butuh worker selalu berjalan memakai profil dengan `idle_sleep_minutes` `0`.

Worker yang crash tidak pernah mengubah `runtime_status` proyek dan tidak menyentuh route. Ia tampil sebagai `crash` (`exit_code`, `oom_killed`, `finished_at`, `restart_count`, `running`, `since`) pada definisinya, dan owner serta member diberi tahu sekali saat worker mulai crash (`project_issue`, juga email). Worker yang keluar dengan kode 0, misalnya `queue:work --max-time`, bukan crash. Log worker memakai `process` nama worker dan budget byte sendiri.

### Region dan Penempatan

Node melaporkan region-nya lewat heartbeat (`SAKALA_AGENT_REGION`), dan admin bisa menimpanya per node dengan `php artisan agent:node-region`. `GET /api/v1/app/regions` (sesi Console) mengembalikan `{"data": [{"slug": "jkt"}, ...]}`: region berbeda dari node yang diizinkan menerima pekerjaan (`auth_status` `active`, `desired_state` `active`), online atau tidak, urut abjad. Daftar kosong berarti belum ada node yang punya region, dan project tetap `region: null`.

Project memilih region lewat `PATCH /api/v1/app/projects/{project}` field `region` (hak yang sama seperti mengubah project; viewer `403`). Nilainya harus salah satu region yang tersedia saat itu, atau `null`; selain itu `422` pada `region`. Format region: huruf kecil dan angka dalam kelompok yang dipisah satu tanda hubung, paling panjang 32 karakter. Mengganti region tidak membuat `redeploy_required` dan tidak memindahkan workload yang sudah ada. Region bawaan workspace diatur admin lewat `default_region` profil batas, dengan format yang sama; nilai project yang terisi selalu menang.

Node untuk command sebuah project dipilih (`AgentNodeSchedulerService::placementFor()`) dengan urutan:

1. Hanya node yang eligible (aktif, online, revisi protocol didukung, punya capability yang dibutuhkan) dan sanggup menjalankan semua replika (lihat [Replika](#replika)).
2. Project yang workload-nya sudah ada di sebuah node tetap di node itu, apa pun region dan kapasitasnya, atau menunggunya. Region baru berlaku setelah workload-nya dihapus (stop), karena migrasi lintas node belum ada.
3. Selain itu hanya node yang region efektifnya sama dengan region project, bila project punya region. Node tanpa region hanya menerima project tanpa region.
4. Dari kandidat itu, node dengan kapasitas paling longgar: lebih dulu node yang slot container kosongnya (`maximum_active_workloads` dikurangi `active` dari heartbeat) cukup untuk semua replika atau tidak melaporkan batas; lalu memory tersedia terbesar; lalu slot kosong terbanyak; lalu reservasi command paling sedikit dan heartbeat paling baru. Deployment yang sudah dipin ke node tetapi belum selesai dihitung memakai satu slot dan memory container default (`SAKALA_DEFAULT_CONTAINER_MEMORY_MB`), karena heartbeat belum memperlihatkannya.

Semua replika satu project masih ditempatkan di satu node. Menyebar replika ke beberapa node menunggu Sakala Edge membagi trafik antar-node (ADR-019 tahap 4); tabel route Edge dan `ReplicaPlacementData` sudah bisa memuat beberapa node. Bila region project tidak punya node yang diizinkan menerima pekerjaan, deploy ditolak `409 PROJECT_REGION_UNAVAILABLE`.

### Tidur Otomatis

Project yang `running` tanpa request selama jendela sepi workspace-nya ditidurkan oleh `projects:sleep-idle`, yang berjalan setiap menit di satu server. Jendela itu datang dari `idle_sleep_minutes` profil batas workspace; profil dengan `null` dan workspace tanpa profil memakai `SAKALA_PROJECT_IDLE_SLEEP_MINUTES` (default `0`). Nilai `0` berarti tidak pernah tidur, jadi tanpa konfigurasi tidak ada project yang ditidurkan. Nilai efektifnya ada di `project_idle_sleep_minutes` pada `GET /api/v1/app/pilot-limits?workspace_id=`, dan `0` di sana berarti project workspace itu tidak pernah tidur.

Sebuah project ditidurkan bila semua ini benar:

* `runtime_status` bernilai `running`, project tidak `suspended` dan tidak dihapus;
* node deployment aktifnya punya capability `idle-sleep`, sedang tidak `offline`, dan heartbeat terakhirnya membawa daftar `traffic` (lihat [Agent API](AGENT_API.md#heartbeat)). Tanpa daftar itu tidak ada yang tahu project sepi atau tidak, jadi tidak ada yang ditidurkan;
* `last_request_at`, waktu deployment aktif selesai, dan wake atau restart terakhir yang sukses semuanya lebih lama dari jendela sepi. Project yang belum pernah menerima request diukur dari waktu deployment selesai;
* tidak ada deployment yang sedang berjalan, dan tidak ada `SleepProject`, `WakeProject`, `StopProject`, atau `RestartProject` yang masih `Pending`, `Claimed`, atau `Running`.

API lalu membuat `SleepProject` ke node itu dengan `request_context` `{ "reason": "idle", "actor_type": "system", "actor_id": "scheduler:sleep-idle" }` dan mencatat `project.idle_sleep_requested`. Begitu node melaporkan selesai, `runtime_status` menjadi `sleeping`, `active_deployment_id` tetap terisi, `project.idle_sleep_completed` dicatat, dan `deployment.updated` dikirim dengan `project_runtime_status`. Bila gagal, project tetap `running` dan `project.idle_sleep_failed` dicatat sekali per command dengan `error_code`-nya.

Sleep yang gagal tidak langsung diminta lagi. Kegagalan beruntun dihitung per deployment aktif, sejak lifecycle command terakhir yang sukses untuk deployment itu (sleep, wake, restart, atau stop), jadi deployment baru mulai dari nol. Setelah kegagalan pertama sapuan menunggu satu jendela sepi, dan setiap kegagalan berikutnya menggandakan jedanya sampai paling lama 24 jam. Dengan jendela 30 menit, jedanya 30, 60, 120 menit, dan seterusnya. Bila node menjawab `runtime_workload_not_found`, artinya container deployment itu tidak ada di node, sapuan berhenti meminta sleep untuk deployment itu sampai ada deployment baru yang sukses atau wake atau restart-nya sukses. Admin melihat project seperti ini lewat `idle_sleep_blocked` di daftar dan detail project admin. Deployment yang dimulai sebelum sleep selesai tetap memegang status; bila deployment itu gagal atau dibatalkan, project kembali `sleeping`.

Domain project yang tidur menampilkan halaman 503 dari node yang memanggil endpoint bangun publik lalu memuat ulang tiap 3 detik. Domain project yang ditangguhkan menampilkan halaman statis bahwa project tidak tersedia, yang tidak meminta bangun: API meminta `page: unavailable` pada sleep karena suspend ke node ber-capability `idle-sleep` (lihat [SleepProject](AGENT_API.md#sleepproject)), dan agent v0.7.1 ke atas melayaninya. Agent v0.7.0 belum mengenal field itu dan tetap menampilkan halaman bangun. Project yang tidur tidak dihitung sebagai container berjalan untuk kuota, sehingga membangunkannya, atau men-deploy ulang, memerlukan slot lagi.

`POST /api/v1/public/projects/{slug}/wake` dipanggil tanpa login, tanpa sesi, tanpa cookie, dan tanpa token CSRF, apa pun origin-nya, sebagai POST lintas origin sederhana (`mode: 'no-cors'`) yang tidak membaca jawabannya. Body tidak diperlukan. Jawabannya selalu `202` dengan body kosong, juga untuk slug yang tidak ada, project yang tidak tidur, project yang ditangguhkan atau dihapus, dan project yang tidak punya deployment di node, supaya jawabannya tidak membuka apa pun tentang project, termasuk alasan suspend. Pengecualiannya `409 PROJECT_WAKE_LIMIT_EXCEEDED` tanpa angka kuota dan `429` dari `SAKALA_PROJECT_WAKE_RATE_LIMIT` per IP dan slug. Domain project tidak boleh dimasukkan ke `SANCTUM_STATEFUL_DOMAINS`.

Wake yang sudah diterima tetapi belum selesai memegang slot container: selama `WakeProject` proyek itu masih `Pending`, `Claimed`, atau `Running`, replika dan worker deployment yang dibangunkannya dihitung untuk `max_active_containers` dan `max_worker_containers` (dan batas kelas, `docs/LEARN.md`), walaupun `runtime_status` masih `sleeping`. Jadi bangun lalu bangun, atau bangun lalu deploy, tidak bisa sama-sama mengambil slot terakhir. Wake yang gagal, kedaluwarsa (lease habis), atau dibatalkan tidak lagi dihitung; wake yang berhasil dihitung lewat proyek yang berjalan, tidak dua kali. Wake yang menunggu node offline tetap memegang slotnya, sama seperti deployment yang menunggu node. Bangunkan dan deploy mengunci baris workspace (`FOR NO KEY UPDATE`) lebih dulu, jadi dua permintaan di workspace yang sama dihitung bergantian.

`POST /api/v1/app/projects/{project}/wake` dipakai tombol Bangunkan di Console, dengan hak yang sama seperti deploy: owner dan member workspace, viewer `403`, admin boleh. Jawabannya `202` dengan `ProjectResource`; `runtime_status` tetap `sleeping` sampai node melapor. Project yang ditangguhkan dijawab `409 PROJECT_SUSPENDED` (anggota dan admin), project yang tidak tidur `409 PROJECT_NOT_SLEEPING`, dan kuota penuh `409 PROJECT_WAKE_LIMIT_EXCEEDED` dengan `limit` dan `current`.

Kedua endpoint membuat `WakeProject` untuk node dan deployment yang menyimpan container-nya, dan mencatat `project.wake_requested` (`source` `public` dengan actor `system`/`public-wake` tanpa IP atau user agent, atau `console` dengan user-nya). Wake yang masih `Pending`, `Claimed`, atau `Running` dipakai ulang, jadi halaman yang memuat ulang berkali-kali hanya menghasilkan satu command. Wake sukses mengubah `runtime_status` menjadi `running`, mencatat `project.wake_completed`, dan mengirim `deployment.updated`. Wake gagal, termasuk `runtime_capacity_exceeded` saat node penuh, membiarkan project `sleeping` dan mencatat `project.wake_failed` dengan `error_code`. Wake atau restart yang sukses dihitung sebagai aktivitas, jadi project yang baru dibangunkan tidak langsung ditidurkan lagi.

Sleep karena sepi berbeda dari suspend. Sleep yang masih berjalan tidak menahan suspend atau unsuspend admin. Men-suspend project yang sedang tidur membuat `SleepProject` dengan alasan suspend seperti biasa; setelah selesai `runtime_status` menjadi `stopped` dan `active_deployment_id` kosong, sama seperti suspend lain, dan bangun ditolak sejak suspend diterima.

### Situs Statis tanpa Container

Dikendalikan `SAKALA_STATIC_FILES_ENABLED` (default mati). Situs statis yang dibangun Railpack (folder file atau SPA JavaScript, tanpa start command, worker, release command, atau Caddyfile sendiri) bisa disajikan router node langsung dari folder, tanpa container. Desainnya di `audit/DESIGN_SEO_SLEEP_2026-12-11.md` bagian a, dan kontrak wire-nya di [Agent API](AGENT_API.md#situs-statis-tanpa-container).

- **Siapa yang memutuskan.** Selama flag menyala, setiap `DeployProject` ke node ber-capability `static-files` membawa `static_files: true`. Node memeriksa image hasil build (atau image yang dipakai ulang) dan menjawab `serving: files` atau `container`. API menyimpannya di `deployments.serving_mode`; hasil tanpa `serving` tetap `container`. Flag mati, atau node tanpa capability, berarti payload dan perilaku sama byte per byte dengan sebelumnya.
- **`ProjectResource.serving_mode`**: `files`, `container`, atau `null` tanpa deployment aktif. Nilainya milik deployment aktif, jadi selama deploy berikutnya berjalan nilai lama tetap terlihat.
- **Kuota.** Deployment `files` dihitung 0 container untuk `max_active_containers` dan batas kelas Learn. Deployment yang masih berjalan tetap dihitung sebagai container (admission tetap konservatif), karena hasilnya baru diketahui saat selesai.
- **Tidak pernah tidur.** Sapuan [Tidur Otomatis](#tidur-otomatis) dan akhir kelas Learn melewatinya.
- **Command yang tidak pernah dikirim.** Node menggagalkan `WakeProject`, `RestartProject`, `HealthCheck`, `RefreshRoute`, dan `RunJob` untuk situs seperti ini, jadi API tidak membuatnya:
  - bangun lewat Console: `409 STATIC_FILES_NEVER_SLEEP`, diperiksa sebelum `runtime_status`;
  - bangun publik (halaman tidur dan Sakala Edge yang menahan navigasi): `202` dengan body kosong, seperti project lain yang tidak tidur;
  - restart dan rekonsiliasi admin (`ReconcileWorkload`): `409 STATIC_FILES_NO_CONTAINER`;
  - jadwal: run dilewati, dan run now dijawab `409 SCHEDULE_RUN_REFUSED`, keduanya dengan `reason` `static_files`;
  - `HealthCheck` dan `RefreshRoute` tidak pernah dibuat API untuk project mana pun.
- **Suspend.** Node menolak sleep untuk situs `files` (`static_files_never_sleep`), jadi suspend dan deployment yang selesai setelah suspend mengirim `StopProject` dengan `request_context.source` `suspension`, bukan `SleepProject` dengan halaman `unavailable`. Node menghapus route dan folder-nya, router menjawab `404` untuk domain itu, dan audit-nya tetap `project.suspend_completed` atau `project.suspend_failed`. Selama stop itu terbuka, suspend kedua dan unsuspend menunggu seperti biasa. Unsuspend tidak menemukan container yang disimpan (`wake: nothing_to_wake`), jadi owner men-deploy ulang; redeploy dengan commit yang sama memakai ulang image-nya.
- **Uptime** dibaca `not_monitored` dengan `not_monitored_reason` `static_files`. Log runtime dan metrik container tidak ada, karena tidak ada proses yang berjalan.
- **Learn.** Pemeriksaan tugas setelah deploy berupa request HTTP biasa, jadi tetap berjalan.

Situs statis yang sudah berjalan sebagai container pindah pada deploy berikutnya, atau sekaligus lewat `php artisan projects:serve-static-files --dry-run`, lalu `--force` (lihat [Konfigurasi](CONFIGURATION.md#situs-statis-tanpa-container)).

### Restart

`POST /api/v1/app/projects/{project}/restart` menyalakan ulang container deployment aktif tanpa build dan tanpa membuat deployment baru; kode dan variabel tidak berubah. Tanpa body. Otorisasinya sama dengan deploy (`ProjectPolicy::deploy`): owner, admin, dan member workspace, serta admin Sakala. Viewer dan pengguna lain `403` tanpa `code`, anggota project yang ditangguhkan `409 PROJECT_SUSPENDED`, dan pengguna yang belum menyetujui dokumen terbaru `403 LEGAL_ACCEPTANCE_REQUIRED`.

Jawabannya `202` dengan `ProjectControlResource` (bentuk yang sama dengan project control admin): `project_id`, `status`, `runtime_status` saat diminta, `command` (`id`, `type` `RestartProject`, `status` `Pending`), dan `wake` `null`. Command itu menargetkan deployment aktif dan dipin ke node yang menjalankannya; payload-nya kosong (protocol revision 4, tidak ada field baru).

Ditolak dengan `409`:

- `PROJECT_RUNTIME_BUSY` bila ada deployment project yang `queued` atau sedang berjalan, atau `RestartProject`, `StopProject`, `SleepProject`, atau `WakeProject` project itu masih `Pending`, `Claimed`, atau `Running`;
- `PROJECT_NOT_RUNNING` (dengan `runtime_status`) bila tidak ada deployment aktif di node, atau `runtime_status` bukan `running` atau `crashed`. Project yang `sleeping` bangun sendiri saat dikunjungi, dan yang `stopped` perlu deploy.

`Idempotency-Key` opsional, dicatat di `project_control_requests` (`action` `restart`): key yang sama dari actor yang sama untuk project yang sama mengembalikan command yang sama tanpa membuat command atau audit baru; key yang sudah dipakai untuk project, action, atau actor lain dijawab `409` tanpa `code`.

Selama command itu terbuka, `ProjectResource.restart` berisi:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `restart` | object atau `null` | Tidak `null` selama `RestartProject` terbaru project masih `Pending`, `Claimed`, atau `Running`; `null` begitu berhasil, gagal, atau kedaluwarsa. |
| `restart.requested_at` | string ISO 8601 | Kapan restart diminta. |
| `restart.status` | string enum | Saat ini selalu `pending`. |

Saat node selesai, API menyiarkan `deployment.updated` di channel `deployment.{id}` deployment yang di-restart, juga bila `runtime_status` tidak berubah. Payload-nya payload `deployment.updated` biasa ditambah `project_runtime_status` dan `restart` `{ "command_id": "<uuid>", "outcome": "succeeded" | "failed" }`. Restart yang sukses membuat project `running` (juga dari `crashed`) dan dicatat `project.restart_completed` (actor node, dengan `command_id`, `deployment_id`, `agent_node_id`, `outcome`, dan `applied`, yang `false` bila deployment itu sudah digantikan atau project ditangguhkan). Restart yang gagal tidak mengubah `runtime_status` dan dicatat `project.restart_failed` dengan `error_code` dan `error_message` yang sudah diredaksi, seperti kegagalan stop dan wake; tidak ada notifikasi. Command yang tidak diselesaikan node sebelum lease-nya habis menjadi `Expired` (audit `agent.command.expired`) dan disiarkan dengan `outcome` `failed`. Permintaannya dicatat `project.restart_requested` (actor user, dengan `command_id`, `deployment_id`, `agent_node_id`, dan `runtime_status`).

Restart yang sukses dihitung di deret `restarts` metrik project; lihat [Metrik](#metrik).

### Metrik

`GET /api/v1/app/projects/{project}/metrics?range=1h` mengembalikan pemakaian CPU, memory, replika, dan restart proses web sebuah project (worker tidak dihitung), dengan hak yang sama seperti melihat project: owner, member, dan viewer workspace, serta admin. Selain itu `403`. Query:

| Query | Nilai | Keterangan |
| --- | --- | --- |
| `range` | `1h`, `6h`, `24h`, `7d`, `30d` | Opsional, default `1h`. Nilai lain `422` pada `range`. |
| `per_replica` | `1` atau `0` | Opsional. `1` menambahkan `series.per_replica`. Nilai lain `422`. |

Datanya datang dari heartbeat node ber-capability `workload-metrics` (lihat [Agent API](AGENT_API.md#heartbeat)). Node tanpa capability itu tidak pernah mengirim sampel, jadi grafiknya kosong; response tidak membedakan "node belum mendukung" dari "belum ada data".

| Range | `step_seconds` | Sumber | Jumlah titik paling banyak |
| --- | --- | --- | --- |
| `1h` | 60 | baris per menit | 60 |
| `6h` | 300 | baris per menit | 72 |
| `24h` | 900 | baris per menit | 96 |
| `7d` | 3600 | rollup per jam | 168 |
| `30d` | 14400 | rollup per jam | 180 |

Titik terakhir adalah step yang sedang berjalan, jadi nilainya masih bisa berubah. Step disejajarkan ke kelipatan `step_seconds` sejak Unix epoch dalam UTC, misalnya step 4 jam dimulai pukul 00.00, 04.00, dan seterusnya UTC (07.00, 11.00 WIB). Rollup per jam diperbarui `projects:roll-up-metrics` setiap 5 menit, jadi `7d` dan `30d` bisa tertinggal sampai 5 menit dari `1h`.

Isi `data`:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `range` | string | Range yang diminta. |
| `step_seconds` | integer | Lebar satu titik dalam detik. |
| `series.cpu_percent` | array `{t, avg, max}` | Persen dari satu core, dijumlah dari semua replika, jadi bisa lebih dari 100. `avg` dan `max` berupa angka dengan paling banyak 2 desimal. |
| `series.memory_bytes` | array `{t, avg, max}` | Memory terpakai dalam byte, dijumlah dari semua replika. `avg` dan `max` berupa integer. |
| `series.memory_limit_bytes` | integer atau `null` | Jumlah batas memory replika pada data terbaru di range itu. `null` bila belum ada data atau ada replika tanpa batas. Satu angka, bukan deret. |
| `series.replicas` | array `{t, count}` | Replika yang melapor pada step itu: terbanyak dalam satu menit (satu jam untuk `7d` dan `30d`). |
| `series.restarts` | array `{t, count}` | Restart container pada step itu, dijumlah dari semua replika, termasuk restart yang diminta anggota (lihat di bawah). |
| `series.per_replica` | array, hanya bila `per_replica=1` | Satu item per indeks replika, urut dari yang terkecil: `{replica, cpu_percent, memory_bytes, restarts}` dengan bentuk deret yang sama. |

`t` adalah awal step dalam ISO 8601 UTC. Setiap deret berurutan dari yang terlama, dan semuanya memakai `t` yang sama, kecuali `restarts` yang juga punya titik di step tanpa data bila ada restart di step itu (lihat di bawah). Step tanpa data tidak punya titik sama sekali, bukan nol, jadi dua `t` berurutan yang jaraknya lebih dari `step_seconds` berarti ada celah dan grafik sebaiknya memutus garisnya di situ. Tanpa data, semua deret berupa array kosong.

Cara menghitungnya: setiap baris menyimpan satu replika satu deployment selama satu menit (atau satu jam). Untuk setiap menit (atau jam), rata-rata dan maksimum semua replika dijumlahkan. Maksimum gabungan itu batas atas, karena replika jarang memuncak di menit yang sama. Untuk step yang lebih panjang dari satu menit (atau satu jam), `avg` adalah rata-rata dari total per menit (atau per jam) yang ada datanya, dan `max` adalah total terbesar. Restart dihitung per replika dari counter kumulatifnya: selisih antara dua pembacaan berurutan, dan bila counter turun (container dibuat ulang) pembacaan barunya dihitung dari nol. Pembacaan pertama sebuah replika tidak menambah apa pun; untuk range dari baris per menit, API membaca 10 menit sebelum range sebagai pembanding supaya restart di menit pertama ikut terhitung.

Restart yang diminta anggota lewat [Restart](#restart) dan sukses dihitung satu per replika deployment yang di-restart, di step waktu node menyelesaikannya, untuk semua range (dibaca dari `agent_commands`, yang disimpan sampai project di-purge). Di `per_replica`, setiap indeks replika 0 sampai `replicas` − 1 mendapat satu. Restart adalah kejadian, bukan sampel, jadi step yang punya restart selalu punya titik di `restarts`, juga bila step itu tanpa baris metrik. Contohnya restart yang selesai sebelum container barunya pertama kali disampel: deret CPU, memory, dan replika tetap berlubang di step itu, tetapi restart-nya tetap terhitung dan totalnya sama di semua range. Di `per_replica`, indeks replika yang di-restart tanpa baris metrik di range itu tetap muncul dengan `cpu_percent` dan `memory_bytes` kosong. Restart yang membuat ulang container mengulang counter-nya dari nol, yang dibaca sebagai tidak ada restart, dan restart yang mempertahankan container tidak menaikkan counter Docker, jadi tidak ada yang terhitung dua kali.

Hanya deployment aktif yang dicatat (aturan yang sama dengan trafik), jadi selama deploy bergulir hanya versi yang sedang melayani yang terlihat. Replika deployment baru memakai indeks yang sama dengan replika yang ia gantikan di `per_replica`.

Retensi: baris per menit disimpan `SAKALA_METRICS_MINUTE_RETENTION_HOURS` (default 24, paling kecil 2) dan rollup per jam `SAKALA_METRICS_HOURLY_RETENTION_DAYS` (default 30). Nilai yang lebih kecil dari panjang range membuat awal range kosong. Lihat [Database](DATABASE.md#metrik-project) untuk tabel dan perkiraan volumenya.

### Uptime

Fitur ini dikendalikan `SAKALA_UPTIME_ALERTS_ENABLED` (default mati). Saat mati, pemeriksaan di heartbeat divalidasi lalu diabaikan dan endpoint di bawah menjawab `404`. `pilot-limits.uptime` (`enabled`, `failures_before_alert`, `successes_before_recovery`) selalu ada.

Node ber-capability `workload-probes` membuka `GET /` setiap aplikasi web dari dalam node (lewat container router, User-Agent `sakala-uptime`) dengan aturan readiness deploy: status di bawah 500 berarti menjawab. Hasilnya dikirim di heartbeat (lihat [Agent API](AGENT_API.md#heartbeat)). Pemeriksaan ini tidak dihitung sebagai trafik, jadi aplikasi tetap bisa tidur, dan aplikasi yang tidur tidak diperiksa.

Aturan, per project:

- Hanya pemeriksaan dari node yang melayani deployment aktif, untuk deployment itu, yang dihitung, dan hanya selama project `active`, `runtime_status` `running`, dan tidak ada deployment yang sedang berjalan. Selain itu status menjadi `not_monitored` dan insiden terbuka ditutup (`ended_reason` `not_monitored`) tanpa email.
- Putaran dengan sedikitnya 4 pemeriksaan yang separuhnya atau lebih gagal diabaikan seluruhnya (penjaga platform), karena yang bermasalah kemungkinan node atau router-nya.
- Setiap pemeriksaan gagal menambah `consecutive_failures` dan mengosongkan hitungan berhasil. Pada `SAKALA_UPTIME_FAILURES_BEFORE_ALERT` (default 3) kegagalan berturut-turut, status `up` atau `unknown` menjadi `down`, insiden dibuka sejak pemeriksaan gagal pertama, lonceng `project_uptime` dikirim ke owner dan member, dan email `app_unreachable` ke owner dan peminta deployment. Email ikut penggabungan 30 menit. Crash yang sudah dilaporkan agent tidak dipantau: heartbeat memproses laporan crash sebelum pemeriksaan, jadi project sudah `crashed` saat pemeriksaannya dibaca, dan selama itu tidak ada email `app_unreachable`. Kedua email tetap bisa datang untuk satu rangkaian masalah: aplikasi yang berhenti menjawab sebelum agent menghitungnya crash (hang lalu mati, atau crash berulang yang lambat) mendapat `app_unreachable` lebih dulu lalu `app_crashed`, dan begitu agent berhenti melaporkan crash (aplikasi tetap hidup selama jendela stabil agent, bawaan 5 menit untuk crash berulang), pemeriksaan dihitung lagi sehingga aplikasi yang tetap tidak menjawab mendapat `app_unreachable` sebagai masalah baru.
- Setiap pemeriksaan berhasil mengosongkan hitungan gagal. Pada `SAKALA_UPTIME_SUCCESSES_BEFORE_RECOVERY` (default 2) keberhasilan berturut-turut, status `down` menjadi `up`, insiden ditutup `recovered`, lonceng dikirim, dan email `app_recovered` hanya bila email `app_unreachable` insiden itu terkirim. Pemeriksaan berhasil pertama setelah `unknown` atau `not_monitored` langsung menjadi `up` tanpa kabar.
- Dalam keadaan tetap `last_checked_at` ditulis paling sering setiap 5 menit. `uptime:sweep` (setiap menit) membuat status yang tidak mendapat pemeriksaan selama `SAKALA_UPTIME_STALE_AFTER_SECONDS` (default 300; untuk `up` ditambah 5 menit karena waktunya ditulis jarang) menjadi `not_monitored` dan menutup insidennya tanpa email. Batas ini harus sedikitnya 2,5 kali interval pemeriksaan agent (`SAKALA_WORKLOAD_PROBE_INTERVAL_SECONDS`, paling besar 120 detik), jadi nilai di bawah 300 dinaikkan menjadi 300. `uptime:prune` (harian) menghapus insiden yang berakhir lebih dari `SAKALA_UPTIME_INCIDENT_RETENTION_DAYS` (default 30) hari lalu.

`GET /api/v1/app/projects/{project}/uptime` (owner, member, dan viewer workspace, serta admin; selain itu `403`):

```json
{
  "data": {
    "status": "down",
    "not_monitored_reason": null,
    "status_since": "2026-12-05T07:02:00.000000Z",
    "last_checked_at": "2026-12-05T07:11:00.000000Z",
    "consecutive_failures": 10,
    "last_failure": { "reason": "http_5xx", "status_code": 502, "checked_at": "2026-12-05T07:11:00.000000Z" },
    "downtime_seconds_7d": 540,
    "incidents": [
      {
        "id": "0193a9c2-5d1e-7a40-9c11-2f6a8b3e4d51",
        "deployment_id": "0193a9c2-5d1e-7a40-9c11-2f6a8b3e4d52",
        "started_at": "2026-12-05T07:02:00.000000Z",
        "ended_at": null,
        "reason": "http_5xx",
        "status_code": 502,
        "ended_reason": null,
        "notified": true
      }
    ],
    "policy": { "failures_before_alert": 3, "successes_before_recovery": 2 }
  }
}
```

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `status` | `unknown`, `up`, `down`, `not_monitored` | `unknown` sampai ada pemeriksaan yang cukup. |
| `not_monitored_reason` | `sleeping`, `stopped`, `deploying`, `suspended`, `static_files`, `node_unsupported`, `no_recent_checks`, atau `null` | Diturunkan saat dibaca, keadaan project lebih dulu: ditangguhkan, tidur, deployment berjalan, lalu tidak berjalan (`stopped`, juga untuk crash, gagal, dan belum pernah di-deploy), lalu deployment aktif yang disajikan sebagai file statis tanpa container (`static_files`; probe uptime hanya untuk container di v1), lalu node tanpa capability `workload-probes`, lalu `no_recent_checks`. `null` kecuali `status` `not_monitored`. |
| `status_since`, `last_checked_at` | ISO 8601 atau `null` | `null` sebelum pemeriksaan pertama. |
| `consecutive_failures` | integer | |
| `last_failure` | objek atau `null` | Pemeriksaan gagal terakhir: `reason`, `status_code` (integer atau `null`), `checked_at`. |
| `downtime_seconds_7d` | integer | Jumlah detik insiden dalam 7 hari terakhir, termasuk yang masih terbuka; insiden yang mulai sebelum jendela hanya dihitung bagian di dalamnya. |
| `incidents` | array | Insiden 7 hari terakhir (masih terbuka, atau berakhir di dalam jendela), terbaru dulu, paling banyak 20. `notified` berarti email tidak menjawabnya terkirim. |
| `policy` | objek | Ambang turun dan naik yang berlaku. |

### Inspeksi

`POST /api/v1/app/projects/{project}/inspection` (owner atau member workspace; dibatasi `SAKALA_INSPECTION_RATE_LIMIT` per menit) menjawab `202` dengan `ProjectResource`. Hasilnya menyusul lewat `preview_status`. Inspeksi yang sedang berjalan atau sudah selesai untuk commit yang sama dipakai ulang; yang gagal, kedaluwarsa, atau dibatalkan dicoba lagi. Project yang ditangguhkan dijawab `409 PROJECT_SUSPENDED`.

`stack` ada pada `ProjectResource`, `CreateProjectResource`, dan daftar project, bernilai `null` sampai inspeksi berhasil:

| Field | Nilai | Keterangan |
| --- | --- | --- |
| `builder` | `dockerfile` atau `railpack` | Pilihan mode auto untuk direktori yang diinspeksi. |
| `provider` | string atau `null` | Provider pertama yang dideteksi railpack, misalnya `node`. |
| `framework` | string atau `null` | Dari `nodeSPAFramework` railpack, lalu `nodeRuntime` kecuali `node`, `bun`, dan `deno`. Selain itu `null`. |
| `package_manager` | string atau `null` | Dari lockfile yang ditemukan agent, lalu `metadata.nodePackageManager` railpack. |
| `monorepo` | object atau `null` | Ada bila root directory project adalah package workspace JavaScript, jadi build berjalan dari root workspace. `null` tanpa workspace dan untuk inspeksi oleh agent sebelum sakala-agent #113. Isinya di bawah. |

`monorepo` adalah objek `workspace` dari agent, dengan field yang selalu ada:

| Field | Nilai | Keterangan |
| --- | --- | --- |
| `manager` | `npm`, `pnpm`, `yarn`, atau `bun` | Package manager workspace. |
| `root_directory` | string | Root workspace relatif terhadap root repository, `.` untuk root repository. Ini konteks build. |
| `package_directory` | string | Root directory project, relatif terhadap root workspace. |
| `package_name` | string atau `null` | `name` di `package.json` package. |
| `build_command` | string atau `null` | Perintah build yang berjalan di root workspace, diturunkan dari script `build` package. `null` tanpa script `build`. |
| `start_command` | string atau `null` | Perintah start image. `null` bila hasil build disajikan sebagai situs statis, atau tidak ada script `start`. |
| `static_output_directory` | string atau `null` | Hasil build SPA Vite relatif terhadap root workspace, yang disajikan sebagai situs statis. |

Perintah di inspeksi adalah turunan dari script package, karena inspeksi tidak membawa `build_command` dan `start_command` project. Perintah yang benar-benar dipakai sebuah deployment ada di metadata event `deployment.workspace.detected` pada timeline deployment, dengan bentuk yang sama. Event itu tidak mengubah status (tetap `analyzing`).

#### Contoh environment dan petunjuk database

`inspection.env_example` dan `inspection.database_hint` selalu ada saat `preview_status` `succeeded`, supaya Console bisa menyarankan variabel yang belum diisi dan menawarkan database saat proyek disiapkan. Keduanya `null` untuk inspeksi oleh agent sebelum field ini (lihat [Agent API](AGENT_API.md#inspectproject)).

`env_example` berisi kunci dari file contoh environment di direktori yang diinspeksi, atau `null` bila tidak ada file seperti itu atau file-nya tidak bisa dibaca dengan aman. `.env` tidak pernah dibaca.

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `file` | string | Salah satu dari `.env.example`, `.env.sample`, `.env.dist`: yang pertama ditemukan. |
| `entries` | array | Paling banyak 200, urut seperti di file. Setiap item `{ key, example_value }`. |
| `entries[].key` | string | Nama variabel yang lolos aturan variabel proyek (`^[A-Z_][A-Z0-9_]*$`, paling panjang 128). Kunci lain dibuang, dan kunci yang berulang hanya diambil yang pertama. |
| `entries[].example_value` | string atau `null` | Nilai contoh, paling panjang 200 karakter. `null` bila kosong, multi-baris, atau terlihat seperti kredensial (agent membuangnya). Ini contoh dari repository, bukan rahasia, tetapi Console sebaiknya tidak mengisinya otomatis sebagai nilai. |
| `truncated` | boolean | `true` bila ada lebih banyak kunci dari yang dikirim. |

`database_hint` menjawab apakah proyek tampaknya butuh database:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `likely` | boolean | `true` bila `signals` tidak kosong. Dihitung ulang oleh API. |
| `engine` | string | `postgresql`, `mysql`, `sqlite`, atau `unknown`. Hanya petunjuk: database terkelola selalu PostgreSQL. |
| `signals` | array | Paling banyak 16 item `{ kind, file, name }`: `kind` string, `file` path relatif terhadap direktori yang diinspeksi, `name` string atau `null`. |
| `suggested_release_command` | string atau `null` | Hanya salah satu dari `php artisan migrate --force`, `python manage.py migrate`, `npx prisma migrate deploy`, `bin/rails db:migrate`, untuk dipakai sebagai `release_command` lewat `PATCH /projects/{project}`. |

| `kind` | `name` |
| --- | --- |
| `env_variable` | Kunci seperti `DATABASE_URL`, `DB_HOST`, atau `PGHOST` di `env_example`. |
| `laravel_migrations` | `null`; `file` adalah `database/migrations`. |
| `prisma_schema` | Provider `datasource`, misalnya `postgresql`. |
| `django_settings` | `DATABASES` atau `dj_database_url`. |
| `rails_database_config` | `adapter` pertama di `config/database.yml`, atau `null`. |
| `package_dependency` | Nama package, misalnya `pg` atau `@prisma/client`. |

Nilai `kind` stabil, tetapi agent boleh menambah jenis baru; API membuang jenis yang belum dikenalnya, dan Console mengabaikan jenis yang tidak dikenal. API tidak memercayai hasil agent: kunci, jumlah, panjang, `engine`, dan `suggested_release_command` diperiksa ulang saat disimpan dan saat dibaca, jadi nilai di luar aturan di atas tidak pernah sampai ke Console.

`null` berarti tidak diketahui, bukan tebakan. Output railpack mentah tetap di server. Field yang dibaca sudah dicocokkan dengan output `railpack info` sungguhan (`detectedProviders`, `metadata.nodeSPAFramework`, `metadata.nodeRuntime`, `metadata.nodePackageManager`); contohnya ada di `tests/Fixtures/railpack/`.

Inspeksi dijalankan pada `root_directory` project. Setelah direktori itu diganti, `stack` kembali `null` karena hasil lama menggambarkan folder lain, dan console perlu meminta inspeksi ulang. Commit yang sama dengan direktori berbeda dihitung sebagai inspeksi baru. Agent v0.2.0 mengabaikan field ini dan selalu menginspeksi root repository.

Filter `GET /api/v1/app/projects?filter=` menerima `7_days`, `30_days`, `90_days`, dan `all`. Tanpa `workspace_id`, daftar berisi project dari semua workspace pemanggil, jadi pengguna tanpa tim melihat daftar yang sama seperti sebelum workspace. Setiap item membawa `id`, `name`, dan `slug`, sama seperti di detail project. `workspace_id` membatasinya ke satu workspace dan dijawab `403` bila pemanggil bukan anggotanya.

`GET /api/v1/app/projects/domain-preview?name=` menjawab `{ "data": { "slug", "domain" } }` memakai generator yang sama dengan pembuatan project, termasuk suffix bentrok dan domain lingkungan. Hasilnya tidak dipesan, jadi domain akhir bisa berbeda bila ada yang mengambilnya lebih dulu. Nama yang dicadangkan dijawab `422` pada `name`.

### Menghapus Project

`DELETE /api/v1/app/projects/{project}` menjawab `204` dan project langsung hilang dari API (soft delete, kuota kembali). Bila node masih menyimpan container project, API membuat `StopProject` dengan `remove_images: true` yang menghapus route, container, dan image project di node. Itu berlaku untuk deployment aktif yang melayani, crash, atau tidur, dan juga untuk project yang suspend-nya sudah selesai: sleep menyimpan container walaupun `active_deployment_id` sudah kosong, jadi deployment `succeeded` terakhir yang terakhir kali di-sleep dan belum di-stop ikut dihapus. Purge memakai aturan yang sama saat mengirim ulang `StopProject`. Antrean yang belum diambil dibatalkan, dan attempt yang sedang berjalan diminta batal; bila tetap sukses, workload-nya ikut dihentikan.

`StopProject` tidak punya batas waktu. Saat node offline, workload tetap melayani sampai node itu kembali dan menerima command-nya, jadi penghapusan di API bukan bukti container sudah berhenti. Slug project yang dihapus tidak pernah dipakai ulang, jadi route lama tidak bisa melayani project baru.

Data project dihapus permanen `SAKALA_DELETED_PROJECT_RETENTION_DAYS` hari setelah dihapus (default 30 hari) oleh `projects:purge-deleted`, yang berjalan sekali sehari. Angka yang berlaku tersedia sebagai `deleted_project_retention_days` di `GET /api/v1/app/pilot-limits`, untuk console yang perlu menyebutkannya. Selama masa itu tidak ada endpoint untuk memulihkan project. Yang dihapus: baris project, deployment, log, event, agent command (termasuk salinan environment variable terenkripsi di payload `DeployProject`), environment variable, dan notifikasi project itu.

Kalau node belum menyelesaikan pekerjaannya saat masa itu habis, baris project menunggu node tersebut, karena baris itulah satu-satunya jalan untuk menyuruh node menghentikan container. Environment variable dan salinannya tetap dihapus tepat waktu, karena menghentikan container tidak membutuhkannya. `StopProject` yang gagal atau kedaluwarsa dikirim ulang sekali sehari. Node yang di-revoke tidak bisa menerima command lagi, jadi tidak menahan penghapusan; container di node itu harus dibereskan operator. Perintah ini mencatat jumlah project yang menunggu, dan log aplikasi menyebut ID-nya.

Yang sengaja tetap ada: slug di `retired_project_slugs`, supaya alamat lama tidak bisa diambil orang lain; `audit_events`, yang hanya berisi ID dan bukan isi project; `feedbacks` milik user, dengan `project_id` dan `deployment_id` menjadi `null`; dan `usage_signal_records`, yang punya retensi sendiri. Image hasil build di node juga tidak disentuh, karena itu urusan `CleanupRuntime`. Tidak ada secret per project yang disimpan di cache aplikasi, jadi tidak ada yang perlu dibersihkan di sana.

### Environment Variable

Semua anggota workspace membaca daftar variabel; menambah, mengubah, menghapus, dan membaca nilai secret lewat `GET .../value` hanya untuk owner dan member, jadi viewer tidak pernah melihat nilai secret. `POST` menerima `is_secret` (default `true`). `PATCH .../environment-variables/{id}` menerima `value` dan `is_secret`, keduanya opsional. `value` ada di response hanya untuk variabel non-secret; variabel secret tidak punya key itu dan tetap dibaca lewat `GET .../value`. `POST` dan `PATCH` menyertakan `redeploy_required`, karena deployment berjalan memakai nilai saat ia dibuat. Mengubah `is_secret` saja tidak mengubahnya, sedangkan menghapus variabel lalu menambahkannya lagi dengan nilai yang sama membuatnya kembali `false`.

Setiap `GET .../value` untuk variabel secret mencatat `environment_variable.value_revealed` di `audit_events` sebelum nilainya dikirim: pelaku, project, `variable_id`, `variable_name`, dan `by_project_owner` (`true` bila pembacanya owner atau member workspace project), tidak pernah nilainya. Bila catatan gagal ditulis, nilainya tidak dikirim. Alamat IP dan user agent hanya disimpan untuk admin yang membaca project dari workspace yang bukan miliknya. Variabel non-secret tidak dicatat, karena nilainya sudah ada di daftar.

`ProjectStatus` adalah status control plane dan terpisah dari runtime: `draft` (default) dan `active` (deployment pertama sukses) serta `suspended` (admin). Nilai `failed` masih ada di enum tetapi tidak pernah ditulis; kegagalan deploy hanya tampak di `runtime_status`.

## Project Control

Endpoint project control menyediakan kontrol runtime yang hanya dapat digunakan oleh admin tanpa melakukan operasi Docker atau Caddy secara langsung dari API. Satu-satunya aksi untuk anggota workspace adalah restart, yang memakai record dan bentuk response yang sama (`ProjectControlAction` `restart`); lihat [Restart](#restart). Operasi runtime dijalankan secara asynchronous oleh Agent melalui agent command yang bersifat durable.

### Stop vs Suspend

`Stop` menghentikan workload runtime yang sedang menjadi target pada sebuah project. Operasi ini tidak mengubah status control-plane project menjadi `Suspended`.

`Suspend` mengubah status control-plane project menjadi `Suspended` dan mencegah command yang dapat menjalankan atau mengekspos workload diproses untuk project tersebut. Jika project memiliki workload yang sedang berjalan, API membuat command `SleepProject` untuk Agent.

`Stop` dan `Suspend` merupakan operasi yang berbeda dan tidak boleh diperlakukan sebagai alias satu sama lain.

### Pemberitahuan dan Membuka Penangguhan

Suspend baru mengirim notifikasi `project_issue` ke owner dan member workspace project berisi `reason` apa adanya dan kontak `SAKALA_ABUSE_EMAIL`, dan selama `SAKALA_ABUSE_REPORTS_ENABLED` menyala juga ajakan mengajukan [banding](ABUSE.md#banding) dari halaman proyek, juga email bila `sakala.email_delivery_enabled` aktif. Notifikasi ini mengabaikan preferensi kategori, dan tidak dikirim ulang saat request diulang dengan `Idempotency-Key` yang sama. Karena `reason` sampai ke mereka, jangan menulis identitas pelapor di dalamnya.

Selama ditangguhkan, anggota workspace dan admin juga membaca alasannya dari `suspension` di `ProjectResource` dan `GET /api/v1/app/projects`. Pengguna lain tetap menerima `403` pada detail project, dan daftar project hanya berisi project dari workspace-nya.

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `reason` | string atau `null` | `reason` dari permintaan suspend terbaru, apa adanya. Teks ini ditulis admin dan markup di dalamnya tidak diubah, jadi tampilkan sebagai teks, jangan sebagai HTML. `null` bila catatan permintaannya tidak ada. |
| `suspended_at` | string ISO 8601 atau `null` | Waktu permintaan suspend terbaru diterima, bukan waktu workload berhenti. `null` bila catatan permintaannya tidak ada. |

`suspension` menjadi `null` begitu penangguhan dibuka. Catatannya tetap ada di `project_control_requests` untuk audit, dan `reason` dari unsuspend, stop, atau reconcile tidak pernah tampil di field ini.

`POST /api/v1/admin/projects/{project}/unsuspend` (admin, body `reason`) menjawab `202 ProjectControlResource`. Status menjadi `active` bila project pernah punya deployment `succeeded`, selain itu `draft`. Ditolak `409` bila project tidak `suspended` atau `SleepProject` masih berjalan, termasuk saat menunggu node yang offline. Idempotency sama dengan operasi control lain, audit event-nya `project.unsuspended`.

Sleep karena suspend menyimpan container di node. Bila project `stopped` dan container itu masih ada (deployment `succeeded` terakhir yang terakhir kali di-sleep, bukan di-stop) di node yang punya capability `idle-sleep`, unsuspend membuat satu `WakeProject` untuk node dan deployment itu dengan `request_context` `{ "reason": "unsuspended", "source": "unsuspend" }` atas nama admin, dan mencatat `project.wake_requested` dengan `source` `unsuspend`. Wake yang masih antre dari sebelum suspend dipakai ulang, bukan digandakan. `command` di response adalah wake itu, dan `runtime_status` tetap `stopped` sampai node melapor. Wake yang sukses membuat project `running` dan mengisi lagi `active_deployment_id` dengan deployment itu. Kuota container workspace tetap berlaku: bila sudah penuh, tidak ada wake, project tetap `stopped`, dan pemilik diberi tahu untuk men-deploy ulang setelah ada slot. Tanpa container yang tersimpan, API tidak menjalankan apa pun dan pemilik diberi tahu untuk men-deploy ulang.

`wake` di response (juga di metadata audit `project.unsuspended`, bersama `wake_command_id`) menjelaskan hasilnya. Untuk aksi control lain nilainya `null`.

| Nilai | Arti |
| --- | --- |
| `requested` | `WakeProject` dibuat; `command` berisi command itu. |
| `container_limit_reached` | Kuota container workspace penuh; project tetap `stopped`. |
| `node_cannot_wake` | Node yang menyimpan container tidak punya capability `idle-sleep`; project tetap `stopped`. |
| `nothing_to_wake` | Tidak ada container yang tersimpan (belum pernah deploy, atau sudah di-stop), atau project tidak `stopped` karena sleep suspend-nya gagal. |

### Response Asynchronous

Operasi stop dan suspend mengembalikan `202 Accepted` ketika request control-plane telah diterima.

`202 Accepted` tidak berarti operasi runtime telah selesai. Runtime state diperbarui setelah Agent melaporkan hasil eksekusi command.

Jika command stop atau sleep karena suspend berhasil, runtime state dari workload yang menjadi target berubah menjadi `Stopped` dan `active_deployment_id` dikosongkan. Sleep karena sepi berbeda; lihat [Tidur Otomatis](#tidur-otomatis).

Jika command gagal, control plane tidak boleh menganggap runtime telah berubah menjadi `Stopped`.

### Tanpa Live Workload

Suspend tetap valid meskipun project tidak memiliki live workload.

Dalam kondisi tersebut:

* status control-plane project diubah menjadi `Suspended`;
* tidak ada Agent command yang dibuat;
* API tidak melakukan operasi Docker atau Caddy.

Dengan demikian, suspend dapat berfungsi sebagai policy pada control plane tanpa bergantung pada keberadaan workload runtime saat ini.

Stop membutuhkan live workload yang dapat ditargetkan. Jika tidak terdapat live workload, operasi ditolak dengan `409 Conflict`.

### Deployment yang Masih Berjalan

Jika project di-suspend ketika terdapat deployment yang masih berjalan, deployment tersebut dapat selesai setelah request suspend diterima.

Jika deployment tersebut kemudian mencapai status `Succeeded`, control plane tetap mempertahankan project dalam status `Suspended` dan membuat command `SleepProject` yang menargetkan deployment yang baru selesai tersebut.

Runtime state project tetap `Running` sampai command sleep yang sesuai berhasil diselesaikan oleh Agent.

### Completion dan Failure

Penyelesaian Agent command menjadi sumber kebenaran untuk perubahan runtime state.

Jika command `StopProject` atau `SleepProject` karena suspend untuk workload yang masih menjadi target berhasil diselesaikan, runtime state project berubah menjadi `Stopped`. `SleepProject` dengan alasan `idle` dari sistem mengubahnya menjadi `sleeping` kecuali project sudah `suspended`.

Jika command gagal, runtime state tidak diubah menjadi `Stopped`.

Penyelesaian command yang sudah stale tidak boleh menimpa runtime state dari workload yang lebih baru.

### Idempotency

Request `Stop` dan `Suspend` yang mendukung idempotency menggunakan idempotency key sebagai identifier untuk satu operasi control-plane.

Untuk project control, identity request ditentukan oleh:

* `project`;
* `action` (`Stop` atau `Suspend`);
* actor yang melakukan request;
* `reason`.

Idempotency key yang sama untuk request dengan identity yang sama diperlakukan sebagai retry. Retry tidak membuat `ProjectControlRequest`, Agent command, atau audit event baru dan mengembalikan response context dari request sebelumnya.

Idempotency key yang sama tidak boleh digunakan kembali untuk request dengan identity berbeda. Jika key sudah digunakan untuk project, action, actor, atau reason yang berbeda, request ditolak dengan `409 Conflict`.

`ProjectControlRequest` menjadi durable record untuk idempotency project control. Agent command hanya dibuat ketika operasi membutuhkan pekerjaan runtime; karena itu, `Suspend` tanpa live workload tetap memiliki record idempotency meskipun tidak menghasilkan Agent command.

## Agent Node Control

`POST /api/agent/v1/agents/{agent}/drain` dan `POST /api/agent/v1/agents/{agent}/resume` (session Console `auth:web`, hanya admin) mengubah intent lifecycle sebuah runtime node dan membuat command `DrainNode`/`ResumeNode` dalam satu transaksi. Body `reason` (wajib, ≤ 500). Response `202 Accepted` dengan `AgentNodeControlResource` (`agent_node_id`, `status` yang dilaporkan, `desired_state`, dan `command{id,type,status}`); `202` berarti intent tersimpan, bukan node sudah drained/aktif — itu dilaporkan agent lewat heartbeat dan completion command.

Header `Idempotency-Key` opsional dengan semantik yang sama dengan project control: identitas request = node + action + actor + reason; key yang sama mengembalikan command yang sama tanpa record/audit baru, key yang dipakai ulang untuk identitas berbeda → `409`. `AgentNodeControlRequest` adalah record durable-nya. Ditolak `409` bila node tidak `active` (auth), sudah berada di desired state yang diminta, atau masih ada lifecycle command yang belum selesai.

`AgentResource` menyertakan `desired_state`, `protocol_version`, dan `last_seen_at` untuk admin.

`POST /api/agent/v1/agents/{agent}/cleanup` (session Console `auth:web`, admin) membuat `CleanupRuntime` dengan body `reason` dan `targets[]` (`stale_workspaces`, `stale_images`, `stale_routes`; distinct, minimal satu). Field `approved` dilarang dari client — API yang menuliskannya. `409` bila node tidak aktif/eligible atau cleanup lain masih berjalan.

## Project Reconciliation

`POST /api/v1/admin/projects/{project}/reconcile` (admin) membuat `ReconcileWorkload` untuk node yang melayani deployment `succeeded` terakhir. Body `reason`, `desired_state` (`running`|`stopped`|`missing`), dan `actions[]` (boleh kosong; nilai `restart_log_follower`, `cleanup_failed_candidate`, `restore_route`). Payload dikirim apa adanya — API tidak menyimpulkan aksi mutatif. Response `202` `ProjectControlResource`; `ProjectControlRequest` dengan action `reconcile` menjadi record idempotency (identitas = project + actor + reason + desired_state + actions). `409` untuk project suspended, tanpa workload terlayani, deployment yang masih berjalan, atau reconciliation yang masih berjalan. Bila deployment baru menjadi current sebelum agent mengklaim, command dibatalkan (`Cancelled`, `reconcile_target_superseded`) alih-alih dieksekusi terhadap workload lama.

Header `Idempotency-Key` pada semua operasi control (stop, suspend, reconcile, drain, resume, cleanup) ditolak `409` bila sudah dipakai command mana pun, bukan hanya oleh record control yang sama.

## Workspace

Setiap project dimiliki satu workspace. Setiap user punya tepat satu workspace pribadi (`type = personal`) yang dibuat bersama akunnya; user lama mendapatkannya lewat migrasi, dan project mereka pindah ke sana. `projects.user_id` tetap ada sebagai pembuat project. Tim adalah workspace `type = team` dengan anggota dalam peran:

| Peran | Boleh |
| --- | --- |
| `owner` | Semua yang boleh dilakukan member, ditambah mengganti nama dan menghapus tim, mengundang, mengubah peran, dan mengeluarkan anggota. |
| `member` | Membuat, men-deploy, membatalkan deployment, meminta inspeksi, mengubah, dan menghapus project tim, termasuk environment variable dan nilai secret. |
| `viewer` | Membaca project, deployment, event, dan log. Tidak pernah melihat nilai secret dan tidak pernah mengubah apa pun. |

Admin tetap punya semua kuasanya atas project. Pengguna di luar workspace menerima `403` generik tanpa `code` pada project dan workspace itu, sama seperti project orang lain sebelumnya; ID yang tidak ada menjadi `404`. Akses diperiksa ulang di setiap request HTTP, jadi anggota yang keluar atau dikeluarkan langsung kehilangan akses, sementara project tetap milik workspace.

Langganan realtime berbeda: channel privat `deployment.{id}` diotorisasi sekali, saat berlangganan lewat `/broadcasting/auth`, dan server realtime tidak memeriksa ulang di setiap event. Anggota yang dikeluarkan tetap menerima event dari langganan yang sudah terbuka sampai koneksinya tersambung ulang, lalu ditolak. Isinya sama dengan yang sudah bisa ia baca sebelum dikeluarkan, dan log sudah diredaksi.

Tim bisa mewajibkan verifikasi dua langkah. Anggota yang belum mengaktifkannya tetap anggota, tetapi isi workspace menjawab `403 WORKSPACE_TWO_FACTOR_REQUIRED` sampai ia mendaftar; hanya daftar dan detail workspace serta `leave` yang terbuka. Aturan lengkapnya di [Wajib di tim](AUTHENTICATION.md#wajib-di-tim).

Tim selalu punya setidaknya satu owner: pemilik terakhir tidak bisa keluar, dikeluarkan, atau diturunkan (`409 LAST_WORKSPACE_OWNER`). Keputusan itu diambil di bawah row lock workspace, juga saat menghapus akun, yang mengunci semua tim tempat akun itu menjadi owner sebelum menghitung ulang siapa pemilik lainnya, sehingga dua owner yang keluar bersamaan tidak bisa meninggalkan tim tanpa owner. Owner yang keluar, dikeluarkan, diturunkan, atau menghapus akunnya ikut mencabut undangan tertunda yang ia kirim (`workspace.invitation_revoked` dengan `reason`). Workspace pribadi tidak bisa diganti namanya, dihapus, ditinggalkan, atau diberi anggota (`409 WORKSPACE_IS_PERSONAL`).

Ruang peserta (`type = class_seat`, ADR-026) dibuat saat seseorang bergabung ke kelas: peserta menjadi `owner`, staf kelas menjadi `viewer`. Anggotanya hanya berubah lewat kelas: staf yang ditambah pengajar langsung menjadi `viewer` di semua ruang peserta kelas itu, dan staf yang dicabut, keluar dari host, dikeluarkan, atau (untuk pengajar) diturunkan menjadi `viewer` di host langsung kehilangan peran `viewer`-nya. Pengajar terakhir kelas ditolak `409 CLASSROOM_LAST_TEACHER`. Menghapus akun peserta ikut menghapus ruang pesertanya seperti workspace pribadi. `WorkspacePolicy` menolak ganti nama, hapus, kelola anggota, undangan, dan keluar untuk siapa pun (`403` generik), dan action-nya menolak lagi dengan `409 WORKSPACE_MANAGED_BY_CLASSROOM`. Ruang peserta tidak menghitung jatah tim. Lihat [Sakala Learn](LEARN.md).

| Endpoint | Siapa | Hasil |
| --- | --- | --- |
| `GET /api/v1/app/workspaces` | Pengguna | Workspace pemanggil, yang pribadi lebih dulu, masing-masing dengan `role` pemanggil, `projects_count`, dan `active_deployments_count`. |
| `POST /api/v1/app/workspaces` | Email terverifikasi | `201`. Body `name` (maks. 100) dan `slug` opsional (format username, maks. 50, unik; dibuat dari nama bila kosong). Pemanggil menjadi owner. |
| `GET /api/v1/app/workspaces/{workspace}` | Anggota | Workspace dengan `role` pemanggil. |
| `PATCH /api/v1/app/workspaces/{workspace}` | Owner tim | Body `name` (wajib bila `require_two_factor` tidak dikirim) dan `require_two_factor` (boolean). `slug` tidak berubah. |
| `DELETE /api/v1/app/workspaces/{workspace}` | Owner tim | `204`, hanya bila tidak ada project dan database (database yang sedang dihapus tidak dihitung); selain itu `409 WORKSPACE_NOT_EMPTY`. Project yang sudah dihapus menunggu purge tanpa workspace, dan environment variable-nya langsung dihapus. |
| `POST /api/v1/app/workspaces/{workspace}/leave` | Anggota tim | `204`. |
| `GET /api/v1/app/workspaces/{workspace}/members` | Anggota | `id` (ID keanggotaan), `role`, `joined_at`, `user` (`id`, `name`, `username`, `avatar_url`). `user.email` hanya untuk owner, begitu juga `user.two_factor_enabled` (boolean, tidak ada saat `SAKALA_TWO_FACTOR_ENABLED` mati); keduanya tidak pernah ada di ruang peserta (`class_seat`). |
| `PATCH /api/v1/app/workspaces/{workspace}/members/{member}` | Owner tim | Body `role`. |
| `DELETE /api/v1/app/workspaces/{workspace}/members/{member}` | Owner tim | `204`. Keanggotaan dari workspace lain dijawab `404`. |
| `GET /api/v1/app/workspaces/{workspace}/invitations` | Owner tim | Undangan yang masih tertunda, termasuk yang kedaluwarsa sampai dibersihkan. Yang sudah diterima, ditolak, atau dicabut tidak ikut. |
| `POST /api/v1/app/workspaces/{workspace}/invitations` | Owner tim | `201`. Body `email` dan `role`. Lihat "Undangan". |
| `DELETE /api/v1/app/workspaces/{workspace}/invitations/{invitation}` | Owner tim | `204`. Tautan di email langsung tidak berlaku dan menjawab `INVITATION_REVOKED`. Undangan yang sudah tidak tertunda dijawab `404`. |
| `GET /api/v1/app/workspace-invitations` | Pengguna | Undangan tertunda yang belum kedaluwarsa untuk email terverifikasi pemanggil. `workspace.requires_two_factor` sama dengan di detail undangan. |
| `GET /api/v1/app/workspace-invitations/{invitation}` | Pemegang tautan | Detail undangan tanpa alamat email. Query `token` opsional. Lihat "Membaca undangan". |
| `POST /api/v1/app/workspace-invitations/{invitation}/accept` | Penerima | `WorkspaceResource` dengan peran barunya. Body `token` opsional. |
| `POST /api/v1/app/workspace-invitations/{invitation}/decline` | Penerima | `204`. Body `token` opsional. |

`WorkspaceResource` berisi `id`, `name`, `slug`, `type`, `role` (peran pemanggil), `limit_profile` (`id`, `name`, atau `null` untuk default tipenya), `default_region` (region yang dipakai proyek dan database workspace ini bila tidak memilih sendiri, dari profil batas; `null` berarti region mana pun, termasuk untuk workspace tanpa profil), `requires_two_factor` (boolean, setelan tim; `false` untuk tipe lain), `you_comply` (boolean; `false` berarti isi workspace tertutup bagi pemanggil sampai ia mengaktifkan verifikasi dua langkah), `projects_count`, `active_deployments_count`, `classroom` (selalu ada: untuk ruang peserta `class_seat` kelasnya, `id`, `name`, `status`, `ends_at`; `null` untuk tipe lain, lihat [Menemukan kelas dari ruang peserta](LEARN.md#menemukan-kelas-dari-ruang-peserta)), dan `created_at`. Semua anggota, termasuk viewer, menerimanya.

### Membuat Tim

User dengan email terverifikasi boleh membuat tim (`403 EMAIL_VERIFICATION_REQUIRED` bila belum). Jumlah tim yang dimiliki dibatasi `SAKALA_MAX_OWNED_TEAMS_PER_USER` (default 2); `users.max_owned_teams` menaikkannya per user dan diatur lewat API admin. Yang dihitung adalah tim tempat user menjadi owner, di bawah row lock user, dan batas ini berlaku di setiap jalan menuju kepemilikan: membuat tim, menerima undangan owner, dan dijadikan owner oleh owner lain (`422 TEAM_LIMIT_EXCEEDED`). Dua request tidak bisa sama-sama lolos dari slot terakhir. Admin tidak dibatasi, sama seperti kuota project.

### Undangan

Owner mengundang alamat email dengan peran. API mengirim email lewat mailer yang sama dengan email akun, jadi endpoint ini dijawab `503 EMAIL_DELIVERY_UNAVAILABLE` saat pengiriman email mati, dan dibatasi `SAKALA_WORKSPACE_INVITATION_RATE_LIMIT` per jam per user. Email berisi tautan `SAKALA_CONSOLE_URL/workspace-invitations/{id}?token=...`; token hanya ada di email, dan baris undangan menyimpan hash SHA-256-nya. Undangan berlaku `SAKALA_WORKSPACE_INVITATION_TTL_HOURS` (default 168 jam). Mengundang alamat yang sama lagi mengganti undangan yang tertunda: token, masa berlaku, peran, dan emailnya baru, dan tautan lama menjawab `INVITATION_REVOKED`. Alamat milik anggota dijawab `409 ALREADY_WORKSPACE_MEMBER`.

Menerima, menolak, mencabut, atau mengganti undangan menutup barisnya (`status` menjadi `accepted`, `declined`, atau `revoked`, dengan `closed_at`), tidak menghapusnya, supaya pemegang tautan tahu kenapa tautannya tidak berlaku lagi. Setiap undangan, tertutup atau tidak, dihapus `workspaces:prune-invitations` (harian) setelah lewat `SAKALA_WORKSPACE_INVITATION_RETENTION_HOURS` (default 168 jam) dari masa berlakunya. Setelah itu tautannya menjawab `404`.

Akun yang sudah memakai alamat itu dengan email terverifikasi juga menerima notifikasi `workspace` berisi `invitation_id`, tanpa token, kecuali kategori `workspace` dimatikan. Email undangan selalu dikirim, karena email itulah undangannya. Undangan bisa diterima dengan dua cara:

- dengan `token` dari email, dari akun terverifikasi mana pun, karena tautan itu buktinya, seperti undangan email pada umumnya;
- tanpa token, oleh akun yang email terverifikasinya sama dengan alamat undangan.

Undangan sebagai `owner` lebih ketat: hanya akun yang email terverifikasinya sama dengan alamat undangan (tanpa membedakan huruf besar dan kecil) yang bisa menerimanya, dengan atau tanpa token. Tautan yang diteruskan ke orang lain tidak boleh menyerahkan tim; akun lain yang membawa token dijawab `403 INVITATION_EMAIL_MISMATCH`. Undangan `member` dan `viewer` tetap bisa diterima dengan token dari akun terverifikasi mana pun.

Membaca, menerima, dan menolak memeriksa dengan urutan yang sama:

1. Tanpa token yang benar (dibandingkan dalam waktu konstan) dan bukan alamat undangan yang terverifikasi: `404` dengan body yang sama persis seperti ID yang tidak ada, apa pun status undangannya. Pemegang token yang salah tidak bisa tahu undangan itu ada.
2. Akun yang belum terverifikasi: `403 EMAIL_VERIFICATION_REQUIRED`.
3. Sudah diterima, ditolak, atau dicabut: `409 INVITATION_ALREADY_ACCEPTED`, `INVITATION_DECLINED`, atau `INVITATION_REVOKED`.
4. Lewat masa berlaku: `409 INVITATION_EXPIRED`.

Setelah itu, menerima masih bisa dijawab `403 INVITATION_EMAIL_MISMATCH` (undangan `owner` dari akun lain), `409 ALREADY_WORKSPACE_MEMBER`, atau `422 TEAM_LIMIT_EXCEEDED` (undangan `owner`). Menerima atau menolak menutup undangan. Menolak undangan yang sudah kedaluwarsa kini dijawab `409 INVITATION_EXPIRED`, karena tidak ada lagi yang perlu ditolak.

#### Membaca undangan

`GET /api/v1/app/workspace-invitations/{invitation}?token=` dipakai halaman tautan undangan di Console, sehingga undangan tetap bisa dibuka walaupun dikirim ke alamat lain dan tidak muncul di daftar undangan akun itu. Endpoint ini memakai bukti dan urutan jawaban di atas, dan rate limit yang sama dengan menerima dan menolak (`SAKALA_ACCOUNT_SECURITY_RATE_LIMIT` per menit per user, dihitung bersama). Jawabannya `WorkspaceInvitationDetailsResource`:

| Field | Tipe | Arti |
| --- | --- | --- |
| `id` | string (UUID) | ID undangan. |
| `role` | `owner`, `member`, atau `viewer` | Peran yang ditawarkan. |
| `expires_at` | string (ISO 8601) | Batas waktu menerima. |
| `created_at` | string (ISO 8601) atau `null` | Waktu undangan dibuat. |
| `workspace` | object | `id`, `name`, `slug` tim, dan `requires_two_factor`: tim mewajibkan verifikasi dua langkah, jadi baru terbuka setelah penerimanya mengaktifkannya. |
| `invited_by` | object atau `null` | `id`, `name`, `username` pengundang; `null` bila akunnya sudah dihapus. |
| `restricted_to_invited_email` | boolean | `true` untuk undangan `owner`: hanya akun dengan alamat undangan yang terverifikasi yang bisa menerimanya. Alamatnya tidak pernah disertakan. |
| `can_accept` | boolean | Apakah akun ini bisa menerimanya sekarang. |
| `accept_error_code` | `INVITATION_EMAIL_MISMATCH`, `ALREADY_WORKSPACE_MEMBER`, `TEAM_LIMIT_EXCEEDED`, atau `null` | Kode yang akan dijawab bila akun ini menerima sekarang; `null` bila `can_accept` bernilai `true`. Menerima tetap memeriksa ulang di bawah row lock. |

### Batas Workspace

Batas dihitung per workspace, tidak pernah per anggota, dan datang dari profil batas (`limit_profiles`) yang dipasang admin ke workspace, atau profil "Kampus terverifikasi" yang dipasang verifikasi email kampus ke workspace pribadi (ADR-025, lihat [Verifikasi Email Kampus](CAMPUS_VERIFICATION.md)), atau profil ruang peserta yang dipasang saat bergabung ke kelas (sumber `classroom`, ADR-026, lihat [Sakala Learn](LEARN.md)). Ruang peserta tanpa profil, dan field profilnya yang `null`, memakai default ruang peserta (2 proyek, 1 container, 1 deployment, 256 MB, 500 milli CPU, 4 build per jam, tidur 10 menit, tanpa database, bucket, Valkey, custom domain, worker, atau jadwal), bukan default di bawah. `workspaces.limit_profile_source` mencatat sumbernya, dan profil admin selalu menang. Field profil yang `null`, termasuk lima field dasar, mengikuti default di bawah. Workspace tanpa profil memakai default tipenya:

| Batas | Workspace pribadi tanpa profil | Tim tanpa profil |
| --- | --- | --- |
| Jumlah project | `SAKALA_MAX_PROJECTS_PER_USER` (3) | `SAKALA_TEAM_MAX_PROJECTS` (2) |
| Container berjalan | `SAKALA_MAX_ACTIVE_CONTAINERS_PER_WORKSPACE`, bila kosong sama dengan jumlah project | `SAKALA_TEAM_MAX_ACTIVE_CONTAINERS` (2) |
| Deployment berjalan | `SAKALA_MAX_ACTIVE_DEPLOYMENTS_PER_USER` (2) | `SAKALA_TEAM_MAX_ACTIVE_DEPLOYMENTS` (1) |
| Memory per project | `SAKALA_MAX_CONTAINER_MEMORY_MB` (512) | `SAKALA_TEAM_MAX_CONTAINER_MEMORY_MB`, bila kosong sama dengan pribadi |
| CPU per project | `SAKALA_MAX_CONTAINER_CPU_MILLIS` (1000) | `SAKALA_TEAM_MAX_CONTAINER_CPU_MILLIS`, bila kosong sama dengan pribadi |
| Build per jam | `SAKALA_PROJECT_MAX_BUILDS_PER_HOUR` (20) | sama dengan pribadi |
| Tidur setelah sepi | `SAKALA_PROJECT_IDLE_SLEEP_MINUTES` (0, mati) | sama dengan pribadi |
| Replika per project | 1 | 1 |
| Database terkelola | `SAKALA_DATABASE_DEFAULT_MAX_COUNT` (2) | sama dengan pribadi |
| Total ukuran database | `SAKALA_DATABASE_DEFAULT_MAX_STORAGE_MB` (512 MB) | sama dengan pribadi |
| Bucket terkelola | `SAKALA_BUCKET_DEFAULT_MAX_COUNT` (0) | sama dengan pribadi |
| Total kuota bucket | `SAKALA_BUCKET_DEFAULT_MAX_STORAGE_MB` (0 MB) | sama dengan pribadi |
| Container worker berjalan | `SAKALA_WORKER_DEFAULT_MAX_CONTAINERS` (1) | sama dengan pribadi |
| Jadwal aktif | `SAKALA_SCHEDULE_DEFAULT_MAX_COUNT` (2) | sama dengan pribadi |
| Interval jadwal minimum | `SAKALA_SCHEDULE_DEFAULT_MIN_INTERVAL_MINUTES` (15 menit) | sama dengan pribadi |
| Run jadwal bersamaan | `SAKALA_SCHEDULE_DEFAULT_MAX_CONCURRENT_RUNS` (1) | sama dengan pribadi |

Empat batas ADR-022 di akhir tabel adalah opsi A yang diputuskan maintainer pada 24 November 2026 dan hanya berlaku selama fiturnya dinyalakan. Container worker juga dihitung sebagai container berjalan, jadi worker tidak pernah menambah kapasitas di luar `max_active_containers`; batasnya diperiksa saat deploy (worker container proyek lain yang melayani atau sedang di-deploy, ditambah milik deployment ini) dan saat wake. Run jadwal tidak dihitung sebagai container. Field profil `max_worker_containers` (0 sampai 100), `max_schedules` (0 sampai 1000), `min_schedule_interval_minutes` (1 sampai 1440), dan `max_concurrent_job_runs` (0 sampai 100) bernilai `null` untuk mengikuti default global; perubahannya diaudit seperti field profil lain.

Dengan default ini tidak ada yang berubah bagi user yang sudah ada, kecuali build per jam yang sekarang ditegakkan (lihat di bawah). Default tim sengaja kecil dan tidak mengikuti nilai pribadi, supaya membuat tim tidak menggandakan kuota; tim yang butuh lebih mendapat profil batas dari admin. Nilai env yang kosong memakai default di tabel. Container berjalan adalah jumlah replika project yang melayani (`active_deployment_id` terisi dan tidak `sleeping`) atau sedang di-deploy; project yang sedang di-deploy dihitung dengan replika terbanyak antara deployment aktif dan deployment yang berjalan. Batasnya berlaku saat men-deploy project yang belum melayani atau sedang tidur, saat redeploy dengan replika lebih banyak, dan saat membangunkan project (lihat [Replika](#replika)). `max_replicas` profil (1 sampai 10, atau `null`) mengatur replika terbanyak per project; `null` dan workspace tanpa profil berarti 1, jadi replika mati sampai admin mengizinkannya. `idle_sleep_minutes` profil (0 sampai 10080, atau `null`) mengatur jendela sepi: `null` mengikuti `SAKALA_PROJECT_IDLE_SLEEP_MINUTES`, `0` berarti project workspace itu tidak pernah ditidurkan, dan nilai lain menidurkannya setelah sekian menit, juga saat nilai global `0`. Default memory dan CPU tidak pernah melebihi batas profil. Batas deployment per project (`SAKALA_MAX_ACTIVE_DEPLOYMENTS_PER_PROJECT`) tetap global.

Build per jam membatasi berapa deployment yang mem-build image yang boleh dibuat workspace dalam 60 menit terakhir (jendela bergulir, bukan per jam kalender). Setiap deployment yang mem-build dihitung: deploy manual, redeploy, dan webhook `push`, apa pun statusnya, termasuk yang gagal atau dibatalkan. Deployment yang memakai ulang image deployment aktif tidak diperiksa dan tidak dihitung; yang jatuh ke build dihitung sejak saat itu tanpa diperiksa ulang (lihat [Redeploy tanpa build](#redeploy-tanpa-build)). Deployment milik project yang sudah dihapus tetap dihitung, jadi menghapus lalu membuat ulang project tidak mengosongkan jendela. Membangunkan atau me-restart project bukan deployment, jadi tidak dihitung. `max_builds_per_hour` profil (1 sampai 1000, atau `null`) mengatur batasnya; `null` dan workspace tanpa profil, pribadi maupun tim, mengikuti `SAKALA_PROJECT_MAX_BUILDS_PER_HOUR` (default 20, `0` berarti tanpa batas). Deploy yang melewatinya ditolak `422 BUILD_RATE_LIMIT_EXCEEDED` dengan `retry_after_seconds`: slot kosong lagi saat build tertua yang masih menahan batas keluar dari jendela. Bila admin menurunkan batas di bawah jumlah build yang sudah berjalan, yang ditunggu adalah build ke-(`current` − `limit` + 1) dari yang tertua. Pemeriksaannya berjalan di bawah row lock workspace, sama seperti container berjalan, jadi dua deploy bersamaan tidak bisa sama-sama memakai slot terakhir. Pengiriman ulang dengan `Idempotency-Key` yang sama tetap mengembalikan deployment yang sudah ada tanpa diperiksa lagi. Webhook `push` yang kena batas ini dilewati dan dilaporkan, tidak dicoba ulang (lihat [GitHub](#github)).

Membuat project mengunci baris user lalu baris workspace, dan membuat deployment mengunci baris workspace lalu baris project, sehingga dua request di workspace yang sama dihitung bergantian. Admin yang bertindak tidak dibatasi, sama seperti sebelumnya, termasuk oleh batas build per jam; deploy admin tetap ikut dihitung untuk deploy anggota berikutnya.

`POST /api/v1/app/projects` menerima `workspace_id` opsional; tanpa itu project masuk ke workspace pribadi pemanggil, jadi Console lama tetap bekerja. Workspace yang tidak ada atau bukan UUID dijawab `422`; workspace yang tidak boleh diisi pemanggil (viewer atau bukan anggota) dijawab `403`. `GET /api/v1/app/pilot-limits?workspace_id=` menjawab untuk workspace itu, atau workspace pribadi bila kosong. Field lamanya tetap, dengan `_per_user` berarti per workspace, ditambah `workspace_id`, `limit_profile`, `quotas.max_active_containers`, `quotas.current_active_containers_count` (jumlah replika, tanpa project yang `sleeping`), `quotas.max_replicas`, `quotas.max_builds_per_hour` (batas build per jam efektif, `null` berarti tanpa batas), `quotas.max_databases`, `quotas.current_databases_count`, `quotas.max_database_storage_mb`, `quotas.current_database_storage_bytes` (lihat [Database](#database)), `quotas.max_buckets`, `quotas.current_buckets_count`, `quotas.max_bucket_storage_mb`, `quotas.current_bucket_storage_mb`, `quotas.current_bucket_usage_bytes` (lihat [Bucket](#bucket)), `project_idle_sleep_minutes` (jendela sepi efektif, `0` berarti tidak pernah tidur), `databases.available` (lihat [Ketersediaan](#ketersediaan)), `buckets` (lihat [Ketersediaan bucket](#ketersediaan-bucket)), `quotas.max_worker_containers`, `quotas.current_worker_containers_count`, `quotas.max_schedules`, `quotas.current_schedules_count`, `quotas.min_schedule_interval_minutes`, `quotas.max_concurrent_job_runs`, `workers.enabled`, `schedules` (`enabled`, `default_timezone`, `default_timeout_seconds`, `max_timeout_seconds`, `start_deadline_minutes`), `quotas.max_valkeys`, `quotas.current_valkeys_count`, `quotas.max_valkey_memory_mb`, `quotas.current_valkey_memory_mb`, dan `valkeys` (lihat [Ketersediaan Valkey](#ketersediaan-valkey)); `runtime_defaults` dan `runtime_maximums` untuk memory dan CPU mengikuti profil.

### Pemakaian terhadap Batas

`GET /api/v1/app/workspaces/{workspace}/quotas` menjawab pemakaian saat ini terhadap batas workspace. Semua anggota boleh membacanya, termasuk viewer; admin memakai `GET /api/v1/admin/workspaces/{workspace}/quotas` dengan bentuk yang sama. Angkanya sama dengan `quotas` di `GET app/pilot-limits` dan dengan yang ditegakkan API; endpoint ini tidak bergantung pada [metering](USAGE_METERING.md). Bukan anggota `403`.

```json
{
  "data": {
    "workspace_id": "019b4a10-0000-7000-8000-000000000001",
    "warning_percent": 80,
    "quotas": [
      { "quota": "projects", "unit": "count", "used": 4, "limit": 5, "level": "warning", "resource": null },
      { "quota": "bucket_usage", "unit": "bytes", "used": null, "limit": 268435456, "level": null, "resource": { "id": "019b4a10-0000-7000-8000-000000000003", "name": "foto" } }
    ]
  }
}
```

| Field | Tipe | Isi |
| --- | --- | --- |
| `quota` | string | Lihat tabel berikutnya |
| `unit` | `count` atau `bytes` | Satuan `used` dan `limit` |
| `used` | integer atau `null` | `null`: bucket atau Valkey yang belum pernah diukur node-nya. Bukan nol |
| `limit` | integer atau `null` | `null`: tanpa batas. `0`: workspace ini tidak boleh punya |
| `level` | `warning`, `reached`, atau `null` | `warning` mulai `warning_percent` persen dari batas, `reached` di batas atau di atasnya. `null` di bawah itu, tanpa batas, atau tidak ada yang dipakai |
| `resource` | object atau `null` | `id` dan `name` bucket atau Valkey, hanya untuk `bucket_usage` dan `valkey_usage` |

| `quota` | Satuan | Yang dihitung |
| --- | --- | --- |
| `projects` | count | Project |
| `active_containers` | count | Container berjalan, worker termasuk |
| `worker_containers` | count | Container worker berjalan |
| `schedules` | count | Jadwal aktif |
| `custom_domains` | count | Custom domain |
| `active_deployments` | count | Deployment yang antre atau berjalan |
| `builds_per_hour` | count | Build dalam 60 menit terakhir. Batas kelas untuk ruang peserta tidak ikut |
| `databases`, `buckets`, `valkeys` | count | Resource terkelola |
| `database_storage` | bytes | Ukuran semua database |
| `bucket_allocation`, `valkey_allocation` | bytes | Yang dipesan, bukan yang terisi. Penuh di sini berarti tidak bisa membuat lagi |
| `bucket_usage`, `valkey_usage` | bytes | Isi satu bucket atau Valkey terhadap kuotanya sendiri |

Tiga belas kuota pertama milik workspace selalu ada, juga yang batasnya `0`. Jumlah run jadwal bersamaan (`max_concurrent_job_runs`) tidak ada di sini, karena run yang melewatinya hanya menunggu giliran. Setelah itu satu baris untuk setiap bucket, lalu setiap Valkey, yang sudah jadi.

### Akses GitHub untuk Project Tim

Project dari URL publik tidak memakai credential, jadi deploy-nya tetap berjalan walaupun pembuatnya keluar. Project dari GitHub App selalu bersandar pada satu orang yang masih bisa bertindak atas project:

| Workspace | Sandaran akses | Yang diperiksa |
| --- | --- | --- |
| Pribadi | Pemiliknya, seperti sebelumnya. | Masih terhubung ke installation dan masih bisa membaca repository dengan token GitHub-nya. |
| Tim | Owner atau member saat ini yang punya identitas GitHub tertaut dan terhubung ke installation project. Urutannya: pembuat project selama ia masih owner atau member, lalu owner yang paling lama, lalu member yang paling lama. | Pada installation di akun organisasi GitHub, orang itu hanya jangkar: token installation yang membaca repository, dan organisasi yang menentukan repository mana yang dilihat installation. Pada installation di akun GitHub pribadi, token orang itu juga harus masih bisa membaca repository. |

Bila tidak ada lagi orang yang memenuhi syarat, misalnya semua yang menghubungkan installation sudah keluar dari tim, aksesnya dianggap dicabut: deploy dijawab `409 REPOSITORY_ACCESS_REVOKED`, webhook `push` dilewati dengan alasan `repository_access_revoked`, dan lease credential ditolak `409`. Tim memulihkannya dengan menghubungkan installation lewat akun owner atau member yang masih ada. GitHub yang menolak mencetak token untuk repository yang sudah dikeluarkan dari installation juga membuat lease ditolak `409 repository_access_revoked`.

Aturan yang sama dipakai saat deploy manual, webhook `push`, dan lease credential agent.

### Menghapus Akun dan Tim

Menghapus akun menghapus workspace pribadi dan project-nya seperti sebelumnya, juga ruang peserta kelas yang dimilikinya dengan cara yang sama (ADR-026; keanggotaan kelasnya menjadi `ended` tanpa NIM), semua keanggotaannya, dan undangan tertunda yang dikirimnya. Tim yang dimiliki sendirian ikut dihapus bila kosong; bila masih punya project, penghapusan ditolak `409 LAST_WORKSPACE_OWNER` dengan daftar tim itu, sebelum apa pun dihapus. Project tim yang dibuat akun itu tetap milik timnya dengan `user_id` kosong. Lihat [Menghapus Akun](AUTHENTICATION.md#menghapus-akun).

### Audit

Perubahan dicatat di `audit_events` dengan subject workspace, hanya berisi ID dan peran, tanpa email atau nama: `workspace.created`, `workspace.renamed`, `workspace.deleted`, `workspace.member_joined`, `workspace.member_left`, `workspace.member_removed`, `workspace.member_role_changed`, `workspace.invitation_created`, `workspace.invitation_revoked`, `workspace.invitation_declined`, `workspace.two_factor_requirement_enabled`, `workspace.two_factor_requirement_disabled`, dan `workspace.limit_profile_changed`.

## Database

Database PostgreSQL terkelola mengikuti ADR-020: database milik workspace (pribadi atau tim), tinggal di instance PostgreSQL bersama milik satu node database per region, dan dipasang ke nol, satu, atau beberapa proyek di workspace yang sama. Database bisa dibuat tanpa proyek dan tetap ada saat proyek yang memakainya dihapus. Node database adalah node agent yang mengiklankan capability `managed-postgres` (lihat [Agent API](AGENT_API.md#perintah-database)).

### Endpoint

Semua endpoint berada di `/api/v1/app/workspaces/{workspace}/databases` dan memakai sesi Console. Peran mengikuti peran workspace, sama seperti project: semua anggota membaca, owner dan member mengubah, hanya owner yang membaca kredensial. Admin tetap punya semua kuasa, dan tidak dibatasi kuota jumlah database, sama seperti kuota project. Pengguna di luar workspace menerima `403` generik; database atau proyek milik workspace lain menerima `404`.

| Endpoint | Owner | Member | Viewer | Admin | Hasil |
| --- | --- | --- | --- | --- | --- |
| `GET .../databases` | ya | ya | ya | ya | Database workspace, terbaru dulu, tanpa pagination (jumlahnya dibatasi kuota). |
| `POST .../databases` | ya | ya | `403` | ya | `201`. Body `name` (wajib tanpa `project_id`, paling panjang 100, unik di antara database workspace yang masih ada), `region` opsional (format region, `null` memakai `default_region` profil workspace, atau region mana pun bila kosong), `project_id` opsional (uuid atau `null`), dan `deploy_when_ready` opsional (boolean; `true` hanya bersama `project_id`). Status awal `provisioning`. Lihat "Membuat Database untuk Proyek". Butuh persetujuan dokumen terbaru (`403 LEGAL_ACCEPTANCE_REQUIRED`). |
| `GET .../databases/{database}` | ya | ya | ya | ya | Satu database. |
| `PATCH .../databases/{database}` | ya | ya | `403` | ya | Body `name`. Nama di node tidak pernah berubah. |
| `DELETE .../databases/{database}` | ya | ya | `403` | ya | `202` dengan status `deleting`, lalu hilang dari API setelah node menghapusnya. Lihat "Menghapus". |
| `POST .../databases/{database}/attachments/{project}` | ya | ya | `403` | ya | `201` dengan `DatabaseAttachmentResource`, atau `200` bila sudah terpasang. Lihat "Memasang ke Proyek". |
| `DELETE .../databases/{database}/attachments/{project}` | ya | ya | `403` | ya | `204`. Data tetap ada. `404` bila tidak terpasang. |
| `GET .../databases/{database}/credentials` | ya | `403` | `403` | ya | Kredensial, `Cache-Control: no-store`, diaudit. Lihat "Kredensial". |
| `POST .../databases/{database}/rotate-password` | ya | ya | `403` | ya | `202`. Body `redeploy_attached` opsional. Lihat "Rotasi Password". |
| `POST .../databases/{database}/extensions` | ya | ya | `403` | ya | `202`. Body `extension`. Lihat "Extension". |

Memasang, melepas, dan membuat database dengan `project_id` juga memeriksa hak mengubah proyek itu, yang di workspace yang sama berarti owner atau member.

`DatabaseResource` berisi `id`, `name`, `engine` (`postgresql`), `status`, `region` (region node database, `null` bila node itu tidak punya region), `size_bytes` dan `size_checked_at` (dari pembacaan ukuran terakhir node database, `null` sampai node melaporkan; database kosong sekitar 7,5 MiB karena katalog sistem ikut terhitung), `projects` (proyek yang terpasang: `id`, `name`, `slug`, urut nama), `connection`, `last_failure`, `password_rotation` (lihat "Rotasi Password"), `created_at`, dan `updated_at`.

`connection` berisi `host`, `port`, `database`, dan `username`: nilai yang sama dengan `DB_HOST`, `DB_PORT`, `DB_DATABASE`, dan `DB_USERNAME` di proyek yang terpasang. Semua yang boleh melihat database menerimanya, termasuk viewer, karena nilai ini bukan rahasia dan host-nya ada di jaringan privat node database yang hanya terjangkau dari workload Sakala. `connection` bernilai `null` kecuali status `ready` atau `locked` dan node database sudah melaporkan alamatnya. Password dan `DATABASE_URL` tetap hanya di endpoint kredensial.

`last_failure` terisi selama permintaan terbaru ke node database untuk database itu gagal atau kedaluwarsa, dan `null` begitu ada permintaan baru, entah berjalan atau sukses:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `command` | string | Command agent yang gagal, misalnya `CreateDatabase` atau `InstallDatabaseExtension`. |
| `code` | string | Kode dari agent atau control plane. Lihat tabel di bawah. |
| `user_fixable` | boolean | `true` hanya bila pengguna bisa memperbaikinya sendiri. |
| `summary` | string | Penjelasan berbahasa Indonesia. |
| `failed_at` | string ISO 8601 atau `null` | Waktu gagal. |

| `code` | Bisa diperbaiki pengguna | Arti |
| --- | --- | --- |
| `database_extension_not_allowed` | ya | Extension di luar daftar yang diizinkan. API sudah menolaknya lebih awal, jadi kode ini praktis tidak muncul. |
| `database_extension_unavailable` | tidak | Extension diizinkan tetapi belum terpasang di server database, misalnya `vector`. Urusan operator. |
| `database_admin_unavailable` | tidak | Agent tidak bisa menghubungi instance. Aman diulang nanti. |
| `database_not_found`, `database_conflict`, `database_operation_failed` | tidak | Keadaan di node tidak sesuai, atau PostgreSQL menolak statement. Operator perlu memeriksa. |
| `database_name_invalid`, `database_password_invalid`, `invalid_runtime_command`, `unsupported_runtime_command` | tidak | Bug di API atau penempatan; seharusnya tidak pernah muncul. |
| `command_lease_expired`, `command_expired` | tidak | Node tidak menyelesaikan permintaan tepat waktu. | Nama database dan role di node, password, dan node-nya tidak pernah ada di resource ini.

| `status` | Arti |
| --- | --- |
| `provisioning` | Menunggu atau sedang dibuat oleh node database. |
| `ready` | Sudah dibuat dan menerima koneksi. |
| `failed` | Pembuatan gagal atau kedaluwarsa. Tidak bisa dipakai; hapus lalu buat lagi. |
| `deleting` | Menunggu atau sedang dihapus oleh node. |
| `locked` | Penyimpanan database workspace mencapai kuota: node membuat role database itu `NOLOGIN` dan mengakhiri sesinya, jadi aplikasi tidak bisa terhubung sampai pemakaiannya turun atau kuotanya naik. Backup malam tetap berjalan, karena sesi superuser tidak terkena. |

`deleted` hanya ada di baris yang sudah di-soft delete dan tidak pernah terlihat lewat API.

### Ketersediaan

`databases.available` di `GET app/pilot-limits` bernilai `true` selama ada setidaknya satu node yang online, boleh menerima `CreateDatabase` (capability `managed-postgres`, kelayakan yang sama dengan penempatan), dan pada pembacaan terakhirnya melaporkan `metadata.database.available: true`. Instalasi tanpa server database, node database yang offline atau di-drain, dan instance yang tidak menjawab membuatnya `false`; node yang belum pernah melaporkan `available` juga belum dihitung. Nilai ini dipakai Console untuk menyembunyikan tombol buat database dan menjelaskan bahwa database terkelola belum tersedia. API tidak menolak pembuatan database tanpa proyek karenanya (penempatan tetap mengikuti aturan di bawah), dan database yang sudah ada tetap tampil. Pembuatan untuk proyek (`project_id`) ditolak `409 DATABASE_UNAVAILABLE` selama nilainya `false`, karena proyek yang menunggu deployment pertamanya tidak boleh tertahan di belakang instance yang diketahui mati. Dihitung setiap request tanpa cache.

### Penempatan

Database ditempatkan saat dibuat di node ber-capability `managed-postgres` pada region yang diminta (`AgentNodeSchedulerService::selectDatabaseNode()`). Dari node yang online dan eligible, yang menampung database paling sedikit menang, lalu heartbeat paling baru. Bila tidak ada yang online, node region itu yang diizinkan menerima pekerjaan dan terakhir mengiklankan capability tetap dipilih, dan database menunggunya seperti deployment menunggu node-nya. Tanpa node seperti itu sama sekali, pembuatan ditolak `409 DATABASE_REGION_UNAVAILABLE`. Database tidak pernah pindah node, dan `region`-nya adalah region efektif node itu saat dibuat.

Nama database dan role di node acak dan berbeda satu sama lain (masing-masing `p_` diikuti 20 huruf kecil dan angka; agent menerima `^p_[a-z0-9]{16,40}$` dan menolak role yang sudah memiliki database lain), tidak pernah diturunkan dari nama yang diketik orang dan tidak pernah dipakai ulang, karena penyewa lain di instance yang sama bisa melihat daftar nama. Password terdiri dari 40 huruf dan angka (agent menerima 24 sampai 128 karakter ASCII yang bisa dicetak), dan tetap di-encode di `DATABASE_URL`.

Node yang melaporkan `metadata.database.available: false` (instance-nya tidak menjawab agent) didahulukan paling akhir, tetapi tetap bisa dipilih bila hanya itu yang ada; pembuatannya lalu bisa gagal dengan `database_admin_unavailable`.

### Memasang ke Proyek

Proyek menerima variabel koneksi dari deployment berikutnya. Variabel ini tidak disimpan sebagai environment variable proyek; API menyusunnya saat deployment dibuat dan menyimpannya terenkripsi di payload `DeployProject`, seperti variabel lain:

| Variabel | Isi |
| --- | --- |
| `DATABASE_URL` | `postgresql://<username>:<password>@<host>:<port>/<database>?sslmode=require`. Host IPv6 ditulis dalam kurung siku. |
| `DB_CONNECTION` | `pgsql` |
| `DB_HOST`, `DB_PORT` | Alamat instance seperti dicapai node runtime, dari `metadata.database.endpoint` heartbeat node database. |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Nama database, role, dan password di node. |

Environment variable proyek dengan nama yang sama menang, per nama: proyek yang mengisi `DB_HOST` sendiri tetap menerima `DB_PASSWORD` dari database. `databases[].overridden_variables` di `ProjectResource` menyebut nama-nama itu. Nilai yang disuntik ikut diredaksi dari log deployment dan laporan command.

Aturan memasang:

* Proyek dan database harus satu workspace; selain itu `404`.
* Satu proyek memakai satu database pada satu waktu, karena nama variabelnya tetap: `409 PROJECT_DATABASE_ALREADY_ATTACHED`. Satu database boleh dipasang ke beberapa proyek, dan `CONNECTION LIMIT` database (5) berlaku bersama untuk semua replika semua proyek itu, termasuk sesi superuser: backup yang sedang berjalan memakai satu dari lima.
* Database harus `ready`: `locked` dijawab `409 DATABASE_LOCKED`, `provisioning`, `failed`, dan `deleting` dijawab `409 DATABASE_NOT_READY`. Database yang masih dibuat hanya terpasang lewat pembuatan untuk proyek ("Membuat Database untuk Proyek").
* Region proyek, yaitu region node yang melayani deployment `succeeded` terakhirnya, atau bila belum ada, region yang harus ditempatinya (`region` proyek, lalu `default_region` profil), harus sama dengan region database: `409 DATABASE_CROSS_REGION_UNSUPPORTED` sampai ada jaringan privat antar region. Region yang tidak diketahui di salah satu sisi tidak memblokir. Mengganti region proyek setelah dipasang tidak diperiksa ulang.

Memasang, melepas, dan rotasi password yang sukses mengubah fingerprint deploy proyek (`projects.database_fingerprint`), jadi `redeploy_required` menjadi `true` sampai deployment berikutnya; melepas database yang baru dipasang mengembalikannya ke `false`. Alamat node database tidak termasuk fingerprint: alamat itu dibaca dari heartbeat saat deployment dibuat. Bila node database belum pernah melaporkan alamatnya, deploy proyek yang database-nya terpasang ditolak `409 DATABASE_ENDPOINT_UNAVAILABLE`, dan push webhook dilewati dengan `reason` `database_endpoint_unavailable`, supaya aplikasi tidak berjalan tanpa database-nya. Menghapus proyek melepas database-nya (audit `database.detached` dengan `reason` `project_deleted`); database-nya tetap ada.

### Membuat Database untuk Proyek

`POST .../databases` dengan `project_id` membuat database dan langsung memasangnya ke proyek itu dalam satu transaksi: baris database, command `CreateDatabase`, baris attachment, fingerprint proyek, dan audit tersimpan bersama atau tidak sama sekali. Ini satu-satunya cara memasang database yang masih `provisioning`. Kunci diambil berurutan: workspace, lalu proyek, sama seperti deployment. Aturannya:

* Proyek harus milik workspace yang sama dan masih ada; selain itu `404`. Pemanggil harus boleh mengubah proyek itu (owner atau member, atau admin); viewer menerima `403`.
* Proyek belum memakai database: `409 PROJECT_DATABASE_ALREADY_ATTACHED`.
* `name` boleh kosong: dipakai nama proyek, ditambah ` 2`, ` 3`, dan seterusnya bila sudah dipakai database lain di workspace yang masih ada, dan dipotong supaya tetap paling panjang 100 karakter.
* `region` kosong atau `null` memakai region proyek (region node deployment `succeeded` terakhirnya, lalu `region` proyek), lalu `default_region` profil workspace. `region` yang diisi dan berbeda dari region proyek yang diketahui dijawab `409 DATABASE_CROSS_REGION_UNSUPPORTED`.
* Selama `databases.available` `false` dijawab `409 DATABASE_UNAVAILABLE`, tanpa field tambahan.
* Kuota sama persis dengan pembuatan biasa (`DATABASE_LIMIT_EXCEEDED`, `DATABASE_STORAGE_LIMIT_EXCEEDED`, `DATABASE_REGION_UNAVAILABLE`), diperiksa di bawah row lock workspace.

Selama database terpasang masih `provisioning` atau `failed`, membuat deployment untuk proyek itu (manual atau push webhook) ditolak `409 DATABASE_NOT_READY` dengan `status`, karena aplikasi akan berjalan tanpa database-nya. Push webhook dilewati dengan `reason` `database_not_ready`, dicatat di audit `project.auto_deploy_skipped`, dan owner serta member mendapat notifikasi `project_issue`, sama seperti `database_endpoint_unavailable`. Database `ready` dan `locked` tidak menahan deployment. Database yang `failed` perlu dilepas dulu sebelum proyek bisa di-deploy lagi.

#### Deploy setelah database siap

`deploy_when_ready: true` (boolean, default `false`; `true` tanpa `project_id` atau nilai bukan boolean dijawab `422`) mencatat di attachment bahwa pemanggil ingin proyek di-deploy begitu database siap (audit `database.project_deploy_requested`). Saat node melaporkan `CreateDatabase` sukses, job antrean membuat deployment lewat jalur deploy biasa, atas nama orang yang meminta, dari head branch proyek, dengan `trigger` `database_ready` dan semua batas yang berlaku. Laporan node tidak menunggu GitHub. Setiap permintaan diselesaikan sekali: idempotency key deployment-nya per attachment (`database-ready:{id attachment}`), jadi job yang berjalan dua kali tidak membuat deployment kedua. Hasilnya dicatat di audit `database.project_deploy_started` (dengan `deployment_id`) atau `database.project_deploy_skipped` (dengan `reason`).

Bila pembuatan database gagal atau kedaluwarsa, permintaan diselesaikan sebagai dilewati dengan `database_provisioning_failed`, dan orang yang meminta mendapat notifikasi in-app `project_issue` ("Database gagal dibuat") selama ia masih owner atau member; bila tidak lagi, owner dan member workspace yang mendapatkannya. Melepas database sebelum siap menghapus permintaannya bersama attachment, jadi tidak ada yang di-deploy.

`databases[].deploy_when_ready` di `ProjectResource` menunjukkan permintaan itu, atau `null` bila tidak ada:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `status` | string | `waiting` selama database dibuat, `started` setelah deployment dibuat, `skipped` bila tidak ada deployment. |
| `requested_at` | string ISO 8601 | Waktu permintaan. |
| `deployment_id` | string atau `null` | Deployment yang dibuat; hanya saat `started`. |
| `skipped_reason` | string atau `null` | Hanya saat `skipped`: nilai yang sama dengan `skipped_reason` di "Rotasi Password" (kecuali `no_active_deployment`), ditambah `database_provisioning_failed`. |

Console cukup memeriksa ulang proyek selama `status` `waiting`.

### Kredensial

`GET .../credentials` menjawab `host`, `port`, `database`, `username`, `password`, `url` (sama dengan `DATABASE_URL`), dan `sslmode` (selalu `require`). `host`, `port`, dan `url` bernilai `null` selama node database belum melaporkan alamatnya. Database yang tidak `ready` atau `locked` dijawab `409 DATABASE_NOT_READY`.

Hanya owner workspace dan admin yang boleh membaca; `host`, `port`, `database`, dan `username` tanpa password juga ada di `connection` pada `DatabaseResource` untuk semua anggota. Ini menjauhkan password dari layar member dan viewer, bukan batas keamanan: member tetap bisa memasang database ke proyek, dan kode yang mereka deploy menerima variabel koneksinya. Setiap pembacaan mencatat `database.credentials_viewed` sebelum password dikirim, tanpa password; bila catatan gagal ditulis, password tidak dikirim. Alamat IP dan user agent hanya disimpan untuk admin yang bukan anggota workspace itu.

### Rotasi Password

`POST .../rotate-password` membuat `RotateDatabasePassword` dengan password baru untuk node database dan menjawab `202` dengan `password_rotation.status` `pending`. Node langsung mengganti password begitu menjalankan permintaan itu, biasanya dalam beberapa detik, dan password lama berhenti diterima saat itu juga, karena password yang bocor harus segera tidak berlaku. Container yang sedang berjalan masih membawa password lama, jadi aplikasi yang terpasang tidak bisa membuka koneksi baru sampai di-deploy ulang. API menyimpan password baru saat node melaporkan sukses; sebelum itu password lama yang tersimpan dan disuntikkan. Setelah itu semua proyek yang terpasang menunjukkan `redeploy_required`. Rotasi yang gagal mempertahankan password lama. Rotasi kedua selagi yang pertama belum selesai dijawab `409 DATABASE_BUSY`. Database `locked` tetap bisa dirotasi.

Body `redeploy_attached` (boolean, opsional, default `false`; nilai lain `422`) meminta API men-deploy ulang proyek yang terpasang begitu node melaporkan sukses. Setiap proyek yang punya deployment aktif mendapat deployment baru lewat jalur deploy biasa, atas nama orang yang meminta rotasi, dengan `trigger` `database_password_rotated`, dari commit yang sedang live (atau head branch bila branch proyek sudah diganti sejak deployment itu), dan dengan semua batas yang berlaku. Karena commit dan setelan build-nya sama, deploy ulang ini biasanya memakai ulang image yang live tanpa build (lihat [Redeploy tanpa build](#redeploy-tanpa-build)), jadi aplikasi cepat tersambung lagi dengan password baru. Deployment itu dibuat oleh job antrean setelah laporan node tersimpan, jadi laporan node tidak menunggu GitHub. Proyek yang tidak bisa di-deploy ulang dilewati dengan alasan dan tetap menunjukkan `redeploy_required`; rotasinya tetap selesai. Notifikasi dan email deployment mengikuti aturan biasa. Hasilnya dicatat di audit `database.password_rotation_redeploys_queued`.

`password_rotation` di `DatabaseResource` menggambarkan rotasi terbaru, atau `null` bila password belum pernah dirotasi:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `status` | string | `pending` selama node belum melapor (password lama bisa jadi sudah tidak diterima), `completed` setelah node melaporkan sukses, `failed` bila node gagal atau tidak selesai tepat waktu (password lama tetap berlaku; alasannya di `last_failure`). |
| `requested_at` | string ISO 8601 | Waktu rotasi diminta. |
| `completed_at` | string ISO 8601 atau `null` | Hanya terisi saat `completed`. |
| `failed_at` | string ISO 8601 atau `null` | Hanya terisi saat `failed`. |
| `redeploy_attached` | boolean | Nilai yang diminta saat rotasi. Rotasi sebelum field ini ada bernilai `false`. |
| `redeploys` | array atau `null` | `null` sampai API selesai mengantrekan deploy ulang setelah `completed`, dan selalu `null` tanpa `redeploy_attached`. Setelah itu satu item per proyek yang terpasang saat itu: `project_id` (string), `deployment_id` (string deployment yang diantrekan, atau `null`), dan `skipped_reason` (string atau `null`, terisi bila tidak ada deployment). |

| `skipped_reason` | Arti |
| --- | --- |
| `no_active_deployment` | Proyek belum pernah di-deploy atau sedang dihentikan; deployment berikutnya otomatis memakai password baru. |
| `requester_cannot_deploy` | Akun yang meminta rotasi (atau deploy setelah database siap) sudah tidak ada atau tidak lagi boleh men-deploy proyek itu. |
| `legal_acceptance_required` | Akun itu harus menyetujui syarat terbaru dulu. |
| `project_suspended` | Proyek ditangguhkan. |
| `active_deployment_limit`, `active_container_limit`, `build_rate_limit` | Batas workspace atau proyek tercapai, misalnya karena deployment yang diantrekan sebelum rotasi masih berjalan. |
| `repository_access_revoked`, `database_endpoint_unavailable`, `release_command_unsupported` | Sama artinya dengan error deploy bernama sama. |
| `database_not_ready`, `bucket_endpoint_unavailable`, `bucket_not_ready`, `bucket_key_rotating`, `valkey_not_ready`, `valkey_password_rotating`, `valkey_node_mismatch` | Proyek juga memakai database, bucket, atau Valkey yang belum bisa dipakai, sama artinya dengan error deploy `DATABASE_NOT_READY`, `BUCKET_ENDPOINT_UNAVAILABLE`, `BUCKET_NOT_READY`, `BUCKET_KEY_ROTATING`, `VALKEY_NOT_READY`, `VALKEY_PASSWORD_ROTATING`, dan `VALKEY_NODE_MISMATCH`. Daftar ini dipakai bersama oleh rotasi password database, rotasi key bucket, dan rotasi password Valkey. |
| `failed` | Kesalahan lain, misalnya GitHub tidak menjawab; dilaporkan ke error tracker. |
| `database_provisioning_failed` | Hanya untuk `deploy_when_ready`: pembuatan database gagal atau kedaluwarsa. |

Console cukup memeriksa ulang database selama `status` `pending`, atau selama `completed` dengan `redeploy_attached` dan `redeploys` masih `null`.

### Extension

`POST .../extensions` dengan body `extension`, salah satu dari `pgcrypto`, `citext`, `pg_trgm`, `unaccent`, `hstore`, dan `vector` (pgvector), meminta node database memasangnya di schema `public` database itu sebagai superuser, karena `vector` tidak ditandai trusted oleh PostgreSQL. Nilai lain dijawab `422` pada `extension`. Jawabannya `202` dengan `DatabaseResource`. Database harus `ready` atau `locked` (superuser tetap bisa terhubung ke database yang terkunci); selain itu `409 DATABASE_NOT_READY`. Permintaan yang sama selagi pemasangan sebelumnya masih berjalan tidak membuat command baru, dan memasang extension yang sudah ada tetap sukses. Hasilnya dicatat di audit (`database.extension_installed` atau `database.extension_install_failed`), dan kegagalannya tampil di `last_failure`, misalnya `database_extension_unavailable` bila server database belum memasang pgvector. Extension di luar daftar ini, termasuk PostGIS, belum tersedia.

### Menghapus

Database yang masih terpasang ke proyek tidak bisa dihapus (`409 DATABASE_IN_USE` dengan daftar proyeknya), supaya aplikasi yang berjalan tidak kehilangan datanya tanpa sengaja. Selain itu status menjadi `deleting` dan API membuat `DropDatabase`; setelah node melaporkan sukses, baris di-soft delete, password-nya dikosongkan, dan salinan password di payload command dihapus. Mengulang selagi drop masih berjalan tidak membuat apa pun. Drop yang gagal membiarkan status `deleting`, dan menghapus lagi mengirim drop baru. Database `failed` juga dikirim drop, karena pembuatannya bisa gagal di tengah jalan.

Database `provisioning` yang `CreateDatabase`-nya belum diambil node langsung dihapus: command-nya dibatalkan dan tidak ada yang dikirim ke node. Bila node sudah mengambilnya, dijawab `409 DATABASE_BUSY` sampai pembuatan selesai.

Menghapus tim membutuhkan database-nya dihapus lebih dulu (`409 WORKSPACE_NOT_EMPTY` dengan `databases`); database yang sedang dihapus tidak menahan tim, dan drop-nya selesai tanpa workspace. Menghapus akun meminta drop untuk semua database workspace pribadinya, dan pemilik tunggal tim yang masih punya database menerima `409 LAST_WORKSPACE_OWNER`. Database yang sedang dibuat node membuat penghapusan akun dijawab `409 DATABASE_BUSY`; ulangi sebentar lagi.

### Kuota dan Penguncian

Profil batas mengatur dua angka per workspace, keduanya dengan arti `0` yang sama, yaitu tidak boleh sama sekali:

| Field profil | Global (`null` dan workspace tanpa profil) | `0` |
| --- | --- | --- |
| `max_databases` | `SAKALA_DATABASE_DEFAULT_MAX_COUNT` (2) | Workspace tidak bisa membuat database (`422 DATABASE_LIMIT_EXCEEDED` dengan `limit: 0`). |
| `max_database_storage_mb` | `SAKALA_DATABASE_DEFAULT_MAX_STORAGE_MB` (512) | Tanpa penyimpanan: semua database workspace dikunci, dan database baru ditolak `422 DATABASE_STORAGE_LIMIT_EXCEEDED`. |

Nilai env yang kosong memakai default di tabel. Tidak ada nilai "tanpa batas". Jumlah database menghitung semua database yang masih ada kecuali yang `failed`, termasuk yang sedang dihapus sampai node menghapusnya. Penyimpanan adalah jumlah `size_bytes` semua database workspace yang masih ada, termasuk yang sedang dihapus; database yang belum pernah diukur dihitung 0. Pemeriksaan pembuatan berjalan di bawah row lock workspace, jadi dua request tidak bisa sama-sama memakai slot terakhir.

PostgreSQL tidak punya kuota per database, jadi `databases:enforce-storage-quota` (setiap menit, satu server) membandingkan ukuran dari heartbeat dengan kuota setiap workspace yang punya database:

* Pada 80% atau lebih, owner dan member workspace menerima notifikasi kategori `workspace` sekali per lintasan ("Penyimpanan database hampir penuh"). `workspaces.database_storage_warned_at` mencatatnya dan dikosongkan saat pemakaian turun di bawah 80%. Workspace yang langsung penuh hanya menerima notifikasi penguncian. Audit `workspace.database_storage_warning`.
* Pada 100% atau lebih, setiap database `ready` di workspace itu mendapat `LockDatabase` (audit `database.lock_requested`): node membuat role-nya `NOLOGIN` dan mengakhiri sesinya, sementara backup tetap berjalan, dan owner serta member menerima notifikasi "Database dikunci karena penyimpanan penuh" yang mengabaikan preferensi kategori, seperti pemberitahuan penangguhan. Status menjadi `locked` saat node melaporkan sukses (`database.locked`).
* Di bawah 100%, termasuk karena admin menaikkan kuota, setiap database `locked` mendapat `UnlockDatabase` (`database.unlock_requested`), dan kembali `ready` saat node melapor (`database.unlocked`).

Database yang lock atau unlock-nya masih berjalan tidak dimintai lagi; yang gagal diminta lagi pada sapuan berikutnya. Ukuran hanya berubah saat node mengirim pembacaan baru (paling sering sekali per menit); heartbeat tanpa daftar ukuran tidak mengubah apa pun. Database `provisioning`, `failed`, dan `deleting` tidak dikunci atau dibuka. Selama terkunci, aplikasi tidak bisa terhubung, jadi data di dalamnya tidak bisa dikurangi dari aplikasi: hapus database yang tidak dipakai, atau minta admin menaikkan kuota. Ukuran yang turun setelah `DELETE` atau `VACUUM` baru terlihat setelah node melaporkannya.

### Ekspor isi database

Pemilik workspace bisa meminta satu berkas berisi seluruh isi database: dump PostgreSQL format custom (`.dump`) yang bisa dipulihkan dengan `pg_restore` ke server lain sebagai role biasa. Agent membuatnya di node database dan mengunggahnya langsung ke bucket ekspor; isinya tidak pernah lewat API. Berkas hidup 24 jam sejak diminta, dan satu workspace hanya punya satu berkas. Fitur ini di balik `SAKALA_DATABASE_EXPORTS_ENABLED` ([Konfigurasi](CONFIGURATION.md)); selama mati, atau workspace-nya di luar daftar pilot, `GET` dan kedua `POST` dijawab `404`. `database_exports.enabled` di `GET app/pilot-limits?workspace_id=` menyebutnya untuk satu workspace.

Semua di `/api/v1/app/workspaces/{workspace}/databases/{database}/exports`, hanya dengan sesi Console, tidak pernah dengan token API:

| Endpoint | Owner | Member | Viewer | Admin bukan owner | Hasil |
| --- | --- | --- | --- | --- | --- |
| `GET` | ya | ya | `403` | ya | `200` dengan `DatabaseExportStatusResource`. |
| `POST` | ya | `403` | `403` | `403` | `202` dengan `DatabaseExportResource` berstatus `queued`. Tanpa body. Butuh [konfirmasi baru](AUTHENTICATION.md#konfirmasi-baru) paling lama 15 menit. |
| `POST .../{export}/link` | ya | `403` | `403` | `403` | `200` dengan `DatabaseExportLinkResource`, `Cache-Control: no-store`. Konfirmasinya harus dibuat **setelah** ekspor diminta, paling lama 15 menit yang lalu. Jadi login yang baru saja tidak cukup. |
| `DELETE .../{export}` | ya | `403` | `403` | ya | `200` dengan `DatabaseExportResource` berstatus `deleted`. Juga menghentikan ekspor yang masih berjalan. Tetap ada selama fitur mati. Mengulanginya tidak mengubah apa pun. |

Di sini admin Sakala sengaja bukan pengecualian: tanpa peran owner di workspace itu, admin tidak bisa meminta isi database atau mengambil tautannya. Peran dibaca lagi di dalam transaksi, jadi owner yang baru dikeluarkan juga ditolak. Ekspor milik database lain dijawab `404`.

`DatabaseExportStatusResource`:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `export` | `DatabaseExportResource` atau `null` | Ekspor terbaru database ini, juga yang gagal atau sudah dihapus. `null` bila belum pernah ada, atau yang terakhir sudah berakhir lebih dari 30 hari. |
| `can_request` | boolean | Akun ini boleh meminta ekspor dan mengambil tautan. |
| `can_delete` | boolean | Akun ini boleh menghentikan atau menghapus `export`. |
| `refusal` | object atau `null` | Alasan `POST` akan ditolak sekarang: `code`, `message`, dan `retry_at` (ISO 8601, hanya untuk `DATABASE_EXPORT_LIMIT_REACHED`, `DATABASE_EXPORT_CREDENTIALS_NEW`, dan `DATABASE_EXPORT_OWNER_NEW`, selain itu `null`). |
| `limits` | object | `max_database_bytes`, `max_file_bytes`, `max_per_database`, `max_per_workspace` (keduanya per 24 jam), dan `lifetime_hours`. Semua integer. |

`DatabaseExportResource`:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `id` | string (UUID) | |
| `status` | string | `queued` (menunggu node, paling lama 1 jam), `running`, `ready`, `failed`, atau `deleted`. Berkas yang melewati `expires_at` langsung tampil `deleted`. |
| `size_bytes` | integer atau `null` | Ukuran berkas; `null` sampai siap. |
| `sha256` | string atau `null` | 64 huruf heksadesimal kecil dari seluruh berkas; `null` sampai siap. |
| `requested_by` | object atau `null` | `id` (integer) dan `name`; `null` bila akunnya sudah dihapus. |
| `created_at`, `expires_at` | string ISO 8601 | Waktu diminta, dan waktu berkasnya dihapus. |
| `started_at`, `ready_at` | string ISO 8601 atau `null` | |
| `last_link` | object atau `null` | Tautan terakhir yang diberikan: `at`, dan `by` (`id`, `name`, atau `null`). Selesai tidaknya unduhan tidak diketahui. |
| `failure` | object atau `null` | Hanya saat `failed`: `code` dan `message` berbahasa Indonesia. |
| `deletion` | object atau `null` | Hanya saat `deleted`: `reason` (`expired`, `requested`, `replaced`, `database_deleted`, `database_moved`, `operator`) dan `message`. |

`DatabaseExportLinkResource` berisi `url`, `expires_at` (paling lama 5 menit lagi, dan tidak pernah lewat dari umur berkasnya), `filename`, `size_bytes`, dan `sha256`. Siapa pun yang memegang `url` bisa mengunduh tanpa login, jadi buka langsung dan jangan disimpan, dicatat di log, atau dikirim ke layanan lain. API sendiri tidak menyimpannya. Unduhan yang sudah berjalan tetap selesai setelah 5 menit.

Penolakan `POST` dan `POST .../link`:

| HTTP | `code` | Kapan |
| --- | --- | --- |
| 403 | `REAUTHENTICATION_REQUIRED` | Belum ada konfirmasi yang cukup baru. `methods` berisi cara konfirmasinya. |
| 409 | `DATABASE_EXPORT_CREDENTIALS_NEW` | Akun ini membuat kata sandi pertama, verifikasi dua langkah, atau kode cadangan baru kurang dari 24 jam yang lalu (`users.credentials_added_at`). `retry_at` menyebut kapan boleh lagi. Pemilik lain tidak terpengaruh. |
| 409 | `DATABASE_EXPORT_OWNER_NEW` | Akun ini dijadikan pemilik oleh pemilik lain kurang dari 24 jam yang lalu (`workspace_members.owner_since`). `retry_at` menyebut kapan boleh. Pembuat workspace tidak menunggu. |
| 409 | `DATABASE_EXPORTS_SUSPENDED` | Ada proyek yang ditangguhkan di workspace. Lihat di bawah. |
| 409 | `DATABASE_NOT_READY` | Status database bukan `ready` atau `locked`. |
| 409 | `DATABASE_EXPORT_IN_PROGRESS` | Workspace ini masih punya ekspor `queued` atau `running`. |
| 409 | `DATABASE_EXPORT_TOO_LARGE` | Ukuran database di atas `max_database_bytes`. `locked` (boolean) menyebut apakah database terkunci. |
| 409 | `DATABASE_EXPORT_UNAVAILABLE` | Node database belum bisa mengekspor, atau object storage-nya bukan yang dipegang API. |
| 409 | `DATABASE_EXPORT_STORAGE_FULL` | Bucket ekspor tidak punya ruang untuk satu berkas terbesar lagi. |
| 429 | `DATABASE_EXPORT_LIMIT_REACHED` | Batas per 24 jam. `scope` `database` atau `workspace`, `limit` integer, dan `retry_at`. |
| 409 | `DATABASE_EXPORT_NOT_READY` | Hanya tautan: berkas belum ada, atau ekspornya gagal. |
| 410 | `DATABASE_EXPORT_GONE` | Hanya tautan: berkas sudah dihapus. |
| 503 | `DATABASE_EXPORT_STORAGE_UNAVAILABLE` | Hanya tautan: penyimpanan berkas tidak menjawab. API memeriksa berkasnya dulu supaya browser tidak berakhir di halaman galat penyimpanan. |

Yang dihitung ke batas per 24 jam adalah ekspor yang dump-nya sempat berjalan, termasuk yang gagal di tengah. Ekspor yang ditolak node sebelum mulai atau tidak pernah diambil tidak dihitung. Batas request per jam terpisah: `SAKALA_DATABASE_EXPORT_RATE_LIMIT` dan `SAKALA_DATABASE_EXPORT_LINK_RATE_LIMIT`, dihitung juga untuk yang ditolak.

Semua owner diberi tahu, di aplikasi dan lewat email, saat ekspor diminta dan saat tautannya pertama kali diambil. Pemberitahuan ini mengabaikan preferensi notifikasi, tanpa tautan unduhan di dalamnya. Selama ekspor menyala, hal yang sama berlaku saat ada pemilik baru (ke semua pemilik lain) dan saat akun membuat kata sandi pertamanya, supaya jeda 24 jamnya memang bisa dipakai untuk bertindak.

**Penangguhan.** Sejak sebuah proyek ditangguhkan, semua ekspor workspace itu ditutup: permintaan dan tautan ditolak, dan ekspor yang selesai sesudahnya langsung dihapus. Penutupan disimpan di `workspaces.database_exports_blocked_at`, jadi menghapus proyeknya atau melepas database-nya tidak membukanya, dan penutupan ikut pindah bersama proyek kelas yang dipindah ke ruang pribadi. Terbuka lagi saat admin mencabut penangguhan terakhir. Bila proyeknya sudah terlanjur dihapus, admin membukanya dengan `php artisan database-exports:unblock {workspace} --reason="..."`. Pemeriksaannya hanya melihat proyek yang masih tercatat di workspace itu. Karena itu, sebelum mencabut penangguhan terakhir, admin perlu ingat dua keadaan yang ikut membuka ekspor: penutupannya terbawa dari ruang kelas yang proyeknya masih ditangguhkan, dan proyek lain yang ditangguhkan sudah dihapus permanen.

**Penghapusan berkas** berlapis tiga. API menghapus objeknya begitu ekspor berakhir; `database-exports:sweep` (setiap 15 menit, juga saat fitur mati) menghapus semua objek yang sudah lewat waktunya atau tidak dikenal; dan aturan umur bucket di RustFS menghapusnya sendiri setelah satu sampai dua hari, juga bila API mati. `platform:health` melaporkan berkas yang terlambat ([`database_exports`](PLATFORM_HEALTH.md#database_exports)). Menghapus atau memindahkan database, dan menghapus akun, ikut mengakhiri ekspornya.

**Sebelum kembali ke API atau agent versi lama**: matikan `SAKALA_DATABASE_EXPORTS_ENABLED`, lalu jalankan `php artisan database-exports:delete-all` sampai sukses. Perintah itu mengosongkan bucket dan menghapus command `ExportDatabase`, yang tidak bisa dibaca API lama.

### Audit

Setiap perubahan dicatat di `audit_events` dengan subject database (`App\Models\ManagedDatabase`), berisi ID, nama di node, `command_id`, dan kode, tanpa password atau URL: `database.created` (dengan `project_id` bila dibuat untuk proyek), `database.provisioned`, `database.provisioning_failed`, `database.renamed`, `database.delete_requested`, `database.deleted`, `database.drop_failed`, `database.attached`, `database.detached`, `database.project_deploy_requested` (dengan `project_id` dan `attachment_id`, actor orang yang meminta), `database.project_deploy_started` (dengan `deployment_id`), `database.project_deploy_skipped` (dengan `reason`; actor node atau `system`/`agent:expire-commands` bila pembuatan gagal), `database.credentials_viewed`, `database.password_rotation_requested` (dengan `redeploy_attached`), `database.password_rotated`, `database.password_rotation_failed`, `database.password_rotation_redeploys_queued` (dengan `redeploys`, actor orang yang meminta rotasi), `database.lock_requested`, `database.locked`, `database.lock_failed`, `database.unlock_requested`, `database.unlocked`, `database.unlock_failed`, `database.extension_install_requested`, `database.extension_installed`, dan `database.extension_install_failed`. Peringatan 80% dicatat dengan subject workspace (`workspace.database_storage_warning`). Hasil dari node dicatat dengan actor node itu; command yang kedaluwarsa dengan actor `system`/`agent:expire-commands`, dan sapuan kuota dengan `system`/`databases:enforce-storage-quota`.

Ekspor menambah `database.export_requested`, `database.export_ready`, `database.export_failed` (dengan `error_code`), `database.export_link_issued` (dengan `first`), dan `database.export_deleted` (dengan `reason`), semuanya dengan `export_id`, tanpa nama objek atau tautan. `workspace.database_exports_unblocked` mencatat alasan operator.

## Bucket

Bucket S3 terkelola mengikuti ADR-021: bucket milik workspace (pribadi atau tim), tinggal di instance object storage (RustFS) milik satu node, dan dipasang ke nol, satu, atau beberapa proyek di workspace yang sama, paling banyak satu bucket per proyek. Bucket bisa dibuat tanpa proyek dan tetap ada saat proyek yang memakainya dihapus. Node penyimpanan adalah node agent yang mengiklankan capability `managed-s3` (lihat [Agent API](AGENT_API.md#perintah-bucket)). Bucket selalu privat: tidak ada akses anonim, bucket policy, atau static website hosting. Browser membuka berkas lewat presigned URL yang dibuat aplikasi.

### Endpoint bucket

Semua endpoint berada di `/api/v1/app/workspaces/{workspace}/buckets` dan memakai sesi Console. Peran mengikuti peran workspace, sama seperti database: semua anggota membaca, owner dan member mengubah, hanya owner yang membaca secret key. Admin tetap punya semua kuasa dan tidak dibatasi jumlah bucket maupun jatah penyimpanan bucket workspace, tetapi tetap dibatasi kapasitas node. Pengguna di luar workspace menerima `403` generik; bucket atau proyek milik workspace lain menerima `404`.

| Endpoint | Owner | Member | Viewer | Admin | Hasil |
| --- | --- | --- | --- | --- | --- |
| `GET .../buckets` | ya | ya | ya | ya | `200 {data: BucketResource[]}`, terbaru dulu, tanpa pagination (jumlahnya dibatasi kuota). |
| `POST .../buckets` | ya | ya | `403` | ya | `201 {data: BucketResource}`, status `provisioning`. Butuh persetujuan dokumen terbaru (`403 LEGAL_ACCEPTANCE_REQUIRED`). |
| `GET .../buckets/{bucket}` | ya | ya | ya | ya | `200`. |
| `PATCH .../buckets/{bucket}` | ya | ya | `403` | ya | `200` untuk ganti nama saja atau kuota yang tidak berubah; `202` bila perubahan kuota dikirim ke node. |
| `DELETE .../buckets/{bucket}` | ya | ya | `403` | ya | `202` dengan status `deleting`, atau `204` bila bucket `provisioning` dihapus sebelum node mengambil `CreateBucket`-nya. |
| `POST .../buckets/{bucket}/attachments/{project}` | ya | ya | `403` | ya | `201 {data: BucketAttachmentResource}`, atau `200` bila sudah terpasang. |
| `DELETE .../buckets/{bucket}/attachments/{project}` | ya | ya | `403` | ya | `204`. Berkas tetap ada. `404` bila tidak terpasang. |
| `GET .../buckets/{bucket}/credentials` | ya | `403` | `403` | ya | `200 {data: BucketCredentialsResource}`, `Cache-Control: no-store`, diaudit sebelum dikirim. |
| `POST .../buckets/{bucket}/rotate-key` | ya | ya | `403` | ya | `202 {data: BucketResource}`. |

Memasang, melepas, dan membuat bucket dengan `project_id` juga memeriksa hak mengubah proyek itu.

**Body `POST`**

| Field | Tipe | Aturan |
| --- | --- | --- |
| `name` | string atau `null` | Wajib tanpa `project_id`, paling panjang 100, unik di antara bucket workspace yang masih ada. Dengan `project_id` dan kosong: nama proyek, lalu ` 2`, ` 3`, ..., dipotong agar muat 100 karakter (jalur kode yang sama dengan database). |
| `region` | string atau `null` | Format region. `null` memakai region proyek (dengan `project_id`), lalu `default_region` profil workspace, lalu region mana pun. Tidak ada penolakan lintas region, karena endpoint S3 publik. |
| `project_id` | uuid atau `null` | Pasang ke proyek itu di transaksi yang sama; satu-satunya cara memasang bucket yang masih `provisioning`. |
| `quota_mb` | integer atau `null` | 1 sampai 1048576 (MB). `null` memakai `min(buckets.default_quota_mb, sisa jatah workspace)`; admin memakai `buckets.default_quota_mb`. |

`deploy_when_ready` belum diterima di versi ini; mengirimnya, apa pun nilainya, dijawab `422`.

**Body `PATCH`**: `name` (string, opsional) dan `quota_mb` (integer 1 sampai 1048576, opsional), minimal satu. Ganti nama tidak pernah mengubah apa pun di node. Perubahan kuota butuh status `ready` atau `locked` (selain itu `409 BUCKET_NOT_READY`) dan tidak ada `SetBucketQuota` yang masih terbuka (`409 BUCKET_BUSY`). Kenaikan diperiksa terhadap jatah workspace dan kapasitas node bucket itu sendiri, keduanya tanpa cadangan bucket itu. Menurunkan kuota di bawah pemakaian sekarang boleh; upload baru ditolak node sampai pemakaian turun. Setelah kuota diterapkan, RustFS menjawab tulisan pertama ke bucket itu dengan satu `503 SlowDown` yang diulang otomatis oleh SDK S3.

**`BucketResource`**

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `id` | string uuid | |
| `name` | string | Nama yang dilihat orang. |
| `status` | string enum | `provisioning`, `ready`, `failed`, `deleting`, `locked`. Lihat "Status bucket". |
| `region` | string atau `null` | Region penempatan Sakala, bukan region signing S3. |
| `quota_mb` | integer (MB) | Kuota keras yang diterapkan node, atau akan diterapkan setelah pembuatan selesai. |
| `pending_quota_mb` | integer (MB) atau `null` | Nilai `SetBucketQuota` yang masih terbuka; `null` bila tidak ada. |
| `size_bytes` | integer (byte) atau `null` | Pemakaian dari laporan node terakhir; `null` sampai node melapor. |
| `usage_checked_at` | string ISO 8601 atau `null` | Waktu pemakaian itu dilaporkan. |
| `projects` | array `{id, name, slug}` | Proyek yang terpasang, urut nama. |
| `connection` | object atau `null` | `{endpoint: string, region: string, bucket: string, access_key_id: string, path_style: true}`. Terlihat oleh semua anggota termasuk viewer, karena tidak ada yang rahasia. `null` kecuali status `ready` atau `locked` dan node sudah melaporkan `object_storage`. `region` di sini adalah region signing S3, misalnya `us-east-1`. |
| `last_failure` | object atau `null` | Bentuknya sama dengan database: `{command, code, user_fixable, summary, failed_at}`. `user_fixable` selalu `false` di versi ini. |
| `key_rotation` | object atau `null` | Bentuknya sama dengan `password_rotation` database. Lihat "Rotasi key". |
| `created_at`, `updated_at` | string ISO 8601 atau `null` | |

Nama bucket di node (`b-` dan 20 huruf kecil atau angka acak), access key ID (`SK` dan 18 huruf besar atau angka acak), dan node tidak pernah muncul di luar `connection`. Secret tidak pernah muncul di resource ini. Nama bucket di node tidak diturunkan dari input pengguna dan tidak pernah dipakai ulang, jadi presigned URL tidak membocorkan nama workspace atau proyek, dan key atau URL lama tidak bisa menunjuk ke bucket yang lebih baru.

`BucketAttachmentResource`: `{bucket_id: string, project: {id, name, slug}, redeploy_required: boolean, attached_at: string ISO 8601 atau null}`.

### Status bucket

| `status` | Arti |
| --- | --- |
| `provisioning` | `CreateBucket` menunggu atau sedang berjalan di node. |
| `ready` | Bucket dan key-nya ada di node. |
| `failed` | `CreateBucket` gagal atau kedaluwarsa. Hapus lalu buat lagi. Tidak dihitung ke jumlah bucket maupun jatah penyimpanan. |
| `deleting` | `DeleteBucket` menunggu atau sedang berjalan. Masih dihitung sampai node selesai. |
| `locked` | Admin mengunci bucket (penyalahgunaan): key dinonaktifkan, jadi aplikasi tidak bisa membaca atau menulis dan presigned URL yang sudah ada berhenti berlaku. Tidak ada penguncian karena kuota; kuota keras di node yang menolak upload. |

Bucket `ready` dan `locked` menerima injeksi variabel, kredensial, rotasi, dan perubahan kuota.

### Ketersediaan bucket

`GET app/pilot-limits` berisi `buckets.available` (boolean) dan `buckets.default_quota_mb` (integer, MB, tidak pernah `null`: nilai `SAKALA_BUCKET_DEFAULT_QUOTA_MB`, atau 256 bila kosong, dalam rentang 1 sampai 1048576). `available` bernilai `true` selama ada node online yang boleh menerima `CreateBucket` (capability `managed-s3`, eligibility sama dengan penempatan), sudah melaporkan `metadata.object_storage`, dan tidak melaporkan `available: false`. Console menganggap API tanpa key `buckets` sebagai API yang belum punya fitur ini.

Field kuota di `quotas`: `max_buckets` (integer, batas efektif), `current_buckets_count` (integer, bucket yang dihitung), `max_bucket_storage_mb` (integer, MB), `current_bucket_storage_mb` (integer, MB, jumlah `reserved_quota_mb`: yang dialokasikan, bukan yang terpakai), dan `current_bucket_usage_bytes` (integer, byte, jumlah `size_bytes`; bucket yang belum diukur dihitung 0).

### Penempatan bucket

Bucket ditempatkan di node `managed-s3` yang aktif, protokolnya didukung, di region yang diminta (atau di mana pun bila `null`), dan sisa alokasinya cukup: `metadata.object_storage.capacity_mb` dikurangi jumlah `reserved_quota_mb` bucket node itu yang belum dihapus, kecuali yang `failed` (sisa pembuatan setengah jadi dihitung pemeriksaan kapasitas agent; menghapusnya mengirim `DeleteBucket` yang kembali dihitung sampai selesai). Di antara node online yang muat, node yang tidak melaporkan `available: false` didahulukan, lalu sisa alokasi terbesar, lalu heartbeat terbaru. Bila tidak ada node online yang muat tetapi ada node offline yang muat, node itu dipilih dan bucket menunggunya. Ada kandidat tetapi tidak ada yang muat: `409 BUCKET_CAPACITY_UNAVAILABLE`. Tidak ada kandidat sama sekali: `409 BUCKET_REGION_UNAVAILABLE`. Bucket tidak pernah pindah node. Setelah node dipilih, barisnya dikunci dan sisa alokasinya diperiksa ulang (urutan lock: workspace, node, lalu proyek atau bucket), jadi dua pembuatan atau kenaikan kuota di workspace berbeda tidak bisa sama-sama memakai sisa terakhir node yang sama. Agent tetap memeriksa ulang total kuota dan disk sebelum menerapkannya.

### Kuota bucket

Kuota adalah alokasi, bukan pemakaian. `max_buckets` membatasi jumlah bucket yang dihitung (`provisioning`, `ready`, `deleting`, `locked`), dan `max_bucket_storage_mb` membatasi jumlah `reserved_quota_mb` bucket itu. `reserved_quota_mb` sama dengan `quota_mb`, kecuali saat perubahan kuota terbuka: selama itu nilainya `max(quota_mb, kuota baru)`, jadi kenaikan langsung dicadangkan dan penurunan baru melepas alokasi setelah node melapor. `SetBucketQuota` yang sukses membuat `quota_mb` dan `reserved_quota_mb` sama dengan nilai baru; yang gagal atau kedaluwarsa mengembalikan `reserved_quota_mb` ke `quota_mb`.

Pemeriksaan jumlah dan jatah berjalan di bawah row lock workspace, baik saat membuat maupun menaikkan kuota, jadi dua permintaan bersamaan di workspace yang sama tidak bisa sama-sama memakai MB terakhir. Urutan lock: workspace, lalu proyek (saat `project_id`), seperti database; perubahan kuota mengunci workspace lalu bucket.

Default kode dan default hosted keduanya `0`: bucket memakai disk nyata, jadi workspace dibuka satu per satu lewat profil batas. `max_bucket_storage_mb` `0` menolak bucket baru dan kenaikan kuota; bucket yang ada tetap dengan kuotanya. Menurunkan profil di bawah yang sudah dicadangkan tidak pernah mengecilkan bucket, hanya menolak kenaikan dan bucket baru. Admin bebas dari dua batas ini tetapi tidak dari kapasitas node.

Setiap menit `buckets:check-usage` memeriksa bucket `ready` dan `locked` yang sudah diukur. Saat `size_bytes` mencapai 80 % `quota_mb`, owner dan member menerima notifikasi kategori `workspace` ("Bucket hampir penuh", menyebut bahwa upload ditolak di 100 %), audit `bucket.storage_warning` dicatat, dan `storage_warned_at` diisi; di bawah 80 % tandanya dikosongkan, jadi peringatan dikirim sekali per lintasan. Tidak ada aksi kunci.

### Variabel bucket

Proyek yang terpasang menerima variabel ini pada deployment berikutnya, dalam urutan tetap:

| Variabel | Nilai |
| --- | --- |
| `AWS_ENDPOINT_URL_S3` | `metadata.object_storage.endpoint` node, misalnya `https://s3.sakala.app`. Dibaca AWS SDK terbaru khusus untuk S3. |
| `AWS_ENDPOINT` | Sama. Dibaca disk `s3` Laravel. |
| `AWS_USE_PATH_STYLE_ENDPOINT` | `true`. |
| `AWS_DEFAULT_REGION` | `metadata.object_storage.region` node, misalnya `us-east-1`. Dibaca Laravel dan boto3. |
| `AWS_REGION` | Sama. Dibaca JavaScript SDK v3. |
| `AWS_BUCKET` | Nama bucket di node. |
| `AWS_ACCESS_KEY_ID` | Access key ID. |
| `AWS_SECRET_ACCESS_KEY` | Secret key. |

`AWS_ENDPOINT_URL` global sengaja tidak di-inject: SDK terbaru membacanya untuk semua layanan AWS, jadi aplikasi yang juga memakai SES atau SQS dengan key-nya sendiri akan mengirim panggilan itu ke endpoint bucket. `FILESYSTEM_DISK` dan `AWS_URL` juga tidak di-inject: yang pertama mengubah perilaku aplikasi di luar koneksi, dan yang kedua hanya untuk bucket publik. Console menyarankan `FILESYSTEM_DISK=s3` sebagai variabel proyek biasa.

Variabel proyek dengan nama yang sama menang. `ProjectResource.buckets` (0 atau 1 item) berisi `{id: string, name: string, status: string, region: string atau null, variables: string[] (nama yang di-inject dan tidak ditimpa), overridden_variables: string[] (nama yang ditimpa proyek)}`. Daftar project (`GET /api/v1/app/projects`) memuat versi ringan `buckets` (array, selalu ada, 0 atau 1 item) berisi `{id: string, name: string, status: string}` saja, sama seperti `databases` di daftar itu, supaya dialog pemasangan bisa menandai proyek yang sudah memakai bucket lain. `[]` tanpa bucket; bucket yang sudah dihapus tidak tampil.

Variabel dibangun saat deployment dibuat, di transaksi yang sama dengan variabel database, dan tidak pernah disimpan sebagai variabel proyek. Deploy (manual atau push webhook) ditolak `409 BUCKET_NOT_READY` selama bucket terpasang masih `provisioning` atau `failed`, dan `409 BUCKET_ENDPOINT_UNAVAILABLE` selama node-nya belum melaporkan `object_storage`. Push webhook dilewati dengan `reason` `bucket_not_ready` atau `bucket_endpoint_unavailable`, dicatat di audit `project.auto_deploy_skipped`, dan owner serta member mendapat notifikasi `project_issue`. Bucket `locked` tetap meng-inject variabelnya; aplikasi menerima AccessDenied, sama seperti database yang dikunci.

Memasang, melepas, dan rotasi key yang sukses mengubah fingerprint deploy proyek (`projects.bucket_fingerprint`), jadi `redeploy_required` menjadi `true` sampai deployment berikutnya. Endpoint dan region tidak masuk fingerprint, sama seperti alamat database. Secret bucket disamarkan dari log deployment, event, laporan command, dan pesan `fail` command bucket.

### Kredensial bucket

`BucketCredentialsResource`:

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `endpoint` | string atau `null` | Endpoint S3 publik; `null` sampai node melaporkannya. |
| `region` | string atau `null` | Region signing S3; `null` sampai node melaporkannya. |
| `bucket` | string | Nama bucket di node. |
| `access_key_id` | string | |
| `secret_access_key` | string | 40 huruf dan angka. |
| `path_style` | boolean | Selalu `true`. |
| `variables` | object `{nama: nilai}` atau `null` | Persis variabel yang di-inject, dalam urutan tabel di atas; `null` selama endpoint belum diketahui. |

Hanya bucket `ready` atau `locked` yang dilayani; selain itu `409 BUCKET_NOT_READY`. Audit `bucket.credentials_viewed` ditulis sebelum respons dikirim; bila gagal ditulis, secret tidak dikirim. Alamat IP dan user agent hanya disimpan untuk admin yang bukan anggota workspace. Key ini bekerja dari internet karena endpoint-nya publik, jadi kebocorannya lebih berat daripada password database: rotasi segera bila bocor.

### Rotasi key

Body `redeploy_attached` (boolean, opsional, default `false`; nilai lain `422`). Butuh status `ready` atau `locked` (`409 BUCKET_NOT_READY`), tidak ada rotasi yang terbuka, dan tidak ada `CreateBucket` yang terbuka (`409 BUCKET_BUSY`), karena `CreateBucket` yang diulang mengatur ulang secret ke nilai yang dibawanya. Boleh saat `locked`. Access key ID tetap; hanya secret yang berubah. Node langsung beralih, jadi aplikasi yang sedang berjalan kehilangan akses sampai di-redeploy. Secret baru disimpan hanya setelah node melaporkan sukses; saat itu fingerprint proyek yang terpasang dihitung ulang.

`key_rotation` sama bentuknya dengan `password_rotation` database: `{status: pending|completed|failed|unknown, requested_at, completed_at, failed_at, redeploy_attached, redeploys}`.

Rotasi yang hasilnya tidak bisa dipastikan node (kode agent `bucket_outcome_unknown`, atau lease command habis selagi node memegangnya) tidak dianggap gagal, karena node mungkin sudah beralih ke secret baru: secret lama tidak lagi dianggap pasti berlaku. API mengirim ulang `RotateBucketKey` baru dengan secret baru yang sama dan konteks yang sama (audit `bucket.key_rotation_resent` dengan `resent_command_id` dan `attempt`), dengan jeda lewat `available_at`: 15 detik sebelum kiriman kedua, lalu dua kali lipat setiap kiriman, paling lama 10 menit. `status` tetap `pending`. Begitu ada kiriman ulang, setiap hasil selain `complete` dianggap tidak pasti, karena kiriman sebelumnya mungkin sudah menerapkan secret baru: `bucket_admin_unavailable` dan kode tidak pasti di atas dikirim ulang lagi, kode lain mengakhiri rotasi sebagai `unknown`, tidak pernah `failed`. Secret tersimpan tetap yang lama dan deploy ulang tidak diantrekan sampai salah satu kiriman `complete`; idempotency key deploy ulangnya memakai ID command yang selesai itu. Setelah 10 kiriman API juga berhenti dengan `unknown` (tanpa `failed_at`, `last_failure` menunjukkan kodenya). Kegagalan pasti pada kiriman pertama tetap `failed` dengan secret lama.

**Jendela key tidak pasti.** Selama `RotateBucketKey` terbaru sudah diambil node (`Claimed` atau `Running`), kiriman ulang (`attempt` > 1) masih terbuka, atau rotasi berakhir `unknown`, tidak ada yang tahu secret mana yang berlaku. Selama itu membuat deployment untuk proyek yang terpasang (manual, redeploy, rollback, deploy ulang otomatis) dijawab `409 BUCKET_KEY_ROTATING`, push webhook dilewati dengan `reason` `bucket_key_rotating` (audit `project.auto_deploy_skipped` dan notifikasi `project_issue`), dan endpoint kredensial dijawab `409 BUCKET_KEY_ROTATING` tanpa audit. Kiriman pertama yang masih `Pending` dan belum diambil node tidak menahan apa pun: secret lama pasti masih berlaku, dan node penyimpanan yang offline tidak boleh mengunci deploy. Jendela `unknown` ditutup oleh rotasi baru yang selesai, atau oleh operator dengan `php artisan buckets:reconcile --bucket=<id>`: `CreateBucket` yang selesai mengatur secret user di node kembali ke secret tersimpan, jadi deploy dan kredensial bisa dipakai lagi (status rotasi tetap terlihat `unknown`).

Bila deploy ulang setelah rotasi (dengan `redeploy_attached`) dilewati untuk proyek yang punya deployment aktif, misalnya karena `active_deployment_limit`, owner dan member proyek itu menerima notifikasi `project_issue` "Proyek perlu di-deploy ulang": aplikasi yang berjalan masih memakai nilai lama yang sudah tidak berlaku. Ini berlaku juga untuk rotasi password database. Dengan `redeploy_attached`, proyek terpasang yang punya deployment aktif di-deploy ulang lewat jalur deploy biasa atas nama peminta, dengan `trigger` `bucket_key_rotated` dan idempotency key `bucket-key-rotation:{id command}`, jadi job yang berjalan dua kali tidak membuat deployment kedua. `skipped_reason` memakai daftar yang sama dengan rotasi password database (lihat [Rotasi Password](#rotasi-password)). Hasilnya dicatat di audit `bucket.key_rotation_redeploys_queued`. Implementasinya dipakai bersama dengan rotasi password database.

### Menghapus bucket

Sama dengan aturan database, dengan "database" dibaca "bucket":

- Masih terpasang: `409 BUCKET_IN_USE`.
- `provisioning` dengan `CreateBucket` yang masih `Pending`: command dibatalkan, baris di-soft delete, `204`. Sudah diambil node: `409 BUCKET_BUSY`.
- `failed`: `DeleteBucket` tetap dikirim, karena pembuatan bisa setengah jadi.
- Mengulang selagi `deleting` tidak melakukan apa-apa; mengulang setelah penghapusan gagal mengirim `DeleteBucket` lagi.
- `DeleteBucket` menghapus objek, key, policy, dan bucket di node sekaligus. Setelah node melapor, baris di-soft delete, secret dikosongkan, dan salinan secret di payload command dihapus. Backup operator menyimpan isi bucket sampai 14 hari.
- Menghapus proyek melepas bucket-nya (audit `bucket.detached` dengan `reason` `project_deleted`); bucket tetap ada.
- Menghapus tim butuh bucket-nya dihapus lebih dulu (`409 WORKSPACE_NOT_EMPTY` dengan `buckets`); bucket yang sedang dihapus tidak menahan tim dan selesai tanpa workspace.
- Menghapus akun mengirim `DeleteBucket` untuk semua bucket workspace pribadinya; pemilik tunggal tim yang masih punya bucket menerima `409 LAST_WORKSPACE_OWNER`.

### Operasi admin

Penguncian karena penyalahgunaan hanya lewat artisan di versi ini: `php artisan buckets:lock {bucket} --reason=<teks>` (butuh status `ready`) dan `php artisan buckets:unlock {bucket} [--reason=<teks>]` (butuh status `locked`). Keduanya menolak bila kunci atau buka kunci lain masih terbuka. Aktor auditnya `system` dengan `actor_id` `buckets:lock` atau `buckets:unlock`.

`php artisan buckets:reconcile {--node=} {--bucket=}` mengirim ulang `CreateBucket` dengan nilai tersimpan untuk setiap bucket `ready` atau `locked`, misalnya setelah host penyimpanan dipulihkan. Bucket dengan `CreateBucket` atau `RotateBucketKey` yang masih terbuka dilewati. `CreateBucket` tidak pernah mengaktifkan key yang dinonaktifkan, jadi bucket `locked` tetap terkunci; hasil suksesnya dicatat sebagai `bucket.reconciled`.

### Audit bucket

Subject `App\Models\ManagedBucket`. Metadata boleh berisi ID, `s3_bucket`, `access_key_id`, `command_id`, `quota_mb`, `node_id`, `region`, dan kode, tidak pernah secret atau map `variables`: `bucket.created` (dengan `project_id` bila dibuat untuk proyek), `bucket.provisioned`, `bucket.provisioning_failed`, `bucket.reconciled`, `bucket.renamed`, `bucket.quota_change_requested` (`from_mb`, `to_mb`), `bucket.quota_changed`, `bucket.quota_change_failed`, `bucket.delete_requested`, `bucket.deleted`, `bucket.delete_failed`, `bucket.attached`, `bucket.detached` (`reason`: `user` atau `project_deleted`), `bucket.credentials_viewed`, `bucket.key_rotation_requested` (`redeploy_attached`), `bucket.key_rotated`, `bucket.key_rotation_failed` (`outcome_unknown`, `attempt`), `bucket.key_rotation_resent` (`resent_command_id`, `attempt`), `bucket.key_rotation_redeploys_queued` (`redeploys`), `bucket.lock_requested` (`reason`), `bucket.locked`, `bucket.lock_failed`, `bucket.unlock_requested`, `bucket.unlocked`, `bucket.unlock_failed`, `bucket.storage_warning`. Aktor mengikuti aturan database: hasil node memakai node sebagai aktor, kedaluwarsa memakai `system`/`agent:expire-commands`, dan sweep memakai `system`/`buckets:check-usage`.

## Valkey

Valkey terkelola mengikuti ADR-023: store milik workspace (pribadi atau tim), satu container per store di node yang mengiklankan capability `managed-valkey`, di network internal miliknya sendiri dengan alamat IPv4 tetap. Store dipasang ke nol, satu, atau beberapa proyek di workspace yang sama, paling banyak satu store per proyek, dan hanya ke proyek yang berjalan di node store itu, karena network store hanya ada di node itu. Store bisa dibuat tanpa proyek dan tetap ada saat proyek yang memakainya dihapus. Kontrak agent ada di [Agent API](AGENT_API.md#valkey-host).

Fitur ini hanya aktif bila `SAKALA_VALKEY_ENABLED=true` (default mati). Selama mati, semua endpoint di bawah dijawab `404`, `DeployProject` dan `RunJob` tidak pernah membawa `valkey`, tidak ada variabel `REDIS_*` yang di-inject, store yang terpasang tidak ikut fingerprint deploy, `ProjectResource` dan daftar project tidak memuat key `valkeys`, dan field `valkey`/`valkeys` di heartbeat diabaikan tanpa divalidasi. Production tetap mati sampai versi pemberitahuan privasi yang mencakup Valkey berlaku.

### Endpoint Valkey

Semua endpoint berada di `/api/v1/app/workspaces/{workspace}/valkeys` dan memakai sesi Console. Peran sama dengan bucket: semua anggota membaca, owner dan member mengubah, hanya owner yang membaca password. Admin tidak dibatasi jumlah dan memori Valkey workspace, tetapi tetap dibatasi anggaran node. Pengguna di luar workspace menerima `403` generik; store atau proyek milik workspace lain menerima `404`.

| Endpoint | Owner | Member | Viewer | Admin | Hasil |
| --- | --- | --- | --- | --- | --- |
| `GET .../valkeys` | ya | ya | ya | ya | `200 {data: ValkeyResource[]}`, terbaru dulu, tanpa pagination. |
| `POST .../valkeys` | ya | ya | `403` | ya | `201 {data: ValkeyResource}`, status `provisioning`. Butuh persetujuan dokumen terbaru (`403 LEGAL_ACCEPTANCE_REQUIRED`). |
| `GET .../valkeys/{valkey}` | ya | ya | ya | ya | `200`. |
| `PATCH .../valkeys/{valkey}` | ya | ya | `403` | ya | `200` untuk ganti nama saja atau ukuran yang tidak berubah; `202` bila `ResizeValkey` dikirim ke node. |
| `DELETE .../valkeys/{valkey}` | ya | ya | `403` | ya | `202` dengan status `deleting`, atau `204` bila store `provisioning` dihapus sebelum node mengambil `CreateValkey`-nya. |
| `POST .../valkeys/{valkey}/attachments/{project}` | ya | ya | `403` | ya | `201 {data: ValkeyAttachmentResource}`, atau `200` bila sudah terpasang. |
| `DELETE .../valkeys/{valkey}/attachments/{project}` | ya | ya | `403` | ya | `204`. Data tetap ada. `404` bila tidak terpasang. |
| `GET .../valkeys/{valkey}/credentials` | ya | `403` | `403` | ya | `200 {data: ValkeyCredentialsResource}`, `Cache-Control: no-store`, diaudit sebelum dikirim. |
| `POST .../valkeys/{valkey}/rotate-password` | ya | ya | `403` | ya | `202 {data: ValkeyResource}`. |

Memasang, melepas, dan membuat store dengan `project_id` juga memeriksa hak mengubah proyek itu.

**Body `POST`**

| Field | Tipe | Aturan |
| --- | --- | --- |
| `name` | string atau `null` | Wajib tanpa `project_id`, paling panjang 100, unik di antara store workspace yang masih ada. Dengan `project_id` dan kosong: nama proyek, lalu ` 2`, ` 3`, .... |
| `mode` | string enum, wajib | `cache` (tanpa persistensi, `allkeys-lru`: key yang paling lama tidak dipakai dibuang saat penuh, restart mengosongkan isi) atau `persistent` (AOF setiap detik, `noeviction`: tulisan ditolak saat penuh, backup malam). Tidak bisa diubah setelah dibuat. |
| `maxmemory_mb` | integer atau `null` | `32`, `64`, atau `128`. `null` berarti `64`. Agent menerima 16 sampai 512, tetapi v1 hanya menawarkan tiga ukuran ini (`valkeys.sizes_mb`). |
| `region` | string atau `null` | Format region. `null` memakai region proyek (dengan `project_id`), lalu `default_region` profil workspace, lalu region mana pun. |
| `project_id` | uuid atau `null` | Store ditempatkan di node tempat proyek itu sudah berjalan, lalu dipasang di transaksi yang sama; satu-satunya cara memasang store yang masih `provisioning`. |

**Body `PATCH`**: `name` (string, opsional) dan `maxmemory_mb` (`32`, `64`, atau `128`, opsional), minimal satu. `mode` dijawab `422`. Ganti nama tidak mengubah apa pun di node. Mengubah ukuran butuh status `ready` atau `locked` (`409 VALKEY_NOT_READY`) dan tidak ada `ResizeValkey` atau `CreateValkey` yang masih terbuka (`409 VALKEY_BUSY`). Memperbesar diperiksa terhadap jatah workspace dan anggaran node store itu, keduanya tanpa cadangan store itu sendiri. Store persisten menolak mengecil di bawah datanya (`last_failure.code` `valkey_size_below_usage`, `user_fixable` `true`); store cache menerimanya dan membuang key. Bila runtime menolak mengubah batas container di tempat, agent membuat ulang container-nya (`restarted` di audit): store cache kosong, store persisten memuat AOF-nya.

**`ValkeyResource`**

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `id` | string uuid | Juga `valkey_id` di agent. |
| `name` | string | Nama yang dilihat orang. |
| `mode` | string enum | `cache` atau `persistent`. |
| `status` | string enum | `provisioning`, `ready`, `failed`, `deleting`, `locked`. Lihat "Status Valkey". |
| `region` | string atau `null` | Region node store. |
| `maxmemory_mb` | integer (MB) | `maxmemory` yang diterapkan node, atau akan diterapkan setelah pembuatan selesai. |
| `pending_maxmemory_mb` | integer (MB) atau `null` | Ukuran `ResizeValkey` yang masih terbuka. |
| `usage` | object | Bacaan node terakhir, semuanya `null` sampai node melapor: `used_memory_bytes`, `evicted_keys` (sejak store start, mode cache), `errorstat_oom` (tulisan yang ditolak karena penuh, mode persisten), `connected_clients`, `aof_last_write_status` (`ok` atau `err`, hanya mode persisten), `container_status` (status Docker, atau `missing`), `restart_count`, dan `checked_at` (ISO 8601). |
| `projects` | array `{id, name, slug}` | Proyek yang terpasang, urut nama. |
| `connection` | object atau `null` | `{host: string, port: integer}`: alamat store di network privatnya (`REDIS_HOST`) dan `6379`. Terlihat semua anggota; tidak ada yang rahasia, dan alamat itu hanya terjangkau dari proyek yang terpasang. `null` kecuali status `ready` atau `locked`. |
| `last_failure` | object atau `null` | `{command, code, user_fixable, summary, failed_at}` seperti bucket. `user_fixable` `true` hanya untuk `valkey_size_below_usage` dan `valkey_in_use`. |
| `password_rotation` | object atau `null` | Bentuknya sama dengan `key_rotation` bucket. Lihat "Rotasi password Valkey". |
| `created_at`, `updated_at` | string ISO 8601 atau `null` | |

Password dan node tidak pernah muncul di resource ini. `ValkeyAttachmentResource`: `{valkey_id: string, project: {id, name, slug}, redeploy_required: boolean, attached_at: string ISO 8601 atau null}`.

### Status Valkey

| `status` | Arti |
| --- | --- |
| `provisioning` | `CreateValkey` menunggu atau sedang berjalan di node. |
| `ready` | Store berjalan; network dan alamatnya sudah dilaporkan. |
| `failed` | `CreateValkey` gagal, kedaluwarsa, atau melaporkan network atau alamat yang tidak bisa dipakai (audit `valkey.invalid_result`). Hapus lalu buat lagi. Tidak dihitung ke kuota. |
| `deleting` | `DeleteValkey` menunggu atau sedang berjalan. Masih dihitung sampai node selesai. |
| `locked` | User `default` dimatikan dan koneksinya ditutup, jadi aplikasi tidak bisa login; data tetap ada dan backup tetap jalan. Dikunci admin karena penyalahgunaan, atau karena semua proyek yang memakainya ditangguhkan. |

### Ketersediaan Valkey

`GET app/pilot-limits` berisi `valkeys`: `{enabled: boolean, available: boolean, sizes_mb: integer[], default_size_mb: integer}`. `enabled` mengikuti `SAKALA_VALKEY_ENABLED`. `available` bernilai `true` selama fitur menyala dan ada node online yang boleh menerima `CreateValkey`, sudah melaporkan `metadata.valkey`, dan tidak melaporkan `available: false`. `sizes_mb` selalu `[32, 64, 128]` dan `default_size_mb` `64`. Kuotanya ada di `quotas`: `max_valkeys`, `current_valkeys_count` (store yang dihitung), `max_valkey_memory_mb`, dan `current_valkey_memory_mb` (jumlah `maxmemory` yang dicadangkan, bukan yang terpakai). Semua field ini selalu ada, juga saat fitur mati.

### Penempatan dan kuota Valkey

Store ditempatkan di node `managed-valkey` yang aktif, protokolnya didukung, dan sudah melaporkan `metadata.valkey`. Dengan `project_id` dan proyek yang sudah berjalan, hanya node proyek itu yang boleh; tanpa itu hanya node di region yang diminta (atau di mana pun). Anggaran node mengikuti rumus agent: `metadata.valkey.capacity_mb` harus muat Σ(`maxmemory_mb` + 64) semua store node itu yang tidak `failed`, termasuk yang baru. Di antara node online yang muat, node yang perannya menjawab didahulukan, lalu sisa anggaran terbesar, lalu heartbeat terbaru; bila tidak ada yang online tetapi ada node offline yang muat, store menunggunya. Tidak ada kandidat: `409 VALKEY_UNAVAILABLE`; ada tetapi tidak muat: `409 VALKEY_CAPACITY_UNAVAILABLE`. Store tidak pernah pindah node. Urutan lock: workspace, node (`FOR NO KEY UPDATE`, sama seperti heartbeat, supaya insert command untuk node itu tidak menunggu), store, lalu proyek. Agent tetap memeriksa ulang anggaran dan pool network-nya.

`max_valkeys` membatasi jumlah store yang dihitung (`provisioning`, `ready`, `deleting`, `locked`), `max_valkey_memory_mb` membatasi jumlah `reserved_maxmemory_mb`-nya. Selama resize terbuka cadangannya `max(lama, baru)`; resize yang sukses menjadikannya ukuran baru, yang gagal mengembalikannya. Default kode dan hosted keduanya `0`: memori store dipakai terus (store tidak tidur di v1), jadi workspace dibuka satu per satu lewat profil batas. Store tidak dihitung ke `max_active_containers`.

Setiap menit `valkeys:check-usage` memeriksa store `ready` dan `locked` yang sudah dibaca node. Saat `used_memory_bytes` mencapai 80 % `maxmemory_mb`, owner dan member menerima notifikasi kategori `workspace` ("Valkey hampir penuh"; mode persisten: tulisan baru, termasuk job antrean, akan ditolak; mode cache: key lama akan dibuang), audit `valkey.memory_warning` dicatat, dan `memory_warned_at` diisi; di bawah 80 % tandanya dikosongkan.

### Variabel dan network Valkey

Deployment berikutnya dari proyek yang terpasang membawa field `valkey: {network, host}` di `DeployProject`, sehingga semua container-nya (replika web, worker, release command) dibuat di network proyek dan network store sekaligus, dan menerima variabel ini dalam urutan tetap:

| Variabel | Nilai |
| --- | --- |
| `REDIS_URL` | `redis://:<password>@<host>:6379`, tanpa nomor database. |
| `REDIS_HOST` | Alamat store di network privatnya, misalnya `10.213.0.2`. |
| `REDIS_PORT` | `6379`. |
| `REDIS_PASSWORD` | Password user `default`: 32 huruf dan angka, aman di URL tanpa escape. |

`REDIS_URL` sengaja tanpa `/0`: Laravel menerapkan nomor database dari URL ke koneksi default maupun cache, sehingga `php artisan cache:clear` ikut menghapus job antrean. `REDIS_USERNAME`, `REDIS_DB`, `REDIS_CLIENT`, `QUEUE_CONNECTION`, `CACHE_STORE`, dan `SESSION_DRIVER` tidak di-inject karena mengubah perilaku aplikasi di luar koneksi; Console menyarankannya sebagai variabel proyek biasa.

Variabel proyek dengan nama yang sama menang; network tetap disambungkan. `ProjectResource.valkeys` (0 atau 1 item, hanya saat fitur menyala) berisi `{id, name, mode, status, variables: string[], overridden_variables: string[]}`; daftar project memuat versi ringan `valkeys` `{id, name, status}`. Variabel dibangun saat deployment dibuat dan tidak pernah disimpan sebagai variabel proyek. `RunJob` menyalin `valkey` dari payload `DeployProject` deployment live, jadi job jadwal menjangkau store yang sama.

Deployment proyek yang memasang store selalu ditempatkan di node store itu, apa pun region dan kapasitas node lain; selama node itu offline, command menunggu dan penugasan ulang hanya memilih node itu. Deploy ditolak `409 VALKEY_NOT_READY` selama store belum `ready` atau `locked`, `409 VALKEY_PASSWORD_ROTATING` selama jendela password tidak pasti, dan `409 VALKEY_NODE_MISMATCH` bila proyek sudah berjalan di node lain. Push webhook dilewati dengan `reason` yang sama (huruf kecil) dan notifikasi `project_issue`. Store `locked` tetap meng-inject variabelnya; aplikasi menerima error autentikasi. Kegagalan deploy `valkey_network_unavailable` (network store tidak ada di node) dipetakan sebagai gangguan platform di katalog kegagalan.

Memasang, melepas, rotasi password yang sukses, dan alamat yang berubah setelah `valkeys:reconcile` mengubah `projects.valkey_fingerprint` (identitas, network, alamat, port, dan password store), jadi `redeploy_required` menjadi `true` sampai deployment berikutnya, karena container yang berjalan tidak pernah disambungkan belakangan. Fingerprint itu hanya dihitung selama fitur menyala. Password Valkey disamarkan dari log deployment, event, laporan command, dan pesan `fail` command Valkey.

### Kredensial Valkey

`ValkeyCredentialsResource`: `{host: string, port: integer, password: string, url: string, variables: {nama: nilai}}`, dengan `variables` persis variabel yang di-inject. Hanya store `ready` atau `locked` yang dilayani (`409 VALKEY_NOT_READY`), dan `409 VALKEY_PASSWORD_ROTATING` selama jendela password tidak pasti. Audit `valkey.credentials_viewed` ditulis sebelum respons dikirim. Alamat itu hanya terjangkau dari container proyek yang terpasang, tidak dari internet.

### Rotasi password Valkey

Sama dengan rotasi key bucket, dengan perbedaan ini. Body `redeploy_attached` (boolean, opsional). Butuh status `ready` atau `locked` dan tidak ada rotasi atau `CreateValkey` yang terbuka (`409 VALKEY_BUSY`). Node mengganti password lalu menutup koneksi yang sudah login, jadi aplikasi gagal sampai di-redeploy. Kode yang hasilnya tidak pasti adalah `valkey_unavailable` (store tidak menjawab; perubahan bisa sudah tertulis dan berlaku saat store menyala lagi) dan lease yang habis: password baru yang sama dikirim ulang dengan jeda 15 detik yang berlipat sampai 10 menit (audit `valkey.password_rotation_resent`), paling banyak 10 kiriman, lalu berakhir `unknown`. Jendela password tidak pasti (kiriman yang sudah diambil node, kiriman ulang yang masih terbuka, atau rotasi `unknown`) menolak deploy dan kredensial dengan `409 VALKEY_PASSWORD_ROTATING`; ditutup oleh rotasi baru yang selesai atau `php artisan valkeys:reconcile --valkey=<id>`. Deploy ulang otomatis memakai `trigger` `valkey_password_rotated` dan idempotency key `valkey-password-rotation:{id command}`; hasilnya dicatat di audit `valkey.password_rotation_redeploys_queued`.

### Menghapus Valkey

- Masih terpasang: `409 VALKEY_IN_USE`.
- `provisioning` dengan `CreateValkey` yang masih `Pending`: command dibatalkan, baris di-soft delete, `204`. Sudah diambil node: `409 VALKEY_BUSY`.
- `failed`: `DeleteValkey` tetap dikirim, karena node menyimpan catatan dan alamat store yang gagal sampai dihapus.
- Node menolak (`valkey_in_use`) selama container yang berjalan masih ada di network store, misalnya proyek yang sudah dilepas tetapi belum di-deploy ulang. Status tetap `deleting`; deploy ulang atau hentikan proyek itu, lalu kirim `DELETE` lagi.
- Setelah node melapor, baris di-soft delete, password dikosongkan, dan salinannya di payload command dihapus. Backup store persisten tetap ada sekitar 14 hari.
- Menghapus proyek melepas store-nya (audit `valkey.detached` dengan `reason` `project_deleted`). Menghapus tim butuh store-nya dihapus dulu (`409 WORKSPACE_NOT_EMPTY` dengan `valkeys`). Menghapus akun mengirim `DeleteValkey` untuk store workspace pribadinya.

### Penguncian Valkey

`php artisan valkeys:lock {valkey} --reason=<teks>` (butuh `ready`) dan `php artisan valkeys:unlock {valkey} [--reason=<teks>]` (butuh `locked`) untuk penyalahgunaan; aktor audit `system` dengan `actor_id` `valkeys:lock` atau `valkeys:unlock`. Menangguhkan proyek mengunci store-nya bila semua proyek yang memakai store itu sudah ditangguhkan (store bisa dipakai beberapa proyek satu workspace, jadi proyek lain tidak ikut terputus); membatalkan penangguhan membuka kunci itu, tetapi hanya kunci yang dibuat penangguhan (`lock_source` `suspension`), bukan kunci admin. Keduanya berjalan setelah transaksi penangguhan selesai, di transaksinya sendiri, dengan aktor `project-suspension`. Kunci penangguhan yang baru dilaporkan node setelah proyeknya sudah aktif lagi langsung dibuka.

`php artisan valkeys:reconcile {--node=} {--valkey=}` mengirim ulang `CreateValkey` dengan mode, ukuran, dan password tersimpan untuk setiap store `ready` atau `locked`, misalnya setelah `valkey_not_found` atau node dibangun ulang. Store dengan `CreateValkey`, rotasi, atau resize yang masih terbuka dilewati. `CreateValkey` tidak pernah membuka kunci.

### Audit Valkey

Subject `App\Models\ManagedValkey`. Metadata boleh berisi ID, `mode`, ukuran, `command_id`, `node_id`, `region`, `network`, `host`, dan kode, tidak pernah password atau map `variables`: `valkey.created`, `valkey.provisioned`, `valkey.provisioning_failed`, `valkey.invalid_result`, `valkey.reconciled`, `valkey.renamed`, `valkey.resize_requested`, `valkey.resized` (`from_mb`, `to_mb`, `restarted`), `valkey.resize_failed`, `valkey.delete_requested`, `valkey.deleted`, `valkey.delete_failed`, `valkey.attached`, `valkey.detached`, `valkey.credentials_viewed`, `valkey.password_rotation_requested`, `valkey.password_rotated` (`disconnected_clients`), `valkey.password_rotation_failed`, `valkey.password_rotation_resent`, `valkey.password_rotation_redeploys_queued`, `valkey.lock_requested` (`lock_source`, `reason`), `valkey.locked`, `valkey.lock_failed`, `valkey.unlock_requested`, `valkey.unlocked`, `valkey.unlock_failed`, `valkey.memory_warning`.

## Jadwal

Jadwal (ADR-022) menjalankan perintah proyek pada waktu tertentu di container sekali jalan dari image deployment live, lewat command agent `RunJob`. API adalah satu-satunya penjadwal. Fitur ini hanya aktif bila `SAKALA_SCHEDULES_ENABLED=true`; selama mati, endpoint di bawah dijawab `404` dan `schedules:dispatch` tidak melakukan apa pun. `GET app/pilot-limits` memberi tahu Console lewat `schedules.enabled`.

### Endpoint jadwal

| Method | Path | Keterangan |
| --- | --- | --- |
| `GET` | `/api/v1/app/projects/{project}/schedules` | Jadwal proyek, urut dibuat, masing-masing dengan `latest_run`. Semua anggota. |
| `POST` | `/api/v1/app/projects/{project}/schedules` | Buat jadwal, `201`. Owner dan member; viewer `403`. |
| `GET` | `/api/v1/app/projects/{project}/schedules/{schedule}` | Satu jadwal. |
| `PATCH` | `/api/v1/app/projects/{project}/schedules/{schedule}` | Ubah sebagian field. |
| `DELETE` | `/api/v1/app/projects/{project}/schedules/{schedule}` | Hapus jadwal dan riwayatnya, `204`; run yang terbuka dihentikan dulu. |
| `GET` | `/api/v1/app/projects/{project}/schedules/{schedule}/runs` | Riwayat run, terbaru dulu, cursor pagination (`per_page` 1 sampai 50, default 20). |
| `POST` | `/api/v1/app/projects/{project}/schedules/{schedule}/runs` | Run now, `201`. Owner dan member, dan butuh persetujuan dokumen terbaru. Pada proyek yang ditangguhkan dijawab `409 SCHEDULE_RUN_REFUSED` dengan `reason` `project_suspended`. |
| `POST` | `/api/v1/app/projects/{project}/schedules/{schedule}/runs/{run}/cancel` | Stop run: `200` bila run langsung `cancelled`, `202` bila node masih harus menghentikannya. Tetap boleh pada proyek yang ditangguhkan. |
| `GET` | `/api/v1/app/projects/{project}/schedules/{schedule}/runs/{run}/logs` | Output run, urut lama ke baru, cursor pagination. Barisnya membawa `process: "job"` dan ikut retensi log deployment. |

Field jadwal: `name` (paling panjang 100), `command` (satu baris 1 sampai 1000 karakter), `cron_expression` (lima bagian standar: menit, jam, tanggal, bulan, hari; makro seperti `@daily` ditolak), `timezone` (nama zona waktu, default `Asia/Jakarta`), `timeout_seconds` (1 sampai 600, default 300), dan `enabled` (default `true`). Waktu di respons dalam UTC ISO 8601; `timezone` hanya menentukan cara membaca ekspresi dan cara Console menampilkannya. Ekspresi ditolak `422` pada `cron_expression` bila dua dari 1000 slot berikutnya lebih rapat dari `min_schedule_interval_minutes` workspace. Membuat atau mengaktifkan jadwal saat workspace sudah punya jadwal aktif sebanyak `max_schedules` dijawab `422 SCHEDULE_LIMIT_EXCEEDED`. Mengubah ekspresi atau zona waktu, atau mengaktifkan jadwal, menghitung slot berikutnya dari sekarang, jadi slot yang sudah lewat tidak pernah dijalankan. Mengaktifkan jadwal yang dijeda menghapus jedanya dan hitungan gagalnya.

Respons jadwal juga membawa `next_run_at` (`null` selama nonaktif), `health` (`healthy` atau `failing`), `consecutive_failures`, `paused_at`, dan `pause_reason` (`consecutive_failures` atau `null`).

### Run

`schedules:dispatch` berjalan setiap menit di satu server. Setiap slot jatuh tempo jadwal aktif dicatat sebagai satu run, unik per jadwal dan slot, lalu diputuskan dengan urutan berikut:

1. Slot yang sudah lewat dari tenggat mulainya (10 menit setelah slot, atau slot berikutnya bila lebih cepat) dicatat `missed` dengan `reason` `dispatcher_late` dan tidak pernah dijalankan terlambat. Bila penjadwal terhenti beberapa slot, slot pertama yang terlewat dan slot terakhir dicatat, bukan setiap slot di antaranya.
2. Proyek dihapus atau ditangguhkan, run jadwal yang sama masih terbuka, tidak ada deployment live, atau node-nya belum mengiklankan `scheduled-jobs`: `skipped` dengan `reason` `project_deleted`, `project_suspended`, `overlap`, `no_live_deployment`, atau `node_unsupported`, atau `static_files` bila deployment live disajikan sebagai file statis tanpa container (tidak ada container untuk menjalankan job, jadi `RunJob` tidak pernah dikirim).
3. Workspace sudah menjalankan run sebanyak `max_concurrent_job_runs`: `waiting` dengan `reason` `concurrency_limit`. Dicoba lagi setiap menit, dan menjadi `missed` dengan alasan yang sama bila tenggatnya lewat.
4. Selain itu `queued` dengan command `RunJob` yang dipin ke node deployment live.

Run tidak pernah membangunkan proyek: proyek yang tidur tetap tidur dan run-nya berjalan dari image yang disimpan node. Status run selanjutnya: `running` saat node mengambilnya, lalu `succeeded`, `failed`, `timed_out`, `cancelled`, `lost` (node berhenti melapor selama run), atau `missed` dengan `reason` `not_started` (node tidak mengambilnya sebelum tenggat). `exit_code` diambil dari event `job.finished` agent dan disimpan sebagai field; `error_summary` menjelaskan kegagalan dalam bahasa Indonesia, dan `reason_message` menjelaskan `reason`. Tidak ada yang dicoba ulang otomatis, jadi job harus aman dilewati dan aman dijalankan lagi.

Run now mengikuti aturan yang sama, tanpa slot (`scheduled_for` `null`, `trigger` `manual`), juga untuk jadwal yang nonaktif. Alasan yang akan membuat slot dilewati menolak permintaan dengan `409 SCHEDULE_RUN_REFUSED` dan tidak mencatat apa pun; workspace yang penuh membuat run `waiting`.

Setiap jadwal menyimpan 100 run terbaru (`SAKALA_SCHEDULE_RUNS_KEPT`). Run `failed`, `timed_out`, dan `lost` dihitung sebagai kegagalan beruntun. Owner dan member diberi tahu saat jadwal mulai gagal (in-app dan email `project_issue`) dan saat pulih (in-app), tidak pada setiap kegagalan. Setelah 10 kegagalan berturut-turut (`SAKALA_SCHEDULE_PAUSE_AFTER_FAILURES`) jadwal dinonaktifkan dengan `paused_at`, dicatat di audit, dan diberitahukan. Menghapus proyek menghentikan run yang terbuka dan menghapus jadwalnya.

### Audit jadwal dan worker

`project.process_created`, `project.process_updated`, `project.process_deleted`, `project.schedule_created`, `project.schedule_updated`, `project.schedule_deleted`, `project.schedule_run_requested` (Run now), `project.schedule_run_cancel_requested` (Stop run), dan `project.schedule_paused` (oleh `schedules:dispatch`) dengan proyek sebagai subject. Metadata berisi ID, nama, dan field yang berubah, tidak pernah variabel proyek.

## Notifikasi

Notifikasi in-app memakai database notification Laravel; sebagian juga dikirim lewat email (lihat [Email notifikasi](#email-notifikasi)). Kategori: `deployment_success`, `deployment_failure`, `project_issue` (workload crash, auto-deploy dilewati, database yang diminta untuk deploy proyek gagal dibuat, custom domain bermasalah), `account_security` (kata sandi dan email), `workspace` (tim), `project_uptime` (aplikasi yang berjalan tidak menjawab pemeriksaan uptime, lalu menjawab lagi; lihat [Uptime](#uptime)), dan `quota` (kuota workspace hampir atau sudah habis; lihat [Pemberitahuan kuota](#pemberitahuan-kuota)). `GET` dan `PATCH /notification-preferences` ikut punya `workspace`, `project_uptime`, dan `quota`, default `true`.

Kategori `workspace` dikirim untuk:

- undangan ke alamat terverifikasi akun, dengan `invitation_id`;
- undangan yang diterima, ke pengundangnya, dengan `invitation_id` dan `workspace_id`;
- perubahan peran oleh owner lain, ke anggota itu, dengan `workspace_id`;
- dikeluarkan dari tim oleh owner, ke anggota itu, tanpa `workspace_id` karena timnya tidak bisa dibuka lagi.
- penyimpanan database workspace mencapai 80% kuota, dan database workspace dikunci karena kuota penuh, ke owner dan member, dengan `workspace_id`. Pemberitahuan penguncian mengabaikan preferensi ini. Lihat [Database](#database).

Keluar sendiri atau mengubah peran sendiri tidak mengirim apa pun. Email undangan tidak terpengaruh preferensi ini.

Notifikasi project sampai ke owner dan member workspace-nya, tidak ke viewer; di workspace pribadi itu berarti pemiliknya, sama seperti sebelumnya. Kabar deployment (`deployment_success`, `deployment_failure`) hanya sampai ke orang yang memintanya selama ia masih owner atau member, dan ke semua owner serta member bila tidak.

| Endpoint | Hasil |
| --- | --- |
| `GET /api/v1/app/notifications` | Terbaru dulu, `page`, `per_page` (maks. 50), `unread=1`. |
| `GET /api/v1/app/notifications/unread-count` | `{ "data": { "count" } }` |
| `POST /api/v1/app/notifications/{id}/read` | Resource notifikasi. Idempoten, `read_at` pertama dipertahankan. Milik orang lain `404`. |
| `POST /api/v1/app/notifications/read-all` | `204` |
| `GET`, `PATCH /api/v1/app/notification-preferences` | Satu boolean in-app per kategori (default `true`), plus objek `email` untuk kategori yang bisa diemail. `PATCH` boleh sebagian. Lihat [Email notifikasi](#email-notifikasi). |

Satu crash menghasilkan satu notifikasi `project_issue`: heartbeat berikutnya yang masih melaporkan crash tidak mengirim lagi, begitu juga setelah redeploy gagal, dan pemulihan tidak mengirim apa pun. Crash baru setelah workload pulih mengirim lagi. Selama ada deployment baru yang berjalan, heartbeat tidak mengubah `runtime_status`.

Bentuk item: `id`, `category`, `title`, `message`, `project_id`, `deployment_id`, `invitation_id`, `workspace_id`, `read_at`, `created_at`. Empat ID itu string atau `null`; `invitation_id` hanya diisi notifikasi `workspace`, `workspace_id` hanya oleh `workspace` dan `quota`, dan notifikasi lama tidak memilikinya. Kategori yang dimatikan tidak membuat notifikasi sama sekali, kecuali pemberitahuan penangguhan. Notifikasi baru juga dibroadcast pada channel privat `users.{id}` dengan event `notification.created` dan field yang sama. Kiriman terjadi setelah transaksi commit, dan kegagalannya dilaporkan tanpa menggagalkan laporan agent yang memicunya.

Tidak ada data contoh di luar test. Notifikasi lebih tua dari `SAKALA_NOTIFICATION_RETENTION_DAYS` dihapus `notifications:prune`, dijadwalkan harian.

### Email notifikasi

Deployment gagal, aplikasi yang berhenti sendiri, dan push yang dilewati auto-deploy juga dikirim lewat email, supaya orang yang sedang tidak membuka Console tetap tahu. Email adalah channel kedua yang diatur terpisah dari lonceng: mematikan lonceng satu kategori tidak mematikan email-nya, dan sebaliknya.

Preferensi ada di respons `GET` dan `PATCH /api/v1/app/notification-preferences`, di objek `email`:

```json
{
  "data": {
    "deployment_success": true,
    "deployment_failure": true,
    "project_issue": true,
    "account_security": true,
    "workspace": true,
    "project_uptime": true,
    "quota": true,
    "email": {
      "deployment_success": false,
      "deployment_failure": true,
      "project_issue": true,
      "project_uptime": true,
      "quota": true
    }
  }
}
```

| Field | Tipe | Default | Isi |
| --- | --- | --- | --- |
| `email.deployment_failure` | boolean, selalu ada | `true` | Deployment gagal. |
| `email.project_issue` | boolean, selalu ada | `true` | Aplikasi yang sedang berjalan berhenti sendiri (crash), push yang tidak di-deploy auto-deploy (batas workspace, build per jam, akses repository, proyek ditangguhkan, dan sebab lain di `project.auto_deploy_skipped`), dan custom domain yang bermasalah (lihat [Custom domain](CUSTOM_DOMAINS.md#notifikasi)). |
| `email.project_uptime` | boolean, selalu ada | `true` | Aplikasi yang sedang berjalan tidak menjawab pemeriksaan uptime (`app_unreachable`), dan jawabannya lagi (`app_recovered`), hanya bila email tidak menjawabnya terkirim. |
| `email.quota` | boolean, selalu ada | `true` | Kuota workspace milik akun ini hampir atau sudah habis (lihat [Pemberitahuan kuota](#pemberitahuan-kuota)). |
| `email.deployment_success` | boolean, selalu ada | `false` | Deployment berhasil. Mati secara default karena hanya kabar baik yang cukup dilihat di lonceng. |

`account_security` dan `workspace` tidak punya preferensi email dan tidak muncul di `email`. Email yang penting untuk keduanya sudah dikirim tanpa melihat preferensi (ganti email ke alamat lama, undangan ke alamat yang diundang). Nilai `null` di database berarti default di atas.

`PATCH` menerima flat boolean untuk lonceng dan `email` untuk email, boleh sebagian, boleh keduanya dalam satu request, misalnya `{ "email": { "deployment_success": true } }`. Respons selalu berisi semua field. `email` harus objek; kunci selain lima di atas (misalnya `email.workspace`) dan nilai yang bukan boolean dijawab `422` dengan error di `email` atau `email.<kategori>`, tanpa mengubah apa pun.

Siapa yang dikirimi email:

- deployment gagal atau berhasil: orang yang meminta deployment selama ia masih owner atau member workspace, dan semua owner workspace;
- aplikasi berhenti sendiri: orang yang meminta deployment yang sedang berjalan, dengan syarat yang sama, dan semua owner;
- push dilewati: akun yang dipakai push untuk deploy (pembuat proyek selama masih bisa deploy, atau owner tertua), dan semua owner.
- worker berhenti sendiri (`worker_crashed`, ADR-022): orang yang meminta deployment yang sedang berjalan, dengan syarat yang sama, dan semua owner;
- jadwal mulai gagal (`schedule_failing`) atau dijeda setelah gagal berturut-turut (`schedule_paused`): semua owner. Ketiganya berkategori `project_issue`, dan pulihnya worker atau jadwal hanya diberitahukan di lonceng.
- custom domain akan dinonaktifkan, dinonaktifkan, aktif lagi, atau dilepas ke proyek lain (`custom_domain_*`, ADR-024): semua owner, dan orang yang menambahkan domain selama ia masih owner atau member, juga berkategori `project_issue` (lihat [Custom domain](CUSTOM_DOMAINS.md#notifikasi)).
- aplikasi tidak menjawab (`app_unreachable`) dan menjawab lagi (`app_recovered`), kategori `project_uptime`: orang yang meminta deployment yang sedang berjalan, dengan syarat yang sama, dan semua owner. Crash yang sudah dilaporkan agent tidak dipantau, jadi selama itu tidak ada email tidak menjawab; kedua email tetap bisa datang untuk satu rangkaian masalah, misalnya aplikasi hang lalu mati, atau berhenti crash tetapi tetap tidak menjawab (lihat [Uptime](#uptime)). Email menjawab lagi hanya dikirim bila email tidak menjawab insiden itu terkirim ke sedikitnya satu penerima.

Viewer tidak pernah dikirimi email. Di workspace pribadi semuanya berarti pemiliknya. Penerima dengan email kategori itu mati, atau alamat yang belum terverifikasi, dilewati. Tidak ada email sama sekali bila `sakala.email_delivery_enabled` mati. Penerima lonceng tidak berubah: kabar deployment ke peminta (atau semua owner dan member bila ia sudah tidak bisa mengelola proyek), crash dan push dilewati ke semua owner dan member.

Email tetap dikirim walaupun peminta sedang membuka halaman deployment itu. API tidak tahu siapa yang sedang menonton, deployment bisa gagal beberapa menit setelah tab ditutup, dan penggabungan di bawah sudah membatasi jumlahnya.

Penggabungan: untuk setiap penerima, project, dan jenis kabar (`deployment_failed`, `deployment_succeeded`, `app_crashed`, `auto_deploy_skipped`, `app_unreachable`, `app_recovered`, dan seterusnya), email dikirim paling banyak sekali dalam `SAKALA_NOTIFICATION_EMAIL_COALESCE_MINUTES` menit (default 30). Kabar di dalam jendela itu tidak diemail, tetapi dihitung, dan email berikutnya setelah jendela lewat menyebut jumlahnya ("Ada 2 kegagalan lagi di proyek ini sejak email terakhir."). Jenisnya dipisah supaya push yang dilewati tidak menahan email crash. Lonceng tetap mendapat setiap kabar. Kalau tidak ada kabar lagi setelah jendela lewat, jumlah yang ditahan tidak dikirim tersendiri.

Email dikirim lewat queue setelah transaksi commit. Isinya nama proyek, nomor deployment, tahap yang gagal, ringkasan dan saran dari classifier kegagalan (`failure.summary`, `failure.recovery_hint`), atau alasan push dilewati. Log dan `failure.detail` tidak pernah masuk email. Tombolnya membuka halaman deployment di Console (`/projects/{id}/deployments/{deploymentId}`), atau halaman proyek untuk push yang dilewati.

#### Pemberitahuan kuota

`quotas:check` berjalan tiap 15 menit dan membandingkan angka di [Pemakaian terhadap Batas](#pemakaian-terhadap-batas) dengan yang dilihatnya sebelumnya. Fitur ini mati secara default (`SAKALA_QUOTA_NOTICES_ENABLED`); selama mati tidak ada yang dicatat.

| Kuota | Lonceng | Email |
| --- | --- | --- |
| `projects`, `active_containers`, `worker_containers`, `schedules`, `custom_domains`, `databases`, `buckets`, `valkeys` | Batas 2 ke atas | Batas 5 ke atas |
| `database_storage` | Sudah dikirim pemeriksaan ukurannya sendiri, kategori `workspace` | Ya |
| `bucket_usage`, `valkey_usage` (mode persisten) | Hanya `reached`; yang 80% sudah dikirim pemeriksaan ukurannya sendiri, kategori `workspace` | Ya |
| `builds_per_hour`, `active_deployments`, `bucket_allocation`, `valkey_allocation`, `valkey_usage` (mode cache) | Tidak | Tidak |

Batas kecil tidak diemail karena memakai semuanya adalah pemakaian biasa, dan batas 1 tidak diberitahukan karena satu-satunya cara memakainya adalah menghabiskannya, kecuali pemakaiannya melebihi batas itu, misalnya setelah batasnya diturunkan. Build dan deployment berjalan sudah berubah sebelum pesannya dibaca, alokasi yang penuh adalah pemakaian biasa, dan Valkey mode cache memang berjalan penuh.

- **Dua tingkat:** `warning` mulai 80% dan `reached` di 100%.
- **Sekali per lintasan.** Tingkat yang sudah diberitahukan tidak dikirim lagi sampai pemakaiannya turun di bawah 70% lalu naik lagi. Lintasan baru yang datang kurang dari 7 hari setelah pemberitahuan yang sama ditunda sampai 7 hari itu lewat, dan hanya dikirim saat pemakaiannya setinggi itu. Lonceng dan email dihitung sendiri-sendiri, dan naik dari `warning` ke `reached` tidak ditunda.
- **Perubahan batas.** Kuota yang menjadi hampir habis karena batasnya diturunkan, misalnya admin mengubah profil yang dipakai banyak workspace, hanya muncul di lonceng, tanpa email. Batas yang berubah juga memulai hitungan baru.
- **Digabung.** Semua yang melintas di satu pemeriksaan menjadi satu notifikasi dan satu email per workspace. Setelah sebuah email, workspace itu tidak dikirimi email kuota lagi selama `SAKALA_NOTIFICATION_EMAIL_COALESCE_MINUTES`; yang melintas sementara itu ikut email berikutnya, kecuali sudah turun lagi.
- **Awal yang diam.** Pemeriksaan pertama sebuah workspace yang umurnya lebih dari 24 jam hanya mencatat. Jadi menyalakan fitur ini, atau menyalakannya lagi, tidak mengirim apa pun tentang keadaan yang sudah ada.
- **Penerima.** Lonceng ke owner dan member, email hanya ke owner dengan alamat terverifikasi. Viewer tidak pernah, termasuk pengajar di ruang peserta: di sana pemiliknya adalah peserta, dan pesannya mengarahkan ke pengajar. Kategorinya `quota`, dan lonceng serta email-nya masing-masing bisa dimatikan; penguncian database tetap selalu dikabarkan lewat lonceng.

Keadaan terakhir setiap kuota ada di `workspace_quota_states`, yang ikut terhapus bersama workspace-nya.

#### Berhenti berlangganan tanpa login

Setiap email punya tautan bertanda tangan yang mematikan email kategori itu untuk penerimanya, tanpa sesi:

| Endpoint | Hasil |
| --- | --- |
| `POST /api/v1/public/notifications/unsubscribe?category={kategori}&user={id}&signature={hmac}` | `200 { "data": { "category": "deployment_failure", "email": false } }`. Idempoten. Hanya `email.<kategori>` yang berubah; lonceng dan kategori lain tetap. Tanda tangan salah atau query diubah `403 { "message": "Invalid signature." }`; kategori tanpa email `422` di `category`; akun yang sudah dihapus `404`. Dibatasi `SAKALA_NOTIFICATION_UNSUBSCRIBE_RATE_LIMIT` per IP. |
| `GET` di alamat yang sama | `302` ke Console `/notifications/unsubscribe?{query yang sama}`. Tidak mengubah apa pun, karena pemindai tautan di mailbox sekolah dan kantor membuka setiap tautan. |

Header `List-Unsubscribe` berisi alamat `POST` itu, dan `List-Unsubscribe-Post: List-Unsubscribe=One-Click`, sehingga Gmail dan klien lain bisa menampilkan tombol berhenti berlangganan sendiri (RFC 8058). Tautan di footer email membuka halaman Console. Halaman itu menampilkan nama kategori dari `category`, meminta konfirmasi, lalu mengirim `POST` ke `{API}/api/v1/public/notifications/unsubscribe?{query}` dengan query string persis seperti yang diterimanya: tanda tangan menghitung query byte per byte, jadi urutan dan encoding-nya tidak boleh diubah. Route ini stateless, tanpa cookie dan CSRF.

Tautan tidak kedaluwarsa, supaya email lama tetap bisa dipakai. Mengganti `APP_KEY` membatalkan semuanya.

## Profile Contract

### Update Profile

`PATCH /api/v1/app/profile`

Authentication menggunakan authenticated session (`web` guard). Profile target selalu berasal dari authenticated user, sehingga user tidak dapat menentukan user/profile lain sebagai target update.

Request bersifat partial. Field yang dapat dikirim:

| Field      | Type   | Constraints                             |
| ---------- | ------ | --------------------------------------- |
| `name`     | string | Maks. 255 karakter                      |
| `username` | string | Unique, format valid, maks. 50 karakter |
| `avatar`   | file   | PNG, JPG, JPEG, WebP, maks. 1 MB        |

Satu atau beberapa field dapat diperbarui dalam satu request.

`email` tidak termasuk field yang dapat diperbarui melalui endpoint ini; lihat [Autentikasi](AUTHENTICATION.md#keamanan-akun).

`DELETE /api/v1/app/profile/avatar` menghapus foto yang diunggah sekaligus foto salinan dari provider OAuth, lalu mengembalikan `UserResource`. Foto dari provider tidak kembali saat login berikutnya.

`UserResource` juga menyertakan `created_at`, `has_password`, dan `pending_email`. Profil onboarding (`role`) menerima `developer`, `devops`, `architect`, `student`, `mentor`, dan `other`.

### Avatar Storage Contract

Avatar disimpan menggunakan configured filesystem melalui logical disk `avatars`.

Database menyimpan **object key** pada:

```text
users.avatar_path
```

Contoh:

```text
avatars/<generated-filename>.jpg
```

Database tidak menyimpan public URL sebagai source of truth.

`avatar_url` pada response dihasilkan oleh `AvatarUrlResolver` berdasarkan `avatar_path`. Jika `avatar_path` tidak tersedia, resolver menggunakan `avatar_url` lama sebagai fallback untuk identity yang berasal dari OAuth.

Ketika avatar diganti:

1. Avatar baru disimpan terlebih dahulu.
2. `avatar_path` user diperbarui setelah penyimpanan berhasil.
3. Setelah database update berhasil, avatar lama dihapus.
4. Jika database update gagal setelah avatar baru tersimpan, avatar baru dibersihkan.

Update `name` atau `username` tanpa mengirim avatar tidak akan memengaruhi avatar yang sudah tersimpan.

## Admin Signals Endpoint

Endpoint admin menyediakan ringkasan sinyal operasional agregat untuk keperluan observabilitas pilot:

### GET /api/v1/admin/signals

Hanya dapat diakses oleh user dengan role `admin`. Endpoint menerima parameter query opsional `from` dan `to` (ISO 8601 date). Response berbentuk Resource dengan field `data.signals` yang berisi array record sinyal agregat per window waktu.

Response structure:

```json
{
  "data": {
    "from": "2026-09-01T00:00:00+00:00",
    "to": "2026-09-14T12:00:00+00:00",
    "signals": [
      {
        "signal_type": "deployment_attempt",
        "count": 42,
        "scope": "global",
        "scope_id": null,
        "tags": {},
        "collected_at": "2026-09-14T11:00:00+00:00"
      }
    ]
  }
}
```

Signal types yang tersedia:
- `deployment_attempt`
- `successful_deployment`
- `active_projects`
- `rejected_limits`
- `agent_failure`
- `repeated_build_failure`
- `manual_intervention`

Endpoint ini tidak mengekspos data pribadi (nama, email) maupun secret. Field `tags` hanya berisi metadata operasional seperti `failure_code` atau `limit_name`.

## API Admin

Semua endpoint admin ada di `/api/v1/admin` (`routes/api/v1/admin.php`) dan dijaga middleware `auth:web` lalu `can:admin`. Gate `admin` hanya lolos untuk `users.role = admin`, dan peran dibaca ulang di setiap request, jadi admin yang diturunkan kehilangan akses di request berikutnya. Tamu menerima `401`, pengguna biasa `403`. ID yang tidak ada tetap `404`, karena route model binding berjalan sebelum gate. Console hanya menyembunyikan menu admin; API yang menentukan.

Setiap aksi yang mengubah sesuatu wajib membawa `reason` (maks. 500) dan menulis `audit_events` dengan pelaku, alamat IP, user agent, dan `metadata.reason`. Mengulang aksi yang tidak mengubah apa pun (peran yang sama, profil yang sama, status yang sama, revoke kedua) tidak menulis audit baru. Secret, token, hash kata sandi, dan nilai environment variable tidak pernah ada di response maupun metadata audit.

Perubahan peran lewat `php artisan user:admin` di server juga diaudit (`user.role_changed`, dan `user.admin_created` untuk akun baru), dengan `actor.type` `system`, `actor.id` `cli`, `metadata.os_user`, dan tanpa alamat IP atau user agent. Lihat `docs/DEVELOPMENT.md#akun-admin`.

### Daftar, Pagination, dan Rentang Waktu

Semua daftar memakai pagination server: `page`, `per_page` (1 sampai 100, default 25), dengan `meta` dan `links` standar, urut dari yang terbaru. Seperti semua daftar dengan nomor halaman, `page` yang tidak masuk akal besarnya dijawab `422` pada `page`, sedangkan halaman setelah yang terakhir tetap daftar kosong. `search` mencocokkan beberapa kolom tanpa membedakan huruf besar dan kecil (`ILIKE` di PostgreSQL).

Endpoint dengan rentang waktu menerima `range`: `7d`, `30d`, `90d`, `custom` (dengan `from` dan `to` berformat `Y-m-d`, paling panjang 366 hari), dan `all` bila disebutkan. Rentang selalu berupa hari penuh WIB (`Asia/Jakarta`, UTC+7 tanpa DST): `7d` adalah hari ini ditambah enam hari sebelumnya, dan `to` adalah tengah malam WIB berikutnya (eksklusif). `range` di response memuat `key`, `from`, `to` (UTC, ISO 8601), dan `timezone`. Hitungan deployment memakai `created_at`.

### Endpoint

| Endpoint | Hasil |
| --- | --- |
| `GET overview` | Dashboard. `range` (default `30d`, tanpa `all`). Lihat "Overview". |
| `GET users` | `search` (nama, username, email), `role`, `verified`. Setiap akun membawa `two_factor_enabled` (boolean) dan `two_factor_enabled_at` (ISO 8601, `null` bila tidak aktif). |
| `GET users/{user}` | Akun, `workspaces` dengan peran dan jumlah project, `personal_workspace_quota` (batas efektif dan pemakaian), `owned_teams_count`, `effective_max_owned_teams`, 20 audit event terbaru tempat akun ini pelaku atau subjek. |
| `PATCH users/{user}/role` | Body `role` (`user`, `admin`), `reason`. Admin dengan verifikasi dua langkah butuh konfirmasi baru (`403 REAUTHENTICATION_REQUIRED`). `409 ADMIN_SELF_DEMOTION` atau `LAST_ADMIN`. |
| `PATCH users/{user}/team-limit` | Body `max_owned_teams` (0 sampai 1000, atau `null` untuk default konfigurasi), `reason`. Batas di bawah jumlah tim yang sudah dimiliki hanya menahan tim baru. |
| `POST users/{user}/two-factor/reset` | Body `reason`. Menghapus verifikasi dua langkah akun yang kehilangan perangkatnya. Butuh konfirmasi baru dari admin (`403 REAUTHENTICATION_REQUIRED`). `409 TWO_FACTOR_SELF_RESET`, `TWO_FACTOR_RESET_TARGET_IS_ADMIN`, atau `TWO_FACTOR_NOT_ENABLED`. Audit `user.two_factor_reset`. Ikuti [cara memastikan orangnya](AUTHENTICATION.md#reset-oleh-admin). |
| `PUT users/{user}/limit-profile` | Body `limit_profile_id` (atau `null`), `reason`. Dipasang ke workspace pribadi user. |
| `GET workspaces` | `search` (nama, slug), `type`, `limit_profile_id`. |
| `GET workspaces/{workspace}` | Workspace, `members` (dengan email), `projects`, `quota`. |
| `GET workspaces/{workspace}/usage` | Pemakaian terukur, sama dengan endpoint anggota ([Metering Pemakaian](USAGE_METERING.md#membaca-pemakaian)). `404` selama metering mati. |
| `GET workspaces/{workspace}/quotas` | Pemakaian terhadap batas, lihat [Pemakaian terhadap Batas](#pemakaian-terhadap-batas). |
| `PUT workspaces/{workspace}/limit-profile` | Body `limit_profile_id` (atau `null`), `reason`. Audit `workspace.limit_profile_changed`. |
| `GET`, `POST limit-profiles`; `GET`, `PATCH`, `DELETE limit-profiles/{limitProfile}` | Profil batas dengan `workspaces_count`, `idle_sleep_minutes` (`null` mengikuti global, `0` tidak pernah tidur, 1 sampai 10080 menit), `max_replicas` (`null` berarti 1, atau 1 sampai 10), `max_builds_per_hour` (`null` mengikuti `SAKALA_PROJECT_MAX_BUILDS_PER_HOUR`, atau 1 sampai 1000 deployment yang mem-build per 60 menit; deployment yang memakai ulang image tidak dihitung), `default_region` (`null` berarti region mana pun, lihat [Region dan Penempatan](#region-dan-penempatan)), `max_databases` (`null` mengikuti `SAKALA_DATABASE_DEFAULT_MAX_COUNT`, `0` tidak boleh punya database, atau sampai 1000), dan `max_database_storage_mb` (`null` mengikuti `SAKALA_DATABASE_DEFAULT_MAX_STORAGE_MB`, `0` tanpa penyimpanan sehingga semua database workspace dikunci, atau sampai 1048576 MB). Perubahannya tercatat di `limit_profile.created` dan `limit_profile.updated` seperti field lain. `GET workspaces/{workspace}` menyajikan nilai efektifnya di `quota.limits.idle_sleep_minutes`, `quota.limits.max_replicas`, dan `quota.limits.max_builds_per_hour` (`null` berarti tanpa batas), dan `quota.usage.active_containers` menghitung replika. `quota.limits` juga memuat `max_databases` dan `max_database_storage_mb` efektif, dan `quota.usage` memuat `databases` dan `database_storage_bytes`. `PATCH` sebagian. `DELETE` membawa `reason` di body dan dijawab `409 LIMIT_PROFILE_IN_USE` (dengan `workspaces`) selama masih dipakai. |
| `GET projects` | `search` (nama, slug, `owner/repo`), `status`, `runtime_status` (termasuk `sleeping`), `workspace_id`, `suspended`, `idle_sleep_blocked`. Project yang dihapus tidak ikut. Setiap project membawa `idle_sleep_blocked` (boolean): `true` bila sapuan tidur otomatis berhenti mencoba deployment aktifnya karena node menjawab `runtime_workload_not_found` (lihat "Tidur Otomatis"). |
| `GET projects/{project}` | Project, `deployments_count`, `effective_port`, 20 control request terbaru dengan `reason`. Aksi stop, suspend, unsuspend, dan reconcile tetap seperti di "Project Control". |
| `GET deployments/failures` | Deployment `failed` lintas project. `range` (default `30d`, boleh `all`), `category`, `code`, `search` (nama atau slug project, termasuk project yang menunggu purge). |
| `GET deployments/failure-summary` | Jumlah per kategori dan per kode untuk `range`, dengan `previous_count` untuk jendela sebelumnya (`null` untuk `all`). |
| `GET deployments/{deployment}` | `deployment` (sama dengan `DeploymentResource`), `project`, `requested_by`, `agent_node`, `duration_seconds`. |
| `GET deployments/{deployment}/events`, `/logs` | Sama dengan endpoint member untuk deployment itu, termasuk parameter cursor dan `order`. |
| `GET agents` | `search` (nama, agent ID, hostname), `status`, `auth_status`, `never_seen`. Lihat "Runtime Node". |
| `POST agents` | Body `name`, `description`, `reason`. `201` dengan `agent` dan `token`. |
| `GET agents/{agent}` | Node. |
| `POST agents/{agent}/rotate` | Body `reason`. Token baru sekali tampil; token lama langsung tidak berlaku. |
| `POST agents/{agent}/revoke` | Body `reason`. Node tidak bisa autentikasi atau menerima command lagi. Idempoten. |
| `GET agents/{agent}/commands` | Riwayat command node: `type`, `status`, project, `deployment_id`, waktu, `error_code`, `error_message` (sudah diredaksi), `reports_count`. Filter `type`, `status`. |
| `GET agents/{agent}/commands/{command}` | Command dengan sampai 200 report terbaru. Command milik node lain `404`. |
| `GET edges` | Semua instance Sakala Edge (token Edge, termasuk yang dicabut), urut menurut `name`, tanpa pagination: versi, revisi yang disajikan dan revisi sekarang, status, `healthy`, `unhealthy_reasons`, `unhealthy_since`. Lihat [EDGE_API.md](EDGE_API.md#get-apiv1adminedges). |
| `GET feedback` | `status` (`open`, `acknowledged`, `resolved`), `category`, `search` (isi pesan). |
| `PATCH feedback/{feedback}` | Body `status`, `reason`. |
| `GET audit-events` | `actor_type` + `actor_id`, `action` (persis), `subject_type` + `subject_id`, `range` (default `all`). |
| `GET metrics/pilot-validation`, `GET signals` | Tetap seperti sebelumnya. |
| `abuse-reports` dan turunannya | Antrean laporan penyalahgunaan. `404` selama `SAKALA_ABUSE_REPORTS_ENABLED` mati. Lihat [ABUSE.md](ABUSE.md#antrean-admin). |

### Overview

`totals` dihitung sepanjang waktu: `users`, `projects` (yang masih ada), dan `active_projects` (project dengan deployment yang melayani, `active_deployment_id` terisi dan tidak `sleeping`). `period` dihitung untuk rentang: `new_users`, `new_projects` (termasuk yang sudah dihapus), dan `deployments` (`succeeded`, `failed`, `cancelled`, `in_progress`, `total`). `previous_period` berisi hitungan yang sama untuk jendela sepanjang rentang tepat sebelumnya, untuk badge tren. `user_growth` adalah user baru per hari WIB, setiap hari dalam rentang ada, termasuk yang nol.

`failure_categories` memuat semua kategori `DeploymentFailureCategory` dan `top_failure_codes` sepuluh kode terbanyak. Kategori tidak disimpan; ia diturunkan dari `failure_code` dengan `DeploymentFailureClassifier` yang sama dengan field `failure` di deployment, jadi angkanya selalu sama dengan yang dilihat pemilik project. Kegagalan tanpa kode dihitung `unknown` dengan `code: null`. Filter `category` di daftar kegagalan memakai daftar kode yang tercatat untuk kategori itu.

`new_user_sources` adalah jawaban pertanyaan onboarding "dari mana kamu tahu Sakala" (`users.onboarding_source`) untuk user baru di rentang. Semua nilai `OnboardingSource` selalu ada, dan entri terakhir `source: null` menghitung user yang belum menjawab. `pilot` memuat `activated_users`, `unique_deployers`, `repeat_deployers`, dan `feedback_count` untuk rentang yang sama.

Hasil overview disimpan di cache 60 detik, dan `generated_at` menunjukkan kapan angkanya dihitung.

### Runtime Node

`AdminAgentResource` menambah `agent_version` (dari heartbeat terakhir), `hostname`, `runtime_network` (nama network Docker di node, bukan alamat IP), `capabilities`, `registered_at`, `active_workload_count` (project yang deployment aktifnya ada di node ini, termasuk yang `sleeping` karena container-nya tetap disimpan di node), dan `open_commands_count` (`Pending`, `Claimed`, `Running`). Node yang belum pernah heartbeat punya `last_seen_at: null`; `never_seen=1` menampilkannya. Token dan hash-nya tidak pernah ada di response.

Node juga punya `region`, `region_override`, `reported_region`, `edge_address`, `edge_address_override`, `reported_edge_address`, dan `capacity` (`memory_total_bytes`, `memory_available_bytes`, `active_workloads`, `maximum_active_workloads`, `free_workload_slots`, `cpu_total`, `cpu_load_1m`, `disk_total_bytes`, `disk_available_bytes`, `disk_minimum_free_bytes`, dan `reported_at`, masing-masing `null` bila node tidak melaporkannya; `null` tidak pernah berarti nol atau tanpa batas). Semua angka `capacity` dibaca dari heartbeat terakhir yang tersimpan di `metadata` node (`metadata.resources`, `metadata.workloads`, `metadata.disk_pressure.minimum_workspace_free_bytes`), jadi daftar node tidak menambah query per node. `reported_at` sama dengan `last_seen_at`: node yang offline tetap menampilkan laporan terakhirnya, dan Console wajib menandainya sebagai data lama. `cpu_load_1m` adalah load average satu menit host (proses yang siap jalan), sehingga nilai di atas `cpu_total` berarti ada pekerjaan yang menunggu CPU. `disk_*` adalah filesystem tempat workspace agent; di bawah `disk_minimum_free_bytes` (`SAKALA_MIN_WORKSPACE_FREE_MB` agent) agent menolak checkout dan build. `active_workloads` menghitung setiap container berjalan (replika dan worker), sedangkan `active_workload_count` menghitung project yang deployment aktifnya ada di node itu. Nilai efektif adalah override admin bila ada, selain itu laporan heartbeat. Override diatur dengan `php artisan agent:node-region {node} {region}` dan `agent:node-edge-address {node} {host:port}` (`--clear` untuk kembali ke laporan node, `--reason` dicatat di audit `agent_node.region_changed` atau `agent_node.edge_address_changed`). `GET /api/agent/v1/agents` dan detailnya juga menyertakan `region` dan `edge_address` efektif.

`POST agents` memakai action yang sama dengan `artisan agent:provision`, yang dipanggil `provision-agent.sh` di repository deployment. Token hanya ada di response pembuatan atau rotate (`Cache-Control: no-store`); API hanya menyimpan HMAC-nya, jadi token yang hilang diganti dengan rotate. Command `DeployProject` melaporkan output sebagai log deployment, dibaca lewat `deployments/{deployment}/logs`; report command lain ada di detail command. Log proses `sakala-agent` sendiri tidak dikirim ke API dan tidak disimpan, jadi tidak ada endpoint untuknya. Restart agent juga tidak punya command; yang ada drain, resume, dan cleanup di `/api/agent/v1/agents/{agent}`.

### Yang Belum Ada

Akun pengguna tidak punya status suspend; yang bisa ditangguhkan adalah project. `POST abuse-reports/{report}/suspend-owner-projects` menangguhkan semua project di workspace yang dimiliki sebuah akun.

## Custom Domain

Custom domain project mengikuti ADR-024 dan dijelaskan lengkap di [CUSTOM_DOMAINS.md](CUSTOM_DOMAINS.md): endpoint `GET`, `POST`, `POST .../check`, dan `DELETE` di `/api/v1/app/projects/{project}/domains`, status `pending`, `verified`, `failed`, `disabled`, dan `released`, pemeriksaan TXT, arah CNAME, dan CAA, kuota `max_custom_domains` (default 1 per workspace), notifikasi, dan endpoint admin `custom-domains`. Peran mengikuti `ProjectPolicy`: semua anggota membaca, owner dan member menambah, memeriksa, dan menghapus.

Alasan `dns_error` berarti Sakala tidak bisa bertanya ke DNS (resolver Sakala atau nameserver domain timeout, menolak, atau SERVFAIL), bukan DNS pengguna yang salah. Pemeriksaan yang hanya mendapat `dns_error` dicatat di `last_check` tetapi tidak pernah dihitung: tidak mengisi `failing_since`, tidak mengirim peringatan, tidak menonaktifkan, dan tidak membuat klaim `pending` menjadi `failed` (waktunya juga tidak memakan jendela 72 jam klaim itu). Bila berlangsung selama masa nonaktif (72 jam), admin diberi tahu; domain tidak pernah dinonaktifkan otomatis karenanya. Rinciannya di [Saat Sakala tidak bisa bertanya](CUSTOM_DOMAINS.md#saat-sakala-tidak-bisa-bertanya).

Fitur ini hanya aktif bila `SAKALA_CUSTOM_DOMAINS_ENABLED=true` (default mati). Selama mati, semua endpoint itu dijawab `404`, command agent tidak membawa `custom_domains`, tabel Edge tidak punya bagian custom, dan `custom-domains:check` tidak melakukan apa-apa. `GET app/pilot-limits` selalu memuat `quotas.max_custom_domains`, `quotas.current_custom_domains_count`, dan `custom_domains` (`enabled`, `target`). Production tetap mati sampai versi pemberitahuan privasi yang menyebut Let's Encrypt berlaku.
