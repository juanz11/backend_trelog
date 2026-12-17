<?php

namespace App\Http\Controllers;

use App\Models\DriverMessage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Canal de mensajería operativa entre Web Operations y el chofer en turno.
 * Un hilo por chofer: driver_id es siempre el chofer; sender_kind distingue
 * quién escribió cada mensaje.
 */
class DriverMessageController extends Controller
{
    /** Hilo del chofer autenticado (más antiguo primero). */
    public function index(Request $request): JsonResponse
    {
        return response()->json(
            DriverMessage::where('driver_id', $request->user()->id)
                ->oldest()
                ->limit(200)
                ->get()
        );
    }

    /** El chofer envía un mensaje a Operations. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ]);

        $message = DriverMessage::create([
            'driver_id' => $request->user()->id,
            'sender_id' => $request->user()->id,
            'sender_kind' => 'driver',
            'body' => $data['body'],
        ]);

        return response()->json($message, 201);
    }

    /** El chofer marca como leídos los mensajes de Operations. */
    public function markRead(Request $request): JsonResponse
    {
        $updated = DriverMessage::where('driver_id', $request->user()->id)
            ->where('sender_kind', 'ops')
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['read' => $updated]);
    }

    /** Hilos para Operations: un resumen por chofer con último mensaje. */
    public function threads(): JsonResponse
    {
        $rows = DriverMessage::select('driver_id')
            ->selectRaw('MAX(id) as last_id')
            ->selectRaw("SUM(CASE WHEN sender_kind = 'driver' AND read_at IS NULL THEN 1 ELSE 0 END) as unread")
            ->groupBy('driver_id')
            ->get();

        $lastIds = $rows->pluck('last_id');
        $last = DriverMessage::whereIn('id', $lastIds)->get()->keyBy('driver_id');
        $drivers = User::whereIn('id', $rows->pluck('driver_id'))->get()->keyBy('id');

        return response()->json(
            $rows->map(fn ($r) => [
                'driver_id' => $r->driver_id,
                'driver_name' => $drivers[$r->driver_id]?->name,
                'unread' => (int) $r->unread,
                'last_body' => $last[$r->driver_id]?->body,
                'last_sender' => $last[$r->driver_id]?->sender_kind,
                'last_at' => $last[$r->driver_id]?->created_at?->toIso8601String(),
            ])->sortByDesc('last_at')->values()
        );
    }

    /** Hilo de Operations con un chofer concreto. */
    public function opsThread(User $user): JsonResponse
    {
        return response()->json(
            DriverMessage::where('driver_id', $user->id)
                ->oldest()
                ->limit(200)
                ->get()
        );
    }

    /** Operations envía un mensaje al chofer. */
    public function opsStore(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ]);

        $message = DriverMessage::create([
            'driver_id' => $user->id,
            'sender_id' => $request->user()->id,
            'sender_kind' => 'ops',
            'body' => $data['body'],
        ]);

        return response()->json($message, 201);
    }

    /** Operations marca leídos los mensajes entrantes del chofer. */
    public function opsMarkRead(User $user): JsonResponse
    {
        $updated = DriverMessage::where('driver_id', $user->id)
            ->where('sender_kind', 'driver')
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['read' => $updated]);
    }
}
