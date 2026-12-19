<?php

namespace App\Features\Documents\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Single write path for private documents (admissions + portal).
 *
 * Files land on the 'private' disk (storage/app/private, no public URL)
 * under a random stored filename; the client-supplied original name is
 * kept as metadata only and never used as a filesystem path.
 */
class PrivateDocumentStorage
{
    public const DISK = 'private';

    /** 10 MB, matching the previous admissions limit. */
    public const MAX_KILOBYTES = 10240;

    /**
     * Validation rules for the uploaded file. Extension AND sniffed
     * mime type must both be on the allow-list, so a renamed script
     * or executable is rejected.
     *
     * @return array<int, string>
     */
    public static function fileRules(): array
    {
        return [
            'required',
            'file',
            'max:' . self::MAX_KILOBYTES,
            'mimes:pdf,jpg,jpeg,png,doc,docx',
            'mimetypes:application/pdf,image/jpeg,image/png,application/msword,'
                . 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ];
    }

    /**
     * Store an uploaded file privately under a random name.
     *
     * @return array{file_path: string, file_name: string, file_size: int, mime_type: ?string}
     */
    public function store(UploadedFile $file, string $directory): array
    {
        $extension = strtolower((string) ($file->extension() ?: $file->getClientOriginalExtension()));
        if (!in_array($extension, ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx'], true)) {
            $extension = 'bin';
        }

        $storedName = Str::uuid()->toString() . '.' . $extension;
        $path = $file->storeAs(trim($directory, '/'), $storedName, self::DISK);

        return [
            'file_path' => $path,
            'file_name' => self::safeOriginalName($file->getClientOriginalName()),
            'file_size' => (int) $file->getSize(),
            'mime_type' => $file->getMimeType(),
        ];
    }

    public function delete(?string $path): void
    {
        if ($path) {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    /**
     * Original name as display metadata / download filename: basename
     * only, no path separators, quotes or control characters.
     */
    public static function safeOriginalName(?string $name): string
    {
        $name = basename(str_replace('\\', '/', (string) $name));
        $name = preg_replace('/[\x00-\x1F\x7F"\/\\\\]/', '', $name) ?? '';
        $name = trim($name);

        return $name !== '' ? Str::limit($name, 200, '') : 'document';
    }
}
