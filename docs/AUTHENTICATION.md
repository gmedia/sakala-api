# Authentication

## Console

`sakala-console` adalah SPA first-party. Browser memakai Sanctum SPA
cookie/session, bukan bearer token atau personal access token. Cookie session
bersifat HTTP-only; Console mengirim request lintas origin dengan credentials
dan memakai CSRF cookie Laravel untuk request yang mengubah state.

Endpoint Console hanya menerima session dari guard `web`. Bearer token, termasuk
token API milik pengguna sendiri, tidak dapat mengakses endpoint Console.

### Session dan Personal Access Token

Batas berikut menjaga supaya personal access token Sanctum (token API, api #130)
tidak pernah bisa memakai endpoint Console:

- Semua route `/api/v1/app/*`, `/api/v1/auth/*` (kecuali route masuk: login,
  registrasi, lupa dan reset kata sandi, kirim ulang verifikasi, opsi masuk),
  `/api/v1/admin/*`, `/api/v1/onboarding/*`, dan `/api/agent/v1/agents/*`
  memakai `auth:web`, yaitu session Console saja. Bearer token di route itu
  dijawab `401`, juga bila dikirim dari origin Console. Ini termasuk endpoint
  pengelolaan token: token tidak pernah bisa membuat, membuat ulang, atau
  mencabut token.
- `config/sanctum.php` mengosongkan `guard`, sehingga `auth:sanctum` hanya
  menerima personal access token dan tidak pernah session. Satu-satunya route
  yang memakai `auth:sanctum` adalah jalur `/api/token/v1` (`routes/token.php`,
  lihat [Token API](#token-api)).
- Middleware `AuthenticateSession` milik Sanctum membaca daftar guard yang sama.
  Karena daftar itu kosong, `AuthenticateConsoleSession` menjalankan pemeriksaan
  yang sama untuk guard `web`, sehingga ganti atau reset kata sandi tetap
  mengakhiri session lain.
- Hak admin hanya milik session. `User::isAdmin()` bernilai `false` bila
  request memakai access token apa pun selain penanda session Sanctum
  (`TransientToken`), sehingga request bertoken dari admin tidak mendapat
  bypass policy, route admin, maupun bypass kuota. Admin yang wajib memakai
  verifikasi dua langkah tetapi belum mendaftar juga tidak mendapatnya
  ([Wajib untuk admin](#wajib-untuk-admin)). Pemeriksaan yang justru
  membatasi admin, seperti larangan menghapus akun admin, membaca peran akun
  (`role`), bukan `isAdmin()`.
- `ProjectPolicy::before()` untuk request bertoken: tidak ada bypass admin,
  project di luar workspace token ditolak sebelum peran dibaca (juga project
  yang belakangan dipindah keluar), token tanpa workspace ditolak untuk semua
  ability, dan token tidak pernah lolos `create`. Di dalam workspace-nya,
  peran dibaca ulang di setiap request, jadi penurunan peran langsung berlaku.
- Token baru memakai prefix `skl_pat_` (`SANCTUM_TOKEN_PREFIX`), sehingga
  bentuknya `skl_pat_` + 40 karakter acak + checksum 8 heksadesimal dan bisa
  dikenali secret scanning dengan pola `skl_pat_[A-Za-z0-9]{40}[0-9a-f]{8}`.
  Database hanya menyimpan hash SHA-256-nya.
- Pencatatan `last_used_at` bawaan Sanctum dimatikan karena menulis ke database
  pada setiap request; penggantinya ada di [Token API](#token-api).

`PersonalAccessTokenBoundaryTest` menjaga semua aturan di atas.

### Token API

Token API dipakai CLI Sakala, CI, atau agent AI untuk membuka proyek tanpa
Console (desain `audit/DESIGN_API_TOKENS_CLI_2026-12-12.md`). Semuanya berada di
balik `SAKALA_API_TOKENS_ENABLED` (default `false`, lihat
[Configuration](CONFIGURATION.md#token-api)). Selama mati, endpoint pengelolaan
dijawab `404` dan setiap bearer token ditolak, termasuk token yang dibuat saat
flag sempat menyala. Production tetap mati sampai versi pemberitahuan privasi
yang memuatnya (privasi-v6) berlaku.

**Model.** Token adalah personal access token Sanctum
(`App\Models\PersonalAccessToken`, didaftarkan lewat
`Sanctum::usePersonalAccessTokenModel`). Setiap token milik satu akun, terikat
ke tepat satu workspace (`workspace_id`, foreign key dengan `ON DELETE
CASCADE`), membawa satu atau lebih scope di kolom `abilities`, dan wajib punya
masa berlaku 7, 30 (default), atau 90 hari, paling lama
`SAKALA_API_TOKEN_MAX_DAYS`. Tidak ada token tanpa masa berlaku.

| Scope | Untuk | Peran minimal |
| --- | --- | --- |
| `projects:read` | Daftar dan detail project, deployment, event deployment, uptime | `viewer` |
| `logs:read` | Log build dan pencarian log runtime | `viewer` |
| `deploy` | Deploy atau redeploy, rollback, batal | `member` |
| `variables:read` | Nama variabel, `is_secret`, nilai non-secret | `viewer` |
| `variables:write` | Membuat, mengubah, menghapus variabel; API tidak pernah mengirim nilai secret kembali | `member` |

Tidak ada scope yang membuat API mengirim nilai secret, mengelola token, atau
membawa hak admin. Namun pemegang `variables:write` bersama `deploy` bisa
memengaruhi apa yang dilakukan aplikasi yang berjalan dengan secret-nya, jadi token
seperti itu (termasuk preset `full`) harus dijaga seperti secret project itu sendiri. Preset Console: `read_only` (`projects:read`, `logs:read`),
`ci_deploy` (ditambah `deploy`), dan `full` (kelima scope). Daftar scope, peran
minimalnya, preset, dan batasnya juga ada di `GET app/pilot-limits` pada
`api_tokens`.

**Autentikasi gagal tertutup.** `ApiTokenAuthentication`, dipasang lewat
`Sanctum::authenticateAccessTokensUsing`, menolak token bila flag mati, bila
`workspace_id` kosong (baris lama), bila tidak punya masa berlaku atau masa
berlakunya lewat, bila pemiliknya bukan `User`, atau bila pemiliknya sudah
bukan anggota workspace token itu.

**Terakhir dipakai.** Listener `RecordApiTokenUse` pada event
`TokenAuthenticated` Sanctum menulis `last_used_at`, `last_used_ip`, dan
`last_used_user_agent` (dipotong 255 karakter) paling sering sekali per 60
detik per token, atau langsung bila IP atau user agent berubah. Hanya nilai
terakhir yang disimpan, dan hilang bersama tokennya. IP berasal dari rantai
proxy tepercaya (`bootstrap/app.php`).

**Endpoint pengelolaan** (`/api/v1/app/api-tokens`, session Console `auth:web`):

| Endpoint | Kegunaan |
| --- | --- |
| `GET /api/v1/app/api-tokens` | Token milik akun, terbaru dulu, termasuk yang sudah berakhir sampai dihapus 30 hari setelahnya. `meta.limit` dan `meta.unexpired_count`. |
| `POST /api/v1/app/api-tokens` | Body `name` (≤ 100, tanpa karakter kontrol), `workspace_id`, `scopes` (minimal satu), `expires_in_days` (opsional). `201` dengan `plain_text_token`, satu-satunya saat token asli terlihat. |
| `POST /api/v1/app/api-tokens/{id}/regenerate` | Token asli baru di baris yang sama; token lama langsung berhenti berlaku. Nama, scope, dan workspace tetap; masa berlaku dimulai lagi dengan lama yang sama kecuali `expires_in_days` dikirim; `last_used_*` dikosongkan. |
| `DELETE /api/v1/app/api-tokens/{id}` | Mencabut satu token (hard delete). `204`. |
| `DELETE /api/v1/app/api-tokens` | Mencabut semua token akun, di semua workspace. `204`. |

Token milik akun lain, atau token workspace yang sudah ditinggalkan, dijawab
`404`. Akun dengan [verifikasi dua langkah](#verifikasi-dua-langkah) harus
baru masuk atau baru menjawab `auth/confirm` untuk membuat dan membuat ulang
token; selain itu `403 REAUTHENTICATION_REQUIRED` ([Konfirmasi
baru](#konfirmasi-baru)). Membuat dan membuat ulang berbagi limiter `api-token-create`, 10 per jam
per akun (`SAKALA_API_TOKEN_CREATE_RATE_LIMIT`), `429` dengan `Retry-After`.
Error bisnis: `422 API_TOKEN_SCOPE_NOT_ALLOWED` dan `422
API_TOKEN_LIMIT_EXCEEDED` ([API Conventions](API_CONVENTIONS.md#error-bisnis));
workspace yang bukan milik akun dijawab `422` validasi pada `workspace_id`.

**Invariant dan lock.** Membuat dan membuat ulang mengunci baris `users` milik
akun (`FOR NO KEY UPDATE`) sebelum menghitung token yang belum berakhir, sehingga dua
request bersamaan tidak bisa sama-sama mengambil tempat terakhir. Di bawah lock
yang sama, `SessionGeneration::lockAccount()` memeriksa ulang session: request
yang menunggu ganti kata sandi, reset kata sandi, atau perubahan verifikasi dua
langkah dijawab `401`, karena perubahan itu sudah mencabut semua token dan token
yang dibuat sesudahnya akan lolos (`TwoFactorLockingTest`). Sesudah itu
baris workspace dikunci `FOR KEY SHARE`, lock yang memang diambil foreign key:
mengeluarkan anggota memegang workspace `FOR UPDATE` selama menghapus token
anggota itu, jadi pembuatan token menunggu lalu membaca keanggotaan yang sudah
hilang. Membuat ulang mengunci baris token paling akhir, setelah workspace,
urutan yang sama dengan pengeluaran anggota, supaya keduanya tidak deadlock.
`tests/Feature/Concurrency/ApiTokenLimitLockingTest.php` membuktikan ketiganya
di PostgreSQL.

**Pemberitahuan.** Setiap token baru memunculkan notifikasi in-app kategori
`account_security` (selalu, apa pun preferensinya) dan email bila pengiriman
email menyala dan alamatnya terverifikasi: "Token API baru dibuat: {nama} untuk
workspace {ws}, berlaku sampai {tanggal}. Kalau bukan kamu, cabut token itu di
Console lalu ganti kata sandimu." Token asli tidak pernah ikut.

**Siklus hidup.**

- Keluar atau dikeluarkan dari workspace (`RemoveWorkspaceMemberAction`), dan
  staf kelas yang kehilangan akses ke ruang peserta, menghapus token akun itu
  untuk workspace tersebut, masing-masing dengan `api_token.revoked` alasan
  `membership_ended`. Pencabutan akses staf ke ruang peserta tidak mengunci
  workspace ruang itu, jadi token yang dibuat tepat bersamaan bisa tertinggal;
  token itu tetap ditolak saat autentikasi karena keanggotaan dibaca ulang.
- Selama workspace mewajibkan verifikasi dua langkah dan pemilik token belum
  memakainya, token ditolak tetapi tidak dicabut
  ([Wajib di tim](#wajib-di-tim)).
- Menghapus workspace menghapus tokennya lewat foreign key.
- Ganti kata sandi, reset kata sandi, mematikan verifikasi dua langkah (alasan
  `two_factor_disabled`), reset oleh admin (`two_factor_reset`), dan hapus akun mencabut semua token
  dengan satu `api_token.revoked_all` berisi `count` dan alasan
  `password_changed`, `password_reset`, atau `account_deleted` (tidak ditulis
  bila tidak ada token).
- `sanctum:prune-expired --hours=720` berjalan harian dan menghapus token yang
  sudah berakhir lebih dari 30 hari.
- Ekspor akun memuat `api_tokens`: nama, workspace, scope, waktu dibuat,
  berakhir, dan terakhir dipakai beserta IP dan user agent-nya, tanpa token
  atau hash-nya.

**Audit.** `ApiTokenAudit` menulis `api_token.created`,
`api_token.regenerated`, `api_token.revoked` (subject token; metadata
`user_id`, `name`, `scopes`, `workspace_id`, `expires_at`, `reason`: `user`,
`self`, atau `membership_ended`) dan `api_token.revoked_all` (subject akun;
`count`, `reason`). Event token tidak pernah memuat token asli, hash-nya,
alamat IP, atau user agent.

**Jalur token** (`/api/token/v1`, `routes/token.php`). Kontraknya untuk CLI
ada di [Token API](TOKEN_API.md); di sini aturan keamanannya.

- Urutan middleware grup: `EnsureTokenApiEnabled` (flag mati: `404` sebelum
  token dibaca), `auth:sanctum` (bearer saja), `EnsurePersonalAccessToken`
  (harus `App\Models\PersonalAccessToken`, bukan penanda session), limiter
  `token-api`, lalu `RecordApiTokenAction`. `bootstrap/app.php` menaruh
  ketiga pemeriksaan pertama dan `CheckAbilities` di depan route model binding
  dalam daftar prioritas middleware, jadi token yang salah tidak pernah sampai
  membaca model.
- Allowlist: `GET`/`DELETE /token` (tanpa scope), daftar dan detail project,
  deployment, event, uptime (`projects:read`), log build dan pencarian log
  runtime (`logs:read`, pencarian juga `throttle:log-search`), deploy, rollback,
  dan batal (`deploy`, ditambah `throttle:token-api-write`; deploy dan rollback
  juga `EnsureLegalAcceptance`), daftar variabel (`variables:read`), dan tambah,
  ubah, hapus variabel (`variables:write`, ditambah `throttle:token-api-write`).
  Scope lewat alias `abilities:` (Sanctum `CheckAbilities`).
  `PersonalAccessToken::can()` hanya menerima nilai `ApiTokenScope` yang
  dipegang token: `*` dan nilai yang tidak dikenal tidak memberi apa pun.
- Tidak ada di jalur ini: membaca nilai secret, mengubah project, workspace,
  anggota, database, bucket, Valkey, akun, notifikasi, admin, agent, dan token.
  `TokenApiRouteTableTest` menjaga allowlist, urutan middleware, dan bahwa tidak
  ada route lain yang menerima bearer token.
- API tidak pernah mengirim nilai secret ke token: `PATCH` yang mengubah
  `is_secret` menjadi `false` tanpa `value` baru dijawab `422`
  (`UpdateEnvironmentVariableAction`). Audit rollback dan deploy commit tertentu
  lewat token juga tidak menyimpan IP atau user agent.
- Token tidak bisa menambah, mengubah, atau menghapus variabel yang menentukan apa
  yang dijalankan atau dimuat build dan container (`TokenReservedVariable`):
  `422 TOKEN_VARIABLE_RESERVED`. Session Console tetap bisa. Daftar nama itu
  mempersempit, tidak menutup: aplikasi juga membaca variabelnya sendiri, misalnya
  alamat layanan yang dihubunginya, dan itu tidak bisa didaftar. Batas yang
  sebenarnya adalah siapa yang memegang token dengan `variables:write` dan `deploy`.
- Jawaban ke token tidak membenarkan tebakan atas nilai secret
  (`TokenVariableWrites`). Setiap nilai yang ditulis lewat token mendapat
  `environment_variables.token_write_id` baru, juga bila nilainya sama; sejak itu
  tulisan Console atas variabel itu juga menggantinya. Deployment mencatat ID itu di `config_snapshot.token_writes`. ID yang berbeda
  dihitung sebagai perubahan di `redeploy_required` dan `pending_changes` yang
  dilihat token, dan membuat deployment berikutnya mem-build bila variabelnya
  dibaca saat build (`PlanDeploymentBuildAction`), siapa pun yang men-deploy.
  `updated_at` project juga selalu bergerak. Console tetap membandingkan nilai.
- Error: `AuthenticationException` di `api/token/*` dipetakan ke `401
  TOKEN_INVALID` ("Token tidak valid atau sudah berakhir. Buat token baru di
  Console."), dan `MissingAbilityException` ke `403 TOKEN_SCOPE_MISSING` dengan
  `required_scopes`. `401` Console tetap tanpa `code`. Kode bisnis lain lewat
  apa adanya.
- Limiter per token: `token-api` (`SAKALA_TOKEN_API_RATE_LIMIT`, 120 per menit)
  dan `token-api-write` (`SAKALA_TOKEN_API_WRITE_RATE_LIMIT`, 20 per menit),
  `429` dengan `Retry-After`.
- Setiap perubahan `2xx` selain `GET` lewat token menulis `api_token.used`
  (subject token; metadata `token_id`, `workspace_id`, `route`, `project_id`,
  `deployment_id`, `variable_key`), tanpa IP atau user agent. `DELETE /token`
  menulis `api_token.revoked` alasan `self` sebagai gantinya. Kegagalan menulis
  event dilaporkan tanpa mengubah jawaban.
- `Idempotency-Key` deploy dan rollback berlaku lewat token dengan aturan yang
  sama dengan Console (per project dan akun).

**Policy lain terikat workspace token.** `ManagedDatabasePolicy`,
`ManagedBucketPolicy`, `ManagedValkeyPolicy`, dan `WorkspacePolicy` memanggil
`TokenWorkspaceBinding` di `before()`: request bertoken tidak pernah mendapat
bypass admin dan hanya menjangkau resource workspace token-nya, lalu peran
dibaca seperti biasa. Belum ada route token yang menyentuh resource itu; ikatan
ini menjaga route yang ditambahkan nanti. `ClassroomPolicy` dan
`AssignmentPolicy` menolak semua request bertoken karena tidak ada scope untuk
Sakala Learn. `TokenPolicyBindingTest` memeriksanya.

**Pekerjaan tertunda tetap atas nama token.** Token hanya menempel pada
instance user milik request itu, sedangkan pekerjaan yang berjalan belakangan
membaca ulang user dari database, tempat `isAdmin()` kembali `true` untuk
admin. Karena itu request bertoken menyimpan ID token-nya
(`ApiTokenOrigin`):

- `deployments.requested_via_token_id`, diisi `CreateDeploymentAction`;
- `database_attachments.deploy_requested_via_token_id`, untuk deploy setelah
  database siap;
- `requested_via_token_id` di `request_context` command rotasi kredensial
  database, bucket, dan Valkey.

`DeployAfterDatabaseReadyAction`, `RedeployAfterCredentialRotationAction`, dan
`ServeStaticFilesAction` (redeploy versi live yang di-deploy lewat token)
meneruskan ID itu ke `AttachedProjectDeployer`, yang memasang kembali token itu
ke salinan user (`ApiTokenOrigin::actAs`): terikat workspace token, tanpa hak
admin atau bypass kuota. Token yang sudah dicabut, dihapus, atau berakhir,
atau semua token selama flag mati, diganti token kosong tanpa workspace, sehingga setiap policy menolak dan
deploy dilewati dengan alasan requester tidak bisa deploy. Kolomnya sengaja
tanpa foreign key: `ON DELETE SET NULL` akan mengubah pekerjaan dari token yang
dicabut menjadi pekerjaan session dengan bypass admin. `TokenOriginDeferredWorkTest`
membuktikan ketiganya, juga saat project sudah pindah workspace atau pemilik token
sudah dikeluarkan dari workspace itu.

### Cookie dan Aplikasi Pengguna

Aplikasi pengguna adalah server milik orang lain. Di hosted Sakala mereka berjalan di `*.sakala.app` (staging: `*.staging.sakala.app`), registrable domain yang terpisah dari API dan Console di `sakala.dev` (ADR-016). Bagi browser, halaman mereka lintas site terhadap API: cookie `Domain=.sakala.dev` tidak terkirim ke server mereka, dan `SameSite=Lax` menahan cookie session pada request yang dikirim halaman mereka ke API, kecuali navigasi `GET` tingkat atas (lihat baris `GET /auth/*` di bawah).

Pertahanan di bawah ini tetap dipasang seolah aplikasi pengguna se-site dengan API, karena itu yang terjadi sebelum perpindahan domain dan yang masih bisa terjadi di instalasi self-host yang menaruh `SAKALA_PROJECT_DEFAULT_DOMAIN` di bawah domain API-nya. Pada susunan itu, cookie dengan parent domain ikut terkirim ke server mereka, dan `SameSite=Lax` tidak menghalangi halaman mereka mengirim request ke API. Test `TenantIsolationTest` memutar ulang request dari halaman seperti itu.

| Cookie | Scope | Sampai ke aplikasi pengguna? | Isi |
| --- | --- | --- | --- |
| `__Host-sakala-api-session` | Host API saja, `Secure`, `HttpOnly`, `Path=/`, `SameSite=Lax` | Tidak | ID session terenkripsi |
| `XSRF-TOKEN` | `SAKALA_XSRF_COOKIE_DOMAIN`, `Secure`, terbaca JavaScript, `SameSite=Lax` | Tidak di hosted Sakala (`.sakala.dev` tidak mencakup `sakala.app`); ya bila aplikasi pengguna berada di bawah domain itu | Token CSRF terenkripsi |

Console tetap mengirim session cookie, karena fetch dari `app.` ke `api.` adalah same-site dan cookie host-only milik `api.` ikut pada request ke `api.`. Prefix `__Host-` membuat browser menolak cookie dengan nama itu yang dipasang dari subdomain lain, sehingga aplikasi pengguna tidak bisa menanamkan session-nya ke browser korban.

**Bila `XSRF-TOKEN` sampai ke aplikasi pengguna, itu sudah dinilai tidak berbahaya.** Nilainya terenkripsi dengan `APP_KEY`. Untuk dipakai, nilai itu harus dikirim sebagai header `X-XSRF-TOKEN`, sedangkan CORS tidak mengizinkan origin aplikasi pengguna mengirim header itu. Sebagai `_token` di form, nilainya tidak cocok, karena `_token` dibandingkan dengan token mentah yang tidak pernah mereka lihat.

**Halaman aplikasi pengguna tidak bisa bertindak dengan session.** Setiap route punya penjaganya:

| Route | Penjaga | Hasil dari halaman aplikasi pengguna |
| --- | --- | --- |
| `/api/v1/*`, `/api/agent/v1/agents/*` | Sanctum hanya memulai session bila `Referer` atau `Origin` ada di `SANCTUM_STATEFUL_DOMAINS` | `401`, walaupun cookie ikut terkirim |
| `POST /broadcasting/auth` | `EnsureFirstPartyOrigin`, karena Laravel mendaftarkan route ini tanpa pemeriksaan CSRF | `403 ORIGIN_NOT_ALLOWED` |
| `GET /auth/*` | Hanya `GET`. Callback OAuth dan setup GitHub butuh `state` yang tersimpan di session | Tanpa `state` yang benar, tidak ada yang berubah |

`PreventRequestForgery::allowSameSite` sengaja tetap mati: request same-site dari `app.` ke `api.` tetap wajib membawa token.

**Cookie yang ditanam aplikasi pengguna gagal dengan aman.** `XSRF-TOKEN` palsu menghasilkan `419`, tidak ada yang berubah, dan response API berikutnya menimpanya. Yang tersisa adalah gangguan: aplikasi pengguna bisa memasang `XSRF-TOKEN` dengan `Path` yang lebih panjang untuk sebagian halaman Console, yang lalu gagal `419` sampai cookie itu kedaluwarsa atau dihapus. Pengunjung harus membuka aplikasi itu lebih dulu, dan tidak ada data yang bisa diambil lewat cara ini.

**Migrasi.** Cookie `sakala-api-session` lama di `.sakala.dev` diabaikan setelah nama berganti. Nilainya juga tidak bisa dipakai di bawah nama baru, karena nilai cookie terenkripsi terikat pada namanya. Pengguna perlu login lagi, dan cookie lama hilang sendiri paling lambat setelah `SESSION_LIFETIME`.

**Lokal.** Lokal berjalan di HTTP, sehingga prefix `__Host-` tidak dipakai. `sakala-api-session` host-only di `api.sakala.localhost`, dan `XSRF-TOKEN` di `.sakala.localhost`. Chromium memang menyimpan cookie `__Host-` dari `http://api.sakala.localhost`, tetapi itu perlakuan khusus untuk `localhost`, jadi lokal tidak bergantung padanya. Tanpa prefix, aplikasi lokal bisa menanamkan `sakala-api-session` di `.sakala.localhost`, yang menimpa session dan membuat request berikutnya `401`. Ini hanya berlaku lokal, dan itulah alasan production memakai `__Host-`.

**Risiko yang tersisa.** Pemisahan site di hosted Sakala bergantung pada `SAKALA_PROJECT_DEFAULT_DOMAIN` yang benar-benar di luar `sakala.dev`; pertahanan di atas tetap menjadi lapis kedua, sehingga `SANCTUM_STATEFUL_DOMAINS` dan CORS tetap harus benar. Selama `sakala.app` belum masuk Public Suffix List, aplikasi pengguna masih se-site satu sama lain: cookie `Domain=.sakala.app` yang dipasang satu aplikasi terkirim ke aplikasi lain. Itu urusan antar aplikasi pengguna, bukan session Sakala, dan pendaftaran ke Public Suffix List adalah langkah berikutnya di ADR-016.

**Perpindahan domain.** `SAKALA_PROJECT_DEFAULT_DOMAIN` hanya menentukan domain project baru. `projects.default_domain` project lama tersimpan per baris dan dikirim ke agent saat deploy, sehingga dipindah dengan `projects:move-domain` lalu di-deploy ulang. Langkahnya ada di [Configuration](CONFIGURATION.md#memindah-domain-project).

### Session Foundation

Endpoint berikut tersedia untuk Console:

| Endpoint | Kegunaan |
| --- | --- |
| `GET /sanctum/csrf-cookie` | Menetapkan cookie CSRF sebelum request state-changing. |
| `GET /api/v1/auth/options` | Publik. Pilihan masuk yang tersedia; lihat "Pilihan Masuk". |
| `POST /api/v1/auth/login` | Membuat session browser dari email/password yang valid dan terverifikasi. `202` bila akun itu masih harus melewati [verifikasi dua langkah](#verifikasi-dua-langkah). |
| `GET /api/v1/auth/user` | Mengembalikan user dari session browser yang aktif. |
| `POST /api/v1/auth/logout` | Mengakhiri session browser aktif. |

### Pilihan Masuk

`GET /api/v1/auth/options` bersifat publik, tidak menyentuh database, dan memberi tahu Console pilihan yang benar-benar bisa dipakai:

```json
{ "data": { "email_delivery_enabled": false, "providers": { "github": true, "google": false } } }
```

`providers.github` dan `providers.google` bernilai `true` hanya bila `client_id`, `client_secret`, dan `redirect` provider itu terisi.

### Pengiriman Email

`config('sakala.email_delivery_enabled')` menentukan apakah email bisa terkirim; cara mengisinya ada di [Configuration](CONFIGURATION.md#pengiriman-email). Saat `false`, endpoint berikut menjawab `503` dengan body yang sama sebelum validasi dijalankan, sehingga tidak bisa dipakai untuk menebak email terdaftar:

- `POST /api/v1/auth/register`
- `POST /api/v1/auth/forgot-password`
- `POST /api/v1/auth/email/verification-notification`
- `POST /api/v1/auth/email/change`, setelah session diperiksa

```json
{ "code": "EMAIL_DELIVERY_UNAVAILABLE", "message": "Sakala belum bisa mengirim email untuk saat ini, jadi pendaftaran, reset kata sandi, verifikasi, dan ganti email lewat email belum tersedia. Kalau belum punya akun, masuk lewat GitHub atau hubungi admin Sakala." }
```

Yang tetap berjalan: login kata sandi untuk akun terverifikasi, login GitHub dan Google yang terkonfigurasi, ganti kata sandi (pemberitahuannya lewat notifikasi in-app, bukan email), dan `POST /api/v1/auth/reset-password` untuk tautan yang sudah terlanjur diterima.

Akun yang belum terverifikasi tetap menerima `403 email_not_verified`, dengan `message` yang tidak lagi menyuruh membuka tautan atau mengirim ulang. Login GitHub dengan alamat email yang sama tetap ditolak `github_email_conflict`, karena API tidak menautkan akun secara otomatis. Akun seperti ini perlu bantuan admin sampai SMTP terpasang.

### Registrasi dan Verifikasi Email

Registrasi email/password tidak membuat session otomatis. Endpoint yang
tersedia:

| Endpoint | Kegunaan |
| --- | --- |
| `POST /api/v1/auth/register` | Membuat user baru berstatus belum terverifikasi dan mengantrekan email verifikasi. |
| `POST /api/v1/auth/email/verification-notification` | Mengantrekan ulang email verifikasi dengan response generik. |
| `GET /auth/email/verify/{user}/{hash}` | Memproses temporary signed URL dari email dan mengarahkan browser ke Console. |
| `POST /api/v1/public/email/verify` | Tombol di halaman Console, lihat [Tombol Konfirmasi Tautan Email](#tombol-konfirmasi-tautan-email). |

`POST /api/v1/auth/register` selalu menjawab `202` dengan body yang sama
(`name`, `email`, `verification_required`), baik email itu baru maupun sudah
terdaftar, sehingga endpoint ini tidak bisa dipakai untuk menebak email terdaftar.
Bila sudah terdaftar, tidak ada akun baru: pemilik akun menerima email yang
memberi tahu hal itu, paling banyak sekali per jam per email.

Request register menerima `name`, `email`, `password`,
`password_confirmation`, `accept_terms`, `terms_version`, dan
`acceptable_use_version` (lihat [Persetujuan Dokumen](#persetujuan-dokumen)). Email dinormalisasi menjadi lowercase setelah
trim. User baru mendapat role `user`, username unik yang dibuat dari nama,
dan `email_verified_at` bernilai `null`.

Setelah link verifikasi berhasil, API mengarahkan browser ke
`SAKALA_CONSOLE_URL/email-verified?status=success`. Link yang tidak valid,
kedaluwarsa, atau tidak cocok diarahkan ke URL yang sama dengan
`status=error`. User yang belum terverifikasi tetap tidak dapat login.

#### Tombol Konfirmasi Tautan Email

Pemindai tautan di layanan email kampus dan kantor membuka setiap tautan. Dengan
`SAKALA_EMAIL_LINK_CONFIRMATION_ENABLED=true` (default mati), membuka tautan
verifikasi atau ganti email tidak mengubah apa pun: API mengarahkan browser ke
halaman Console yang berisi tombol, dan hanya `POST` dari tombol itu yang
menerapkannya. Tautannya sama di kedua mode, jadi email yang sudah terkirim tetap
berlaku sampai kedaluwarsa. Nyalakan hanya bila Console di instalasi itu sudah
punya kedua halamannya; tanpa halaman itu pendaftaran tidak bisa diselesaikan.

| Tautan di email | Halaman Console | Endpoint tombol |
| --- | --- | --- |
| `GET /auth/email/verify/{user}/{hash}` | `/verify-email` | `POST /api/v1/public/email/verify` |
| `GET /auth/email/change/{user}/{hash}` | `/confirm-email-change` | `POST /api/v1/public/email/change` |

Halaman dibuka dengan query `user`, `hash`, `expires`, `signature`, dan kadang
`campus=1`. Yang wajib dilakukan Console:

1. Jangan mengirim `POST` saat halaman dimuat, hanya saat tombol ditekan, dan
   matikan tombolnya selama request berjalan.
2. Kirim query itu apa adanya, tanpa body, session, atau CSRF token. Urutan dan
   encoding-nya ikut ditandatangani.
3. Beri tahu orang yang tidak mendaftar atau tidak meminta ganti email untuk
   menutup halaman tanpa menekan tombol.
4. Bila ada `campus=1`, sebut di dekat tombol bahwa tombol itu juga menyalakan
   [verifikasi kampus](CAMPUS_VERIFICATION.md#pendaftaran-dengan-email-kampus) dan
   bisa dilepas di Pengaturan, tab Kampus.

| Jawaban | Isi |
| --- | --- |
| `200` dari `verify` | `data.email_verified` (selalu `true`) dan `data.campus_verification`: `verified`, `refused` (email akun terverifikasi, verifikasi kampusnya tidak), atau `null` bila tautannya tanpa `campus` |
| `200` dari `change` | `data.email_changed` (selalu `true`), tanpa alamatnya |
| `422 EMAIL_LINK_INVALID` | Tautan kedaluwarsa, diubah, sudah digantikan, atau akunnya tidak ada. Satu jawaban untuk semuanya |
| `429` | Lewat dari `SAKALA_EMAIL_LINK_RATE_LIMIT` per menit per IP |

Menekan tombol lagi dijawab `200` yang sama selama tautannya berlaku dan alamatnya
masih email akun. Tautan yang salah, kedaluwarsa, atau sudah diterapkan tetap
diarahkan ke `/email-verified` atau `/email-changed` seperti sebelumnya.

Login dengan kata sandi yang benar untuk email yang belum diverifikasi dijawab
`403` dengan body berikut, tanpa membuat session:

```json
{ "code": "email_not_verified", "message": "Email kamu belum diverifikasi. Buka tautan verifikasi yang kami kirim ke email kamu, atau minta kirim ulang tautannya." }
```

Console memakai `code` untuk menawarkan kirim ulang lewat
`POST /api/v1/auth/email/verification-notification` dengan email yang sama;
endpoint itu tidak memerlukan session. Kata sandi salah dan email yang tidak
terdaftar tetap dijawab `401` generik yang sama persis, termasuk untuk akun yang
belum diverifikasi. Jadi `email_not_verified` hanya terlihat oleh orang yang
sudah tahu kata sandinya dan tidak bisa dipakai untuk menebak email terdaftar.
Rate limiter login berlaku untuk semua hasil ini.

Response resend selalu berbentuk response generik sehingga tidak membedakan
email yang tidak terdaftar, sudah terverifikasi, atau berhasil diproses.

Email verifikasi dikirim melalui queue setelah transaksi registrasi selesai.
Production wajib menggunakan queue asynchronous seperti `database` atau
`redis`, menjalankan `php artisan queue:work` secara terus-menerus, dan
mengonfigurasi `MAIL_*` ke mailer/provider yang benar. Jangan memakai
`QUEUE_CONNECTION=sync` untuk flow ini.

Flow session lokal:

1. Console memanggil `GET /sanctum/csrf-cookie` dengan credentials.
2. Console mengirim `POST /api/v1/auth/login` dengan `email` dan `password`, menggunakan origin first-party yang diizinkan.
3. API hanya membuat session untuk user dengan password valid dan email terverifikasi. Respons sukses berisi `UserResource` dan tidak berisi bearer token. Password valid dengan email belum terverifikasi menghasilkan `403 email_not_verified`.
4. Setelah authentication berhasil, Console dapat memanggil `GET /api/v1/auth/user` untuk bootstrap user.
5. Saat keluar, Console memanggil `POST /api/v1/auth/logout`.
6. Request `GET /api/v1/auth/user` berikutnya akan menghasilkan `401`.

Endpoint login memiliki rate limiter khusus yang default-nya mengizinkan 5
percobaan per menit untuk setiap kombinasi email ternormalisasi dan IP. Limiter
ini berjalan sebagai tambahan dari limiter API global.

### Keamanan Akun

| Endpoint | Akses | Kegunaan |
| --- | --- | --- |
| `PUT /api/v1/auth/password` | Session | Mengganti kata sandi dengan `current_password`, `password`, `password_confirmation`. Akun OAuth tanpa kata sandi (`has_password = false`) cukup mengirim dua yang terakhir. Mengembalikan `UserResource`. |
| `POST /api/v1/auth/email/change` | Session | Meminta ganti email dengan `email` dan `current_password`. Menjawab `202` dengan `pending_email`. |
| `GET /auth/email/change/{user}/{hash}` | Signed URL | Link di email baru. Menerapkan email lalu mengarahkan ke `/email-changed?status=success` atau `status=error` di console, atau ke halaman dengan tombol bila [Tombol Konfirmasi Tautan Email](#tombol-konfirmasi-tautan-email) menyala. |
| `POST /api/v1/auth/forgot-password` | Tamu | Mengirim link reset dengan `email`. Selalu `202` dengan body yang sama. |
| `POST /api/v1/auth/reset-password` | Tamu | Menerapkan `token`, `email`, `password`, `password_confirmation`. `204`, atau `422 invalid_reset_token`. |

Mengganti atau mereset kata sandi mengakhiri session lain pada request berikutnya, lewat middleware `AuthenticateConsoleSession` (pemeriksaan `AuthenticateSession` Sanctum untuk guard `web`) yang membandingkan hash kata sandi di session, dan mencabut semua token API (dengan satu event `api_token.revoked_all`, lihat [Token API](#token-api)). Session yang melakukan perubahan tetap login. Akun OAuth yang baru membuat kata sandi pertama tidak mengakhiri session lain, karena sebelumnya tidak ada hash untuk dibandingkan.

Ganti email berlaku hanya setelah link di alamat baru dibuka (atau tombol di halamannya ditekan), dan alamat lama diberi tahu saat diminta dan saat diterapkan. Permintaan baru mengganti `pending_email`, sehingga link lama mati, dan link hanya bisa dipakai sekali. Alamat yang sudah dipakai akun lain dijawab sama tanpa mengirim email apa pun. Akun tanpa kata sandi harus membuatnya dulu.

Keempatnya tercatat di `audit_events` lewat `AccountAudit`, dalam transaksi yang sama dengan perubahannya: `account.email_change_requested`, `account.email_changed`, `account.password_changed` (metadata `first_password`), dan `account.password_reset`. Pelaku dan subjeknya akun itu sendiri. Alamat email, kata sandi, IP, dan user agent tidak pernah ikut dicatat. Permintaan ganti email ke alamat yang sudah dipakai akun lain tercatat sama seperti yang lain.

Link reset mengarah ke `SAKALA_CONSOLE_URL/reset-password?token=&email=`, memakai password broker Laravel (berlaku 60 menit, jeda 60 detik per akun). Email yang tidak dikenal dan permintaan yang terkena jeda dijawab sama. Reset yang berhasil juga menandai email terverifikasi, karena link itu membuktikan pemilik kotak surat, sehingga akun yang tertahan `email_not_verified` bisa login. Tamu dibatasi `SAKALA_PASSWORD_RESET_RATE_LIMIT` per email dan IP; endpoint ber-session dibatasi `SAKALA_ACCOUNT_SECURITY_RATE_LIMIT` per user.

### Verifikasi Dua Langkah

Pengguna bisa meminta kode dari aplikasi autentikator (TOTP, RFC 6238) setiap kali masuk. Pendaftarannya berada di balik `SAKALA_TWO_FACTOR_ENABLED` (default `false`, lihat [Configuration](CONFIGURATION.md#verifikasi-dua-langkah)). Desainnya `audit/DESIGN_TAHAP3_2026-12-22.md` bagian 1.

#### Alur masuk

Ada tiga jalan masuk: kata sandi, GitHub, dan Google. Ketiganya lewat `ConsoleLogin`, satu-satunya tempat session Console dibuat (`LoginAction` memakai guard untuk kata sandi, lalu menyerahkan sisanya ke sana). Tautan verifikasi email, tautan ganti email, reset kata sandi, dan undangan tidak pernah membuat session, dan cookie "ingat saya" Laravel tidak pernah dikirim.

```text
tamu
  │ langkah pertama benar (kata sandi, GitHub, atau Google)
  ├─ akun tanpa verifikasi dua langkah ───────────────► masuk
  └─ akun dengan verifikasi dua langkah
        ▼
     menunggu kode  (ID session baru, belum masuk, 5 menit)
        ├─ kode benar ────────────────────────────────► masuk (ID session baru lagi)
        ├─ kode salah ────────────────────────────────► tetap menunggu, batas 5 menit tidak diperpanjang
        ├─ logout ────────────────────────────────────► tamu
        └─ 5 menit habis, kata sandi berubah, atau
           verifikasi dua langkah berubah ────────────► tamu, mulai dari awal
```

Selama menunggu, session hanya berisi ID akun, cara masuknya, batas waktu, dan sidik kredensialnya (`PendingTwoFactorLogin`). Tidak ada pengguna yang masuk, jadi setiap route `auth:web` menjawab `401` tanpa pemeriksaan tambahan, kecuali logout yang membatalkan proses masuk itu. Session dimulai kosong, sehingga siapa pun yang sebelumnya masuk di browser itu dikeluarkan. `last_login_at` baru berubah setelah kodenya benar, juga untuk GitHub dan Google.

**Kata sandi.** `POST /api/v1/auth/login` menjawab `202`:

```json
{ "data": { "code": "TWO_FACTOR_REQUIRED", "methods": ["totp", "recovery_code"], "via": "password", "expires_in": 300 } }
```

**GitHub dan Google.** Callback mengarahkan browser ke `SAKALA_CONSOLE_URL/login/verifikasi?via=github` atau `?via=google`. Halaman itu membaca `GET /api/v1/auth/two-factor-challenge`, lalu setelah kodenya benar membuka tujuan aslinya: `/auth/github/callback` untuk GitHub, `/dashboard` untuk Google.

#### Endpoint

| Endpoint | Akses | Kegunaan |
| --- | --- | --- |
| `GET /api/v1/auth/two-factor-challenge` | Menunggu kode | Proses masuk yang sedang menunggu, bentuknya sama dengan jawaban `202` di atas. `409 TWO_FACTOR_CHALLENGE_EXPIRED` bila tidak ada. |
| `POST /api/v1/auth/two-factor-challenge` | Menunggu kode | Body `code` (6 digit) atau `recovery_code`, salah satu saja. `200` dengan `UserResource`, sama dengan login biasa. |
| `GET /api/v1/auth/two-factor` | Session | Status akun ini. Tidak pernah `404`; `available` di sini adalah satu-satunya tempat flag-nya terbaca, supaya `auth/options` dan `pilot-limits` tidak berubah. |
| `POST /api/v1/auth/two-factor` | Session, konfirmasi baru | Mulai mendaftar: `secret`, `otpauth_uri` untuk QR, dan `expires_at` (15 menit). Memanggilnya lagi mengganti secret yang belum dikonfirmasi. |
| `POST /api/v1/auth/two-factor/confirm` | Session | Body `code` pertama dari aplikasi. Menyalakan verifikasi dua langkah dan mengembalikan `recovery_codes`, satu-satunya saat kode itu terlihat. |
| `POST /api/v1/auth/two-factor/recovery-codes` | Session, konfirmasi baru | Mengganti semua kode cadangan; `recovery_codes` baru terlihat sekali. |
| `DELETE /api/v1/auth/two-factor` | Session, konfirmasi baru | Mematikan. `204`, dan session ini ikut berakhir: Console mengarahkan ke halaman masuk. `409 TWO_FACTOR_DISABLE_REFUSED` selama `required` `true`. |
| `POST /api/v1/auth/confirm` | Session | Konfirmasi bahwa pemiliknya masih di sini. Lihat [Konfirmasi baru](#konfirmasi-baru). |

`GET /api/v1/auth/two-factor`:

```json
{ "data": { "available": true, "required": false, "required_by": [], "enabled": true, "confirmed_at": "2026-12-23T03:00:00+00:00", "recovery_codes_generated_at": "2026-12-23T03:00:00+00:00", "recovery_codes_remaining": 10 } }
```

| Field | Tipe | Arti |
| --- | --- | --- |
| `available` | boolean | Apakah instalasi ini membuka pendaftaran (`SAKALA_TWO_FACTOR_ENABLED`). |
| `required` | boolean | Apakah akun ini wajib memakainya, jadi tidak bisa mematikannya. Selalu `false` saat `available` `false`. |
| `required_by` | array | Alasannya, kosong bila `required` `false`: `admin_role` ([Wajib untuk admin](#wajib-untuk-admin)) dan `team_owner` ([Wajib di tim](#wajib-di-tim)). |
| `enabled` | boolean | Apakah akun ini memakai verifikasi dua langkah. Bisa `true` saat `available` `false`. |
| `confirmed_at` | string atau `null` | Sejak kapan (ISO 8601). `null` bila tidak aktif, juga saat secret masih menunggu kode pertama. |
| `recovery_codes_generated_at` | string atau `null` | Kapan set kode cadangan yang berlaku dibuat. |
| `recovery_codes_remaining` | integer | Kode cadangan yang belum dipakai, 0 sampai 10. |

`POST /api/v1/auth/two-factor` menjawab `200`. `secret` adalah base32 32 karakter untuk diketik sendiri:

```json
{ "data": { "secret": "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP", "otpauth_uri": "otpauth://totp/Sakala:rani%40example.test?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&issuer=Sakala&algorithm=SHA1&digits=6&period=30", "expires_at": "2026-12-23T03:15:00+00:00" } }
```

`POST /api/v1/auth/two-factor/confirm` dan `POST /api/v1/auth/two-factor/recovery-codes` menjawab `200` dengan sepuluh kode:

```json
{ "data": { "recovery_codes": ["7K2QM-X9D4T", "H3VWA-0ZB8N"] } }
```

Ketiga response itu membawa `Cache-Control: no-store`. Kode boleh diketik dengan spasi. Kode cadangan juga boleh tanpa tanda hubung dan dengan huruf kecil, dan `I`, `L`, `O` dibaca sebagai `1`, `1`, `0`.

| Kode | Status | Kapan |
| --- | --- | --- |
| `TWO_FACTOR_CODE_INVALID` | `422` | Kode salah, di luar jendela waktunya, atau sudah pernah dipakai. Yang mana tidak disebut. Kode yang bentuknya salah dijawab `422` validasi biasa pada `code` atau `recovery_code`. |
| `TWO_FACTOR_CHALLENGE_EXPIRED` | `409` | Session ini tidak punya proses masuk yang menunggu. Masuk lagi dari awal. |
| `TWO_FACTOR_ENROLMENT_EXPIRED` | `409` | Tidak ada secret yang menunggu kode pertama. Mulai mendaftar lagi. |
| `TWO_FACTOR_ALREADY_ENABLED` | `409` | Mendaftar saat sudah aktif. Matikan dulu untuk ganti aplikasi autentikator. |
| `TWO_FACTOR_NOT_ENABLED` | `409` | Mematikan atau membuat ulang kode cadangan saat tidak aktif. |
| `REAUTHENTICATION_REQUIRED` | `403` | Butuh konfirmasi baru, dengan `methods` dan `providers`. |
| `TWO_FACTOR_REQUIRED_FOR_ADMIN` | `403` | Route admin dibuka akun admin yang belum mendaftar. |
| `TWO_FACTOR_DISABLE_REFUSED` | `409` | Mematikan saat akun ini wajib memakainya. Membawa `required_by` dan `workspaces` (`id`, `name`, `slug` tim miliknya yang mewajibkan). |
| `TWO_FACTOR_SELF_RESET` | `409` | Admin mereset akunnya sendiri. |
| `TWO_FACTOR_RESET_TARGET_IS_ADMIN` | `409` | Admin mereset akun admin lain yang perannya belum dicabut. |

#### Konfirmasi baru

Mendaftar, membuat ulang kode cadangan, mematikan, dan mereset akun lain sebagai admin hanya boleh dalam `SAKALA_REAUTHENTICATION_MINUTES` (default 15) setelah session itu masuk atau menjawab `POST /api/v1/auth/confirm` (`RecentAuthentication`). Di luar itu:

```json
{ "message": "Demi keamanan, konfirmasi dulu bahwa ini kamu, lalu ulangi langkah ini.", "code": "REAUTHENTICATION_REQUIRED", "methods": ["totp", "recovery_code"], "providers": [] }
```

Membuat dan membuat ulang [token API](#token-api) memakai aturan yang sama, tetapi hanya untuk akun dengan verifikasi dua langkah. Begitu juga mengubah peran pengguna sebagai admin (`PATCH admin/users/{user}/role`): tanpa itu, session admin yang dicuri bisa mengangkat akun lain menjadi admin lalu mereset siapa pun dari sana. Akun tanpa verifikasi dua langkah tidak pernah diminta konfirmasi di kedua tempat itu, seberapa lama pun session-nya. Melihat dan mencabut token tidak pernah meminta konfirmasi.

| Akun | `methods` | Yang dikirim ke `auth/confirm` |
| --- | --- | --- |
| Dengan verifikasi dua langkah | `totp`, `recovery_code` | `code` atau `recovery_code`. Kata sandi saja ditolak dengan `403` yang sama, supaya orang yang memegang session dan kata sandi tidak bisa mematikan langkah kedua. |
| Tanpa verifikasi dua langkah, punya kata sandi | `password` | `password`. Salah: `422` validasi pada `password`. |
| Tanpa keduanya (hanya GitHub atau Google) | `login` | Tidak ada; masuk ulang lewat salah satu `providers`: `github`, `google`, yaitu yang tertaut ke akun ini. Untuk metode lain `providers` selalu kosong. |

Berhasil: `200` dengan `{ "data": { "expires_at": "…" } }`. Hapus akun tetap memakai aturannya sendiri ([Menghapus Akun](#menghapus-akun)).

#### Yang terjadi pada session dan token

| Kejadian | Session lain | Session ini | Token API |
| --- | --- | --- | --- |
| Menyalakan | Berakhir, karena dibuka tanpa langkah kedua | Tetap, dengan ID baru | Tetap |
| Membuat ulang kode cadangan | Tetap | Tetap | Tetap |
| Mematikan | Berakhir | Berakhir | Semua dicabut (`api_token.revoked_all`, alasan `two_factor_disabled`) |
| Direset admin | Berakhir | Berakhir | Semua dicabut (alasan `two_factor_reset`) |
| Ganti atau reset kata sandi | Berakhir seperti biasa | Seperti biasa | Semua dicabut, seperti biasa |

Reset kata sandi tidak mematikan verifikasi dua langkah dan tidak membuat session, jadi akses ke kotak surat saja tidak cukup untuk masuk. Proses masuk yang sedang menunggu kode batal begitu kata sandinya berubah.

Session diakhiri lewat `users.session_generation` (`SessionGeneration`): setiap session membawa angka milik akunnya saat masuk, dan menaikkan angka itu mengakhiri semua session lain pada request berikutnya. Cara ini tidak bergantung pada `SESSION_DRIVER`, berlaku untuk akun tanpa kata sandi, dan juga menutup login tanpa kode yang selesai tepat bersamaan dengan pengaktifan, yang akan lolos bila session dihapus dari tabelnya. Diperiksa `AuthenticateConsoleSession` untuk API dan `EndSupersededSession` untuk route browser dan `broadcasting/auth`. Request yang mengubah verifikasi dua langkah, dan yang membuat atau membuat ulang token API, memeriksanya sekali lagi, bersama hash kata sandi, setelah memegang lock baris akun: request yang sudah berjalan saat kata sandi direset atau langkah keduanya berubah dijawab `401`. Koneksi WebSocket yang sudah terbuka tidak diputus.

Token API tidak meminta kode di setiap request, karena dipakai CI dan CLI.

#### Penyimpanan dan pemakaian sekali

- Secret dienkripsi dengan `APP_KEY`. Saat merotasi kunci, simpan yang lama di `APP_PREVIOUS_KEYS`; tanpanya setiap kode autentikator gagal `500` dan hanya kode cadangan yang masih bisa dipakai.
- Kode cadangan: 10 per set, 50 bit acak, disimpan sebagai hash seperti kata sandi.
- Kode TOTP diterima satu langkah (30 detik) lebih awal atau lebih lambat, dan hanya bila lebih baru dari langkah terakhir yang dipakai. Kode yang mengonfirmasi pendaftaran ikut dihitung.
- Kode dihabiskan dengan satu `UPDATE` bersyarat di bawah lock baris akun, jadi dari dua request bersamaan dengan kode yang sama hanya satu yang berhasil (`TwoFactorLockingTest`).
- Secret yang tidak pernah dikonfirmasi dihapus `model:prune` harian.

#### Batas percobaan

| Batas | Nilai | Dihitung per |
| --- | --- | --- |
| Kode saat masuk | 5 per menit | Akun, dari session dan alamat mana pun |
| Kode saat masuk | 20 per menit | IP, untuk semua akun |
| Kode salah, saat masuk dan di `auth/confirm` | 30 per jam | Akun. Dihitung sebelum kode diperiksa, dan dikembalikan bila kodenya benar |
| Konfirmasi pendaftaran | 10 per menit | Akun |
| `auth/confirm` | `SAKALA_ACCOUNT_SECURITY_RATE_LIMIT` (5 per menit) | Akun, dihitung bersama ganti kata sandi dan hapus akun, supaya tebakan kata sandi tidak mendapat jatah kedua |
| Mendaftar, membuat ulang, mematikan | `SAKALA_TWO_FACTOR_SETTINGS_RATE_LIMIT` (10 per menit) | Akun. Ketiganya tidak memeriksa kode atau kata sandi, jadi penolakan `403` dan pengulangannya tidak mengurangi jatah `auth/confirm` |
| Membuat dan membuat ulang token API | `SAKALA_API_TOKEN_CREATE_RATE_LIMIT` (10 per jam) | Akun. Penolakan `403` ikut dihitung |

Di atasnya `429` dengan `Retry-After`. Orang yang tahu kata sandi seseorang bisa menghabiskan batas 30 per jam itu dan menahan pemiliknya masuk sampai jamnya habis; session yang sudah terbuka tidak terganggu. Reset kata sandi tidak mengosongkan hitungannya, supaya pemegang kotak surat tidak bisa menebak tanpa batas.

#### Pemberitahuan dan audit

Pemilik akun selalu diberi tahu lewat notifikasi in-app kategori `account_security`, dan lewat email bila pengiriman menyala dan alamatnya terverifikasi: saat dinyalakan, dimatikan, direset admin, kode cadangan dibuat ulang, dan kode cadangan dipakai (dengan sisanya). Sepuluh kode salah saat masuk dalam satu jam mengirim satu peringatan, paling banyak sekali per jam, karena itu berarti langkah pertamanya sudah dilewati orang lain.

`TwoFactorAudit` menulis `two_factor.enabled`, `two_factor.disabled`, `two_factor.recovery_codes_regenerated`, dan `two_factor.recovery_code_used` (metadata `remaining`), dengan akun itu sendiri sebagai pelaku dan subjek. Tidak pernah berisi secret, kode, IP, atau user agent. Reset admin mencatat `user.two_factor_reset` lewat `AdminAudit`: admin sebagai pelaku, akunnya sebagai subjek, `reason`, serta IP dan user agent admin seperti tindakan admin lain.

#### Saat flag mati

- Akun yang belum mendaftar tidak merasakan apa pun: login dan semua response lama tetap sama. Mendaftar, `auth/confirm`, dan pengelolaan dijawab `404`; `GET auth/two-factor` melaporkan `available: false`.
- Admin tidak wajib apa pun, dan reset admin tetap berjalan, karena akun yang sudah mendaftar tetap bisa kehilangan perangkatnya. Admin tanpa verifikasi dua langkah mengonfirmasi reset itu dengan kata sandinya; hanya bagi admin `auth/confirm` terbuka saat flag mati (membuat ulang kode dan mematikan lalu menjawab `409 TWO_FACTOR_NOT_ENABLED`, bukan `404`).
- Akun yang sudah mendaftar tetap diminta kode, dan tetap bisa menjawabnya. Mematikan flag tidak diam-diam melemahkan akun itu dan tidak menguncinya. Akun itu masih bisa membuat ulang kode cadangan dan mematikannya sendiri (`EnsureTwoFactorManageable`), tetapi setelah itu tidak bisa mendaftar lagi sampai flag menyala.

- Kewajiban tim tetap tersimpan tetapi tidak ditegakkan: semua anggota masuk seperti biasa, `you_comply` selalu `true`, dan owner bisa mematikan verifikasi dua langkahnya. `requires_two_factor` tetap menunjukkan setelannya. Owner bisa melepas kewajiban, tetapi tidak bisa menyalakannya. **Begitu flag menyala lagi, kewajiban yang tersimpan langsung berlaku, tanpa pemberitahuan baru.**

#### Wajib untuk admin

Selama `SAKALA_TWO_FACTOR_ENABLED` menyala, akun admin yang belum mendaftar tidak punya hak admin. `User::isAdmin()` bernilai `false`, jadi yang tertutup bukan hanya route admin tetapi juga bypass admin di policy dan kuota: di route `app/*` ia diperlakukan seperti pengguna biasa. Peran di akunnya tidak berubah, dan haknya kembali begitu pendaftarannya selesai, di session yang sama.

Semua route `/api/v1/admin/*` dan `/api/agent/v1/agents/*` menjawab (`EnsureAdminHasTwoFactor`):

```json
{ "message": "Akun admin wajib memakai verifikasi dua langkah. Aktifkan dulu di pengaturan akun, lalu buka lagi halaman ini.", "code": "TWO_FACTOR_REQUIRED_FOR_ADMIN" }
```

Semua route `auth/*`, termasuk mendaftar, `auth/confirm`, ganti kata sandi, dan logout, tetap terbuka. Jadi menyalakan flag tidak bisa mengunci siapa pun.

Admin tidak bisa mematikannya sendiri. Untuk pindah aplikasi autentikator, pakai fitur transfer di aplikasi lama. Kalau tidak bisa, ikuti [reset untuk admin](#reset-oleh-admin).

Kewajiban ini terpisah dari kewajiban tim: `TwoFactorPolicy::requiredByAdminRole()` hanya melihat peran admin.

Mengangkat akun yang belum mendaftar menjadi admin tetap boleh. Perannya baru berguna setelah ia mendaftar.

#### Wajib di tim

Owner bisa mewajibkan verifikasi dua langkah untuk semua anggota timnya: `PATCH app/workspaces/{workspace}` dengan `require_two_factor`. Berlaku saat itu juga, tanpa masa tenggang, dan hanya untuk tim itu: workspace pribadi dan tim lain anggota yang sama tidak berubah.

Anggota yang belum mendaftar tetap anggota dengan peran yang sama, tetapi semua isi workspace menjawab `403`:

```json
{ "message": "Tim Kopi mewajibkan verifikasi dua langkah. Aktifkan dulu di pengaturan akun, lalu coba lagi.", "code": "WORKSPACE_TWO_FACTOR_REQUIRED", "workspace_id": "019a...", "workspace_name": "Tim Kopi" }
```

Begitu pendaftarannya selesai, workspace terbuka lagi di session yang sama. Begitu langkah keduanya hilang, karena dimatikan sendiri atau direset admin, workspace tertutup pada request berikutnya. Orang yang bukan anggota tetap mendapat `403` generik tanpa kode ini.

**Menyalakan dan mematikan.** Hanya owner, hanya di tim. Workspace pribadi menjawab `409 WORKSPACE_IS_PERSONAL` dan ruang peserta kelas `403`.

| Kode | Status | Arti |
| --- | --- | --- |
| `TWO_FACTOR_NEEDED_TO_REQUIRE` | `422` | Owner yang menyalakannya belum memakai verifikasi dua langkah sendiri. |
| `TWO_FACTOR_UNAVAILABLE` | `409` | Menyalakan saat `SAKALA_TWO_FACTOR_ENABLED` mati, karena tidak ada anggota yang bisa mendaftar. |
| `REAUTHENTICATION_REQUIRED` | `403` | Mematikan butuh [konfirmasi baru](#konfirmasi-baru) dari owner yang memakai verifikasi dua langkah. |

**Aturan tiap bagian:**

| Bagian | Aturan untuk anggota yang belum mendaftar | Alasan |
| --- | --- | --- |
| Daftar dan detail workspace | Terbuka, dengan `requires_two_factor` dan `you_comply` `false`. Isinya nama, peran, profil batas, region, serta jumlah proyek dan deployment aktif. | Cukup untuk mengerti dan memutuskan mendaftar atau keluar. |
| Keluar dari tim, menghapus akun, mencabut token | Terbuka | Hanya melepas akses. |
| Daftar semua proyek | Proyek tim itu tidak ikut. Dengan `workspace_id` tim itu: `403`. | Workspace lain tetap bisa dipakai. |
| Channel `deployment.{id}` | Berlangganan ditolak `403`. Langganan yang sudah terbuka baru berakhir saat koneksinya tersambung ulang, sama seperti [anggota yang dikeluarkan](API_CONVENTIONS.md#workspace). | Server realtime hanya memeriksa saat berlangganan. |
| Notifikasi dan email tentang proyek | Tetap dikirim menurut peran dan preferensinya | Orang yang bertanggung jawab harus tetap tahu aplikasinya mati. Isinya nama proyek dan ringkasan, tidak pernah log atau nilai rahasia, dan tautannya menjawab `403`. |
| Undangan | Boleh diterima, sebagai owner sekalipun. Tim baru terbuka setelah mendaftar; daftar dan detail undangan memberi tahu lewat `workspace.requires_two_factor`. Mengundang perlu owner yang sudah mendaftar; undangan yang sudah terkirim tetap berlaku. | Bergabung tidak membuka apa pun. |
| Kelas yang di-host tim | Pengajar dan mentor kehilangan kelas dan semua ruang pesertanya | Akses mereka ke ruang peserta berasal dari tim host. |
| Ruang peserta | Peserta tidak pernah diminta, juga kalau ia sekaligus staf kelas itu | Peserta bukan anggota tim host. |
| Admin Sakala | Admin yang belum mendaftar adalah anggota biasa di sini, karena hak adminnya juga belum ada. Admin yang sudah mendaftar tetap punya semua haknya. | Lihat [Wajib untuk admin](#wajib-untuk-admin). |
| Token API untuk workspace itu | Ditolak `401 TOKEN_INVALID` selama pemiliknya belum mendaftar, lalu token yang sama jalan lagi. Diperiksa di setiap request, tidak dicabut. Membuat dan membuat ulang dijawab `403 WORKSPACE_TWO_FACTOR_REQUIRED`. | Token adalah jalan masuk pemiliknya. Daftar token menandainya dengan `awaiting_two_factor`. |
| Ekspor data akun | Tanpa `workspace_usage_days` tim itu | Pemakaian tim adalah data tim. |

**Pekerjaan yang sudah diminta tetap jalan.** Aplikasi yang berjalan, build dan perintah yang sudah antre, jadwal, dan worker tidak membaca siapa yang memintanya. Deployment yang ditunda, yaitu setelah password database atau key bucket diganti dan setelah database baru siap, tetap dijalankan atas nama yang meminta (`ProjectPolicy::continueDeploy`): melewatkannya akan meninggalkan aplikasi dengan password yang sudah tidak berlaku. Auto-deploy dari GitHub juga tetap jalan atas nama pembuat proyek atau owner, karena yang push sudah dibuktikan oleh GitHub, dan akses repository tidak bergantung pada kewajiban ini. Yang menghentikannya tetap hal yang sama seperti sebelumnya: keluar dari tim, turun menjadi viewer, atau tokennya dicabut. Mematikan verifikasi dua langkah dan reset admin mencabut semua token, jadi pekerjaan tertunda yang diminta lewat token dilewati dengan alasan `requester_cannot_deploy`, yang tercatat dan diberitahukan.

**Owner.** Owner tim yang mewajibkannya tidak bisa mematikan verifikasi dua langkahnya sendiri: `409 TWO_FACTOR_DISABLE_REFUSED` dengan `required_by` (`admin_role`, `team_owner`) dan `workspaces`, tim yang harus melepas kewajibannya dulu. Anggota biasa boleh mematikannya, lalu tim itu tertutup baginya.

Reset admin terhadap owner tidak mengubah kewajiban tim. Owner itu, seperti anggota lain, masuk lagi dengan mendaftar ulang sendiri, dan pendaftaran selalu terbuka selama kewajiban ini ditegakkan, karena keduanya mengikuti flag yang sama. Jadi tim tidak pernah kehilangan owner yang bisa dipulihkan. Melepas kewajiban secara otomatis akan membuat reset, yang bisa didapat dengan membujuk support, menjadi jalan untuk melemahkan seluruh tim. Menolak reset akan mengunci owner yang benar-benar kehilangan perangkatnya. Sampai owner itu mendaftar, orang yang hanya tahu kata sandinya tidak bisa membuka tim atau mematikan kewajibannya, tetapi bisa mendaftarkan perangkatnya sendiri; karena itu langkah verifikasi di [Reset oleh admin](#reset-oleh-admin) juga berlaku di sini.

**Pemberitahuan dan audit.** Saat dinyalakan, semua anggota lain mendapat notifikasi in-app kategori `workspace`, apa pun preferensinya. Yang belum mendaftar juga menerima email, paling banyak sekali per jam per tim. Audit mencatat `workspace.two_factor_requirement_enabled` dan `_disabled` dengan owner sebagai pelaku. Owner melihat `two_factor_enabled` setiap anggota di daftar anggota, juga sebelum mewajibkannya; anggota lain tidak.

**Konkurensi.** Menyalakan mengunci akun owner, lalu workspace. Lock akun itu juga dipakai saat mematikan verifikasi dua langkah, reset, dan pembuatan token, dan pembuatan token memeriksa kewajiban setelah memegang lock workspace. Satu celah kecil dibiarkan: owner yang mematikan verifikasi dua langkahnya tepat saat owner lain menyalakan kewajiban bisa sama-sama berhasil, seolah ia mematikannya sesaat sebelumnya. Tim langsung tertutup bagi owner itu sampai ia mendaftar lagi, dan owner yang menyalakannya tetap bisa masuk. `WorkspaceTwoFactorRequirementLockingTest` membuktikannya di PostgreSQL. Semua policy membaca peran lewat `Workspace::authorizedRoleOf()`; `WorkspaceRoleUsageTest` menahan pemakaian `roleOf()` yang baru, dan `WorkspaceTwoFactorRouteSweepTest` memanggil setiap route di bawah workspace.

#### Reset oleh admin

Untuk pemilik akun yang kehilangan aplikasi autentikator dan semua kode cadangannya.

`POST /api/v1/admin/users/{user}/two-factor/reset`, body `reason` (wajib, maksimal 500 karakter), butuh konfirmasi baru dari admin. `200` dengan `AdminUserResource`. Secret dan kode cadangan dihapus, semua session akun itu berakhir, semua token API-nya dicabut, dan pemiliknya diberi tahu in-app dan lewat email. Kata sandinya tidak berubah.

Sejak direset sampai pemiliknya mendaftar lagi, kata sandi atau GitHub/Google saja cukup untuk masuk. Karena itu:

- **Akun sendiri ditolak** (`TWO_FACTOR_SELF_RESET`), karena itu jalan memutar untuk mematikannya.
- **Admin lain ditolak** (`TWO_FACTOR_RESET_TARGET_IS_ADMIN`) sampai perannya dicabut. Orang yang sudah tahu kata sandi admin itu dan berhasil membujuk tim support akan bisa mendaftarkan perangkatnya sendiri dan menjadi admin. Urutannya: cabut peran, reset, tunggu pemiliknya mendaftar lagi, pastikan lewat telepon atau tatap muka bahwa ia sendiri yang mendaftar, lalu kembalikan perannya.
- **Admin satu-satunya** tidak bisa direset lewat API, karena tidak ada admin lain dan perannya tidak bisa dicabut. Jalannya lewat server, lihat di bawah.

Reset memeriksa ulang session dan peran admin setelah memegang lock, jadi admin yang baru saja dikeluarkan atau diturunkan tidak bisa menyelesaikan request yang sudah berjalan (`401` atau `403`).

**Memastikan orangnya.** Permintaan reset adalah sasaran empuk penipuan: penyerang yang sudah punya kata sandi hanya perlu meyakinkan satu admin. Sebelum mereset:

1. Terima permintaan hanya dari alamat email akun itu. Permintaan lewat WhatsApp, telepon, media sosial, atau alamat lain dijawab dengan meminta orangnya menulis dari email akunnya.
2. Jangan membalas email yang masuk, karena alamat pengirim bisa dipalsukan. Tulis email baru ke alamat yang tertera di halaman admin, berisi satu kode acak, dan minta kodenya dikirim balik.
3. Tanyakan dulu apakah kode cadangannya masih ada, atau apakah ada perangkat yang masih masuk.
4. Minta satu bukti lagi yang tidak bisa didapat dari kotak surat. Orang yang menguasai kotak suratnya juga bisa mereset kata sandinya, jadi langkah 2 saja sama dengan menghapus langkah keduanya. Contohnya tatap muka atau video call dengan orang yang dikenal, konfirmasi pemilik workspace atau dosennya lewat jalur yang sudah dikenal, atau commit berisi kode acak dari akun GitHub yang tertaut.
5. Lihat 20 audit event terbaru di halaman akunnya. Kalau ada `account.email_change_requested`, `account.email_changed`, `account.password_changed`, `account.password_reset`, `two_factor.enabled`, atau `two_factor.recovery_code_used` yang tidak ia kenali, anggap akunnya sedang diambil alih: tahan resetnya sampai bukti kedua itu benar-benar kuat. Penyerang yang sudah memindahkan akun ke emailnya sendiri akan lolos langkah 1 dan 2, jadi setelah `account.email_changed` tanyakan kapan dan dari alamat apa email itu diganti, lalu cocokkan lewat bukti kedua. **Riwayat yang bersih bukan bukti aman**: dua puluh event terbaru bisa terdorong keluar oleh event yang lebih baru, jadi cari juga per jenis dengan `GET admin/audit-events?subject_type=user&subject_id={id}&action=account.email_changed`, lalu ulangi untuk kelima jenis lain di atas. Perubahan sebelum event ini ada tidak tercatat. Petunjuknya `email_verified_at`, yang ikut berubah setiap kali email diganti: kalau tanggalnya baru padahal akunnya lama, perlakukan seperti `account.email_changed`.
6. Jangan pernah meminta kata sandi, kode autentikator, atau kode cadangan. Rasa terburu-buru bukan alasan melewati langkah mana pun.
7. Isi `reason` dengan cara verifikasinya dan nomor tiketnya, tanpa email atau data pribadi lain.
8. Setelah reset, minta pemiliknya segera masuk, mengganti kata sandi, dan mendaftar lagi.

#### Menyalakan di production

Yang dibutuhkan: Console yang mengenal `202` saat login dan `TWO_FACTOR_REQUIRED_FOR_ADMIN`, serta akses ke server untuk menjalankan Artisan di container API. Akses server itulah jalan pulihnya, jadi pastikan bisa dipakai sebelum mulai.

1. Pastikan setiap admin masih bisa masuk, dan catat siapa saja adminnya (`GET admin/users?role=admin`). Pastikan juga `php artisan user:reset-two-factor --help` jalan di container API.
2. Isi `SAKALA_TWO_FACTOR_ENABLED=true` lalu deploy seperti biasa. Sejak saat itu halaman admin menjawab `TWO_FACTOR_REQUIRED_FOR_ADMIN` untuk admin yang belum mendaftar. Halaman lain dan aplikasi yang sedang berjalan tidak terganggu. Bypass kuota admin itu ikut berhenti sampai ia mendaftar, jadi push ke workspace miliknya yang melebihi kuota ditolak seperti milik pengguna biasa.
3. Setiap admin langsung mendaftar di pengaturan akun. Konfirmasinya kata sandi, atau masuk ulang untuk akun GitHub/Google. Simpan sepuluh kode cadangan di password manager, terpisah dari ponsel yang memuat autentikatornya.
4. Buka halaman admin di session itu, lalu coba masuk dari browser lain dengan kode autentikator, sebelum menutup session yang pertama.
5. Lihat `two_factor_enabled` semua admin di halaman pengguna. Admin yang belum mendaftar tetap bisa didaftarkan oleh siapa pun yang tahu kata sandinya, jadi jangan biarkan berhari-hari: cabut peran admin yang tidak aktif.
6. Kalau flag ini pernah menyala lalu dimatikan, tim yang mewajibkannya saat itu langsung tertutup lagi bagi anggota yang belum mendaftar ([Wajib di tim](#wajib-di-tim)). Aplikasinya tetap jalan.
7. Kalau adminnya baru satu, angkat admin kedua yang juga sudah mendaftar.

Membatalkan: set flag ke `false`. Halaman admin terbuka lagi tanpa syarat, dan akun yang sudah mendaftar tetap diminta kode. Jangan kembali ke rilis API sebelum fitur ini setelah ada yang mendaftar.

**Admin satu-satunya kehilangan perangkat.** Coba kode cadangan dulu. Kalau habis atau hilang, operator server menjalankan di container API:

```bash
php artisan user:reset-two-factor admin@example.com --reason="HP hilang, diverifikasi tatap muka"
```

Perintah itu melakukan hal yang sama dengan reset admin, juga untuk akun admin, dan mencatat `user.two_factor_reset` dengan pelaku `system`/`cli`. Alasannya selalu wajib. Lakukan bersama pemiliknya, yang langsung masuk dan mendaftar lagi. Sampai ia mendaftar, akun itu tidak punya hak admin. Kalau kata sandinya mungkin bocor, reset dulu kata sandinya lewat `/forgot-password`.

Perintah ini tidak perlu membaca secret, jadi tetap jalan ketika `APP_KEY` lama hilang.

### Persetujuan Dokumen

Versi yang berlaku ada di `config/sakala.php`, dan `GET /api/v1/auth/options` mengirimnya:

```json
{ "data": { "legal": { "terms_version": "syarat-v1", "acceptable_use_version": "penggunaan-wajar-v1", "privacy_notice_version": "privasi-v5" } } }
```

Yang dikirim dan dicatat selalu versi yang sedang berlaku. Contoh di atas adalah jawaban sebelum 5 Januari 2027, saat `privasi-v6` sudah terbit tetapi belum berlaku.

Formulir punya satu kotak centang wajib, yaitu `accept_terms`, untuk satu pernyataan: "Saya berusia minimal 18 tahun atau sudah mendapat persetujuan orang tua atau wali, dan menyetujui Syarat Layanan dan Kebijakan Penggunaan Wajar." Bersamanya Console mengirim `terms_version` dan `acceptable_use_version` yang ditampilkannya, supaya persetujuan tidak tercatat untuk versi yang tidak pernah dilihat orang itu. Versi lama dijawab `422`.

Pemberitahuan privasi tidak punya kotak centang, karena pemrosesan tidak berdasar pada persetujuan atas dokumen itu. Saat formulir dikirim, API mencatatnya sebagai `acknowledged`.

| Jalur | Cara |
| --- | --- |
| `POST /api/v1/auth/register` | Tiga field di atas wajib. Baris dicatat hanya bila akun benar-benar dibuat, jadi jawabannya tetap sama untuk email yang sudah terdaftar. |
| Login pertama lewat GitHub atau Google, dan setelah versi berganti | `GET /api/v1/auth/user` menjawab `legal_acceptance_required: true`. Console meminta persetujuan lalu memanggil `POST /api/v1/auth/legal-acceptance` dengan `accept_terms`, `terms_version`, `acceptable_use_version`, dan menerima `UserResource`. |

Tabel `legal_acceptances` menyimpan satu baris per user, dokumen, dan versi, dengan `action`, `source`, dan `occurred_at`. Tabel ini tidak menyimpan alamat IP, dan ikut terhapus bersama akun.

#### Versi yang terbit sebelum berlaku

Pemberitahuan privasi berjanji mengumumkan perubahan yang berarti lewat situs dan email akun sebelum perubahan itu berlaku. Karena itu sebuah versi bisa terbit lebih dulu: `sakala.legal.versions` memegang versi terbaru, `sakala.legal.effective_at` kapan versi itu berlaku, dan `sakala.legal.previous_versions` versi yang berlaku sampai saat itu. `LegalDocument::currentVersion()` memilih di antara keduanya menurut waktu sekarang, jadi `auth/options` dan catatan `legal_acceptances` tidak pernah menyebut versi yang belum berlaku, dan pergantiannya tidak butuh deploy. Saat ini hanya pemberitahuan privasi yang punya kedua kunci itu; dokumen tanpa `effective_at` berganti versi begitu konfigurasinya berubah.

#### Mengumumkan versi baru

`php artisan legal:announce-change <versi>` mengantrekan email pengumuman ke setiap akun yang emailnya sudah terverifikasi, apa pun pengaturan notifikasinya. Ringkasan perubahannya diambil dari `App\Support\Legal\LegalChangeCatalog`, jadi versi tanpa ringkasan ditolak. Perintah ini juga menolak versi yang belum menjadi versi terbaru di konfigurasi, `--effective` yang berbeda dari `effective_at`, waktu yang sudah lewat dari tanggal berlaku, dan email yang dimatikan (`sakala.email_delivery_enabled`).

```bash
php artisan legal:announce-change privasi-v6 --dry-run        # hitung saja: sudah diumumkan, menunggu, akan diantrekan
php artisan legal:announce-change privasi-v6 --effective=2027-01-05
php artisan legal:announce-change privasi-v6 --limit=250      # sebagian dulu, misalnya karena kuota harian penyedia email
php artisan legal:announce-change privasi-v6 --interval=2     # jeda antaremail dalam detik (default 1)
```

Setiap akun mendapat satu baris di `legal_change_announcements` dan emailnya di satu transaction, jadi menjalankan ulang, atau dua run bersamaan, tidak pernah mengirim dua kali. Email yang gagal masuk antrean membatalkan barisnya, dan run berikutnya mencobanya lagi. Email dikirim queue worker dengan jeda `--interval`; email yang gagal di worker ada di `failed_jobs` seperti job lain. Akun yang terverifikasi setelah sebuah run mendapat emailnya di run berikutnya. Output hanya berisi angka, tidak pernah alamat email.

#### Mengumumkan beberapa dokumen sekaligus

Dokumen yang berlaku di waktu yang sama bisa diumumkan dalam satu email dengan `--with`, yang boleh diulang:

```bash
php artisan legal:announce-change syarat-v2 --with=penggunaan-wajar-v2 --with=privasi-v7 --dry-run
```

Setiap versi harus lolos pemeriksaan yang sama seperti di atas, dan tanggal berlakunya harus sama. Catatannya tetap satu baris per akun dan versi. Jadi email untuk sebuah akun hanya berisi versi yang belum pernah diumumkan kepadanya, juga bila salah satunya sudah dikirim sendiri sebelumnya, dan akun yang tinggal menunggu satu versi mendapat email biasa untuk dokumen itu. Run yang terputus cukup diulang dengan perintah yang sama. Output menyebut berapa akun yang hanya menerima sisanya.

#### Yang ditampilkan layar persetujuan

`GET /api/v1/auth/legal-acceptance` (session) menjawab ketiga dokumen untuk akun itu, selalu dalam urutan ini:

```json
{ "data": [
  { "document": "terms", "title": "Syarat Layanan", "url": "https://sakala.dev/syarat", "version": "syarat-v2",
    "status": "needs_agreement", "recorded_version": "syarat-v1", "changes_since": "syarat-v1", "changes": ["…"] },
  { "document": "acceptable_use", "title": "Kebijakan Penggunaan Wajar", "url": "https://sakala.dev/penggunaan-wajar", "version": "penggunaan-wajar-v1",
    "status": "current", "recorded_version": "penggunaan-wajar-v1", "changes_since": null, "changes": [] },
  { "document": "privacy_notice", "title": "Pemberitahuan Privasi", "url": "https://sakala.dev/privasi", "version": "privasi-v7",
    "status": "changed", "recorded_version": "privasi-v5", "changes_since": "privasi-v6", "changes": ["…"] }
] }
```

| Field | Tipe | Arti |
| --- | --- | --- |
| `document` | `terms`, `acceptable_use`, atau `privacy_notice` | |
| `title`, `url` | string | Judul dalam bahasa Indonesia dan halamannya di situs. |
| `version` | string | Versi yang berlaku sekarang. Kirim `version` dari `terms` dan `acceptable_use` di jawaban ini saat menyetujui, supaya yang dicatat sama dengan yang ditampilkan. |
| `status` | `needs_agreement`, `changed`, atau `current` | `needs_agreement`: menunggu persetujuan akun ini. `changed`: lebih baru dari catatan akun ini, tetapi tidak meminta apa pun; hanya pemberitahuan privasi. Bila `recorded_version` `null`, dokumen itu baru bagi akun ini, jadi jangan ditampilkan sebagai perubahan. `current`: sudah tercatat. |
| `recorded_version` | string atau `null` | Versi terakhir yang disetujui atau diketahui akun ini. `null` untuk akun yang belum punya catatan, misalnya login pertama lewat GitHub. |
| `changes_since` | string atau `null` | Versi awal perbandingan `changes`. `null` bila `changes` kosong. |
| `changes` | array string | Teks biasa berbahasa Indonesia, terlama dulu, dari `LegalChangeCatalog`. Untuk dokumen yang butuh persetujuan, isinya semua perubahan sejak versi yang disetujui. Untuk pemberitahuan privasi, hanya perubahan versi terakhir, karena setiap perubahannya sudah diumumkan lewat email. Kosong bila tidak ada yang baru, akunnya belum punya catatan, atau ringkasannya tidak lengkap; tampilkan tautannya saja. |

Ada dokumen berstatus `needs_agreement` tepat ketika `legal_acceptance_required` bernilai `true`. Menyetujui mencatat ketiganya, jadi setelah itu semuanya `current`. Versi yang sudah terbit tetapi belum berlaku tidak muncul. `GET /api/v1/auth/options` tidak berubah.

#### Akibatnya bila belum disetujui

`legal_acceptance_required` melihat Syarat Layanan dan Kebijakan Penggunaan Wajar saja. Saat keduanya belum disetujui pada versi terbaru, membuat proyek, inspeksi ulang, dan deploy dijawab `403 LEGAL_ACCEPTANCE_REQUIRED`, dan auto-deploy dari push dilewati dengan notifikasi `project_issue`. Yang tetap jalan: membaca, membatalkan deployment, menghapus proyek, ekspor data, dan menghapus akun, supaya tidak ada yang harus setuju dulu untuk pergi. Mengganti versi privasi tidak meminta apa pun. Akun yang sudah ada sebelum fitur ini diperlakukan sama: diminta sekali, tanpa kehilangan data.

Membuat database, bucket, atau Valkey ditolak dengan cara yang sama. Yang sudah ada tetap bisa dibaca, dihapus, dan dilihat kredensialnya.

### Menghapus Akun

`DELETE /api/v1/auth/account` hanya menerima session dan menjawab `204`. Body: `email` (harus email akun itu, diketik ulang) dan `current_password`. Akun tanpa kata sandi tidak mengirim `current_password`, tetapi harus sudah login lewat provider-nya pada session yang sama dalam `SAKALA_OAUTH_REAUTHENTICATION_MINUTES` terakhir; bila belum, jawabannya `403 REAUTHENTICATION_REQUIRED`, dan Console mengarahkannya login ulang. Tindakan ini tidak bisa dibatalkan, dan dibatasi `SAKALA_ACCOUNT_SECURITY_RATE_LIMIT`.

| Yang terjadi | Keterangan |
| --- | --- |
| Proyek di workspace pribadi | Lewat jalur [Menghapus Project](API_CONVENTIONS.md#menghapus-project): workload dihentikan, attempt dibatalkan, baris menunggu `projects:purge-deleted`. Selama menunggu, `projects.user_id` dan `projects.workspace_id` bernilai `null`. Environment variable dan salinannya dihapus saat itu juga, tidak menunggu masa simpan. |
| Workspace | Workspace pribadi, ruang peserta kelas milik akun ini (ADR-026; proyek, database, bucket, dan Valkey-nya lewat jalur yang sama dengan workspace pribadi), dan semua keanggotaan dihapus. Keanggotaan kelasnya menjadi `ended` dengan NIM, akun, dan ruang dikosongkan. Akun yang menjadi staf kelas kehilangan baris stafnya. Undangan tertunda yang dikirim akun ini dicabut. Tim yang dimiliki sendirian dan sudah kosong ikut dihapus. Tim lain tetap ada, dan project tim yang dibuat akun ini tetap milik timnya dengan `user_id` kosong. |
| Dihapus saat itu juga | Baris user, OAuth account dan tokennya, feedback, notifikasi, persetujuan dokumen, catatan pengumuman perubahan dokumen, secret verifikasi dua langkah dan kode cadangan, personal access token, semua session, token reset kata sandi, relasi GitHub installation, dan avatar. `pending_email` hilang bersama baris user, jadi tautan ganti email dan verifikasi yang lama menjadi tidak berlaku. |
| GitHub installation | Baris installation ikut dihapus bila tidak ada user lain yang terhubung dan tidak ada proyek hidup yang memakainya, termasuk proyek tim. Akses GitHub App di sisi GitHub dicabut sendiri oleh pengguna. |
| Yang tetap ada | `audit_events` berisi ID, termasuk event `account.deleted` tanpa email; `retired_project_slugs`; `usage_signal_records` sampai masa simpannya habis; `deployments` milik proyek sampai purge dengan `requested_by` kosong. |
| Email konfirmasi | Dikirim ke alamat lama bila `sakala.email_delivery_enabled` aktif. Penghapusan tidak bergantung pada email ini. |

Pemilik terakhir tim yang masih punya proyek dijawab `409 LAST_WORKSPACE_OWNER` dengan `workspaces` berisi tim tersebut, sebelum apa pun dihapus: jadikan anggota lain owner atau hapus proyeknya dulu. Akun admin dijawab `409 ADMIN_ACCOUNT_CANNOT_BE_DELETED`: peran admin dicabut dulu, supaya tidak ada deployment yang kehilangan satu-satunya admin. Proses bisa diulang kalau terputus, karena setiap langkahnya aman dijalankan lagi. Bila proyek baru terus muncul selama proses, jawabannya `409 ACCOUNT_DELETION_CONFLICT`; foreign key `projects.user_id` dan `projects.workspace_id` tetap `RESTRICT`, sehingga proyek yang masih hidup tidak bisa kehilangan workspace di tengah proses.

### Ekspor Data

`GET /api/v1/auth/account/export` hanya menerima session, dengan `Cache-Control: no-store`. Isinya data milik akun itu dalam `data`: `account` (termasuk `two_factor_enabled_at` bila akun itu memakai [verifikasi dua langkah](#verifikasi-dua-langkah), `legal_acceptances`, `oauth_accounts`, `github_installations`, `classroom_enrollments` dengan kelas, status, NIM, dan waktu bergabung (ADR-026), dan `workspaces` dengan peran serta waktu bergabung), `databases` dari workspace pribadi (nama, status, ukuran, dan waktu dibuat saja; isinya diunduh lewat [Ekspor isi database](API_CONVENTIONS.md#ekspor-isi-database)), `projects` dari workspace pribadi (termasuk yang masih dalam masa simpan setelah dihapus; project tim milik timnya dan tidak ikut), `deployments`, `environment_variables`, `notifications`, `feedback`, `api_tokens` (metadata token API saja, tanpa token atau hash-nya), `workspace_usage_days`, dan `project_usage_days` (pemakaian per hari, lihat [Metering Pemakaian](USAGE_METERING.md#privasi) untuk workspace mana saja).

Environment variable hanya berisi nama, `is_secret`, dan `project_id`, tidak pernah nilainya, juga untuk variabel non-secret. Token OAuth, secret verifikasi dua langkah, kode cadangan, dan hash kata sandi tidak pernah ikut. Log deployment dan jejak audit tidak termasuk.

`suspension_appeals` memuat banding yang dikirim akun itu. Laporan penyalahgunaan tentang proyeknya tidak ada di ekspor, karena keberadaannya bisa mengungkap pelapor ([ABUSE.md](ABUSE.md#penghapusan-akun-dan-ekspor-data)).

Setiap koleksi dibatasi `SAKALA_ACCOUNT_EXPORT_MAX_ITEMS` item terbaru, dan `truncated` menyebut koleksi yang terpotong. Ekspor dibatasi `SAKALA_ACCOUNT_EXPORT_RATE_LIMIT` per jam per user.

### GitHub App

GitHub App user-to-server OAuth berjalan di atas session foundation ini. OAuth adalah browser flow,
sehingga route-nya berada di web middleware, bukan di API JSON versioned:

| Endpoint | Kegunaan |
| --- | --- |
| `GET /auth/github/redirect` | Membuka authorization flow GitHub App. |
| `GET /auth/github/callback` | Menerima callback GitHub dan membuat session Console. |

Flow browser:

1. Browser membuka `GET /auth/github/redirect` pada API.
2. API menyimpan dan memverifikasi OAuth state melalui session Laravel.
3. GitHub mengarahkan browser ke `GET /auth/github/callback` pada API.
4. API menemukan identitas berdasarkan kombinasi `provider` dan `provider_user_id`.
5. Jika identitas belum ada, API membuat user baru dari email GitHub yang terverifikasi dan membuat `OAuthAccount`.
6. Jika email sudah dipakai user lain tanpa identity GitHub yang sama, API tidak melakukan account linking otomatis.
7. Laravel membuat session baru dan meregenerasi session ID.
8. API mengarahkan browser kembali ke `SAKALA_CONSOLE_URL/auth/github/callback`
   tanpa credential pada URL.
9. Console mengambil user melalui `GET /api/v1/auth/user`.

GitHub App tidak memakai OAuth scope URL. Permission user dan repository
ditentukan pada registrasi GitHub App. User access token dan refresh token
disimpan terenkripsi untuk menjaga session koneksi dan mengotorisasi pilihan
installation maupun repository pengguna. Token installation hanya dipakai API
untuk operasi layanan setelah project terikat, tidak disimpan di database, dan
hanya dicache terenkripsi sebelum kedaluwarsa.

### Credential repository untuk agent

Repository private tidak pernah diakses agent dengan user token. Saat command
`InspectProject`/`DeployProject` memakai `repository_access =
temporary_credential`, agent yang memiliki command meminta
`POST /api/agent/v1/commands/{command}/repository-credential` dan menerima
installation token GitHub App yang dibatasi ke satu repository dengan
`contents:read`. API memverifikasi kepemilikan command, status command,
installation yang masih aktif, dan bahwa orang yang menjadi sandaran akses
project masih terhubung ke installation sebelum mencetak token (untuk project
tim: owner atau member saat ini yang terhubung ke installation). Token ini tidak di-cache, tidak disimpan,
dan hanya dicatat sebagai audit event tanpa nilai tokennya. Lihat
[Agent API](AGENT_API.md#repository-credential).

### GitHub installation

Repository publik dapat divalidasi dengan URL tanpa credential. Repository
private atau repository organisasi harus dipilih dari GitHub App installation.
Browser membuka `/auth/github/install`, GitHub mengembalikan setup callback,
dan API memverifikasi installation tersebut terhadap user GitHub yang sedang
login sebelum menyimpannya. Webhook `POST /api/v1/webhooks/github` memverifikasi
`X-Hub-Signature-256` dan memperbarui status installation ketika akses berubah.

Untuk mengubah cakupan repository installation yang sudah terhubung, Console
menavigasi browser ke `GET /auth/github/installations/{installation}/configure`.
API memverifikasi kepemilikan installation terlebih dahulu, lalu redirect ke
halaman Configure GitHub yang sesuai untuk akun personal atau organisasi. Saat
GitHub mengirim setup callback setelah perubahan, API kembali memverifikasi
akses user sebelum memperbarui relasi installation.

Callback yang gagal selalu mengarahkan user ke
`SAKALA_CONSOLE_URL/auth/github/callback` dengan query `error` berisi kode
error non-sensitif: `github_access_denied`, `github_invalid_state`,
`github_email_unavailable`, `github_email_conflict`, atau
`github_provider_failure`. Kegagalan tidak mengembalikan bearer token,
personal access token, detail provider, maupun credential pada URL.

Konfigurasi GitHub App harus memakai callback URI yang persis sama dengan
`GITHUB_APP_REDIRECT_URI`. Untuk local development:

```text
http://api.sakala.localhost:8000/auth/github/callback
```

Untuk deployment, gunakan host API yang sebenarnya, misalnya:

```text
https://api.sakala.dev/auth/github/callback
```

Jangan mematikan atau melewati state callback. State session adalah proteksi
callback browser terhadap CSRF.

### Login Google

Login Google memakai Socialite sebagai browser OAuth flow dan menggunakan
session `web` yang sama dengan login email/password. Route OAuth tidak berada
di bawah `/api/v1` karena callback harus mempertahankan state session browser:

| Endpoint | Kegunaan |
| --- | --- |
| `GET /auth/google/redirect` | Membuka authorization flow Google. |
| `GET /auth/google/callback` | Menerima callback Google dan membuat session Console. |

Flow Google:

1. Browser membuka `GET /auth/google/redirect` pada API.
2. API menyimpan OAuth state pada session Laravel dan meminta scope `openid`,
   `profile`, serta `email`.
3. Google mengarahkan browser ke callback API.
4. API hanya menerima profile dengan `email_verified` bernilai true.
5. API menemukan identitas berdasarkan kombinasi `provider=google` dan
   `provider_user_id`.
6. Jika identitas belum ada tetapi email sudah dipakai user lain, API menolak
   login dengan `google_email_conflict` dan tidak melakukan account linking
   otomatis.
7. Jika identitas belum ada dan email belum dipakai, API membuat user baru
   terverifikasi tanpa password lokal dan membuat `OAuthAccount` Google.
8. Laravel membuat session baru dan meregenerasi session ID.
9. API mengarahkan browser kembali ke Console tanpa credential pada URL.
10. Console mengambil user melalui `GET /api/v1/auth/user`.

Access token dan refresh token Google hanya digunakan oleh Socialite selama
callback dan tidak disimpan ke database. Login Google tidak membuat bearer
token atau personal access token. Callback yang gagal mengarahkan user ke
halaman login Console dengan kode error non-sensitif:
`google_access_denied`, `google_invalid_state`,
`google_email_unavailable`, `google_email_conflict`, atau
`google_provider_failure`.

Konfigurasi Google harus memakai callback URI yang persis sama dengan
`GOOGLE_REDIRECT_URI`. Untuk local development:

```text
http://api.sakala.localhost:8000/auth/google/callback
```

State callback tidak boleh dimatikan atau diganti dengan `stateless()`. State
session melindungi callback browser terhadap CSRF.

## Agent dan Machine Client

Agent tidak memakai session browser. Kontrak agent menggunakan `Authorization: Bearer <token>` dan `X-Agent-Id`.

### Provisioning

Agent hanya dapat didaftarkan oleh user berstatus **Admin** melalui endpoint POST `/api/agent/v1/agents`. Endpoint ini hanya menerima session Console (`auth:web`); request tanpa session dijawab `401`, termasuk request dengan bearer token, dan user yang bukan admin dijawab `403`.

Untuk provisioning dari server — termasuk node pertama, ketika belum ada admin yang bisa login — tersedia command setara:

```bash
php artisan agent:provision "production-runtime-01" \
  --description="Production runtime node" \
  --actor=admin@example.com
```

`--actor` opsional dan hanya menerima user Admin; bila diisi user lain, command ditolak. Output berupa dua baris assignment env (`SAKALA_AGENT_ID`, `SAKALA_AGENT_TOKEN`) agar script provisioning dapat menuliskannya langsung ke file environment agent. Command hanya dapat dijalankan oleh pemegang akses shell server, yang setara dengan akses admin.

Response menyimpan plaintext token sekali saja di body — token tidak disimpan dalam database, tidak masuk log, dan tidak muncul di response berikutnya. Database hanya menyimpan hash HMAC dan 10 karakter awalan (`token_prefix`) untuk keperluan identifikasi.

### Identitas

Setiap agent memiliki `agent_id` berupa UUIDv7 dengan prefix `agent-`, misalnya `agent-a1b2c3d4-...`. Nilai ini ditetapkan saat provisioning dan menjadi identitas tetap node runtime. Sakala agent membaca nilai ini dari konfigurasi lokal (biasanya `SAKALA_AGENT_ID`) dan mengirimkannya pada header `X-Agent-Id` di setiap request.

### Hashing

Token bearer di-hash dengan `hash_hmac('sha256', $token, config('app.key'))`. Middleware menggunakan `hash_equals()` untuk perbandingan waktu-konstan agar tahan timing attack. Kontrak ini sama dengan yang dipakai DemoSeeder untuk node lokal (`local-agent-01`).

### Rotasi dan Pencabutan

- **Rotate** (`POST /api/agent/v1/agents/{id}/rotate`): mengganti kredensial saja. `auth_status` tidak berubah — jika agent Revoked, rotate tetap menghasilkan status Revoked. Admin harus melakukan revoke terpisah untuk menonaktifkan akses.
- **Revoke** (`POST /api/agent/v1/agents/{id}/revoke`): mengubah `auth_status` menjadi `Revoked`. Agent yang sudah dicabut tidak bisa kembali aktif kecuali admin membuat agent baru atau mengubah status secara eksplisit.

Middleware mengembalikan **403 Forbidden** untuk agent Revoked (bukan 401), sehingga berbeda jelas antara "token salah" dan "akses ditarik".

### Status Terpisah

`auth_status` (Active/Revoked) mengontrol **otorisasi**, sedangkan `status` (offline/ready/dst) mengontrol **runtime**. Keduanya independen — rotasi token tidak mengubah runtime status, dan revokasi tidak mengubah cara agent dilaporkan di dashboard.

JWT tidak menjadi default untuk Console. Personal access token Sanctum hanya
dipakai ketika kebutuhan machine client sudah didefinisikan; sampai saat itu
tidak ada route yang menerimanya (lihat Session dan Personal Access Token).
