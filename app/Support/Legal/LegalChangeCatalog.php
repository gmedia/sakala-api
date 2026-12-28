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
        ];
    }
}
