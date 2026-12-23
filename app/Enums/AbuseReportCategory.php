<?php

declare(strict_types=1);

namespace App\Enums;

/** What an abuse report is about. */
enum AbuseReportCategory: string
{
    case Phishing = 'phishing';
    case Malware = 'malware';
    case Spam = 'spam';
    case Scanning = 'scanning';
    case Proxy = 'proxy';
    case Mining = 'mining';
    case IllegalContent = 'illegal_content';
    case Copyright = 'copyright';
    case Other = 'other';

    /**
     * Categories that hurt visitors while they wait, so maintainers are told
     * at once (`platform:health`).
     *
     * @return list<self>
     */
    public static function urgent(): array
    {
        return [self::Phishing, self::Malware];
    }

    /** The Indonesian name used in emails. */
    public function label(): string
    {
        return match ($this) {
            self::Phishing => 'phishing atau penipuan',
            self::Malware => 'malware',
            self::Spam => 'spam',
            self::Scanning => 'pemindaian atau serangan ke sistem lain',
            self::Proxy => 'proxy, VPN, atau tunnel untuk orang lain',
            self::Mining => 'penambangan kripto',
            self::IllegalContent => 'konten ilegal',
            self::Copyright => 'pelanggaran hak cipta',
            self::Other => 'lainnya',
        };
    }

    /**
     * A first draft of the suspension reason, which the admin edits. It goes
     * to the project's people, so it says what is wrong and never that, or by
     * whom, it was reported.
     */
    public function reasonTemplate(): string
    {
        return match ($this) {
            self::Phishing => 'Halaman di proyek ini meniru layanan lain untuk mengambil data pengunjungnya.',
            self::Malware => 'Proyek ini menyebarkan berkas atau skrip berbahaya.',
            self::Spam => 'Proyek ini dipakai untuk mengirim atau menyebarkan spam.',
            self::Scanning => 'Proyek ini memindai atau menyerang sistem lain dari server Sakala.',
            self::Proxy => 'Proyek ini menjalankan proxy, VPN, atau tunnel untuk trafik orang lain.',
            self::Mining => 'Proyek ini dipakai untuk menambang kripto.',
            self::IllegalContent => 'Proyek ini memuat konten yang melanggar hukum.',
            self::Copyright => 'Proyek ini memuat karya orang lain tanpa izin pemegang haknya.',
            self::Other => 'Proyek ini melanggar kebijakan penggunaan wajar Sakala.',
        };
    }
}
