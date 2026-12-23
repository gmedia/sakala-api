# Laporan Penyalahgunaan dan Banding

Siapa pun bisa melaporkan situs di Sakala lewat formulir di landing, dan admin menanganinya dari satu antrean. Pengelola proyek yang ditangguhkan bisa mengajukan banding, yang masuk ke antrean yang sama. Rancangannya ada di `audit/DESIGN_TAHAP3_2026-12-22.md` bagian 2.

Fitur ini mati secara default (`SAKALA_ABUSE_REPORTS_ENABLED`). Selama mati, formulir publik, route banding, dan semua route `admin/abuse-reports` menjawab `404`, tidak ada yang disimpan, dan penangguhan proyek bekerja seperti biasa. Di production ia baru boleh menyala setelah pemberitahuan privasi dan kebijakan penggunaan yang memuatnya (`privasi-v7` dan `penggunaan-wajar-v2`) berlaku.

Aturan yang berlaku di semua bagian:

- **Identitas pelapor tidak diberikan ke pengelola proyek, kecuali hukum mewajibkannya.** Tidak ada bagian API yang menampilkannya ke mereka. Mereka hanya membaca `reason` yang ditulis admin saat menangguhkan. Nama dan email pelapor hanya muncul di detail laporan untuk admin. Keduanya disimpan terenkripsi, begitu juga URL, isi laporan, dan catatan admin, sehingga query yang gagal tidak menuliskannya ke log. Alasan yang memuat nama atau email pelapor ditolak (`ABUSE_REASON_NAMES_REPORTER`); itu hanya jaring pengaman, admin tetap harus membaca ulang teksnya.
- **Formulir publik tidak memberi tahu apakah sebuah alamat ada di Sakala.** Jawabannya selalu sama.
- **API tidak pernah membuka URL yang dilaporkan.** URL dan teks laporan adalah masukan dari orang tak dikenal: tampilkan sebagai teks, bukan HTML atau tautan yang langsung terbuka.
- **Alamat IP pelapor tidak disimpan**, tidak ditulis ke access log nginx API, dan tidak dikirim ke Cloudflare oleh API. Proxy di depan API (Caddy di host dan Cloudflare) punya log sendiri di luar repository ini. Ia hanya dipakai sebagai kunci cache pembatas laju, dalam bentuk hash, selama satu jam.

## Formulir publik

`POST /api/v1/public/abuse-reports` menerima formulir HTML biasa (`application/x-www-form-urlencoded`), jadi tidak butuh CORS, cookie, atau JavaScript selain widget Turnstile. Halaman yang memuatnya perlu mengizinkan host API di `form-action` bila memakai Content Security Policy.

| Field | Wajib | Isi |
| --- | --- | --- |
| `target_url` | ya | Alamat yang dilaporkan, `http` atau `https`, paling panjang 2.048 karakter. Tanpa skema dianggap `https`. |
| `category` | ya | `phishing`, `malware`, `spam`, `scanning`, `proxy`, `mining`, `illegal_content`, `copyright`, atau `other`. |
| `description` | ya | Paling panjang 5.000 karakter. |
| `reporter_email` | tidak | Paling panjang 254 karakter. Mendapat email tanda terima. |
| `reporter_name` | tidak | Paling panjang 100 karakter. |
| `cf-turnstile-response` | ya | Diisi widget Turnstile. |
| `lang` | tidak | `id` (default) atau `en`: ke halaman mana pelapor dikembalikan. |
| `website` | tidak | Jebakan bot. Sembunyikan dari orang dan biarkan kosong. Formulir yang mengisinya dijawab seolah diterima, tetapi tidak disimpan. |

Jawabannya selalu `303` ke `SAKALA_LANDING_URL`:

| Hasil | `lang=id` | `lang=en` |
| --- | --- | --- |
| Diterima | `/lapor/terima-kasih?ref=LP-7KQ2M9XWTB` | `/en/report/thank-you?ref=…` |
| Ditolak | `/lapor?error=…` | `/en/report?error=…` |

| `error` | Arti |
| --- | --- |
| `invalid` | Ada isian yang kosong atau salah. `fields` menyebut nama field-nya, dipisah koma, tanpa isinya. |
| `captcha` | Pemeriksaan Turnstile tidak ada atau tidak lolos. |
| `rate_limited` | Sudah lima laporan dalam satu jam dari alamat ini (`SAKALA_ABUSE_REPORT_RATE_LIMIT`). Formulir yang salah isi ikut dihitung. |
| `unavailable` | Turnstile tidak bisa dihubungi, `TURNSTILE_SECRET_KEY` belum benar, atau laporannya gagal disimpan. Halaman formulir sebaiknya menyebut alamat email abuse. |

Token Turnstile sekaligus menjadi kunci idempotency: tombol yang tertekan dua kali menghasilkan satu laporan dengan nomor yang sama. Nomor laporan acak dan tidak bisa dipakai untuk melihat apa pun.

Email tanda terima hanya berisi nomor dan kategori, tanpa apa pun yang diketik di formulir, karena siapa pun bisa mengisi alamat email orang lain. Satu alamat mendapat paling banyak tiga per hari. Email yang ditolak dicoba tiga kali lalu dilepas dengan nomor laporannya saja di log, tidak menjadi job gagal.

Laporan terhubung otomatis ke proyek bila host-nya `<slug>.<domain proyek>` atau custom domain yang terverifikasi. Selain itu, misalnya alamat bucket, admin menghubungkannya sendiri lewat triage.

## Banding

Owner dan member workspace bisa membandingkan penangguhan proyeknya. Viewer tidak, dan admin tidak bisa mengajukannya untuk orang lain.

| Endpoint | Isi |
| --- | --- |
| `POST /api/v1/app/projects/{project}/appeals` | Body `message` (paling panjang 2.000 karakter). `201` dengan banding itu. Paling banyak 10 per jam per akun (`SAKALA_SUSPENSION_APPEAL_RATE_LIMIT`). |
| `GET /api/v1/app/projects/{project}/appeals` | 20 banding terbaru proyek itu, juga dari penangguhan sebelumnya. |

| Field | Tipe | Keterangan |
| --- | --- | --- |
| `id`, `reference` | string | `reference` bisa disebut di email. |
| `decision` | `lifted`, `upheld`, `withdrawn`, atau `null` | `null` selama menunggu admin. `withdrawn` berarti proyeknya dihapus lebih dulu. |
| `message` | string atau `null` | Tulisan pengaju. `null` setelah akunnya dihapus bersama proyeknya. |
| `appellant` | `{ id, name }` atau `null` | Pengaju. |
| `decision_message` | string atau `null` | Jawaban admin, apa adanya; tampilkan sebagai teks. `null` bila penangguhan dibuka dari halaman proyek. |
| `decided_at`, `suspended_at`, `created_at` | string ISO 8601 atau `null` | |

| `code` | Status | Kapan |
| --- | --- | --- |
| `APPEAL_ALREADY_OPEN` | `409` | Penangguhan ini sudah punya banding yang belum diputuskan, juga saat permintaan terkirim dua kali. |
| `APPEAL_NOT_AVAILABLE` | `409` | Proyek tidak (lagi) ditangguhkan, atau penangguhannya tidak punya catatan. |

Satu penangguhan hanya punya satu banding terbuka, dijaga indeks unik parsial di database. Setelah ditolak, pengelola boleh mengajukan lagi.

Admin memutuskan dari antrean, di `admin/abuse-reports/{report}`:

| Endpoint | Isi |
| --- | --- |
| `POST /{report}/lift-suspension` | Body `message`, `Idempotency-Key`. Membuka penangguhan seperti `admin/projects/{project}/unsuspend` dan menutup banding dalam satu transaksi. |
| `POST /{report}/uphold-suspension` | Body `message`. Penangguhan tetap berlaku. |

`message` dibaca pengelola proyek apa adanya, lewat notifikasi dan email yang selalu dikirim. Pesan yang memuat nama atau email pelapor di balik penangguhan itu ditolak. `resolve`, `dismiss`, dan `duplicate` tidak berlaku untuk banding (`409 ABUSE_REPORT_IS_APPEAL`), dan dua endpoint di atas hanya untuk banding (`409 ABUSE_REPORT_NOT_APPEAL`).

Detail banding membawa `appeal`: `appellant`, `decision`, `suspension` (alasan, waktu, admin yang menangguhkan, dan `automatic`), dan `suspended_by_you`. Bila yang terakhir `true`, Console memperingatkan bahwa sebaiknya maintainer lain yang memutuskan. Admin yang sama tetap boleh, karena bisa jadi tidak ada yang lain; audit event-nya mencatat `decider_suspended`, dan `decider_is_appellant` bila admin itu sendiri yang mengajukan banding.

Membuka penangguhan dari halaman proyek menutup bandingnya sebagai `lifted` tanpa pesan, dan menghapus proyek menutupnya sebagai `withdrawn`. Selama fitur ini menyala, pemberitahuan penangguhan dan pesan `PROJECT_SUSPENDED` menunjuk ke halaman proyek di Console untuk banding, dengan email sebagai cadangan.

## Antrean admin

Semua route ada di bawah `/api/v1/admin/abuse-reports` dan memakai gerbang admin yang sama dengan route admin lain, termasuk verifikasi dua langkah bila diwajibkan. Selain daftar dan hasil `suspend-owner-projects`, semuanya menjawab detail laporan.

| Endpoint | Isi |
| --- | --- |
| `GET /` | Filter `status`, `open`, `source`, `category`, `matched`, `project_id`, `search` (nomor atau host), berhalaman. `has_reporter_contact` hanya mengatakan ada atau tidak. |
| `POST /` | Mencatat laporan dari email atau temuan sendiri: `source` (`email`, `admin`), `category`, `target_url` atau `project_id`, `severity`, `description`, `reporter_email`, `reporter_name`. Menerima `Idempotency-Key`. Tidak mengirim email ke pelapor. |
| `GET /{report}` | Detail: pelapor, riwayat, pemilik beserta proyeknya, domain, bucket, Valkey, dan `reason_template` untuk disunting. |
| `POST /{report}/triage` | Mengambil laporan; opsional `category`, `severity`, `project_id`, `note`. Yang terakhir melakukan triage menjadi penanggung jawabnya. |
| `POST /{report}/notes` | Body `note`. Juga untuk laporan yang sudah ditutup. |
| `POST /{report}/resolve` | Body `note`. Menutup sebagai `actioned`. |
| `POST /{report}/dismiss` | Body `note`. Menutup sebagai `dismissed`. |
| `POST /{report}/duplicate` | Body `duplicate_of`, opsional `note`. |
| `POST /{report}/suspend-project` | Body `project_id` (proyek yang dilihat admin), `reason`, `Idempotency-Key`. Sama dengan `admin/projects/{project}/suspend`. |
| `POST /{report}/suspend-owner-projects` | Body `user_id`, `reason`, `Idempotency-Key`. Menangguhkan semua proyek di workspace yang dimiliki akun itu, termasuk tim yang juga punya owner lain. Jawabannya per proyek: `suspended`, `already_suspended`, atau `failed`; ulangi permintaannya untuk yang `failed`. Akunnya sendiri tidak ditangguhkan. |
| `POST /{report}/disable-domain` | Body `domain_id`, `reason`. Sama dengan `admin/custom-domains/{domain}/disable`; `404` selama custom domain mati. |
| `POST /{report}/lock-bucket` | Body `bucket_id`, `reason`. Membukanya lagi lewat `buckets:unlock` di server. |
| `POST /{report}/lock-valkey` | Body `valkey_id`, `reason`. Membukanya lagi lewat `valkeys:unlock` di server. |

Tindakan pada laporan `new` otomatis menjadikannya `triaging`. Menangguhkan proyek tidak menutup laporan; tutup dengan `resolve` setelah selesai.

| `code` | Status | Kapan | Konteks |
| --- | --- | --- | --- |
| `ABUSE_REPORT_CLOSED` | `409` | Laporan sudah ditutup, misalnya oleh admin lain. | `status` |
| `ABUSE_REPORT_NOT_MATCHED` | `409` | Laporan belum terhubung ke proyek, atau proyeknya sudah dihapus. | - |
| `ABUSE_REPORT_MATCH_CHANGED` | `409` | Laporan sudah dihubungkan ke proyek lain sejak dibuka admin. Permintaan ini tidak menjalankan apa pun; muat ulang laporannya, juga setelah retry. | - |
| `ABUSE_TARGET_STATE` | `409` | Domain, bucket, atau Valkey sudah dikunci atau dinonaktifkan, atau prosesnya masih berjalan. | `target_status` |
| `ABUSE_REASON_NAMES_REPORTER` | `422` | `reason` atau `message` memuat nama atau email pelapor. Dari banding, yang diperiksa adalah laporan di balik penangguhannya. | - |

## Memberi tahu maintainer

Laporan `new` berkategori phishing atau malware, temuan detektor, dan banding yang baru masuk, membuat pemeriksaan `abuse_reports` di [`platform:health`](PLATFORM_HEALTH.md#abuse_reports) menjadi `problem` sampai admin mengambilnya. Skrip alert di host membacanya tiap dua menit dan mengirim ke Telegram setelah dua hasil berturut-turut, jadi pesannya datang sekitar empat menit setelah laporan masuk. Yang keluar dari server hanya nomor, ID, kategori, sumber, dan slug proyek.

## Detektor

Dua detektor membuat laporan sendiri di antrean yang sama. Keduanya mati secara default dan hanya bekerja selama `SAKALA_ABUSE_REPORTS_ENABLED` menyala.

| Aturan (`evidence.rule`) | Kapan | Kategori | Tingkat |
| --- | --- | --- | --- |
| `scan_severe` | Minimal 300 pasangan alamat dan port di luar port web dalam satu menit, selama 3 menit berturut-turut. Satu menit boleh hilang atau tidak lengkap. | `scanning` | `high` |
| `scan_suspect` | Minimal 200 pasangan atau 100 alamat dalam satu menit, pada 2 dari 5 menit terakhir. Satu menit yang mencapai batas `scan_severe` juga cukup. | `scanning` | `medium` |
| `fanout_sustained` | Minimal 50 alamat per menit pada 27 dari 30 menit terakhir. Tidak dilaporkan terpisah bila proyeknya sudah dicurigai memindai. | `proxy` | `low` |
| `cpu_sustained` | Satu container memakai minimal 85 persen batas CPU-nya pada 55 dari 60 menit terakhir. | `mining` | `medium` bila tidak ada pengunjung selama jam itu, `low` bila ada |

Satu masalah yang masih berlangsung adalah satu laporan. Temuan berikutnya menambah `occurrences`, `last_seen_at`, dan buktinya, dan menaikkan `severity` hanya bila temuannya memburuk. Setelah laporannya ditutup:

- `dismiss` atau `duplicate`: temuan yang sama tidak dilaporkan lagi selama 7 hari.
- `resolve`: dilaporkan lagi bila polanya muncul dari menit-menit yang seluruhnya baru.
- Temuan yang lebih berat selalu dilaporkan.

### Koneksi keluar

Agent dengan capability `egress-watch` mengirim jumlah koneksi keluar baru per container tiap menit ([AGENT_API.md](AGENT_API.md)). API menjumlahkannya per proyek ke `workload_egress_minutes` dan menilainya setelah heartbeat tersimpan, jadi penilaian yang gagal tidak menggagalkan heartbeat. Alamat tujuan tidak pernah dikirim agent.

Agent tidak melihat koneksi yang ditolak firewall. Dengan batas laju `enforce` (10 per detik, burst 100, per container) yang terlihat paling banyak sekitar 600 koneksi per menit ditambah burst, jadi batas 1.000 pasangan per menit di rancangan awal tidak akan pernah tercapai. Karena itu `scan_severe` tidak melihat banyaknya koneksi, melainkan pasangan **di luar port 80, 443, dan 53** (`off_web_pairs`). Angka itu dihitung sebagai batas bawah: jumlah pasangan dikurangi semua koneksi yang mungkin menuju port tersebut. Perkiraan per menit:

| Aplikasi | Koneksi | Pasangan | `off_web_pairs` | Hasil |
| --- | --- | --- | --- | --- |
| `nmap` ke satu host, `enforce` | 600 | 300 sampai 600 | 300 sampai 600 | `scan_severe` setelah 3 menit; `scan_suspect` bila host-nya diam dan `nmap` mengulang tiap port |
| `nmap` ke satu host, `audit` | 6.120 | 2.048 (batas hitung) | lebih dari 2.000 | `scan_severe` setelah 3 menit |
| Mencari SSH terbuka di satu jaringan, `enforce` | 600 | 600 | 600 | `scan_severe` setelah 3 menit |
| `nmap` 1.000 port, `enforce` | 600, selesai dalam 2 menit | 600 | sekitar 600 | `scan_suspect` |
| Crawler 600 halaman di 25 situs | 660 | 30 | 0 | tidak ada |
| Pemeriksa tautan, 550 host | 600 | 551 | 0 | `scan_suspect`, admin yang menilai |
| Pengirim webhook ke 200 penerima, belasan di port khusus | 600 | 201 | di bawah 20 | `scan_suspect`, admin yang menilai |
| API dan database, koneksi baru tiap permintaan | 3.000 | 10 | 0 | tidak ada |

`off_web_pairs` sebuah proyek adalah angka tertinggi dari satu container, bukan jumlahnya, karena beberapa replika bisa menuju alamat yang sama. Jadi aplikasi yang tidak satu pun container-nya menghubungi 300 tujuan berbeda di luar port web dalam satu menit tidak bisa mencapai `scan_severe`, secepat apa pun koneksinya dan berapa pun replikanya.

Batasnya yang perlu diketahui admin:

- Pemindaian yang hanya menyasar port 80 atau 443 terlihat seperti crawler, jadi berhenti di `scan_suspect`. Pemindai yang sengaja mencampur koneksi web juga bisa menekan `off_web_pairs`.
- Agent hanya menyebut 5 port teratas, dan API menganggap port web yang mungkin tidak tersebut seramai port kelima. Akibatnya pemindaian 9 sampai 15 port yang dibagi rata di bawah `enforce` bisa terhitung 230 sampai 300 dan berhenti di `scan_suspect`.
- Pemindaian yang berhenti sejenak tiap dua menit, atau dibagi ke beberapa container, juga berhenti di `scan_suspect`.
- Aplikasi peer-to-peer (BitTorrent, WebRTC) dan FTP pasif dengan ratusan port acak bisa mencapai `scan_severe` walau tidak memindai.
- Semua angka adalah batas bawah. Event yang hilang atau menit yang tidak penuh tidak menggugurkan angka tinggi, tetapi menit seperti itu (diamati di bawah 45 detik, atau `lost_events` bukan 0) juga tidak dianggap bukti bahwa proyeknya tenang. Heartbeat tanpa data ini berarti tidak diketahui, bukan nol.
- Agent hanya melaporkan container dengan minimal 60 koneksi baru atau 20 alamat per menit, jadi batas yang disetel di bawah itu tidak berpengaruh. Batas `scan_severe` harus tetap jauh di bawah 600 selama batas lajunya 10 per detik.
- Selain `off_web_pairs`, angka beberapa container dijumlahkan, jadi tujuan yang sama dari dua replika dihitung dua kali dan bisa memicu `scan_suspect`.

### Penangguhan otomatis

Dengan `SAKALA_ABUSE_AUTO_SUSPEND_EGRESS` menyala, `scan_severe` langsung menangguhkan proyeknya. Hanya aturan itu; detektor CPU tidak pernah menangguhkan. Jalurnya sama dengan penangguhan oleh admin: pemilik mendapat notifikasi dan email dengan alasan tetap yang menyebut banding, dan proyeknya bisa dibanding seperti biasa. Audit event-nya memakai aktor `system` dengan ID `abuse:egress`, tanpa alamat IP. Laporannya menjadi `new` lagi walau sudah diambil admin, tanpa mengganti penanggung jawabnya, jadi maintainer selalu diberi tahu. Hal yang sama terjadi saat temuannya memburuk (`escalated`).

Setelah admin membuka penangguhan sebuah proyek, siapa pun yang menangguhkannya, penangguhan otomatis tidak berlaku untuk proyek itu selama 7 hari. Pemindaian yang berlanjut tetap masuk antrean sebagai laporan `high`.

### CPU

`abuse:detect-cpu` berjalan tiap 10 menit di atas `project_metric_minutes`, per container, dengan batas CPU deployment atau batas worker-nya sendiri. Deployment yang tidak mencatat batas tidak dinilai.

- **Build** berjalan di BuildKit, bukan di container proyek, jadi tidak terlihat. Begitu juga **release command dan job terjadwal**, yang tidak dikirim sebagai metrik.
- **Worker yang memang sibuk**, misalnya render video selama satu jam, terlihat sama dengan penambang. Karena itu detektor ini hanya melapor. Admin menilainya dan `dismiss` membuatnya diam 7 hari; container-nya tetap dibatasi kuotanya.

### Bukti di detail laporan

`GET admin/abuse-reports/{report}` membawa `evidence`, `null` untuk laporan dari orang:

| Field | Isi |
| --- | --- |
| `rule`, `severity` | Aturan terberat yang tercapai dan tingkat menurut detektor. `severity` laporannya bisa sudah diubah admin. |
| `thresholds` | Batas yang berlaku saat itu, termasuk `minutes`. |
| `peak` | Angka tertinggi per ukuran selama laporan terbuka. |
| `top_dst_ports` | Paling banyak 5 port tujuan di menit terakhir: `protocol`, `port`, `new_conns`. Hanya koneksi keluar. |
| `container`, `had_requests` | Container yang dinilai (`deployment_id`, `process`, `replica`, `cpu_limit_millis`) dan apakah ada pengunjung selama jam itu. Hanya CPU. |
| `minutes` | Paling banyak 60 menit terbaru, terlama dulu. Koneksi keluar: `ended_at`, `observed_seconds`, `lost_events`, `containers`, `new_conns`, `distinct_dst_ips`, `distinct_dst_pairs`, `distinct_dst_ports`, `off_web_pairs`, `distinct_capped`. CPU: `ended_at`, `cpu_percent_of_limit`. |

Riwayatnya punya jenis `detected` dan `escalated` (`metadata.rule`, `metadata.severity`), dan `project_suspended` dengan `metadata.automatic` untuk penangguhan otomatis. Di detail banding, `appeal.suspension.automatic` bernilai `true` dan `suspended_by` `null`.

## Data dan retensi

`abuse_reports` menyimpan laporannya dan `abuse_report_events` riwayatnya. Keputusan dibuat di bawah kunci baris laporan, yang selalu diambil **terakhir**, setelah user, workspace, kelas, node, resource terkelola, proyek, dan custom domain (`App\Services\Abuse\AbuseReportJournal`). Setiap tindakan admin juga menulis audit event `abuse_report.*` berisi ID dan kode saja; catatan admin tidak ikut karena bisa menyebut pelapor.

`abuse:prune` berjalan tiap hari, juga saat fiturnya mati, dan menghapus laporan 12 bulan setelah ditutup beserta riwayatnya, begitu juga banding 12 bulan setelah diputuskan. Yang masih terbuka tidak pernah dihapus, jadi setiap laporan perlu ditutup. Laporan di balik penangguhan yang bandingnya masih terbuka juga tetap ada.

`workload_egress_minutes` menyimpan jumlah koneksi keluar per proyek, node, dan menit selama 14 hari, tanpa alamat tujuan; `abuse:prune` menghapusnya juga saat fiturnya mati. Selama detektornya mati, data itu dibuang dari heartbeat dan tidak disimpan di mana pun, termasuk di `agent_nodes.metadata`. Angka yang masuk ke `evidence` sebuah laporan ikut masa simpan laporannya. Indeks unik parsial menjaga satu laporan detektor terbuka per proyek, sumber, dan kategori.

## Penghapusan akun dan ekspor data

- **Akun pemilik proyek dihapus.** Laporan tentang proyeknya tetap ada sampai masa simpannya habis, karena itu catatan keamanan platform. Tautan ke proyek menjadi kosong saat proyeknya di-purge; URL yang dilaporkan, `workspace_id`, serta slug proyek, nama domain, dan ID akun di riwayat tindakan tetap ada sampai laporannya dihapus.
- **Banding.** Banding untuk proyek workspace pribadi dan ruang kelas ditutup sebagai `withdrawn` saat akunnya dihapus, dan tulisannya dikosongkan. Banding untuk proyek yang masih dimiliki sebuah tim tetap milik tim itu, tanpa nama pengajunya.
- **Akun admin dihapus.** Laporan dan riwayatnya tetap ada tanpa nama admin itu.
- **Pelapor** tidak perlu punya akun. Permintaan menghapus nama dan emailnya ditangani lewat email dengan menyebut nomor laporannya. Belum ada perintah untuk itu; maintainer mengosongkan `reporter_name` dan `reporter_email` di database, serta isi laporan dan catatan yang menyebut pelapor.
- **Ekspor data akun** memuat `suspension_appeals`: banding yang dikirim akun itu, keputusannya, dan jawaban admin. Ia tidak memuat laporan tentang proyek akun itu, karena keberadaan dan isinya bisa mengungkap pelapor. Alasan penangguhan sudah bisa dibaca pemiliknya di proyek dan di notifikasi.
