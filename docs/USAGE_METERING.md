# Metering Pemakaian

Metering mencatat berapa lama container, job, dan build setiap project berjalan, dan berapa besar database, bucket, dan Valkey setiap workspace, per hari WIB. Datanya dipakai untuk merencanakan kapasitas, memberi peringatan kuota, dan menyiapkan penagihan. Anggota workspace membacanya lewat [endpoint pemakaian](#membaca-pemakaian); tampilan di Console menyusul.

Fitur ini mati secara default (`SAKALA_USAGE_METERING_ENABLED`). Di production ia baru boleh menyala setelah pemberitahuan privasi yang memuatnya (`privasi-v6`) berlaku; lihat [Privasi](#privasi).

**Sebelum menyalakannya, setel `SAKALA_METRICS_INTERVAL_SECONDS=30` di setiap agent.** Default agent 60 detik diperiksa di setiap heartbeat, dan jarak antar-heartbeat adalah 10 detik ditambah lama pembacaan Docker. Jadi sampel datang setiap 60 sampai 72 detik, sebagian menit tidak punya sampel, dan hampir setiap hari akan ditandai `incomplete` walaupun node-nya sehat.

## Yang dihitung

`project_usage_days`, satu baris per project dan hari:

| Kolom | Arti | Sumber |
| --- | --- | --- |
| `web_container_minutes`, `worker_container_minutes` | Menit yang punya sampel, dijumlah semua replika | `project_metric_hours.active_minutes` |
| `job_seconds` | Dari node mengambil job sampai job selesai, dipotong di batas hari | `agent_commands` jenis `RunJob` |
| `build_seconds` | Lama fase `building`, berhasil atau gagal, dipotong di batas hari | `deployments.build_started_at` dan `build_finished_at` |
| `memory_mb_minutes` | Menit container dikali batas memory-nya; container tanpa batas tidak menambah apa-apa | `project_metric_hours` |
| `cpu_core_minutes` | Menit container dikali rata-rata CPU, dalam core | `project_metric_hours` |
| `coverage_ratio` | Lihat [Cakupan](#cakupan) | `agent_node_capacity_hours` |

Waktu job tidak dibaca dari `schedule_runs`, karena tabel itu hanya menyimpan 100 run terbaru per jadwal (`SAKALA_SCHEDULE_RUNS_KEPT`), sedangkan jadwal per menit punya 1.440 run sehari, dan isinya hilang begitu jadwal atau project dihapus. Command-nya bertahan sampai project di-purge, dan waktu mulai serta selesainya sama dengan milik run. Deployment yang memakai ulang image tidak masuk fase `building`, jadi tidak punya waktu build. Release command berjalan di dalam fase itu dan ikut terhitung.

Waktu job dan build di jam ketika tidak ada satu pun node yang mengirim heartbeat, misalnya karena API mati lebih dari satu jam penuh, tidak dihitung.

Situs statis yang dilayani tanpa container tidak pernah punya sampel, jadi menit containernya nol.

`workspace_usage_days`, satu baris per workspace dan hari, berisi jumlah kolom di atas ditambah storage dari sampel per jam (`usage:snapshot-storage`, menit ke-5):

| Kolom | Arti |
| --- | --- |
| `database_bytes_max`, `bucket_bytes_max`, `valkey_used_bytes_max` | Sampel terbesar hari itu |
| `database_byte_hours`, `bucket_byte_hours`, `valkey_reserved_byte_hours` | Jumlah semua sampel; satu sampel mewakili satu jam. Bagi dengan 1.073.741.824 untuk GB-jam |
| `coverage_ratio` | Yang terendah di antara project-nya; `null` bila tidak ada project yang punya |
| `storage_coverage_ratio` | Bagian dari 24 jam yang sampelnya ada dan lengkap |

Semua angka disimpan sebagai bilangan bulat dalam satuan terkecilnya, kecuali `cpu_core_minutes`, supaya hitung ulang memberi hasil yang persis sama.

## Hari dan hitung ulang

Satu hari dimulai pukul 00.00 WIB. WIB tidak punya daylight saving dan berselisih jam bulat dari UTC, jadi baris per jam tidak pernah terbelah dua hari.

`usage:meter` berjalan setiap jam di menit ke-30, tetapi setiap hari yang masih terbuka hanya dihitung sekali per hari WIB, biasanya pukul 00.30. Kalau malam itu terlewat, run berikutnya mengejar. Status di `usage_days`:

| Status | Arti |
| --- | --- |
| Tidak ada baris | Belum dihitung. |
| `metered` | Sudah dihitung, masih bisa berubah. |
| `closed` | Final. Ditutup tiga hari setelah hari itu dimulai, dan tidak pernah ditulis lagi. Koreksi setelah itu harus berupa baris penyesuaian, bukan perubahan. |
| `missed` | Tidak bisa dihitung: metering mati sepanjang hari itu, atau baris per jamnya sudah dihapus. Tidak sama dengan nol. |

- **Data terlambat.** Sampel diterima sampai 10 menit setelah diambil. Yang masuk setelah hitungan pertama ikut di malam berikutnya, selama harinya belum ditutup.
- **Hitung ulang** mengganti baris dari sumbernya. Project yang sudah di-purge tidak punya sumber lagi, jadi barisnya dibiarkan.
- **Satu hari ditulis utuh atau tidak sama sekali**, dalam satu transaksi yang mengunci baris `usage_days`. Dua run yang bersamaan menunggu satu sama lain, dan yang kedua tidak mengubah apa-apa.
- **Hari pertama** adalah hari ketika data pertama terkumpul. Yang dihitung hanya jam ketika metering mengumpulkan data node, jadi waktu sebelum metering menyala atau selama dimatikan tidak ikut, dengan ketelitian satu jam: metering yang dinyalakan pukul 14.20 menghitung mulai pukul 14.00. Hari pertama hampir selalu tidak penuh, dan cakupannya menunjukkan itu.

`php artisan usage:meter --day=2026-12-23` menghitung ulang satu hari yang masih terbuka, termasuk hari ini, lalu mencetak rekonsiliasinya. Hari yang masih berjalan dihitung lagi secara penuh malamnya.

## Pemilik, pindah, dan hapus

Setiap hari milik workspace yang memiliki project di akhir hari itu. Project yang dipindahkan di tengah hari dihitung utuh untuk pemilik barunya. Saat sebuah hari baru dihitung setelah project pindah, pemilik lamanya diambil dari audit event `project.moved`. Database, bucket, dan Valkey dihitung per jam, jadi setiap jam milik workspace yang memilikinya di jam itu.

| Yang terjadi | Akibatnya |
| --- | --- |
| Project dihapus | Pemakaian sampai saat itu tetap dihitung. Hari yang sudah lewat tidak berubah. |
| Project di-purge | Hari-harinya tetap ada dengan `project_id` saja, tanpa nama. |
| Baris metrik dihapus karena retensi | Hari yang sudah dihitung tidak berubah. |
| Project yang sudah dihapus sebelum hari itu | Tidak punya baris, dan node-nya tidak ditunggu. |
| Workspace dihapus, termasuk karena akunnya dihapus atau kelasnya berakhir | `project_usage_days`, `workspace_usage_days`, dan `workspace_storage_samples` miliknya ikut terhapus saat itu juga, dan tidak dibuat lagi oleh hitung ulang. |
| Lewat 13 bulan (`SAKALA_USAGE_RETENTION_MONTHS`) | `usage:prune` menghapus semua tabel metering, juga saat metering mati. |

Yang tersisa setelah workspace dihapus hanya data per node: `agent_node_capacity_hours`, `agent_node_storage_samples`, dan `usage_reconciliations`. Isinya jumlah untuk seluruh node, tanpa ID project, workspace, atau orang.

## Cakupan

Nol menit bisa berarti tidak ada container yang berjalan, atau tidak ada yang melihat. Yang membedakannya adalah `coverage_ratio`, dari 0 sampai 1: bagian dari 1.440 menit hari itu yang punya sampel metrik dari node project tersebut **dan** sudah masuk ke baris per jam. Node yang mengirim daftar sampel kosong tetap terhitung, karena itu berarti tidak ada container yang berjalan.

- Agent mati, API mati, dan sampel yang lebih jarang dari sekali semenit semuanya menurunkan cakupan.
- Jam yang metriknya tidak pernah masuk ke `project_metric_hours`, misalnya karena scheduler mati lebih dari sehari, dihitung tidak terlihat.
- Jam dengan `active_minutes` `null` mengurangi cakupan satu jam.
- Project yang pernah berjalan di lebih dari satu node hari itu memakai cakupan node yang terendah. Node dihitung untuk sehari penuh, jadi project yang baru dibuat siang hari ikut menanggung gangguan node di paginya.
- Project dengan deployment live selalu punya baris, walaupun node-nya diam seharian: nol menit dengan cakupan 0.
- `null` berarti tidak ada container yang seharusnya berjalan, misalnya situs statis.

Hari dengan cakupan di bawah 0,95 dianggap tidak lengkap dan tidak boleh ditagihkan. Rasio dibulatkan ke bawah.

## Rekonsiliasi

`usage_reconciliations` membandingkan hasil metering dengan data node, per hari dan node. Baris ini ditulis bersama hitungan harinya.

| `metric` | `metered` | `observed` | Batas selisih |
| --- | --- | --- | --- |
| `container_minutes` | Menit container web dan worker di node itu | `metadata.workloads.active` dikali lamanya, dikurangi [waktu container job](#waktu-container-job) | 2% |
| `build_seconds` | Jumlah `build_seconds` | Fase build menurut waktu event yang dicatat node | 2% |
| `database_bytes`, `bucket_bytes` | Ukuran yang dikenal API, dari sampel lengkap terakhir hari itu | Total yang dilaporkan node di jam yang sama | 1% atau 1 MB, mana yang lebih besar |

`status` adalah `ok`, `over` (selisihnya melewati batas; juga ditulis ke log aplikasi sebagai warning), atau `incomplete` (kurang dari 95% hari itu terlihat, salah satu sisinya tidak diketahui, atau `observed` kurang teliti untuk membuktikan selisihnya). `variance_ratio` adalah selisih dibagi `observed`. `observed_margin` adalah seberapa jauh `observed` bisa meleset, dalam satuannya; `null` untuk metrik lain dan untuk hari yang ditutup sebelum kolom ini ada.

- `workloads.active` menghitung semua container yang tidak berhenti: web, worker, job, dan release command, juga container baru yang sedang diperiksa saat deploy dan container yang sedang di-restart Docker. Metering hanya menghitung container milik deployment yang live. Karena itu node kecil dengan banyak deploy atau container yang terus crash bisa menjadi `over` tanpa ada yang salah hitung.
- Waktu node dari event bertahan selama retensi log (7 hari). Setelah itu `build_seconds` menjadi `incomplete`.
- Database milik akun yang sudah dihapus tetap dikenal API sampai node selesai menghapusnya, jadi tidak menimbulkan selisih.

### Waktu container job

`job_seconds` berjalan dari node mengambil job sampai job selesai, sedangkan container-nya hanya ada di sebagian waktu itu. Di staging, job 5 detik diambil selama sekitar 15 detik dan container-nya berjalan sekitar 6 detik. Karena `workloads.active` hanya menghitung container yang sedang berjalan, yang dikurangkan adalah waktu container-nya, bukan `job_seconds`:

| Job | Waktu container yang dikurangkan |
| --- | --- |
| Berhasil | `duration_ms` di hasil command |
| Gagal | `duration_ms` di event `job.finished` |
| Melewati batas waktu | Antara `duration_ms` dan seluruh waktu job, karena container masih berjalan sampai node selesai mematikannya. Dipakai nilai tengahnya |
| Dibatalkan, hilang, masih berjalan, atau gagal sebelum container-nya ada | Antara nol dan seluruh waktu job. Dipakai nilai tengahnya |

Agent mengukur `duration_ms` dari container menyala sampai ia tahu container itu berhenti, termasuk mengirim event `job.started` ke API, jadi nilainya sedikit lebih panjang per job: 0,2 sampai 0,5 detik di uji Docker lokal, lebih lama bila API lambat. Selisih ini searah dan tidak ikut di `observed_margin`; pada job per menit besarnya sekitar 5 sampai 12 menit sehari.

Node menghitung container-nya sekali per heartbeat, dan hitungan itu berlaku sampai heartbeat berikutnya. Job yang lebih pendek dari jarak itu terhitung satu jarak penuh atau tidak sama sekali. Rata-ratanya benar, tetapi satu hari bisa meleset. `observed_margin` memperkirakannya: tiga kali setengah jarak heartbeat dikali akar jumlah job, ditambah bagian untuk heartbeat yang seirama dengan job (di bawah), ditambah setengah rentang waktu container yang tidak diketahui di tabel atas. Dengan jarak 12,5 detik dan 1.440 job sehari, hasilnya sekitar 12 menit.

Batas 2% tidak berubah:

- Bila `observed_margin` di dalam batas itu, penilaiannya biasa: `ok` atau `over`.
- Bila `observed_margin` lebih besar dari batas itu, misalnya di node yang hampir hanya menjalankan job, selisih kecil tidak membuktikan apa-apa dan statusnya `incomplete`. Selisih yang lebih besar dari batas ditambah `observed_margin` tetap `over`.

Kalau jarak heartbeat hampir tepat membagi satu menit (10, 12, atau 15 detik), job per menit berulang kali jatuh di posisi yang sama dan selisihnya menumpuk, bukan saling menutupi. Makin dekat rata-rata jaraknya ke angka itu, makin besar `observed_margin`, sampai harinya `incomplete` karena memang tidak bisa dinilai. Jarak rata-rata satu node adalah `covered_seconds` dibagi `heartbeat_count` di `agent_node_capacity_hours`.

Yang diperhitungkan hanya irama satu menit. Jadwal lima menitan juga bisa seirama, misalnya pada jarak yang selalu 12,5 detik, tanpa terlihat di `observed_margin`.

Perkiraan ini juga menganggap job mulai di waktu yang berbeda. Beberapa jadwal yang job-nya berjalan bersamaan tertangkap heartbeat yang sama, jadi selisihnya bisa sesekali lebih besar; `SAKALA_MAX_CONCURRENT_JOBS` di agent (default 2) membatasinya. Ketidaktelitian ini baru hilang bila agent melaporkan jumlah container job di heartbeat yang sama.

`platform:health` melaporkan hari terakhir yang dihitung; lihat [`usage_metering`](PLATFORM_HEALTH.md#usage_metering).

## Membaca pemakaian

| Endpoint | Isi | Yang boleh |
| --- | --- | --- |
| `GET /api/v1/app/workspaces/{workspace}/usage` | Pemakaian workspace per hari, totalnya, dan per project | Semua anggota workspace, termasuk viewer, seperti halaman batas. Di ruang peserta kelas: pesertanya dan staf kelas itu |
| `GET /api/v1/app/projects/{project}/usage` | Pemakaian satu project per hari | Siapa pun yang boleh melihat project itu, dan admin |
| `GET /api/v1/admin/workspaces/{workspace}/usage` | Sama dengan yang pertama | Admin, untuk workspace mana pun |

Ketiganya `404` selama `SAKALA_USAGE_METERING_ENABLED` mati. Console membacanya dari `usage_metering` di `GET app/pilot-limits`: `enabled` (boolean), `retention_months` (integer), dan `max_period_days` (integer, 92). Bukan anggota dijawab `403`, tanpa session `401`, workspace atau project yang tidak ada `404`.

Pemakaian saat ini terhadap batas ada di endpoint lain, [`GET .../quotas`](API_CONVENTIONS.md#pemakaian-terhadap-batas), yang tidak bergantung pada metering.

### Rentang

Query `from` dan `to`, keduanya opsional, `YYYY-MM-DD`, hari WIB, dan keduanya ikut dihitung. Tanpa `to`: hari ini. Tanpa `from`: 30 hari yang berakhir di `to`, dipotong di hari tertua yang masih disimpan. Dijawab `422` dengan error di field-nya bila bukan tanggal, `from` setelah `to`, `to` setelah hari ini, lebih dari 92 hari, atau `from` maupun `to` lebih tua dari masa simpan.

### Status hari

`days` selalu berisi setiap hari dalam rentang, terlama dulu. `state` harus dibaca sebelum angkanya:

| `state` | Arti | `compute`, `storage`, `computed_at` |
| --- | --- | --- |
| `closed` | Sudah dihitung dan final | Terisi |
| `metered` | Sudah dihitung, masih bisa berubah sampai ditutup | Terisi |
| `pending` | Belum dihitung: hari ini, atau malam yang terlewat | `null` |
| `missed` | Tidak bisa dihitung lagi | `null` |
| `unavailable` | Sebelum metering mulai di instalasi ini | `null` |
| `moved` | Hanya di endpoint project: hari itu milik workspace asal project ini, juga setelah workspace itu dihapus | `null` |

`null` tidak pernah berarti nol. Hari yang dihitung selalu punya angka, dan `0` di sana benar-benar nol sejauh `coverage_ratio`-nya mengizinkan. Hari yang masih berjalan tetapi sudah dihitung lewat `usage:meter --day` tetap `pending`, karena angkanya baru sebagian.

### Bentuk

```json
{
  "data": {
    "workspace_id": "019b4a10-0000-7000-8000-000000000001",
    "period": {
      "from": "2026-12-21", "to": "2026-12-22", "timezone": "Asia/Jakarta", "is_final": false,
      "closed_days": 0, "metered_days": 1, "pending_days": 1, "missed_days": 0, "unavailable_days": 0
    },
    "totals": {
      "compute": {
        "web_container_minutes": 1440, "worker_container_minutes": 0, "job_seconds": 90, "build_seconds": 61,
        "memory_mb_minutes": 368640, "cpu_core_minutes": 21.6, "coverage_ratio": 1, "is_complete": true, "incomplete_days": 0
      },
      "storage": {
        "database": { "bytes_max": 9437184, "byte_hours": 226492416 }, "bucket": null, "valkey": null,
        "coverage_ratio": 1, "is_complete": true, "incomplete_days": 0
      }
    },
    "days": [
      {
        "day": "2026-12-21", "state": "metered", "computed_at": "2026-12-21T17:30:00+00:00",
        "compute": {
          "web_container_minutes": 1440, "worker_container_minutes": 0, "job_seconds": 90, "build_seconds": 61,
          "memory_mb_minutes": 368640, "cpu_core_minutes": 21.6, "coverage_ratio": 1, "is_complete": true
        },
        "storage": {
          "database": { "bytes_max": 9437184, "byte_hours": 226492416 }, "bucket": null, "valkey": null,
          "coverage_ratio": 1, "is_complete": true
        }
      },
      { "day": "2026-12-22", "state": "pending", "computed_at": null, "compute": null, "storage": null }
    ],
    "projects": [
      {
        "project_id": "019b4a10-0000-7000-8000-000000000002", "state": "present", "name": "Toko Kue", "slug": "toko-kue",
        "web_container_minutes": 1440, "worker_container_minutes": 0, "job_seconds": 90, "build_seconds": 61,
        "memory_mb_minutes": 368640, "cpu_core_minutes": 21.6, "coverage_ratio": 1, "is_complete": true, "incomplete_days": 0
      }
    ],
    "projects_count": 1
  }
}
```

Semua field selalu ada. Angka adalah integer, kecuali `cpu_core_minutes` dan `coverage_ratio`.

| Field | Boleh `null` | Isi |
| --- | --- | --- |
| `period.is_final` | tidak | `true` bila tidak ada hari `metered` atau `pending`, jadi jawabannya tidak akan berubah |
| `totals.compute`, `totals.storage` | ya, bila belum ada hari yang dihitung | Jumlah semua hari `closed` dan `metered`. `coverage_ratio` adalah hari yang terendah, `incomplete_days` jumlah hari yang cakupannya di bawah 0,95 |
| `compute.coverage_ratio`, `compute.is_complete` | ya, bila tidak ada container yang seharusnya berjalan | Lihat [Cakupan](#cakupan). `is_complete` `false` berarti di bawah 0,95: angkanya batas bawah, bukan pemakaian penuh |
| `storage.database`, `storage.bucket`, `storage.valkey` | ya, bila workspace tidak punya jenis itu di hari itu | Angka di dalamnya `null` bila resource-nya ada tetapi ukurannya tidak pernah diketahui. `0` berarti ada dan kosong |
| `storage.valkey.used_bytes_max`, `reserved_byte_hours` | ya | Memory terpakai terbesar, dan memory yang dipesan dikali jam |
| `storage.coverage_ratio`, `storage.is_complete` | tidak | Bagian dari 24 sampel per jam yang ada dan lengkap. Bila rendah, jenis yang `null` pun belum tentu tidak ada |
| `projects[].state` | tidak | `present` (masih di workspace), `deleted` (dihapus, menunggu purge), atau `gone` (sudah di-purge, atau pindah ke workspace lain) |
| `projects[].name`, `slug` | ya, bila `gone` | Nama saat ini. Project yang pindah tidak dinamai, karena namanya sekarang milik workspace lain |

`projects` berisi paling banyak 100 project dengan waktu container terbanyak; `projects_count` menyebut jumlah semuanya, dan `totals` selalu menghitung semuanya.

Endpoint project berbentuk sama dengan bedanya: `project_id` sebagai ganti `workspace_id`, `totals` langsung berisi `compute` (atau `null`), hari tanpa `storage`, `period.moved_days` sebagai tambahan, dan tanpa `projects`. Storage tidak ada di sana karena database, bucket, dan Valkey milik workspace.

## Privasi

Yang baru disimpan: pemakaian per project dan workspace per hari (waktu container, job, dan build, memory, CPU, storage) dan ukuran storage per workspace per jam, selama 13 bulan. Workspace pribadi milik satu orang, jadi pemakaiannya adalah data pribadi orang itu. Tidak ada nama, email, alamat IP, isi, atau jumlah pengunjung.

[Ekspor data akun](AUTHENTICATION.md#ekspor-data) memuatnya di `workspace_usage_days` (workspace pribadi, tim yang diikuti akun itu, dan ruang peserta kelas miliknya sendiri) dan `project_usage_days` (workspace pribadi dan ruang peserta miliknya sendiri). Pengajar tidak mendapat pemakaian ruang peserta di ekspornya, walaupun boleh melihatnya, karena itu data pesertanya. Sampel per jam tidak diekspor; jumlah dan nilai terbesarnya per hari sudah ada di baris harian. Ukuran `0` di sana bisa berarti tidak diketahui selama `storage_coverage_ratio` di bawah 1. Ekspor tetap memuat yang tersimpan walaupun metering dimatikan.

Pemberitahuan privasi harus menyebutkan data ini, masa simpannya, tujuannya, bahwa anggota workspace (di kelas: juga pengajar dan mentornya) dan admin bisa melihatnya, dan bahwa pemakaian project yang dihapus tetap disimpan sebagai ID tanpa nama selama workspace-nya masih ada.

`deployments.build_started_at` dan `build_finished_at` dicatat untuk setiap deployment walaupun metering mati, seperti waktu mulai dan selesai deployment yang sudah ada.

## Perkiraan ukuran

| Data | Pertumbuhan |
| --- | --- |
| `project_usage_days` | 365 baris per project per tahun, sekitar 0,1 MB termasuk index |
| `workspace_usage_days` | 365 baris per workspace per tahun, sekitar 0,1 MB |
| `workspace_storage_samples` | 8.760 baris per jenis per tahun, sekitar 2 MB; hanya untuk workspace yang punya database, bucket, atau Valkey (dua jenis) |
| `agent_node_capacity_hours` | 8.760 baris per node per tahun, sekitar 2 MB |

Dengan retensi 13 bulan jumlahnya berhenti bertambah setelah itu. Setiap heartbeat menambah satu pembacaan dan satu upsert di bawah kunci baris node yang memang sudah dipegang.
