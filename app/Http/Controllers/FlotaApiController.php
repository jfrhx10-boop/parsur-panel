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
                    if (trim((string) $l->description) === '' && (float) $l->total == 0) {
                        continue;
                    }
                    $days[$k]['lineas'][] = ['ref' => $l->art, 'descripcion' => $l->description, 'cantidad' => (float) $l->qty, 'importe' => round((float) $l->total, 2)];
                    $days[$k]['total'] = round(($days[$k]['total'] ?? 0) + (float) $l->total, 2);
                }
            }
            foreach ($m->expenses as $e) {
                $k = $e->date ? \Illuminate\Support\Carbon::parse($e->date)->toDateString() : 'sin fecha';
                $days[$k]['lineas'][] = ['ref' => null, 'descripcion' => trim(($e->supplier ? $e->supplier.': ' : '').$e->concept), 'cantidad' => 1, 'importe' => round((float) $e->amount, 2)];
                $days[$k]['total'] = round(($days[$k]['total'] ?? 0) + (float) $e->amount, 2);
            }
            krsort($days);

            return [
                'id' => $m->id, 'marca' => $m->brand, 'modelo' => $m->model, 'serie' => $m->serial, 'anio' => $m->year, 'horas' => $m->hours,
                'tipo' => $m->type, 'donde' => $m->whereLabel(), 'notas' => $m->notes,
                'avisos' => collect($m->alerts())->map(fn ($a) => $a['text'].($a['when'] ? ' · '.$a['when'] : ''))->values(),
                'gasto_total' => round(array_sum(array_column($days, 'total')), 2),
                'gasto' => collect($days)->map(fn ($v, $k) => ['fecha' => $k, 'total' => $v['total'] ?? 0, 'lineas' => $v['lineas'] ?? []])->values(),
            ];
        })->values()]);
    }

    /** El taller DLG da de alta una máquina en su propia flota de Parsur. */
    public function workshopMachine(Request $request)
    {
        abort_unless(FlotaLink::verify($request), 401);
        $c = self::findByNif((string) \App\Models\Setting::get('dlg_nif', 'B44671584'));
        abort_unless($c, 404);
        $j = (array) $request->json()->all();
        $v = \Illuminate\Support\Facades\Validator::make($j, [
            'marca' => ['nullable', 'string', 'max:60'], 'modelo' => ['required', 'string', 'max:80'], 'serie' => ['nullable', 'string', 'max:80'],
            'anio' => ['nullable', 'integer', 'min:1950', 'max:2100'], 'tipo' => ['nullable', 'string', 'max:60'], 'horas' => ['nullable', 'integer', 'min:0', 'max:999999'],
            'obra' => ['nullable', 'string', 'max:120'], 'notas' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($v->fails()) {
            return response()->json(['ok' => false, 'error' => $v->errors()->first()], 422);
        }
        $d = $v->validated();
        $serial = ! empty($d['serie']) ? strtoupper(trim($d['serie'])) : null;
        if ($serial && Machine::query()->where('customer_id', $c->id)->whereRaw('UPPER(serial) = ?', [$serial])->exists()) {
            return response()->json(['ok' => false, 'error' => 'Esa máquina (nº de serie '.$serial.') ya está en vuestra flota.'], 422);
        }
        $m = Machine::create([
            'customer_id' => $c->id, 'source' => 'dlg', 'review' => false,
            'brand' => ! empty($d['marca']) ? \App\Services\FleetParser::brandName($d['marca']) : null, 'model' => strtoupper(trim($d['modelo'])), 'serial' => $serial,
            'year' => $d['anio'] ?? null, 'type' => $d['tipo'] ?? null, 'hours' => $d['horas'] ?? null, 'site' => $d['obra'] ?? null, 'notes' => $d['notas'] ?? null,
        ]);
        \App\Models\Task::create(['customer_id' => $c->id, 'title' => 'DLG ha añadido a su flota: '.trim(($m->brand ?? '').' '.$m->model).($m->serial ? ' ('.$m->serial.')' : ''),
            'notes' => 'Añadida desde DLG Gestión. Comprueba filtros y piezas en su ficha.', 'due_date' => now('Europe/Madrid')->toDateString()]);

        return response()->json(['ok' => true, 'id' => $m->id]);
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
