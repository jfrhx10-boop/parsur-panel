<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Machine;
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

    /** Nunca sale hacia DLG una línea interna: costes, márgenes, proveedores o notas de cobro. */
    public static function internalLine(?string $d): bool
    {
        return (bool) preg_match('/\\b(?:coste|costo|margen|proveedor|pvp\\s*prov|compra a|cobrado|enviar a)\\b|\\bprov\\./iu', (string) $d);
    }

    public static function findByNif(string $nif): ?Customer
    {
        $nif = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $nif));
        if (strlen($nif) < 8) {
            return null;
        }

        return Customer::query()->whereRaw("UPPER(REPLACE(REPLACE(REPLACE(nif, '-', ''), ' ', ''), '.', '')) = ?", [$nif])->first();
    }

    /**
     * Las máquinas que Parsur tiene registradas a nombre del taller DLG, con lo que ha gastado cada una por fecha
     * (piezas e importes), sin números de albarán ni documentos de Parsur.
     */
    public function workshop(Request $request)
    {
        abort_unless(FlotaLink::verify($request), 401);
        $c = self::findByNif((string) \App\Models\Setting::get('dlg_nif', 'B44671584'));
        if (! $c) {
            return response()->json(['ok' => true, 'maquinas' => []]);
        }
        $machines = $c->machines()->with(['expenses', 'logs' => fn ($q) => $q->limit(5)])->orderBy('brand')->orderBy('model')->get();

        return response()->json(['ok' => true, 'maquinas' => $machines->map(function ($m) use ($c) {
            $days = [];
            foreach (Portal::purchases(Portal::docs($c, $m)) as $d) {
                $k = $d->date?->toDateString() ?? 'sin fecha';
                foreach ($d->lines as $l) {
                    if ((trim((string) $l->description) === '' && (float) $l->total == 0) || self::internalLine($l->description)) {
                        continue;
                    }
                    $days[$k]['lineas'][] = ['descripcion' => $l->description, 'cantidad' => (float) $l->qty, 'importe' => round((float) $l->total, 2)];
                    $days[$k]['total'] = round(($days[$k]['total'] ?? 0) + (float) $l->total, 2);
                }
            }
            foreach ($m->expenses as $e) {
                $k = $e->date ? \Illuminate\Support\Carbon::parse($e->date)->toDateString() : 'sin fecha';
                $days[$k]['lineas'][] = ['descripcion' => trim(($e->supplier ? $e->supplier.': ' : '').$e->concept), 'cantidad' => 1, 'importe' => round((float) $e->amount, 2)];
                $days[$k]['total'] = round(($days[$k]['total'] ?? 0) + (float) $e->amount, 2);
            }
            krsort($days);

            // Albaranes de esta máquina (también las devoluciones, que van en negativo), para que DLG pueda descargarlos.
            $notes = Portal::docs($c, $m)->where('type', 'albaran')->filter(fn ($d) => (int) $d->lines_count > 0 || $d->lines->isNotEmpty())
                ->sortByDesc(fn ($d) => ($d->date?->toDateString() ?? '').sprintf('%08d', $d->code))->values()
                ->map(fn ($d) => ['numero' => $d->number(), 'fecha' => $d->date?->toDateString(), 'base' => round((float) $d->base, 2), 'total' => round((float) $d->total, 2),
                    'devolucion' => (float) $d->total < 0 || (float) $d->base < 0]);

            return [
                'albaranes' => $notes,
                'id' => $m->id, 'marca' => $m->brand, 'modelo' => $m->model, 'serie' => $m->serial, 'anio' => $m->year, 'horas' => $m->hours,
                'tipo' => $m->type, 'donde' => $m->whereLabel(), 'notas' => $m->notes,
                'avisos' => collect($m->alerts())->map(fn ($a) => $a['text'].($a['when'] ? ' · '.$a['when'] : ''))->values(),
                'gasto_total' => round(array_sum(array_column($days, 'total')), 2),
                'gasto' => collect($days)->map(fn ($v, $k) => ['fecha' => $k, 'total' => $v['total'] ?? 0, 'lineas' => $v['lineas'] ?? []])->values(),
            ];
        })->values()]);
    }

    /**
     * Los albaranes que Recambios Parsur le ha hecho al taller DLG (como cliente), para que los tenga en su
     * programa como compras. Sin referencias de producto: descripción, cantidad, precio e importe.
     */
    public function workshopNotes(Request $request)
    {
        abort_unless(FlotaLink::verify($request), 401);
        $c = self::findByNif((string) \App\Models\Setting::get('dlg_nif', 'B44671584'));
        if (! $c || ! $c->codcli) {
            return response()->json(['ok' => true, 'albaranes' => []]);
        }
        $j = (array) $request->json()->all();
        $since = (string) ($j['desde'] ?? now()->startOfYear()->toDateString());
        $q = \App\Models\FsDoc::query()->where('type', 'albaran')->where('codcli', $c->codcli)->where('lines_count', '>', 0);
        // Unos albaranes concretos («2026/2040»…), para descargarlos en PDF desde el programa de DLG.
        $nums = collect((array) ($j['numeros'] ?? []))->map(fn ($n) => preg_match('/^(\d{4})\/(\d{1,8})$/', trim((string) $n), $x) ? [(int) $x[1], (int) $x[2]] : null)->filter()->take(100);
        if ($nums->isNotEmpty()) {
            $q->where(function ($w) use ($nums) {
                foreach ($nums as [$y, $n]) {
                    $w->orWhere(fn ($x) => $x->where('year', $y)->where('code', $n));
                }
            });
        } else {
            $q->where('date', '>=', preg_match('/^\d{4}-\d\d-\d\d$/', $since) ? $since : now()->startOfYear()->toDateString());
        }
        $docs = $q->with('lines')->orderBy('date')->orderBy('code')->limit(300)->get();
        $emp = json_decode((string) \App\Models\Setting::get('emp_json'), true) ?: [];

        return response()->json(['ok' => true, 'emisor' => array_intersect_key($emp, array_flip(['name', 'nif', 'address', 'postcode', 'city', 'province', 'phone', 'email', 'web'])),
            'cliente' => ['nombre' => $c->name, 'nif' => $c->nif, 'direccion' => $c->address, 'cp' => $c->postcode, 'poblacion' => $c->city, 'provincia' => $c->province],
            'albaranes' => $docs->map(fn ($d) => [
            'numero' => $d->number(), 'fecha' => $d->date?->toDateString(), 'referencia' => $d->ref, 'base' => (float) $d->base, 'total' => (float) $d->total,
            'devolucion' => (float) $d->total < 0,
            'lineas' => $d->lines->filter(fn ($l) => (trim((string) $l->description) !== '' || (float) $l->total != 0) && ! self::internalLine($l->description))->map(fn ($l) => [
                'descripcion' => (string) $l->description, 'cantidad' => (float) $l->qty, 'precio' => (float) $l->price, 'dto' => (float) $l->discount, 'importe' => round((float) $l->total, 2),
            ])->values(),
        ])->values()]);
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
