# Token API

Kontrak `/api/token/v1`: endpoint yang dibuka CLI Sakala, CI, dan agent AI dengan
personal access token, tanpa Console (api #130, desain
`audit/DESIGN_API_TOKENS_CLI_2026-12-12.md`). Dokumen ini ditulis supaya CLI
(Rust, repo `gmedia/sakala-cli`) bisa dibuat tanpa membaca kode API.

Sumber kebenaran bentuk request dan response adalah snapshot OpenAPI
[`docs/openapi/token-v1.json`](openapi/token-v1.json), yang dibuat Scramble dari
route, Form Request, dan API Resource yang sama dengan Console. Bagian
[Tipe](#tipe) di akhir dokumen ini dibuat otomatis dari snapshot itu, dan setiap
contoh JSON di sini diperiksa terhadap snapshot oleh
`tests/Feature/Api/Token/TokenApiContractDocumentTest.php`. Kalau prosa dan
tabel berbeda, tabel yang benar; laporkan sebagai bug dokumen.

## Ringkasan untuk klien

| Hal | Nilai |
| --- | --- |
| Base path | `/api/token/v1` di host API, misalnya `https://api.sakala.example/api/token/v1`. |
| Autentikasi | `Authorization: Bearer skl_pat_…` di setiap request. |
| Header lain | `Accept: application/json`; `Content-Type: application/json` untuk body; `Idempotency-Key` opsional pada deploy dan rollback. |
| Body sukses | Object JSON dengan `data`; daftar juga punya `meta` (dan `links` untuk paginasi Laravel). `204` tanpa body. |
| Body error | `{ "message": "…", "code": "…" }`; `code` tidak selalu ada. Lihat [Error](#error). |
| Waktu | ISO 8601 UTC. |
| Batas | 120 request per menit per token, 20 perubahan per menit per token. Lihat [Rate limit](#rate-limit). |
| Versi | `v1` hanya bertambah; perubahan yang memutus klien pindah ke `/api/token/v2`. |

## Ketersediaan

Seluruh jalur ini berada di balik `SAKALA_API_TOKENS_ENABLED` (default `false`,
lihat [Configuration](CONFIGURATION.md#token-api)). Selama mati, setiap route di
bawah `/api/token/v1` menjawab `404` tanpa `code` sebelum token dibaca, jadi
klien bisa membedakan "server ini belum membuka Token API" dari "token ditolak".
`GET /token` adalah cara paling murah untuk memeriksanya: route itu selalu ada
saat flag menyala, sehingga `404` di sana berarti Token API mati.

Dua route punya flag sendiri dan menjawab `404` saat flag-nya mati walaupun Token
API menyala: uptime (`SAKALA_UPTIME_ALERTS_ENABLED`) dan pencarian log runtime
(`SAKALA_RUNTIME_LOG_SEARCH_ENABLED`).

## Autentikasi

Token dibuat pemiliknya di Console (Pengaturan, tab token API) dan hanya
ditampilkan sekali. Bentuknya `skl_pat_` + 40 karakter alfanumerik + 8 digit
heksadesimal (checksum), cocok dengan pola
`^skl_pat_[A-Za-z0-9]{40}[0-9a-f]{8}$`. Klien boleh memeriksa pola ini sebelum
menyimpan token, tetapi keabsahannya hanya ditentukan server.

```http
GET /api/token/v1/token HTTP/1.1
Host: api.sakala.example
Authorization: Bearer skl_pat_<40 karakter><8 heksadesimal>
Accept: application/json
```

- Token hanya dikirim di header `Authorization`, tidak pernah di query string,
  body, atau cookie. Session Console tidak berlaku di jalur ini: cookie
  dijawab `401 TOKEN_INVALID`.
- Setiap token milik satu akun, terikat ke tepat satu workspace, dan berlaku 7,
  30, atau 90 hari. Tidak ada token tanpa masa berlaku. Setelah `expires_at`,
  token dijawab `401 TOKEN_INVALID`; pemiliknya membuat ulang token di Console
  (token asli berganti, nama dan scope tetap).
- Token tidak pernah membawa hak admin Sakala, juga bila pemiliknya admin.
- Satu akun dengan tiga workspace butuh tiga token. CLI menyimpan satu token per
  profil.

Setelah login, klien sebaiknya memanggil `GET /token` untuk menampilkan
workspace, peran, scope, dan sisa masa berlaku, lalu memperingatkan pengguna
beberapa hari sebelum `expires_at`.

<!-- contract: GET /token 200 -->
```json
{
  "data": {
    "id": 42,
    "name": "GitHub Actions toko-kopi",
    "scopes": ["projects:read", "logs:read", "deploy"],
    "inactive_scopes": [],
    "workspace": {
      "id": "0193a9c2-1b7e-7c3d-9a40-5e1f2b3c4d5e",
      "name": "Toko Kopi",
      "slug": "toko-kopi",
      "role": "member"
    },
    "user": { "id": 7, "username": "rina", "name": "Rina" },
    "expires_at": "2027-01-21T03:00:00+00:00",
    "created_at": "2026-12-22T03:00:00+00:00"
  }
}
```

`DELETE /token` mencabut token yang dipakai request itu (hard delete) dan
menjawab `204`. Request berikutnya dengan token itu dijawab `401 TOKEN_INVALID`.
Ini yang dipanggil `sakala logout`.

### Scope dan peran

Setiap route kecuali `/token` butuh satu scope. Scope membatasi apa yang boleh
dilakukan token; peran pemilik di workspace token membatasi lagi, dan peran itu
dibaca ulang di setiap request. Jadi token tidak pernah bisa melebihi
pemiliknya, dan penurunan peran langsung berlaku.

| Scope | Route | Peran minimal |
| --- | --- | --- |
| `projects:read` | Daftar dan detail project, deployment, event deployment, uptime | `viewer` |
| `logs:read` | Log build dan pencarian log runtime | `viewer` |
| `deploy` | Deploy, rollback, batal | `member` |
| `variables:read` | Daftar variabel: nama, `is_secret`, nilai non-secret | `viewer` |
| `variables:write` | Menambah, mengubah, menghapus variabel; API tidak pernah mengirim nilai secret kembali, tetapi lihat [Token yang bisa menulis variabel](#token-yang-bisa-menulis-variabel) | `member` |

- Token tanpa scope route itu dijawab `403 TOKEN_SCOPE_MISSING` dengan
  `required_scopes`.
- Token dengan scope yang tidak lagi diizinkan peran pemiliknya (misalnya
  `deploy` setelah diturunkan menjadi `viewer`) dijawab `403` tanpa `code`.
  `GET /token` menyebut scope seperti itu di `inactive_scopes`.
- Project di luar workspace token dijawab `403` tanpa `code`, sama seperti
  project yang bukan milik akun itu di Console. Project yang dipindah ke
  workspace lain langsung tidak terjangkau.

### Token yang bisa menulis variabel

API tidak pernah mengirim nilai secret ke token. Itu bukan berarti pemegang
token tidak bisa sampai ke secret: siapa pun yang memegang `variables:write`
bersama `deploy` bisa memengaruhi apa yang dilakukan aplikasi yang berjalan
dengan secret-nya, misalnya dengan mengganti alamat layanan yang dihubungi
aplikasi lalu men-deploy. `variables:write` saja sudah cukup untuk menyiapkan
perubahan yang berlaku pada deploy berikutnya, siapa pun yang men-deploy.

Jaga token seperti itu sama ketatnya dengan secret project itu sendiri: simpan di
secret store CI, beri masa berlaku pendek, dan cabut begitu dicurigai bocor. Bila
bocor, ganti juga secret project-nya. Untuk CI yang hanya men-deploy, pakai token
tanpa `variables:write`.

Sebagai pembatas tambahan, token tidak bisa menulis nama variabel yang menentukan
apa yang dijalankan (lihat [Variabel](#variabel)). Daftar nama tidak mungkin
lengkap, jadi pembatas itu tidak menggantikan penjagaan di atas.

### Yang tidak ada di jalur ini

Membaca nilai secret lewat API, membuat, mengubah, atau menghapus project, workspace dan
anggotanya, database, bucket, Valkey, akun, notifikasi, admin, provisioning
agent, dan pengelolaan token. Semua itu tetap hanya lewat Console. Token yang
dikirim ke route Console (`/api/v1/...`) dijawab `401`.

## Konvensi

- **ID.** Project dan deployment memakai UUID (string). Variabel memakai integer.
  Path dengan ID project atau deployment yang bukan UUID tidak cocok dengan route
  mana pun dan dijawab `404`. Slug project tidak dipakai di path: klien mengubah
  slug menjadi ID dengan `GET /projects?slug=<slug>`. `sequence` deployment adalah
  nomor urut yang dilihat pengguna ("deployment #12"), bukan ID.
- **Envelope.** Response sukses selalu object dengan `data`. Daftar kosong adalah
  `[]`, tidak pernah `null` atau tidak ada.
- **Field baru.** Di `v1` field, nilai enum, dan route boleh bertambah. Klien
  wajib mengabaikan field yang tidak dikenalnya dan memperlakukan nilai enum yang
  tidak dikenal secara umum (misalnya menampilkannya apa adanya), bukan gagal.
- **Waktu.** Semua waktu ISO 8601 dalam UTC, kadang dengan offset `+00:00`, kadang
  dengan akhiran `Z` dan mikrodetik (`2026-12-22T03:00:00.000000Z`). Pakai parser
  RFC 3339 yang menerima keduanya. Input waktu boleh membawa offset apa pun; tanpa
  offset dibaca sebagai UTC, bukan WIB.
- **Bahasa.** `message` umumnya berbahasa Indonesia (sebagian bawaan framework
  berbahasa Inggris, misalnya `403` tanpa `code` dan `429`) dan boleh berubah. Klien memilih
  perilaku dari status HTTP dan `code`, lalu menampilkan `message` apa adanya.
- **Nullable dan opsional.** Tabel di bagian [Tipe](#tipe) membedakan "Nullable"
  (nilainya bisa `null`) dari "Selalu ada" (key-nya selalu ada di object).

## Error

Bentuknya sama dengan Console:

| Field | Tipe | Ada | Arti |
| --- | --- | --- | --- |
| `message` | string | selalu | Penjelasan untuk pengguna; bahasa Indonesia bila ada `code`. |
| `code` | string | hanya untuk error yang punya kode | Kode stabil untuk dibaca mesin. |
| `errors` | object, key nama field, nilai array of string | hanya `422` validasi | Pesan per field. |
| lainnya | bergantung `code` | bergantung `code` | Misalnya `required_scopes`, `limit`, `current`, `reason`, `status`. |

Yang perlu dilakukan klien per status:

| Status | `code` | Arti | Yang dilakukan klien |
| --- | --- | --- | --- |
| `401` | `TOKEN_INVALID` | Token tidak dikirim, tidak dikenal, kedaluwarsa, dicabut, token lama tanpa workspace, pemiliknya sudah keluar dari workspace token, atau workspace itu mewajibkan verifikasi dua langkah dan pemiliknya belum mengaktifkannya (token yang sama jalan lagi sesudahnya). Sengaja tidak dibedakan. | Hentikan, minta pengguna memeriksa token itu di Console atau membuat yang baru. Jangan diulang. |
| `403` | `TOKEN_SCOPE_MISSING` | Token tidak punya scope route itu. `required_scopes` berisi scope yang kurang. | Sebutkan scope yang kurang. Jangan diulang. |
| `403` | `LEGAL_ACCEPTANCE_REQUIRED` | Pemilik token belum menyetujui Syarat Layanan versi terbaru. Hanya deploy dan rollback. | Minta pengguna membuka Console dan menyetujuinya. |
| `403` | tidak ada | Peran pemilik tidak mengizinkan, atau project di luar workspace token. | Tampilkan `message`. Jangan diulang. |
| `404` | tidak ada | Data tidak ada atau tidak terjangkau lewat route itu (misalnya deployment milik project lain), route tidak ada, atau fiturnya mati (lihat [Ketersediaan](#ketersediaan)). | Tampilkan "tidak ditemukan". |
| `409` | ada atau tidak | Keadaan tidak memungkinkan, misalnya `DEPLOYMENT_ALREADY_FINISHED`, `DEPLOYMENT_NOT_ROLLBACK_TARGET`, `PROJECT_SUSPENDED`. Tanpa `code`: `Idempotency-Key` dipakai untuk request lain. | Tampilkan `message`. |
| `422` | ada | Aturan bisnis, misalnya `BUILD_RATE_LIMIT_EXCEEDED`, `ACTIVE_DEPLOYMENT_LIMIT_EXCEEDED`, `LOG_SEARCH_TOO_BROAD`, `TOKEN_VARIABLE_RESERVED` (juga membawa `errors`). | Tampilkan `message`; beberapa membawa angka untuk ditampilkan. |
| `422` | tidak ada | Validasi; `errors` berisi pesan per field. | Tampilkan pesan per field. |
| `429` | tidak ada | Rate limit. | Tunggu `Retry-After` detik, lalu ulangi. |
| `503` | `GITHUB_UNAVAILABLE`, `GITHUB_RATE_LIMITED` | GitHub bermasalah atau membatasi saat deploy membaca branch atau commit. `GITHUB_RATE_LIMITED` membawa `retry_after` dan header `Retry-After`. | Ulangi nanti dengan `Idempotency-Key` yang sama. |
| `5xx` lain | tidak ada | Kesalahan server. | Ulangi dengan jeda hanya untuk `GET` dan request dengan `Idempotency-Key`. |

Kode bisnis Console lewat apa adanya; daftar lengkapnya, beserta field tambahan
tiap kode, ada di [API Conventions](API_CONVENTIONS.md#error-bisnis). Tabel per
endpoint di bagian [Tipe](#tipe) hanya memuat kode yang dikenali generator
OpenAPI, jadi bukan daftar tertutup: kode yang tidak dikenal klien ditangani
menurut status HTTP-nya dengan menampilkan `message`.

<!-- contract: GET /token 401 -->
```json
{
  "message": "Token tidak valid atau sudah berakhir. Buat token baru di Console.",
  "code": "TOKEN_INVALID"
}
```

<!-- contract: POST /projects/{project}/deployments 403 -->
```json
{
  "message": "Token ini tidak punya izin deploy. Buat token baru dengan izin itu di Console.",
  "code": "TOKEN_SCOPE_MISSING",
  "required_scopes": ["deploy"]
}
```

<!-- contract: GET /projects 422 -->
```json
{
  "message": "Kolom per page harus bernilai 1 sampai 50.",
  "errors": { "per_page": ["Kolom per page harus bernilai 1 sampai 50."] }
}
```

<!-- contract: GET /projects/{project} 404 -->
```json
{ "message": "Data tidak ditemukan." }
```

## Rate limit

| Limiter | Batas default | Dihitung per | Berlaku untuk | Config |
| --- | --- | --- | --- | --- |
| `token-api` | 120 per menit | token | Semua route | `SAKALA_TOKEN_API_RATE_LIMIT` |
| `token-api-write` | 20 per menit | token | Deploy, rollback, batal, dan menambah, mengubah, atau menghapus variabel; di atas `token-api` | `SAKALA_TOKEN_API_WRITE_RATE_LIMIT` |
| `log-search` | 30 per menit | akun, bersama Console | Pencarian log runtime | `SAKALA_LOG_SEARCH_RATE_LIMIT` |

Setiap request yang lolos autentikasi dihitung, termasuk yang kemudian ditolak
`4xx`. Token lain milik akun yang sama punya hitungan sendiri, kecuali
`log-search`.

- Response sukses membawa `X-RateLimit-Limit` dan `X-RateLimit-Remaining` milik
  limiter route itu yang sisanya paling sedikit. Pada perubahan itu biasanya
  `token-api-write` dan pada pencarian log runtime `log-search`, tetapi bisa
  `token-api` bila token itu sudah banyak membaca di menit yang sama. Pada route
  lain selalu `token-api`.
- `429` membawa `Retry-After` (detik), `X-RateLimit-Limit`,
  `X-RateLimit-Remaining` (`0`), dan `X-RateLimit-Reset` (Unix time, detik) milik
  limiter yang tercapai. Body-nya `{ "message": "Too Many Attempts." }` tanpa
  `code`.

Deploy juga dibatasi kuota workspace yang sama dengan Console: batas build per
jam (`422 BUILD_RATE_LIMIT_EXCEEDED`) dan deployment aktif
(`422 ACTIVE_DEPLOYMENT_LIMIT_EXCEEDED`).

## Paginasi

Ada tiga bentuk, bergantung endpoint.

**Halaman bernomor**: `GET /projects` (`per_page` 1 sampai 50, default 20) dan
`GET /projects/{project}/deployments` (`per_page` 1 sampai 6, default 6). Kirim
`page` (mulai 1; nomor yang tidak masuk akal besarnya dijawab `422`). Halaman terakhir adalah `meta.last_page`; `links.next` bernilai
`null` di halaman terakhir. URL di `links` dan `meta` absolut, dibentuk dari URL
yang diterima server, yang di balik proxy bisa berbeda dari yang dipakai klien;
klien sebaiknya menyusun URL sendiri dari `page`.

<!-- contract: GET /projects 200 -->
```json
{
  "data": [],
  "links": {
    "first": "https://api.sakala.example/api/token/v1/projects?slug=toko-kopi&page=1",
    "last": "https://api.sakala.example/api/token/v1/projects?slug=toko-kopi&page=1",
    "prev": null,
    "next": null
  },
  "meta": {
    "current_page": 1,
    "from": null,
    "last_page": 1,
    "links": [
      { "url": null, "label": "&laquo; Previous", "page": null, "active": false },
      { "url": "https://api.sakala.example/api/token/v1/projects?slug=toko-kopi&page=1", "label": "1", "page": 1, "active": true },
      { "url": null, "label": "Next &raquo;", "page": null, "active": false }
    ],
    "path": "https://api.sakala.example/api/token/v1/projects",
    "per_page": 20,
    "to": null,
    "total": 0
  }
}
```

Contoh di atas adalah `slug` yang tidak ada di workspace token: daftar kosong,
bukan `404`.

**Cursor**: event deployment (`per_page` 1 sampai 10, default 6, terlama dulu) dan
log build (`per_page` 1 sampai 200, default 6, `order` `asc` atau `desc`). Kirim
`meta.next_cursor` sebagai `cursor` dengan parameter lain yang sama, termasuk
`order`. `meta.next_cursor` bernilai `null` di halaman terakhir. Cursor itu
string opaque: jangan diurai atau dibuat sendiri. Cursor yang tidak dibuat endpoint
itu dijawab `422` pada `cursor`; mulai lagi dari halaman pertama.

Log satu deployment juga memuat output aplikasi yang berjalan (berawalan
`[runtime] `) dan output run jadwal (`process` `job`). Untuk log build saja, kirim
`source=build`. Server yang belum mengenal parameter ini mengabaikannya dan mengirim
semua baris.

<!-- contract: GET /projects/{project}/deployments/{deployment}/logs 200 -->
```json
{
  "data": [
    { "sequence": 3, "stream": "stdout", "process": null, "message": "Build selesai dalam 41 detik", "recorded_at": "2026-12-22T03:01:12.000000Z" },
    { "sequence": 2, "stream": "stdout", "process": null, "message": "npm run build", "recorded_at": "2026-12-22T03:00:31.000000Z" }
  ],
  "links": {
    "first": null,
    "last": null,
    "prev": null,
    "next": "https://api.sakala.example/api/token/v1/projects/0193a9c2-5d1e-7a40-9c11-2f6a8b3e4d51/deployments/0193a9c2-6e2f-7b51-8d22-3a7b9c4f5e62/logs?per_page=2&order=desc&cursor=eyJzZXF1ZW5jZSI6MiwiaWQiOjIsIl9wb2ludHNUb05leHRJdGVtcyI6dHJ1ZX0"
  },
  "meta": {
    "path": "https://api.sakala.example/api/token/v1/projects/0193a9c2-5d1e-7a40-9c11-2f6a8b3e4d51/deployments/0193a9c2-6e2f-7b51-8d22-3a7b9c4f5e62/logs",
    "per_page": 2,
    "next_cursor": "eyJzZXF1ZW5jZSI6MiwiaWQiOjIsIl9wb2ludHNUb05leHRJdGVtcyI6dHJ1ZX0",
    "prev_cursor": null
  }
}
```

**Keyset pencarian log runtime**: `GET /projects/{project}/runtime-logs` selalu
terbaru dulu, `per_page` 1 sampai 200 (default 100). `meta.next_cursor` dikirim
sebagai `cursor` dengan filter yang sama untuk halaman yang lebih lama; `null` di
halaman terakhir. `meta.window` adalah rentang yang benar-benar dicari setelah
default dan pemotongan retensi: `since` yang lebih tua dari retensi (default 7
hari) dimajukan ke batas retensi, bukan ditolak, jadi baca `meta.window`. Bila
rentang setelah pemotongan masih lebih dari 7 hari, jawabannya `422` pada `since`. Query yang terlalu berat dijawab `422 LOG_SEARCH_TOO_BROAD` dengan
`suggested_window_hours`.

<!-- contract: GET /projects/{project}/runtime-logs 200 -->
```json
{
  "data": [
    {
      "id": 812345,
      "deployment_id": "0193a9c2-6e2f-7b51-8d22-3a7b9c4f5e62",
      "deployment_sequence": 12,
      "sequence": 4410,
      "stream": "stderr",
      "process": null,
      "message": "[runtime] Error: connect ECONNREFUSED 10.0.0.5:5432",
      "recorded_at": "2026-12-22T03:00:02.000000Z"
    }
  ],
  "meta": {
    "per_page": 100,
    "next_cursor": null,
    "window": { "since": "2026-12-21T03:10:00.000000Z", "until": "2026-12-22T03:10:00.000000Z" },
    "retention_days": 7,
    "today": { "day": "2026-12-22", "limit_bytes": 4194304, "used_bytes": 120394, "dropped_lines": 0 }
  }
}
```

### Mengikuti log build

Tidak ada streaming di `v1`; klien melakukan polling.

1. Ambil `GET .../deployments/{deployment}/logs?order=asc&per_page=200&source=build`,
   ikuti `meta.next_cursor` sampai `null`, dan cetak barisnya.
2. Simpan `cursor` yang dipakai untuk halaman terakhir (tidak ada untuk halaman
   pertama) dan `sequence` terbesar yang sudah dicetak.
3. Setiap 2 sampai 5 detik, ambil lagi halaman itu dengan `cursor` yang sama.
   Cetak hanya baris dengan `sequence` lebih besar dari yang tersimpan. Bila
   `meta.next_cursor` tidak `null`, lanjutkan ke halaman berikutnya.
4. Berhenti setelah `GET .../deployments/{deployment}` menunjukkan `status`
   `succeeded`, `failed`, atau `cancelled`, lalu ambil sekali lagi untuk baris
   terakhir.

`sequence` naik per deployment dan tidak pernah dipakai ulang, jadi aman untuk
membuang duplikat. Polling setiap 2 detik ditambah status deployment memakai
sekitar 60 dari 120 request per menit.

## Idempotency-Key

`POST /projects/{project}/deployments` dan `POST .../deployments/{deployment}/rollback`
menerima header `Idempotency-Key` opsional.

- Nilainya string UTF-8 tidak kosong setelah spasi di ujung dibuang, paling panjang
  191 karakter; selain itu `422` pada `Idempotency-Key`. Pakai UUID baru per perintah
  pengguna.
- Key berlaku per project dan per akun pemilik token, bukan per token: key yang
  sama dari Console akun yang sama dianggap request yang sama.
- Mengirim ulang key yang sama untuk request yang sama (branch, `commit_sha`,
  `resources`, dan tujuan rollback sama) menjawab `201` dengan deployment yang
  sudah dibuat, tanpa membuat deployment atau build baru. Ulangan yang berhasil
  tetap mencatat `api_token.used` sendiri.
- Key yang sama dengan branch, `resources`, tujuan rollback, atau `commit_sha`
  yang berbeda dijawab `409` tanpa `code`. `force_build` tidak dibandingkan, dan
  ulangan tanpa `commit_sha` juga dianggap sama: keduanya menjawab deployment
  lama. Jadi selalu pakai key baru untuk perintah baru.
- Ulangi dengan key yang sama setelah timeout, putus jaringan, `5xx`, atau
  `503 GITHUB_*`. Jangan membuat key baru untuk retry.

Endpoint lain tidak memakai `Idempotency-Key`:

- Batal (`POST .../cancel`) aman diulang: `200` bila deployment sudah
  `cancelled` (juga bila sebelumnya sudah), `202` selama node masih harus
  menghentikannya, dan `409 DEPLOYMENT_ALREADY_FINISHED` bila sudah `succeeded`
  atau `failed`.
- Menambah variabel dengan `key` yang sudah ada dijawab `422` pada `key`. Untuk
  "set" (buat atau ganti), klien membaca daftar, lalu `PATCH` variabel dengan
  `key` itu atau `POST` bila belum ada. Menghapus variabel yang sudah hilang
  dijawab `404`.

## Endpoint

Semua path relatif terhadap `/api/token/v1`. Kolom Scope adalah scope yang
diperlukan; peran minimal mengikuti [Scope dan peran](#scope-dan-peran). Bentuk
lengkap parameter, body, dan response ada di [Tipe](#tipe).

| Method dan path | Scope | Catatan |
| --- | --- | --- |
| `GET /token` | tidak ada | Token yang dipakai. |
| `DELETE /token` | tidak ada | Mencabut token itu. `204`. |
| `GET /projects` | `projects:read` | Project workspace token, terbaru dulu. `slug` menyaring ke satu project. |
| `GET /projects/{project}` | `projects:read` | Detail project, termasuk deployment terbaru dan status runtime. |
| `GET /projects/{project}/deployments` | `projects:read` | Terbaru dulu. `filter` `7_days`, `30_days`, `all`; `search` nomor deployment. |
| `GET /projects/{project}/deployments/{deployment}` | `projects:read` | Status satu deployment; dipakai untuk menunggu deploy selesai. |
| `GET /projects/{project}/deployments/{deployment}/events` | `projects:read` | Tahapan deployment, terlama dulu. |
| `GET /projects/{project}/uptime` | `projects:read` | Status uptime. `404` bila `SAKALA_UPTIME_ALERTS_ENABLED` mati. |
| `GET /projects/{project}/deployments/{deployment}/logs` | `logs:read` | Log build, rilis, dan proses (`process`). |
| `GET /projects/{project}/runtime-logs` | `logs:read` | Pencarian log runtime. `404` bila `SAKALA_RUNTIME_LOG_SEARCH_ENABLED` mati. Limiter `log-search`. |
| `POST /projects/{project}/deployments` | `deploy` | Deploy head branch atau `commit_sha`. `201`. `Idempotency-Key`. Butuh persetujuan dokumen terbaru. |
| `POST /projects/{project}/deployments/{deployment}/rollback` | `deploy` | Kembali ke deployment itu. `201`. `Idempotency-Key`. Butuh persetujuan dokumen terbaru. |
| `POST /projects/{project}/deployments/{deployment}/cancel` | `deploy` | `200` atau `202`. Tetap bisa walaupun dokumen terbaru belum disetujui, seperti di Console. |
| `GET /projects/{project}/environment-variables` | `variables:read` | Semua variabel sekaligus, terbaru dulu. Variabel secret tidak punya key `value`. |
| `POST /projects/{project}/environment-variables` | `variables:write` | `201`. Secret kecuali `is_secret` `false`. `422 TOKEN_VARIABLE_RESERVED` untuk nama yang tertutup bagi token. |
| `PATCH /projects/{project}/environment-variables/{environmentVariable}` | `variables:write` | `value` dan `is_secret`, keduanya opsional. `422 TOKEN_VARIABLE_RESERVED` seperti `POST`. |
| `DELETE /projects/{project}/environment-variables/{environmentVariable}` | `variables:write` | `204`. `422 TOKEN_VARIABLE_RESERVED` seperti `POST`. |

### Deploy

Body minimal `{ "branch": "<branch project>" }`; `branch` wajib sama dengan
branch project (`branch` di `GET /projects/{project}`). `commit_sha` (7 sampai 40
heksadesimal) men-deploy commit itu bila ada di riwayat branch, `force_build`
`true` selalu mem-build ulang. Response `201` berisi `DeploymentResource`
dengan `status` `queued`. Klien yang menunggu hasilnya membaca
`GET .../deployments/{deployment}` sampai `status` `succeeded`, `failed`, atau
`cancelled`; saat `failed`, `failure` menjelaskan sebabnya. Deployment dari token
tercatat dengan `triggered_by.kind` `user` atas nama pemilik token. Aturan lain
(commit tertentu, pemakaian ulang image, inspeksi) sama dengan Console: lihat
[API Conventions](API_CONVENTIONS.md#deploy-commit-tertentu).

Rollback tanpa body. Deployment tujuan harus bisa dijadikan tujuan
(`rollback_target` tidak `null` di daftar deployment); selain itu
`409 DEPLOYMENT_NOT_ROLLBACK_TARGET` dengan `reason`. Rollback menjeda
auto-deploy bila menyala. Lihat
[Rollback dan jeda auto-deploy](API_CONVENTIONS.md#rollback-dan-jeda-auto-deploy).

### Variabel

Nilai variabel secret tidak pernah dikirim lewat jalur ini, juga untuk pemilik
project: key `value` tidak ada di object-nya. Variabel non-secret membawa
`value`. Nama variabel cocok dengan `^[A-Z_][A-Z0-9_]*$`, paling panjang 128.

`POST` dan `PATCH` membawa `redeploy_required`: `true` bila ada yang ditulis atau
berubah sejak deployment yang berjalan dibuat, jadi perlu deploy ulang. Untuk
token, setiap `value` yang ditulis lewat token dihitung sebagai perubahan, juga
bila nilainya sama dengan yang sedang berjalan. Kalau tidak, jawaban `false` akan
membenarkan tebakan atas nilai secret. Aturan yang sama berlaku untuk
`redeploy_required` dan `pending_changes.variables.changed` di
`GET /projects/{project}`, dan untuk build: deployment setelah token menulis
variabel yang dibaca saat build selalu mem-build, tidak memakai ulang image. Sejak
token pernah menulis sebuah variabel, tulisan Console atas variabel itu dihitung
dengan cara yang sama.
Akibatnya, CI yang menulis ulang variabel yang sama di setiap deploy selalu
melihat `redeploy_required` `true`; tulis variabel hanya bila memang berubah.

Token tidak bisa menambah, mengubah, atau menghapus variabel yang menentukan apa
yang dijalankan atau dimuat build dan container, misalnya
`RAILPACK_*`, `LD_*`, `ENV`, `BASH_ENV`, `PATH`, `NODE_OPTIONS`, `NPM_CONFIG_*`,
`PYTHONPATH`, `RUBYOPT`, `JAVA_TOOL_OPTIONS`, dan `PHP_INI_SCAN_DIR`. Jawabannya
`422 TOKEN_VARIABLE_RESERVED`: bentuknya error validasi biasa (`errors.key`) ditambah
`code` dan nama itu di `key`. Variabelnya tetap bisa diatur di Console. Daftar lengkapnya `TokenReservedVariable::PATTERNS` di kode API
dan bisa bertambah, jadi klien tidak menyalinnya: cukup tampilkan `message`.

<!-- contract: POST /projects/{project}/environment-variables 422 -->
```json
{
  "message": "Variabel RAILPACK_START_CMD menentukan apa yang dijalankan aplikasi, jadi tidak bisa diubah lewat token. Ubah di Console.",
  "code": "TOKEN_VARIABLE_RESERVED",
  "key": "RAILPACK_START_CMD",
  "errors": {
    "key": ["Variabel RAILPACK_START_CMD menentukan apa yang dijalankan aplikasi, jadi tidak bisa diubah lewat token. Ubah di Console."]
  }
}
```

`PATCH` yang mengubah `is_secret` dari `true` ke `false` wajib membawa `value`
baru di request yang sama; tanpa itu `422` pada `is_secret`, supaya token tidak
bisa membuka nilai secret yang tersimpan.

Spasi dan baris baru di ujung `value` dibuang saat disimpan, dan `value` kosong
dijawab `422`. Klien yang mengirim isi file, misalnya kunci PEM, perlu tahu
bahwa baris baru di akhir file hilang.

<!-- contract: GET /projects/{project}/environment-variables 200 -->
```json
{
  "data": [
    { "id": 31, "key": "DATABASE_PASSWORD", "is_secret": true, "created_at": "2026-12-22T03:00:00+00:00" },
    { "id": 30, "key": "APP_NAME", "is_secret": false, "value": "Toko Kopi", "created_at": "2026-12-21T09:15:00+00:00" }
  ]
}
```

## Audit

Setiap perubahan yang berhasil (`2xx` selain `GET`) lewat token mencatat satu
audit event `api_token.used` dengan ID token, nama route, ID project, ID
deployment (yang dikenai, atau yang dibuat oleh deploy dan rollback), dan nama
variabel. Alamat IP dan user agent tidak dicatat di audit; hanya nilai terakhir
yang disimpan di token sendiri dan terlihat pemiliknya di Console. Pembacaan
tidak dicatat. `DELETE /token` mencatat `api_token.revoked` dengan alasan `self`
sebagai gantinya. Lihat [Authentication](AUTHENTICATION.md#token-api).

## Perubahan kontrak

- Mengubah route, Form Request, atau Resource yang dipakai jalur ini mengubah
  snapshot. Jalankan `composer docs:export:token`, yang menulis ulang
  `docs/openapi/token-v1.json` dan tabel di bawah. Test gagal selama snapshot
  atau tabel tertinggal.
- Job CI `token-api-contract` membandingkan snapshot pull request dengan snapshot
  branch tujuan memakai `oasdiff breaking` dan gagal pada perubahan yang memutus
  klien: route atau field response dihapus, field menjadi wajib, nilai input
  dipersempit. Penambahan lolos. Perubahan yang memutus klien masuk ke
  `/api/token/v2`, bukan `v1`.
- Karena Resource dipakai bersama Console, menghapus field Console yang juga
  muncul di sini adalah perubahan yang memutus klien token.

## Tipe

Dibuat dari snapshot oleh `php artisan docs:token-api-tables` (bagian dari
`composer docs:export:token`); jangan diedit manual. Cara membacanya:

- **Endpoint**: untuk tiap operasi, scope-nya, parameter (path, query, header)
  dengan batasnya, body request, dan setiap status dengan bentuk body serta
  nilai `code` yang diketahui. `?` setelah nama field berarti key itu boleh tidak
  ada.
- **Objek**: satu tabel per schema. Field bertingkat ditulis dengan titik
  (`workspace.id`); elemen array dengan `[]` (`databases[].id`).
- **Enum**: semua nilai tiap enum.
- Teks "Arti" diambil dari dokumentasi kode, dalam bahasa Inggris.

<!-- token-api-tables:start (generated by `php artisan docs:token-api-tables`; do not edit by hand) -->

#### Endpoint

##### `GET /projects`

List the projects of the token's workspace. Scope: `projects:read`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `page` | query | integer, ≥ 1 | tidak | Defaults to 1. |
| `per_page` | query | integer, 1 sampai 50 | tidak | Defaults to 20. |
| `slug` | query | string, panjang ≤ 80 | tidak | Only the project with this slug, if it is in the token's workspace: a list of one, or empty. |

| Status | Body | `code` |
| --- | --- | --- |
| 200 | object {`data`: array of `GetCollectionProjectResource`, `links`: object, `meta`: object} | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `TOKEN_SCOPE_MISSING` |
| 422 | object {`message`: string, `errors`: object} | - |
| 429 | object {`message`: string} | - |

##### `GET /projects/{project}`

Show one project. Scope: `projects:read`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `project` | path | string (uuid) | ya | The project ID |

| Status | Body | `code` |
| --- | --- | --- |
| 200 | object {`data`: `ProjectResource`} | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `TOKEN_SCOPE_MISSING` |
| 404 | object {`message`: string} | - |
| 429 | object {`message`: string} | - |

##### `GET /projects/{project}/deployments`

List the project's deployments. Scope: `projects:read`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `project` | path | string (uuid) | ya | The project ID |
| `page` | query | integer, ≥ 1 | tidak | Defaults to 1. |
| `per_page` | query | integer, 1 sampai 6 | tidak | Defaults to 6. |
| `search` | query | string, panjang ≤ 255 | tidak | A deployment number (`sequence`): only that deployment, or an empty list. |
| `filter` | query | string (`7_days`, `30_days`, `all`) | tidak | Only deployments created in the last 7 or 30 days; `all` (the default) keeps every one. |

| Status | Body | `code` |
| --- | --- | --- |
| 200 | object {`data`: array of `DeploymentResource`, `links`: object, `meta`: object} | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `TOKEN_SCOPE_MISSING` |
| 404 | object {`message`: string} | - |
| 422 | object {`message`: string, `errors`: object} | - |
| 429 | object {`message`: string} | - |

##### `POST /projects/{project}/deployments`

Deploy the project. Scope: `deploy`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `project` | path | string (uuid) | ya | The project ID |
| `Idempotency-Key` | header | string | tidak | Unique key used to safely retry a deployment request. |

Body JSON: `StoreDeploymentRequest`.

| Status | Body | `code` |
| --- | --- | --- |
| 201 | object {`data`: `DeploymentResource`} | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`, `LEGAL_ACCEPTANCE_REQUIRED`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `LEGAL_ACCEPTANCE_REQUIRED`, `TOKEN_SCOPE_MISSING` |
| 404 | object {`message`: string} | - |
| 409 | salah satu dari 8 bentuk; bedakan dengan `code` | `BUCKET_ENDPOINT_UNAVAILABLE`, `BUCKET_KEY_ROTATING`, `BUCKET_NOT_READY`, `DATABASE_ENDPOINT_UNAVAILABLE`, `DATABASE_NOT_READY`, `VALKEY_NODE_MISMATCH`, `VALKEY_NOT_READY`, `VALKEY_PASSWORD_ROTATING` |
| 422 | salah satu dari 3 bentuk; bedakan dengan `code` | `BUILD_RATE_LIMIT_EXCEEDED`, `CLASSROOM_CONTAINER_LIMIT` |
| 429 | object {`message`: string} | - |
| 503 | object {`message`: string, `code`: string (`GITHUB_UNAVAILABLE`, `GITHUB_RATE_LIMITED`), `retry_after`?: integer} | `GITHUB_RATE_LIMITED`, `GITHUB_UNAVAILABLE` |

##### `GET /projects/{project}/deployments/{deployment}`

Show one deployment of the project. Scope: `projects:read`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `project` | path | string (uuid) | ya | The project ID |
| `deployment` | path | string (uuid) | ya | The deployment ID |

| Status | Body | `code` |
| --- | --- | --- |
| 200 | object {`data`: `DeploymentResource`} | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `TOKEN_SCOPE_MISSING` |
| 404 | object {`message`: string} | - |
| 429 | object {`message`: string} | - |

##### `POST /projects/{project}/deployments/{deployment}/cancel`

Cancel a deployment. Scope: `deploy`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `project` | path | string (uuid) | ya | The project ID |
| `deployment` | path | string (uuid) | ya | The deployment ID |

| Status | Body | `code` |
| --- | --- | --- |
| 200 | object {`data`: `DeploymentResource`} | - |
| 202 | object {`data`: `DeploymentResource`} | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `TOKEN_SCOPE_MISSING` |
| 404 | object {`message`: string} | - |
| 429 | object {`message`: string} | - |

##### `GET /projects/{project}/deployments/{deployment}/events`

List the events of a deployment. Scope: `projects:read`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `project` | path | string (uuid) | ya | The project ID |
| `deployment` | path | string (uuid) | ya | The deployment ID |
| `cursor` | query | string | tidak | `meta.next_cursor` of the previous page. |
| `per_page` | query | integer, 1 sampai 10 | tidak | Defaults to 6. |

| Status | Body | `code` |
| --- | --- | --- |
| 200 | object {`data`: array of `DeploymentEventResource`, `links`: object, `meta`: object} | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `TOKEN_SCOPE_MISSING` |
| 404 | object {`message`: string} | - |
| 422 | object {`message`: string, `errors`: object} | - |
| 429 | object {`message`: string} | - |

##### `GET /projects/{project}/deployments/{deployment}/logs`

List deployment logs. Scope: `logs:read`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `project` | path | string (uuid) | ya | The project ID |
| `deployment` | path | string (uuid) | ya | The deployment ID |
| `cursor` | query | string | tidak | `meta.next_cursor` of the previous page, sent with the same `order`. |
| `per_page` | query | integer, 1 sampai 200 | tidak | Defaults to 6. |
| `order` | query | string (`asc`, `desc`) | tidak | `asc` (the default) starts from the oldest line; `desc` from the newest, and `next_cursor` then walks back. |
| `process` | query | string, panjang ≤ 30, pola `^[a-z][a-z0-9-]*$` | tidak | Only lines of one process (ADR-022): a worker name, `job` for scheduled runs, or `web` for the deployment's own lines (build, release command, and web), which carry no process. All lines when absent. |
| `source` | query | `DeploymentLogSource` | tidak | `build` sends the build log alone, without what the app and its scheduled runs printed. All lines when absent. |

| Status | Body | `code` |
| --- | --- | --- |
| 200 | object {`data`: array of `DeploymentLogResource`, `links`: object, `meta`: object} | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `TOKEN_SCOPE_MISSING` |
| 404 | object {`message`: string} | - |
| 422 | object {`message`: string, `errors`: object} | - |
| 429 | object {`message`: string} | - |

##### `POST /projects/{project}/deployments/{deployment}/rollback`

Roll back to a deployment. Scope: `deploy`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `project` | path | string (uuid) | ya | The project ID |
| `deployment` | path | string (uuid) | ya | The deployment ID |
| `Idempotency-Key` | header | string | tidak | Unique key used to safely retry a rollback request. |

| Status | Body | `code` |
| --- | --- | --- |
| 201 | object {`data`: `DeploymentResource`} | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`, `LEGAL_ACCEPTANCE_REQUIRED`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `LEGAL_ACCEPTANCE_REQUIRED`, `TOKEN_SCOPE_MISSING` |
| 404 | object {`message`: string} | - |
| 409 | salah satu dari 9 bentuk; bedakan dengan `code` | `BUCKET_ENDPOINT_UNAVAILABLE`, `BUCKET_KEY_ROTATING`, `BUCKET_NOT_READY`, `DATABASE_ENDPOINT_UNAVAILABLE`, `DATABASE_NOT_READY`, `DEPLOYMENT_NOT_ROLLBACK_TARGET`, `VALKEY_NODE_MISMATCH`, `VALKEY_NOT_READY`, `VALKEY_PASSWORD_ROTATING` |
| 422 | salah satu dari 3 bentuk; bedakan dengan `code` | `BUILD_RATE_LIMIT_EXCEEDED`, `CLASSROOM_CONTAINER_LIMIT` |
| 429 | object {`message`: string} | - |
| 503 | object {`message`: string, `code`: string (`GITHUB_UNAVAILABLE`, `GITHUB_RATE_LIMITED`), `retry_after`?: integer} | `GITHUB_RATE_LIMITED`, `GITHUB_UNAVAILABLE` |

##### `GET /projects/{project}/environment-variables`

List the project's variables. Scope: `variables:read`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `project` | path | string (uuid) | ya | The project ID |

| Status | Body | `code` |
| --- | --- | --- |
| 200 | object {`data`: array of `EnvironmentVariableResource`} | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `TOKEN_SCOPE_MISSING` |
| 404 | object {`message`: string} | - |
| 429 | object {`message`: string} | - |

##### `POST /projects/{project}/environment-variables`

Add a variable to the project. Scope: `variables:write`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `project` | path | string (uuid) | ya | The project ID |

Body JSON: `EnvironmentVariableRequest`.

| Status | Body | `code` |
| --- | --- | --- |
| 201 | object {`data`: `EnvironmentVariableResource`} | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `TOKEN_SCOPE_MISSING` |
| 404 | object {`message`: string} | - |
| 422 | object {`message`: string, `errors`: object, `code`?: string (`TOKEN_VARIABLE_RESERVED`), `key`?: string} | `TOKEN_VARIABLE_RESERVED` |
| 429 | object {`message`: string} | - |

##### `PATCH /projects/{project}/environment-variables/{environmentVariable}`

Update a value or its secret flag. The running deployment keeps the old value until the next deployment: see `redeploy_required`. A personal access token that sets `is_secret` to false on a secret must send a new `value` with it, else 422 on `is_secret`, and gets 422 `TOKEN_VARIABLE_RESERVED` for a name that decides what the build or the container runs. Scope: `variables:write`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `project` | path | string (uuid) | ya | The project ID |
| `environmentVariable` | path | integer | ya | The environment variable ID |

Body JSON: `UpdateEnvironmentVariableRequest`.

| Status | Body | `code` |
| --- | --- | --- |
| 200 | object {`data`: `EnvironmentVariableResource`} | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `TOKEN_SCOPE_MISSING` |
| 404 | object {`message`: string} | - |
| 422 | object {`message`: string, `errors`: object, `code`?: string (`TOKEN_VARIABLE_RESERVED`), `key`?: string} | `TOKEN_VARIABLE_RESERVED` |
| 429 | object {`message`: string} | - |

##### `DELETE /projects/{project}/environment-variables/{environmentVariable}`

Delete a variable of the project. Scope: `variables:write`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `project` | path | string (uuid) | ya | The project ID |
| `environmentVariable` | path | integer | ya | The environment variable ID |

| Status | Body | `code` |
| --- | --- | --- |
| 204 | kosong | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `TOKEN_SCOPE_MISSING` |
| 404 | object {`message`: string} | - |
| 422 | object {`message`: string, `errors`: object, `code`: string (`TOKEN_VARIABLE_RESERVED`), `key`: string} | `TOKEN_VARIABLE_RESERVED` |
| 429 | object {`message`: string} | - |

##### `GET /projects/{project}/runtime-logs`

Search what a project's running containers printed. Scope: `logs:read`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `project` | path | string (uuid) | ya | The project ID |
| `q` | query | string atau null, panjang ≤ 200 | tidak | Case-insensitive substring of the line; `%`, `_`, and `\` are taken literally. Absent or empty means every line, newest first. |
| `since` | query | string (date-time) | tidak | ISO 8601 date-time. Defaults to 24 hours before `until`, and is moved up to the oldest line kept; the effective value comes back in `meta.window.since`. |
| `until` | query | string (date-time) | tidak | ISO 8601 date-time, after `since`. Defaults to now. The window may be at most 7 days. |
| `process` | query | string, panjang ≤ 30, pola `^[a-z][a-z0-9-]*$` | tidak | `web` for the deployment's own lines, or a worker name. |
| `stream` | query | `LogStream` | tidak |  |
| `deployment_id` | query | string (uuid) | tidak | Only lines of this deployment; one of another project gives an empty list. |
| `include_probes` | query | boolean | tidak | Defaults to false: lines containing `sakala-uptime` (the uptime probe's requests) are left out. |
| `per_page` | query | integer, 1 sampai 200 | tidak | Defaults to 100. |
| `cursor` | query | string | tidak | `meta.next_cursor` of the previous page, with the same filters. |

| Status | Body | `code` |
| --- | --- | --- |
| 200 | `RuntimeLogSearchResource` | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `TOKEN_SCOPE_MISSING` |
| 404 | object {`message`: string} | - |
| 422 | object {`message`: string, `code`: string (`LOG_SEARCH_TOO_BROAD`), `suggested_window_hours`: integer} atau object {`message`: string, `errors`: object} | `LOG_SEARCH_TOO_BROAD` |
| 429 | object {`message`: string} | - |

##### `GET /projects/{project}/uptime`

Whether a project's app answers its uptime checks. Scope: `projects:read`.

| Parameter | Di | Tipe | Wajib | Arti |
| --- | --- | --- | --- | --- |
| `project` | path | string (uuid) | ya | The project ID |

| Status | Body | `code` |
| --- | --- | --- |
| 200 | object {`data`: `ProjectUptimeResource`} | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 403 | object {`message`: string, `code`?: string (`TOKEN_SCOPE_MISSING`), `required_scopes`?: array of string (`projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`)} | `TOKEN_SCOPE_MISSING` |
| 404 | object {`message`: string} | - |
| 429 | object {`message`: string} | - |

##### `GET /token`

Show the token the request is made with. Scope: tidak ada.

| Status | Body | `code` |
| --- | --- | --- |
| 200 | object {`data`: `CurrentApiTokenResource`} | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 429 | object {`message`: string} | - |

##### `DELETE /token`

Revoke the token the request is made with. Scope: tidak ada.

| Status | Body | `code` |
| --- | --- | --- |
| 204 | kosong | - |
| 401 | object {`message`: string, `code`: string (`TOKEN_INVALID`)} | `TOKEN_INVALID` |
| 404 | object {`message`: string} | - |
| 429 | object {`message`: string} | - |

#### Objek

##### `CurrentApiTokenResource`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `id` | integer | tidak | ya | The token's ID, as listed in the Console. |
| `name` | string | tidak | ya | The name its owner gave it in the Console. |
| `scopes` | array of `ApiTokenScope` | tidak | ya |  |
| `inactive_scopes` | array of `ApiTokenScope` | tidak | ya | Scopes the owner's current role no longer allows, for example `deploy` after a demotion to viewer: requests that need them are refused with 403. Empty when every scope still works. |
| `workspace` | object | tidak | ya | The only workspace the token reaches, and the owner's current role there. |
| `workspace.id` | string | tidak | ya |  |
| `workspace.name` | string | tidak | ya |  |
| `workspace.slug` | string | tidak | ya |  |
| `workspace.role` | `WorkspaceRole` | tidak | ya |  |
| `user` | object | tidak | ya | The account the token belongs to. |
| `user.id` | integer | tidak | ya |  |
| `user.username` | string | tidak | ya |  |
| `user.name` | string | tidak | ya |  |
| `expires_at` | string | tidak | ya | When the token stops working (ISO 8601, UTC). |
| `created_at` | string | tidak | ya | When the token was created, or last regenerated (ISO 8601, UTC). |

##### `DeploymentEventResource`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `sequence` | integer | tidak | ya |  |
| `level` | string (`info`, `warning`, `error`) | tidak | ya |  |
| `type` | string | ya | ya |  |
| `message` | string | tidak | ya |  |
| `metadata` | object | ya | ya |  |
| `occurred_at` | string | tidak | ya |  |

##### `DeploymentLogResource`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `sequence` | integer | tidak | ya |  |
| `stream` | `LogStream` | tidak | ya |  |
| `process` | string | ya | ya | The worker process or `job` the line came from (ADR-022); `null` for the deployment's own lines: build, release command, and web. |
| `message` | string | tidak | ya |  |
| `recorded_at` | string | tidak | ya |  |

##### `DeploymentResource`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `id` | string | tidak | ya |  |
| `project_id` | string | tidak | ya |  |
| `sequence` | integer | tidak | ya |  |
| `branch` | string | tidak | ya |  |
| `status` | string (`queued`, `cloning`, `analyzing`, `building`, `deploying`, `routing`, `health_checking`, `succeeded`, `failed`, `cancelled`) | tidak | ya |  |
| `trigger` | string (`manual`, `redeploy`, `webhook`, `system`, `database_password_rotated`, `database_ready`, `bucket_key_rotated`, `valkey_password_rotated`, `rollback`) | tidak | ya |  |
| `triggered_by` | object | tidak | ya | Who asked for the deployment. `user`: the member (`name` is their current name; both null once the account is deleted). `github_push`: the pusher's GitHub name (`name` null for older deployments, `user_id` always null). `system`: Sakala itself, both null. |
| `triggered_by.kind` | `DeploymentActorKind` | tidak | ya |  |
| `triggered_by.name` | string | ya | ya |  |
| `triggered_by.user_id` | integer | ya | ya |  |
| `rollback` | object | ya | ya | Only for `trigger = rollback`: the deployment it went back to. Both values null once that one is deleted. |
| `rollback.target_deployment_id` | string | ya | ya |  |
| `rollback.target_sequence` | integer | ya | ya |  |
| `rollback_target` | object | ya | ya | Non-null when the project can be rolled back to this deployment now: it succeeded, is not the active one, has a commit, ran the project's current branch, and the project is not suspended. `image_expected` is true when the node is expected to still hold its image, so the rollback builds nothing. |
| `rollback_target.image_expected` | boolean | tidak | ya |  |
| `commit_sha` | string | ya | ya |  |
| `commit_message` | string | ya | ya |  |
| `image_reference` | string | ya | ya |  |
| `build` | object | tidak | ya |  |
| `build.mode` | `DeploymentBuildMode` | tidak | ya |  |
| `build.image_source_deployment_id` | string | ya | ya |  |
| `build.image_source_sequence` | integer | ya | ya |  |
| `build.fallback_reason` | `DeploymentBuildFallbackReason` | ya | ya |  |
| `requested_resources` | object | ya | ya |  |
| `requested_resources.memory_mb` | integer | ya | ya |  |
| `requested_resources.cpu_millis` | integer | ya | ya |  |
| `requested_resources.pids_limit` | integer | ya | ya |  |
| `effective_resources` | object | ya | ya |  |
| `effective_resources.resources` | object | tidak | ya |  |
| `effective_resources.resources.memory_mb` | integer | tidak | ya |  |
| `effective_resources.resources.cpu_millis` | integer | tidak | ya |  |
| `effective_resources.resources.pids_limit` | integer | tidak | ya |  |
| `effective_resources.timeouts` | object | tidak | ya |  |
| `effective_resources.timeouts.build_timeout_seconds` | integer | tidak | ya |  |
| `effective_resources.timeouts.start_timeout_seconds` | integer | tidak | ya |  |
| `effective_resources.timeouts.command_timeout_seconds` | integer | tidak | ya |  |
| `effective_resources.log_bounds` | object | tidak | ya |  |
| `effective_resources.log_bounds.max_line_length` | integer | tidak | ya |  |
| `effective_resources.log_bounds.max_batch_lines` | integer | tidak | ya |  |
| `effective_resources.log_bounds.max_total_bytes` | integer | tidak | ya |  |
| `applied_resources` | object | ya | ya |  |
| `applied_resources.memory_mb` | integer | ya | ya |  |
| `applied_resources.cpu_millis` | integer | ya | ya |  |
| `applied_resources.pids_limit` | integer | ya | ya |  |
| `finalization_deferred` | boolean | tidak | ya |  |
| `finalization_deferred_reason` | string (`grace_elapsed`, `runtime_error`) | ya | ya |  |
| `agent_node_id` | string | ya | ya |  |
| `is_active` | boolean | tidak | ya |  |
| `cancel_requested_at` | string | ya | ya |  |
| `queue_state` | string (`assigned`, `waiting_for_node`, `waiting_for_inspection`) | ya | ya |  |
| `queue_position` | integer | ya | ya | Estimated place in the build queue of the node the deployment is pinned to, only while `queue_state` is `assigned`: 1 when no build of that node is ahead of it, 2 when one is (the one building counts), and so on. Counts deployments of every account on that node that were created earlier, build an image, and have not finished building. An estimate: the node may run more than one build at a time, and a deployment ahead may reuse an image or be cancelled. Null otherwise. |
| `started_at` | string | ya | ya |  |
| `finished_at` | string | ya | ya |  |
| `cancelled_at` | string | ya | ya |  |
| `failure_code` | string | ya | ya |  |
| `failure_summary` | string | ya | ya |  |
| `failure` | object | ya | ya |  |
| `failure.code` | string | tidak | ya |  |
| `failure.category` | string | tidak | ya |  |
| `failure.summary` | string | tidak | ya |  |
| `failure.recovery_hint` | string | tidak | ya |  |
| `failure.user_fixable` | boolean | tidak | ya |  |
| `failure.detail` | string | ya | ya |  |
| `failure.stage` | string (`queued`, `cloning`, `analyzing`, `building`, `deploying`, `routing`, `health_checking`) | ya | ya |  |
| `created_at` | string | ya | ya |  |
| `updated_at` | string | ya | ya |  |

##### `EnvironmentVariableRequest`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `key` | string, panjang ≤ 128, pola `^[A-Z_][A-Z0-9_]*$` | tidak | ya |  |
| `value` | string | tidak | ya |  |
| `is_secret` | boolean | tidak | tidak | Secret unless the client says otherwise, so a forgotten flag never makes a value readable. |

##### `EnvironmentVariableResource`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `id` | integer | tidak | ya |  |
| `key` | string | tidak | ya |  |
| `is_secret` | boolean | tidak | ya |  |
| `value` | string | tidak | tidak |  |
| `created_at` | string | tidak | ya |  |
| `redeploy_required` | boolean | tidak | tidak |  |

##### `GetCollectionProjectResource`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `id` | string | tidak | ya |  |
| `name` | string | tidak | ya |  |
| `slug` | string | tidak | ya | Unique across Sakala. The CLI shows it, and the token API's `slug` filter takes it. |
| `repository_full_name` | string | ya | ya |  |
| `repository_source` | string (`public_url`, `github_installation`) | tidak | ya |  |
| `github_installation_id` | string | ya | ya |  |
| `github_repository_id` | integer | ya | ya |  |
| `branch` | string | tidak | ya |  |
| `thumbnail_url` | string | ya | ya |  |
| `public_url` | string | tidak | ya |  |
| `runtime_status` | `RuntimeStatus` | tidak | ya |  |
| `suspension` | object | ya | ya | Null unless the project is suspended. `reason` is what the admin wrote, as plain text; both values are null for a suspended project without a suspend record. |
| `suspension.reason` | string | ya | ya |  |
| `suspension.suspended_at` | string | ya | ya |  |
| `latest_deployment` | `LatestDeploymentResource` | ya | ya |  |
| `stack` | object | ya | ya |  |
| `stack.builder` | string (`dockerfile`, `railpack`) | tidak | ya |  |
| `stack.provider` | string | ya | ya |  |
| `stack.framework` | string | ya | ya |  |
| `stack.package_manager` | string | ya | ya |  |
| `stack.monorepo` | object | ya | ya |  |
| `stack.monorepo.manager` | string (`npm`, `pnpm`, `yarn`, `bun`) | tidak | ya |  |
| `stack.monorepo.root_directory` | string | tidak | ya |  |
| `stack.monorepo.package_directory` | string | tidak | ya |  |
| `stack.monorepo.package_name` | string | ya | ya |  |
| `stack.monorepo.build_command` | string | ya | ya |  |
| `stack.monorepo.start_command` | string | ya | ya |  |
| `stack.monorepo.static_output_directory` | string | ya | ya |  |
| `last_deployed_at` | string | ya | ya |  |
| `databases` | array of object | tidak | ya | The managed database attached to the project, as a list of at most one: a project uses one database at a time. Only `id`, `name`, and `status`; the project detail has the connection variables. |
| `databases[].id` | string | tidak | ya |  |
| `databases[].name` | string | tidak | ya |  |
| `databases[].status` | `DatabaseStatus` | tidak | ya |  |
| `buckets` | array of object | tidak | ya | The managed bucket attached to the project, as a list of at most one: a project uses one bucket at a time. Only `id`, `name`, and `status`; the project detail has the connection variables. |
| `buckets[].id` | string | tidak | ya |  |
| `buckets[].name` | string | tidak | ya |  |
| `buckets[].status` | `BucketStatus` | tidak | ya |  |
| `valkeys` | array of object | tidak | tidak | The managed Valkey store attached to the project, as a list of at most one (ADR-023). Only `id`, `name`, and `status`. Absent while `SAKALA_VALKEY_ENABLED` is off (`valkeys.enabled` in `GET app/pilot-limits`). |
| `valkeys[].id` | string | tidak | ya |  |
| `valkeys[].name` | string | tidak | ya |  |
| `valkeys[].status` | string | tidak | ya |  |
| `workspace` | object | ya | ya | The workspace that owns the project. Null only for a project that is being purged. |
| `workspace.id` | string | tidak | ya |  |
| `workspace.name` | string | tidak | ya |  |
| `workspace.slug` | string | tidak | ya |  |
| `workspace.type` | string (`personal`, `team`, `class_seat`) | tidak | ya |  |
| `created_at` | string | tidak | ya |  |

##### `LatestDeploymentResource`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `id` | string | tidak | ya |  |
| `sequence` | integer | tidak | ya |  |
| `status` | string (`queued`, `cloning`, `analyzing`, `building`, `deploying`, `routing`, `health_checking`, `succeeded`, `failed`, `cancelled`) | tidak | ya |  |
| `branch` | string | tidak | ya |  |
| `commit_sha` | string | ya | ya |  |
| `commit_message` | string | ya | ya | First line of the commit message, as plain text: its author controls it. |
| `created_at` | string | ya | ya |  |
| `finished_at` | string | ya | ya |  |

##### `ProjectResource`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `id` | string | tidak | ya |  |
| `name` | string | tidak | ya |  |
| `slug` | string | tidak | ya |  |
| `repository_provider` | string | tidak | ya |  |
| `thumbnail_url` | string | ya | ya |  |
| `repository_url` | string | tidak | ya |  |
| `repository_full_name` | string | ya | ya |  |
| `repository_source` | string (`public_url`, `github_installation`) | tidak | ya |  |
| `github_installation_id` | string | ya | ya |  |
| `github_repository_id` | integer | ya | ya |  |
| `branch` | string | tidak | ya |  |
| `default_domain` | string | tidak | ya |  |
| `public_url` | string | tidak | ya |  |
| `status` | `ProjectStatus` | tidak | ya |  |
| `runtime_status` | `RuntimeStatus` | tidak | ya |  |
| `suspension` | object | ya | ya | Null unless the project is suspended. `reason` is what the admin wrote, as plain text; both values are null for a suspended project without a suspend record. |
| `suspension.reason` | string | ya | ya |  |
| `suspension.suspended_at` | string | ya | ya |  |
| `detected_port` | integer | ya | ya |  |
| `configured_port` | integer | ya | ya |  |
| `effective_port` | integer | tidak | ya |  |
| `serving_port` | integer | ya | ya |  |
| `replicas` | integer | tidak | ya | Containers the next deployment runs behind the node's router. Changing it applies from the next deployment. |
| `max_replicas` | integer | tidak | ya | Most replicas a project of this workspace may run, from its limit profile; 1 without one. |
| `serving_replicas` | integer | ya | ya | Replicas the serving deployment runs, which can differ from `replicas` until the next deployment. Null when nothing serves, like `serving_port`. |
| `replicas_ready` | integer | ya | ya | Replicas of the serving deployment that pass the router's health check, from the node's heartbeat. Null when nothing serves or the node has not reported yet. |
| `serving_mode` | string (`container`, `files`) | ya | ya | How the node serves the active deployment: `files` when its router serves the static site without a container, so the project never sleeps, counts no container, and has nothing to wake, restart, or run a job in (no runtime logs, metrics, or uptime checks in v1); `container` otherwise. Null without an active deployment. |
| `region` | string | ya | ya | Region the project runs in, one of `GET app/regions`; `null` follows the workspace's default region, or any region without one. Placement reads it only while the project has no workload on a node. |
| `build_command` | string | ya | ya |  |
| `start_command` | string | ya | ya |  |
| `release_command` | string | ya | ya | Run once per deployment before the new version takes traffic, for example database migrations. |
| `root_directory` | string | ya | ya |  |
| `auto_deploy` | boolean | tidak | ya | True when a push to the branch deploys now. False while paused after a rollback (see `auto_deploy_pause`). |
| `auto_deploy_pause` | object | ya | ya | Non-null only while auto-deploy is paused after a rollback. `deployment_id` and `deployment_sequence` name the rollback that paused it (null once deleted); `held_push_count` is how many pushes were recorded with reason `auto_deploy_paused` since `paused_at`. `PATCH` with `auto_deploy` (true or false) clears it. |
| `auto_deploy_pause.paused_at` | string | tidak | ya |  |
| `auto_deploy_pause.reason` | `AutoDeployPauseReason` | tidak | ya |  |
| `auto_deploy_pause.deployment_id` | string | ya | ya |  |
| `auto_deploy_pause.deployment_sequence` | integer | ya | ya |  |
| `auto_deploy_pause.held_push_count` | integer | tidak | ya |  |
| `waiting_push` | object | ya | ya | The latest push, while it waits for a limit that passes by itself; null when none waits. It deploys on its own once there is room, longest waiting project first, and is let go at `expires_at`. `waiting_for` is `active_deployment_limit` (deployments at the same time) or `build_rate_limit` (builds per hour). `waiting_since` is when the project began to wait, also when a newer push took the place of an older one. See docs/API_CONVENTIONS.md#push-yang-menunggu-giliran. |
| `waiting_push.delivery_id` | string | tidak | ya |  |
| `waiting_push.commit_sha` | string | tidak | ya |  |
| `waiting_push.commit_message` | string | ya | ya |  |
| `waiting_push.branch` | string | tidak | ya |  |
| `waiting_push.pushed_by` | string | ya | ya |  |
| `waiting_push.waiting_for` | `WaitingPushReason` | tidak | ya |  |
| `waiting_push.waiting_since` | string | tidak | ya |  |
| `waiting_push.expires_at` | string | tidak | ya |  |
| `restart` | object | ya | ya | Non-null while a restart a member asked for is queued or running on the node; null once it succeeded, failed, or expired. `requested_at` is when it was asked for. |
| `restart.requested_at` | string | tidak | ya |  |
| `restart.status` | `ProjectRestartState` | tidak | ya |  |
| `redeploy_required` | boolean | tidak | ya | True while the serving deployment was created with another deploy-relevant configuration: branch, port, build configuration, replicas, environment variables, or the attached database or bucket (attaching, detaching, and a rotated password or key). Changing a value back makes it false again, except that a personal access token always sees true once a token wrote a variable since, whatever the value. |
| `pending_changes` | object | ya | ya | What a redeploy would apply, by name and kind, never a value: the project's variables added, changed, and removed, the settings that differ, worker processes (empty lists while workers are off), and attached resources (`attached`, `detached`, `replaced`, or `updated` for a rotated password or key). Compared with the active deployment `deployment_sequence`. Null while `redeploy_required` is false, when that deployment was created before Sakala recorded what it ran with, and when no list would hold anything (a feature flag turned off since): show the plain notice then. A change set back to its old value is not listed, except that a personal access token always sees a variable a token wrote since in `changed`. See docs/API_CONVENTIONS.md#perubahan-yang-menunggu-deploy. |
| `pending_changes.deployment_id` | string | tidak | ya |  |
| `pending_changes.deployment_sequence` | integer | tidak | ya |  |
| `pending_changes.variables` | object | tidak | ya |  |
| `pending_changes.variables.added` | array of string | tidak | ya |  |
| `pending_changes.variables.changed` | array of string | tidak | ya |  |
| `pending_changes.variables.removed` | array of string | tidak | ya |  |
| `pending_changes.settings` | array of `PendingSettingChange` | tidak | ya |  |
| `pending_changes.processes` | object | tidak | ya |  |
| `pending_changes.processes.added` | array of string | tidak | ya |  |
| `pending_changes.processes.changed` | array of string | tidak | ya |  |
| `pending_changes.processes.removed` | array of string | tidak | ya |  |
| `pending_changes.resources` | array of object | tidak | ya |  |
| `pending_changes.resources[].type` | `PendingResourceType` | tidak | ya |  |
| `pending_changes.resources[].change` | `PendingResourceChange` | tidak | ya |  |
| `active_deployment_id` | string | ya | ya |  |
| `latest_deployment` | `LatestDeploymentResource` | ya | ya |  |
| `preview_status` | string | tidak | ya |  |
| `inspection` | object | ya | ya |  |
| `inspection.repository_url` | string | ya | ya |  |
| `inspection.commit_sha` | string | ya | ya |  |
| `inspection.dockerfile_found` | boolean | tidak | ya |  |
| `inspection.env_example_found` | boolean | tidak | ya |  |
| `inspection.compose_found` | boolean | tidak | ya |  |
| `inspection.manifests` | array of string | tidak | ya |  |
| `inspection.package_manager` | string | ya | ya |  |
| `inspection.inspected_at` | string | ya | ya |  |
| `inspection.env_example` | object | ya | ya |  |
| `inspection.env_example.file` | string (`.env.example`, `.env.sample`, `.env.dist`) | tidak | ya |  |
| `inspection.env_example.entries` | array of object | tidak | ya |  |
| `inspection.env_example.entries[].key` | string | tidak | ya |  |
| `inspection.env_example.entries[].example_value` | string | ya | ya |  |
| `inspection.env_example.truncated` | boolean | tidak | ya |  |
| `inspection.database_hint` | object | ya | ya |  |
| `inspection.database_hint.likely` | boolean | tidak | ya |  |
| `inspection.database_hint.engine` | string (`postgresql`, `mysql`, `sqlite`, `unknown`) | tidak | ya |  |
| `inspection.database_hint.signals` | array of object | tidak | ya |  |
| `inspection.database_hint.signals[].kind` | string | tidak | ya |  |
| `inspection.database_hint.signals[].file` | string | tidak | ya |  |
| `inspection.database_hint.signals[].name` | string | ya | ya |  |
| `inspection.database_hint.suggested_release_command` | string (`php artisan migrate --force`, `python manage.py migrate`, `npx prisma migrate deploy`, `bin/rails db:migrate`) | ya | ya |  |
| `stack` | object | ya | ya |  |
| `stack.builder` | string (`dockerfile`, `railpack`) | tidak | ya |  |
| `stack.provider` | string | ya | ya |  |
| `stack.framework` | string | ya | ya |  |
| `stack.package_manager` | string | ya | ya |  |
| `stack.monorepo` | object | ya | ya |  |
| `stack.monorepo.manager` | string (`npm`, `pnpm`, `yarn`, `bun`) | tidak | ya |  |
| `stack.monorepo.root_directory` | string | tidak | ya |  |
| `stack.monorepo.package_directory` | string | tidak | ya |  |
| `stack.monorepo.package_name` | string | ya | ya |  |
| `stack.monorepo.build_command` | string | ya | ya |  |
| `stack.monorepo.start_command` | string | ya | ya |  |
| `stack.monorepo.static_output_directory` | string | ya | ya |  |
| `inspection_error_code` | string | ya | ya |  |
| `variable_changes` | object | tidak | ya | What a change to the project's own variables does to the next deployment. `requires_build` is true when any change builds (`reason` says why); false for a plain server, where only keys starting with one of `build_time_prefixes` (case-sensitive) or equal to one of `build_time_keys` build, and the Console shows `build_time_prefix` for such a key. An attached database's connection variables never build. See docs/API_CONVENTIONS.md#variabel-yang-memengaruhi-build. |
| `variable_changes.requires_build` | boolean | tidak | ya |  |
| `variable_changes.reason` | `VariableBuildReason` | ya | ya |  |
| `variable_changes.build_time_prefixes` | array of string | tidak | ya |  |
| `variable_changes.build_time_keys` | array of string | tidak | ya |  |
| `last_deployed_at` | string | ya | ya |  |
| `databases` | array of object | tidak | ya | The managed database attached to the project, as a list of at most one: a project uses one database at a time. Its connection variables reach the next deployment; see each item's `variables`. `deploy_when_ready` is the deployment asked for when the database was created for this project, or `null`. |
| `databases[].id` | string | tidak | ya |  |
| `databases[].name` | string | tidak | ya |  |
| `databases[].status` | string | tidak | ya |  |
| `databases[].region` | string | ya | ya |  |
| `databases[].variables` | array of string | tidak | ya |  |
| `databases[].overridden_variables` | array of string | tidak | ya |  |
| `databases[].deploy_when_ready` | object | ya | ya |  |
| `databases[].deploy_when_ready.status` | string (`waiting`, `started`, `skipped`) | tidak | ya |  |
| `databases[].deploy_when_ready.requested_at` | string | tidak | ya |  |
| `databases[].deploy_when_ready.deployment_id` | string | ya | ya |  |
| `databases[].deploy_when_ready.skipped_reason` | string | ya | ya |  |
| `buckets` | array of object | tidak | ya | The managed bucket attached to the project, as a list of at most one: a project uses one bucket at a time. Its variables reach the next deployment; see each item's `variables`. |
| `buckets[].id` | string | tidak | ya |  |
| `buckets[].name` | string | tidak | ya |  |
| `buckets[].status` | string | tidak | ya |  |
| `buckets[].region` | string | ya | ya |  |
| `buckets[].variables` | array of string | tidak | ya |  |
| `buckets[].overridden_variables` | array of string | tidak | ya |  |
| `valkeys` | array of object | tidak | tidak | The managed Valkey store attached to the project, as a list of at most one (ADR-023). The next deployment joins its network and receives its variables; see each item's `variables`. Absent while `SAKALA_VALKEY_ENABLED` is off (`valkeys.enabled` in `GET app/pilot-limits`). |
| `valkeys[].id` | string | tidak | ya |  |
| `valkeys[].name` | string | tidak | ya |  |
| `valkeys[].mode` | string | tidak | ya |  |
| `valkeys[].status` | string | tidak | ya |  |
| `valkeys[].variables` | array of string | tidak | ya |  |
| `valkeys[].overridden_variables` | array of string | tidak | ya |  |
| `workspace` | object | ya | ya | The workspace that owns the project. Null only for a project that is being purged. |
| `workspace.id` | string | tidak | ya |  |
| `workspace.name` | string | tidak | ya |  |
| `workspace.slug` | string | tidak | ya |  |
| `workspace.type` | string (`personal`, `team`, `class_seat`) | tidak | ya |  |
| `created_at` | string | ya | ya |  |
| `updated_at` | string | ya | ya |  |

##### `ProjectUptimeIncidentResource`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `id` | string | tidak | ya |  |
| `deployment_id` | string | ya | ya | The active deployment when it started; null once that deployment is deleted. |
| `started_at` | string | tidak | ya | The first failed check. |
| `ended_at` | string | ya | ya | Null while the app still does not answer. |
| `reason` | `UptimeFailureReason` | tidak | ya | Why the check that opened it failed. \| \| \|---\| \| `http_5xx` <br/> The app answered with a status of 500 or more. \| \| `no_connection` <br/>  \| \| `timeout` <br/> No answer within the probe's read timeout (UptimePolicy::PROBE_TIMEOUT_SECONDS). \| \| `unresolved` <br/> The app's container was not found from the router. \| |
| `status_code` | integer | ya | ya | The status the app answered with, for `http_5xx`. |
| `ended_reason` | `UptimeIncidentEndReason` | ya | ya |  |
| `notified` | boolean | tidak | ya | Whether the down email went to at least one recipient. |

##### `ProjectUptimeResource`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `status` | `UptimeStatus` | tidak | ya | `unknown` until enough checks ran, `up`, `down`, or `not_monitored` (see `not_monitored_reason`). \| \| \|---\| \| `unknown` <br/> Checks run, but too few for a verdict yet. \| \| `up` <br/>  \| \| `down` <br/> Failed UptimePolicy::failuresBeforeAlert() checks in a row; an incident is open. \| \| `not_monitored` <br/> Not checked now: see UptimeNotMonitoredReason. \| |
| `not_monitored_reason` | `UptimeNotMonitoredReason` | ya | ya |  |
| `status_since` | string | ya | ya | When the stored status last changed; null before the first check. |
| `last_checked_at` | string | ya | ya | The last check taken into account; written at most every 5 minutes while nothing changes. |
| `consecutive_failures` | integer | tidak | ya |  |
| `last_failure` | object | ya | ya | The last failed check; null before the first one. |
| `last_failure.reason` | `UptimeFailureReason` | tidak | ya |  |
| `last_failure.status_code` | integer | ya | ya |  |
| `last_failure.checked_at` | string | ya | ya |  |
| `downtime_seconds_7d` | integer | tidak | ya | Seconds the app did not answer in the last 7 days, open incident included. |
| `incidents` | array of `ProjectUptimeIncidentResource` | tidak | ya | Incidents of the last 7 days, newest first, at most 20. |
| `policy` | object | tidak | ya | Checks in a row that make an app down, and up again. |
| `policy.failures_before_alert` | integer | tidak | ya |  |
| `policy.successes_before_recovery` | integer | tidak | ya |  |

##### `RuntimeLogLineResource`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `id` | integer | tidak | ya |  |
| `deployment_id` | string | tidak | ya |  |
| `deployment_sequence` | integer | tidak | ya | The deployment's number within the project, as in its history. |
| `sequence` | integer | tidak | ya | The line's position in its deployment's log, for `#L{sequence}` links. |
| `stream` | `LogStream` | tidak | ya |  |
| `process` | string | ya | ya | The worker the line came from; `null` for the web process. |
| `message` | string | tidak | ya |  |
| `recorded_at` | string | tidak | ya |  |

##### `RuntimeLogSearchResource`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `data` | array of `RuntimeLogLineResource` | tidak | ya |  |
| `meta` | object | tidak | ya |  |
| `meta.per_page` | integer | tidak | ya |  |
| `meta.next_cursor` | string | ya | ya | Pass as `cursor`, with the same filters, for the next (older) page; `null` on the last page. |
| `meta.window` | object | tidak | ya | The window searched, after defaults and clamping: `recorded_at >= since` and `< until`. |
| `meta.window.since` | string | tidak | ya |  |
| `meta.window.until` | string | tidak | ya |  |
| `meta.retention_days` | integer | tidak | ya | Days runtime lines are kept. |
| `meta.today` | object | tidak | ya | The project's runtime log budget for the current UTC day. |
| `meta.today.day` | string | tidak | ya | The UTC day, `YYYY-MM-DD`; it starts at 07.00 WIB. |
| `meta.today.limit_bytes` | integer | tidak | ya |  |
| `meta.today.used_bytes` | integer | tidak | ya |  |
| `meta.today.dropped_lines` | integer | tidak | ya | Lines acknowledged but not stored because the budget was reached. |

##### `StoreDeploymentRequest`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `branch` | string, panjang ≤ 255 | tidak | ya |  |
| `resources` | object | ya | tidak |  |
| `resources.memory_mb` | integer, ≥ 1 | ya | tidak |  |
| `resources.cpu_millis` | integer, ≥ 1 | ya | tidak |  |
| `resources.pids_limit` | integer, ≥ 1 | ya | tidak |  |
| `force_build` | boolean | tidak | tidak | `true` always builds a fresh image. Without it, a deployment of the live commit with no build-affecting change reuses the live image. Defaults to `false`. |
| `commit_sha` | string, pola `^[0-9a-f]{7,40}$` | ya | tidak | Deploy this commit instead of the branch head: a Git SHA, 7 to 40 hexadecimal characters, in the history of `branch`. The response's `commit_sha` is the full SHA. Omit it to deploy the branch head. |

##### `UpdateEnvironmentVariableRequest`

| Field | Tipe | Nullable | Selalu ada | Arti |
| --- | --- | --- | --- | --- |
| `value` | string | tidak | tidak |  |
| `is_secret` | boolean | tidak | tidak |  |

#### Enum

- `ApiTokenScope`: `projects:read`, `logs:read`, `deploy`, `variables:read`, `variables:write`
- `AutoDeployPauseReason`: `rollback`
- `BucketStatus`: `provisioning`, `ready`, `failed`, `deleting`, `locked`, `deleted`
- `DatabaseStatus`: `provisioning`, `ready`, `failed`, `deleting`, `deleted`, `locked`
- `DeploymentActorKind`: `user`, `github_push`, `system`
- `DeploymentBuildFallbackReason`: `image_missing`, `image_not_owned`, `image_metadata_missing`, `invalid_reference`, `image_unavailable`
- `DeploymentBuildMode`: `built`, `reused`
- `DeploymentLogSource`: `build`
- `LogStream`: `stdout`, `stderr`, `system`
- `PendingResourceChange`: `attached`, `detached`, `replaced`, `updated`
- `PendingResourceType`: `database`, `bucket`, `valkey`
- `PendingSettingChange`: `branch`, `port`, `build_command`, `start_command`, `release_command`, `root_directory`, `replicas`
- `ProjectRestartState`: `pending`, `succeeded`, `failed`
- `ProjectStatus`: `draft`, `active`, `failed`, `suspended`
- `RuntimeStatus`: `not_deployed`, `deploying`, `running`, `stopped`, `failed`, `crashed`, `sleeping`
- `ServingMode`: `container`, `files`
- `UptimeFailureReason`: `http_5xx`, `no_connection`, `timeout`, `unresolved`
- `UptimeIncidentEndReason`: `recovered`, `not_monitored`
- `UptimeNotMonitoredReason`: `sleeping`, `stopped`, `deploying`, `suspended`, `static_files`, `node_unsupported`, `no_recent_checks`
- `UptimeStatus`: `unknown`, `up`, `down`, `not_monitored`
- `VariableBuildReason`: `static_site`, `prerender_framework`, `unknown_stack`, `build_time_prefix`
- `WaitingPushReason`: `active_deployment_limit`, `build_rate_limit`
- `WorkspaceRole`: `owner`, `member`, `viewer`

<!-- token-api-tables:end -->
