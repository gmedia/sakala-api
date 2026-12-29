# Email

Semua email Sakala memakai satu layout bermerek dan punya versi teks biasa. Untuk melihat semuanya tanpa mengirim apa pun, jalankan `php artisan mail:preview`.

## Daftar email

| Nama pratinjau | Pemicu | Penerima | Subjek | Tombol |
| --- | --- | --- | --- | --- |
| `verify-email` | Daftar dengan email, atau minta kirim ulang verifikasi | Alamat yang didaftarkan | Verifikasi email akun Sakala kamu | Verifikasi email (signed URL API, berlaku `AUTH_VERIFICATION_EXPIRE` menit). Alamat kampus mendapat satu kalimat tambahan tentang [verifikasi kampus](CAMPUS_VERIFICATION.md#ajakan-untuk-email-akun) selama verifikasi itu bisa dimulai, atau menyebut bahwa tombolnya juga menyalakan verifikasi itu (lihat [pendaftaran dengan email kampus](CAMPUS_VERIFICATION.md#pendaftaran-dengan-email-kampus)) |
| `reset-password` | Lupa kata sandi | Pemilik akun | Permintaan reset kata sandi akun Sakala | Buat kata sandi baru (Console `/reset-password`, token sekali pakai) |
| `existing-account` | Daftar dengan email yang sudah punya akun | Pemilik akun, bukan pendaftar | Email kamu sudah terdaftar di Sakala | Masuk ke Sakala (Console `/login`) |
| `email-change-confirm` | Ganti email | Alamat baru | Konfirmasi email baru untuk akun Sakala | Konfirmasi email baru (signed URL API) |
| `email-change-requested` | Ganti email | Alamat lama | Ada permintaan ganti email akun Sakala | Reset kata sandi (Console `/forgot-password`) |
| `email-change-applied` | Tautan konfirmasi ganti email dibuka | Alamat lama | Email akun Sakala kamu sudah diganti | Tidak ada; email ini menyebut kontak privasi |
| `workspace-invitation` | Owner tim mengundang alamat email | Alamat yang diundang | {pengundang} mengundangmu ke {workspace} di Sakala | Lihat undangan (Console `/workspace-invitations/{id}?token=`) |
| `workspace-invitation-owner` | Sama, dengan peran pemilik. Email menyebut bahwa undangan hanya bisa diterima dari akun dengan email yang diundang dan sudah diverifikasi, tanpa peringatan soal meneruskan tautan | Alamat yang diundang | Sama | Sama |
| `project-suspended` | Admin menangguhkan proyek | Semua yang bisa mengelola proyek itu | Proyek {nama} di Sakala ditangguhkan | Buka proyek (Console `/projects/{id}`) |
| `suspension-appeal-lifted`, `suspension-appeal-upheld` | Admin memutuskan [banding](ABUSE.md#banding) | Semua yang bisa mengelola proyek itu | Banding diterima: proyek {nama} di Sakala dibuka kembali; Banding ditolak: proyek {nama} di Sakala tetap ditangguhkan | Buka proyek (Console `/projects/{id}`) |
| `abuse-report-received` | Seseorang mengirim [formulir laporan penyalahgunaan](ABUSE.md) dan mengisi email, paling banyak 3 per hari per alamat | Alamat di formulir, tanpa akun | Laporanmu ke Sakala sudah diterima ({nomor}) | - |
| `edge-unhealthy` | `edge:check-health` melihat Sakala Edge menjadi tidak sehat (lihat [Pemantauan](EDGE_API.md#pemantauan)) | Semua admin | Sakala Edge {nama} tidak sehat | Tidak ada; belum ada halaman admin Edge di Console. Email menyebut perintah pertama untuk memeriksa server Edge |
| `edge-recovered` | `edge:check-health` melihat Sakala Edge yang tidak sehat menjadi sehat kembali | Semua admin | Sakala Edge {nama} sehat kembali | Tidak ada |
| `project-deployment-failed` | Deployment gagal | Yang meminta deployment (selama masih owner atau member) dan owner workspace, yang email `deployment_failure`-nya aktif | Deployment {proyek} di Sakala gagal di tahap {tahap} | Lihat deployment (Console `/projects/{id}/deployments/{deploymentId}`) |
| `project-deployment-failed-repeated` | Sama, setelah jendela penggabungan lewat dan ada kegagalan yang ditahan | Sama | Sama, dengan kalimat "Ada N kegagalan lagi di proyek ini sejak email terakhir." | Sama |
| `project-deployment-succeeded` | Deployment berhasil | Sama, hanya bila email `deployment_success` dinyalakan (default mati) | Deployment {proyek} di Sakala berhasil | Lihat deployment |
| `project-app-crashed` | Heartbeat melaporkan aplikasi yang sedang berjalan berhenti sendiri | Yang meminta deployment aktif dan owner workspace, yang email `project_issue`-nya aktif | Aplikasi {proyek} di Sakala berhenti sendiri | Lihat deployment |
| `project-auto-deploy-skipped` | Push tidak di-deploy oleh auto-deploy | Akun yang dipakai push untuk deploy dan owner workspace, yang email `project_issue`-nya aktif | Push terbaru ke {proyek} di Sakala tidak di-deploy | Buka proyek (Console `/projects/{id}`) |
| `project-app-unreachable` | Pemeriksaan uptime aplikasi yang berjalan gagal 3 kali berturut-turut (`SAKALA_UPTIME_ALERTS_ENABLED`, lihat [Uptime](API_CONVENTIONS.md#uptime)). Crash yang sudah dilaporkan agent tidak dipantau, jadi selama itu email ini tidak dikirim; email ini bisa datang sebelum `project-app-crashed` (aplikasi hang lalu mati) atau sesudahnya (aplikasi berhenti crash tetapi tetap tidak menjawab) | Yang meminta deployment aktif dan owner workspace, yang email `project_uptime`-nya aktif | Aplikasi {proyek} di Sakala tidak menjawab | Lihat log (Console `/projects/{id}/logs?since=`, 5 menit sebelum pemeriksaan gagal pertama) selama pencarian log runtime menyala; selain itu Buka proyek. Teks tetap: jam, jumlah pemeriksaan, dan alasan dari daftar tetap, tidak pernah isi jawaban aplikasi |
| `project-app-unreachable-repeated` | Sama, setelah jendela penggabungan lewat dan ada kejadian yang ditahan | Sama | Sama, dengan kalimat "Aplikasi ini berhenti menjawab N kali lagi sejak email terakhir." | Sama |
| `project-app-recovered` | Aplikasi yang tadi tidak menjawab menjawab 2 pemeriksaan berturut-turut, hanya bila email tidak menjawabnya terkirim | Sama | Aplikasi {proyek} di Sakala menjawab lagi | Buka proyek |
| `workspace-quota-notice` | `quotas:check` melihat satu kuota workspace mencapai 80% atau 100% (`SAKALA_QUOTA_NOTICES_ENABLED`, lihat [Pemberitahuan kuota](API_CONVENTIONS.md#pemberitahuan-kuota)) | Owner workspace yang email `quota`-nya aktif | Kuota {kuota} workspace {workspace} di Sakala hampir habis (atau habis) | Buka workspace (Console `/workspaces/{id}`) |
| `workspace-quota-notice-several` | Sama, untuk beberapa kuota di pemeriksaan yang sama | Sama | {n} kuota workspace {workspace} di Sakala hampir habis (atau habis) | Sama |
| `account-deleted` | Pengguna menghapus akunnya | Alamat akun yang dihapus | Akun Sakala kamu sudah dihapus | Tidak ada; tidak ada lagi yang bisa dibuka |
| `two-factor-enabled` | Verifikasi dua langkah dinyalakan. Keenam email `two-factor-*` juga selalu dikirim sebagai notifikasi in-app | Email akun, bila sudah terverifikasi | Verifikasi dua langkah aktif di akun Sakala kamu | Buka keamanan akun (Console `/settings?tab=account`) |
| `two-factor-disabled` | Verifikasi dua langkah dimatikan | Sama | Verifikasi dua langkah dimatikan di akun Sakala kamu | Reset kata sandi (Console `/forgot-password`) |
| `two-factor-reset` | Admin mereset verifikasi dua langkah akun yang kehilangan perangkatnya | Sama | Verifikasi dua langkah direset admin di akun Sakala kamu | Reset kata sandi |
| `two-factor-codes-regenerated` | Kode cadangan dibuat ulang | Sama | Kode cadangan baru dibuat di akun Sakala kamu | Buka keamanan akun |
| `two-factor-code-used` | Satu kode cadangan dipakai untuk masuk atau konfirmasi; menyebut sisanya | Sama | Kode cadangan dipakai di akun Sakala kamu | Buka keamanan akun |
| `two-factor-failures` | Sepuluh kode salah saat masuk dalam satu jam, setelah langkah pertama benar; paling banyak sekali per jam | Sama | Verifikasi dua langkah gagal berulang kali di akun Sakala kamu | Reset kata sandi |
| `api-token-created` | Pengguna membuat token API di Console (api #130), saat pengiriman email menyala; notifikasi in-app selalu dikirim | Email akun, bila sudah terverifikasi | Token API baru dibuat di akun Sakala kamu | Buka Token API |
| `database-export-requested` | Pemilik workspace meminta berkas isi database, saat pengiriman email menyala; notifikasi in-app selalu dikirim | Semua owner workspace dengan email terverifikasi | {peminta} meminta isi database {database} di Sakala | Buka halaman database |
| `database-export-new-owner` | Akun dijadikan pemilik oleh pemilik lain, lewat undangan atau perubahan peran, saat ekspor database menyala di workspace itu; notifikasi in-app selalu dikirim | Semua owner lain dengan email terverifikasi, termasuk yang menjadikannya pemilik | {nama} menjadi pemilik workspace {workspace} di Sakala | Buka workspace |
| `database-export-first-password` | Akun yang masuk lewat GitHub atau Google membuat kata sandi pertamanya, saat ekspor database menyala; notifikasi in-app selalu dikirim | Pemilik akun dengan email terverifikasi | Kata sandi pertama dibuat di akun Sakala kamu | Reset kata sandi |
| `database-export-link-issued` | Tautan unduhan sebuah berkas isi database diambil untuk pertama kali | Sama | {pengambil} mengambil tautan isi database {database} di Sakala | Buka halaman database |
| `campus-verification-code` | Verifikasi email kampus, kirim kode (ADR-025) | Alamat kampus | Kode verifikasi kampus Sakala: {kode} | Tidak ada, sengaja: kode diketik di Console. Teks tetap, tanpa nama atau teks buatan pengguna |
| `campus-email-in-use` | Sama, saat alamat sudah terverifikasi di akun lain; menggantikan kode | Alamat kampus | Email kampus ini sudah dipakai di Sakala | Tidak ada; email menyebut kontak abuse |
| `campus-verification-reminder` | `institutions:sweep-verifications`, 30 dan 7 hari sebelum verifikasi berakhir | Email akun dan alamat kampus | Verifikasi email kampus di Sakala segera berakhir | Verifikasi ulang (Console `/settings?tab=campus`) |
| `campus-verification-grace` | Verifikasi mencapai akhir masa berlaku dan masuk tenggang | Email akun | Verifikasi email kampus di Sakala berakhir | Verifikasi lagi (Console `/settings?tab=campus`) |
| `campus-verification-released` | Pengguna melepas verifikasi; tenggang dimulai | Email akun | Sama | Sama |
| `campus-verification-expired` | Tenggang habis; profil kampus dilepas | Email akun | Batas kampus di Sakala dilepas[, database dikunci] | Buka pengaturan kampus (Console `/settings?tab=campus`) |
| `campus-verification-revoked` | Admin mencabut verifikasi, dengan alasannya | Email akun | Sama | Sama |
| `campus-invitation` | Maintainer menjalankan `institutions:invite-campus-accounts` (lihat [Mengajak akun yang sudah ada](CAMPUS_VERIFICATION.md#mengajak-akun-yang-sudah-ada)) | Email akun yang sudah terverifikasi, di bawah `.ac.id`, dan belum pernah memakai verifikasi kampus; paling banyak sekali per akun, tidak pernah ke akun yang keberatan | Email kampusmu bisa membuka database di Sakala | Buka verifikasi kampus (Console `/settings?tab=campus`) |
| `legal-document-changed` | Maintainer menjalankan `legal:announce-change` (lihat [Mengumumkan versi baru](AUTHENTICATION.md#mengumumkan-versi-baru)) | Setiap akun terverifikasi, sekali per versi, apa pun pengaturan notifikasinya | {dokumen} Sakala berubah mulai {tanggal} | Baca {dokumen} (situs, misalnya `/privasi`) |
| `legal-documents-changed` | Maintainer menjalankan `legal:announce-change` dengan `--with` untuk beberapa dokumen (lihat [Mengumumkan beberapa dokumen sekaligus](AUTHENTICATION.md#mengumumkan-beberapa-dokumen-sekaligus)) | Setiap akun terverifikasi, tentang versi yang belum pernah diumumkan kepadanya, apa pun pengaturan notifikasinya | Dokumen hukum Sakala berubah mulai {tanggal} | Tanpa tombol; tautan ke halaman setiap dokumen |
| `classroom-invitation` | Pengajar mengimpor CSV peserta kelas, atau mengirim ulang undangan (ADR-026, [Sakala Learn](LEARN.md#email-undangan)) | Alamat di baris CSV | Undangan kelas {kelas} di Sakala | Buka undangan (Console `/kelas/gabung/{token}`, token sekali pakai, berlaku 14 hari). Teks tetap: nama kelas, tim host, dan pengajar; tanpa nama atau NIM dari CSV dan tanpa teks bebas pengajar |

Tautan `verify-email` dan `email-change-confirm` langsung diterapkan saat dibuka, atau membuka halaman Console dengan tombol bila `SAKALA_EMAIL_LINK_CONFIRMATION_ENABLED` menyala ([Tombol Konfirmasi Tautan Email](AUTHENTICATION.md#tombol-konfirmasi-tautan-email)).

Email `project-*` selain `project-suspended` adalah salinan email dari notifikasi in-app yang sama (`ProjectAlertMailNotification`), dikirim lewat queue sesuai preferensi email penerimanya dan digabung per jendela `SAKALA_NOTIFICATION_EMAIL_COALESCE_MINUTES`. Isinya hanya ringkasan dan saran dari classifier kegagalan, tidak pernah potongan log. Footer-nya berisi tautan ke pengaturan notifikasi dan tautan bertanda tangan untuk berhenti menerima email kategori itu, dan email-nya membawa header `List-Unsubscribe` serta `List-Unsubscribe-Post` (RFC 8058). Aturannya ada di [Email notifikasi](API_CONVENTIONS.md#email-notifikasi). Notifikasi lain, misalnya perubahan peran di tim, hanya muncul di dalam aplikasi (`UserAlertNotification`).

## Layout

Setiap notifikasi membangun `App\Notifications\Messages\SakalaMailMessage`, yaitu `MailMessage` dengan tambahan `preheader()` untuk teks pratinjau di daftar inbox, `headline()` untuk judul di kartu, `reason()` untuk kalimat di footer yang menjelaskan kenapa alamat itu menerima email, `lineWithAddress()` untuk paragraf yang menyebut alamat email tujuan (alamatnya jadi tautan `mailto:` di HTML lewat komponen `mail::mailto`, dan tetap teks biasa di versi teks), dan `preferences()` untuk email yang bisa dimatikan pengguna: dua tautan footer (Atur notifikasi email, Berhenti menerima email {kategori}) dan header berhenti berlangganan satu klik. Template-nya ada di `resources/views/vendor/notifications/email.blade.php` dan komponen `resources/views/vendor/mail/`. Laravel menempelkan CSS dari `resources/views/vendor/mail/html/themes/sakala.css` ke atribut `style` setiap elemen (`config/mail.php`, `markdown.theme`).

Susunannya satu kolom, paling lebar 600 px: logo Sakala, kartu putih berisi judul, isi, satu tombol utama dengan tautan cadangan tepat di bawahnya, lalu footer. Footer berisi alasan email dikirim, identitas pengirim sesuai halaman legal (Sakala Maintainers, dengan GMEDIA sebagai founding sponsor), serta tautan ke `/privasi` dan `/syarat` di `SAKALA_LANDING_URL`.

Keputusan yang perlu dijaga:

- **Satu gambar, yaitu logo.** Gmail dan Outlook tidak menampilkan SVG, jadi header memakai PNG dari `SAKALA_MAIL_LOGO_URL` (default `https://sakala.dev/email/sakala-logo@2x.png`, disajikan landing dari path yang tidak berubah antar build). Berkasnya 280 x 118 px dan tampil 140 x 59 px lewat atribut `width` dan `height`, jadi tetap tajam di layar 2x dan layout tidak bergeser selama gambar dimuat. Logonya ada di atas tile putih bersudut bulat, sehingga tetap terbaca di klien gelap yang tidak membalik warna gambar. Kalau gambar diblokir, `alt="Sakala"` tampil sebagai wordmark teal 24 px (`#5fbfb5` di dark mode). Instalasi self-hosted yang memakai logo sendiri mengarahkan `SAKALA_MAIL_LOGO_URL` ke PNG HTTPS dengan rasio yang sama, 280 x 118 px. Klien email memuat gambar ini dari server tersebut, dan Gmail lewat proxy-nya sendiri.
- **Tanpa pelacak.** Sakala tidak menambahkan piksel atau tautan pelacak. Provider SMTP bisa saja menambahkannya sendiri; matikan fitur itu di dashboard provider.
- **Font sistem.** Tidak ada web font; Outlook desktop dipaksa memakai Segoe UI atau Arial.
- **Outlook desktop.** Layout memakai tabel. Tombol punya kembaran VML (`v:roundrect`) di dalam komentar `<!--[if mso]>`, karena mesin Word mengabaikan padding pada tautan.
- **Dark mode.** `color-scheme: light dark` diumumkan di meta dan CSS. Warna gelap ada di blok `<style>` di `layout.blade.php` (Apple Mail dan iOS Mail lewat `prefers-color-scheme`, Outlook.com lewat `[data-ogsc]` dan `[data-ogsb]`). Gmail tidak membaca keduanya dan memakai warna terang atau inversinya sendiri, yang tetap terbaca karena logo membawa latar putihnya sendiri.
- **Mobile.** Di bawah 480 px tombol melebar penuh dan padding mengecil. Tinggi tombol 50 px, di atas batas target sentuh 44 px.

Warna diambil dari token Console (`sakala-console/src/app.css`). Setiap pasangan teks lolos WCAG 2.2 AA (minimal 4,5:1):

| Teks | Latar | Rasio |
| --- | --- | --- |
| Isi `#17211b` | Kartu `#ffffff` | 16,54:1 |
| Footer dan tautan cadangan `#6b6b6b` | Halaman `#f8faf7` / kartu `#ffffff` | 5,08:1 / 5,33:1 |
| Tautan dan wordmark cadangan `#0f766e` | Kartu `#ffffff` / halaman `#f8faf7` | 5,47:1 / 5,21:1 |
| Tombol `#ffffff` | `#0f766e` | 5,47:1 |
| Gelap: isi `#e6ede8` | Kartu `#17211b` | 13,89:1 |
| Gelap: footer `#a3b0a7` | Kartu `#17211b` / halaman `#0d1411` | 7,34:1 / 8,29:1 |
| Gelap: tautan dan wordmark cadangan `#5fbfb5` | Kartu `#17211b` / halaman `#0d1411` | 7,57:1 / 8,54:1 |

## Menulis email

Ikuti gaya yang sudah ada: bahasa Indonesia, "kamu", tanpa huruf kapital semua, dan istilah teknis seperlunya.

- Subjek menyebut apa yang terjadi.
- Kalimat pertama isi menyebut apa yang perlu dilakukan.
- Masa berlaku ditulis dengan satuan, dan dengan jam WIB kalau waktunya pasti, lewat `SakalaMailMessage::wib()`. Reset kata sandi hanya menyebut durasi, karena token dihitung sejak permintaan dan email dari queue bisa terkirim belakangan.
- Email yang bisa dipicu orang lain (verifikasi, reset, ganti email, undangan) menyebut "abaikan email ini" untuk yang tidak merasa memintanya.
- Paling banyak satu tombol, dan hanya satu tautan sekali pakai.
- Alamat email yang perlu dihubungi pembaca (kontak abuse atau privasi) ditulis lewat `lineWithAddress('... kirim email ke :address ...', $alamat)`, bukan disisipkan ke `line()`, supaya bisa diklik di semua klien email.

Notifikasi email baru wajib masuk `App\Support\Mail\MailPreviewCatalog`; `tests/Feature/Mail/TransactionalMailTest.php` gagal kalau ada yang terlewat. Tambahkan juga tes pemicunya di file yang sama: subjek, penerima, tujuan tombol, bagian teks, dan tidak ada token selain tautan yang dimaksud.

## Pratinjau

```bash
php artisan mail:preview                       # semua email ke storage/app/mail-previews
php artisan mail:preview --path=/tmp/email     # folder lain
php artisan mail:preview --only=verify-email   # satu email
```

Perintah ini membuat `<nama>.html` dan `<nama>.txt` dari data contoh, tanpa mengirim email dan tanpa menyentuh database. Di production perintah ini menolak berjalan. Buka file HTML di browser, dan ganti tema sistem ke gelap untuk melihat dark mode. Untuk melihat email sungguhan di klien email, kirim ke Mailpit lokal lewat alur biasa (misalnya daftar akun baru), bukan ke alamat orang.
