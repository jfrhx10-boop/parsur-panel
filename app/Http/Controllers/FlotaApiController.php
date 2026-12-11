<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Services\AiDocReader;
use App\Services\FlotaLink;
use App\Services\Portal;
use Illuminate\Http\Request;

/**
 * Enlace con el taller DLG (DLG Gestión). Todas las peticiones van firmadas por DLG con su clave privada;
 * aquí se comprueban con su clave pública, publicada en su propio dominio.
 */
class FlotaApiController extends Controller
{
    public function publicKey()
    {
        return response()->json(['clave' => FlotaLink::publicKey()]);
    }

    public static function findByNif(string $nif): ?Customer
    {
        $nif = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $nif));
        if (strlen($nif) < 8) {
            return null;
        }

        return Customer::query()->whereRaw("UPPER(REPLACE(REPLACE(REPLACE(nif, '-', ''), ' ', ''), '.', '')) = ?", [$nif])->first();
    }

    /** DLG pide lo que este cliente tiene en Parsur Flota. Solo si el cliente lo ha autorizado (aquí o en DLG). */
    public function customer(Request $request)
    {
        abort_unless(FlotaLink::verify($request), 401);
        $c = self::findByNif((string) $request->json('nif'));
        if (! $c) {
            return response()->json(['ok' => true, 'cliente' => false]);
        }
        if (! $c->dlg_share_at && ! $request->json('autorizado')) {
            return response()->json(['ok' => true, 'cliente' => true, 'autorizado' => false]);
        }
        $machines = $c->machines()->with(['reminders', 'logs' => fn ($q) => $q->limit(8)])->orderBy('brand')->orderBy('model')->get();
        $docs = Portal::purchases(Portal::docs($c))->take(15);

        return response()->json(['ok' => true, 'cliente' => true, 'autorizado' => true,
            'maquinas' => $machines->map(fn ($m) => [
                'marca' => $m->brand, 'modelo' => $m->model, 'serie' => $m->serial, 'horas' => $m->hours, 'ubicacion' => $m->location,
                'avisos' => collect($m->alerts())->map(fn ($a) => ['texto' => $a['text'].($a['when'] ? ' · '.$a['when'] : ''), 'estado' => $a['state'], 'fecha' => null, 'horas' => null])->values(),
                'registro' => $m->logs->map(fn ($l) => ['fecha' => $l->date?->toDateString(), 'tipo' => \App\Models\MachineLog::KINDS[$l->kind] ?? $l->kind, 'horas' => $l->hours, 'texto' => $l->text])->values(),
            ])->values(),
            'compras' => $docs->map(fn ($d) => [
                'fecha' => $d->date?->toDateString(), 'tipo' => $d->typeLabel(), 'numero' => $d->number(), 'maquina' => $d->machine ? trim($d->machine->brand.' '.$d->machine->model) : ($d->ref ?: null),
                'resumen' => $d->lines->take(4)->map(fn ($l) => trim((float) $l->qty != 1 ? rtrim(rtrim(number_format((float) $l->qty, 2, ',', ''), '0'), ',').' × '.$l->description : (string) $l->description))->filter()->implode(' · '),
            ])->values(),
        ]);
    }

    /** Estado de varios clientes a la vez (por NIF): si están en Parsur, si han dado permiso y cuántas máquinas tienen. */
    public function status(Request $request)
    {
        abort_unless(FlotaLink::verify($request), 401);
        $nifs = collect((array) ($request->json()->all()['nifs'] ?? []))->map(fn ($n) => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $n)))->filter(fn ($n) => strlen($n) >= 8)->unique()->take(500);
        $map = [];
        if ($nifs->isNotEmpty()) {
            $rows = Customer::query()->withCount('machines')->whereNotNull('nif')
                ->whereRaw("UPPER(REPLACE(REPLACE(REPLACE(nif, '-', ''), ' ', ''), '.', '')) IN (".implode(',', array_fill(0, $nifs->count(), '?')).')', $nifs->values()->all())->get();
            foreach ($rows as $c) {
                $k = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $c->nif));
                $map[$k] = ['parsur' => true, 'autorizado' => (bool) $c->dlg_share_at, 'maquinas' => (int) $c->machines_count, 'portal' => (bool) ($c->portal_token ?? false)];
            }
        }

        return response()->json(['ok' => true, 'clientes' => $map]);
    }

    /** Lector de documentos con IA para DLG: usa la clave de Parsur sin que salga de este servidor. */
    public function ai(Request $request)
    {
        abort_unless(FlotaLink::verify($request), 401);
        $j = (array) $request->json()->all();
        $raw = base64_decode((string) ($j['archivo'] ?? ''), true);
        if (! $raw || strlen($raw) > 15_000_000) {
            return response()->json(['ok' => false, 'error' => 'Archivo vacío o demasiado grande (máximo 15 MB).'], 422);
        }
        $schema = $j['esquema'] ?? null;
        if (! is_array($schema) || ($schema['type'] ?? '') !== 'object') {
            return response()->json(['ok' => false, 'error' => 'Petición incompleta.'], 422);
        }
        try {
            $data = AiDocReader::readExternal($raw, (string) ($j['mime'] ?? ''), (string) ($j['nombre'] ?? ''),
                mb_substr((string) ($j['sistema'] ?? ''), 0, 8000), preg_replace('/[^a-z_]/', '', (string) ($j['herramienta'] ?? '')) ?: 'registrar',
                mb_substr((string) ($j['descripcion'] ?? ''), 0, 500), $schema, mb_substr((string) ($j['instruccion'] ?? ''), 0, 2000));
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()]);
        }

        return response()->json(['ok' => true, 'datos' => $data]);
    }
}
