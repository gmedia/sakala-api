# Kesehatan Platform

`php artisan platform:health` memeriksa bagian platform yang hanya diketahui API: node runtime, Sakala Edge, queue, scheduler, metering pemakaian, dan server realtime (Reverb). Perintah ini tidak mengubah state platform dan tidak mengirim notifikasi. Script timer di host (`platform-alerts.sh` di `sakala-deployment`) yang menjalankannya lalu memutuskan kapan mengirim alert; unit systemd, backup, disk, dan sertifikat diperiksa script itu sendiri.

```bash
docker compose exec -T api timeout 30 php artisan platform:health --json
```

Pakai `timeout` di dalam container: kalau koneksi ke database menggantung (paket dibuang, bukan ditolak), PHP bisa menunggu beberapa menit, dan `timeout` di host hanya menghentikan `docker compose exec`, bukan proses di dalamnya.

Tanpa `--json`, hasil yang sama dicetak satu baris per pemeriksaan untuk dibaca manusia; bentuk teksnya bukan kontrak.

## Exit code

| Exit code | Baris JSON | Arti |
| --- | --- | --- |
| `0` | Selalu ada | Semua pemeriksaan berjalan. **Bukan berarti semuanya sehat**: baca `status`. |
| `1` | Ada | Paling sedikit satu pemeriksaan tidak bisa berjalan (`status` `error`), misalnya database mati. |
| `1` | Tidak ada | Perintahnya tidak jalan: container `api` mati, image belum punya perintah ini, atau aplikasi gagal boot. |
| Lainnya | Tidak ada | Perintah terputus, misalnya `143` dari `timeout` di image Alpine, atau PHP fatal. |

Exit code selain `0` sendiri sudah layak jadi alert. Untuk membedakan sebabnya, periksa apakah stdout berisi baris JSON, jangan mengandalkan angkanya.

**Jangan meneruskan stderr ke luar host.** Penyebab `error` dicatat ke log aplikasi. Dengan `LOG_CHANNEL=stderr` (setelan di server), log itu keluar di stderr perintah ini, bukan di `docker compose logs api`, dan bisa berisi alamat database serta query. Simpan stderr di journal host untuk penyelidikan, dan susun teks alert hanya dari JSON.

Tunggu dua hasil berturut-turut sebelum mengirim alert. Restart agent, deploy, atau cache yang baru dikosongkan bisa membuat satu hasil `problem` atau `error` yang hilang sendiri di menit berikutnya.

## Output JSON

Dengan `--json`, stdout berisi tepat satu baris JSON. Ini kontrak stabil, dikunci oleh [`schemas/platform-health-v1.json`](schemas/platform-health-v1.json) dan `tests/Feature/Console/PlatformHealthCommandTest.php`: field, pemeriksaan, dan nilai `reasons` boleh bertambah, jadi pembacanya harus mengabaikan yang tidak dikenal. `schema_version` naik hanya kalau field yang ada dihapus, diganti nama, atau berubah tipe.

```json
{
  "schema_version": 1,
  "status": "problem",
  "checked_at": "2026-12-22T10:00:00Z",
  "checks": {
    "agent_nodes": {
      "status": "problem",
      "monitored": 2,
      "offline_after_seconds": 60,
      "offline": [
        { "name": "runtime-1", "status": "offline", "last_seen_at": "2026-12-22T09:55:00Z", "last_seen_age_seconds": 300 }
      ]
    },
    "edges": {
      "status": "problem",
      "monitored": 1,
      "unhealthy": [
        { "name": "edge-1", "reasons": ["stale"], "unhealthy_since": "2026-12-22T09:58:00Z", "last_seen_at": "2026-12-22T09:53:00Z" }
      ]
    },
    "queue": { "status": "ok", "oldest_waiting_seconds": 2, "max_waiting_seconds": 600, "failed_last_hour": 0 },
    "scheduler": { "status": "ok", "last_heartbeat_at": "2026-12-22T09:59:30Z", "age_seconds": 30, "stale_after_seconds": 300 },
    "custom_domains": { "status": "ok", "hostnames": ["www.contoh.ac.id"] },
    "usage_metering": { "status": "ok", "usage_last_metered_day": "2026-12-21", "expected_day": "2026-12-21" },
    "realtime": { "status": "ok", "reachable": true },
    "abuse_reports": { "status": "ok", "open": 0, "urgent": 0, "urgent_reports": [] },
    "database_exports": { "status": "ok", "readable": true, "files": 1, "overdue": 0 }
  }
}
```

Semua waktu dalam UTC, presisi detik.

| Field | Tipe | Arti |
| --- | --- | --- |
| `schema_version` | integer | Versi bentuk JSON ini. |
| `status` | `ok` \| `problem` | `problem` bila ada pemeriksaan yang `problem` atau `error`. |
| `checked_at` | string | Kapan diperiksa. |
| `checks.<nama>.status` | `ok` \| `problem` \| `error` \| `skipped` | `error`: pemeriksaannya sendiri gagal, dan field lain di pemeriksaan itu **tidak ada**. `skipped`: tidak berlaku untuk konfigurasi ini, dan field lain tetap ada. |

### `agent_nodes`

Node dengan credential aktif yang pernah mengirim heartbeat. `problem` bila ada yang heartbeat terakhirnya lebih tua dari `SAKALA_AGENT_OFFLINE_AFTER_SECONDS`. Umurnya dihitung saat itu juga, bukan dari status `offline` yang ditulis scheduler, jadi tetap benar ketika scheduler mati. Node yang sengaja dipensiunkan berhenti dihitung setelah tokennya dicabut.

| Field | Tipe | Arti |
| --- | --- | --- |
| `monitored` | integer | Jumlah node yang dinilai. |
| `offline_after_seconds` | integer | Batas umur heartbeat. |
| `offline[].name` | string | Nama node. |
| `offline[].status` | string | Status yang tersimpan; bisa belum `offline` bila scheduler belum sempat menulisnya. |
| `offline[].last_seen_at` | string | Heartbeat terakhir. |
| `offline[].last_seen_age_seconds` | integer | Umur heartbeat terakhir. |

### `edges`

Instance Edge yang tokennya tidak dicabut dan pernah terlihat, dinilai dengan aturan yang sama dengan `edge:check-health` ([Pemantauan](EDGE_API.md#pemantauan)). `problem` bila ada yang tidak sehat.

| Field | Tipe | Arti |
| --- | --- | --- |
| `monitored` | integer | Jumlah Edge yang dinilai. |
| `unhealthy[].name` | string | Nama Edge. |
| `unhealthy[].reasons` | array of string | `stale`, `status`, `revision_behind`. |
| `unhealthy[].unhealthy_since` | string | Kapan melewati batas `SAKALA_EDGE_STALE_AFTER_SECONDS`. |
| `unhealthy[].last_seen_at` | string | Kontak terakhir. |

### `queue`

`problem` bila job tertua yang siap dikerjakan sudah menunggu lebih dari `max_waiting_seconds`, atau ada job yang gagal dalam satu jam terakhir. Job yang sedang dikerjakan atau sengaja ditunda tidak dihitung. Alert dari job gagal reda sendiri satu jam setelah kegagalan terakhir; detailnya ada di `php artisan queue:failed`.

Broadcast yang tidak terkirim karena Reverb mati tidak pernah menjadi job gagal, jadi restart Reverb di setiap deploy tidak membuat pemeriksaan ini `problem`; Reverb punya pemeriksaan sendiri, [`realtime`](#realtime). Broadcast yang ditolak Reverb yang hidup (credential salah, payload terlalu besar) tetap menjadi job gagal dan dihitung di sini. Aturan lengkapnya ada di [Realtime dan Broadcasting](CONFIGURATION.md#realtime-dan-broadcasting).

| Field | Tipe | Arti |
| --- | --- | --- |
| `oldest_waiting_seconds` | integer \| `null` | Lama menunggu job tertua; `null` bila tidak ada yang menunggu, atau driver queue bukan `database` (`status` lalu `skipped`, kecuali ada job gagal). |
| `max_waiting_seconds` | integer | Batasnya, 600. |
| `failed_last_hour` | integer \| `null` | Jumlah job gagal; `null` bila job gagal tidak disimpan di database. |

### `scheduler`

`platform:heartbeat` berjalan setiap menit dan mencatat waktunya di cache. `problem` bila catatan itu lebih tua dari `stale_after_seconds`, atau tidak ada. Setelah deploy pertama yang membawa perintah ini, atau setelah cache dikosongkan, catatannya baru ada sekitar satu menit kemudian.

| Field | Tipe | Arti |
| --- | --- | --- |
| `last_heartbeat_at` | string \| `null` | Kapan scheduler terakhir berjalan. |
| `age_seconds` | integer \| `null` | Umur catatan itu. |
| `stale_after_seconds` | integer | Batasnya, 300. |

### `custom_domains`

Informasi untuk pemeriksaan sertifikat di host, tidak pernah `problem`. `hostnames` adalah custom domain terverifikasi yang harus dilayani Edge, sama dengan `custom_routes` di [tabel route Edge](EDGE_API.md); kosong dan `skipped` selama `SAKALA_CUSTOM_DOMAINS_ENABLED` mati. Sertifikatnya belum tentu ada: domain bisa baru diverifikasi, atau DNS-nya sedang rusak di sisi pemiliknya ([Custom Domains](CUSTOM_DOMAINS.md)). Jadi sertifikat yang tidak ada bukan bukti Edge bermasalah.

### `usage_metering`

Apakah [metering pemakaian](USAGE_METERING.md) mengikuti hari. `skipped` selama `SAKALA_USAGE_METERING_ENABLED` mati. `problem` bila ada hari sampai `expected_day` yang datanya terkumpul tetapi belum dihitung. Baris metrik per jam hanya disimpan 30 hari, jadi metering yang berhenti lebih lama dari itu kehilangan data untuk selamanya. Pemeriksaan ini ditambahkan tanpa menaikkan `schema_version`: pembaca yang tidak mengenalnya mengabaikannya. `platform-alerts.sh` mengirim alert untuk `problem` di sini mulai gmedia/sakala-deployment#85; versi sebelumnya hanya untuk `error`.

| Field | Tipe | Arti |
| --- | --- | --- |
| `usage_last_metered_day` | string \| `null` | Hari WIB terakhir (`YYYY-MM-DD`) yang dihitung setelah harinya selesai; `null` bila belum ada. |
| `expected_day` | string \| `null` | Hari yang seharusnya sudah dihitung sekarang: kemarin, atau sebelum jam 03.00 WIB dua hari lalu. `null` bila metering mati. |

### `realtime`

Apakah Reverb menjawab `GET /up` di `REVERB_HOST`, ditanya langsung saat pemeriksaan (paling lama 3 detik). `problem` bila tidak menjawab: Console masih jalan karena membaca ulang lewat API setiap beberapa detik, tetapi tanpa pembaruan langsung. `skipped` bila `BROADCAST_CONNECTION` bukan `reverb`. Restart Reverb saat deploy hanya beberapa detik, jadi aturan dua hasil berturut-turut di atas cukup untuk menyaringnya. Pemeriksaan ini ditambahkan tanpa menaikkan `schema_version`. Karena broadcast yang dibuang tidak lagi terlihat sebagai job gagal, alert untuk Reverb yang lama mati baru ada setelah `platform-alerts.sh` di host mengenal pemeriksaan ini (gmedia/sakala-deployment#85).

| Field | Tipe | Arti |
| --- | --- | --- |
| `reachable` | boolean \| `null` | Apakah Reverb menjawab; `null` bila tidak dipakai. |

### `abuse_reports`

[Laporan penyalahgunaan](ABUSE.md) yang perlu dilihat segera. `problem` selama ada laporan phishing atau malware, temuan detektor, atau banding (`source` `appeal`) yang masih `new`; reda setelah admin melakukan triage atau memutuskannya, dan kembali bila temuan detektor memburuk atau menangguhkan proyek setelah itu. `skipped` selama `SAKALA_ABUSE_REPORTS_ENABLED` mati. Pemeriksaan ini ditambahkan tanpa menaikkan `schema_version`. `platform-alerts.sh` yang belum mengenalnya mengirim alert umum untuk `problem`, tanpa isi `urgent_reports`.

| Field | Tipe | Arti |
| --- | --- | --- |
| `open` | integer | Jumlah laporan `new` dan `triaging`, semua kategori. |
| `urgent` | integer | Jumlah laporan yang membuat pemeriksaan ini `problem`. |
| `urgent_reports` | array | Paling banyak 20 dari yang mendesak, terlama dulu. |
| `urgent_reports[].id`, `reference` | string | ID dan nomor laporan. |
| `urgent_reports[].category`, `source` | string | Lihat [ABUSE.md](ABUSE.md). |
| `urgent_reports[].project_slug` | string \| `null` | Proyek yang dilaporkan; `null` bila belum terhubung. |
| `urgent_reports[].received_at` | string | Kapan masuk. |

URL, teks laporan, dan pelapor tidak pernah ada di sini.

### `database_exports`

[Berkas isi database](API_CONVENTIONS.md#ekspor-isi-database) yang seharusnya sudah tidak ada. `problem` bila sebuah berkas masih ada lebih dari 2 jam setelah masa simpannya habis, atau bila bucket ekspor tidak bisa dibaca. Yang dihitung adalah isi bucket, bukan tabel, jadi pemeriksaan ini tetap jalan saat ekspor dimatikan dan saat agent node database mati. `skipped` selama `SAKALA_DATABASE_EXPORTS_ENDPOINT`, `_ACCESS_KEY_ID`, atau `_SECRET_ACCESS_KEY` belum diisi. Pemeriksaan ini ditambahkan tanpa menaikkan `schema_version`; `platform-alerts.sh` yang belum mengenalnya mengirim alert umum.

| Field | Tipe | Arti |
| --- | --- | --- |
| `readable` | boolean \| `null` | `false` bila bucket tidak bisa dibaca; `null` saat `skipped`. |
| `files` | integer \| `null` | Jumlah berkas di bucket; `null` bila tidak bisa dibaca. |
| `overdue` | integer \| `null` | Jumlah berkas yang terlambat dihapus, termasuk objek dengan nama yang tidak dikenal. |

Nama objek, database, dan workspace tidak pernah ada di sini.

## Yang tidak ada di output

Stdout tidak pernah berisi email, alamat IP, token, isi job, atau pesan exception. Nama node dan Edge ditentukan admin, jadi jangan menamai node dengan alamat IP. `hostnames` adalah domain milik pengguna: pakai hanya di host untuk mengecek sertifikat, dan sebut di alert hanya domain yang bermasalah.
