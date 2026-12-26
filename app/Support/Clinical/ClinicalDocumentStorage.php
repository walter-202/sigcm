<?php

declare(strict_types=1);

namespace App\Support\Clinical;

use App\Models\ClinicalDocument;
use App\Models\User;
use App\Support\Audit\ClinicalAccess;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ClinicalDocumentStorage
{
    private const LIMIT = 10485760;

    public static function uploadDisk(): string
    {
        $disk = config('filesystems.clinical_documents');
        if (! in_array($disk, ['local', 's3'], true)) {
            throw new LogicException('Invalid clinical document disk.');
        }

        return $disk;
    }

    /** @return array{storage_disk: string, sha256: string, size_bytes: int, mime_type: string} */
    public static function metadata(string $path): array
    {
        $disk = self::uploadDisk();
        $bytes = self::read($disk, $path);
        if ($bytes === null || strlen($bytes) > self::LIMIT) {
            Notification::make()->danger()->title(__('accesos.document_error'))->send();
            throw new Halt;
        }

        return [
            'storage_disk' => $disk,
            'sha256' => hash('sha256', $bytes),
            'size_bytes' => strlen($bytes),
            'mime_type' => (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream',
        ];
    }

    public static function available(ClinicalDocument $document): bool
    {
        $bytes = self::read($document->storage_disk ?? 'local', $document->storage_path);

        return $bytes !== null && self::matches($document, $bytes);
    }

    public static function download(User $actor, ClinicalDocument $document): ?StreamedResponse
    {
        abort_unless($actor->can('view', $document), 403);
        $bytes = self::read($document->storage_disk ?? 'local', $document->storage_path);
        $resource = match (true) {
            $bytes === null => 'clinical_document_unavailable',
            ! self::matches($document, $bytes) => 'clinical_document_mismatch',
            default => 'clinical_documents',
        };
        ClinicalAccess::record($actor, $document->patient_id, $resource, $document->id, 'download');
        if ($bytes === null || $resource !== 'clinical_documents') {
            Notification::make()->danger()->title(__('accesos.document_error'))->send();

            return null;
        }

        // Entregar los mismos bytes verificados sin volver a abrir el objeto remoto.
        return response()->streamDownload(static function () use ($bytes): void {
            echo $bytes;
        }, basename($document->storage_path), [
            'Content-Type' => $document->mime_type ?: 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private static function matches(ClinicalDocument $document, string $bytes): bool
    {
        if ($document->storage_disk === null && $document->sha256 === null && $document->size_bytes === null) {
            return true; // Archivo histórico sin huella de origen.
        }

        return $document->size_bytes === strlen($bytes)
            && $document->sha256 === hash('sha256', $bytes);
    }

    private static function read(string $disk, string $path): ?string
    {
        try {
            $stream = Storage::disk($disk)->readStream($path);
            if (! is_resource($stream)) {
                return null;
            }
            try {
                $bytes = stream_get_contents($stream, self::LIMIT + 1);

                return is_string($bytes) && $bytes !== '' && feof($stream) ? $bytes : null;
            } finally {
                fclose($stream);
            }
        } catch (FilesystemException) {
            return null;
        }
    }
}
