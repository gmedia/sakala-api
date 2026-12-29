<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Data\Bucket\ObjectStorageData;
use App\Exceptions\Database\DatabaseExportStorageUnavailableException;
use App\Models\DatabaseExport;
use App\Models\ManagedDatabase;
use App\Notifications\Messages\SakalaMailMessage;
use DateTimeInterface;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToCheckExistence;

/**
 * The export bucket, reached with a key that can only list it and read,
 * write, and delete its objects (config/filesystems.php). A URL this signs is
 * a credential: it goes to the node or to the owner's browser and nowhere
 * else, never into a log, an audit event, an error, a queued job, or a
 * notification.
 */
final class DatabaseExportStorage
{
    /** Filesystem disk of the export bucket. */
    public const string DISK = 'database_exports';

    /** Not a workspace's bucket: those are named `b-…`, and the nightly backup only reads those. */
    public const string BUCKET = 'x-database-exports';

    /** RustFS does not care, but a signature needs one. */
    public const string DEFAULT_REGION = 'us-east-1';

    /** `e<Unix time the file expires>-<random>.dump`: what the agent accepts, and how each layer knows the age without asking the API. */
    public const string KEY_PATTERN = '/^e([0-9]{10})-[0-9a-f]{32}\.dump$/';

    private const int KEY_RANDOM_BYTES = 16;

    /** Whether the operator set the endpoint and the key of the export bucket. */
    public static function isConfigured(): bool
    {
        foreach (['endpoint', 'key', 'secret'] as $setting) {
            $value = config('filesystems.disks.'.self::DISK.'.'.$setting);

            if (! is_string($value) || $value === '') {
                return false;
            }
        }

        return true;
    }

    /** The public S3 endpoint, which must be the one the database's node reports: the agent refuses any other. */
    public static function endpoint(): string
    {
        return rtrim((string) config('filesystems.disks.'.self::DISK.'.endpoint'), '/');
    }

    /** Whether the export bucket is on this storage: the agent refuses an upload URL of any other origin. */
    public static function isOn(?ObjectStorageData $storage): bool
    {
        return $storage !== null && self::isConfigured() && rtrim($storage->endpoint, '/') === self::endpoint();
    }

    public static function newKey(DateTimeInterface $expiresAt): string
    {
        return sprintf('e%010d-%s.dump', $expiresAt->getTimestamp(), bin2hex(random_bytes(self::KEY_RANDOM_BYTES)));
    }

    /** Unix time the object expires, from its name; null for a name the API never gives. */
    public static function expiryOf(string $key): ?int
    {
        return preg_match(self::KEY_PATTERN, $key, $matches) === 1 ? (int) $matches[1] : null;
    }

    /** A URL with which the node may write this one object. */
    public function uploadUrl(string $key, DateTimeInterface $expiresAt): string
    {
        return (string) $this->disk()->temporaryUploadUrl($key, $expiresAt)['url'];
    }

    /** A URL with which a browser downloads this one file, as an attachment. */
    public function downloadUrl(DatabaseExport $export, string $filename, DateTimeInterface $expiresAt): string
    {
        return $this->disk()->temporaryUrl($export->object_key, $expiresAt, [
            'ResponseContentDisposition' => 'attachment; filename="'.$filename.'"',
            'ResponseContentType' => 'application/octet-stream',
            'ResponseCacheControl' => 'no-store',
        ]);
    }

    /** `toko-2026-12-29.dump`: letters, digits, and dashes only, so it needs no escaping in the header. */
    public static function filename(?ManagedDatabase $database, DatabaseExport $export): string
    {
        $name = Str::slug((string) $database?->name) ?: 'database';

        return $name.'-'.$export->created_at->setTimezone(SakalaMailMessage::TIMEZONE)->format('Y-m-d').'.dump';
    }

    /**
     * Whether the file is still in the bucket.
     *
     * @throws DatabaseExportStorageUnavailableException
     */
    public function has(DatabaseExport $export): bool
    {
        try {
            return $this->disk()->fileExists($export->object_key);
        } catch (UnableToCheckExistence) {
            throw new DatabaseExportStorageUnavailableException;
        }
    }

    /** Deleting an object that is not there succeeds, as S3 answers. */
    public function delete(string $key): void
    {
        $this->disk()->delete($key);
    }

    /**
     * Every object name in the bucket. Throws when the bucket cannot be read:
     * an empty list must mean an empty bucket.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_values($this->disk()->allFiles());
    }

    private function disk(): FilesystemAdapter
    {
        /** @var FilesystemAdapter */
        return Storage::disk(self::DISK);
    }
}
