# Configuration

Konfigurasi berasal dari environment dan dibaca melalui file di `config/`. Jangan memanggil `env()` dari application code.

## Aplikasi

- `APP_URL`: URL API.
- `SAKALA_CONSOLE_URL`: URL console first-party.
- `SAKALA_LANDING_URL`: situs publik yang menyajikan `/privasi` dan `/syarat` (default `https://sakala.dev`). Footer setiap email menautkan keduanya. Deployment self-hosted mengisinya dengan situsnya sendiri.
- `SAKALA_MAIL_LOGO_URL`: URL HTTPS absolut ke PNG logo di header setiap email (default `https://sakala.dev/email/sakala-logo@2x.png`). Gambarnya 280 x 118 px dan tampil 140 x 59 px. Deployment self-hosted boleh membiarkan default-nya atau mengarahkannya ke PNG sendiri dengan ukuran yang sama; detailnya di [Email](EMAIL.md#layout).
- `SAKALA_API_RATE_LIMIT`: request per menit per user untuk route API yang sudah login (default `240`, yaitu 4 request per detik). Satu halaman deployment yang memantau status, event, dan log memakai kira-kira 60 sampai 90 request per menit, jadi 60 sudah habis oleh dua tab, sedangkan 240 masih memberi ruang untuk beberapa tab.
- `SAKALA_API_GUEST_RATE_LIMIT`: request per menit per IP untuk route API tanpa login (default `60`). Limiter login, registrasi, email verifikasi, dan reset kata sandi berjalan terpisah di atasnya dan tidak berubah.
- `SAKALA_LOGIN_RATE_LIMIT`: percobaan login per menit berdasarkan email ternormalisasi dan IP.
- `SAKALA_REGISTER_RATE_LIMIT`: percobaan registrasi per menit berdasarkan IP (default `5`).
- `SAKALA_OAUTH_RATE_LIMIT`: request per menit per IP untuk browser OAuth route.
- `SAKALA_EMAIL_VERIFICATION_RATE_LIMIT`: request pengiriman ulang email verifikasi per menit berdasarkan email ternormalisasi dan IP (default `5`).
- `SAKALA_PASSWORD_RESET_RATE_LIMIT`: request lupa dan reset kata sandi per menit berdasarkan email ternormalisasi dan IP (default `5`).
- `SAKALA_ACCOUNT_SECURITY_RATE_LIMIT`: request ganti kata sandi dan email, serta membaca, menerima, dan menolak undangan workspace, per menit per user (default `5`, dihitung bersama).
- `SAKALA_INSPECTION_RATE_LIMIT`: permintaan inspeksi ulang per menit per user (default `5`).
- `SAKALA_PROJECT_WAKE_RATE_LIMIT`: permintaan bangun lewat endpoint publik per menit per IP pengunjung dan slug project (default `6`). Halaman tidur memintanya setiap kali dimuat ulang, yaitu tiap 3 detik, jadi sebagian besar permintaan itu memang dijawab `429` tanpa masalah. Lihat [Tidur Otomatis](API_CONVENTIONS.md#tidur-otomatis).
- `SAKALA_FEEDBACK_RATE_LIMIT`: pengiriman feedback per menit per user (berdasarkan IP bila belum login) (default `5`).
- `SAKALA_ACCOUNT_EXPORT_RATE_LIMIT`: ekspor data per jam per user (default `3`).
- `SAKALA_WORKSPACE_INVITATION_RATE_LIMIT`: undangan workspace per jam per user (default `20`), karena setiap undangan mengirim email ke alamat pilihan pengguna.
- `SAKALA_NOTIFICATION_UNSUBSCRIBE_RATE_LIMIT`: request per menit per IP ke tautan berhenti berlangganan email notifikasi (default `10`). Tautannya bertanda tangan, jadi batas ini hanya meredam percobaan beruntun.
- `SAKALA_EMAIL_LINK_CONFIRMATION_ENABLED`: tautan di email verifikasi dan ganti email membuka halaman Console dengan tombol, dan hanya tombol itu yang menerapkannya (default `false`: tautan langsung diterapkan saat dibuka). Nyalakan hanya bila Console sudah punya `/verify-email` dan `/confirm-email-change`. Lihat [Tombol Konfirmasi Tautan Email](AUTHENTICATION.md#tombol-konfirmasi-tautan-email).
- `SAKALA_EMAIL_LINK_RATE_LIMIT`: request per menit per IP ke tombol itu (default `60`, cukup untuk satu kelas yang mendaftar bersama di satu NAT kampus).
- `SAKALA_ACCOUNT_EXPORT_MAX_ITEMS`: isi maksimal per koleksi dalam satu ekspor (default `1000`).
- `SAKALA_OAUTH_REAUTHENTICATION_MINUTES`: berapa menit setelah login lewat provider akun tanpa kata sandi boleh menghapus akunnya (default `15`).
- `SAKALA_LEGAL_TERMS_VERSION`, `SAKALA_LEGAL_ACCEPTABLE_USE_VERSION`, `SAKALA_LEGAL_PRIVACY_NOTICE_VERSION`: versi terbaru setiap dokumen (default `syarat-v1`, `penggunaan-wajar-v1`, `privasi-v6`). Mengganti dua yang pertama meminta semua pengguna menyetujui ulang. Lihat [Persetujuan Dokumen](AUTHENTICATION.md#persetujuan-dokumen).
- `SAKALA_LEGAL_PRIVACY_NOTICE_EFFECTIVE_AT`, `SAKALA_LEGAL_PRIVACY_NOTICE_PREVIOUS_VERSION`: kapan versi terbaru pemberitahuan privasi mulai berlaku, sebagai waktu ISO 8601 dengan offset (default `2027-01-05T00:00:00+07:00`), dan versi yang berlaku sebelum itu (default `privasi-v5`). Sebelum waktu itu, API mencatat dan melaporkan versi sebelumnya. Kosongkan waktunya supaya versi terbaru langsung berlaku. Lihat [Versi yang terbit sebelum berlaku](AUTHENTICATION.md#versi-yang-terbit-sebelum-berlaku).
- `SAKALA_ABUSE_EMAIL`, `SAKALA_PRIVACY_EMAIL`: kontak yang disebut di pesan ke pengguna (default `abuse@sakala.dev`, `privacy@sakala.dev`). Deployment self-hosted mengganti keduanya.
- `SAKALA_CONTACT_EMAIL`: kontak umum di email perubahan Syarat Layanan dan Kebijakan Penggunaan Wajar (default `info@sakala.dev`, sama dengan di dokumennya). Perubahan Pemberitahuan Privasi tetap menyebut `SAKALA_PRIVACY_EMAIL`. Deployment self-hosted menggantinya juga.
- `SAKALA_NOTIFICATION_RETENTION_DAYS`: umur notifikasi in-app sebelum dihapus `notifications:prune` (default `90`).
- `SAKALA_NOTIFICATION_EMAIL_COALESCE_MINUTES`: email notifikasi untuk kabar yang sama (misalnya deployment gagal) di satu project dikirim paling banyak sekali dalam sekian menit per penerima (default `30`). Kabar di antaranya dihitung dan disebut di email berikutnya. `0` mengirim setiap kabar. Email ini hanya terkirim bila `sakala.email_delivery_enabled` aktif. Lihat [Email notifikasi](API_CONVENTIONS.md#email-notifikasi).
- `SAKALA_DELETED_PROJECT_RETENTION_DAYS`: berapa hari project yang dihapus disimpan sebelum `projects:purge-deleted` menghapusnya permanen (default `30`, minimal `1`). `GET /api/v1/app/pilot-limits` menyajikannya sebagai `deleted_project_retention_days`, jadi console tidak perlu menyimpan salinannya. Lihat [Menghapus Project](API_CONVENTIONS.md#menghapus-project).
- `SAKALA_PROJECT_IDLE_SLEEP_MINUTES`: berapa menit project yang berjalan boleh tanpa request sebelum `projects:sleep-idle` menidurkannya (default `0`, artinya mati). Nilai ini berlaku untuk workspace tanpa profil batas dan untuk profil yang `idle_sleep_minutes`-nya `null`; profil dengan nilai sendiri menang, termasuk `0` yang berarti workspace itu tidak pernah ditidurkan. Layanan hosted memakai `30` sesuai ADR-015, self-host bebas membiarkannya `0`. Hanya node dengan capability `idle-sleep` yang heartbeat terakhirnya membawa daftar trafik yang ikut. `GET /api/v1/app/pilot-limits` menyajikan nilai efektif workspace sebagai `project_idle_sleep_minutes`. Lihat [Tidur Otomatis](API_CONVENTIONS.md#tidur-otomatis).
- `SAKALA_DATABASE_DEFAULT_MAX_COUNT`: berapa database PostgreSQL terkelola yang boleh dimiliki satu workspace (default `2`). `SAKALA_DATABASE_DEFAULT_MAX_STORAGE_MB`: total ukuran database satu workspace dalam MB (default `512`). Keduanya berlaku untuk workspace tanpa profil batas, pribadi maupun tim, dan untuk profil yang `max_databases` atau `max_database_storage_mb`-nya `null`; profil dengan nilai sendiri menang. Nilai kosong memakai default. `0` berarti tidak boleh sama sekali, bukan tanpa batas: dengan `SAKALA_DATABASE_DEFAULT_MAX_COUNT=0` hanya workspace dengan profil yang mengizinkan yang bisa membuat database (cocok untuk self-host yang belum menyalakan komponen database), dan dengan penyimpanan `0` semua database workspace dikunci. Di 80% penyimpanan owner dan member diberi tahu, di 100% semua database workspace dikunci oleh `databases:enforce-storage-quota` (setiap menit). Database membutuhkan node agent dengan capability `managed-postgres`. Lihat [Database](API_CONVENTIONS.md#database).
- `SAKALA_DATABASE_EXPORTS_ENABLED`: menyalakan unduhan isi database untuk pemilik workspace (default `false`). Baru berlaku bila `SAKALA_TWO_FACTOR_ENABLED` juga menyala dan endpoint serta key di bawah terisi. Production menunggu versi pemberitahuan privasi yang menyebut ekspor ini. `SAKALA_DATABASE_EXPORTS_WORKSPACE_IDS`: ID workspace pilot, dipisah koma; kosong berarti semua. Lihat [Ekspor isi database](API_CONVENTIONS.md#ekspor-isi-database).
- `SAKALA_DATABASE_EXPORTS_ENDPOINT`, `SAKALA_DATABASE_EXPORTS_REGION` (kosong: `us-east-1`), `SAKALA_DATABASE_EXPORTS_ACCESS_KEY_ID`, dan `SAKALA_DATABASE_EXPORTS_SECRET_ACCESS_KEY`: object storage tempat bucket `x-database-exports`, dan key terbatas yang hanya bisa menulis, membaca, menghapus, dan membuat daftar di bucket itu. Endpoint harus sama dengan yang dilaporkan node database, dan terjangkau browser pengguna. Isi keempatnya lebih dulu daripada flag: penyapu dan `platform:health` memakainya juga saat fitur mati. Nama bucket tetap.
- `SAKALA_DATABASE_EXPORT_LIFETIME_HOURS` (default `24`): umur berkas sejak diminta. Aturan umur bucket menghapus objek setelah satu sampai dua hari, jadi nilai di atas 24 membuat berkas bisa hilang sebelum waktu yang dijanjikan Console; ubah aturan bucket lebih dulu. `SAKALA_DATABASE_EXPORT_MAX_DATABASE_MB` (default `1024`) dan `SAKALA_DATABASE_EXPORT_MAX_FILE_MB` (default `512`): database dan berkas terbesar. `SAKALA_DATABASE_EXPORT_BUCKET_QUOTA_MB` (default `1536`): kuota bucket di RustFS; samakan keduanya. API menguranginya dari kapasitas node saat menempatkan bucket pengguna. `SAKALA_DATABASE_EXPORT_MAX_PER_DATABASE` (default `3`) dan `SAKALA_DATABASE_EXPORT_MAX_PER_WORKSPACE` (default `5`): ekspor per 24 jam bergulir.
- `SAKALA_DATABASE_EXPORT_RATE_LIMIT` dan `SAKALA_DATABASE_EXPORT_LINK_RATE_LIMIT`: permintaan ekspor dan tautan per jam per akun (default `10` masing-masing), termasuk yang ditolak.
- `SAKALA_BUCKET_DEFAULT_MAX_COUNT`: berapa bucket S3 terkelola yang boleh dimiliki satu workspace (default `0`). `SAKALA_BUCKET_DEFAULT_MAX_STORAGE_MB`: total kuota yang boleh dicadangkan bucket satu workspace dalam MB (default `0`). Keduanya berlaku untuk workspace tanpa profil batas dan untuk profil yang `max_buckets` atau `max_bucket_storage_mb`-nya `null`. Default-nya `0` karena kuota bucket memakai disk nyata, jadi workspace dibuka satu per satu lewat profil batas. `0` penyimpanan menolak bucket baru dan kenaikan kuota, tetapi tidak mengecilkan bucket yang ada. `SAKALA_BUCKET_DEFAULT_QUOTA_MB`: kuota bucket yang dibuat tanpa `quota_mb` (default `256`), dibatasi sisa jatah workspace. Nilai kosong memakai default. Di 80 % kuota sebuah bucket owner dan member diberi tahu oleh `buckets:check-usage` (setiap menit); di 100 % node menolak upload. Bucket membutuhkan node agent dengan capability `managed-s3`. Lihat [Bucket](API_CONVENTIONS.md#bucket).
- `SAKALA_WORKERS_ENABLED`: menyalakan proses worker (ADR-022, default `false`). Selama mati, endpoint `processes` dijawab `404`, deployment tidak membawa `processes`, dan definisi yang tersimpan tidak mengubah `redeploy_required`. Butuh node agent dengan capability `worker-processes` (sakala-agent v0.18.0 atau lebih baru). Sebelum mematikannya lagi atau menurunkan API, redeploy proyek yang punya worker supaya container worker-nya berhenti. `SAKALA_WORKER_DEFAULT_MAX_CONTAINERS`: container worker yang boleh berjalan bersamaan di satu workspace (default `1`), untuk workspace tanpa profil batas dan profil yang `max_worker_containers`-nya `null`; container worker juga dihitung ke batas container berjalan. Lihat [Proses Worker](API_CONVENTIONS.md#proses-worker).
- `SAKALA_SCHEDULES_ENABLED`: menyalakan jadwal (ADR-022, default `false`). Selama mati, endpoint `schedules` dijawab `404` dan `schedules:dispatch` (setiap menit) tidak melakukan apa pun. Butuh node agent dengan capability `scheduled-jobs`. Default untuk workspace tanpa profil batas dan profil yang field-nya `null`: `SAKALA_SCHEDULE_DEFAULT_MAX_COUNT` (jadwal aktif, default `2`), `SAKALA_SCHEDULE_DEFAULT_MIN_INTERVAL_MINUTES` (jarak terpendek antar-slot, default `15`), dan `SAKALA_SCHEDULE_DEFAULT_MAX_CONCURRENT_RUNS` (run bersamaan, default `1`); nilai kosong memakai default. `SAKALA_SCHEDULE_START_DEADLINE_MINUTES`: berapa menit setelah slotnya sebuah run masih boleh dimulai sebelum dicatat `missed` (default `10`, atau interval jadwal bila lebih pendek). `SAKALA_SCHEDULE_RUNS_KEPT`: run yang disimpan per jadwal (default `100`). `SAKALA_SCHEDULE_PAUSE_AFTER_FAILURES`: kegagalan berturut-turut sebelum jadwal dijeda (default `10`). Lihat [Jadwal](API_CONVENTIONS.md#jadwal).
- `SAKALA_VALKEY_ENABLED`: menyalakan Valkey terkelola (ADR-023, default `false`). Selama mati, endpoint `valkeys` dijawab `404`, `DeployProject` dan `RunJob` tidak membawa `valkey`, tidak ada variabel `REDIS_*` yang di-inject, dan field Valkey di heartbeat diabaikan. Production tetap mati sampai versi pemberitahuan privasi yang mencakup Valkey berlaku. `SAKALA_VALKEY_DEFAULT_MAX_COUNT`: berapa store yang boleh dimiliki satu workspace (default `0`). `SAKALA_VALKEY_DEFAULT_MAX_MEMORY_MB`: jumlah `maxmemory` store satu workspace dalam MB (default `0`). Keduanya berlaku untuk workspace tanpa profil batas dan untuk profil yang `max_valkeys` atau `max_valkey_memory_mb`-nya `null`; nilai kosong memakai default. Default-nya `0` karena memori store dipakai terus, jadi workspace dibuka satu per satu lewat profil batas. Ukuran store `32`, `64`, atau `128` MB (default `64`). Di 80 % `maxmemory` owner dan member diberi tahu oleh `valkeys:check-usage` (setiap menit). Butuh node agent dengan capability `managed-valkey`; anggaran memori node (`SAKALA_VALKEY_TOTAL_MEMORY_MB`) diatur di agent. Lihat [Valkey](API_CONVENTIONS.md#valkey).
- `SAKALA_CUSTOM_DOMAINS_ENABLED`: menyalakan custom domain project (ADR-024, default `false`). Selama mati, endpoint `domains` dan admin `custom-domains` dijawab `404`, command agent tidak membawa `custom_domains`, tabel Edge tidak punya bagian custom, dan `custom-domains:check` (setiap menit) tidak melakukan apa-apa. Production tetap mati sampai versi pemberitahuan privasi yang menyebut Let's Encrypt berlaku. Butuh node agent dan Sakala Edge yang mengenal custom domain (capability `custom-domains`). `SAKALA_CUSTOM_DOMAIN_TARGET`: nama tujuan CNAME pengguna (kosong: `edge.<SAKALA_PROJECT_DEFAULT_DOMAIN>`); harus berupa record DNS yang me-resolve ke alamat Edge, karena apex diterima bila alamatnya sama dengan alamat nama ini. `SAKALA_CUSTOM_DOMAIN_DEFAULT_MAX_COUNT`: custom domain per workspace untuk workspace tanpa profil batas dan profil yang `max_custom_domains`-nya `null` (default `1`, `0` menutup fitur). `SAKALA_CUSTOM_DOMAIN_FORBIDDEN_ZONES`: zona yang tidak boleh menjadi custom domain, dipisah koma (default `sakala.app,sakala.dev,localhost`; domain project selalu ditolak); samakan dengan `SAKALA_CUSTOM_DOMAIN_FORBIDDEN_ZONES` di agent dan `SAKALA_EDGE_CUSTOM_DOMAIN_FORBIDDEN_ZONES` di Edge. `SAKALA_CUSTOM_DOMAIN_RESOLVERS`: resolver rekursif (alamat IP dipisah koma) untuk mencari nameserver domain dan me-resolve target (kosong: `/etc/resolv.conf`); record domain sendiri ditanyakan langsung ke nameserver otoritatifnya, jadi app node harus bisa keluar ke port 53 UDP dan TCP. Bila resolver ini atau nameserver itu tidak menjawab, pemeriksaan mencatat `dns_error` yang tidak dihitung: domain tidak diperingatkan atau dinonaktifkan karenanya, dan log `warning` per pemeriksaan bisa dipakai untuk alert (hitung `project_domain_id` yang berbeda, supaya satu zona pengguna yang rusak tidak terlihat seperti resolver mati). `SAKALA_CUSTOM_DOMAIN_DNS_TIMEOUT_SECONDS`: batas waktu satu pertanyaan DNS (default `3`). `SAKALA_CUSTOM_DOMAIN_CHECK_RATE_LIMIT`: "Periksa sekarang" per menit per domain (default `6`; per pengguna dua kalinya). `SAKALA_PUBLIC_SUFFIX_LIST_PATH`: file Public Suffix List (kosong: salinan di `resources/data`). Waktu pemeriksaan dalam menit, kosong memakai default: `SAKALA_CUSTOM_DOMAIN_PENDING_FAST_WINDOW_MINUTES` (`30`, klaim baru diperiksa setiap menit selama ini), `SAKALA_CUSTOM_DOMAIN_PENDING_INTERVAL_MINUTES` (`15`), `SAKALA_CUSTOM_DOMAIN_PENDING_EXPIRE_MINUTES` (`4320`, klaim menjadi `failed`), `SAKALA_CUSTOM_DOMAIN_RECHECK_MINUTES` (`360`), `SAKALA_CUSTOM_DOMAIN_WARN_AFTER_MINUTES` (`1440`, email peringatan), `SAKALA_CUSTOM_DOMAIN_DISABLE_AFTER_MINUTES` (`4320`; juga lama pemeriksaan inconclusive sebelum admin diberi tahu), `SAKALA_CUSTOM_DOMAIN_DISABLED_RECHECK_MINUTES` (`1440`), dan `SAKALA_CUSTOM_DOMAIN_REACTIVATION_WINDOW_MINUTES` (`43200`, 30 hari). Lihat [Custom Domain](CUSTOM_DOMAINS.md).
- `SAKALA_CAMPUS_VERIFICATION_ENABLED`: menyalakan verifikasi email kampus (ADR-025, default `false`). Selama mati, `auth/institution-verification` dan endpoint admin `institution-*` dijawab `404`, `institutions:sweep-verifications` (setiap jam) tidak melakukan apa-apa, dan profil yang sudah terpasang tetap. Sebelum menyalakan, jalankan `php artisan institutions:install-campus-profile`. Profil kampus memakai angka tetap (1 database, 256 MB, Valkey dan bucket 0), sehingga bisa lebih kecil dari batas akun biasa di instalasi ini, misalnya bawaan kode 2 database dan 512 MB saat `SAKALA_DATABASE_DEFAULT_*` tidak diisi. Perintah itu menolak memasang dalam keadaan seperti itu dan menyebut field yang turun; atur `SAKALA_DATABASE_DEFAULT_*` (atau `SAKALA_VALKEY_DEFAULT_*`, `SAKALA_BUCKET_DEFAULT_*`) supaya tidak lebih besar dari profil, atau pasang dengan `--force` lalu sesuaikan angka profil di halaman profil admin. `SAKALA_CAMPUS_EMAIL_SUFFIXES`: public suffix (`ac.id`) atau domain terdaftar (`kampus.ac.id`) yang diterima, dipisah koma; kosong (default) menolak semua alamat. `SAKALA_CAMPUS_EMAIL_BLOCKED_DOMAINS`: akhiran host yang ditolak selain blokir admin, dipisah koma. `SAKALA_CAMPUS_VERIFICATION_MAX_ACTIVE`: klaim `verified` dan `grace` yang boleh ada sekaligus di seluruh instalasi (kosong: `20`; staging `5`; `0` menutup pendaftaran baru). Batas kode, kosong memakai default: `SAKALA_CAMPUS_CODES_PER_USER_PER_HOUR` (`3` per akun per jam), `SAKALA_CAMPUS_CODES_PER_USER_ADDRESS_PER_DAY` (`3` per akun dan alamat per 24 jam), `SAKALA_CAMPUS_CODES_PER_ADDRESS_PER_DAY` (`10` email per kotak surat per 24 jam dari semua akun; lewat dari itu jawabannya tetap `202` tanpa email), `SAKALA_CAMPUS_CODES_PER_INSTITUTION_PER_HOUR` (`30`), `SAKALA_CAMPUS_CODES_PER_DAY` (`200`). Hanya akun dengan email akun terverifikasi yang bisa meminta kode. `SAKALA_CAMPUS_VERIFICATION_RATE_LIMIT`: request kirim kode, konfirmasi, dan lepas per menit per akun (default `10`). Lihat [Verifikasi Email Kampus](CAMPUS_VERIFICATION.md).
- `SAKALA_CAMPUS_SIGNUP_VERIFICATION_ENABLED`: akun baru dengan email dan kata sandi yang email akunnya alamat kampus langsung terverifikasi kampus saat tombol verifikasi email ditekan, tanpa kode (default `false`). Hanya berlaku bila `SAKALA_CAMPUS_VERIFICATION_ENABLED` dan `SAKALA_EMAIL_LINK_CONFIRMATION_ENABLED` juga menyala. Di sakala.app tetap mati sampai pemberitahuan privasi yang menjelaskannya (privasi-v7) berlaku.
- `SAKALA_LEARN_ENABLED`: menyalakan Sakala Learn (ADR-026, default `false`). Selama mati, endpoint kelas (`workspaces/{id}/classrooms`, `classrooms/*`, `classroom-invites/*`) dijawab `404`, termasuk staf, daftar peserta, CSV, undangan, penugasan, dan pengumpulan, dan `learn.enabled` di `GET app/pilot-limits` bernilai `false`. Tim hanya bisa menjadi host kelas lewat profil batas dengan `max_classrooms`. `SAKALA_CLASSROOM_DEFAULT_MAX_COUNT`: kelas per tim bila profilnya tidak mengisi `max_classrooms` (kosong: `0`). `SAKALA_CLASSROOM_DEFAULT_MAX_PARTICIPANTS`: peserta aktif per kelas bila profil host tidak mengisi `max_classroom_participants` (kosong: `10`). `SAKALA_CLASSROOM_DEFAULT_MAX_ACTIVE_CONTAINERS`: container yang boleh dijalankan semua ruang peserta satu kelas bersamaan bila profil host tidak mengisi `max_classroom_active_containers` (kosong: `3`; `0` berarti tidak ada container ruang peserta yang boleh berjalan). `SAKALA_CLASSROOM_DEFAULT_MAX_BUILDS_PER_HOUR`: build semua ruang peserta satu kelas per 60 menit bergulir bila profil host tidak mengisi `max_classroom_builds_per_hour` (kosong: `20`; `0` mematikan batas build kelas). Keduanya diperiksa setelah batas ruang peserta, juga saat `SAKALA_LEARN_ENABLED` mati, dan default-nya sengaja kecil untuk node 2 vCPU dan 4 GB; naikkan untuk mesin yang lebih besar. `SAKALA_CLASSROOM_JOIN_RATE_LIMIT`: bergabung lewat tautan kelas per menit per akun (default `10`). `SAKALA_CLASSROOM_INVITE_RATE_LIMIT`: membaca tautan kelas tanpa sesi (`GET public/classroom-invites/{token}`) per menit per IP (default `60`). `SAKALA_CLASSROOM_ROSTER_RATE_LIMIT`: pratinjau dan impor CSV serta kirim ulang dan cabut undangan per menit per akun (default `10`). `SAKALA_CLASSROOM_INVITE_EMAILS_PER_DAY`, `SAKALA_CLASSROOM_INVITE_EMAILS_PER_CLASS_PER_DAY`, dan `SAKALA_CLASSROOM_INVITE_EMAILS_PER_ADDRESS_PER_DAY`: batas harian email undangan kelas untuk seluruh instalasi, per kelas, dan per alamat (impor dan kirim ulang bersama) (kosong: `300`, `200`, `3`), terpisah dari kuota email reset kata sandi. `classrooms:prune-invitations` (per jam, juga saat fitur mati) menghapus undangan yang kedaluwarsa lebih dari 30 hari. Ruang peserta memakai default sendiri (2 proyek, 1 container, 256 MB, 500 milli CPU, 4 build per jam, tidur 10 menit, tanpa layanan terkelola), bukan default tim atau setelan global. `SAKALA_ASSIGNMENT_RECHECK_RATE_LIMIT`: "Periksa ulang" penugasan per proyek per menit (default `1`). `SAKALA_ASSIGNMENT_RECHECK_ROUND_RATE_LIMIT`: putaran "Periksa ulang" untuk semua peserta per kelas per 10 menit (default `1`). `SAKALA_LEARN_CHECK_QUEUE`: antrean cek penugasan (`RunAssignmentCheckJob`, default `default`). Satu cek bisa memegang worker sampai sekitar 10 detik, jadi hosted sebaiknya memakai `learn-checks` dengan worker `queue:work --queue=default,learn-checks` supaya email selalu didahulukan; mengubah perintah worker di compose deployment adalah pekerjaan terpisah. `classrooms:sweep` (per jam, juga saat fitur mati) menjalankan akhir kelas: pengingat, arsip, pengingat purge, purge, dan penghapusan ruang peserta yang dikeluarkan. `SAKALA_CLASSROOM_PURGE_PAUSED` (default `false`) adalah **tombol darurat**: selama `true`, penyapu tidak menghapus ruang peserta atau data peserta sama sekali (purge kelas dan ruang peserta yang dikeluarkan dilewati), mencatat peringatan di log setiap putaran, dan perintahnya menulis peringatan; pengingat dan arsip tetap berjalan. Dampaknya: data peserta disimpan lebih lama dari masa simpan yang sudah diberitahukan ke peserta (pemberitahuan privasi dan email pengingat), jadi pakai hanya untuk menghentikan penghapusan yang salah, catat alasannya, dan matikan lagi secepatnya; kelas yang `purge_at`-nya lewat selama jeda di-purge di putaran pertama setelah tombol dimatikan, tanpa pengingat tambahan. Lihat [Sakala Learn](LEARN.md).
- `SAKALA_PROJECT_MAX_BUILDS_PER_HOUR`: berapa deployment yang mem-build image yang boleh dibuat satu workspace dalam 60 menit terakhir (default `20`). Deployment yang memakai ulang image deployment aktif tidak dihitung (lihat [Redeploy tanpa build](API_CONVENTIONS.md#redeploy-tanpa-build)). Nilai kosong memakai default, `0` berarti tanpa batas. Nilai ini berlaku untuk workspace tanpa profil batas, pribadi maupun tim, dan untuk profil yang `max_builds_per_hour`-nya `null`; profil dengan nilai sendiri menang. Admin yang men-deploy tidak dibatasi. `GET /api/v1/app/pilot-limits` menyajikan nilai efektif workspace sebagai `quotas.max_builds_per_hour`. Lihat [Batas Workspace](API_CONVENTIONS.md#batas-workspace).
- `SAKALA_MAX_OWNED_TEAMS_PER_USER`: jumlah workspace tim yang boleh dimiliki satu user (default `2`). `users.max_owned_teams` menaikkannya per user.
- `SAKALA_WORKSPACE_INVITATION_TTL_HOURS`: masa berlaku undangan workspace dalam jam (default `168`).
- `SAKALA_WORKSPACE_INVITATION_RETENTION_HOURS`: berapa jam undangan, tertutup atau tidak, disimpan setelah masa berlakunya sebelum `workspaces:prune-invitations` menghapusnya (default `168`). Selama itu tautannya masih menjelaskan kenapa tidak berlaku. Lihat [Undangan](API_CONVENTIONS.md#undangan).
- `SAKALA_MAX_PROJECTS_PER_USER`, `SAKALA_MAX_ACTIVE_DEPLOYMENTS_PER_USER`, `SAKALA_MAX_CONTAINER_MEMORY_MB`, `SAKALA_MAX_CONTAINER_CPU_MILLIS`: batas workspace pribadi yang tidak punya profil batas. Namanya lebih tua dari workspace; artinya per workspace. `SAKALA_MAX_ACTIVE_CONTAINERS_PER_WORKSPACE` membatasi container berjalan, dan bila kosong sama dengan jumlah project, sehingga tidak pernah membatasi.
- `SAKALA_DEFAULT_CONTAINER_MEMORY_MB` (default `256`), `SAKALA_DEFAULT_CONTAINER_CPU_MILLIS` (default `500`), `SAKALA_DEFAULT_CONTAINER_PIDS_LIMIT` (default `128`): sumber daya default container project yang tidak punya profil batas. `SAKALA_MAX_CONTAINER_PIDS_LIMIT` (default `256`): batas atas jumlah proses (PID) per container.
- `SAKALA_TEAM_MAX_PROJECTS` (default `2`), `SAKALA_TEAM_MAX_ACTIVE_CONTAINERS` (default `2`), `SAKALA_TEAM_MAX_ACTIVE_DEPLOYMENTS` (default `1`): batas workspace tim tanpa profil batas. Sengaja kecil dan tidak mengikuti batas pribadi, supaya membuat tim tidak menggandakan kuota; nilai kosong memakai default ini. `SAKALA_TEAM_MAX_CONTAINER_MEMORY_MB` dan `SAKALA_TEAM_MAX_CONTAINER_CPU_MILLIS` yang kosong memakai batas pribadi. Lihat [Batas Workspace](API_CONVENTIONS.md#batas-workspace).
- `SAKALA_API_VERSION`: versi kontrak yang ditampilkan pada OpenAPI.
- `SCRAMBLE_ENABLED`: izinkan akses dokumentasi API di environment selain `local`.

`AUTH_VERIFICATION_EXPIRE` menentukan masa berlaku signed URL verifikasi email
dalam menit (default `60`).

- `SAKALA_PROJECT_DEFAULT_DOMAIN`: domain induk project. Project baru mendapat `<slug>.<domain induk>`. Default `sakala.app` (production hosted); staging hosted memakai `staging.sakala.app`, sehingga project staging menjadi `<slug>.staging.sakala.app`. Lokal memakai `run.sakala.localhost`. Domain ini sebaiknya registrable domain terpisah dari API dan Console (ADR-016), supaya aplikasi pengguna tidak se-site dengan Sakala. Nilai yang sama harus ada di `SAKALA_PROJECT_DOMAIN_SUFFIXES` agent, dan slug `staging` dicadangkan supaya tidak ada project production yang mengambil `staging.sakala.app`. Slug `s3` juga dicadangkan karena object storage terkelola (ADR-021) melayani S3 di `s3.<domain induk>`, dan site Caddy untuk nama itu menang atas wildcard project. Mengganti nilai ini hanya berlaku untuk project baru; project lama dipindah dengan [`projects:move-domain`](#memindah-domain-project).
- `SAKALA_PROJECT_URL_SCHEME`, `SAKALA_PROJECT_URL_PORT`: membentuk `public_url` project. Default `https` tanpa port; lingkungan lokal biasanya `http`, dan port diisi bila runtime tidak di 80 atau 443.
- `SAKALA_AVATAR_STORAGE`: `local` menyimpan foto profil di `storage/app/public` (perlu `php artisan storage:link`, sudah dijalankan `composer setup`). Default `s3` memakai bucket `AWS_*`. Bila penyimpanan tidak bisa dipakai, API menjawab `503 AVATAR_STORAGE_UNAVAILABLE`.
- `GITHUB_PUBLIC_API_TOKEN`: opsional, disarankan untuk produksi. Token GitHub baca-saja untuk repository publik. Tanpa token, GitHub membatasi 60 request per jam per IP server untuk semua user. Token ini hanya dikirim ke GitHub, tidak pernah ke agent, browser, atau log. Beri akses publik saja; API tetap menolak membaca repository private lewat alur URL publik. Bila GitHub menolak token ini (`401`, atau `403` karena kebijakan organisasi seperti batas umur fine-grained token 366 hari atau SAML SSO), pembacaan jatuh ke request anonim dan log mendapat warning berisi pesan GitHub. Pakai fine-grained token dengan masa berlaku paling lama 366 hari supaya organisasi seperti itu tetap mendapat kuota token.

`APP_LOCALE` menentukan bahasa pesan validasi, default `id`.

GitHub App harus berlangganan event `push` supaya `auto_deploy` bekerja, selain event `installation` yang sudah dipakai.

### Memindah Domain Project

`projects.default_domain` tersimpan per project dan dikirim ke agent saat deploy, jadi mengganti `SAKALA_PROJECT_DEFAULT_DOMAIN` tidak memindah project lama. Urutannya:

1. Tambahkan domain baru ke `SAKALA_PROJECT_DOMAIN_SUFFIXES` agent dan siapkan DNS, TLS, serta route edge untuk `*.<domain baru>`.
2. Ganti `SAKALA_PROJECT_DEFAULT_DOMAIN` ke domain baru, lalu buat ulang container API dan queue supaya project baru langsung memakainya.
3. Jalankan `php artisan projects:move-domain <lama> <baru>` di container API. Tanpa `--force` perintah ini hanya melapor: berapa project yang akan pindah (termasuk yang sudah dihapus tapi belum di-purge), berapa yang sudah di domain baru, project dengan domain yang bukan `<slug>.<lama>`, dan project yang slug-nya kini dicadangkan.
4. Periksa laporannya, lalu jalankan lagi dengan `--force`. Semua baris berubah dalam satu transaction, dan satu audit event `project.domains_moved` (aktor `system`, ID `projects:move-domain`) mencatat domain lama, domain baru, jumlahnya, serta ID project yang dibiarkan. Menjalankannya lagi aman: project yang sudah pindah dihitung, tidak diubah.
5. Deploy ulang setiap project yang pindah, termasuk yang sedang tidur. Node terus melayani domain lama sampai project dideploy ulang, karena wake dan restart memakai domain yang tersimpan di container.

Project dengan domain yang bukan `<slug>.<lama>` tidak pernah diubah, termasuk yang berada di bawah domain lama dengan label tambahan. Bila salah satu domain baru sudah dipakai project lain, tidak ada yang berubah dan perintah gagal.

```bash
php artisan projects:move-domain run.sakala.dev sakala.app
php artisan projects:move-domain run.sakala.dev sakala.app --force
```

## Agent

- `SAKALA_AGENT_COMMAND_BATCH_SIZE`: jumlah maksimum command per response polling.
- `SAKALA_AGENT_SUPPORTED_PROTOCOL_VERSIONS`: daftar protocol revision (dipisah koma) yang boleh menerima command; default `4`. Node dengan revisi lain tetap dapat heartbeat tetapi tidak dijadwalkan.
- `SAKALA_AGENT_OFFLINE_AFTER_SECONDS`: node yang heartbeat terakhirnya lebih lama dari ini tidak dipilih sebagai target command baru dan ditandai `offline` oleh `agent:mark-offline-nodes`; default `60`.
- `SAKALA_AGENT_LEASE_GRACE_SECONDS`: ditambahkan ke `command_timeout_seconds` saat claim untuk membentuk lease command; setelah lewat, `agent:expire-commands` menutup command dan deployment terkait. Default `60`.

Region dan alamat Edge sebuah node dilaporkan agent lewat heartbeat (lihat [Agent API](AGENT_API.md#heartbeat)). Admin bisa menimpanya per node, dan nilai admin selalu menang:

- `php artisan agent:node-region {node} {region} --reason=...` atau `--clear`;
- `php artisan agent:node-edge-address {node} {host:port} --reason=...` atau `--clear`.

`{node}` adalah ID node, agent ID, atau nama unik. Keduanya mencatat audit event.

## Sakala Edge

- `SAKALA_EDGE_ROUTES_CACHE_SECONDS`: berapa detik `GET /api/edge/v1/routes` memakai ulang tabel route yang sudah disusun; sekaligus batas basinya route. Default `5`, `0` menyusun ulang di setiap request.
- `SAKALA_EDGE_RATE_LIMIT`: request per menit per alamat klien ke route Edge, dihitung sebelum autentikasi. Default `120`.
- `SAKALA_EDGE_STALE_AFTER_SECONDS`: berapa detik sebuah Edge boleh tidak mengambil tabel route, melaporkan status selain `ok`, atau tertinggal revisi sebelum `edge:check-health` mengirim email ke semua admin. Default `300`; kosong juga berarti default, dan nilai di bawah `1` dibulatkan ke `1`. Lihat [Pemantauan](EDGE_API.md#pemantauan).
- Token setiap instance Edge dibuat dengan `php artisan edge:token {name} --reason=...`, yang mencetak `SAKALA_EDGE_TOKEN=...` sekali. Jalankan lagi untuk mengganti token, atau dengan `--revoke` untuk mencabutnya. Kontraknya ada di [EDGE_API.md](EDGE_API.md).

## Deployments

- `SAKALA_DEPLOYMENT_INSPECTION_WAIT_SECONDS`: berapa lama deployment yang dibuat saat inspeksi project masih berjalan (dan port belum diisi) menunggu inspeksi itu sebelum gagal dengan `inspection_timeout`. Default `900`, paling kecil `60`. Inspeksi biasanya selesai dalam kurang dari satu menit, tetapi bisa antre di belakang build pada node yang sibuk.
- `SAKALA_SIMULATE_DEPLOYMENTS`: `true` menjalankan `SimulatedDeploymentJob` yang memalsukan lifecycle deployment tanpa runtime node — hanya untuk pengembangan console lokal. Default `false`; jangan aktifkan bila ada agent yang terhubung karena keduanya akan menggerakkan record deployment yang sama.
- `SAKALA_BUILD_TIMEOUT_SECONDS` (default `600`), `SAKALA_START_TIMEOUT_SECONDS` (default `120`), `SAKALA_COMMAND_TIMEOUT_SECONDS` (default `900`): batas waktu dalam detik untuk tahap build, start, dan pelaksanaan command deployment.

## Situs statis tanpa container

`SAKALA_STATIC_FILES_ENABLED` (default `false`): `true` membuat setiap `DeployProject` ke node ber-capability `static-files` membawa `static_files: true`, sehingga node boleh menyajikan situs statis Railpack dari router-nya tanpa container. Mati berarti payload dan perilaku sama dengan sebelumnya. Aturan dan jawaban API-nya ada di [API Conventions](API_CONVENTIONS.md#situs-statis-tanpa-container).

Urutan menyalakan: mount router dan env agent dulu (`sakala-deployment` README, "Static sites without a container"), pastikan node mengiklankan `static-files`, baru flag ini. Situs yang sudah berjalan sebagai container pindah pada deploy berikutnya, atau sekaligus:

```bash
php artisan projects:serve-static-files --dry-run   # daftar kandidat, tidak mengubah apa pun
php artisan projects:serve-static-files --force     # deploy ulang kandidat
php artisan projects:serve-static-files --force --project=<slug-atau-id>
```

Kandidatnya project `active` yang `running` atau `sleeping`, deployment aktifnya `succeeded` sebagai container di node `static-files`, tanpa worker dan release command, yang menurut inspeksi disajikan Railpack sebagai file statis, dan tidak sedang di-deploy. Setiap kandidat di-deploy ulang dengan commit dan pengaturan yang tercatat di deployment aktifnya (`trigger: system`, atas nama yang men-deploy versi itu, atau pembuat project), sehingga node ber-`image-reuse` memakai ulang image-nya tanpa build. Semua batas kuota berlaku; yang tidak bisa dimulai dilaporkan dengan alasannya. Node tetap yang memutuskan: situs yang tidak lolos tetap container, dan deployment live yang sudah ditolak node (event `deployment.static_files.skipped`) atau yang dibuat perintah ini sendiri tidak dipilih lagi, jadi menjalankan perintah berulang kali tidak men-deploy ulang situs yang memang tidak bisa. Redeploy yang gagal membiarkan versi lama live, dan run berikutnya mencobanya lagi dengan idempotency key baru (`serve-static-files:<deployment live>:<percobaan>`). Perintah ini menolak berjalan selama flag mati.

Mematikan atau menurunkan agent: set flag ke `false`, lalu deploy ulang setiap project yang `serving_mode`-nya `files` supaya kembali menjadi container, sebelum agent diturunkan ke versi tanpa `static-files` (agent lama tidak mengenal route `(files)`). Daftarnya:

```sql
SELECT p.slug FROM projects p JOIN deployments d ON d.id = p.active_deployment_id WHERE d.serving_mode = 'files';
```

## Agent Reporting dan Log Retention

- `SAKALA_LOG_MAX_LINE_LENGTH`: batas panjang satu message dalam byte.
- `SAKALA_LOG_MAX_BATCH_LINES`: jumlah maksimum item dalam satu report.
- `SAKALA_LOG_MAX_TOTAL_BYTES`: budget kumulatif message log per command.
- `SAKALA_LOG_MAX_REQUEST_BYTES`: batas ukuran body setiap request report, terpisah dari budget kumulatif.
- `SAKALA_LOG_RETENTION_DAYS`: durasi retensi log pilot dalam hari (default: `7`). Lihat [Pilot Log Retention Policy](LOG_RETENTION.md). Cleanup otomatis berjalan melalui scheduler harian ketika runtime menjalankan Laravel scheduler.
- `SAKALA_RUNTIME_LOG_SEARCH_ENABLED`: menyalakan pencarian log runtime (default `false`). Selama mati, `GET app/projects/{project}/runtime-logs` dijawab `404`, budget dan retensi log persis seperti sebelumnya, dan `DeployProject` tidak membawa `log_bounds.runtime_max_bytes_per_day`; kolom `deployment_logs.project_id` dan `runtime` tetap diisi. Saat menyala, baris runtime memakai budget harian project dan retensi bergulir per baris. Production tetap mati sampai versi pemberitahuan privasi yang memuatnya berlaku. Lihat [Log Runtime](API_CONVENTIONS.md#log-runtime). **Mematikan lagi setelah sempat menyala:** deployment yang dibuat selama flag menyala tetap membawa `log_bounds.runtime_max_bytes_per_day` di payload-nya, jadi follower agent ber-`runtime-log-window` tetap mengirim tanpa batas seumur command, sementara API (flag mati) kembali menghitung baris runtime-nya ke budget command 10 MB. Begitu budget itu habis, API menjawab `422` dan follower berhenti mengirim untuk deployment itu sampai di-deploy ulang. Setelah mematikan flag, deploy ulang project yang perlu log runtime-nya tetap mengalir; deployment baru tidak membawa field itu dan berperilaku seperti sebelum fitur ini.
- `SAKALA_RUNTIME_LOG_DAILY_BYTES`: byte log runtime yang boleh disimpan satu project per hari UTC (default `4194304`, 4 MB). Baris di atasnya diterima lalu dibuang, dengan satu baris pemberitahuan per hari.
- `SAKALA_LOG_SEARCH_TIMEOUT_MS`: `statement_timeout` satu pencarian log runtime di PostgreSQL dalam milidetik (default `5000`). Pencarian yang lebih lama dijawab `422 LOG_SEARCH_TOO_BROAD`.
- `SAKALA_LOG_SEARCH_RATE_LIMIT`: pencarian log runtime per menit per user (default `30`).
- `SAKALA_UPTIME_ALERTS_ENABLED`: menyalakan notifikasi uptime (default `false`). Selama mati, `metadata.workloads.probes` di heartbeat divalidasi lalu diabaikan, `GET app/projects/{project}/uptime` dijawab `404`, dan `uptime:sweep` (setiap menit) tidak melakukan apa-apa. Butuh agent dengan capability `workload-probes` (`SAKALA_WORKLOAD_PROBE_INTERVAL_SECONDS` di agent; staging 60). Production tetap mati sampai versi pemberitahuan privasi yang memuatnya berlaku. Lihat [Uptime](API_CONVENTIONS.md#uptime).
- `SAKALA_UPTIME_FAILURES_BEFORE_ALERT` (default `3`) dan `SAKALA_UPTIME_SUCCESSES_BEFORE_RECOVERY` (default `2`): pemeriksaan gagal berturut-turut sebelum aplikasi dianggap tidak menjawab, dan pemeriksaan berhasil berturut-turut sebelum dianggap menjawab lagi. Kosong berarti default.
- `SAKALA_UPTIME_INCIDENT_RETENTION_DAYS`: berapa hari insiden uptime yang sudah berakhir disimpan sebelum `uptime:prune` (harian, juga saat fitur mati) menghapusnya (default `30`).
- `SAKALA_UPTIME_STALE_AFTER_SECONDS`: berapa detik tanpa pemeriksaan sebelum project tidak lagi dipantau dan insiden terbukanya ditutup tanpa email (default `300`; untuk status `up` ditambah 300 detik, karena waktunya ditulis paling sering setiap 5 menit). Nilainya harus sedikitnya 2,5 kali `SAKALA_WORKLOAD_PROBE_INTERVAL_SECONDS` di agent, supaya satu putaran yang terlambat atau terlewat tidak menghentikan pemantauan. Interval agent paling besar 120 detik, jadi API menaikkan nilai di bawah `300` menjadi `300`.
- `SAKALA_USAGE_SIGNALS_RETENTION_DAYS`: umur sinyal penggunaan (usage signals) dalam hari sebelum dihapus (default `30`).
- `SAKALA_USAGE_SIGNALS_REPEAT_FAILURE_THRESHOLD`: jumlah kegagalan build runtime (`runtime_build_failed`) untuk project yang sama dalam satu jendela pengumpulan sebelum sinyal kegagalan berulang dicatat (default `3`).
- `SAKALA_METRICS_MINUTE_RETENTION_HOURS`: berapa jam baris metrik project per menit disimpan sebelum `projects:roll-up-metrics` menghapusnya (default `24`, paling kecil `2` karena rollup butuh jam sebelumnya). Range `1h`, `6h`, dan `24h` dibaca dari baris ini, jadi nilai di bawah 24 membuat awal range `24h` kosong. Lihat [Metrik](API_CONVENTIONS.md#metrik).
- `SAKALA_METRICS_HOURLY_RETENTION_DAYS`: berapa hari rollup metrik per jam disimpan (default `30`, paling kecil `1`). Range `7d` dan `30d` dibaca dari baris ini. Metering menghitung ulang sebuah hari sampai tiga hari kemudian dan butuh baris ini, jadi jangan di bawah `5` selama metering menyala.
- `SAKALA_USAGE_METERING_ENABLED`: menyalakan pencatatan pemakaian harian per project dan workspace (default `false`). Selama mati, heartbeat, `usage:snapshot-storage`, dan `usage:meter` tidak mencatat apa pun, hari yang lewat tidak dihitung belakangan, dan endpoint pemakaian menjawab `404`. Production tetap mati sampai pemberitahuan privasi yang memuatnya (`privasi-v6`) berlaku. Setel `SAKALA_METRICS_INTERVAL_SECONDS=30` di agent sebelum menyalakannya. Lihat [Metering Pemakaian](USAGE_METERING.md).
- `SAKALA_USAGE_RETENTION_MONTHS`: berapa bulan pemakaian harian dan sampel di baliknya disimpan sebelum `usage:prune` (harian, juga saat metering mati) menghapusnya (default `13`, paling kecil `1`).

- `SAKALA_QUOTA_NOTICES_ENABLED`: memberi tahu pemilik dan anggota workspace saat sebuah kuota hampir atau sudah habis (default `false`), lewat `quotas:check` tiap 15 menit. Tidak membaca data metering, jadi tidak bergantung pada `SAKALA_USAGE_METERING_ENABLED`. Production tetap mati sampai pemberitahuan privasi yang memuatnya (`privasi-v6`) berlaku. Pemeriksaan pertama setelah dinyalakan tidak mengirim apa pun. Lihat [Pemberitahuan kuota](API_CONVENTIONS.md#pemberitahuan-kuota).
- `SAKALA_ABUSE_REPORTS_ENABLED`: menyalakan formulir laporan penyalahgunaan publik, antrean admin, dan banding atas penangguhan (default `false`). Selama mati, semua route-nya `404` dan tidak ada yang disimpan. Production menyalakannya hanya setelah `privasi-v7` dan `penggunaan-wajar-v2` berlaku. Lihat [ABUSE.md](ABUSE.md).
- `TURNSTILE_SECRET_KEY`: secret Cloudflare Turnstile untuk formulir itu, pasangan site key di landing. Tanpa nilai yang benar, setiap laporan publik ditolak dengan `error=unavailable`.
- `SAKALA_ABUSE_REPORT_RATE_LIMIT`: laporan publik per jam per alamat IP (default 5).
- `SAKALA_SUSPENSION_APPEAL_RATE_LIMIT`: banding per jam per akun (default 10).
- `SAKALA_ABUSE_EGRESS_DETECTION_ENABLED`: menyimpan jumlah koneksi keluar per proyek dan menit dari node ber-capability `egress-watch` selama 14 hari, dan melaporkan pola pemindaian atau proxy ([ABUSE.md](ABUSE.md#detektor), default `false`). Butuh `SAKALA_ABUSE_REPORTS_ENABLED`. Selama mati, datanya dibuang. Di production baru boleh menyala setelah `privasi-v7` dan `penggunaan-wajar-v2` berlaku.
- `SAKALA_ABUSE_AUTO_SUSPEND_EGRESS`: menangguhkan otomatis proyek yang memindai (`scan_severe`, default `false`). Butuh flag di atas. Nyalakan setelah laporannya terbukti tepat.
- `SAKALA_ABUSE_EGRESS_SUSPECT_PAIRS` (default `200`) dan `SAKALA_ABUSE_EGRESS_SUSPECT_IPS` (default `100`): pasangan alamat dan port, atau alamat, per menit untuk `scan_suspect`.
- `SAKALA_ABUSE_EGRESS_SEVERE_PAIRS`: pasangan di luar port 80, 443, dan 53 per menit untuk `scan_severe` (default `300`). Harus di bawah batas laju koneksi node per menit (600 secara default), atau tidak pernah tercapai.
- `SAKALA_ABUSE_EGRESS_FANOUT_IPS`: alamat per menit untuk `fanout_sustained` (default `50`).
- `SAKALA_ABUSE_CPU_DETECTION_ENABLED`: melaporkan container yang selama satu jam berada di batas CPU-nya (default `false`). Butuh `SAKALA_ABUSE_REPORTS_ENABLED`.
- `SAKALA_ABUSE_CPU_PERCENT` (default `85`, paling tinggi 100) dan `SAKALA_ABUSE_CPU_MINUTES` (default `55`, paling tinggi 60): persen dari batas CPU, dan berapa dari 60 menit terakhir. Nilai kosong atau tidak masuk akal di semua batas detektor berarti default.

## Database dan Infrastruktur

- `DB_*`: koneksi PostgreSQL. `DB_TIMEZONE` (default `UTC`) mengunci timezone sesi PostgreSQL; control plane menyimpan dan mengembalikan UTC apa pun timezone server database.
- `REDIS_*`: cache dan scaling Reverb. Runtime lokal memakai Valkey (`REDIS_HOST=valkey`, port `FORWARD_VALKEY_PORT`); Valkey kompatibel protokol Redis sehingga client `phpredis` dan konfigurasi `redis` Laravel tidak berubah.
- `CACHE_STORE`: cache store default yang juga dipakai Laravel scheduler untuk mutex `withoutOverlapping`/`onOneServer`. Gunakan store yang mendukung lock dan dibagi bersama (Valkey/Redis pada deployment multi-instance).
- `QUEUE_CONNECTION`: queue driver; local default memakai database.
- `MAIL_*`: Mailpit pada local runtime.
- `SAKALA_EMAIL_DELIVERY_ENABLED`: apakah email benar-benar bisa sampai ke pengguna. Bila kosong atau tidak diset, nilainya `true` untuk mailer selain `log` dan `array`, dan `false` untuk keduanya. Lihat "Pengiriman email".

Flow registrasi dan pengiriman ulang email verifikasi menggunakan queue
asynchronous setelah transaksi commit. Production wajib menggunakan
`QUEUE_CONNECTION=database` atau `QUEUE_CONNECTION=redis`, menjalankan
`php artisan queue:work` sebagai worker yang selalu aktif, dan mengisi
`MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`,
`MAIL_FROM_ADDRESS`, serta `MAIL_FROM_NAME` sesuai mailer/provider yang
digunakan. Jangan menggunakan `QUEUE_CONNECTION=sync` untuk flow email
verifikasi.

## Pengiriman email

`config('sakala.email_delivery_enabled')` adalah satu-satunya sumber kebenaran untuk ketersediaan email. Saat nilainya `false`, API menjawab `503 EMAIL_DELIVERY_UNAVAILABLE` pada registrasi, lupa kata sandi, kirim ulang verifikasi, dan ganti email, lalu Console menyembunyikan pilihan itu lewat `GET /api/v1/auth/options`. Login dengan kata sandi untuk akun yang sudah terverifikasi tetap berjalan.

Staging dan production yang memakai `MAIL_MAILER=log` tidak mengirim apa pun, jadi fitur itu mati dengan sendirinya. Untuk menyalakannya, cukup isi env berikut lalu buat ulang container API dan queue worker, tanpa perubahan kode:

| Env | Isi |
| --- | --- |
| `MAIL_MAILER` | `smtp`. Nilai ini sudah membuat flag menjadi `true`. |
| `MAIL_HOST`, `MAIL_PORT` | Host dan port SMTP dari provider, biasanya port `587`. |
| `MAIL_USERNAME`, `MAIL_PASSWORD` | Credential SMTP dari provider. Simpan sebagai secret. |
| `MAIL_SCHEME` | Kosongkan untuk STARTTLS di port `587`, atau `smtps` untuk port `465`. |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | Alamat dan nama pengirim. Nama pengirim default-nya `Sakala` dan tidak mengikuti `APP_NAME`. |

Tampilan, isi, dan cara melihat pratinjau setiap email ada di [Email](EMAIL.md).

Domain pada `MAIL_FROM_ADDRESS` wajib punya SPF dan DKIM yang mengizinkan provider tersebut. Tanpa keduanya, email kemungkinan besar masuk spam atau ditolak. Queue worker juga harus berjalan, karena email dikirim lewat queue.

Local development memakai `MAIL_MAILER=log` dengan sengaja dan membaca tautan dari `storage/logs/laravel.log`, sehingga `.env.example` mengisi `SAKALA_EMAIL_DELIVERY_ENABLED=true`. File `.env` lokal yang dibuat sebelum variabel ini ada perlu menambahkan baris yang sama; tanpa itu registrasi lokal menjawab `503`. Environment `testing` mengisinya di `phpunit.xml`.

Nilai `false` tidak mematikan mailer. Email yang sudah terlanjur antre, misalnya pemberitahuan ke alamat lama saat tautan ganti email dibuka, tetap diproses oleh mailer yang aktif.

## Reverse Proxy

API selalu berada di belakang rantai proxy (`Cloudflare -> host Caddy -> nginx -> PHP-FPM`). `bootstrap/app.php` mempercayai loopback dan private range sebagai hop internal, sehingga `request()->ip()` mengembalikan alamat client sebenarnya dari `X-Forwarded-For`.

Tanpa ini, seluruh request terlihat berasal dari hop internal terakhir: rate limiter per-IP pada login, registrasi, OAuth, dan verifikasi email akan membatasi semua user sebagai satu IP, dan audit log kehilangan asal request.

Edge wajib menormalkan `X-Forwarded-For` menjadi satu alamat client. Bila edge meneruskan rantai penuh (`client, cloudflare`), hop terakhir yang tidak dipercaya adalah IP Cloudflare dan nilai itulah yang akan terbaca sebagai client. Konfigurasi edge ada di `sakala-deployment`.

## Browser Authentication

- `SESSION_COOKIE`: nama cookie session. Production dan staging memakai `__Host-sakala-api-session`, yang hanya diterima browser lewat HTTPS. Nama ini memaksa `Secure`, `Path=/`, dan tanpa `Domain`, apa pun isi env lain. Lokal berjalan di HTTP, jadi memakai `sakala-api-session`.
- `SESSION_DOMAIN`: kosongkan. Cookie session host-only di host API. Domain yang mencakup `SAKALA_PROJECT_DEFAULT_DOMAIN` selalu diabaikan untuk cookie session, supaya cookie itu tidak terkirim ke aplikasi pengguna walaupun env lama masih mengisinya. Di hosted Sakala aplikasi pengguna ada di `sakala.app`, jadi `.sakala.dev` tidak lagi mencakupnya; penjagaan ini tetap berlaku untuk instalasi self-host yang menaruh aplikasi pengguna di bawah domain API-nya.
- `SAKALA_XSRF_COOKIE_DOMAIN`: domain untuk `XSRF-TOKEN` saja, misalnya `.sakala.dev`. Console membaca cookie ini lewat JavaScript dari host lain, jadi cookie ini perlu parent domain. Bila kosong, nilainya mengikuti `SESSION_DOMAIN`.
- `SESSION_SECURE_COOKIE`: `true` di HTTPS. `__Host-` selalu `Secure`.
- `SANCTUM_STATEFUL_DOMAINS`: host/port console dan API yang dianggap first-party. Jangan pernah memakai wildcard yang mencakup `SAKALA_PROJECT_DEFAULT_DOMAIN`: daftar ini adalah batas yang memisahkan Console dari aplikasi pengguna.
- `SANCTUM_TOKEN_PREFIX` (default `skl_pat_`): prefix personal access token, supaya token yang bocor ke repository dikenali secret scanning. Jangan dikosongkan. Hanya jalur `/api/token/v1` yang menerima token (lihat [Token API](#token-api)).
- `CORS_ALLOWED_ORIGINS`: daftar origin console dipisahkan koma.

Alasan dan batas keamanannya ada di [Autentikasi](AUTHENTICATION.md#cookie-dan-aplikasi-pengguna).

Untuk Sanctum SPA session, `CORS_ALLOWED_ORIGINS` harus berisi origin Console
secara eksplisit dan tidak boleh menggunakan wildcard. Console harus mengirim
request dengan credentials agar cookie session dan CSRF dapat dipakai.

## Verifikasi dua langkah

Kode dari aplikasi autentikator saat masuk. Aturannya ada di [Authentication](AUTHENTICATION.md#verifikasi-dua-langkah).

- `SAKALA_TWO_FACTOR_ENABLED` (default `false`): membuka pendaftaran, dan sejak itu mewajibkannya bagi admin: route admin menjawab `403 TWO_FACTOR_REQUIRED_FOR_ADMIN` sampai admin itu mendaftar. Kewajiban yang dipasang owner tim juga hanya ditegakkan selama menyala ([Wajib di tim](AUTHENTICATION.md#wajib-di-tim)). Ikuti [Menyalakan di production](AUTHENTICATION.md#menyalakan-di-production). Selama mati, tidak ada akun yang bisa mendaftar, tetapi akun yang sudah mendaftar tetap diminta kode saat masuk dan tetap bisa mematikannya sendiri. Nyalakan hanya bersama Console yang mengenal jawaban `202` dari `POST auth/login` dan halaman `/login/verifikasi`: Console lama akan menganggap login itu berhasil. Setelah ada akun yang mendaftar, jangan kembali ke rilis API sebelum fitur ini: rilis itu tidak mengenal langkah kedua dan menerima kata sandi saja.
- `SAKALA_TWO_FACTOR_CHALLENGE_RATE_LIMIT` (default `5`): kode saat masuk per menit per akun.
- `SAKALA_TWO_FACTOR_CHALLENGE_IP_RATE_LIMIT` (default `20`): kode saat masuk per menit per IP, untuk semua akun. Satu kelas di balik satu NAT kampus berbagi batas ini.
- `SAKALA_TWO_FACTOR_FAILURE_LIMIT` (default `30`): kode salah per jam per akun, saat masuk dan saat konfirmasi ulang.
- `SAKALA_TWO_FACTOR_ENROL_RATE_LIMIT` (default `10`): kode konfirmasi pendaftaran per menit per akun.
- `SAKALA_TWO_FACTOR_SETTINGS_RATE_LIMIT` (default `10`): mendaftar, membuat ulang kode cadangan, dan mematikan, per menit per akun, dihitung bersama.
- `SAKALA_REAUTHENTICATION_MINUTES` (default `15`): lama satu login atau satu konfirmasi `POST auth/confirm` dianggap baru untuk mengubah pengaturan verifikasi dua langkah, membuat token API di akun yang memakainya, dan mereset akun lain sebagai admin. Terpisah dari `SAKALA_OAUTH_REAUTHENTICATION_MINUTES`, yang hanya untuk menghapus akun.

`APP_KEY` mengenkripsi secret-nya. Saat merotasi kunci, simpan kunci lama di `APP_PREVIOUS_KEYS`.

## Token API

Personal access token untuk CLI, CI, dan agent AI (api #130). Aturannya ada di [Authentication](AUTHENTICATION.md#token-api).

- `SAKALA_API_TOKENS_ENABLED` (default `false`): menyalakan pengelolaan token di Console (`/api/v1/app/api-tokens`), jalur token `/api/token/v1` ([Token API](TOKEN_API.md)), dan penerimaan bearer token. Selama mati, kedua kelompok endpoint itu dijawab `404`, `GET app/pilot-limits` melaporkan `api_tokens.enabled: false`, dan setiap bearer token ditolak, termasuk token yang dibuat saat flag sempat menyala; tabel dan barisnya tetap ada. Production tetap mati sampai pemberitahuan privasi yang memuatnya (privasi-v6) berlaku.
- `SAKALA_API_TOKENS_MAX_PER_USER` (default `10`): token belum berakhir yang boleh dipegang satu akun, di semua workspace. Token ke-11 dijawab `422 API_TOKEN_LIMIT_EXCEEDED`.
- `SAKALA_API_TOKEN_MAX_DAYS` (default `90`): masa berlaku terpanjang. Pilihannya 7, 30, dan 90 hari; yang di atas nilai ini tidak ditawarkan. Nilai di bawah 7 dinaikkan ke 7.
- `SAKALA_API_TOKEN_CREATE_RATE_LIMIT` (default `10`): membuat dan membuat ulang token per jam per akun, digabung. Di atasnya `429`.
- `SAKALA_TOKEN_API_RATE_LIMIT` (default `120`): request per menit per token ke `/api/token/v1`. Di atasnya `429` dengan `Retry-After`.
- `SAKALA_TOKEN_API_WRITE_RATE_LIMIT` (default `20`): deploy, rollback, batal, dan perubahan variabel per menit per token, di atas batas sebelumnya.

Token yang sudah berakhir dihapus `sanctum:prune-expired --hours=720` (harian, `routes/console.php`) 30 hari setelah berakhir, apa pun nilai flag-nya.

## GitHub App dan Realtime

- `GITHUB_APP_ID`, `GITHUB_APP_SLUG`: identitas GitHub App.
- `GITHUB_APP_CLIENT_ID`, `GITHUB_APP_CLIENT_SECRET`: credential user-to-server OAuth GitHub App.
- `GITHUB_APP_PRIVATE_KEY_PATH`: path File variable private key PEM GitHub App.
- `GITHUB_APP_WEBHOOK_SECRET`: secret HMAC SHA-256 webhook GitHub App.
- `GITHUB_APP_REDIRECT_URI`, `GITHUB_APP_SETUP_URI`: callback login dan setup installation.
  Callback login local default:
  `http://api.sakala.localhost:8000/auth/github/callback`.
- `REVERB_APP_*`: credential aplikasi Reverb.
- `REVERB_ALLOWED_ORIGINS`: hostname yang boleh membuka WebSocket, dipisahkan koma, misalnya `app.sakala.dev,localhost`. Reverb hanya membandingkan hostname, jadi nilai berbentuk URL dinormalkan menjadi hostname saat config dibaca, dan port tidak ikut dibandingkan. `*` dan `*.contoh.dev` juga diterima.

Nilai credential sengaja kosong di `.env.example`; buat nilai lokal sendiri dan gunakan GitLab File variable untuk private key di environment deployment. Private key, webhook secret, dan installation token tidak boleh masuk log, OpenAPI, atau database.

## Login Google

- `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`: credential OAuth client Google.
- `GOOGLE_REDIRECT_URI`: callback login Google. Callback local default:
  `http://api.sakala.localhost:8000/auth/google/callback`.

Callback URI Google Cloud OAuth Client harus sama persis dengan
`GOOGLE_REDIRECT_URI`. `GOOGLE_CLIENT_ID` adalah public identifier dan normal
untuk dikirim pada authorization redirect ke browser. `GOOGLE_CLIENT_SECRET`
adalah credential rahasia yang hanya boleh dibaca server melalui
`config/services.php`; jangan masukkan ke browser, log, atau response API.

## Realtime dan Broadcasting

Deployment yang mengaktifkan realtime menggunakan `BROADCAST_CONNECTION=reverb`
dan menjalankan `php artisan reverb:start` serta `php artisan queue:work`
sebagai proses terpisah dari PHP-FPM. Event deployment mengimplementasikan
`ShouldBroadcast`, sehingga queue worker wajib aktif agar event benar-benar
dikirim ke Reverb.

Ketiga event deployment (`deployment.updated`, `deployment.event.created`,
`deployment.log.created`) baru masuk antrean setelah transaction yang
menulisnya commit (`ShouldDispatchAfterCommit`). Antrean yang menolak
broadcast, misalnya tabel `jobs` hilang atau Redis mati, hanya dilaporkan
(`ShouldRescue`): transisi deployment dan laporan agent tetap sukses, dan
notifikasi serta pemeriksaan Learn dari commit yang sama tetap jalan. Console
kehilangan pembaruan realtime itu saja; datanya sudah tersimpan dan tetap bisa
dibaca lewat API.

Setiap deploy control plane me-restart Reverb beberapa detik. Broadcast yang
sudah di antrean lalu gagal terkirim ditangani `DeliverBroadcast`, middleware
semua event turunan `QueuedBroadcast`:

- **Reverb tidak menjawab.** Broadcast dicoba lagi setelah 5, 10, 20, dan 30
  detik, dan job lain jalan di sela-selanya. Setelah umurnya 60 detik broadcast
  dibuang tanpa menjadi job gagal: browser juga terputus dari Reverb, dan
  Console membaca ulang lewat API begitu tersambung lagi. Satu kegagalan
  berlaku untuk semua broadcast selama 10 detik. Reverb yang menggantung, bukan
  menolak koneksi, jadi menahan worker paling lama sekitar 8 detik per jeda itu,
  bukan per broadcast. Gangguan yang lama terlihat di pemeriksaan `realtime`
  milik [`platform:health`](PLATFORM_HEALTH.md#realtime).
- **Reverb menjawab tetapi menolak**, misalnya credential salah atau payload
  terlalu besar. Broadcast dicoba dengan jeda yang sama, lalu menjadi job gagal.
- **Baris log yang umurnya lebih dari 120 detik** (`deployment.log.created`),
  misalnya karena worker sempat mati, tidak dikirim. Perubahan status dan event
  tetap dikirim walaupun terlambat.

`REVERB_HOST`, `REVERB_PORT`, dan `REVERB_SCHEME` pada API menunjuk ke endpoint
internal Reverb yang dipakai broadcaster server-side. Browser memakai public
host, port, scheme, dan `REVERB_APP_KEY` melalui konfigurasi publik Console;
`REVERB_APP_SECRET` tidak boleh dikirim ke browser.

Private channel diautentikasi melalui `POST /broadcasting/auth` menggunakan
session `web`. Endpoint tersebut termasuk dalam konfigurasi CORS, tetapi tetap
hanya menerima origin eksplisit dari `CORS_ALLOWED_ORIGINS` dan tidak menerima
bearer token sebagai pengganti session Console.

### Pengaturan di GitHub App

Selain environment API, konfigurasi GitHub App harus memakai nilai berikut agar
flow installation dan perubahan cakupan repository bekerja:

```text
Setup URL:
https://api.sakala.dev/auth/github/setup

Redirect on update:
ON

Request user authorization (OAuth) during installation:
OFF
```

Sesuaikan host pada Setup URL dengan nilai `GITHUB_APP_SETUP_URI`. `Redirect on
update` membuat GitHub memanggil Setup URL setelah user menambah atau menghapus
repository dari installation. OAuth saat installation harus dimatikan karena
Sakala memulai user-to-server OAuth sendiri melalui
`GET /auth/github/redirect`; bila dinyalakan GitHub mengarahkan flow tersebut
ke OAuth callback, bukan Setup URL.
## RustFS Setup

The development environment uses RustFS as an S3-compatible object storage backend.

### Environment

```env
AWS_BUCKET=sakala
AWS_ENDPOINT=http://rustfs:9000
AWS_USE_PATH_STYLE_ENDPOINT=true
AWS_URL=http://localhost:9000/sakala
```

`AWS_ENDPOINT` is the internal endpoint used by the application container to communicate with RustFS through the Docker network.

`AWS_URL` is the public base URL used when generating object URLs consumed by the browser or host environment.

With this configuration, avatar objects use the following URL format:

```text
http://localhost:9000/sakala/avatars/<object-key>
```

The `s3` and `avatars` filesystem disks share the same S3-compatible provider configuration. The `avatars` disk remains a logical domain-specific filesystem boundary, allowing avatar-specific configuration to be added independently when needed.
