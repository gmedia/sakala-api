# Metering Pemakaian

Metering mencatat berapa lama container, job, dan build setiap project berjalan, dan berapa besar database, bucket, dan Valkey setiap workspace, per hari WIB. Datanya dipakai untuk merencanakan kapasitas, memberi peringatan kuota, dan menyiapkan penagihan. Saat ini baru pengumpulan: belum ada endpoint, tampilan Console, atau email.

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
| `container_minutes` | Menit container web dan worker di node itu | `metadata.workloads.active` dikali lamanya, dikurangi waktu job | 2% |
| `build_seconds` | Jumlah `build_seconds` | Fase build menurut waktu event yang dicatat node | 2% |
| `database_bytes`, `bucket_bytes` | Ukuran yang dikenal API, dari sampel lengkap terakhir hari itu | Total yang dilaporkan node di jam yang sama | 1% atau 1 MB, mana yang lebih besar |

`status` adalah `ok`, `over` (selisihnya melewati batas; juga ditulis ke log aplikasi sebagai warning), atau `incomplete` (kurang dari 95% hari itu terlihat, atau salah satu sisinya tidak diketahui). `variance_ratio` adalah selisih dibagi `observed`.

- `workloads.active` menghitung semua container yang tidak berhenti: web, worker, job, dan release command, juga container baru yang sedang diperiksa saat deploy dan container yang sedang di-restart Docker. Metering hanya menghitung container milik deployment yang live. Karena itu node kecil dengan banyak deploy atau container yang terus crash bisa menjadi `over` tanpa ada yang salah hitung.
- Waktu node dari event bertahan selama retensi log (7 hari). Setelah itu `build_seconds` menjadi `incomplete`.
- Database milik akun yang sudah dihapus tetap dikenal API sampai node selesai menghapusnya, jadi tidak menimbulkan selisih.

`platform:health` melaporkan hari terakhir yang dihitung; lihat [`usage_metering`](PLATFORM_HEALTH.md#usage_metering).

## Privasi

Yang baru disimpan: pemakaian per project dan workspace per hari (waktu container, job, dan build, memory, CPU, storage) dan ukuran storage per workspace per jam, selama 13 bulan. Workspace pribadi milik satu orang, jadi pemakaiannya adalah data pribadi orang itu. Tidak ada nama, email, alamat IP, isi, atau jumlah pengunjung.

Ekspor data akun belum memuat pemakaian ini. Tambahkan bersama endpoint pemakaian, sebelum flag dinyalakan di production.

Pemberitahuan privasi harus menyebutkan data ini, masa simpannya, tujuannya, bahwa anggota workspace dan admin bisa melihatnya nanti, dan bahwa pemakaian project yang dihapus tetap disimpan sebagai ID tanpa nama selama workspace-nya masih ada.

`deployments.build_started_at` dan `build_finished_at` dicatat untuk setiap deployment walaupun metering mati, seperti waktu mulai dan selesai deployment yang sudah ada.

## Perkiraan ukuran

| Data | Pertumbuhan |
| --- | --- |
| `project_usage_days` | 365 baris per project per tahun, sekitar 0,1 MB termasuk index |
| `workspace_usage_days` | 365 baris per workspace per tahun, sekitar 0,1 MB |
| `workspace_storage_samples` | 8.760 baris per jenis per tahun, sekitar 2 MB; hanya untuk workspace yang punya database, bucket, atau Valkey (dua jenis) |
| `agent_node_capacity_hours` | 8.760 baris per node per tahun, sekitar 2 MB |

Dengan retensi 13 bulan jumlahnya berhenti bertambah setelah itu. Setiap heartbeat menambah satu pembacaan dan satu upsert di bawah kunci baris node yang memang sudah dipegang.
