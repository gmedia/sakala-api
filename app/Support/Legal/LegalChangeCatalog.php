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
    public function find(string $version): ?LegalChangeData
    {
        return $this->all()[$version] ?? null;
    }

    /** @return array<string, LegalChangeData> keyed by version */
    public function all(): array
    {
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
        ];
    }
}
