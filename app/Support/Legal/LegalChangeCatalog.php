<?php

declare(strict_types=1);

namespace App\Support\Legal;

use App\Data\Legal\LegalChangeData;
use App\Enums\LegalDocument;

/**
 * The summary each announced document version gets in its email. A version is
 * announced only once it is here, so nobody gets an email that says nothing
 * about what changed. Keep each summary in step with the changelog entry on
 * the site that announces the same version.
 */
final class LegalChangeCatalog
{
    /** @param  list<LegalChangeData>|null  $changes  Other changes than the published ones, for tests that need a history of their own. */
    public function __construct(
        private readonly ?array $changes = null,
    ) {}

    public function find(string $version): ?LegalChangeData
    {
        return $this->all()[$version] ?? null;
    }

    /**
     * What changed after $since up to $version, oldest first. Null when a
     * summary in between is missing, rather than a list with a gap.
     *
     * @return list<string>|null
     */
    public function changesSince(string $since, string $version): ?array
    {
        $catalog = $this->all();
        $changes = [];

        while ($version !== $since) {
            $change = $catalog[$version] ?? null;

            if ($change === null) {
                return null;
            }

            $changes = [...$change->changes, ...$changes];
            unset($catalog[$version]);
            $version = $change->previousVersion;
        }

        return $changes;
    }

    /** @return array<string, LegalChangeData> keyed by version */
    public function all(): array
    {
        if ($this->changes !== null) {
            return array_column($this->changes, null, 'version');
        }

        return [
            'privasi-v2' => new LegalChangeData(
                document: LegalDocument::PrivacyNotice,
                version: 'privasi-v2',
                previousVersion: 'privasi-v1',
                changes: [
                    'Ada bagian baru tentang database PostgreSQL terkelola, yang masih pilot. Isi database adalah datamu dan data pengguna aplikasimu, dan kami memprosesnya hanya untuk menjalankan proyekmu.',
                    'Setiap database terkelola di-backup setiap malam dalam bentuk terenkripsi, dan salinannya disimpan sekitar 14 hari. Menghapus database langsung menghapusnya dari server database, tetapi salinannya masih ada di backup selama itu. Database tidak ikut terhapus saat proyek dihapus, tetapi database di workspace pribadimu ikut dihapus saat akunmu dihapus.',
                    'Password database hanya bisa dibuka pemilik workspace dan admin Sakala, dan setiap pembukaannya dicatat.',
                    'Backup data akun dan proyek kini juga disalin, tetap terenkripsi, ke server kedua di pusat data yang sama.',
                    'Daftar email kini lengkap, termasuk undangan workspace dan email notifikasi proyek yang bisa kamu atur sendiri. Pembatasan lalu lintas keluar dari container pengguna kini disebut sebagai pengaman yang sudah berjalan.',
                ],
            ),
            'privasi-v3' => new LegalChangeData(
                document: LegalDocument::PrivacyNotice,
                version: 'privasi-v3',
                previousVersion: 'privasi-v2',
                changes: [
                    'Ada bagian baru tentang bucket terkelola, yaitu tempat menyimpan berkas yang memakai API S3. Isi bucket adalah datamu dan data pengguna aplikasimu, dan kami memprosesnya hanya untuk menjalankan proyekmu.',
                    'Isi bucket disimpan di server Sakala sendiri. Isi setiap bucket di-backup setiap malam dalam bentuk terenkripsi, dan salinannya disimpan sekitar 14 hari. Pemulihan dikerjakan maintainer setelah sepakat dengan pemilik workspace.',
                    'Menghapus bucket langsung menghapus berkasnya dari server penyimpanan, tetapi salinannya masih ada di backup sekitar 14 hari. Bucket tidak ikut terhapus saat proyek dihapus. Bucket di workspace pribadi ikut dihapus saat akunmu dihapus.',
                    'Secret key bucket hanya bisa dibuka pemilik workspace dan admin Sakala, dan setiap pembukaannya dicatat. Endpoint, region, nama bucket, dan access key ID terlihat oleh semua anggota workspace.',
                ],
            ),
            'privasi-v4' => new LegalChangeData(
                document: LegalDocument::PrivacyNotice,
                version: 'privasi-v4',
                previousVersion: 'privasi-v3',
                changes: [
                    'Ada bagian baru tentang Valkey terkelola, yaitu penyimpanan data di memori untuk cache, antrean job, dan sesi. Isi Valkey adalah datamu dan data pengguna aplikasimu, disimpan di server Sakala sendiri, dan hanya bisa dijangkau dari proyek yang memasangnya, tidak dari internet.',
                    'Valkey mode persisten di-backup setiap malam dalam bentuk terenkripsi, dan salinannya disimpan sekitar 14 hari. Mode cache tidak di-backup, dan isinya bisa hilang kapan saja. Password Valkey hanya bisa dibuka pemilik workspace dan admin Sakala, dan setiap pembukaannya dicatat.',
                    'Menghapus Valkey langsung menghapus isinya dari server, tetapi salinan mode persisten masih ada di backup sekitar 14 hari. Valkey tidak ikut terhapus saat proyek dihapus. Valkey di workspace pribadi ikut dihapus saat akunmu dihapus.',
                    'Ada bagian baru tentang custom domain. Untuk menerbitkan sertifikat TLS, nama domainmu dikirim ke Let\'s Encrypt, yang berkedudukan di Amerika Serikat, dan setiap sertifikat tercatat di log Certificate Transparency yang terbuka untuk umum dan tidak bisa dihapus.',
                    'DNS custom domain diperiksa ulang setiap 6 jam. Domain yang pemeriksaannya terus gagal selama 72 jam dinonaktifkan dengan pemberitahuan email, tidak dihapus.',
                    'Ada bagian baru tentang verifikasi email kampus .ac.id, yang memberi workspace pribadimu satu database kecil. Alamat email kampus disimpan terpisah dari email akun, dibuktikan dengan kode 6 digit, dan dikosongkan saat verifikasinya berakhir. Verifikasi berlaku 12 bulan, dan setelah masa tenggang 30 hari database-nya dikunci, tidak dihapus.',
                    'Tabel data kini menyebut proses worker, jadwal, dan riwayat run jadwal: perintah yang kamu tulis, 100 run terbaru per jadwal, dan jadwal yang langsung dihapus saat proyeknya dihapus.',
                ],
            ),
            'privasi-v5' => new LegalChangeData(
                document: LegalDocument::PrivacyNotice,
                version: 'privasi-v5',
                previousVersion: 'privasi-v4',
                changes: [
                    'Log runtime, yaitu apa yang ditulis aplikasimu dan proses worker-nya ke stdout dan stderr selama berjalan, disimpan 7 hari sejak setiap baris ditulis, juga selama deployment-nya masih berjalan. Setiap proyek menyimpan paling banyak 4 MB log runtime per hari, dan baris di atas batas itu tidak disimpan.',
                    'Log runtime bisa dicari di semua deployment proyek. Log proyek bisa dibaca semua anggota workspace pemilik proyek, termasuk pengamat, serta admin Sakala.',
                    'Selama aplikasimu berjalan, Sakala membuka halaman utamanya (GET /) dari dalam server setiap menit dengan User-Agent sakala-uptime. Yang disimpan hanya hasil terakhirnya, seperti kode status HTTP atau alasan pemeriksaan gagal, serta catatan gangguan, yang dihapus 30 hari setelah gangguan berakhir. Isi jawaban aplikasi tidak pernah disimpan.',
                    'Kalau aplikasimu berhenti menjawab lalu menjawab lagi, pemilik workspace dan orang yang memicu deployment-nya, selama ia masih pemilik atau anggota workspace, mendapat email, yang bisa dimatikan di pengaturan notifikasi. Email itu tidak pernah memuat isi jawaban aplikasi atau potongan log.',
                    'Log tidak ikut dicadangkan, jadi log tidak kembali kalau Sakala dipulihkan dari backup.',
                    'Saat aplikasimu tidur, Sakala Edge memeriksa alamat IP permintaan yang mengaku sebagai Googlebot atau bingbot lewat DNS sebelum membangunkan aplikasinya. Pemeriksaan itu lewat resolver DNS publik Google Public DNS atau Cloudflare DNS. Untuk alamat yang tidak lolos, log Edge hanya mencatat jaringannya, bukan alamat lengkapnya, dan log Edge disimpan paling lama 14 hari.',
                    'Perbaikan: nilai variabel yang bukan secret terlihat oleh semua anggota workspace, termasuk pengamat. Nilai secret hanya bisa dibuka pemilik dan anggota workspace, bukan pengamat, serta admin Sakala.',
                ],
            ),
            'privasi-v6' => new LegalChangeData(
                document: LegalDocument::PrivacyNotice,
                version: 'privasi-v6',
                previousVersion: 'privasi-v5',
                changes: [
                    'Ada bagian baru tentang token API, yaitu kunci yang kamu buat supaya CLI, CI, atau agent AI bisa membuka satu workspace. Token disimpan sebagai hash bersama nama, izin, masa berlaku, serta waktu, alamat IP, dan user agent pemakaian terakhirnya. API tidak pernah mengirim nilai secret ke token. Token yang berakhir dihapus 30 hari kemudian.',
                    'Ada bagian baru tentang verifikasi dua langkah, yaitu kode dari aplikasi autentikator saat masuk. Secret-nya disimpan terenkripsi dan kode cadangannya sebagai hash, sampai kamu mematikannya, admin meresetnya, atau akunmu dihapus. Admin Sakala bisa melihat apakah fitur ini menyala dan bisa meresetnya setelah memastikan identitasmu. Pemilik tim bisa melihat apakah setiap anggotanya memakainya, dan bisa mewajibkannya untuk seluruh tim.',
                    'Sakala akan mencatat pemakaian setiap proyek dan workspace per hari: lama container, job, dan build berjalan, batas memory, pemakaian CPU, dan ukuran penyimpanan. Data ini disimpan 13 bulan untuk merencanakan kapasitas dan menyiapkan penagihan. Semua anggota workspace bisa melihatnya, dan pemakaian workspace-mu ikut di salinan data yang kamu unduh. Kalau proyek dihapus, catatannya tersisa sebagai ID tanpa nama sampai workspace-nya dihapus atau masa simpannya habis.',
                    'Pemilik dan anggota workspace bisa mendapat notifikasi di Console saat kuota hampir atau sudah habis, dan pemiliknya juga lewat email. Keduanya bisa dimatikan di pengaturan notifikasi.',
                    'Kalau email akunmu alamat kampus .ac.id dan kamu belum pernah memakai verifikasi email kampus, Sakala bisa mengirim satu email ajakan untuk memakainya. Kamu tetap memulainya sendiri, dan waktu pengirimannya dicatat supaya ajakannya tidak dikirim dua kali. Kalau tidak mau menerimanya, tulis ke privacy@sakala.dev.',
                    'Alert operasional dikirim ke grup Telegram privat pengelola Sakala. Isinya nama server dan layanan yang bermasalah, dan bisa memuat nama custom domain yang sertifikatnya bermasalah, tetapi tidak memuat data akun atau log aplikasi. Telegram masuk ke daftar pihak lain.',
                    'Halaman status Sakala dan pemeriksaannya berjalan di GitHub, jadi GitHub mencatat alamat IP pengunjung halaman itu.',
                    'Pelengkap: server mencatat sebagian koneksi keluar dari container proyek yang diblokir atau melewati batas jumlah koneksi, termasuk alamat IP dan port tujuannya, tetapi tidak isi koneksinya. Log ini disimpan paling lama 14 hari.',
                    'Pelengkap: server yang menjalankan aplikasimu menyimpan salinan mentah log setiap container. Baris yang lebih tua dari 7 hari dibersihkan sekali sehari, tetapi container yang sedang berjalan saat pembersihan bisa menyimpan baris yang lebih tua, dan itu biasa terjadi kalau log-nya sedikit. Salinan itu hanya bisa dijangkau pengelola server, dan terhapus saat container-nya diganti atau dihapus, misalnya saat aplikasi di-deploy ulang.',
                    'Perbaikan: jejak audit juga mencatat alamat IP dan user agent untuk beberapa tindakanmu di Console, yaitu rollback, deploy commit tertentu, restart, perubahan proses worker dan jadwal, menjalankan atau menghentikan jadwal secara manual, dan verifikasi email kampus. Sebelumnya tertulis hanya untuk tindakan admin. Perubahan email dan kata sandi kini juga dicatat, tanpa isinya. Jejak audit belum punya batas waktu simpan.',
                    'Pelengkap: tabel data kini menyebut metrik CPU, memory, dan restart proyek, yang disimpan 24 jam untuk data per menit dan 30 hari untuk data per jam. Daftar catatan yang disimpan Console di browser juga dilengkapi.',
                ],
            ),
            'syarat-v2' => new LegalChangeData(
                document: LegalDocument::Terms,
                version: 'syarat-v2',
                previousVersion: 'syarat-v1',
                changes: [
                    'Banding atas penangguhan proyek bisa diajukan dari halaman proyeknya di Console. Email tetap bisa dipakai.',
                    'Kami bisa menangguhkan sekaligus semua proyek di workspace yang kamu miliki, termasuk workspace tim yang juga punya pemilik lain. Sebelumnya tertulis satu per satu.',
                    'Kalau penangguhan dibuka, Sakala menyalakan lagi aplikasimu kalau bisa. Sebelumnya tertulis bahwa kamu selalu perlu men-deploy ulang.',
                    'Pembaruan fakta: custom domain, worker, dan jadwal sudah tersedia dalam batas kuota workspace. Database, bucket, dan Valkey terkelola masih pilot terbatas untuk workspace yang mendapat kuota.',
                    'Pembaruan fakta: lalu lintas keluar dari container sudah dibatasi. Aplikasi bisa menjangkau internet publik, tetapi tidak jaringan privat, port SMTP 25, atau port lain di server Sakala selain 80 dan 443, kecuali untuk layanan terkelola yang kamu pasang.',
                    'Berkas di dalam container juga hilang saat proyek tidur, di-restart, atau crash. Sebelumnya hanya disebut saat deploy baru selesai.',
                    'Sebelum kamu menyetujui versi baru, yang terbuka di Console hanya Pengaturan, tempat mengunduh salinan data dan menghapus akun. Sebelumnya tertulis bahwa kamu juga tetap bisa membaca data, membatalkan deployment, dan menghapus proyek.',
                    'Penjelasan yang dilengkapi: alamat layanan, masa simpan log, proyek tidur, backup, siapa yang bisa melihat datamu, dan syarat menghapus akun.',
                ],
            ),
            'penggunaan-wajar-v2' => new LegalChangeData(
                document: LegalDocument::AcceptableUse,
                version: 'penggunaan-wajar-v2',
                previousVersion: 'penggunaan-wajar-v1',
                changes: [
                    'Kamu tidak boleh menjalankan proxy, VPN, relay Tor, atau tunnel publik yang meneruskan lalu lintas orang lain. Reverse proxy di depan aplikasimu sendiri tetap boleh.',
                    'Kamu tidak boleh memindai port atau alamat dari Sakala, juga kalau targetnya sistem milikmu. Lakukan dari komputermu sendiri.',
                    'Koneksi keluar yang melewati batas dicatat. Saat versi ini mulai berlaku, kami belum menolaknya dan belum menangguhkan proyek secara otomatis. Nanti keduanya bisa dinyalakan, penangguhan otomatis hanya untuk pemindaian atau serangan yang jelas.',
                    'Kalau proyekmu ditangguhkan, kamu bisa mengajukan banding dari halaman proyeknya di Console. Email tetap bisa dipakai.',
                    'Kalau pelanggarannya berulang atau disengaja, kami bisa menangguhkan sekaligus semua proyek di workspace yang kamu miliki.',
                    'Siapa pun bisa melaporkan penyalahgunaan lewat formulir di sakala.dev/lapor, tanpa akun.',
                ],
            ),
            'privasi-v7' => new LegalChangeData(
                document: LegalDocument::PrivacyNotice,
                version: 'privasi-v7',
                previousVersion: 'privasi-v6',
                changes: [
                    'Ada bagian baru tentang laporan penyalahgunaan. Formulir di sakala.dev/lapor menyimpan alamat yang dilaporkan, isi laporan, serta nama dan email pelapor kalau diisi. Laporan hanya bisa dibuka admin Sakala dan dihapus 12 bulan setelah ditutup. Alamat IP pelapor tidak disimpan bersama laporannya.',
                    'Kalau pelapor mengisi email, ia mendapat tanda terima berisi nomor dan kategori laporan. Identitas pelapor tidak diberikan ke pengelola proyek yang dilaporkan, kecuali hukum mewajibkannya.',
                    'Formulir itu memakai Cloudflare Turnstile untuk memeriksa bahwa pengirimnya bukan bot, jadi Cloudflare memproses alamat IP dan data teknis browser pengunjungnya. Isian formulir juga disimpan sementara di tab browser saat dikirim.',
                    'Kalau proyekmu ditangguhkan dan kamu mengajukan banding, Sakala menyimpan isi banding, siapa pengajunya, dan jawabannya sampai 12 bulan setelah diputuskan. Pemilik dan anggota workspace bisa melihatnya, dan banding yang kamu kirim ikut di salinan data yang kamu unduh.',
                    'Sakala akan mencatat jumlah koneksi keluar setiap proyek per menit, tanpa alamat tujuannya, dan menyimpannya 14 hari. Sakala juga akan memeriksa container yang lama memakai hampir seluruh batas CPU-nya. Temuannya masuk ke antrean admin.',
                    'Penangguhan otomatis belum menyala saat versi ini mulai berlaku. Nanti kami bisa menyalakannya untuk pola yang jelas seperti pemindaian. Keputusan seperti itu bisa keliru, jadi kamu diberi tahu dan berhak meminta orang meninjaunya lewat banding.',
                    'Alert di Telegram bisa memuat nomor laporan, kategori, sumber, dan slug proyek, tetapi tidak memuat isi laporan atau identitas pelapor.',
                    'Laporan tentang proyekmu tidak ikut di salinan datamu, karena bisa mengungkap pelapornya. Laporan, temuan, dan catatan banding tetap ada setelah proyek atau akunmu dihapus, sampai masa simpannya habis. Jawaban atas banding yang diterima juga tetap ada di jejak audit.',
                    'Kalau kamu mendaftar dengan email dan kata sandi memakai alamat kampus .ac.id, tombol yang memverifikasi email akunmu juga menyalakan verifikasi kampus, tanpa kode. Halaman dan email verifikasinya menyebutkan hal itu, dan kamu bisa melepasnya kapan saja di Pengaturan, tab Kampus. Akun yang masuk lewat GitHub atau Google dan akun yang emailnya sudah terverifikasi sebelumnya tetap memakai kode.',
                ],
            ),
        ];
    }
}
