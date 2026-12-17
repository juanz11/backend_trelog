<?php

namespace App\Services;

use App\Models\CustodySession;
use App\Models\Signature;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Captura y almacena firmas electrónicas del chofer. El SHA-256 del archivo
 * es el signature_hash que se encadena en custody_logs: la evidencia queda
 * ligada al registro inmutable de la transacción.
 */
class SignatureService
{
    public const DISK = 'public';
    public const DIRECTORY = 'custody-signatures';
    public const MAX_BYTES = 4096 * 1024;

    private const MIME_EXT = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/svg+xml' => 'svg',
        'image/webp' => 'webp',
    ];

    /** Firma recibida como archivo multipart. */
    public function captureFile(UploadedFile $file, User $signer, ?CustodySession $session = null): Signature
    {
        return $this->store(
            $file->get(),
            $file->getClientMimeType() ?: 'application/octet-stream',
            $signer,
            $session,
        );
    }

    /** Firma recibida como base64 (canvas del signature pad), con o sin data URI. */
    public function captureBase64(string $payload, User $signer, ?CustodySession $session = null): Signature
    {
        $mime = 'image/png';
        if (preg_match('/^data:([^;]+);base64,/', $payload, $m)) {
            $mime = $m[1];
            $payload = substr($payload, strlen($m[0]));
        }

        $bytes = base64_decode($payload, true);
        if ($bytes === false) {
            throw new InvalidArgumentException('Firma base64 inválida.');
        }

        return $this->store($bytes, $mime, $signer, $session);
    }

    private function store(string $bytes, string $mime, User $signer, ?CustodySession $session): Signature
    {
        if (! isset(self::MIME_EXT[$mime])) {
            throw new InvalidArgumentException("Formato de firma no soportado: {$mime}");
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('La firma excede el tamaño máximo (4 MB).');
        }

        $path = self::DIRECTORY . '/' . now()->format('Y/m') . '/' . Str::uuid() . '.' . self::MIME_EXT[$mime];
        Storage::disk(self::DISK)->put($path, $bytes);

        return Signature::create([
            'signer_id' => $signer->id,
            'custody_session_id' => $session?->id,
            'path' => $path,
            'hash' => hash('sha256', $bytes),
            'mime' => $mime,
            'size_bytes' => strlen($bytes),
            'captured_at' => now(),
        ]);
    }
}
