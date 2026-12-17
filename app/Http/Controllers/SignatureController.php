<?php

namespace App\Http\Controllers;

use App\Models\CustodySession;
use App\Models\Signature;
use App\Services\SignatureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class SignatureController extends Controller
{
    public function __construct(private SignatureService $signatures) {}

    /** Firmas capturadas por el chofer autenticado. */
    public function index(Request $request): JsonResponse
    {
        return response()->json(
            Signature::where('signer_id', $request->user()->id)->latest()->get()
        );
    }

    /**
     * Recibe y almacena la firma del chofer (archivo o base64) asociada a una
     * sesión de custodia. Devuelve el hash usable como signature_hash al
     * reportar el evento de retiro/devolución.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'signature' => ['required_without:signature_base64', 'nullable', 'image', 'mimes:png,jpg,jpeg,svg,webp', 'max:4096'],
            'signature_base64' => ['required_without:signature', 'nullable', 'string', 'max:6000000'],
            'custody_session_id' => ['nullable', 'exists:custody_sessions,id'],
        ]);

        $session = isset($data['custody_session_id'])
            ? CustodySession::findOrFail($data['custody_session_id'])
            : null;
        abort_if($session && $session->driver_id !== $request->user()->id, 403);

        try {
            $signature = isset($data['signature_base64'])
                ? $this->signatures->captureBase64($data['signature_base64'], $request->user(), $session)
                : $this->signatures->captureFile($request->file('signature'), $request->user(), $session);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'id' => $signature->id,
            'hash' => $signature->hash,
            'url' => $signature->url,
            'custody_session_id' => $signature->custody_session_id,
            'captured_at' => $signature->captured_at?->toIso8601String(),
        ], 201);
    }
}
