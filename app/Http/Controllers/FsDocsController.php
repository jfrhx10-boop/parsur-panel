<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\FsDoc;
use App\Models\FsSupplier;
use Illuminate\Http\Request;

/** Pedidos, albaranes, facturas y entradas de FactuSOL (solo lectura). */
class FsDocsController extends Controller
{
    public const TYPES = ['presupuesto' => 'Presupuestos', 'pedido' => 'Pedidos FactuSOL', 'albaran' => 'Albaranes', 'factura' => 'Facturas', 'entrada' => 'Entradas de proveedor', 'facturarec' => 'Facturas recibidas', 'pedidoprov' => 'Pedidos a proveedor'];

    private function guard(string $type): void
    {
        abort_unless(isset(self::TYPES[$type]), 404);
        if (in_array($type, ['factura', 'entrada', 'facturarec', 'pedidoprov'], true) && ! auth()->user()->canSeeSales()) {
            abort(403, 'Facturas y entradas de proveedor son solo para administración y oficina.');
        }
    }

    /** Filtro por fechas común a las listas: ?desde=AAAA-MM-DD&hasta=AAAA-MM-DD (también acepta DD/MM/AAAA). */
    public static function dates(Request $request): array
    {
        $out = [];
        foreach (['desde', 'hasta'] as $k) {
            $v = trim((string) $request->query($k));
            if (preg_match('~^(\d{1,2})[/\-.](\d{1,2})[/\-.](\d{4})$~', $v, $m)) {
                $v = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
            }
            $out[] = preg_match('~^\d{4}-\d{2}-\d{2}$~', $v) && strtotime($v) ? $v : null;
        }

        return $out;
    }

    public function index(Request $request, string $type)
    {
        $this->guard($type);
        // La lista sale al momento con lo ya sincronizado; la consulta a FactuSOL (que a veces tarda) se hace después de responder
        // y la pantalla avisa si han entrado cambios.
        if (\App\Services\FactusolClient::configured() && ! $request->has('page')) {
            $types = in_array($type, ['pedido', 'albaran'], true) ? ['pedido', 'albaran'] : [$type];
            \App\Services\AfterResponse::run(fn () => (new \App\Services\FactusolDocs)->quick($types));
        }
        $q = trim((string) $request->query('q'));
        $year = (int) $request->query('anio', 0);
        $st = (string) $request->query('estado', '');
        $query = FsDoc::where('type', $type);
        if ($year) {
            $query->where('year', $year);
        }
        [$from, $to] = self::dates($request);
        // Atajos como en FactuSOL: «Recientes» (hoy, última semana, último mes) y botones de mes y trimestre del ejercicio
        $h = now('Europe/Madrid');
        $rec = (string) $request->query('recientes', '');
        if ($rec === 'hoy') {
            [$from, $to] = [$h->toDateString(), $h->toDateString()];
        } elseif ($rec === 'semana') {
            [$from, $to] = [$h->copy()->subDays(6)->toDateString(), $h->toDateString()];
        } elseif ($rec === 'mes') {
            [$from, $to] = [$h->copy()->subMonthNoOverflow()->addDay()->toDateString(), $h->toDateString()];
        } else {
            $rec = '';
        }
        $mes = (int) $request->query('mes', 0);
        $tri = (int) $request->query('tri', 0);
        $baseYear = $year ?: (int) $h->year;
        if ($mes >= 1 && $mes <= 12) {
            $m0 = \Illuminate\Support\Carbon::create($baseYear, $mes, 1);
            [$from, $to] = [$m0->toDateString(), $m0->copy()->endOfMonth()->toDateString()];
            $tri = 0;
        } elseif ($tri >= 1 && $tri <= 4) {
            $m0 = \Illuminate\Support\Carbon::create($baseYear, ($tri - 1) * 3 + 1, 1);
            [$from, $to] = [$m0->toDateString(), $m0->copy()->addMonths(2)->endOfMonth()->toDateString()];
            $mes = 0;
        } else {
            $mes = $tri = 0;
        }
        // Estados marcados (casillas, como en FactuSOL)
        $ests = array_values(array_filter(array_map('intval', (array) $request->query('est', [])), fn ($v) => array_key_exists($v, FsDoc::statuses($type))));
        if ($from) {
            $query->whereDate('date', '>=', $from);
        }
        if ($to) {
            $query->whereDate('date', '<=', $to);
        }
        if ($st !== '') {
            if ($st === 'pendiente' && $type === 'pedido') {
                $query->whereNotIn('status', [2, 4]);
            } elseif ($st === 'pendiente' && $type === 'pedidoprov') {
                $query->whereIn('status', [0, 1]);
            } elseif ($st === 'pendiente' && $type === 'presupuesto') {
                $query->where('status', 0);
            } elseif ($st === 'sinfacturar' && $type === 'albaran') {
                $query->where('status', 0);
            } elseif ($st === 'sincobrar' && $type === 'factura') {
                $query->where('status', '!=', 2);
            } elseif (ctype_digit($st)) {
                $query->where('status', (int) $st);
            }
        }
        if ($q !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
            if (preg_match('/^(\d{4})\/(\d+)$/', $q, $m)) {
                $query->where('year', (int) $m[1])->where('code', (int) $m[2]);
            } elseif (ctype_digit($q)) {
                // Un número puede ser el nº de documento, el de cliente/proveedor o una referencia de artículo (14530648).
                $docIds = strlen($q) >= 4
                    ? \App\Models\FsDocLine::query()->where('art', 'like', $like)->distinct()->limit(2000)->pluck('doc_id')
                    : collect();
                $query->where(fn ($w) => $w->where('code', (int) $q)->orWhere(in_array($type, ['entrada', 'facturarec', 'pedidoprov'], true) ? 'codpro' : 'codcli', (int) $q)->orWhere('customer_name', 'like', $like)->orWhere('ref', 'like', $like)->orWhere('ext_ref', 'like', $like)->orWhereIn('id', $docIds));
            } else {
                $docIds = \App\Models\FsDocLine::query()->where(fn ($l) => $l->where('art', 'like', $like)->orWhere('description', 'like', $like))->distinct()->limit(2000)->pluck('doc_id');
                $query->where(fn ($w) => $w->where('customer_name', 'like', $like)->orWhere('ref', 'like', $like)->orWhere('ext_ref', 'like', $like)->orWhere('notes', 'like', $like)
                    ->orWhereIn('id', $docIds));
            }
        }
        // Cuántos hay de cada estado con el resto de filtros (se ve al lado de cada casilla, como en FactuSOL)
        $stCounts = (clone $query)->toBase()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
        if ($ests) {
            $query->whereIn('status', $ests);
        }
        // Orden elegido en la barra «Ordenar por» (fecha, nº, cliente/proveedor, su nº de factura o albarán, importe)
        $sort = (string) $request->query('orden', 'fecha');
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';
        $entradaType = in_array($type, ['entrada', 'facturarec', 'pedidoprov'], true);
        $cols = ['fecha' => 'date', 'numero' => 'code', 'nombre' => 'customer_name', 'sunumero' => 'ext_ref', 'importe' => 'total',
            'cliente' => $entradaType ? 'codpro' : 'codcli', 'ref' => 'ref', 'estado' => 'status', 'fop' => 'fop'];
        if (! isset($cols[$sort])) {
            $sort = 'fecha';
        }
        $sumBase = (clone $query)->sum('base');
        $count = (clone $query)->count();
        if (in_array($sort, ['sunumero', 'nombre', 'ref', 'fop'], true)) {
            $query->orderByRaw("({$cols[$sort]} IS NULL OR {$cols[$sort]} = '')"); // los que no lo tienen, al final
        }
        if ($sort === 'fop') {
            // por el nombre de la forma de pago, como se ve en la lista
            $query->orderByRaw('(SELECT name FROM payment_terms WHERE payment_terms.code = fs_docs.fop) '.$dir);
        } else {
            $query->orderBy($cols[$sort], $dir);
        }
        if ($sort !== 'fecha') {
            $query->orderByDesc('date');
        }
        $query->orderBy('code', $sort === 'fecha' ? $dir : 'desc');
        if ($request->query('exportar') === 'excel') {
            return $this->exportList($type, $query);
        }
        $docs = $query->with('lines')->paginate(\App\Support\PerPage::get($request))->withQueryString();

        $codes = $docs->pluck(in_array($type, ['entrada', 'facturarec', 'pedidoprov'], true) ? 'codpro' : 'codcli')->filter()->unique();
        $parties = in_array($type, ['entrada', 'facturarec', 'pedidoprov'], true)
            ? FsSupplier::whereIn('codpro', $codes)->get()->keyBy('codpro')
            : Customer::whereIn('codcli', $codes)->get()->keyBy('codcli');

        $progress = collect();
        if ($type === 'pedido') {
            $receipts = \App\Models\OrderLineReceipt::whereIn('doc_id', $docs->pluck('id'))->get()->groupBy('doc_id');
            $progress = collect($docs->items())->mapWithKeys(fn ($d) => [$d->id => \App\Services\OrderProgress::of($d, $receipts->get($d->id, collect()))]);
        }

        $years = FsDoc::where('type', $type)->groupBy('year')->orderByDesc('year')->pluck('year');
        $mark = self::mark($type);

        return view('fs_docs.index', compact('type', 'q', 'year', 'st', 'docs', 'parties', 'years', 'sumBase', 'count', 'progress', 'mark', 'from', 'to', 'sort', 'dir', 'ests', 'rec', 'mes', 'tri', 'baseYear', 'stCounts'));
    }

    /** La lista tal como está filtrada y ordenada, en un CSV que Excel abre directamente (punto y coma, UTF-8 con BOM). */
    private function exportList(string $type, $query)
    {
        $ent = in_array($type, ['entrada', 'facturarec', 'pedidoprov'], true);
        $label = self::TYPES[$type] ?? $type;
        $name = \Illuminate\Support\Str::slug($label).'-'.now('Europe/Madrid')->format('Y-m-d').'.csv';
        $num = fn ($v) => number_format((float) $v, 2, ',', '');

        return response()->streamDownload(function () use ($query, $ent, $num, $type) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Nº', 'Fecha', $ent ? 'Cód. proveedor' : 'Cód. cliente', $ent ? 'Proveedor' : 'Cliente', $ent ? 'Su nº' : 'Su albarán', 'Referencia / máquina', 'Forma de pago', 'Base (sin IVA)', 'Total', 'Estado'], ';');
            $query->chunk(500, function ($rows) use ($out, $ent, $num) {
                foreach ($rows as $d) {
                    fputcsv($out, [$d->number(), $d->date?->format('d/m/Y'), $ent ? $d->codpro : $d->codcli, $d->customer_name, $d->ext_ref, $d->ref, $d->fopName(), $num($d->base), $num($d->total), $d->statusLabel()], ';');
                }
            });
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Huella del estado de un tipo de documento (para saber si FactuSOL ha traído cambios desde que se pintó la lista). */
    private static function mark(string $type): string
    {
        $r = FsDoc::where('type', $type)->selectRaw('COUNT(*) as n, MAX(synced_at) as t, SUM(status) as s')->first();

        return md5(($r->n ?? 0).'|'.($r->t ?? '').'|'.($r->s ?? 0));
    }

    public function changes(Request $request, string $type)
    {
        $this->guard($type);

        return response()->json(['changed' => self::mark($type) !== (string) $request->query('m')]);
    }

    /**
     * Fecha y medio del cobro de las facturas cobradas, leídos de FactuSOL (F_LCO, cobros de facturas).
     * ?c=2026-1192,2026-1270 → {"2026-1192": {"fecha":"10/12/2026","medio":"…","importe":446.99}}
     */
    public function cobros(Request $request)
    {
        $this->guard('factura');
        $byYear = [];
        foreach (array_slice(explode(',', (string) $request->query('c')), 0, 120) as $k) {
            if (preg_match('/^(\d{4})-(\d{1,7})$/', trim($k), $m)) {
                $byYear[(int) $m[1]][] = (int) $m[2];
            }
        }
        $out = [];
        try {
            $api = new \App\Services\FactusolClient;
            $terms = \Illuminate\Support\Facades\DB::table('payment_terms')->pluck('name', 'code')->all();
            foreach ($byYear as $year => $codes) {
                $in = implode(',', array_unique($codes));
                $fop = [];
                foreach ($api->query($year, "SELECT CODFAC, FOPFAC FROM F_FAC WHERE TIPFAC='1' AND CODFAC IN ($in)") as $f) {
                    $fop[(int) $f['CODFAC']] = trim((string) ($terms[$f['FOPFAC']] ?? $f['FOPFAC'] ?? ''));
                }
                foreach ($api->query($year, "SELECT CFALCO, FECLCO, IMPLCO, CPTLCO FROM F_LCO WHERE TFALCO='1' AND CFALCO IN ($in) ORDER BY FECLCO") as $l) {
                    $code = (int) $l['CFALCO'];
                    $cpt = (string) ($l['CPTLCO'] ?? '');
                    if (preg_match('/remesa\s*:?\s*(\d+)/i', $cpt, $m)) {
                        $medio = 'Remesa de recibos nº '.$m[1];
                    } else {
                        $medio = $fop[$code] ?? '';
                    }
                    $key = $year.'-'.$code;
                    $prev = $out[$key] ?? null;
                    $out[$key] = [
                        'fecha' => \Illuminate\Support\Carbon::parse($l['FECLCO'])->format('d/m/Y'),
                        'medio' => $medio ?: 'sin medio indicado',
                        'importe' => round((float) $l['IMPLCO'] + (float) ($prev['importe'] ?? 0), 2),
                        'veces' => ($prev['veces'] ?? 0) + 1,
                    ];
                }
            }
        } catch (\Throwable $e) {
            return response()->json(['error' => 'FactuSOL no responde ahora mismo.'], 200);
        }

        return response()->json($out);
    }

    /** Hoja imprimible / PDF de un documento. */
    public function print(string $type, int $year, int $code)
    {
        $this->guard($type);
        $d = FsDoc::where('type', $type)->where('year', $year)->where('code', $code)->with('lines')->firstOrFail();
        $party = in_array($type, ['entrada', 'facturarec', 'pedidoprov'], true) ? FsSupplier::where('codpro', $d->codpro)->first() : Customer::where('codcli', $d->codcli)->first();
        $emp = \App\Models\Setting::get('emp_json');
        $emp = $emp ? json_decode($emp, true) : [];
        $base = (float) $d->base ?: (float) $d->lines->sum('total');
        $iva = max(0, (float) $d->total - $base);
        $ivaPct = $base > 0 ? round($iva / $base * 100) : 21;

        return view('fs_docs.print', compact('d', 'party', 'type', 'base', 'iva', 'ivaPct', 'emp'));
    }
}
